<?php

namespace n5s\WpCliMove\Output;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Transfer;

/**
 * What `wp move` tells the user
 */
interface Reporter {

	/**
	 * A sync step starts
	 */
	public function step( Content $content, Transfer $transfer ): void;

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
	 * @param string $line The command line, as executed.
	 */
	public function command( Command $command, string $line ): void;
}
