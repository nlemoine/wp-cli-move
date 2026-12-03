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

	public function test_large_outputs_on_both_streams_do_not_block(): void {
		// More than a pipe buffer on each stream.
		$result = ( new Shell() )->run( 'head -c 300000 /dev/zero | tr "\0" e >&2; head -c 300000 /dev/zero | tr "\0" o' );

		$this->assertSame( 300000, strlen( $result->stdout ) );
		$this->assertSame( 300000, strlen( $result->stderr ) );
	}
}
