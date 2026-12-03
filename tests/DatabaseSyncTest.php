<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\MoveCommand;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WP_CLI;
use WP_CLI\Loggers\Execution;

/**
 * Sequence of commands run by the database pull and push.
 */
final class DatabaseSyncTest extends TestCase {

	private const EXPORT = "db export --add-drop-table --all-tablespaces --single-transaction --quick --lock-tables='false' -";

	private Execution $logger;

	private RecordingExecutor $executor;

	private string $local_path;

	protected function setUp(): void {
		$this->logger = new Execution();
		WP_CLI::set_logger( $this->logger );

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
		$this->assertStringContainsString( "Could not restore the local database, import {$this->local_path}/dump.sql manually.", $this->logger->stderr );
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
		$this->assertStringContainsString( 'The database of @local does not exist yet, nothing to back up: creating it.', $this->logger->stdout );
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

	private function pull( ?Executor $executor = null ): void {
		( new ReflectionMethod( MoveCommand::class, 'pull_db' ) )->invoke( new MoveCommand(), $this->transfer( Direction::Pull, $executor ?? $this->executor ), null, true );
	}

	private function push( ?Executor $executor = null ): void {
		( new ReflectionMethod( MoveCommand::class, 'push_db' ) )->invoke( new MoveCommand(), $this->transfer( Direction::Push, $executor ?? $this->executor ), null, true );
	}

	private function transfer( Direction $direction, Executor $executor ): Transfer {
		return new Transfer(
			$direction,
			new Installation( new Stage( '@local', $this->local_path, new LocalConnection(), 'https://example.test' ), $executor ),
			new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ), 'https://example.org' ), $executor )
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
