<?php

namespace n5s\WpCliMove\Database;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\Stage;

/**
 * Where database backups are stored
 *
 * In a directory of the local install, named as {@see Backup::file_name()}
 * says: the date first, so that files sort chronologically.
 */
final class BackupStore {

	/**
	 * @param Installation $local The install `wp move` runs in, which stores the backups.
	 * @param string $directory Absolute path of the directory backups are stored in.
	 * @param int|null $keep How many backups of each stage are kept, null for all of them.
	 */
	public function __construct(
		private readonly Installation $local,
		private readonly string $directory,
		private readonly ?int $keep = null,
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
		$file = Backup::file_name( $installation->stage->slug(), $reason, $date, $compress, $source?->slug() );
		$dump = new Dump( $this->directory . '/' . $file, $compress );

		// Written under a name no backup has (`….sql.part[.gz]`), renamed
		// once complete: an export cut short by an interruption, which no
		// catch sees, must not pass for a backup.
		$partial = new Dump( $this->directory . '/' . self::partial_name( $file ), $compress );

		$this->prepare_directory();
		try {
			( new Database( $installation ) )->export( $this->local, $partial );
		} catch ( ProcessFailedException $e ) {
			try {
				$this->local->remove( $partial->get_uncompressed_path(), true );
			} catch ( ProcessFailedException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- It cannot be removed: the failure of the export is what is reported.
			}

			throw $e;
		}

		$this->local->exec( 'mv', escapeshellarg( $partial->path ) . ' ' . escapeshellarg( $dump->path ) );

		return new Backup( $installation->stage->name, $reason, $date, $dump, $source?->name );
	}

	/**
	 * The backups of the directory, newest first
	 *
	 * Only files named as this version names them: other files, backups of
	 * 0.x included, are left out.
	 *
	 * @param string|null $stage_name Only the backups of this stage, e.g. `@prod`.
	 * @return list<Backup>
	 */
	public function get_backups( ?string $stage_name = null ): array {
		// Backups are stored on the machine `wp move` runs on: the directory can be read directly.
		$file_names = is_dir( $this->directory ) ? scandir( $this->directory ) : false;
		if ( false === $file_names ) {
			return [];
		}

		$backups = [];
		foreach ( $file_names as $file_name ) {
			$path   = $this->directory . '/' . $file_name;
			$backup = Backup::from_path( $path );
			if ( null === $backup || null === $backup->reason || ! is_file( $path ) ) {
				continue;
			}

			if ( null !== $stage_name && $backup->stage !== $stage_name ) {
				continue;
			}

			$backups[] = $backup;
		}

		// Two backups of the same second keep the order of their names.
		usort(
			$backups,
			fn( Backup $first, Backup $second ): int => [ $second->date, $second->dump->path ] <=> [ $first->date, $first->dump->path ]
		);

		return $backups;
	}

	/**
	 * The backups of a stage beyond the number kept, oldest last
	 *
	 * Counted with the backup just taken, which a dry run did not write.
	 * A backup dated after it (another machine, a clock set wrong) is
	 * neither counted nor removed: it would push every real backup out.
	 *
	 * @param Backup $created The backup just taken, always kept.
	 * @param string|null $kept_path A backup about to be restored, never removed.
	 * @return list<Backup>
	 */
	public function get_backups_beyond_limit( Backup $created, ?string $kept_path = null ): array {
		if ( null === $this->keep ) {
			return [];
		}

		// Compared once resolved: `--file` gives a real path, the directory
		// may be written `../backups` or go through a link.
		$kept  = array_filter( [ self::real_path( $created->dump->path ), null === $kept_path ? null : self::real_path( $kept_path ) ] );
		$older = array_values(
			array_filter(
				$this->get_backups( $created->stage ),
				fn( Backup $backup ): bool => $backup->date <= $created->date && ! in_array( self::real_path( $backup->dump->path ), $kept, true )
			)
		);

		return array_slice( $older, $this->keep - 1 );
	}

	/**
	 * The path with links and `..` resolved, as written when the file does not exist (a dry run)
	 */
	private static function real_path( string $path ): string {
		$real_path = realpath( $path );
		if ( false !== $real_path ) {
			return $real_path;
		}

		$directory = realpath( dirname( $path ) );

		return false === $directory ? $path : $directory . '/' . basename( $path );
	}

	/**
	 * `<name>.sql.part` or `<name>.sql.part.gz`, which no backup name matches
	 */
	private static function partial_name( string $file ): string {
		return str_ends_with( $file, '.gz' ) ? substr( $file, 0, -3 ) . '.part.gz' : $file . '.part';
	}

	/**
	 * Remove a backup file
	 *
	 * @throws ProcessFailedException
	 */
	public function remove( Backup $backup ): void {
		// Through the installation, not by PHP: a dry run lists it instead.
		$this->local->remove( $backup->dump->path );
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
