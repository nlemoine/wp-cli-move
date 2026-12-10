<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Hook\Hook;
use n5s\WpCliMove\Hook\HookRunner;
use n5s\WpCliMove\Hook\Hooks;
use n5s\WpCliMove\Hook\Location;
use n5s\WpCliMove\Hook\Timing;
use n5s\WpCliMove\Process\CommandKind;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ReportingExecutor;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Commands run by the hooks of a sync.
 */
final class HookRunnerTest extends TestCase {

	private RecordingReporter $reporter;

	private RecordingExecutor $executor;

	protected function setUp(): void {
		$this->reporter = new RecordingReporter();
		$this->executor = new RecordingExecutor();
	}

	public function test_the_hooks_of_a_pull_run_in_order_where_they_are_declared(): void {
		$hooks = new Hooks(
			[
				'pull' => [
					'before' => [ new Hook( 'npm run build' ) ],
					'after'  => [
						new Hook( 'wp plugin deactivate wordfence' ),
						new Hook( 'wp cache flush', Location::Remote ),
						new Hook( 'ls -la | wc -l', Location::Remote ),
						new Hook( 'wp option get home > home.txt' ),
					],
				],
				'push' => [
					'after' => [ new Hook( 'wp push only' ) ],
				],
			]
		);

		$this->run_hooks( $hooks, Timing::After, Direction::Pull );

		$this->assertSame(
			[
				'@local wp plugin deactivate wordfence',
				'@prod wp cache flush',
				"@prod ssh -T -q 'deploy@example.com' 'cd '\\''/var/www/html'\\'' || exit; ls -la | wc -l'",
				"@local cd '/srv/local' || exit; wp option get home > home.txt",
			],
			$this->executor->lines()
		);
		$this->assertSame(
			[
				'@local Run hook on @local: wp plugin deactivate wordfence',
				'@prod Run hook on @prod: wp cache flush',
				'@prod Run hook on @prod: ls -la | wc -l',
				'@local Run hook on @local: wp option get home > home.txt',
			],
			$this->reporter->steps()
		);

		[ $local_wp, $remote_wp, $remote_shell, $local_shell ] = $this->executor->commands();
		$this->assertSame( CommandKind::Wp, $local_wp->kind );
		$this->assertFalse( $local_wp->remote );
		$this->assertSame( CommandKind::Wp, $remote_wp->kind );
		$this->assertTrue( $remote_wp->remote );
		$this->assertSame( CommandKind::Raw, $remote_shell->kind );
		$this->assertTrue( $remote_shell->remote );
		$this->assertSame( CommandKind::Raw, $local_shell->kind );
		$this->assertFalse( $local_shell->remote );
	}

	public function test_local_and_remote_do_not_depend_on_the_direction(): void {
		$hooks = new Hooks(
			[
				'push' => [
					'before' => [
						new Hook( 'npm run build' ),
						new Hook( 'wp maintenance-mode activate', Location::Remote ),
					],
				],
			]
		);

		$this->run_hooks( $hooks, Timing::Before, Direction::Push );

		$this->assertSame(
			[
				"@local cd '/srv/local' || exit; npm run build",
				'@prod wp maintenance-mode activate',
			],
			$this->executor->lines()
		);
	}

	public function test_a_command_of_several_lines_is_printed_on_one(): void {
		$this->executor->fail( '@local', 'make assets' );
		$hooks = new Hooks( [ 'push' => [ 'before' => [ new Hook( "make assets\n  make\ttranslations\n", Location::Local, false ) ] ] ] );

		$this->run_hooks( $hooks, Timing::Before, Direction::Push );

		// Run as written.
		$this->assertSame( [ "@local cd '/srv/local' || exit; make assets\n  make\ttranslations\n" ], $this->executor->lines() );
		$this->assertSame(
			[
				'step @local Run hook on @local: make assets make translations',
				"warning The hook \"make assets make translations\" failed on @local and was ignored.\nError: it failed.",
			],
			$this->reporter->events()
		);
	}

	/**
	 * @return iterable<string, array{string, list<string>}>
	 */
	public static function hook_output_provider(): iterable {
		yield 'one line' => [ "Success: The cache was flushed.\n", [ 'note Success: The cache was flushed.' ] ];
		yield 'several lines: the last one' => [ "Flushing...\n  Success: Rewrite rules flushed.  \n\n", [ 'note Success: Rewrite rules flushed.' ] ];
		yield 'Windows line endings' => [ "Flushing...\r\nDone.\r\n", [ 'note Done.' ] ];
		yield 'nothing printed' => [ " \n", [] ];
	}

