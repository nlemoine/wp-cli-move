<?php

namespace n5s\WpCliMove\Sync;

use n5s\WpCliMove\Database\Backup;
use n5s\WpCliMove\Database\BackupReason;
use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Database\Database;
use n5s\WpCliMove\Database\Dump;
use n5s\WpCliMove\Database\UrlReplacements;
use n5s\WpCliMove\Output\FileSize;
use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;
use RuntimeException;

/**
 * Pulls or pushes the database
 *
 * Nothing here may exit (e.g. `WP_CLI::error()`): push relies on `finally`
 * to restore the local database. Failures are thrown.
 */
final class DatabaseSync {

	private const TMP_DUMP = 'dump';

	/**
	 * @param Reporter $reporter
	 * @param BackupStore $backups Where the destination database is backed up.
	 * @param string|null $config_url The `url` setting of wp-cli.yml (or `--url`),
	 *                                the home URL of a local install without WordPress yet.
	 * @param bool $compress Compress backups, and the dump on its way to a remote.
	 */
	public function __construct(
		private readonly Reporter $reporter,
		private readonly BackupStore $backups,
		private readonly ?string $config_url,
		private readonly bool $compress,
	) {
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

		$this->backup_or_create( $transfer );

		// TODO: compress for transfer
		$dump = $this->temporary_dump( $local );
		$this->reporter->step(
			$remote->stage,
			'Export database',
			function () use ( $remote_db, $local, $dump ): void {
				$remote_db->export( $local, $dump );
			}
		);

		$this->reporter->step(
			$local->stage,
			'Import database',
			function () use ( $local_db, $local, $dump ): void {
				$local_db->import( $dump );
				// Removed before the URL replacement: a temporary file left
				// behind must not stop the pull with the URLs unreplaced.
				$this->try_remove( $local, $dump );
			}
		);

		$this->replace_urls( $transfer, $from_url, $to_url );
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
		$this->backup_or_create( $transfer );

		// Reimported once the remote has its copy.
		$local_dump = $this->temporary_dump( $local );
		$this->reporter->step(
			$local->stage,
			'Export database',
			function () use ( $local_db, $local, $local_dump ): void {
				$local_db->export( $local, $local_dump );
			}
		);

		// The search-replace modifies the local DB: restore it whatever happens.
		// Nothing in the try block may exit (e.g. WP_CLI::error()), that would
		// skip the finally block: failures are thrown instead.
		$pushed = false;
		try {
			$this->replace_urls( $transfer, $from_url, $to_url );

			$remote_dump = $this->temporary_dump( $remote, true );
			$this->reporter->step(
				$remote->stage,
				'Upload database',
				function () use ( $local_db, $remote, $remote_dump ): void {
					try {
						$local_db->export( $remote, $remote_dump, $this->compress );
					} catch ( ProcessFailedException $e ) {
						// A partial file may have been written.
						$this->try_remove( $remote, $remote_dump );
						throw $e;
					}
				}
			);

			$this->reporter->step(
				$remote->stage,
				'Import database',
				function () use ( $remote_db, $remote, $remote_dump ): void {
					$remote_db->import( $remote_dump );
					$remote->remove( $remote_dump->path );
				}
			);
			$pushed = true;
		} finally {
			$this->restore_local( $transfer, $local_dump, $pushed );
		}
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
	 */
	private function backup_or_create( Transfer $transfer ): void {
		$destination = $transfer->destination();
		$database    = new Database( $destination );

		if ( ! $database->exists() ) {
			$this->reporter->note( "The database of {$destination->stage->name} does not exist yet, nothing to back up: creating it." );
			$this->reporter->step(
				$destination->stage,
				'Create database',
				function () use ( $database ): void {
					$database->create();
				}
			);
			return;
		}

		$backup = $this->reporter->step(
			$destination->stage,
			'Back up database',
			fn(): Backup => Direction::Pull === $transfer->direction
				? $this->backups->create( $destination, BackupReason::Pull, $this->compress, $transfer->remote->stage )
				: $this->backups->create( $destination, BackupReason::Push, $this->compress )
		);

		// Backups are stored on the machine `wp move` runs on: the file can be
		// read directly. There is none in a dry run, nothing to tell then.
		$path = $backup->dump->path;
		$size = is_file( $path ) ? filesize( $path ) : false;
		if ( false !== $size ) {
			$this->reporter->note( sprintf( '%s (%s)', $path, FileSize::format( $size ) ) );
		}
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
				'Restore database',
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
	 */
	private function try_remove( Installation $installation, Dump $dump ): void {
		try {
			$installation->remove( $dump->path );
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
				foreach ( $replacements->operations as $replacement ) {
					$database->search_replace( $replacement );
				}
			}
		);
	}

	/**
	 * A temporary dump at the root of an installation
	 *
	 * @param Installation $installation
	 * @param bool $randomize Suffix the name with a random hash.
	 */
	private function temporary_dump( Installation $installation, bool $randomize = false ): Dump {
		return new Dump( $installation->path_to( sprintf( '%s%s.sql', self::TMP_DUMP, $randomize ? '-' . $this->random_hash() : '' ) ) );
	}

	/**
	 * Get random hash
	 */
	private function random_hash(): string {
		return substr( hash( 'xxh3', random_bytes( 256 ) ), 0, 7 );
	}
}
