<?php

namespace n5s\WpCliMove\Database;

use DateTimeImmutable;
use DateTimeZone;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;

/**
 * Where database backups are stored, and how they are named
 *
 * At the root of the local install: `<slug>-backup_<UTC date>.sql[.gz]`.
 */
final class BackupStore {

	private const DATE_FORMAT = 'Y-m-d_H-i-s';

	/**
	 * @param Installation $local The install `wp move` runs in, which stores the backups.
	 */
	public function __construct(
		private readonly Installation $local,
	) {
	}

	/**
	 * Back up the database of an installation
	 *
	 * @param Installation $installation
	 * @param bool $compress Gzip the backup file.
	 * @throws ProcessFailedException
	 */
	public function create( Installation $installation, bool $compress ): Backup {
		$date = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$file = sprintf( '%s-backup_%s.sql%s', $installation->stage->slug(), $date->format( self::DATE_FORMAT ), $compress ? '.gz' : '' );
		$dump = new Dump( $this->local->path_to( $file ), $compress );

		( new Database( $installation ) )->export( $this->local, $dump );

		return new Backup( $installation->stage->name, $date, $dump );
	}
}
