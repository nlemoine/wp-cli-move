<?php

namespace n5s\WpCliMove\Process;

use RuntimeException;

/**
 * Runs a shell command and captures its output
 *
 * Not `WP_CLI::launch()`: it does not give the command the environment of
 * `wp move`. WP-CLI 2.12 passes an empty one, WP-CLI 3 passes `$_ENV` as soon
 * as it holds anything (a `.env` loaded by `wp-config.php` is enough). Either
 * way `PATH` falls back to the default of the shell, so `rsync` may not be the
 * one of the user, and `SSH_AUTH_SOCK` is lost, so `ssh` has no agent.
 */
final class Shell {

	/**
	 * @throws RuntimeException When the command cannot be started.
	 */
	public function run( string $command ): ProcessResult {
		// A file, not a pipe: reading two pipes one after the other blocks as
		// soon as the command fills the one that is not being read.
		$stderr = tmpfile();
		if ( false === $stderr ) {
			throw new RuntimeException( 'Could not create a temporary file.' );
		}

		$descriptors = [
			0 => STDIN,
			1 => [ 'pipe', 'w' ],
			2 => $stderr,
		];

		// No environment given: the command inherits the one of this process.
		$process = proc_open( $command, $descriptors, $pipes );
		if ( ! is_resource( $process ) ) {
			fclose( $stderr );
			throw new RuntimeException( sprintf( 'Could not run %s', $command ) );
		}

		$stdout = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		$exit_code = proc_close( $process );

		rewind( $stderr );
		$errors = stream_get_contents( $stderr );
		fclose( $stderr );

		return new ProcessResult(
			command: $command,
			exit_code: $exit_code,
			stdout: false === $stdout ? '' : $stdout,
			stderr: false === $errors ? '' : $errors,
		);
	}
}
