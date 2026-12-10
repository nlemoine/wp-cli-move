<?php

namespace n5s\WpCliMove\Sync;

use n5s\WpCliMove\Database\Backup;
use n5s\WpCliMove\Database\BackupReason;
use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Database\Database;
use n5s\WpCliMove\Database\DestinationBackup;
use n5s\WpCliMove\Database\Dump;
use n5s\WpCliMove\Database\IncompleteDumpException;
use n5s\WpCliMove\Database\UrlReplacements;
use n5s\WpCliMove\Output\FileSize;
use n5s\WpCliMove\Output\Number;
use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\SignalTrap;
use n5s\WpCliMove\Stage\Installation;
use RuntimeException;

/**
 * Pulls or pushes the database
 *
 * Nothing here may exit (e.g. `WP_CLI::error()`): push relies on `finally`
 * to restore the local database. Failures are thrown.
 */
final class DatabaseSync {

	private readonly DestinationBackup $destination_backup;

	/**
	 * @param Reporter $reporter
	 * @param BackupStore $backups Where the destination database is backed up.
	 * @param string|null $config_url The `url` setting of wp-cli.yml (or `--url`),
	 *                                the home URL of a local install without WordPress yet.
	 * @param bool $compress Compress backups, and the dump on its way to a remote.
	 * @param list<string> $excluded_tables Names or `wp db tables` patterns of the source tables left out of the sync. Backups keep them.
	 * @param SignalTrap $signal_trap Holds back an interruption while the local database of a push holds the URLs of the remote.
	 */
	public function __construct(
		private readonly Reporter $reporter,
		BackupStore $backups,
		private readonly ?string $config_url,
		private readonly bool $compress,
		private readonly array $excluded_tables = [],
		private readonly SignalTrap $signal_trap = new SignalTrap(),
	) {
		$this->destination_backup = new DestinationBackup( $reporter, $backups, $compress );
	}

	/**
	 * @throws RuntimeException
	 */
	public function run( Transfer $transfer ): void {
		if ( Direction::Pull === $transfer->direction ) {
			$this->pull( $transfer );
		} else {
			$this->push( $transfer );
		}
	}

	/**
	 * Pull the database from the remote
	 */
	private function pull( Transfer $transfer ): void {
		$local     = $transfer->local;
		$remote    = $transfer->remote;
		$local_db  = new Database( $local );
		$remote_db = new Database( $remote );

		// Read before the import overwrites the local home URL.
		[ $from_url, $to_url ] = $this->get_urls( $transfer );

		$backup = $this->backup_or_create( $transfer );

		// Not compressed here: the export streams through `wp @alias`, whose
		// ssh command belongs to WP-CLI. SSH compression (`Compression yes`,
		// or `-C` in the `ssh-args` of the alias) is the way, see the README.
		$dump = Dump::temporary( $local );
		$this->reporter->step(
			$remote->stage,
			"Export the {$remote->stage->name} database",
			function () use ( $remote_db, $local, $dump ): void {
				$excluded_tables = $remote_db->tables( $this->excluded_tables );
				$this->export( $remote_db, $local, $dump, $excluded_tables );
				$this->note_export( $dump, $excluded_tables );
			}
		);

		$this->reporter->step(
			$local->stage,
			"Import the database into {$local->stage->name}",
			function () use ( $local_db, $local, $dump ): void {
				try {
					$local_db->assert_complete( $dump );
					$local_db->import( $dump );
				} catch ( ProcessFailedException | IncompleteDumpException $e ) {
					// A copy of the remote database left at the root of the
					// project: the next pull takes another one anyway.
					$this->try_remove( $local, $dump, true );
					throw $e;
				}

				// Removed before the URL replacement: a temporary file left
				// behind must not stop the pull with the URLs unreplaced.
				$this->try_remove( $local, $dump );
			}
		);

		$this->replace_urls( $transfer, $from_url, $to_url );
		$this->destination_backup->remove_older_backups( $backup, $local->stage );
	}

