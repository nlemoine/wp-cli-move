<?php

namespace n5s\WpCliMove\WpCli;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\CommandKind;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Process\Shell;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Runs WP-CLI commands with `WP_CLI::runcommand()`, shell commands with a
 * {@see Shell}
 */
final class WpCliExecutor implements Executor {

	/**
	 * Global parameters bound to the local install or to the connection: an
	 * alias command must not inherit them.
	 */
	private const LOCAL_RUNTIME_ARGS = [ 'path', 'url', 'user', 'ssh', 'http', 'require', 'exec', 'prompt' ];

	public function __construct( private readonly Shell $shell = new Shell() ) {
	}

	public function run( Command $command ): ProcessResult {
		$process_result = CommandKind::Wp === $command->kind ? $this->run_wp( $command ) : $this->shell->run( $command->line );

		if ( ! $process_result->is_successful() ) {
			throw new ProcessFailedException( $process_result );
		}

		return $process_result;
	}

	private function run_wp( Command $command ): ProcessResult {
		$arguments  = self::get_arguments( $command );
		$runcommand = fn(): object => WP_CLI::runcommand(
			$arguments,
			[
				'return'     => 'all',
				'exit_error' => false,
			]
		);

		/** @var object{'command': string, 'stdout': string, 'stderr': string, 'return_code': int} $result */
		$result = $command->remote ? self::without_runtime_args( $runcommand ) : $runcommand();

		return new ProcessResult(
			command: $this->describe( $command ),
			exit_code: $result->return_code,
			stdout: $result->stdout,
			stderr: $result->stderr,
		);
	}

	public function describe( Command $command ): string {
		return CommandKind::Wp === $command->kind ? 'wp ' . self::get_arguments( $command ) : $command->line;
	}

	/**
	 * Get what follows `wp`, the alias and its global parameters first for a remote stage
	 */
	private static function get_arguments( Command $command ): string {
		$line = trim( $command->line );
		if ( ! $command->remote ) {
			return $line;
		}

		return implode( ' ', array_filter( [ $command->stage, self::get_forwarded_runtime_args(), $line ] ) );
	}

	/**
	 * Get the global parameters `wp move` was called with, for an alias command
	 *
	 * `WP_CLI::runcommand()` puts them before the command, but WP-CLI only
	 * reads an alias from the very first argument: `wp --debug @prod ...` is
	 * not a valid command. They are moved after the alias instead (see
	 * {@see self::get_arguments()}), without the ones that point to the
	 * local install or would override the alias connection.
	 *
	 * @return string
	 */
	private static function get_forwarded_runtime_args(): string {
		$forwarded = array_diff_key( self::get_runtime_config(), array_flip( self::LOCAL_RUNTIME_ARGS ) );
		$forwarded = array_filter( $forwarded, fn( mixed $value ): bool => is_string( $value ) || true === $value || is_array( $value ) );

		/** @var array<string, string|true|list<string>> $forwarded */
		return trim( Utils\assoc_args_to_str( $forwarded ) );
	}

	/**
	 * Run a callback while `WP_CLI::runcommand()` sees no global parameter
	 *
	 * `runcommand()` reads them back from `$GLOBALS['argv']`, there is no
	 * option to leave them out.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private static function without_runtime_args( callable $callback ): mixed {
		$argv = $GLOBALS['argv'] ?? null;
		if ( ! is_array( $argv ) || [] === self::get_runtime_config() ) {
			return $callback();
		}

		// The script path only: what follows is the `move` command and its
		// global parameters, which runcommand() would parse again.
		$GLOBALS['argv'] = array_slice( $argv, 0, 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.
		try {
			return $callback();
		} finally {
			$GLOBALS['argv'] = $argv; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.
		}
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
