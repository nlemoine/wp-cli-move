<?php

namespace n5s\WpCliMove\Database;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A backup of the database of a stage, stored on the local install
 *
 * Its file name is a contract, read back by the restore command:
 * `<UTC date>_<stage slug>_before-<reason>.sql[.gz]`, the reason being
 * `pull-from-<source slug>`, `push` or `restore`. Backups written by 0.x are
 * named `<stage slug>-backup_<UTC date>.sql[.gz]` and carry no reason.
 */
final readonly class Backup {

	private const DATE_FORMAT = 'Y-m-d_H-i-s';

	/**
	 * The current name. Slugs hold the characters of an alias name, its `@`
	 * aside. They are greedy: an alias name holding `_before-` is still read whole.
	 */
	private const NAME_PATTERN = '/^(?<date>\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2})_(?<stage>[A-Za-z0-9._-]+)_before-(?:(?<reason>push|restore)|pull-from-(?<source>[A-Za-z0-9._-]+))\.sql(?<gz>\.gz)?$/D';

	/**
	 * The name of 0.x.
	 */
	private const LEGACY_NAME_PATTERN = '/^(?<stage>[A-Za-z0-9._-]+)-backup_(?<date>\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2})\.sql(?<gz>\.gz)?$/D';

	/**
	 * @param string $stage Name of the stage backed up, e.g. `@prod`.
	 * @param BackupReason|null $reason What it was taken before, null for a
	 *                                  backup written by 0.x, whose name does not say.
	 * @param DateTimeImmutable $date When it was taken (UTC).
	 * @param Dump $dump
	 * @param string|null $source Name of the stage pulled from, e.g. `@prod`,
	 *                            for a backup taken before a pull.
	 */
	public function __construct(
		public string $stage,
		public ?BackupReason $reason,
		public DateTimeImmutable $date,
		public Dump $dump,
		public ?string $source = null,
	) {
	}

	/**
	 * The name of the file of a backup
	 *
	 * @param string $stage_slug The stage backed up, without its `@`.
	 * @param BackupReason $reason
	 * @param DateTimeImmutable $date In UTC.
	 * @param bool $compressed
	 * @param string|null $source_slug The stage pulled from, without its `@`.
	 */
	public static function file_name( string $stage_slug, BackupReason $reason, DateTimeImmutable $date, bool $compressed, ?string $source_slug = null ): string {
		return sprintf(
			'%s_%s_before-%s%s.sql%s',
			$date->format( self::DATE_FORMAT ),
			$stage_slug,
			$reason->value,
			null !== $source_slug ? '-from-' . $source_slug : '',
			$compressed ? '.gz' : ''
		);
	}

	/**
	 * Read a backup back from the name of its file
	 *
	 * Both the current name and the one of 0.x are understood.
	 *
	 * @param string $path
	 * @return self|null Null when the name is not the one of a backup.
	 */
	public static function from_path( string $path ): ?self {
		$file_name = basename( $path );

		if ( 1 === preg_match( self::NAME_PATTERN, $file_name, $matches, PREG_UNMATCHED_AS_NULL ) ) {
			$reason = null !== $matches['reason'] ? BackupReason::from( $matches['reason'] ) : BackupReason::Pull;
			$source = null !== $matches['source'] ? '@' . $matches['source'] : null;

			return self::from_name_parts( $path, (string) $matches['stage'], (string) $matches['date'], null !== $matches['gz'], $reason, $source );
		}

		if ( 1 === preg_match( self::LEGACY_NAME_PATTERN, $file_name, $matches, PREG_UNMATCHED_AS_NULL ) ) {
			return self::from_name_parts( $path, (string) $matches['stage'], (string) $matches['date'], null !== $matches['gz'] );
		}

		return null;
	}

	/**
	 * @return self|null Null when the date does not exist (e.g. a 13th month).
	 */
	private static function from_name_parts( string $path, string $stage_slug, string $date, bool $compressed, ?BackupReason $reason = null, ?string $source = null ): ?self {
		$parsed_date = DateTimeImmutable::createFromFormat( '!' . self::DATE_FORMAT, $date, new DateTimeZone( 'UTC' ) );
		if ( false === $parsed_date || $parsed_date->format( self::DATE_FORMAT ) !== $date ) {
			return null;
		}

		return new self( '@' . $stage_slug, $reason, $parsed_date, new Dump( $path, $compressed ), $source );
	}
}
