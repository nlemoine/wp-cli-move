<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ReportingExecutor;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\DatabaseSync;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use PHPUnit\Framework\TestCase;

/**
 * Sequence of commands run by the database pull and push.
 */
final class DatabaseSyncTest extends TestCase {

	private const EXPORT = "db export --add-drop-table --all-tablespaces --single-transaction --quick --lock-tables='false' -";

	private RecordingReporter $reporter;

	private RecordingExecutor $executor;

	private string $local_path;

	protected function setUp(): void {
		$this->reporter   = new RecordingReporter();
		$this->executor   = new RecordingExecutor();
		$this->local_path = rtrim( sys_get_temp_dir(), '/' );
	}

	public function test_pull(): void {
		$this->pull();

		$this->assertSame(
			[
				'@local wp db query "SELECT 1"',
				"@local wp {$this->export()} | gzip -9 > '{$this->local_path}/local-backup_<DATE>.sql.gz'",
				"@prod wp {$this->export()} > '{$this->local_path}/dump.sql'",
				"@local wp db import '{$this->local_path}/dump.sql'",
				'@prod wp site list --field=url --format=json',
				"@local wp search-replace 'https://example.org' 'https://example.test' --all-tables-with-prefix",
				"@local rm '{$this->local_path}/dump.sql'",
			],
			$this->lines()
		);
		$this->assertSame( [ 'step db pull @prod' ], $this->reporter->events() );
	}

	public function test_push(): void {
		$this->push();

		$this->assertSame(
			[
				...$this->push_until_the_search_replace(),
				"@local wp {$this->export()} | gzip -9 | {$this->ssh( "gzip -d > '/var/www/html/dump-<HASH>.sql'" )}",
				"@prod wp db import '/var/www/html/dump-<HASH>.sql'",
				"@prod {$this->ssh( "rm '/var/www/html/dump-<HASH>.sql'" )}",
				"@local wp db import '{$this->local_path}/dump.sql'",
				"@local rm '{$this->local_path}/dump.sql'",
			],
			$this->lines()
		);
		$this->assertSame( [ 'step db push @prod' ], $this->reporter->events() );
	}

	public function test_a_failed_export_to_the_remote_restores_the_local_database(): void {
		$this->executor->fail( '@local', '| ssh' );

		$this->assert_failure( fn() => $this->push() );
		$this->assertSame(
			[
				...$this->push_until_the_search_replace(),
				"@local wp {$this->export()} | gzip -9 | {$this->ssh( "gzip -d > '/var/www/html/dump-<HASH>.sql'" )}",
				// The temporary remote file, then the local database.
				"@prod {$this->ssh( "rm '/var/www/html/dump-<HASH>.sql'" )}",
				"@local wp db import '{$this->local_path}/dump.sql'",
				"@local rm '{$this->local_path}/dump.sql'",
			],
			$this->lines()
		);
	}

	public function test_a_failed_search_replace_restores_the_local_database(): void {
		$this->executor->fail( '@local', 'search-replace' );

		$this->assert_failure( fn() => $this->push() );
		$this->assertSame(
			[
				...$this->push_until_the_search_replace(),
				"@local wp db import '{$this->local_path}/dump.sql'",
				"@local rm '{$this->local_path}/dump.sql'",
			],
			$this->lines()
		);
	}

	public function test_a_failed_restore_keeps_the_local_dump(): void {
		$this->executor->fail( '@local', 'db import' );

		$this->push();

		$lines = $this->lines();
		$this->assertSame( "@local wp db import '{$this->local_path}/dump.sql'", end( $lines ) );
		$this->assertCount( 1, $this->reporter->warnings() );
		$this->assertStringStartsWith( "Could not restore the local database, import {$this->local_path}/dump.sql manually.\n", $this->reporter->warnings()[0] );
		$this->assertStringContainsString( 'Error: it failed.', $this->reporter->warnings()[0] );
	}

	public function test_a_failed_removal_of_the_local_dump_is_only_a_warning(): void {
		$this->executor->fail( '@local', 'rm ' );

		$this->push();

		$lines = $this->lines();
		$this->assertSame( "@local rm '{$this->local_path}/dump.sql'", end( $lines ) );
		$this->assertSame( [ 'Could not remove dump.sql on @local: Error: it failed.' ], $this->reporter->warnings() );
	}

