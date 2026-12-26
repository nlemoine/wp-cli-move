<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Database\IncompleteDumpException;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Process\ReportingExecutor;
use n5s\WpCliMove\Process\SignalTrap;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\DatabaseSync;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Sequence of commands run by the database pull and push.
 */
final class DatabaseSyncTest extends TestCase {

	private const EXPORT = "db export --add-drop-table --no-tablespaces='true' --single-transaction --quick --lock-tables='false' --compact='false' --comments='true' -";

	private RecordingReporter $reporter;

	private RecordingExecutor $executor;

	private string $local_path;

	/**
	 * An existing directory, removed after each test.
	 */
	private string $backups_directory;

	protected function setUp(): void {
		$this->reporter          = new RecordingReporter();
		$this->executor          = new RecordingExecutor();
		$this->local_path        = rtrim( sys_get_temp_dir(), '/' );
		$this->backups_directory = $this->local_path . '/wp-move-backups-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->backups_directory );
	}

	protected function tearDown(): void {
		rmdir( $this->backups_directory );
	}

	public function test_pull(): void {
		$this->pull();

		$this->assertSame(
			[
				'@local wp db query "SELECT 1"',
				"@local wp {$this->export()} > '{$this->backups_directory}/<DATE>_local_before-pull-from-prod.sql.part' && gzip -9 '{$this->backups_directory}/<DATE>_local_before-pull-from-prod.sql.part'",
				"@local mv '{$this->backups_directory}/<DATE>_local_before-pull-from-prod.sql.part.gz' '{$this->backups_directory}/<DATE>_local_before-pull-from-prod.sql.gz'",
				"@prod wp {$this->export()} > '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local tail -n 1 '{$this->local_path}/.wp-move-dump-<HASH>.sql' | grep -q '^-- Dump completed'",
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				'@prod wp site list --field=url --format=json',
				"@local wp search-replace 'https://example.org' 'https://example.test' --all-tables-with-prefix --format=count",
			],
			$this->lines()
		);
		$this->assertSame(
			[
				'step @local Back up the @local database',
				'step @prod Export the @prod database',
				'step @local Import the database into @local',
				'step @local Replace URLs: https://example.org → https://example.test',
			],
			$this->events()
		);
	}

	public function test_a_failed_removal_of_the_temporary_dump_does_not_stop_the_pull(): void {
		$this->executor->fail( '@local', 'rm ' );

		$this->pull();

		$lines = $this->lines();
		$this->assertSame( "@local wp search-replace 'https://example.org' 'https://example.test' --all-tables-with-prefix --format=count", end( $lines ) );
		$this->assertSame(
			[
				'step @local Import the database into @local',
				'warning Could not remove .wp-move-dump-<HASH>.sql on @local: Error: it failed.',
				'step @local Replace URLs: https://example.org → https://example.test',
			],
			array_slice( $this->events(), 2 )
		);
	}

	public function test_the_backup_note_gives_the_size_of_the_backup_file(): void {
		// Writes the backup file the commands would have written.
		$executor = new class( $this->executor ) implements Executor {

			public ?string $backup = null;

			public function __construct(
				private readonly Executor $inner,
			) {
			}

			public function run( Command $command ): ProcessResult {
				$result = $this->inner->run( $command );
				if ( 1 === preg_match( "/gzip -9 '([^']+_before-[^']+)'$/", $command->line, $matches ) ) {
					file_put_contents( $matches[1] . '.gz', str_repeat( 'x', 4404019 ) );
				} elseif ( 1 === preg_match( "/^mv '([^']+)' '([^']+_before-[^']+)'$/", $command->line, $matches ) ) {
					rename( $matches[1], $matches[2] );
					$this->backup = $matches[2];
				}

				return $result;
			}

			public function describe( Command $command ): string {
				return $this->inner->describe( $command );
			}
		};

		try {
			$this->pull( $executor );
		} finally {
			if ( null !== $executor->backup ) {
				unlink( $executor->backup );
			}
		}

		$this->assertNotNull( $executor->backup );
		$this->assertStringEndsWith( '_local_before-pull-from-prod.sql.gz', $executor->backup );
		$this->assertSame( [ "{$executor->backup} (4.2 MB)" ], $this->reporter->notes() );
	}

