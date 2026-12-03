<?php

namespace n5s\WpCliMove\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use n5s\WpCliMove\Database\Backup;
use n5s\WpCliMove\Database\BackupReason;
use n5s\WpCliMove\Database\Dump;
use n5s\WpCliMove\Restore\RestoreSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which file a restore reads, and which stage it goes to.
 */
final class RestoreSourceTest extends TestCase {

	private const BACKUP = '2026-12-03_11-41-48_prod_before-push.sql.gz';

	/**
	 * A project root holding a backups directory, removed after each test.
	 */
	private string $root;

	private string $backups_directory;

	private string $previous_directory;

	protected function setUp(): void {
		$this->root              = (string) realpath( sys_get_temp_dir() ) . '/wp-move-restore-' . bin2hex( random_bytes( 4 ) );
		$this->backups_directory = "{$this->root}/backups";
		mkdir( $this->backups_directory, 0777, true );
		$this->previous_directory = (string) getcwd();
		chdir( $this->root );
	}

	protected function tearDown(): void {
		chdir( $this->previous_directory );
		foreach ( [ $this->backups_directory, $this->root ] as $directory ) {
			foreach ( scandir( $directory ) ?: [] as $file_name ) {
				$path = "{$directory}/{$file_name}";
				if ( is_file( $path ) ) {
					unlink( $path );
				} elseif ( ! in_array( $file_name, [ '.', '..', 'backups' ], true ) ) {
					rmdir( $path );
				}
			}
			rmdir( $directory );
		}
	}

	public function test_a_backup_chosen_in_the_menu_goes_to_its_stage(): void {
		$dump   = new Dump( "{$this->backups_directory}/" . self::BACKUP, true );
		$source = RestoreSource::from_backup( new Backup( '@prod', BackupReason::Push, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $dump ) );

		$this->assertSame( $dump, $source->dump );
		$this->assertSame( '@prod', $source->stage );
	}

	/**
	 * @return iterable<string, array{string, string, string|null, string, string, bool}>
	 */
	public static function file_provider(): iterable {
		yield 'a backup of the backups directory, by name' => [ 'backups/' . self::BACKUP, self::BACKUP, null, '@prod', 'backups/' . self::BACKUP, true ];
		yield 'a backup, by relative path' => [ 'backups/' . self::BACKUP, 'backups/' . self::BACKUP, null, '@prod', 'backups/' . self::BACKUP, true ];
		yield 'a backup, by absolute path' => [ 'backups/' . self::BACKUP, '<ROOT>/backups/' . self::BACKUP, null, '@prod', 'backups/' . self::BACKUP, true ];
		yield 'a backup and its own stage' => [ 'backups/' . self::BACKUP, self::BACKUP, '@prod', '@prod', 'backups/' . self::BACKUP, true ];
		yield 'a local backup before a pull' => [ 'backups/2026-12-03_11-41-48_local_before-pull-from-prod.sql', '2026-12-03_11-41-48_local_before-pull-from-prod.sql', null, '@local', 'backups/2026-12-03_11-41-48_local_before-pull-from-prod.sql', false ];
		yield 'a backup of 0.x at the project root' => [ 'prod-backup_2026-12-03_11-41-48.sql.gz', 'prod-backup_2026-12-03_11-41-48.sql.gz', null, '@prod', 'prod-backup_2026-12-03_11-41-48.sql.gz', true ];
		yield 'a backup of 0.x and its own stage' => [ 'local-backup_2026-12-03_11-41-48.sql', 'local-backup_2026-12-03_11-41-48.sql', '@local', '@local', 'local-backup_2026-12-03_11-41-48.sql', false ];
		yield 'any dump and an alias' => [ 'dump.sql', 'dump.sql', '@staging', '@staging', 'dump.sql', false ];
		yield 'any compressed dump and an alias' => [ 'export.sql.gz', '<ROOT>/export.sql.gz', '@local', '@local', 'export.sql.gz', true ];
		yield 'any dump of the backups directory and an alias' => [ 'backups/manual.sql', 'manual.sql', '@prod', '@prod', 'backups/manual.sql', false ];
		// As given first: the backups directory only when the path is not found.
		yield 'a file of the current directory before the backups directory' => [ 'manual.sql', 'manual.sql', '@prod', '@prod', 'manual.sql', false ];
	}

