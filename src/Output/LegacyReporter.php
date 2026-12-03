<?php

namespace n5s\WpCliMove\Output;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use WP_CLI;

/**
 * The output of 0.2.0, kept until the output is redesigned
 */
final class LegacyReporter implements Reporter {

	public function step( Content $content, Transfer $transfer ): void {
		$content_name = match ( $content ) {
			Content::Database => 'database',
			Content::Uploads  => 'uploads',
		};

		$this->section(
			match ( $transfer->direction ) {
				Direction::Pull => "⬇️ Pulling {$content_name} from {$transfer->remote->stage->name}",
				Direction::Push => "⬆️ Pushing {$content_name} to {$transfer->remote->stage->name}",
			}
		);
	}

	public function note( string $message ): void {
		WP_CLI::log( $message );
	}

	public function warning( string $message ): void {
		WP_CLI::warning( $message );
	}

	public function command( Command $command, string $line ): void {
		// Not colorized: `%` is common in commands (e.g. ssh's ControlPath).
		$stage_label = WP_CLI::colorize( sprintf( '%s[%s]%%N', $command->remote ? '%R' : '%G', $command->stage ) );
		WP_CLI::log( "{$stage_label} {$line}\n" );
	}

	/**
	 * Display a section
	 *
	 * @param string $title
	 */
	private function section( string $title ): void {
		$length       = 100;
		$title_length = mb_strlen( $title );

		$left  = str_repeat( '▬', 2 );
		$right = str_repeat( '▬', $length - $title_length - 4 );

		WP_CLI::log( WP_CLI::colorize( "\n{$left} %9{$title}%n {$right}\n" ) );
	}
}