	public function test_the_export_note_gives_the_size_of_the_dump(): void {
		// Writes the temporary dump the export would have written.
		$executor = new class( $this->executor ) implements Executor {

			public ?string $dump = null;

			public function __construct(
				private readonly Executor $inner,
			) {
			}

			public function run( Command $command ): ProcessResult {
				$result = $this->inner->run( $command );
				if ( 1 === preg_match( "/ > '([^']+dump-[^']+)'$/", $command->line, $matches ) ) {
					$this->dump = $matches[1];
					file_put_contents( $this->dump, str_repeat( 'x', 2048 ) );
				}

				return $result;
			}

			public function describe( Command $command ): string {
				return $this->inner->describe( $command );
			}
		};
		$this->executor->answer( '@prod', 'db tables', 'wp_actionscheduler_logs,wp_wc_sessions' );

		try {
			$this->pull( $executor, excluded_tables: [ '*_actionscheduler_logs', 'wp_wc_sessions' ] );
		} finally {
			if ( null !== $executor->dump && is_file( $executor->dump ) ) {
				unlink( $executor->dump );
			}
		}

		$this->assertSame(
			[
				'step @prod Export the @prod database',
				'note 2.0 KB, 2 tables left out: wp_actionscheduler_logs, wp_wc_sessions',
			],
			array_slice( $this->events(), 1, 2 )
		);
	}

	public function test_a_pull_leaves_out_the_excluded_tables_of_the_remote(): void {
		$this->executor->answer( '@prod', 'db tables', 'wp_actionscheduler_logs' );

		$this->pull( excluded_tables: [ '*_actionscheduler_logs', 'wp_missing' ] );

		$this->assertSame(
			[
				"@prod wp db tables '*_actionscheduler_logs' 'wp_missing' --all-tables --format=csv",
				"@prod wp db export --add-drop-table --no-tablespaces='true' --single-transaction --quick --lock-tables='false' --compact='false' --comments='true' --exclude_tables='wp_actionscheduler_logs' - > '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), 3, 2 )
		);
	}

	public function test_a_push_leaves_out_the_excluded_tables_of_the_upload_only(): void {
		$this->executor->answer( '@local', 'db tables', 'wp_actionscheduler_logs' );

		$this->push( excluded_tables: [ '*_actionscheduler_logs' ] );

		$until_the_search_replace = $this->push_until_the_search_replace();
		$this->assertSame(
			[
				// Listed while the local database still holds its own URLs.
				...array_slice( $until_the_search_replace, 0, 4 ),
				"@local wp db tables '*_actionscheduler_logs' --all-tables --format=csv",
				...array_slice( $until_the_search_replace, 4 ),
				"@local wp db export --add-drop-table --no-tablespaces='true' --single-transaction --quick --lock-tables='false' --compact='false' --comments='true' --exclude_tables='wp_actionscheduler_logs' - | gzip -9 | {$this->ssh( "gzip -d > '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
			],
			array_slice( $this->lines(), 0, 8 )
		);
		$this->assertContains( 'note 1 table left out: wp_actionscheduler_logs', $this->events() );
	}

	public function test_a_failed_listing_of_the_tables_of_a_push_removes_the_local_copy(): void {
		$this->executor->fail( '@local', 'db tables', 'Error: Error establishing a database connection.' );

		$this->assert_failure( fn() => $this->push( excluded_tables: [ 'wp_logs' ] ) );

		$this->assertSame(
			[
				"@local wp db tables 'wp_logs' --all-tables --format=csv",
				// Nothing to restore: the search-replace did not run.
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), -2 )
		);
	}

	public function test_no_excluded_table_found_leaves_nothing_out(): void {
		$this->executor->fail( '@prod', 'db tables', "Error: Couldn't find any tables matching: wp_missing" );

		$this->pull( excluded_tables: [ 'wp_missing' ] );

		$this->assertSame( "@prod wp {$this->export()} > '{$this->local_path}/.wp-move-dump-<HASH>.sql'", $this->lines()[4] );
	}