	/**
	 * @dataProvider file_provider
	 *
	 * @param string $existing File written, relative to the project root.
	 * @param string $file As given to --file, `<ROOT>` standing for the project root.
	 * @param string|null $stage_name The alias given.
	 * @param string $stage The stage restored.
	 * @param string $path Path of the dump, relative to the project root.
	 * @param bool $compressed
	 */
	#[DataProvider( 'file_provider' )]
	public function test_a_file_given( string $existing, string $file, ?string $stage_name, string $stage, string $path, bool $compressed ): void {
		file_put_contents( "{$this->root}/{$existing}", 'x' );
		if ( 'manual.sql' === $existing ) {
			file_put_contents( "{$this->backups_directory}/manual.sql", 'x' );
		}

		$source = RestoreSource::from_file( str_replace( '<ROOT>', $this->root, $file ), $stage_name, $this->backups_directory );

		$this->assertSame( $stage, $source->stage );
		$this->assertSame( "{$this->root}/{$path}", $source->dump->path );
		$this->assertSame( $compressed, $source->dump->compressed );
	}

	/**
	 * @return iterable<string, array{string|null, string, string|null, string}>
	 */
	public static function refused_file_provider(): iterable {
		yield 'a backup of another stage' => [
			'backups/' . self::BACKUP,
			self::BACKUP,
			'@staging',
			self::BACKUP . ' is a backup of @prod, not of @staging.',
		];
		yield 'a backup of 0.x of another stage' => [
			'prod-backup_2026-12-03_11-41-48.sql.gz',
			'prod-backup_2026-12-03_11-41-48.sql.gz',
			'@local',
			'prod-backup_2026-12-03_11-41-48.sql.gz is a backup of @prod, not of @local.',
		];
		yield 'any dump without alias' => [
			'backups/manual.sql.gz',
			'manual.sql.gz',
			null,
			'manual.sql.gz does not tell which stage it is a backup of: give the alias to restore it into.',
		];
		yield 'a file found nowhere' => [
			null,
			'missing.sql',
			'@prod',
			'File missing.sql not found, neither from the current directory nor in <ROOT>/backups.',
		];
		yield 'an absolute path is not looked up in the backups directory' => [
			'backups/' . self::BACKUP,
			'/elsewhere/' . self::BACKUP,
			null,
			'File /elsewhere/' . self::BACKUP . ' not found, neither from the current directory nor in <ROOT>/backups.',
		];
		yield 'a directory' => [
			'backups.sql/',
			'backups.sql',
			'@prod',
			'File backups.sql not found, neither from the current directory nor in <ROOT>/backups.',
		];
		yield 'neither .sql nor .sql.gz' => [
			'backups/export.zip',
			'export.zip',
			'@prod',
			'export.zip is not a database dump: a .sql or .sql.gz file is expected.',
		];
		yield 'a gzip of something else' => [
			'backups/uploads.tar.gz',
			'uploads.tar.gz',
			'@prod',
			'uploads.tar.gz is not a database dump: a .sql or .sql.gz file is expected.',
		];
	}

	/**
	 * @dataProvider refused_file_provider
	 *
	 * @param string|null $existing File written, relative to the project root.
	 * @param string $file As given to --file.
	 * @param string|null $stage_name The alias given.
	 * @param string $message `<ROOT>` standing for the project root.
	 */
	#[DataProvider( 'refused_file_provider' )]
	public function test_a_file_refused( ?string $existing, string $file, ?string $stage_name, string $message ): void {
		if ( null !== $existing && str_ends_with( $existing, '/' ) ) {
			mkdir( "{$this->root}/{$existing}" );
		} elseif ( null !== $existing ) {
			file_put_contents( "{$this->root}/{$existing}", 'x' );
		}

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( str_replace( '<ROOT>', $this->root, $message ) );

		RestoreSource::from_file( $file, $stage_name, $this->backups_directory );
	}
}
