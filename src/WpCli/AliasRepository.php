<?php

namespace n5s\WpCliMove\WpCli;

use InvalidArgumentException;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\SshOptions;
use n5s\WpCliMove\Stage\Stage;
use WP_CLI;
use WP_CLI\Runner;
use WP_CLI\Utils;

/**
 * The WP-CLI aliases, resolved into stages
 *
 * The only place that knows the shapes of WP-CLI alias configurations, which
 * differ between WP-CLI 2 and 3.
 *
 * @phpstan-type alias_config array{
 *     'user'?: string,
 *     'url'?: string,
 *     'path'?: string,
 *     'ssh'?: string,
 *     'http'?: string,
 *     'proxyjump'?: string,
 *     'key'?: string,
 *     'ssh_config'?: string,
 *     'ssh-args'?: string|list<string>,
 * }|string[]
 * @phpstan-type ssh_defaults array{
 *      'ssh-args'?: list<string>,
 *      'runtime-ssh-args'?: list<string>|null,
 *      key?: string,
 *      proxyjump?: string,
 *      ssh_config?: string,
 * }
 * @phpstan-import-type ssh_bits from WpCliConnection
 */
final class AliasRepository {

	public const LOCAL = '@local';
	public const ALL   = '@all';

	/**
	 * SSH settings WP-CLI 3 reads from the root of the configuration as
	 * defaults for every alias.
	 */
	private const SSH_DEFAULT_SETTINGS = [ 'key', 'proxyjump', 'ssh_config' ];

	/**
	 * @var array<string, alias_config|string>
	 */
	private readonly array $aliases;

	/**
	 * @param array<string, alias_config|string> $aliases As the Runner holds them (WP-CLI 2 or 3 shape).
	 * @param ssh_defaults|null $ssh_defaults Null on WP-CLI 2.x, which has neither
	 *                                        `ssh-args` nor root-level SSH defaults.
	 * @param string $local_path
	 * @param string|null $local_url
	 */
	public function __construct(
		array $aliases,
		private readonly ?array $ssh_defaults,
		private readonly string $local_path,
		private readonly ?string $local_url = null,
	) {
		$this->aliases = self::normalize( $aliases );
	}

	/**
	 * Collect the aliases and the local install from the running WP-CLI
	 */
	public static function from_runner( Runner $runner ): self {
		/** @var array<string, alias_config|string> $aliases */
		$aliases = $runner->aliases;

		// The command runs once wp-config.php is loaded: WP_HOME, when set,
		// is the home URL WordPress uses, even read from a `.env` file.
		$home = defined( 'WP_HOME' ) ? constant( 'WP_HOME' ) : null;

		return new self(
			$aliases,
			self::get_ssh_defaults( $runner ),
			self::get_local_path( $runner ),
			is_string( $home ) && '' !== $home ? $home : null,
		);
	}

	/**
	 * Whether an alias is declared, whatever it is
	 *
	 * @param string $name With or without its `@`.
	 */
	public function has( string $name ): bool {
		return array_key_exists( self::prefix( $name ), $this->aliases );
	}

	/**
	 * The names of the aliases that can be synced with
	 *
	 * Groups and `@all` are left out. The others may still be refused by
	 * {@see self::get()} for an invalid configuration.
	 *
	 * @return list<string>
	 */
	public function names(): array {
		$names = [];
		foreach ( $this->aliases as $name => $config ) {
			if ( self::ALL === $name || is_string( $config ) || self::is_group( $config ) ) {
				continue;
			}

			$names[] = $name;
		}

		return $names;
	}

	/**
	 * Resolve an alias into a stage
	 *
	 * @param string $name With or without its `@`.
	 * @throws InvalidArgumentException When the alias is unknown or cannot be synced with.
	 */
	public function get( string $name ): Stage {
		$name = self::prefix( $name );

		if ( ! array_key_exists( $name, $this->aliases ) ) {
			throw new InvalidArgumentException( sprintf( 'Alias %s not found', $name ) );
		}

		$config = $this->aliases[ $name ];

		// `@all` is described by a string, not configured.
		if ( self::ALL === $name || is_string( $config ) ) {
			throw new InvalidArgumentException( sprintf( 'Alias %s is not supported', $name ) );
		}

		if ( self::is_group( $config ) ) {
			throw new InvalidArgumentException( 'Group of aliases is not supported' );
		}

		return $this->from_config( $name, $config );
	}

