<?php

namespace n5s\WpCliMove\Output;

use n5s\WpCliMove\Process\Command;

/**
 * What `wp move` tells the user
 */
interface Reporter {

	/**
	 * A command that changes something has run (or would have, in a dry run)
	 *
	 * @param string $line The command line, as executed.
	 */
	public function command( Command $command, string $line ): void;
}
