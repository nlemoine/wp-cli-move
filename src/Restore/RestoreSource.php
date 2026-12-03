<?php

namespace n5s\WpCliMove\Restore;

use InvalidArgumentException;
use n5s\WpCliMove\Database\Backup;
use n5s\WpCliMove\Database\Dump;

/**
 * The dump a restore reads, and the stage it is restored into
 *
 * The backup decides the stage: a file whose name tells its stage is
 * restored into that stage, the alias given can only confirm it.
 */
final readonly class RestoreSource {

	/**
	 * @param Dump $dump A file of the machine `wp move` runs on.
	 * @param string $stage Name of the stage to restore, e.g. `@prod`.
	 */
	public function __construct(
		public Dump $dump,
		public string $stage,
	) {
	}

	/**
	 * A backup chosen among the ones of the backups directory
	 */
	public static function from_backup( Backup $backup ): self {
		return new self( $backup->dump, $backup->stage );
	}

	/**
	 * A file given on the command line
	 *
	 * @param string $file As given: relative to the current directory or
	 *                     absolute, else a file of the backups directory.
	 * @param string|null $stage_name The alias given, e.g. `@prod`. Required when
	 *                                the file name does not tell the stage.
	 * @param string $backups_directory
	 * @throws InvalidArgumentException When the file cannot be restored, or not into that stage.
	 */
	public static function from_file( string $file, ?string $stage_name, string $backups_directory ): self {
		$file_name = basename( $file );
		if ( ! str_ends_with( $file_name, '.sql' ) && ! str_ends_with( $file_name, '.sql.gz' ) ) {
			throw new InvalidArgumentException( sprintf( '%s is not a database dump: a .sql or .sql.gz file is expected.', $file ) );
		}

		$path = self::locate( $file, $backups_directory );

		$backup = Backup::from_path( $path );
		if ( null === $backup ) {
			if ( null === $stage_name ) {
				throw new InvalidArgumentException( sprintf( '%s does not tell which stage it is a backup of: give the alias to restore it into.', $file_name ) );
			}

			return new self( new Dump( $path, str_ends_with( $path, '.gz' ) ), $stage_name );
		}

		if ( null !== $stage_name && $stage_name !== $backup->stage ) {
			throw new InvalidArgumentException( sprintf( '%s is a backup of %s, not of %s.', $file_name, $backup->stage, $stage_name ) );
		}

		return self::from_backup( $backup );
	}

	/**
	 * Find a file, as given first, then in the backups directory
	 *
	 * @return string Its absolute path.
	 * @throws InvalidArgumentException When it is in neither place.
	 */
	private static function locate( string $file, string $backups_directory ): string {
		$candidates = [ $file ];
		if ( ! str_starts_with( $file, '/' ) ) {
			$candidates[] = $backups_directory . '/' . $file;
		}

		foreach ( $candidates as $candidate ) {
			// Absolute, so that the commands listed name the file wherever they are run from.
			$path = is_file( $candidate ) ? realpath( $candidate ) : false;
			if ( false !== $path ) {
				return $path;
			}
		}

		throw new InvalidArgumentException( sprintf( 'File %s not found, neither from the current directory nor in %s.', $file, $backups_directory ) );
	}
}
