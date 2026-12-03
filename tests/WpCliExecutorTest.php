<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\WpCli\WpCliExecutor;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_CLI;
use WP_CLI\Runner;

/**
 * Unit tests for the command lines WpCliExecutor runs.
 */
final class WpCliExecutorTest extends TestCase {

	protected function setUp(): void {
		// Set by WP-CLI before any command runs.
		$this->set_runtime_config( [] );
	}

	protected function tearDown(): void {
		$this->set_runtime_config( [] );
	}

	public function test_a_local_command_runs_as_is(): void {
		$this->set_runtime_config( [ 'debug' => true ] );

		$this->assertSame( 'wp db prefix', ( new WpCliExecutor() )->describe( Command::wp( ' db prefix ', '@local', false ) ) );
	}

	public function test_a_remote_command_runs_through_its_alias(): void {
		$this->assertSame( 'wp @prod db prefix', ( new WpCliExecutor() )->describe( Command::wp( 'db prefix', '@prod', true ) ) );
	}

	public function test_alias_commands_get_the_global_parameters_after_the_alias(): void {
		// WP-CLI reads an alias from the first argument only. Local ones are
		// not forwarded.
		$this->set_runtime_config(
			[
				'debug'    => true,
				'path'     => '/local/wp',
				'url'      => 'https://example.test',
				'ssh-args' => [ '-v' ],
			]
		);

		$this->assertSame( "wp @prod --debug --ssh-args='-v' db prefix", ( new WpCliExecutor() )->describe( Command::wp( 'db prefix', '@prod', true ) ) );
	}

	public function test_quiet_is_not_forwarded_to_an_alias_command(): void {
		// The output is captured: quiet would only empty what is read from it.
		$this->set_runtime_config(
			[
				'debug' => true,
				'quiet' => true,
			]
		);

		$this->assertSame( 'wp @prod --debug db prefix', ( new WpCliExecutor() )->describe( Command::wp( 'db prefix', '@prod', true ) ) );
	}

	public function test_a_raw_command_runs_as_is(): void {
		$this->set_runtime_config( [ 'debug' => true ] );
		$line = "ssh -T -q 'deploy@example.com' 'rm '\\''/var/www/html/dump.sql'\\'''";

		$this->assertSame( $line, ( new WpCliExecutor() )->describe( Command::raw( $line, '@prod', true ) ) );
		$this->assertSame( "rm '/tmp/dump.sql'", ( new WpCliExecutor() )->describe( Command::raw( "rm '/tmp/dump.sql'", '@local', false ) ) );
	}

	public function test_a_raw_command_runs_with_the_environment_of_the_process(): void {
		// rsync and ssh need it: `WP_CLI::launch()` would not pass it on, and
		// symfony/process drops what was set with putenv() unless told.
		putenv( 'WP_MOVE_EXECUTOR_TEST=inherited' );
		$line = 'printf "%s" "$WP_MOVE_EXECUTOR_TEST"';

		try {
			$result = ( new WpCliExecutor() )->run( Command::raw( $line, '@local', false ) );
		} finally {
			putenv( 'WP_MOVE_EXECUTOR_TEST' );
		}

		$this->assertSame( $line, $result->command );
		$this->assertSame( 'inherited', $result->stdout );
	}