	/**
	 * @dataProvider hook_output_provider
	 *
	 * @param list<string> $expected
	 */
	#[DataProvider( 'hook_output_provider' )]
	public function test_the_step_of_a_hook_tells_the_last_line_it_printed( string $stdout, array $expected ): void {
		$this->executor->answer( '@local', 'cache flush', $stdout );

		$this->run_hooks( new Hooks( [ 'pull' => [ 'after' => [ new Hook( 'wp cache flush' ) ] ] ] ), Timing::After, Direction::Pull );

		$this->assertSame( [ 'step @local Run hook on @local: wp cache flush', ...$expected ], $this->reporter->events() );
	}

	public function test_no_hook_runs_nothing(): void {
		$this->run_hooks( new Hooks(), Timing::Before, Direction::Pull );
		$this->run_hooks( new Hooks(), Timing::After, Direction::Push );

		$this->assertSame( [], $this->executor->lines() );
		$this->assertSame( [], $this->reporter->events() );
	}

	public function test_a_failed_hook_stops_the_hooks_after_it(): void {
		$this->executor->fail( '@prod', 'cache flush' );
		$hooks = new Hooks(
			[
				'pull' => [
					'after' => [
						new Hook( 'wp cache flush', Location::Remote ),
						new Hook( 'wp rewrite flush' ),
					],
				],
			]
		);

		try {
			$this->run_hooks( $hooks, Timing::After, Direction::Pull );
			$this->fail( 'The failure of the hook should go up.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertSame( 'wp cache flush', $e->get_process_result()->command );
		}

		$this->assertSame( [ '@prod wp cache flush' ], $this->executor->lines() );
		$this->assertSame( [], $this->reporter->warnings() );
	}

	public function test_a_failed_hook_that_does_not_raise_is_a_warning(): void {
		$this->executor
			->fail( '@prod', 'cache flush', "Error: the cache could not be flushed.\n" )
			->fail( '@local', 'quiet', '' );
		$hooks = new Hooks(
			[
				'pull' => [
					'after' => [
						new Hook( 'wp cache flush', Location::Remote, false ),
						new Hook( 'make quiet', Location::Local, false ),
						new Hook( 'wp rewrite flush' ),
					],
				],
			]
		);

		$this->run_hooks( $hooks, Timing::After, Direction::Pull );

		$this->assertSame(
			[
				'@prod wp cache flush',
				"@local cd '/srv/local' || exit; make quiet",
				'@local wp rewrite flush',
			],
			$this->executor->lines()
		);
		$this->assertSame(
			[
				'step @prod Run hook on @prod: wp cache flush',
				"warning The hook \"wp cache flush\" failed on @prod and was ignored.\nError: the cache could not be flushed.",
				'step @local Run hook on @local: make quiet',
				'warning The hook "make quiet" failed on @local and was ignored.',
				'step @local Run hook on @local: wp rewrite flush',
			],
			$this->reporter->events()
		);
	}

	public function test_a_dry_run_lists_the_hooks_and_runs_none(): void {
		$hooks = new Hooks(
			[
				'push' => [
					'after' => [
						new Hook( 'wp cache flush', Location::Remote ),
						new Hook( 'npm run notify' ),
					],
				],
			]
		);

		$this->run_hooks( $hooks, Timing::After, Direction::Push, new ReportingExecutor( new DryRunExecutor( $this->executor ), $this->reporter ) );

		$this->assertSame( [], $this->executor->lines() );
		$this->assertSame(
			[
				'step @prod Run hook on @prod: wp cache flush',
				'command @prod wp cache flush',
				'step @local Run hook on @local: npm run notify',
				"command @local cd '/srv/local' || exit; npm run notify",
			],
			$this->reporter->events()
		);
	}

	private function run_hooks( Hooks $hooks, Timing $timing, Direction $direction, ?Executor $executor = null ): void {
		$executor ??= $this->executor;
		$transfer   = new Transfer(
			$direction,
			new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $executor ),
			new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ) ), $executor )
		);

		( new HookRunner( $this->reporter, $hooks ) )->run( $timing, $transfer );
	}
}
