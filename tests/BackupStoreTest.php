<?php

namespace n5s\WpCliMove\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use n5s\WpCliMove\Database\Backup;
use n5s\WpCliMove\Database\BackupReason;
use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for BackupStore.
 */
final class BackupStoreTest extends TestCase {

	private const EXPORT = "wp db export --add-drop-table --no-tablespaces='true' --single-transaction --quick --lock-tables='false' --compact='false' --comments='true' -";

	private const DATE = '\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}';

	private RecordingExecutor $executor;

	private Installation $local;

	private Installation $remote;

	/**
	 * An existing directory, removed after each test.
	 */
	private string $directory;

	protected function setUp(): void {
		$this->executor  = new RecordingExecutor();
		$this->local     = new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $this->executor );
		$this->remote    = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ) ), $this->executor );
		$this->directory = sys_get_temp_dir() . '/wp-move-backups-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->directory );
	}

	protected function tearDown(): void {
		foreach ( scandir( $this->directory ) ?: [] as $file_name ) {
			$path = "{$this->directory}/{$file_name}";
			if ( is_file( $path ) ) {
				unlink( $path );
			} elseif ( ! in_array( $file_name, [ '.', '..' ], true ) ) {
				rmdir( $path );
			}
		}
		rmdir( $this->directory );
	}

	public function test_backups_are_listed_newest_first(): void {
		$this->write_files(
			'2026-12-01_09-00-00_prod_before-push.sql.gz',
			'2026-12-03_11-41-48_local_before-pull-from-prod.sql.gz',
			'2026-12-02_10-00-00_staging_before-restore.sql',
			// The same second: the order of their names.
			'2026-12-03_11-41-48_prod_before-push.sql.gz',
		);

		$this->assertSame(
			[
				'2026-12-03_11-41-48_prod_before-push.sql.gz',
				'2026-12-03_11-41-48_local_before-pull-from-prod.sql.gz',
				'2026-12-02_10-00-00_staging_before-restore.sql',
				'2026-12-01_09-00-00_prod_before-push.sql.gz',
			],
			$this->listed( $this->store()->get_backups() )
		);
	}

	public function test_other_files_of_the_directory_are_ignored(): void {
		$this->write_files(
			'2026-12-01_09-00-00_prod_before-push.sql.gz',
			'.gitignore',
			'notes.txt',
			'prod.sql.gz',
			// Backups of 0.x are restored with --file only.
			'prod-backup_2026-12-02_10-00-00.sql.gz',
		);
		mkdir( "{$this->directory}/2026-12-03_11-41-48_prod_before-push.sql" );

		$this->assertSame( [ '2026-12-01_09-00-00_prod_before-push.sql.gz' ], $this->listed( $this->store()->get_backups() ) );
	}

	public function test_the_backups_of_one_stage(): void {
		$this->write_files(
			'2026-12-01_09-00-00_prod_before-push.sql.gz',
			'2026-12-02_10-00-00_local_before-pull-from-prod.sql.gz',
			'2026-12-03_11-41-48_prod_before-restore.sql.gz',
			'2026-12-03_11-41-48_production_before-restore.sql.gz',
		);

		$this->assertSame(
			[ '2026-12-03_11-41-48_prod_before-restore.sql.gz', '2026-12-01_09-00-00_prod_before-push.sql.gz' ],
			$this->listed( $this->store()->get_backups( '@prod' ) )
		);
		$this->assertSame( [ '2026-12-02_10-00-00_local_before-pull-from-prod.sql.gz' ], $this->listed( $this->store()->get_backups( '@local' ) ) );
		$this->assertSame( [], $this->store()->get_backups( '@staging' ) );
	}

	public function test_older_backups_of_the_stage_beyond_the_limit(): void {
		$this->write_files(
			'2026-12-01_09-00-00_local_before-pull-from-prod.sql.gz',
			'2026-12-02_09-00-00_local_before-restore.sql.gz',
			'2026-12-03_09-00-00_local_before-pull-from-prod.sql',
			// Another stage, a backup being written, a backup of 0.x, another file: never counted.
			'2026-11-01_09-00-00_prod_before-push.sql.gz',
			'2026-12-02_10-00-00_local_before-push.sql.part.gz',
			'2026-12-02_11-00-00_local_before-push.sql.part',
			'local-backup_2025-06-01_10-00-00.sql.gz',
			'notes.txt',
		);

		// Not written yet, as in a dry run: counted all the same.
		$created = $this->backup( '2026-12-04_09-00-00_local_before-pull-from-prod.sql.gz' );

		$this->assertSame(
			[
				'2026-12-02_09-00-00_local_before-restore.sql.gz',
				'2026-12-01_09-00-00_local_before-pull-from-prod.sql.gz',
			],
			$this->listed( $this->store( 2 )->get_backups_beyond_limit( $created ) )
		);
		$this->assertSame( [], $this->store()->get_backups_beyond_limit( $created ) );
		$this->assertSame( [], $this->store( 4 )->get_backups_beyond_limit( $created ) );
	}

	public function test_the_backup_written_is_counted_once(): void {
		$this->write_files( '2026-12-01_09-00-00_local_before-push.sql.gz', '2026-12-04_09-00-00_local_before-push.sql.gz' );

		$created = $this->backup( '2026-12-04_09-00-00_local_before-push.sql.gz' );

		$this->assertSame( [ '2026-12-01_09-00-00_local_before-push.sql.gz' ], $this->listed( $this->store( 1 )->get_backups_beyond_limit( $created ) ) );
	}

	public function test_a_backup_dated_after_the_one_taken_is_neither_counted_nor_removed(): void {
		// From a machine whose clock is ahead: sorted first, it would push
		// every real backup out of the number kept.
		$this->write_files( '2027-06-01_09-00-00_local_before-push.sql.gz', '2026-12-01_09-00-00_local_before-push.sql.gz' );

		$created = $this->backup( '2026-12-04_09-00-00_local_before-push.sql.gz' );

		$this->assertSame( [], $this->listed( $this->store( 2 )->get_backups_beyond_limit( $created ) ) );
		$this->assertSame( [ '2026-12-01_09-00-00_local_before-push.sql.gz' ], $this->listed( $this->store( 1 )->get_backups_beyond_limit( $created ) ) );
	}

	public function test_the_backup_being_restored_is_never_beyond_the_limit(): void {
		$this->write_files( '2026-12-01_09-00-00_local_before-push.sql.gz', '2026-12-02_09-00-00_local_before-push.sql.gz' );

		$created = $this->backup( '2026-12-04_09-00-00_local_before-restore.sql.gz' );

		$this->assertSame(
			[ '2026-12-02_09-00-00_local_before-push.sql.gz' ],
			$this->listed( $this->store( 1 )->get_backups_beyond_limit( $created, "{$this->directory}/2026-12-01_09-00-00_local_before-push.sql.gz" ) )
		);
	}

	public function test_the_backup_being_restored_is_found_however_the_directory_is_written(): void {
		$this->write_files( '2026-12-01_09-00-00_local_before-push.sql.gz', '2026-12-02_09-00-00_local_before-push.sql.gz' );

		// As `path: ../backups` gives it, while `--file` gives a real path
		// (the temporary directory of macOS is a link, too).
		$store   = new BackupStore( $this->local, dirname( $this->directory ) . '/../' . basename( dirname( $this->directory ) ) . '/' . basename( $this->directory ), 1 );
		$created = $this->backup( '2026-12-04_09-00-00_local_before-restore.sql.gz' );
		$kept    = (string) realpath( "{$this->directory}/2026-12-01_09-00-00_local_before-push.sql.gz" );

		$this->assertSame( [ '2026-12-02_09-00-00_local_before-push.sql.gz' ], array_map( fn( Backup $backup ): string => basename( $backup->dump->path ), $store->get_backups_beyond_limit( $created, $kept ) ) );
	}

	public function test_a_backup_is_removed_through_the_local_install(): void {
		$this->store( 1 )->remove( $this->backup( '2026-12-01_09-00-00_prod_before-push.sql.gz' ) );

		$this->assertSame( [ "@local rm '{$this->directory}/2026-12-01_09-00-00_prod_before-push.sql.gz'" ], $this->executor->lines() );
	}

	public function test_a_missing_directory_holds_no_backup(): void {
		$this->assertSame( [], ( new BackupStore( $this->local, "{$this->directory}/missing" ) )->get_backups() );
		$this->assertSame( [], $this->executor->lines() );
	}

	public function test_a_remote_database_is_backed_up_on_the_local_install(): void {
		$before = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$backup = $this->store()->create( $this->remote, BackupReason::Push, true );
		$after  = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		$file = "{$this->directory}/{$backup->date->format( 'Y-m-d_H-i-s' )}_prod_before-push.sql";
		// Not piped to gzip: the failure of the export would be lost. Written
		// under a name no backup has, renamed once complete.
		$this->assertSame(
			[
				'@prod ' . self::EXPORT . " > '{$file}.part' && gzip -9 '{$file}.part'",
				"@local mv '{$file}.part.gz' '{$file}.gz'",
			],
			$this->executor->lines()
		);
		$this->assertSame( "{$file}.gz", $backup->dump->path );
		$this->assertSame( '@prod', $backup->stage );
		$this->assertSame( BackupReason::Push, $backup->reason );
		$this->assertNull( $backup->source );
		$this->assertTrue( $backup->dump->compressed );
		$this->assertSame( 'UTC', $backup->date->getTimezone()->getName() );
		$this->assertGreaterThanOrEqual( $before->getTimestamp(), $backup->date->getTimestamp() );
		$this->assertLessThanOrEqual( $after->getTimestamp(), $backup->date->getTimestamp() );
	}

	/**
	 * @dataProvider provide_names
	 */
	#[DataProvider( 'provide_names' )]
	public function test_the_name_says_why_the_backup_was_taken( string $installation_name, BackupReason $reason, bool $pulled, bool $compress, string $name ): void {
		$backup = $this->store()->create( 'local' === $installation_name ? $this->local : $this->remote, $reason, $compress, $pulled ? $this->remote->stage : null );

		$this->assertMatchesRegularExpression( '#^' . preg_quote( $this->directory, '#' ) . '/' . self::DATE . '_' . preg_quote( $name, '#' ) . '$#', $backup->dump->path );
		$this->assertStringStartsWith( "{$this->directory}/{$backup->date->format( 'Y-m-d_H-i-s' )}_", $backup->dump->path );
		$this->assertSame( $compress, $backup->dump->compressed );
		$this->assertSame( $reason, $backup->reason );
		$this->assertSame( $pulled ? '@prod' : null, $backup->source );
	}

	/**
	 * @return array<string, array{string, BackupReason, bool, bool, string}>
	 */
	public static function provide_names(): array {
		return [
			'before a pull'                  => [ 'local', BackupReason::Pull, true, true, 'local_before-pull-from-prod.sql.gz' ],
			'before a pull, uncompressed'    => [ 'local', BackupReason::Pull, true, false, 'local_before-pull-from-prod.sql' ],
			'before a push'                  => [ 'remote', BackupReason::Push, false, true, 'prod_before-push.sql.gz' ],
			'before a push, uncompressed'    => [ 'remote', BackupReason::Push, false, false, 'prod_before-push.sql' ],
			'before a restore'               => [ 'remote', BackupReason::Restore, false, true, 'prod_before-restore.sql.gz' ],
			'before a restore, uncompressed' => [ 'local', BackupReason::Restore, false, false, 'local_before-restore.sql' ],
		];
	}

	public function test_an_uncompressed_backup_of_the_local_database(): void {
		$backup = $this->store()->create( $this->local, BackupReason::Pull, false, $this->remote->stage );

		$this->assertSame( [ '@local ' . self::EXPORT . " > '{$backup->dump->path}.part'", "@local mv '{$backup->dump->path}.part' '{$backup->dump->path}'" ], $this->executor->lines() );
		$this->assertSame( '@local', $backup->stage );
		$this->assertFalse( $backup->dump->compressed );
	}

	public function test_what_a_failed_export_wrote_is_removed(): void {
		$this->executor->fail( '@prod', 'db export' );

		try {
			$this->store()->create( $this->remote, BackupReason::Push, true );
			$this->fail( 'The failure of the export must go up.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertStringContainsString( 'db export', $e->get_process_result()->command );
		}

		// What a failed export wrote, maybe nothing; never renamed.
		$this->assertCount( 2, $this->executor->lines() );
		$this->assertMatchesRegularExpression( "#^@local rm -f '" . preg_quote( $this->directory, '#' ) . "/[0-9_-]+_prod_before-push\\.sql\\.part'$#", $this->executor->lines()[1] );
	}

	public function test_a_failed_removal_does_not_hide_the_failed_export(): void {
		$this->executor->fail( '@local', 'db export' )->fail( '@local', 'rm ' );

		$this->expectException( ProcessFailedException::class );
		$this->expectExceptionMessageMatches( '/db export/' );

		$this->store()->create( $this->local, BackupReason::Restore, false );
	}

	public function test_a_missing_directory_is_created_with_a_gitignore_before_the_export(): void {
		$directory = "{$this->directory}/backups";

		$backup = ( new BackupStore( $this->local, $directory ) )->create( $this->remote, BackupReason::Push, true );

		$this->assertSame(
			[
				"@local mkdir -p '{$directory}'",
				"@local printf '*\\n' > '{$directory}/.gitignore'",
				'@prod ' . self::EXPORT . " > '{$backup->dump->get_uncompressed_path()}.part' && gzip -9 '{$backup->dump->get_uncompressed_path()}.part'",
				"@local mv '{$backup->dump->get_uncompressed_path()}.part.gz' '{$backup->dump->path}'",
			],
			$this->executor->lines()
		);
		$this->assertStringStartsWith( "{$directory}/", $backup->dump->path );
		foreach ( $this->executor->commands() as $command ) {
			$this->assertSame( Effect::Write, $command->effect );
		}
	}

	public function test_nothing_is_run_for_an_existing_directory(): void {
		$this->store()->create( $this->local, BackupReason::Pull, true, $this->remote->stage );

		$this->assertCount( 2, $this->executor->lines() );
		$this->assertFileDoesNotExist( "{$this->directory}/.gitignore" );
	}

	/**
	 * @dataProvider provide_mismatched_sources
	 */
	#[DataProvider( 'provide_mismatched_sources' )]
	public function test_the_stage_pulled_from_is_given_for_a_pull_only( BackupReason $reason, bool $pulled ): void {
		$this->expectException( InvalidArgumentException::class );

		try {
			$this->store()->create( $this->local, $reason, true, $pulled ? $this->remote->stage : null );
		} finally {
			$this->assertSame( [], $this->executor->lines() );
		}
	}

	/**
	 * @return array<string, array{BackupReason, bool}>
	 */
	public static function provide_mismatched_sources(): array {
		return [
			'pull without source' => [ BackupReason::Pull, false ],
			'push with a source'  => [ BackupReason::Push, true ],
		];
	}

	private function store( ?int $keep = null ): BackupStore {
		return new BackupStore( $this->local, $this->directory, $keep );
	}

	private function write_files( string ...$file_names ): void {
		foreach ( $file_names as $file_name ) {
			file_put_contents( "{$this->directory}/{$file_name}", 'x' );
		}
	}

	private function backup( string $file_name ): Backup {
		$backup = Backup::from_path( "{$this->directory}/{$file_name}" );
		$this->assertNotNull( $backup );

		return $backup;
	}

	/**
	 * The file names of backups, checking each one is a file of the directory
	 *
	 * @param list<Backup> $backups
	 * @return list<string>
	 */
	private function listed( array $backups ): array {
		return array_map(
			function ( Backup $backup ): string {
				$this->assertSame( $this->directory, dirname( $backup->dump->path ) );
				return basename( $backup->dump->path );
			},
			$backups
		);
	}
}