	/**
	 * The install `wp move` runs in
	 */
	public function local(): Stage {
		return new Stage( self::LOCAL, $this->local_path, new LocalConnection(), $this->local_url, true );
	}

	/**
	 * Prefix alias names and alias group members with `@`
	 *
	 * WP-CLI 2.x keys aliases as declared (`@staging`), WP-CLI 3.x strips the
	 * `@` (`staging`), group members included. Both shapes are normalized to
	 * the prefixed one, which is also what `wp @alias ...` expects.
	 *
	 * @param array<string, alias_config|string> $aliases
	 * @return array<string, alias_config|string>
	 */
	public static function normalize( array $aliases ): array {
		$normalized = [];
		foreach ( $aliases as $name => $config ) {
			if ( is_array( $config ) && array_is_list( $config ) ) {
				$config = array_map( self::prefix( ... ), $config );
			}

			$normalized[ self::prefix( $name ) ] = $config;
		}

		return $normalized;
	}

	private static function prefix( string $name ): string {
		return str_starts_with( $name, '@' ) ? $name : '@' . $name;
	}

	/**
	 * Whether a configuration is a group of aliases
	 *
	 * A group is a list of alias names, an alias is a map of settings. Its
	 * values are not inspected: an alias setting can be a list too (WP-CLI 3
	 * `ssh-args`).
	 *
	 * @param alias_config|string $config
	 */
	private static function is_group( array|string $config ): bool {
		return is_array( $config ) && [] !== $config && array_is_list( $config );
	}

	/**
	 * Resolve the configuration of an alias, with the SSH defaults it inherits
	 *
	 * @param alias_config $config
	 * @throws InvalidArgumentException
	 */
	private function from_config( string $name, array $config ): Stage {
		$ssh = $config['ssh'] ?? null;
		if ( null !== $ssh ) {
			/** @var ssh_bits $ssh_bits */
			$ssh_bits = Utils\parse_ssh_url( $ssh );
		}

		$path = $ssh_bits['path'] ?? $config['path'] ?? null;

		if ( ! $path ) {
			throw new InvalidArgumentException( 'A path is required' );
		}

		$path = rtrim( $path, '/' );

		$ssh_options = [
			'user' => $ssh_bits['user'] ?? null,
			'host' => $ssh_bits['host'] ?? null,
		];
		foreach ( self::SSH_DEFAULT_SETTINGS as $setting ) {
			$ssh_options[ $setting ] = $config[ $setting ] ?? $this->ssh_defaults[ $setting ] ?? null;
		}

		// Like WP-CLI, refuse values `ssh` would read as options.
		foreach ( $ssh_options as $option => $value ) {
			if ( null !== $value && str_starts_with( $value, '-' ) ) {
				throw new InvalidArgumentException( sprintf( 'Invalid SSH %s for alias %s: value cannot start with a hyphen.', $option, $name ) );
			}
		}

		$no_host = sprintf( 'Alias %s has no SSH host and its path (%s) does not exist locally.', $name, $path );

		if ( ! isset( $ssh_bits ) ) {
			if ( ! file_exists( $path ) ) {
				throw new InvalidArgumentException( $no_host );
			}

			$connection = new LocalConnection();
		} elseif ( 'ssh' === ( $ssh_bits['scheme'] ?? 'ssh' ) ) {
			if ( null === $ssh_options['host'] || '' === $ssh_options['host'] ) {
				throw new InvalidArgumentException( $no_host );
			}

			$connection = new SshConnection(
				host: $ssh_options['host'],
				user: $ssh_options['user'],
				options: new SshOptions(
					port: isset( $ssh_bits['port'] ) ? (int) $ssh_bits['port'] : null,
					key: $ssh_options['key'],
					proxyjump: $ssh_options['proxyjump'],
					ssh_config: $ssh_options['ssh_config'],
					args: null !== $this->ssh_defaults ? self::resolve_ssh_args( $name, $config, $this->ssh_defaults ) : [],
				),
			);
		} else {
			// Only resolved for its warning, which any alias with `ssh` gets:
			// WP-CLI builds the commands of this scheme.
			if ( null !== $this->ssh_defaults ) {
				self::resolve_ssh_args( $name, $config, $this->ssh_defaults );
			}

			$connection = new WpCliConnection(
				ssh_bits: $ssh_bits,
				path: $path,
				key: $ssh_options['key'],
				proxyjump: $ssh_options['proxyjump'],
				ssh_config: $ssh_options['ssh_config'],
			);
		}

		return new Stage( $name, $path, $connection, $config['url'] ?? null );
	}

