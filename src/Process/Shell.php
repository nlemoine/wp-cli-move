<?php

namespace n5s\WpCliMove\Process;

use Symfony\Component\Process\Process;

/**
 * Runs a shell command line and captures what it prints
 */
final class Shell {

	/**
	 * @param string $command A shell command line, pipes and redirections included.
	 * @throws \RuntimeException When the command cannot be started.
	 */
	public function run( string $command ): ProcessResult {
		// The whole environment is given: left to itself, Process only passes
		// the variables PHP started with (and $_ENV), so one set since with
		// putenv() would be lost. `rsync` and `ssh` need the PATH and the
		// SSH_AUTH_SOCK this process really has. No timeout: a sync takes
		// the time it takes.
		$process = Process::fromShellCommandline( $command, null, getenv(), null, null );
		$process->run();

		return new ProcessResult(
			command: $command,
			exit_code: $process->getExitCode() ?? -1,
			stdout: $process->getOutput(),
			stderr: $process->getErrorOutput(),
		);
	}
}