	public function test_older_backups_beyond_the_limit_are_removed_once_the_pull_went_through(): void {
		$older = "{$this->backups_directory}/2026-11-01_09-00-00_local_before-pull-from-prod.sql.gz";
		file_put_contents( $older, 'x' );
		$this->executor->fail( '@local', "rm '{$older}'" );

		$transfer = $this->transfer( Direction::Pull, $this->executor );
		try {
			$this->database_sync( $transfer, keep: 1 )->run( $transfer );
		} finally {
			unlink( $older );
		}

		$lines = $this->executor->lines();
		$this->assertSame( "@local rm '{$older}'", end( $lines ) );
		$events = $this->events();
		$this->assertSame(
			[
				'step @local Remove an older backup of @local',
				// The new backup is there: a failed removal does not fail the pull.
				'warning Could not remove the older backup <DATE>_local_before-pull-from-prod.sql.gz: Error: it failed.',
			],
			array_slice( $events, -2 )
		);
	}

	public function test_a_dry_run_lists_the_removal_of_older_backups_and_removes_nothing(): void {
		$older = "{$this->backups_directory}/2026-11-01_09-00-00_local_before-pull-from-prod.sql.gz";
		file_put_contents( $older, 'x' );

		$transfer = $this->transfer( Direction::Pull, new DryRunExecutor( $this->executor ) );
		try {
			$this->database_sync( $transfer, keep: 1 )->run( $transfer );
		} finally {
			unlink( $older );
		}

		// Reads only reach the executor.
		$this->assertSame( [ '@local wp db query "SELECT 1"', '@prod wp site list --field=url --format=json' ], $this->lines() );
		$events = $this->events();
		$this->assertSame( 'step @local Remove an older backup of @local', end( $events ) );
	}

	public function test_older_backups_stay_when_the_pull_fails(): void {
		$older = "{$this->backups_directory}/2026-11-01_09-00-00_local_before-pull-from-prod.sql.gz";
		file_put_contents( $older, 'x' );
		$this->executor->fail( '@local', 'db import' );

		$transfer = $this->transfer( Direction::Pull, $this->executor );
		try {
			$this->assert_failure( fn() => $this->database_sync( $transfer, keep: 1 )->run( $transfer ) );
		} finally {
			unlink( $older );
		}

		// The older one may be the last good backup.
		$this->assertSame( [], array_values( array_filter( $this->executor->lines(), fn( string $line ): bool => str_contains( $line, $older ) ) ) );
	}

	public function test_older_backups_are_removed_once_the_push_went_through_and_the_local_database_is_back(): void {
		$older = "{$this->backups_directory}/2026-11-01_09-00-00_prod_before-push.sql.gz";
		file_put_contents( $older, 'x' );

		$transfer = $this->transfer( Direction::Push, $this->executor );
		try {
			$this->database_sync( $transfer, keep: 1 )->run( $transfer );
		} finally {
			unlink( $older );
		}

		$lines   = $this->executor->lines();
		$removal = array_search( "@local rm '{$older}'", $lines, true );
		$this->assertSame( count( $lines ) - 1, $removal );
		// After the local database is restored, never before.
		$imports = array_keys( array_filter( $lines, fn( string $line ): bool => str_starts_with( $line, '@local wp db import' ) ) );
		$this->assertNotSame( [], $imports );
		$this->assertLessThan( $removal, max( $imports ) );
		$events = $this->events();
		$this->assertSame( [ 'step @local Restore the @local database', 'step @local Remove an older backup of @prod' ], array_slice( $events, -2 ) );
	}

	public function test_older_backups_stay_when_the_push_fails(): void {
		$older = "{$this->backups_directory}/2026-11-01_09-00-00_prod_before-push.sql.gz";
		file_put_contents( $older, 'x' );
		$this->executor->fail( '@prod', 'db import' );

		$transfer = $this->transfer( Direction::Push, $this->executor );
		try {
			$this->assert_failure( fn() => $this->database_sync( $transfer, keep: 1 )->run( $transfer ) );
		} finally {
			unlink( $older );
		}

		// The older one may be the last good backup of the remote.
		$this->assertSame( [], array_values( array_filter( $this->executor->lines(), fn( string $line ): bool => str_contains( $line, $older ) ) ) );
	}

