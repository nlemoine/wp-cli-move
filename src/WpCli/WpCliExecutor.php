<?php

namespace n5s\WpCliMove\WpCli;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\CommandKind;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessListener;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Process\Shell;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Runs WP-CLI commands and shell commands, both with a {@see Shell}
 *
 * A WP-CLI command is launched the way `WP_CLI::runcommand()` launches one
 * (same PHP binary, same script), but by this class: `runcommand()` puts the
 * global parameters before an alias, where WP-CLI does not read it, and reads
 * the two output streams one after the other, which blocks on a command that
 * fills the second one first.
 */
final class WpCliExecutor implements Executor {

	/**
	 * Global parameters bound to the local install or to the connection: an
	 * alias command must not inherit them.
	 */
	private const LOCAL_RUNTIME_ARGS = [ 'path', 'url', 'user', 'ssh', 'http', 'require', 'exec' ];

	/**
	 * Global parameters no command gets: nobody answers a prompt, and what a
	 * command prints is captured, never shown as is. `--quiet` would only
	 * drop what is read from it: `wp db prefix` prints with `WP_CLI::log()`.
	 */
	private const CHILD_EXCLUDED_RUNTIME_ARGS = [ 'prompt', 'quiet' ];

	/**
	 * @param Shell $shell
	 * @param ProcessListener|null $listener Follows every command while it runs.
	 */
	public function __construct(
		private readonly Shell $shell = new Shell(),
		private readonly ?ProcessListener $listener = null,
	) {
	}

	public function run( Command $command ): ProcessResult {
		$process_result = CommandKind::Wp === $command->kind ? $this->run_wp( $command ) : $this->shell->run( $command->line, $this->listener );

		if ( ! $process_result->is_successful() ) {
			throw new ProcessFailedException( $process_result );
		}

		return $process_result;
	}

	private function run_wp( Command $command ): ProcessResult {
		$result = $this->shell->run( self::get_command_line( $command ), $this->listener );

		return new ProcessResult(
			command: $this->describe( $command ),
			exit_code: $result->exit_code,
			stdout: trim( $result->stdout ),
			stderr: trim( $result->stderr ),
		);
	}

	public function describe( Command $command ): string {
		return CommandKind::Wp === $command->kind ? 'wp ' . self::get_arguments( $command ) : $command->line;
	}

	/**
	 * Get the command line that runs a WP-CLI command
	 *
	 * What `WP_CLI::runcommand()` builds: the PHP binary and the script of the
	 * running WP-CLI, the global parameters, the command. It inherits the
	 * working directory and the environment.
	 */
	private static function get_command_line( Command $command ): string {
		/** @var list<string> $argv */
		$argv = $GLOBALS['argv'];

		$arguments = $command->remote
			? self::get_arguments( $command )
			// A local command keeps the global parameters `wp move` was called with.
			: implode( ' ', array_filter( [ self::get_runtime_args( self::CHILD_EXCLUDED_RUNTIME_ARGS ), trim( $command->line ) ] ) );

		return implode( ' ', [ escapeshellarg( Utils\get_php_binary() ), escapeshellarg( $argv[0] ), $arguments ] );
	}

	/**
	 * Get what follows `wp`, as printed: the alias and its global parameters first for a remote stage
	 */
	private static function get_arguments( Command $command ): string {
		$line = trim( $command->line );
		if ( ! $command->remote ) {
			return $line;
		}

		// WP-CLI only reads an alias from the very first argument: the global
		// parameters come after it, without the ones that point to the local
		// install or would override the connection of the alias.
		return implode( ' ', array_filter( [ $command->stage, self::get_runtime_args( [ ...self::LOCAL_RUNTIME_ARGS, ...self::CHILD_EXCLUDED_RUNTIME_ARGS ] ), $line ] ) );
	}

	/**
	 * Get the global parameters `wp move` was called with, as arguments
	 *
	 * @param list<string> $excluded Names of the ones to leave out.
	 */
	private static function get_runtime_args( array $excluded ): string {
		$runtime_args = array_diff_key( self::get_runtime_config(), array_flip( $excluded ) );
		$runtime_args = array_filter( $runtime_args, fn( mixed $value ): bool => is_string( $value ) || true === $value || is_array( $value ) );

		/** @var array<string, string|true|list<string>> $runtime_args */
		return trim( Utils\assoc_args_to_str( $runtime_args ) );
	}

	/**
	 * Get the global parameters of the running command
	 *
	 * @return array<string, mixed>
	 */
	private static function get_runtime_config(): array {
		// A magic property: `??` would call the missing __isset().
		return WP_CLI::get_runner()->runtime_config;
	}
}
