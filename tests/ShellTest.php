<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\Shell;
use PHPUnit\Framework\TestCase;

final class ShellTest extends TestCase {

	/** @var array<string, mixed> */
	private array $env;

	protected function setUp(): void {
		$this->env = $_ENV;
	}

	protected function tearDown(): void {
		$_ENV = $this->env;
		putenv( 'WP_MOVE_SHELL_TEST' );
	}

	public function test_the_command_gets_the_environment_of_the_process(): void {
		// What `WP_CLI::launch()` loses: WP-CLI 3 passes $_ENV alone as soon
		// as it holds anything (e.g. a `.env` loaded by wp-config.php), WP-CLI
		// 2.12 passes nothing. `rsync` and `ssh` need PATH and SSH_AUTH_SOCK.
		$_ENV['DB_NAME'] = 'wp';
		putenv( 'WP_MOVE_SHELL_TEST=inherited' );

		$result = ( new Shell() )->run( 'printf "%s|%s" "$WP_MOVE_SHELL_TEST" "$PATH"' );

		$this->assertSame( 'inherited|' . getenv( 'PATH' ), $result->stdout );
	}

	public function test_a_value_is_never_searched_for_environment_placeholders(): void {
		// Symfony's own placeholders: a value read from a stage holding one
		// must stay inside its quotes.
		putenv( 'WP_MOVE_SHELL_TEST=leaked; echo injected' );

		$result = ( new Shell() )->run( 'echo ' . escapeshellarg( 'wp_x"${:WP_MOVE_SHELL_TEST}"' ) . ' ' . escapeshellarg( '"${:WP_MOVE_SHELL_UNDEFINED}"' ) );

		$this->assertSame( "wp_x\"\${:WP_MOVE_SHELL_TEST}\" \"\${:WP_MOVE_SHELL_UNDEFINED}\"\n", $result->stdout );
		$this->assertSame( 0, $result->exit_code );
	}

	public function test_output_and_exit_code_are_captured(): void {
		$result = ( new Shell() )->run( 'echo out; echo err >&2; exit 3' );

		$this->assertSame( 'echo out; echo err >&2; exit 3', $result->command );
		$this->assertSame( 3, $result->exit_code );
		$this->assertSame( "out\n", $result->stdout );
		$this->assertSame( "err\n", $result->stderr );
	}

	public function test_a_missing_binary_is_a_failed_result(): void {
		$result = ( new Shell() )->run( 'wp-move-no-such-binary' );

		$this->assertSame( 127, $result->exit_code );
		$this->assertStringContainsString( 'wp-move-no-such-binary', $result->stderr );
	}

	public function test_a_listener_gets_the_output_as_it_comes(): void {
		$listener = new RecordingProcessListener();

		$result = ( new Shell() )->run( 'echo out; sleep 0.2; echo err >&2; exit 3', $listener );

		// Two chunks at least: the sleep separates them.
		$this->assertGreaterThanOrEqual( 2, count( $listener->outputs ) );
		$this->assertSame( "out\nerr\n", $listener->output() );
		$this->assertSame( 3, $result->exit_code );
		$this->assertSame( "out\n", $result->stdout );
		$this->assertSame( "err\n", $result->stderr );
	}

	public function test_a_listener_gets_ticks_while_the_command_runs(): void {
		$listener = new RecordingProcessListener();

		$result = ( new Shell() )->run( 'sleep 0.35', $listener );

		// About ten a second, not one per check.
		$this->assertGreaterThanOrEqual( 2, $listener->ticks );
		$this->assertLessThanOrEqual( 10, $listener->ticks );
		$this->assertSame( 0, $result->exit_code );
		$this->assertSame( [], $listener->outputs );
	}

	public function test_a_listener_does_not_hold_back_a_quick_command(): void {
		// The quickest of a few runs: a busy machine may slow one of them down.
		$durations = [];
		for ( $run = 0; $run < 5; $run++ ) {
			$started_at = hrtime( true );
			( new Shell() )->run( 'true', new RecordingProcessListener() );
			$durations[] = ( hrtime( true ) - $started_at ) / 1e9;
		}

		// Not a full tick of waiting.
		$this->assertLessThan( 0.1, min( $durations ) );
	}

	public function test_large_outputs_on_both_streams_do_not_block_a_listener(): void {
		$listener = new RecordingProcessListener();

		$result = ( new Shell() )->run( 'head -c 300000 /dev/zero | tr "\0" e >&2; head -c 300000 /dev/zero | tr "\0" o', $listener );

		$this->assertSame( 300000, strlen( $result->stdout ) );
		$this->assertSame( 300000, strlen( $result->stderr ) );
		$this->assertSame( 600000, strlen( $listener->output() ) );
	}

	public function test_only_the_end_of_a_long_output_is_kept(): void {
		// Over five times the limit on each stream, then a last line to keep.
		$command = 'head -c 6000 /dev/zero | tr "\0" o; echo; echo last out; head -c 6000 /dev/zero | tr "\0" e >&2; echo last err >&2';

		$result = ( new Shell( 1000 ) )->run( $command );

		$this->assertSame( 1000, strlen( $result->stdout ) );
		$this->assertSame( str_repeat( 'o', 990 ) . "\nlast out\n", $result->stdout );
		$this->assertSame( 1000, strlen( $result->stderr ) );
		$this->assertSame( str_repeat( 'e', 991 ) . "last err\n", $result->stderr );
	}

	public function test_a_listener_still_gets_the_whole_output_beyond_the_limit(): void {
		$listener = new RecordingProcessListener();

		$result = ( new Shell( 1000 ) )->run( 'head -c 6000 /dev/zero | tr "\0" o; echo last', $listener );

		$this->assertSame( str_repeat( 'o', 6000 ) . "last\n", $listener->output() );
		$this->assertSame( str_repeat( 'o', 995 ) . "last\n", $result->stdout );
	}

	public function test_an_output_under_the_limit_is_kept_whole(): void {
		$result = ( new Shell( 1000 ) )->run( 'printf "%s" "$(head -c 1000 /dev/zero | tr "\0" o)"' );

		$this->assertSame( str_repeat( 'o', 1000 ), $result->stdout );
	}

	public function test_large_outputs_on_both_streams_do_not_block(): void {
		// More than a pipe buffer on each stream.
		$result = ( new Shell() )->run( 'head -c 300000 /dev/zero | tr "\0" e >&2; head -c 300000 /dev/zero | tr "\0" o' );

		$this->assertSame( 300000, strlen( $result->stdout ) );
		$this->assertSame( 300000, strlen( $result->stderr ) );
	}
}
