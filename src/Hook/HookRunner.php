<?php

namespace n5s\WpCliMove\Hook;

use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Sync\Transfer;

/**
 * Runs the hooks of a sync, each as one step
 *
 * Hooks are writes: a dry run lists them and runs none.
 */
final class HookRunner {

	public function __construct(
		private readonly Reporter $reporter,
		private readonly Hooks $hooks,
	) {
	}

	/**
	 * @throws ProcessFailedException When a hook whose failure is not ignored fails.
	 */
	public function run( Timing $timing, Transfer $transfer ): void {
		foreach ( $this->hooks->get( $transfer->direction, $timing ) as $hook ) {
			$installation = Location::Remote === $hook->location ? $transfer->remote : $transfer->local;
			// What is printed stays on one line: a command may be a YAML block of several.
			$command = trim( (string) preg_replace( '/\s+/', ' ', $hook->command ) );

			try {
				$this->reporter->step(
					$installation->stage,
					"Run hook on {$installation->stage->name}: {$command}",
					function () use ( $hook, $installation ): void {
						// What the hook has to tell: commands end with their outcome
						// (`Success: The cache was flushed.`).
						$lines = array_filter( array_map( trim( ... ), explode( "\n", $this->run_hook( $hook, $installation )->stdout ) ), fn( string $line ): bool => '' !== $line );
						if ( [] !== $lines ) {
							$this->reporter->note( end( $lines ) );
						}
					}
				);
			} catch ( ProcessFailedException $e ) {
				if ( $hook->raise ) {
					throw $e;
				}

				$message = sprintf( 'The hook "%s" failed on %s and was ignored.', $command, $installation->stage->name );
				$output  = $e->get_process_result()->get_output();
				$this->reporter->warning( '' === $output ? $message : $message . "\n" . $output );
			}
		}
	}

	/**
	 * @throws ProcessFailedException
	 */
	private function run_hook( Hook $hook, Installation $installation ): ProcessResult {
		$wp_command = $hook->get_wp_command();

		return null !== $wp_command ? $installation->wp( $wp_command ) : $installation->shell( $hook->command );
	}
}
