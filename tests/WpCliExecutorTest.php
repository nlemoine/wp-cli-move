<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\WpCli\WpCliExecutor;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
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
		// WP-CLI reads an alias from the first argument only: runcommand()
		// would put them before it. Local ones are not forwarded.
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

	public function test_a_raw_command_runs_as_is(): void {
		$this->set_runtime_config( [ 'debug' => true ] );
		$line = "ssh -T -q 'deploy@example.com' 'rm '\\''/var/www/html/dump.sql'\\'''";

		$this->assertSame( $line, ( new WpCliExecutor() )->describe( Command::raw( $line, '@prod', true ) ) );
		$this->assertSame( "rm '/tmp/dump.sql'", ( new WpCliExecutor() )->describe( Command::raw( "rm '/tmp/dump.sql'", '@local', false ) ) );
	}

	public function test_a_raw_command_runs_with_the_environment_of_the_process(): void {
		// `WP_CLI::launch()` would not pass it on: rsync and ssh need it.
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

	public function test_runcommand_sees_no_global_parameter_for_an_alias_command(): void {
		$this->set_runtime_config( [ 'debug' => true ] );
		$argv            = $GLOBALS['argv'];
		$GLOBALS['argv'] = [ '/usr/local/bin/wp', 'move', 'pull', 'prod', '--debug' ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.

		try {
			$seen = ( new ReflectionMethod( WpCliExecutor::class, 'without_runtime_args' ) )->invoke( null, fn(): mixed => $GLOBALS['argv'] );
			$this->assertSame( [ '/usr/local/bin/wp' ], $seen );
			$this->assertSame( [ '/usr/local/bin/wp', 'move', 'pull', 'prod', '--debug' ], $GLOBALS['argv'] );
		} finally {
			$GLOBALS['argv'] = $argv; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.
		}
	}

	/**
	 * @param array<string, mixed> $runtime_config
	 */
	private function set_runtime_config( array $runtime_config ): void {
		( new ReflectionProperty( Runner::class, 'runtime_config' ) )->setValue( WP_CLI::get_runner(), $runtime_config );
	}
}
