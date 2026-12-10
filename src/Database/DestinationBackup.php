<?php

namespace n5s\WpCliMove\Database;

use n5s\WpCliMove\Output\FilePath;
use n5s\WpCliMove\Output\FileSize;
use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\Stage;

/**
 * Backs up a database about to be overwritten, or creates it when it does not exist
 *
 * The first step of a pull, a push and a restore.
 */
final class DestinationBackup {

	/**
	 * @param Reporter $reporter
	 * @param BackupStore $backups
	 * @param bool $compress Gzip the backup file.
	 */
	public function __construct(
		private readonly Reporter $reporter,
		private readonly BackupStore $backups,
		private readonly bool $compress,
	) {
	}

	/**
	 * @param Installation $destination The install whose database is about to be overwritten.
	 * @param BackupReason $reason
	 * @param Stage|null $source The stage pulled from, for a pull only.
	 * @return Backup|null The backup taken, null when the database was created instead.
	 * @throws ProcessFailedException
	 */
	public function run( Installation $destination, BackupReason $reason, ?Stage $source = null ): ?Backup {
		$database = new Database( $destination );

		if ( ! $database->exists() ) {
			$this->reporter->step(
				$destination->stage,
				"Create the {$destination->stage->name} database",
				function () use ( $database, $destination ): void {
					$database->create();
					$this->reporter->note( "No database on {$destination->stage->name} yet, nothing to back up." );
				}
			);
			return null;
		}

		return $this->reporter->step(
			$destination->stage,
			"Back up the {$destination->stage->name} database",
			function () use ( $destination, $reason, $source ): Backup {
				$backup = $this->backups->create( $destination, $reason, $this->compress, $source );

				// Backups are stored on the machine `wp move` runs on: the file
				// can be read directly. There is none in a dry run, nothing to
				// tell then.
				$path = $backup->dump->path;
				$size = is_file( $path ) ? filesize( $path ) : false;
				if ( false !== $size ) {
					$this->reporter->note( sprintf( '%s (%s)', FilePath::relative_to( $path, (string) getcwd() ), FileSize::format( $size ) ) );
				}

				return $backup;
			}
		);
	}

	/**
	 * Remove the backups of the stage beyond `move.backups.keep`
	 *
	 * Only once the pull, the push or the restore went through: after a
	 * failure, the older backup may be the last good one, the new one being
	 * of a database left half imported. A failed removal is only reported.
	 *
	 * @param Backup|null $backup The backup {@see run()} took, null when there was none.
	 * @param Stage $local The stage holding the backups.
	 * @param Dump|null $restored The backup a restore imported: never removed with the older ones.
	 */
	public function remove_older_backups( ?Backup $backup, Stage $local, ?Dump $restored = null ): void {
		if ( null === $backup ) {
			return;
		}

		$older = $this->backups->get_backups_beyond_limit( $backup, $restored?->path );
		if ( [] === $older ) {
			return;
		}

		$count = count( $older );
		$this->reporter->step(
			$local,
			sprintf( 'Remove %s of %s', 1 === $count ? 'an older backup' : "{$count} older backups", $backup->stage ),
			function () use ( $older ): void {
				foreach ( $older as $older_backup ) {
					try {
						$this->backups->remove( $older_backup );
					} catch ( ProcessFailedException $e ) {
						$this->reporter->warning( sprintf( 'Could not remove the older backup %s: %s', basename( $older_backup->dump->path ), $e->get_process_result()->stderr ) );
					}
				}
			}
		);
	}
}