	/**
	 * Push the database to the remote
	 */
	private function push( Transfer $transfer ): void {
		$local     = $transfer->local;
		$remote    = $transfer->remote;
		$local_db  = new Database( $local );
		$remote_db = new Database( $remote );

		[ $from_url, $to_url ] = $this->get_urls( $transfer );

		// Backed up on the local side.
		$backup = $this->backup_or_create( $transfer );

		// Reimported once the remote has its copy.
		$local_dump      = Dump::temporary( $local );
		$excluded_tables = $this->reporter->step(
			$local->stage,
			"Export the {$local->stage->name} database",
			function () use ( $local_db, $local, $local_dump ): array {
				// Whole: it is what the local database is restored from.
				$this->export( $local_db, $local, $local_dump );
				$this->note_export( $local_dump, [] );

				// Listed before the search-replace: `wp db tables` loads
				// WordPress, and a multisite whose tables hold the domain
				// of the remote cannot load.
				try {
					return $local_db->tables( $this->excluded_tables );
				} catch ( RuntimeException $e ) {
					// The local database was not changed: its copy is of no use.
					$this->try_remove( $local, $local_dump );
					throw $e;
				}
			}
		);

		// The search-replace modifies the local DB: restore it whatever happens.
		// Nothing in the try block may exit (e.g. WP_CLI::error()), that would
		// skip the finally block: failures are thrown instead. An interruption
		// (Ctrl-C) would skip it too: it is held back until the local database
		// is restored.
		$this->signal_trap->run(
			function () use ( $transfer, $local_db, $remote_db, $remote, $local_dump, $from_url, $to_url, $excluded_tables ): void {
				$pushed = false;
				try {
					$this->replace_urls( $transfer, $from_url, $to_url );

					$remote_dump   = Dump::temporary( $remote );
					$upload_errors = '';
					$this->reporter->step(
						$remote->stage,
						"Upload the database to {$remote->stage->name}",
						function () use ( $local_db, $remote, $remote_dump, $excluded_tables, &$upload_errors ): void {
							try {
								$upload_errors = trim( $local_db->export( $remote, $remote_dump, $this->compress, $excluded_tables )->stderr );
							} catch ( ProcessFailedException $e ) {
								// A partial file may have been written.
								$this->try_remove( $remote, $remote_dump, true );
								throw $e;
							}

							if ( [] !== $excluded_tables ) {
								$this->reporter->note( self::describe_excluded_tables( $excluded_tables ) );
							}
						}
					);

					$this->reporter->step(
						$remote->stage,
						"Import the database into {$remote->stage->name}",
						function () use ( $remote_db, $remote, $remote_dump, $upload_errors ): void {
							try {
								// The upload pipes the export: a local export
								// failing midway would go unnoticed.
								$remote_db->assert_complete( $remote_dump );
								$remote_db->import( $remote_dump );
							} catch ( IncompleteDumpException $e ) {
								$this->try_remove( $remote, $remote_dump, true );
								// What the local export said is the reason.
								throw '' === $upload_errors ? $e : new IncompleteDumpException( "{$e->getMessage()}\nThe export printed: {$upload_errors}", 0, $e );
							} catch ( ProcessFailedException $e ) {
								// A database dump must not stay in a remote web root.
								$this->try_remove( $remote, $remote_dump, true );
								throw $e;
							}

							$remote->remove( $remote_dump->path );
						}
					);
					$pushed = true;
				} finally {
					$this->restore_local( $transfer, $local_dump, $pushed );
				}
			}
		);

		$this->destination_backup->remove_older_backups( $backup, $local->stage );
	}

	/**
	 * Export a database into a temporary dump of the local install
	 *
	 * @param list<string> $excluded_tables
	 * @throws ProcessFailedException
	 */
	private function export( Database $database, Installation $local, Dump $dump, array $excluded_tables = [] ): void {
		try {
			$database->export( $local, $dump, false, $excluded_tables );
		} catch ( ProcessFailedException $e ) {
			// A partial file may have been written.
			$this->try_remove( $local, $dump, true );
			throw $e;
		}
	}

	/**
	 * Tell the size of an exported dump, and the tables left out
	 *
	 * The dump is a file of this machine. Nothing in a dry run: no file.
	 *
	 * @param list<string> $excluded_tables
	 */
	private function note_export( Dump $dump, array $excluded_tables ): void {
		$size = is_file( $dump->path ) ? filesize( $dump->path ) : false;
		if ( false === $size ) {
			return;
		}

		$note = FileSize::format( $size );
		if ( [] !== $excluded_tables ) {
			$note .= ', ' . self::describe_excluded_tables( $excluded_tables );
		}

		$this->reporter->note( $note );
	}

	/**
	 * E.g. `2 tables left out: wp_a, wp_b`
	 *
	 * @param non-empty-list<string> $excluded_tables
	 */
	private static function describe_excluded_tables( array $excluded_tables ): string {
		$count = count( $excluded_tables );

		return ( 1 === $count ? '1 table' : "{$count} tables" ) . ' left out: ' . implode( ', ', $excluded_tables );
	}

