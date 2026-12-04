<?php

namespace n5s\WpCliMove\Stage;

use InvalidArgumentException;

/**
 * A stage reached over plain SSH
 *
 * Commands are built here rather than by WP-CLI so the SSH commands and
 * rsync honor the same settings ({@see SshOptions}). They always disable the
 * TTY: every remote command this tool runs either moves binary data (e.g. the
 * gzip'd SQL piped by a database export) or needs no terminal at all, and a
 * real PTY (forced by an `~/.ssh/config` `RequestTTY force`/`yes`) mangles
 * the stream.
 */
final readonly class SshConnection implements Connection {

	use PipesToCommand;

	/**
	 * @param string $host
	 * @param string|null $user
	 * @param SshOptions $options
	 * @throws InvalidArgumentException When the host is empty.
	 */
	public function __construct(
		private string $host,
		private ?string $user = null,
		private SshOptions $options = new SshOptions(),
	) {
		if ( '' === $this->host ) {
			throw new InvalidArgumentException( 'An SSH host is required.' );
		}
	}

	public function command( string $command ): string {
		return implode(
			' ',
			[
				'ssh',
				...$this->options->for_shell(),
				'-q',
				escapeshellarg( $this->destination() ),
				escapeshellarg( $command ),
			]
		);
	}

	public function address( string $path ): string {
		$address  = 'ssh://';
		$address .= $this->user ?? '';
		$address .= $this->user ? '@' : '';
		$address .= $this->host;
		$address .= $this->options->port ? ':' . $this->options->port : '';
		$address .= $path ? '/' . ltrim( $path, '/' ) : '';

		return $address;
	}

	/**
	 * Build the SSH transport for rsync's `--rsh`/`-e` option.
	 *
	 * This intentionally does NOT reuse {@see self::command()}. That method
	 * returns a fully shell-escaped command meant to be executed as-is
	 * (`ssh 'user@host' 'cmd'`); handing it to rsync's `--rsh` escapes it a
	 * second time. GNU rsync peels the extra quotes back off, but stricter `-e`
	 * parsers -- notably openrsync, the `/usr/bin/rsync` on macOS 15+ and the
	 * BSDs -- do not, so the literal quotes reach `ssh` and the host fails to
	 * resolve.
	 *
	 * Instead we emit a transport-only string, quoted for rsync's own parser,
	 * that the caller shell-escapes exactly once. The host is not part of the
	 * transport; it travels in the location built by
	 * {@see self::rsync_location()}.
	 *
	 * @return string
	 */
	public function rsync_rsh(): string {
		return implode( ' ', [ 'ssh', ...$this->options->for_rsync() ] );
	}

	/**
	 * Build a remote rsync location (`[user@]host:path`).
	 *
	 * @param string $path
	 * @return string
	 */
	public function rsync_location( string $path ): string {
		return "{$this->destination()}:{$path}";
	}

	/**
	 * Get the `[user@]host` SSH destination
	 */
	private function destination(): string {
		return null !== $this->user ? "{$this->user}@{$this->host}" : $this->host;
	}
}