	/**
	 * Resolve the `ssh-args` WP-CLI 3 applies to an alias
	 *
	 * Same precedence as `Runner::set_alias()`: when the alias defines its own,
	 * `--ssh-args` replaces them; otherwise the configuration files and
	 * `--ssh-args` apply, merged. Like `Runner::generate_ssh_command()`, a value
	 * that is not a list is ignored: only the alias level can hold one, as
	 * WP-CLI turns the other ones into lists.
	 *
	 * @param alias_config $config
	 * @param ssh_defaults $ssh_defaults
	 * @return list<string>
	 */
	private static function resolve_ssh_args( string $name, array $config, array $ssh_defaults ): array {
		if ( array_key_exists( 'ssh-args', $config ) ) {
			$ssh_args = $ssh_defaults['runtime-ssh-args'] ?? $config['ssh-args'];
		} else {
			$ssh_args = $ssh_defaults['ssh-args'] ?? [];
		}

		if ( ! is_array( $ssh_args ) ) {
			WP_CLI::warning( sprintf( 'The ssh-args of alias %s are ignored, like WP-CLI does: write them as a list, one argument per item.', $name ) );
			return [];
		}

		return self::to_string_list( $ssh_args ) ?? [];
	}

	/**
	 * Get the SSH settings WP-CLI applies to every alias
	 *
	 * @return ssh_defaults|null Null on WP-CLI 2.x.
	 */
	private static function get_ssh_defaults( Runner $runner ): ?array {
		// `ssh-args` only exists since WP-CLI 3, like the root-level defaults.
		if ( ! WP_CLI::has_config( 'ssh-args' ) ) {
			return null;
		}

		$config       = $runner->config;
		$extra_config = $runner->extra_config;

		$defaults = [
			'ssh-args'         => self::to_string_list( WP_CLI::get_config( 'ssh-args' ) ) ?? [],
			'runtime-ssh-args' => self::to_string_list( self::get_runtime_config( $runner )['ssh-args'] ?? null ),
		];

		// Same lookup as `Runner::generate_ssh_command()`.
		foreach ( self::SSH_DEFAULT_SETTINGS as $setting ) {
			foreach ( [ $config, $extra_config ] as $source ) {
				if ( ! empty( $source[ $setting ] ) && is_scalar( $source[ $setting ] ) ) {
					$defaults[ $setting ] = (string) $source[ $setting ];
					break;
				}
			}
		}

		return $defaults;
	}

	/**
	 * @param mixed $value
	 * @return list<string>|null Null when the value is not a list.
	 */
	private static function to_string_list( mixed $value ): ?array {
		return is_array( $value ) ? array_values( array_filter( $value, is_string( ... ) ) ) : null;
	}

	/**
	 * Get the global parameters of the running command
	 *
	 * @return array<string, mixed>
	 */
	private static function get_runtime_config( Runner $runner ): array {
		// A magic property: `??` would call the missing __isset().
		return $runner->runtime_config;
	}

	/**
	 * Get local path, prefer project config path to wp root
	 */
	private static function get_local_path( Runner $runner ): string {
		$path = $runner->get_project_config_path();
		return $path ? dirname( $path ) : $runner->find_wp_root();
	}
}
