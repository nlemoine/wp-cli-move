<?php

namespace n5s\WpCliMove\Restore;

use n5s\WpCliMove\Database\BackupReason;
use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Database\Database;
use n5s\WpCliMove\Database\DestinationBackup;
use n5s\WpCliMove\Database\Dump;
use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;
use RuntimeException;

/**
 * Restores a database dump stored on the machine `wp move` runs on into a stage
 *
 * A backup holds the URLs of its own stage: nothing is replaced. Failures
 * are thrown, nothing here may exit.
 */
final class DatabaseRestore {

	private readonly DestinationBackup $destination_backup;

	/**
	 * @param Reporter $reporter
	 * @param Installation $local The install `wp move` runs in, which holds the dump.
	 * @param BackupStore $backups Where the database is backed up before it is overwritten.
	 */
	public function __construct(
		private readonly Reporter $reporter,
		private readonly Installation $local,
		BackupStore $backups,
	) {
		// Always compressed: the command has no `--disable-compress`.
		$this->destination_backup = new DestinationBackup( $reporter, $backups, true );
	}

	/**
	 * @param Installation $installation The install whose database is restored.
	 * @param Dump $dump A file of the machine `wp move` runs on.
	 * @throws ProcessFailedException
	 * @throws RuntimeException When a compressed dump is damaged.
	 */
	public function run( Installation $installation, Dump $dump ): void {
		if ( $dump->compressed ) {
			$this->assert_intact( $dump );
		}

		$backup = $this->destination_backup->run( $installation, BackupReason::Restore );

		if ( $installation->stage->current ) {
			$this->import_locally( $installation, $dump );
		} else {
			$this->upload_and_import( $installation, $dump );
		}

		$this->destination_backup->remove_older_backups( $backup, $this->local->stage, $dump );
	}

	/**
	 * Import into the install `wp move` runs in
	 *
	 * `wp db import` reads plain SQL only: a compressed dump is extracted first.
	 */
	private function import_locally( Installation $installation, Dump $dump ): void {
		$this->reporter->step(
			$installation->stage,
			"Import the backup into {$installation->stage->name}",
			function () use ( $installation, $dump ): void {
				$database = new Database( $installation );
				if ( ! $dump->compressed ) {
					$database->import( $dump );
					return;
				}

				$temporary_dump = Dump::temporary( $installation );
				try {
					$installation->exec( 'gzip', '-dc ' . escapeshellarg( $dump->path ) . $installation->stage->connection->write_to( $temporary_dump->path ) );
					$database->import( $temporary_dump );
				} catch ( ProcessFailedException $e ) {
					// Only an extracted copy, maybe partial: the backup is still there.
					$this->try_remove( $installation, $temporary_dump, true );
					throw $e;
				}

				$this->try_remove( $installation, $temporary_dump );
			}
		);
	}

	/**
	 * Stream the dump to a temporary file of the stage, then import it there
	 */
	private function upload_and_import( Installation $installation, Dump $dump ): void {
		$temporary_dump = Dump::temporary( $installation );

		$this->reporter->step(
			$installation->stage,
			"Upload the backup to {$installation->stage->name}",
			function () use ( $installation, $dump, $temporary_dump ): void {
				$file = escapeshellarg( $dump->path );
				// Compressed for the transfer only: stored as plain SQL for `wp db import`.
				$upload = $installation->stage->connection->write_to( $temporary_dump->path, true );

				try {
					if ( $dump->compressed ) {
						$this->local->exec( 'gzip', '-dc ' . $file . $upload );
					} else {
						$this->local->exec( 'cat', $file . $upload );
					}
				} catch ( ProcessFailedException $e ) {
					// A partial file may have been written.
					$this->try_remove( $installation, $temporary_dump, true );
					throw $e;
				}
			}
		);

		$this->reporter->step(
			$installation->stage,
			"Import the backup into {$installation->stage->name}",
			function () use ( $installation, $temporary_dump ): void {
				try {
					( new Database( $installation ) )->import( $temporary_dump );
				} catch ( ProcessFailedException $e ) {
					// A database dump must not stay in a remote web root.
					$this->try_remove( $installation, $temporary_dump, true );
					throw $e;
				}

				// Not only a warning: a database dump must not stay in a remote web root unnoticed.
				$installation->remove( $temporary_dump->path );
			}
		);
	}

	/**
	 * Refuse a compressed backup that is truncated or damaged
	 *
	 * Before anything is written. The upload to another stage pipes it
	 * (`gzip -dc | gzip -9 | ssh`), which returns the exit code of ssh: a
	 * damaged file would arrive cut short, and be imported.
	 *
	 * @throws RuntimeException
	 */
	private function assert_intact( Dump $dump ): void {
		try {
			$this->local->exec( 'gzip', '-t ' . escapeshellarg( $dump->path ), Effect::Read );
		} catch ( ProcessFailedException $e ) {
			throw new RuntimeException( sprintf( 'The backup %s is damaged, nothing was restored: %s', basename( $dump->path ), trim( $e->get_process_result()->stderr ) ), 0, $e );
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
			// The file name alone, as for a pull: temporary dumps are at the root of the stage.
			$this->reporter->warning( sprintf( 'Could not remove %s on %s: %s', basename( $dump->path ), $installation->stage->name, $e->get_process_result()->stderr ) );
		}
	}
}
