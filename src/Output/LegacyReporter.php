<?php

namespace n5s\WpCliMove\Output;

use n5s\WpCliMove\Process\Command;
use WP_CLI;

/**
 * The output of 0.2.0, kept until the output is redesigned
 */
final class LegacyReporter implements Reporter {

	public function command( Command $command, string $line ): void {
		// Not colorized: `%` is common in commands (e.g. ssh's ControlPath).
		$where = WP_CLI::colorize( sprintf( '%s[%s]%%N', $command->remote ? '%R' : '%G', $command->stage ) );
		WP_CLI::log( "{$where} {$line}\n" );
	}
}
