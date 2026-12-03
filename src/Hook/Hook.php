<?php

namespace n5s\WpCliMove\Hook;

/**
 * A command declared in wp-cli.yml, run before or after a sync
 */
final readonly class Hook {

	/**
	 * Characters that make a command line more than one command, outside quotes.
	 */
	private const SHELL_OPERATORS = ";&|<>\n";

	/**
	 * @param string $command A command line, as written in wp-cli.yml.
	 * @param Location $location
	 * @param bool $raise Whether a failure stops the sync. When false, it is only a warning.
	 */
	public function __construct(
		public string $command,
		public Location $location = Location::Local,
		public bool $raise = true,
	) {
	}

	/**
	 * Get what follows `wp` when the command is one single WP-CLI command
	 *
	 * Such a command goes through WP-CLI, and through the alias on the remote
	 * side, which works where `wp` is not on the non-interactive PATH of the
	 * remote. Anything a shell would split (`wp a && wp b`, a pipe, a
	 * redirection) is left to the shell. `$(...)`, backticks and variables are
	 * not looked at: a WP-CLI command line is run by a shell too.
	 *
	 * @return string|null Null when it is not a single WP-CLI command.
	 */
	public function get_wp_command(): ?string {
		$command = trim( $this->command );
		// A new line after `wp` would end the command: only blanks separate.
		if ( 1 !== preg_match( '/^wp[ \t]+(\S.*)$/s', $command, $matches ) ) {
			return null;
		}

		// WP-CLI only reads an alias as its first argument, and this command
		// gets one of its own, or global parameters, before it.
		if ( str_starts_with( $matches[1], '@' ) ) {
			return null;
		}

		return self::is_single_command( $matches[1] ) ? $matches[1] : null;
	}

	/**
	 * Whether a command line holds no shell operator outside quotes
	 *
	 * An unbalanced quote is not a single command: the shell is left to
	 * refuse it.
	 */
	private static function is_single_command( string $line ): bool {
		$quote  = null;
		$length = strlen( $line );
		for ( $i = 0; $i < $length; $i++ ) {
			$character = $line[ $i ];

			if ( "'" === $quote ) {
				// Nothing is escaped inside single quotes.
				if ( "'" === $character ) {
					$quote = null;
				}
				continue;
			}

			if ( '\\' === $character ) {
				++$i;
				continue;
			}

			if ( '"' === $quote ) {
				if ( '"' === $character ) {
					$quote = null;
				}
				continue;
			}

			if ( "'" === $character || '"' === $character ) {
				$quote = $character;
				continue;
			}

			if ( str_contains( self::SHELL_OPERATORS, $character ) ) {
				return false;
			}
		}

		return null === $quote;
	}
}
