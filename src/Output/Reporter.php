<?php

namespace n5s\WpCliMove\Output;

use Closure;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Stage\Stage;

/**
 * What `wp move` tells the user
 */
interface Reporter {

	/**
	 * Runs one step of a sync and reports how it went
	 *
	 * The exception of a failed step is let through, once reported.
	 *
	 * @template T
	 * @param Stage $stage The stage the step acts on.
	 * @param string $title What the step does, e.g. `Import database`.
	 * @param Closure(): T $callback
	 * @return T What the callback returned.
	 */
	public function step( Stage $stage, string $title, Closure $callback ): mixed;

	/**
	 * Something worth knowing, nothing went wrong
	 */
	public function note( string $message ): void;

	/**
	 * Something went wrong or was skipped, the sync goes on
	 */
	public function warning( string $message ): void;

	/**
	 * A command that changes something has run (or would have, in a dry run)
	 *
	 * @param ProcessResult $result What it printed, and the command line as executed.
	 */
	public function command( Command $command, ProcessResult $result ): void;
}