	public function test_a_failed_removal_of_the_remote_dump_after_a_failed_export_is_only_a_warning(): void {
		$this->executor->fail( '@local', '| ssh' )->fail( '@prod', 'rm ' );

		$this->assert_failure( fn() => $this->push() );

		$this->assertCount( 1, $this->reporter->warnings() );
		$this->assertMatchesRegularExpression( '/^Could not remove dump-[0-9a-f]{7}\.sql on @prod: Error: it failed\.$/', $this->reporter->warnings()[0] );
		$lines = $this->lines();
		$this->assertSame( "@local rm '{$this->local_path}/dump.sql'", end( $lines ) );
	}

	public function test_same_home_urls_skip_the_search_replace(): void {
		$this->pull( null, 'https://example.test' );

		$this->assertSame( [ 'Home URLs are the same, skipping search-replace' ], $this->reporter->warnings() );
		$this->assertSame( [], array_values( array_filter( $this->lines(), fn( string $line ): bool => str_contains( $line, 'search-replace' ) || str_contains( $line, 'site list' ) ) ) );
	}

	public function test_custom_mapped_domains_are_reported_before_the_first_search_replace(): void {
		$this->executor
			->answer( '@prod', 'site list', '["https://example.org/","https://en.example.org/","https://mapped.example.com/"]' )
			->answer( '@prod', 'db prefix', "wp_\n" );

		$this->pull( new ReportingExecutor( $this->executor, $this->reporter ) );

		$events = array_values( array_filter( $this->reporter->events(), fn( string $event ): bool => ! str_starts_with( $event, 'command' ) || str_contains( $event, 'search-replace' ) ) );
		$this->assertSame(
			[
				'step db pull @prod',
				'warning Site https://mapped.example.com/ uses a custom mapped domain, skipping its URL replacement',
				"command @local wp search-replace 'https://example.org' 'https://example.test' --url='https://example.org' --all-tables-with-prefix",
				"command @local wp search-replace 'https://en.example.org' 'https://en.example.test' --url='https://example.org' --all-tables-with-prefix",
				"command @local wp search-replace 'example.org' 'example.test' 'wp_blogs' 'wp_site' --url='https://example.org'",
			],
			$events
		);
	}

	public function test_a_destination_without_database_is_created_instead_of_backed_up(): void {
		$this->executor->fail( '@local', 'db query', "ERROR 1049 (42000): Unknown database 'wp'" );

		$this->pull();

		$this->assertSame(
			[
				'@local wp db query "SELECT 1"',
				'@local wp db create',
				"@prod wp {$this->export()} > '{$this->local_path}/dump.sql'",
			],
			array_slice( $this->lines(), 0, 3 )
		);
		$this->assertSame( [ 'The database of @local does not exist yet, nothing to back up: creating it.' ], $this->reporter->notes() );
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

	private function pull( ?Executor $executor = null, string $remote_url = 'https://example.org' ): void {
		( new DatabaseSync( $this->reporter, null, true ) )->run( $this->transfer( Direction::Pull, $executor ?? $this->executor, $remote_url ) );
	}

	private function push( ?Executor $executor = null ): void {
		( new DatabaseSync( $this->reporter, null, true ) )->run( $this->transfer( Direction::Push, $executor ?? $this->executor ) );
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
			"@prod wp {$this->export()} | gzip -9 > '{$this->local_path}/prod-backup_<DATE>.sql.gz'",
			"@local wp {$this->export()} > '{$this->local_path}/dump.sql'",
			'@local wp site list --field=url --format=json',
			"@local wp search-replace 'https://example.test' 'https://example.org' --all-tables-with-prefix",
		];
	}

	private function export(): string {
		return self::EXPORT;
	}

	private function ssh( string $command ): string {
		return "ssh -T -q 'deploy@example.com' " . escapeshellarg( $command );
	}

	/**
	 * The recorded commands, backup dates and random dump names masked
	 *
	 * @return list<string>
	 */
	private function lines(): array {
		return array_map(
			fn( string $line ): string => (string) preg_replace(
				[ '/\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}/', '/dump-[0-9a-f]{7}/' ],
				[ '<DATE>', 'dump-<HASH>' ],
				$line
			),
			$this->executor->lines()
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