	/**
	 * Get the home URLs of both sides, before anything is written
	 *
	 * Without WordPress installed yet, a local install falls back to the
	 * `url` setting of wp-cli.yml (or `--url`), a remote one has to set the
	 * `url` of its alias.
	 *
	 * @return array{string, string} The source URL, then the destination one.
	 */
	private function get_urls( Transfer $transfer ): array {
		return array_map(
			fn( Installation $installation ): string => $installation->home_url( $installation === $transfer->local ? $this->config_url : null ),
			[ $transfer->source(), $transfer->destination() ]
		);
	}

	/**
	 * Back up the destination database, or create it when it does not exist
	 *
	 * The backup is stored on the local side.
	 *
	 * @return Backup|null Null when the database was created instead.
	 */
	private function backup_or_create( Transfer $transfer ): ?Backup {
		return Direction::Pull === $transfer->direction
			? $this->destination_backup->run( $transfer->destination(), BackupReason::Pull, $transfer->remote->stage )
			: $this->destination_backup->run( $transfer->destination(), BackupReason::Push );
	}

	/**
	 * Restore the local database from the dump taken before the search-replace
	 *
	 * @param Transfer $transfer
	 * @param Dump $dump
	 * @param bool $pushed Whether the push itself went through.
	 * @throws RuntimeException When the push went through and the restore failed.
	 */
	private function restore_local( Transfer $transfer, Dump $dump, bool $pushed ): void {
		$local = $transfer->local;

		try {
			$this->reporter->step(
				$local->stage,
				"Restore the {$local->stage->name} database",
				function () use ( $local, $dump ): void {
					( new Database( $local ) )->import( $dump );
					$this->try_remove( $local, $dump );
				}
			);
		} catch ( ProcessFailedException $e ) {
			// Keep the dump: it is the only copy of the original database.
			$message = sprintf( "Could not restore the local database, import %s manually.\n%s", $dump->path, $e->getMessage() );

			if ( $pushed ) {
				// Nothing else failed: the push must not end as a success
				// with a local database holding the URLs of the remote.
				throw new RuntimeException( "The database was pushed to {$transfer->remote->stage->name}. {$message}", 0, $e );
			}

			// Another failure is on its way up, throwing here would hide it.
			$this->reporter->warning( $message );
		}
	}

	/**
	 * Remove a temporary dump, a failure is only reported
	 *
	 * @param bool $force Succeed when the file does not exist: after a failed command, it may not have been written.
	 */
	private function try_remove( Installation $installation, Dump $dump, bool $force = false ): void {
		try {
			$installation->remove( $dump->path, $force );
		} catch ( ProcessFailedException $e ) {
			// The file name alone, as 0.2.0 printed it: temporary dumps are at the root of the stage.
			$this->reporter->warning( sprintf( 'Could not remove %s on %s: %s', basename( $dump->path ), $installation->stage->name, $e->get_process_result()->stderr ) );
		}
	}

	/**
	 * Search and replace URLs
	 *
	 * Runs on the local install: the source database on a push, the imported
	 * one on a pull.
	 */
	private function replace_urls( Transfer $transfer, string $from_url, string $to_url ): void {
		if ( $from_url === $to_url ) {
			$this->reporter->warning( 'Home URLs are the same, skipping search-replace' );
			return;
		}

		$source = $transfer->source();

		// Listed on the source side, whose database always matches its own
		// configuration at this point. Null when not a multisite.
		$site_urls = $source->site_urls();

		// Resolved on the source side too: `db prefix` needs a loaded WordPress,
		// which the destination cannot provide until domains are fully replaced.
		$replacements = UrlReplacements::between( $from_url, $to_url, $site_urls, fn(): string => $source->base_prefix() );

		foreach ( $replacements->skipped as $site_url ) {
			$this->reporter->warning( "Site {$site_url} uses a custom mapped domain, skipping its URL replacement" );
		}

		$database = new Database( $transfer->local );
		$this->reporter->step(
			$transfer->local->stage,
			"Replace URLs: {$from_url} → {$to_url}",
			function () use ( $database, $replacements ): void {
				$counts = [];
				foreach ( $replacements->operations as $replacement ) {
					$counts[] = $database->search_replace( $replacement );
				}

				// Not told in a dry run, nothing ran.
				if ( [] !== $counts && ! in_array( null, $counts, true ) ) {
					$total = array_sum( $counts );
					$this->reporter->note( 1 === $total ? '1 replacement' : Number::format( $total ) . ' replacements' );
				}
			}
		);
	}
}
