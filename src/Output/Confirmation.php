<?php

namespace n5s\WpCliMove\Output;

use RuntimeException;

/**
 * A yes or no question asked on the terminal
 *
 * `WP_CLI::confirm()` takes a missing answer for a no and ends the process
 * as a success: without a terminal and nothing piped (a script, a CI job), a
 * push would do nothing and look done. Here a missing answer is told apart.
 */
final class Confirmation {

	/**
	 * @param resource|null $input Where the answer is read, STDIN when null.
	 * @param resource|null $output Where the question is written, STDOUT when null.
	 */
	public function __construct(
		private $input = null,
		private $output = null,
	) {
	}

	/**
	 * @return bool Whether the answer is `y` or `yes`, in any case.
	 * @throws RuntimeException When no answer can be read.
	 */
	public function ask( string $question ): bool {
		fwrite( $this->output ?? STDOUT, $question . ' [y/n] ' );

		$answer = fgets( $this->input ?? STDIN );
		if ( false === $answer ) {
			// The error must not follow the question on its line.
			fwrite( $this->output ?? STDOUT, "\n" );
			throw new RuntimeException( 'No answer could be read. Pass --yes to skip the confirmation.' );
		}

		// `yes` too: what `yes | wp move push prod` or `echo yes |` sends.
		return in_array( strtolower( trim( $answer ) ), [ 'y', 'yes' ], true );
	}
}
