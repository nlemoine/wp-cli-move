<?php

namespace n5s\WpCliMove\WpCli;

use n5s\WpCliMove\Stage\Connection;
use n5s\WpCliMove\Stage\PipesToCommand;
use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use ReflectionClass;
use WP_CLI;
use WP_CLI\Runner;

/**
 * A stage reached through a scheme WP-CLI handles itself (docker, vagrant...)
 *
 * Its commands are built by WP-CLI's private `Runner::generate_ssh_command()`.
 *
 * @phpstan-type ssh_bits array{
 *      scheme?: string,
 *      user?: string,
 *      host?: string,
 *      port?: string,
 *      path?: string,
 * }
 */
final readonly class WpCliConnection implements Connection {

	use PipesToCommand;

	/**
	 * @param ssh_bits $ssh_bits As parsed by `Utils\parse_ssh_url()`.
	 * @param string $path The path of the alias.
	 * @param string|null $key
	 * @param string|null $proxyjump
	 * @param string|null $ssh_config
	 */
	public function __construct(
		private array $ssh_bits,
		private string $path,
		private ?string $key = null,
		private ?string $proxyjump = null,
		private ?string $ssh_config = null,
	) {
	}

	public function command( string $command ): string {
		/** @var Runner $runner */
		$runner       = WP_CLI::get_runner();
		$generate_ssh = ( new ReflectionClass( $runner ) )->getMethod( 'generate_ssh_command' );

		$ssh_bits = $this->ssh_bits;

		// Always pass the alias' own path. WP-CLI 2.12+ turns it into the
		// working directory (`docker exec --workdir`, `cd` for vagrant), and
		// WP-CLI 3 falls back to the root `path` setting (the local install)
		// when it is empty, which does not exist in the container.
		$ssh_bits['path']       = $this->path;
		$ssh_bits['key']        = $this->key;
		$ssh_bits['proxyjump']  = $this->proxyjump;
		$ssh_bits['ssh_config'] = $this->ssh_config;

		/** @var string */
		return $generate_ssh->invoke( $runner, $ssh_bits, $command );
	}

	/**
	 * Read from the pipe and allocate no TTY, whatever the terminal state of `wp move`
	 *
	 * @param string $command
	 * @return string
	 */
	protected function command_reading_stdin( string $command ): string {
		return DockerCommand::for_stream( $this->command( $command ), $this->scheme(), $this->ssh_bits['host'] ?? '', $command );
	}

	public function address( string $path ): string {
		$user = $this->ssh_bits['user'] ?? null;
		$host = $this->ssh_bits['host'] ?? null;
		if ( null === $user && null === $host ) {
			return '';
		}

		$port = isset( $this->ssh_bits['port'] ) ? (int) $this->ssh_bits['port'] : null;

		$address  = $this->scheme() . '://';
		$address .= $user ?? '';
		$address .= $user ? '@' : '';
		$address .= $host ?? '';
		$address .= $port ? ':' . $port : '';
		$address .= $path ? '/' . ltrim( $path, '/' ) : '';

		return $address;
	}

	public function rsync_rsh(): ?string {
		throw new UnsupportedSchemeException( $this->scheme() );
	}

	public function rsync_location( string $path ): string {
		throw new UnsupportedSchemeException( $this->scheme() );
	}

	private function scheme(): string {
		return $this->ssh_bits['scheme'] ?? 'ssh';
	}
}
