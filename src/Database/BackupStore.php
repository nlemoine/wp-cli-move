<?php

namespace n5s\WpCliMove\Database;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\Stage;

/**
 * Where database backups are stored, and how they are named
 *
 * In a directory of the local install, as
 * `<UTC date>_<stage slug>_before-<reason>.sql[.gz]`: the date first, so
 * that files sort chronologically.
 */
final class BackupStore {

	private const DATE_FORMAT = 'Y-m-d_H-i-s';

	/**
	 * @param Installation $local The install `wp move` runs in, which stores the backups.
	 * @param string $directory Absolute path of the directory backups are stored in.
	 */
	public function __construct(
		private readonly Installation $local,
		private readonly string $directory,
	) {
	}

	/**
	 * Back up the database of an installation
	 *
	 * @param Installation $installation
	 * @param BackupReason $reason
	 * @param bool $compress Gzip the backup file.
	 * @param Stage|null $source The stage pulled from, required for a pull only.
	 * @throws ProcessFailedException
	 * @throws InvalidArgumentException When the source does not match the reason.
	 */
	public function create( Installation $installation, BackupReason $reason, bool $compress, ?Stage $source = null ): Backup {
		if ( ( BackupReason::Pull === $reason ) !== ( null !== $source ) ) {
			throw new InvalidArgumentException( 'The stage pulled from is required for a backup before a pull, and only for it.' );
		}

		$date = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$file = sprintf(
			'%s_%s_before-%s%s.sql%s',
			$date->format( self::DATE_FORMAT ),
			$installation->stage->slug(),
			$reason->value,
			null !== $source ? '-from-' . $source->slug() : '',
			$compress ? '.gz' : ''
		);
		$dump = new Dump( $this->directory . '/' . $file, $compress );

		$this->prepare_directory();
		( new Database( $installation ) )->export( $this->local, $dump );

		return new Backup( $installation->stage->name, $reason, $date, $dump, $source?->name );
	}

	/**
	 * Create the directory when it does not exist, with a `.gitignore` keeping its dumps out of the repository
	 *
	 * An existing directory is left as it is: it may be outside the repository.
	 *
	 * @throws ProcessFailedException
	 */
	private function prepare_directory(): void {
		// Backups are stored on the machine `wp move` runs on: the directory can be checked directly.
		if ( is_dir( $this->directory ) ) {
			return;
		}

		// Written through the installation, not by PHP: a dry run lists them instead.
		$this->local->exec( 'mkdir', '-p ' . escapeshellarg( $this->directory ) );
		$this->local->exec( 'printf', "'*\\n' > " . escapeshellarg( $this->directory . '/.gitignore' ) );
	}
}
