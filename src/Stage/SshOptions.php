<?php

namespace n5s\WpCliMove\Stage;

/**
 * The SSH options of a stage, shared by the SSH commands and rsync
 *
 * Mirrors what WP-CLI passes to `ssh` for an active alias: `ssh-args`,
 * `ssh_config`, `proxyjump`, `port` and `key`. `-T` is forced so a binary
 * stream is never attached to a TTY.
 *
 * Values are quoted by the consumer: the shell and rsync's `-e` parser do
 * not unquote the same way.
 */
final readonly class SshOptions {

	/**
	 * @param integer|null $port
	 * @param string|null $key
	 * @param string|null $proxyjump
	 * @param string|null $ssh_config
	 * @param list<string> $args Each entry is passed to `ssh` as one argument.
	 */
	public function __construct(
		public ?int $port = null,
		public ?string $key = null,
		public ?string $proxyjump = null,
		public ?string $ssh_config = null,
		public array $args = [],
	) {
	}

	/**
	 * The options, quoted for the shell
	 *
	 * @return list<string>
	 */
	public function for_shell(): array {
		return $this->render( escapeshellarg( ... ) );
	}

	/**
	 * The options, quoted for rsync's `-e`/`--rsh` parser
	 *
	 * @return list<string>
	 */
	public function for_rsync(): array {
		return $this->render( self::quote_rsync_arg( ... ) );
	}

	/**
	 * @param callable(string): string $quote
	 * @return list<string>
	 */
	private function render( callable $quote ): array {
		$options = array_map( $quote, $this->args );

		$options[] = '-T';
		if ( null !== $this->ssh_config ) {
			$options[] = '-F ' . $quote( $this->ssh_config );
		}
		if ( null !== $this->proxyjump ) {
			$options[] = '-J ' . $quote( $this->proxyjump );
		}
		if ( null !== $this->port ) {
			$options[] = '-p ' . $this->port;
		}
		if ( null !== $this->key ) {
			$options[] = '-i ' . $quote( $this->key );
		}

		return $options;
	}

	/**
	 * Quote an argument for rsync's `-e`/`--rsh` parser
	 *
	 * rsync splits the remote shell command itself (no shell involved). Both
	 * GNU rsync and openrsync honor single quotes, but neither knows the
	 * shell's `'\''` escape: a single quote is written by doubling it.
	 *
	 * @param string $arg
	 * @return string
	 */
	private static function quote_rsync_arg( string $arg ): string {
		return "'" . str_replace( "'", "''", $arg ) . "'";
	}
}
