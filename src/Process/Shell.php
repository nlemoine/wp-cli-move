<?php

namespace n5s\WpCliMove\Process;

use Symfony\Component\Process\Process;

/**
 * Runs a shell command line and captures what it prints
 */
final class Shell {

	/**
	 * Time between two ticks of a listener, in seconds.
	 */
	private const TICK_INTERVAL = 0.1;

	/**
	 * Time between two checks of a running process, in microseconds: short,
	 * so that a quick command is not held back until the next tick.
	 */
	private const CHECK_INTERVAL = 10000;

	/**
	 * @param string $command A shell command line, pipes and redirections included.
	 * @param ProcessListener|null $listener Gets the output as it comes and regular ticks.
	 * @throws \RuntimeException When the command cannot be started.
	 */
	public function run( string $command, ?ProcessListener $listener = null ): ProcessResult {
		// The whole environment is given: left to itself, Process only passes
		// the variables PHP started with (and $_ENV), so one set since with
		// putenv() would be lost. `rsync` and `ssh` need the PATH and the
		// SSH_AUTH_SOCK this process really has. No timeout: a sync takes
		// the time it takes.
		$process = Process::fromShellCommandline( $command, null, getenv(), null, null );

		if ( null === $listener ) {
			$process->run();
		} else {
			self::follow( $process, $listener );
		}

		return new ProcessResult(
			command: $command,
			exit_code: $process->getExitCode() ?? -1,
			stdout: $process->getOutput(),
			stderr: $process->getErrorOutput(),
		);
	}

	/**
	 * Run a process, telling a listener what it prints and that it still runs
	 *
	 * The output is still captured: the callback only gets a copy.
	 */
	private static function follow( Process $process, ProcessListener $listener ): void {
		$process->start(
			static function ( string $type, string $output ) use ( $listener ): void {
				$listener->on_output( $output );
			}
		);

		$last_tick = hrtime( true ) / 1e9;
		// Checking the process is what reads its pipes and calls the callback.
		while ( $process->isRunning() ) {
			$now = hrtime( true ) / 1e9;
			if ( $now - $last_tick >= self::TICK_INTERVAL ) {
				$listener->on_tick();
				$last_tick = $now;
			}
			usleep( self::CHECK_INTERVAL );
		}

		// Reads what is left in the pipes.
		$process->wait();
	}
}