	public function test_a_failed_raw_command_is_thrown_with_its_output(): void {
		try {
			( new WpCliExecutor() )->run( Command::raw( 'echo nope >&2; exit 3', '@local', false ) );
			$this->fail( 'A failed command must throw.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertSame( 3, $e->get_process_result()->exit_code );
			$this->assertSame( "nope\n", $e->get_process_result()->stderr );
		}
	}

	public function test_a_local_command_is_launched_with_the_running_script_and_its_global_parameters(): void {
		$this->set_runtime_config(
			[
				'debug'  => true,
				'path'   => '/local/wp',
				// Nobody answers a prompt.
				'prompt' => true,
				// The output is captured: quiet would only empty what is read from it.
				'quiet'  => true,
			]
		);

		$result = $this->run_with_fake_script( Command::wp( 'option get home', '@local', false ) );

		$this->assertSame( 'wp option get home', $result->command );
		$this->assertSame( [ '--debug', '--path=/local/wp', 'option', 'get', 'home' ], json_decode( $result->stdout, true ) );
	}

	public function test_a_remote_command_is_launched_with_its_alias_first(): void {
		// WP-CLI reads an alias from the first argument only.
		$this->set_runtime_config(
			[
				'debug' => true,
				'path'  => '/local/wp',
				'quiet' => true,
			]
		);

		$result = $this->run_with_fake_script( Command::wp( 'option get home', '@prod', true ) );

		$this->assertSame( 'wp @prod --debug option get home', $result->command );
		$this->assertSame( [ '@prod', '--debug', 'option', 'get', 'home' ], json_decode( $result->stdout, true ) );
	}

	public function test_a_wp_command_may_hold_a_shell_pipeline(): void {
		$result = $this->run_with_fake_script( Command::wp( 'db export - | tr a-z A-Z', '@local', false ) );

		$this->assertSame( '["DB","EXPORT","-"]', $result->stdout );
	}

	public function test_a_wp_command_runs_with_the_environment_of_the_process(): void {
		putenv( 'WP_MOVE_EXECUTOR_TEST=inherited' );

		try {
			$result = $this->run_with_fake_script( Command::wp( 'print-environment', '@local', false ) );
		} finally {
			putenv( 'WP_MOVE_EXECUTOR_TEST' );
		}

		$this->assertSame( 'inherited', $result->stdout );
	}

	public function test_a_failed_wp_command_is_thrown_with_its_output(): void {
		try {
			$this->run_with_fake_script( Command::wp( 'fail', '@prod', true ) );
			$this->fail( 'A failed command must throw.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertSame( 3, $e->get_process_result()->exit_code );
			$this->assertSame( 'wp @prod fail', $e->get_process_result()->command );
			$this->assertSame( 'Error: it failed.', $e->get_process_result()->stderr );
		}
	}

	public function test_a_listener_follows_a_wp_command(): void {
		$listener = new RecordingProcessListener();

		$this->run_with_fake_script( Command::wp( 'option get home', '@local', false ), $listener );

		$this->assertSame( "[\"option\",\"get\",\"home\"]\n", $listener->output() );
	}

	public function test_a_listener_follows_a_raw_command(): void {
		$listener = new RecordingProcessListener();

		( new WpCliExecutor( listener: $listener ) )->run( Command::raw( 'echo out; echo err >&2', '@local', false ) );

		$this->assertSame( "out\nerr\n", $listener->output() );
	}

	/**
	 * Run a command with a script standing for WP-CLI: it prints its
	 * arguments as JSON, one environment variable, or fails
	 */
	private function run_with_fake_script( Command $command, ?RecordingProcessListener $listener = null ): ProcessResult {
		$script = tempnam( sys_get_temp_dir(), 'wp-move-fake-wp' );
		$this->assertIsString( $script );
		file_put_contents(
			$script,
			<<<'PHP'
			<?php
			$arguments = array_slice( $argv, 1 );
			if ( in_array( 'fail', $arguments, true ) ) {
				fwrite( STDERR, "Error: it failed.\n" );
				exit( 3 );
			}
			echo in_array( 'print-environment', $arguments, true ) ? getenv( 'WP_MOVE_EXECUTOR_TEST' ) : json_encode( $arguments );
			echo "\n";
			PHP
		);

		$argv            = $GLOBALS['argv'];
		$GLOBALS['argv'] = [ $script, 'move', 'pull', 'prod' ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.

		try {
			return ( new WpCliExecutor( listener: $listener ) )->run( $command );
		} finally {
			$GLOBALS['argv'] = $argv; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.
			unlink( $script );
		}
	}

	/**
	 * @param array<string, mixed> $runtime_config
	 */
	private function set_runtime_config( array $runtime_config ): void {
		( new ReflectionProperty( Runner::class, 'runtime_config' ) )->setValue( WP_CLI::get_runner(), $runtime_config );
	}
}
