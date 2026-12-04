<?php

namespace n5s\WpCliMove\Process;

/**
 * Follows a process while it runs
 */
interface ProcessListener {

	/**
	 * The process printed something, on stdout or stderr
	 *
	 * @param string $output A chunk as it was read: it may end in the middle of a line.
	 */
	public function on_output( string $output ): void;

	/**
	 * The process is still running, called about ten times a second
	 */
	public function on_tick(): void;
}
