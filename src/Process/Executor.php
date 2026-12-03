<?php

namespace n5s\WpCliMove\Process;

/**
 * Runs the processes `wp move` spawns
 */
interface Executor {

	/**
	 * @throws ProcessFailedException When the exit code is not 0.
	 */
	public function run( Command $command ): ProcessResult;

	/**
	 * The command line {@see self::run()} executes, as it is printed and
	 * stored in {@see ProcessResult::$command}.
	 */
	public function describe( Command $command ): string;
}