	public function test_a_failed_export_of_a_pull_removes_the_partial_local_dump(): void {
		$this->executor->fail( '@prod', 'db export' );

		$this->assert_failure( fn() => $this->pull() );
		$this->assertSame(
			[
				"@prod wp {$this->export()} > '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm -f '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), -2 )
		);
		$this->assertSame( [], $this->reporter->warnings() );
	}

	public function test_push(): void {
		$this->push();

		$this->assertSame(
			[
				...$this->push_until_the_search_replace(),
				"@local wp {$this->export()} | gzip -9 | {$this->ssh( "gzip -d > '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				"@prod {$this->ssh( "tail -n 1 '/var/www/html/.wp-move-dump-<HASH>.sql' | grep -q '^-- Dump completed'" )}",
				"@prod wp db import '/var/www/html/.wp-move-dump-<HASH>.sql'",
				"@prod {$this->ssh( "rm '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			$this->lines()
		);
		$this->assertSame(
			[
				'step @prod Back up the @prod database',
				'step @local Export the @local database',
				'step @local Replace URLs: https://example.test → https://example.org',
				'step @prod Upload the database to @prod',
				'step @prod Import the database into @prod',
				'step @local Restore the @local database',
			],
			$this->events()
		);
	}

	public function test_a_failed_first_export_of_a_push_removes_the_partial_local_dump(): void {
		$this->executor->fail( '@local', "> '{$this->local_path}/.wp-move-dump-" );

		$this->assert_failure( fn() => $this->push() );
		$this->assertSame(
			[
				'@prod wp db query "SELECT 1"',
				"@prod wp {$this->export()} > '{$this->backups_directory}/<DATE>_prod_before-push.sql.part' && gzip -9 '{$this->backups_directory}/<DATE>_prod_before-push.sql.part'",
				"@local mv '{$this->backups_directory}/<DATE>_prod_before-push.sql.part.gz' '{$this->backups_directory}/<DATE>_prod_before-push.sql.gz'",
				"@local wp {$this->export()} > '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				// Nothing to restore: the local database was not changed yet.
				"@local rm -f '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			$this->lines()
		);
	}

	public function test_a_failed_export_to_the_remote_restores_the_local_database(): void {
		$this->executor->fail( '@local', '| ssh' );

		$this->assert_failure( fn() => $this->push() );
		$this->assertSame(
			[
				...$this->push_until_the_search_replace(),
				"@local wp {$this->export()} | gzip -9 | {$this->ssh( "gzip -d > '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				// The temporary remote file, then the local database.
				"@prod {$this->ssh( "rm -f '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			$this->lines()
		);
		$this->assertSame(
			[
				'@prod Back up the @prod database',
				'@local Export the @local database',
				'@local Replace URLs: https://example.test → https://example.org',
				'@prod Upload the database to @prod',
				'@local Restore the @local database',
			],
			$this->reporter->steps()
		);
	}

	public function test_a_failed_import_on_the_remote_removes_the_uploaded_dump(): void {
		$this->executor->fail( '@prod', 'db import' );

		$this->assert_failure( fn() => $this->push() );
		$this->assertSame(
			[
				"@prod wp db import '/var/www/html/.wp-move-dump-<HASH>.sql'",
				// A database dump must not stay in a remote web root.
				"@prod {$this->ssh( "rm -f '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), -4 )
		);
		$this->assertSame( [], $this->reporter->warnings() );
	}

	public function test_an_incomplete_dump_on_the_remote_is_removed_and_never_imported(): void {
		$this->executor->fail( '@prod', 'Dump completed', '' );

		try {
			$this->push();
			$this->fail( 'The push should have failed.' );
		} catch ( IncompleteDumpException $e ) {
			$this->assertStringStartsWith( 'The database dump .wp-move-dump-', $e->getMessage() );
			$this->assertStringContainsString( '.sql on @prod is incomplete', $e->getMessage() );
		}

		$this->assertSame(
			[
				"@prod {$this->ssh( "tail -n 1 '/var/www/html/.wp-move-dump-<HASH>.sql' | grep -q '^-- Dump completed'" )}",
				// A database dump must not stay in a remote web root.
				"@prod {$this->ssh( "rm -f '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), -4 )
		);
	}

	public function test_an_incomplete_dump_of_a_pull_is_removed_and_never_imported(): void {
		$this->executor->fail( '@local', 'Dump completed', '' );

		$this->expectException( IncompleteDumpException::class );
		try {
			$this->pull();
		} finally {
			$this->assertSame(
				[
					"@prod wp {$this->export()} > '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
					"@local tail -n 1 '{$this->local_path}/.wp-move-dump-<HASH>.sql' | grep -q '^-- Dump completed'",
					"@local rm -f '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				],
				array_slice( $this->lines(), -3 )
			);
		}
	}

	public function test_an_incomplete_dump_of_a_push_tells_what_the_local_export_printed(): void {
		$this->executor->fail( '@local', '| ssh', 'mysqldump: Got error: 1045: Access denied for user', 0 )->fail( '@prod', 'Dump completed', '' );

		try {
			$this->push();
			$this->fail( 'The push should have failed.' );
		} catch ( IncompleteDumpException $e ) {
			$this->assertStringEndsWith( "Nothing was imported.\nThe export printed: mysqldump: Got error: 1045: Access denied for user", $e->getMessage() );
		}
	}

	public function test_a_failed_import_of_a_pull_removes_the_local_copy(): void {
		$this->executor->fail( '@local', 'db import' );

		$this->assert_failure( fn() => $this->pull() );
		$this->assertSame(
			[
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm -f '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), -2 )
		);
	}

	public function test_a_dump_that_cannot_be_checked_is_not_taken_for_an_incomplete_one(): void {
		$this->executor->fail( '@prod', 'Dump completed', 'ssh: connect to host example.com port 22: Operation timed out', 255 );

		$this->expectException( ProcessFailedException::class );
		$this->push();
	}

	public function test_an_interrupted_push_still_restores_the_local_database(): void {
		if ( ! function_exists( 'pcntl_signal' ) || ! function_exists( 'posix_kill' ) ) {
			$this->markTestSkipped( 'Needs the pcntl and posix extensions.' );
		}

		// Ctrl-C while the remote imports, the signal reaching this process alone.
		$executor = new class( $this->executor ) implements Executor {

			public function __construct( private readonly Executor $executor ) {
			}

			public function run( Command $command ): ProcessResult {
				if ( '@prod' === $command->stage && str_contains( $command->line, 'db import' ) ) {
					posix_kill( (int) getmypid(), 2 );
				}

				return $this->executor->run( $command );
			}

			public function describe( Command $command ): string {
				return $this->executor->describe( $command );
			}
		};

		$delivered = [];
		$transfer  = $this->transfer( Direction::Push, $executor );
		$sync      = new DatabaseSync(
			$this->reporter,
			new BackupStore( $transfer->local, $this->backups_directory ),
			null,
			true,
			signal_trap: new SignalTrap(
				function ( int $signal ) use ( &$delivered ): void {
					// Not before the local database is back.
					$delivered[] = [ $signal, count( $this->executor->lines() ) ];
				}
			)
		);

		$sync->run( $transfer );

		$this->assertSame(
			[
				"@prod wp db import '/var/www/html/.wp-move-dump-<HASH>.sql'",
				"@prod {$this->ssh( "rm '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), -4 )
		);
		$this->assertSame( [ [ 2, count( $this->lines() ) ] ], $delivered );
	}

	public function test_a_failed_search_replace_restores_the_local_database(): void {
		$this->executor->fail( '@local', 'search-replace' );

		$this->assert_failure( fn() => $this->push() );
		$this->assertSame(
			[
				...$this->push_until_the_search_replace(),
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			$this->lines()
		);
	}

	public function test_a_failed_site_list_stops_the_pull_before_any_search_replace(): void {
		$this->executor->fail( '@prod', 'site list', 'ssh: connect to host example.com port 22: Operation timed out', 255 );

		$this->assert_failure( fn() => $this->pull() );
		$lines = $this->lines();
		$this->assertSame( '@prod wp site list --field=url --format=json', end( $lines ) );
	}

	public function test_a_failed_site_list_restores_the_local_database_of_a_push(): void {
		$this->executor->fail( '@local', 'site list', 'Error: Error establishing a database connection.' );

		$this->assert_failure( fn() => $this->push() );
		$this->assertSame(
			[
				'@local wp site list --field=url --format=json',
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), -3 )
		);
	}

	public function test_a_failed_restore_fails_the_push_and_keeps_the_local_dump(): void {
		$this->executor->fail( '@local', 'db import' );

		try {
			$this->push();
			$this->fail( 'The push should not end as a success.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringStartsWith( "The database was pushed to @prod. Could not restore the local database, import {$this->local_path}/.wp-move-dump-<HASH>.sql manually.\n", self::mask( [ $e->getMessage() ] )[0] );
			// The real name of the file, which no other command reuses.
			$this->assertStringContainsString( "import {$this->local_dump_path()} manually.", $e->getMessage() );
			$this->assertStringContainsString( 'Error: it failed.', $e->getMessage() );
		}

		$lines = $this->lines();
		$this->assertSame( "@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'", end( $lines ) );
		$this->assertSame( [], $this->reporter->warnings() );
	}

	public function test_a_failed_restore_does_not_hide_the_failure_of_the_push(): void {
		$this->executor->fail( '@prod', 'db import', 'Error: the remote import failed.' );
		$this->executor->fail( '@local', 'db import' );

		try {
			$this->push();
			$this->fail( 'The push should fail.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertStringContainsString( 'Error: the remote import failed.', $e->getMessage() );
		}

		$lines = $this->lines();
		$this->assertSame( "@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'", end( $lines ) );
		$this->assertCount( 1, $this->reporter->warnings() );
		$this->assertStringStartsWith( "Could not restore the local database, import {$this->local_dump_path()} manually.\n", $this->reporter->warnings()[0] );
	}

	public function test_a_failed_removal_of_the_local_dump_is_only_a_warning(): void {
		$this->executor->fail( '@local', 'rm ' );

		$this->push();

		$lines = $this->lines();
		$this->assertSame( "@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'", end( $lines ) );
		$this->assertSame( [ 'Could not remove .wp-move-dump-<HASH>.sql on @local: Error: it failed.' ], self::mask( $this->reporter->warnings() ) );
	}

	public function test_a_failed_removal_of_the_remote_dump_after_a_failed_export_is_only_a_warning(): void {
		$this->executor->fail( '@local', '| ssh' )->fail( '@prod', 'rm ' );

		$this->assert_failure( fn() => $this->push() );

		$this->assertCount( 1, $this->reporter->warnings() );
		$this->assertMatchesRegularExpression( '/^Could not remove \.wp-move-dump-[0-9a-f]{7}\.sql on @prod: Error: it failed\.$/', $this->reporter->warnings()[0] );
		$lines = $this->lines();
		$this->assertSame( "@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'", end( $lines ) );
	}

	public function test_same_home_urls_skip_the_search_replace(): void {
		$this->pull( null, 'https://example.test' );

		$this->assertSame( [ 'Home URLs are the same, skipping search-replace' ], $this->reporter->warnings() );
		$this->assertSame( [], array_values( array_filter( $this->lines(), fn( string $line ): bool => str_contains( $line, 'search-replace' ) || str_contains( $line, 'site list' ) ) ) );
	}

	public function test_home_urls_are_compared_once_normalized(): void {
		$this->pull( null, 'https://example.test/' );

		$this->assertSame( [ 'Home URLs are the same, skipping search-replace' ], $this->reporter->warnings() );
	}

	public function test_a_trailing_slash_does_not_reach_the_search_replace(): void {
		$this->pull( null, 'https://example.org/' );

		$this->assertContains( "@local wp search-replace 'https://example.org' 'https://example.test' --all-tables-with-prefix --format=count", $this->lines() );
	}

	public function test_custom_mapped_domains_are_reported_before_the_first_search_replace(): void {
		$this->executor
			->answer( '@prod', 'site list', '["https://example.org/","https://en.example.org/","https://mapped.example.com/"]' )
			->answer( '@prod', 'db prefix', "wp_\n" );

		$this->pull( new ReportingExecutor( $this->executor, $this->reporter ) );

		$events = array_values( array_filter( $this->events(), fn( string $event ): bool => ! str_starts_with( $event, 'command' ) || str_contains( $event, 'search-replace' ) ) );
		$this->assertSame(
			[
				'step @local Back up the @local database',
				'step @prod Export the @prod database',
				'step @local Import the database into @local',
				'warning Site https://mapped.example.com uses a custom mapped domain, skipping its URL replacement',
				'step @local Replace URLs: https://example.org → https://example.test',
				"command @local wp search-replace 'https://example.org' 'https://example.test' --url='https://example.org' --all-tables-with-prefix --format=count",
				"command @local wp search-replace 'https://en.example.org' 'https://en.example.test' --url='https://example.org' --all-tables-with-prefix --format=count",
				"command @local wp search-replace 'http://en.example.org' 'https://en.example.test' --url='https://example.org' --all-tables-with-prefix --format=count",
				"command @local wp search-replace 'example.org' 'example.test' 'wp_blogs' 'wp_site' --url='https://example.org' --format=count",
			],
			$events
		);
	}

	/**
	 * @return iterable<string, array{string, list<string>}>
	 */
	public static function replacement_count_provider(): iterable {
		yield 'several' => [ "8\n", [ 'note 8 replacements' ] ];
		yield 'one' => [ "1\n", [ 'note 1 replacement' ] ];
		yield 'none' => [ "0\n", [ 'note 0 replacements' ] ];
		yield 'not told' => [ "Deprecated: something\n8\n", [] ];
	}

	/**
	 * @dataProvider replacement_count_provider
	 *
	 * @param list<string> $expected
	 */
	#[DataProvider( 'replacement_count_provider' )]
	public function test_the_search_replace_step_tells_how_many_replacements_were_made( string $stdout, array $expected ): void {
		$this->executor->answer( '@local', 'search-replace', $stdout );

		$this->pull();

		$this->assertSame( [ 'step @local Replace URLs: https://example.org → https://example.test', ...$expected ], array_slice( $this->events(), 3 ) );
	}

	public function test_the_replacements_of_every_site_of_a_network_are_added_up(): void {
		$this->executor
			->answer( '@prod', 'site list', '["https://example.org/","https://en.example.org/"]' )
			->answer( '@prod', 'db prefix', "wp_\n" )
			->answer( '@local', "search-replace 'https://example.org'", "40\n" )
			->answer( '@local', "search-replace 'https://en.example.org'", "2\n" )
			->answer( '@local', "search-replace 'http://en.example.org'", "5\n" )
			->answer( '@local', "search-replace 'example.org'", "3\n" );

		$this->pull();

		$events = $this->events();
		$this->assertSame( 'note 50 replacements', end( $events ) );
	}

	public function test_a_dry_run_tells_no_replacement_count(): void {
		$this->executor->answer( '@local', 'search-replace', "8\n" );

		$this->pull( new DryRunExecutor( $this->executor ) );

		$events = $this->events();
		$this->assertSame( 'step @local Replace URLs: https://example.org → https://example.test', end( $events ) );
	}

	public function test_a_destination_without_database_is_created_instead_of_backed_up(): void {
		$this->executor->fail( '@local', 'db query', "ERROR 1049 (42000): Unknown database 'wp'" );

		$this->pull();

		$this->assertSame(
			[
				'@local wp db query "SELECT 1"',
				'@local wp db create',
				"@prod wp {$this->export()} > '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), 0, 3 )
		);
		$this->assertSame( [ 'No database on @local yet, nothing to back up.' ], $this->reporter->notes() );
		$this->assertSame( [ '@local Create the @local database', '@prod Export the @prod database' ], array_slice( $this->reporter->steps(), 0, 2 ) );
	}

	public function test_any_other_database_error_stops_the_sync(): void {
		$this->executor->fail( '@local', 'db query', "ERROR 2002 (HY000): Can't connect to local server" );

		$this->assert_failure( fn() => $this->pull() );
		$this->assertSame( [ '@local wp db query "SELECT 1"' ], $this->lines() );
	}

	public function test_a_dry_run_pull_only_runs_reads(): void {
		$this->pull( new DryRunExecutor( $this->executor ) );

		$this->assertSame( [ '@local wp db query "SELECT 1"', '@prod wp site list --field=url --format=json' ], $this->lines() );
		$this->assert_only_reads();
	}

	public function test_a_dry_run_push_only_runs_reads(): void {
		$this->push( new DryRunExecutor( $this->executor ) );

		$this->assertSame( [ '@prod wp db query "SELECT 1"', '@local wp site list --field=url --format=json' ], $this->lines() );
		$this->assert_only_reads();
	}

	/**
	 * @param list<string> $excluded_tables
	 */
	private function pull( ?Executor $executor = null, string $remote_url = 'https://example.org', array $excluded_tables = [] ): void {
		$transfer = $this->transfer( Direction::Pull, $executor ?? $this->executor, $remote_url );
		$this->database_sync( $transfer, $excluded_tables )->run( $transfer );
	}

	/**
	 * @param list<string> $excluded_tables
	 */
	private function push( ?Executor $executor = null, array $excluded_tables = [] ): void {
		$transfer = $this->transfer( Direction::Push, $executor ?? $this->executor );
		$this->database_sync( $transfer, $excluded_tables )->run( $transfer );
	}

	/**
	 * @param list<string> $excluded_tables
	 */
	private function database_sync( Transfer $transfer, array $excluded_tables = [], ?int $keep = null ): DatabaseSync {
		return new DatabaseSync( $this->reporter, new BackupStore( $transfer->local, $this->backups_directory, $keep ), null, true, $excluded_tables );
	}

	private function transfer( Direction $direction, Executor $executor, string $remote_url = 'https://example.org' ): Transfer {
		return new Transfer(
			$direction,
			new Installation( new Stage( '@local', $this->local_path, new LocalConnection(), 'https://example.test', true ), $executor ),
			new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ), $remote_url ), $executor )
		);
	}

	/**
	 * @return list<string>
	 */
	private function push_until_the_search_replace(): array {
		return [
			'@prod wp db query "SELECT 1"',
			"@prod wp {$this->export()} > '{$this->backups_directory}/<DATE>_prod_before-push.sql.part' && gzip -9 '{$this->backups_directory}/<DATE>_prod_before-push.sql.part'",
			"@local mv '{$this->backups_directory}/<DATE>_prod_before-push.sql.part.gz' '{$this->backups_directory}/<DATE>_prod_before-push.sql.gz'",
			"@local wp {$this->export()} > '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			'@local wp site list --field=url --format=json',
			"@local wp search-replace 'https://example.test' 'https://example.org' --all-tables-with-prefix --format=count",
		];
	}

	private function export(): string {
		return self::EXPORT;
	}

	private function ssh( string $command ): string {
		return "ssh -T -q 'deploy@example.com' " . escapeshellarg( $command );
	}

	/**
	 * The path of the temporary dump of the local install, as the commands run named it
	 */
	private function local_dump_path(): string {
		preg_match( '#' . preg_quote( $this->local_path, '#' ) . '/\.wp-move-dump-[0-9a-f]{7}\.sql#', implode( "\n", $this->executor->lines() ), $matches );

		return $matches[0] ?? '';
	}

	/**
	 * The recorded commands, backup dates and random dump names masked
	 *
	 * @return list<string>
	 */
	private function lines(): array {
		return self::mask( $this->executor->lines() );
	}

	/**
	 * The reported events, backup dates and random dump names masked
	 *
	 * @return list<string>
	 */
	private function events(): array {
		return self::mask( $this->reporter->events() );
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private static function mask( array $lines ): array {
		return array_map(
			fn( string $line ): string => (string) preg_replace(
				[ '/\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}/', '/dump-[0-9a-f]{7}/' ],
				[ '<DATE>', 'dump-<HASH>' ],
				$line
			),
			$lines
		);
	}

	private function assert_failure( callable $sync ): void {
		try {
			$sync();
		} catch ( ProcessFailedException ) {
			return;
		}

		$this->fail( 'The failure must be rethrown.' );
	}

	private function assert_only_reads(): void {
		foreach ( $this->executor->commands() as $command ) {
			$this->assertSame( Effect::Read, $command->effect, "{$command->stage} {$command->line}" );
		}
	}
}
