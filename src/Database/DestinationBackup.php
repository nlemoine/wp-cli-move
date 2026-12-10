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
	 * @param Dump|null $restored The backup a restore is about to import: never removed with the older ones.
	 * @throws ProcessFailedException
	 */
	public function run( Installation $destination, BackupReason $reason, ?Stage $source = null, ?Dump $restored = null ): void {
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
			return;
		}

		$this->reporter->step(
			$destination->stage,
			"Back up the {$destination->stage->name} database",
			function () use ( $destination, $reason, $source, $restored ): void {
				$backup  = $this->backups->create( $destination, $reason, $this->compress, $source );
				$removed = $this->remove_older_backups( $backup, $restored );

				// Backups are stored on the machine `wp move` runs on: the file
				// can be read directly. There is none in a dry run, nothing to
				// tell then.
				$path = $backup->dump->path;
				$size = is_file( $path ) ? filesize( $path ) : false;
				if ( false !== $size ) {
					$note = sprintf( '%s (%s)', FilePath::relative_to( $path, (string) getcwd() ), FileSize::format( $size ) );
					if ( $removed > 0 ) {
						$note .= 1 === $removed ? ', 1 older backup removed' : ", {$removed} older backups removed";
					}

					$this->reporter->note( $note );
				}
			}
		);
	}

	/**
	 * Remove the backups of the stage beyond `move.backups.keep`
	 *
	 * Once the new backup is written. A failure is only reported: the backup
	 * that matters, the new one, is there.
	 *
	 * @return int How many were removed.
	 */
	private function remove_older_backups( Backup $backup, ?Dump $restored ): int {
		$removed = 0;
		foreach ( $this->backups->get_backups_beyond_limit( $backup, $restored?->path ) as $older ) {
			try {
				$this->backups->remove( $older );
				++$removed;
			} catch ( ProcessFailedException $e ) {
				$this->reporter->warning( sprintf( 'Could not remove the older backup %s: %s', basename( $older->dump->path ), $e->get_process_result()->stderr ) );
			}
		}

		return $removed;
	}
}
