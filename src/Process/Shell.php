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
	 * Bytes kept of each output stream, the last ones.
	 *
	 * `wp move` runs before WP-CLI raises the memory limit: the first rsync
	 * of a large uploads directory prints over a hundred megabytes with
	 * `--progress`. The end of an output is what tells why a command failed.
	 */
	public const OUTPUT_LIMIT = 16 * 1024 * 1024;

	/**
	 * @param int $output_limit Bytes kept of each output stream, the last ones.
	 */
	public function __construct(
		private readonly int $output_limit = self::OUTPUT_LIMIT,
	) {
	}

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
		//
		// Not Process::fromShellCommandline(): it replaces `"${:NAME}"` with
		// the value of an environment variable anywhere in the line, inside
		// an escaped value too, and a value read from a stage (a table name,
		// a home URL) would bring one out of its quotes. A list is never
		// searched for placeholders. Windows has no /bin/sh.
		$process = '\\' === DIRECTORY_SEPARATOR
			? Process::fromShellCommandline( $command, null, getenv(), null, null )
			: new Process( [ '/bin/sh', '-c', $command ], null, getenv(), null, null );

		// Process would keep the whole output: only its end is kept, here.
		$process->disableOutput();
		$stdout   = '';
		$stderr   = '';
		$callback = function ( string $type, string $output ) use ( &$stdout, &$stderr, $listener ): void {
			// Appended in place: a concatenation would copy the kept output on every chunk.
			if ( Process::ERR === $type ) {
				$stderr .= $output;
				$stderr  = $this->keep_end( $stderr );
			} else {
				$stdout .= $output;
				$stdout  = $this->keep_end( $stdout );
			}

			$listener?->on_output( $output );
		};

		if ( null === $listener ) {
			$process->run( $callback );
		} else {
			self::follow( $process, $callback, $listener );
		}

		return new ProcessResult(
			command: $command,
			exit_code: $process->getExitCode() ?? -1,
			stdout: substr( $stdout, -$this->output_limit ),
			stderr: substr( $stderr, -$this->output_limit ),
		);
	}

	/**
	 * Cut an output to its last bytes once it outgrew the limit by a quarter
	 *
	 * Not on every chunk: each cut copies the whole kept output.
	 */
	private function keep_end( string $output ): string {
		return strlen( $output ) > $this->output_limit + intdiv( $this->output_limit, 4 ) ? substr( $output, -$this->output_limit ) : $output;
	}

	/**
	 * Run a process, telling a listener what it prints and that it still runs
	 *
	 * @param Process $process
	 * @param callable(string, string): void $callback Gets the output as it comes.
	 * @param ProcessListener $listener
	 */
	private static function follow( Process $process, callable $callback, ProcessListener $listener ): void {
		$process->start( $callback );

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
