<?php

namespace n5s\WpCliMove\Model;

use InvalidArgumentException;
use n5s\WpCliMove\MoveCommand;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Stage\Connection;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\SshOptions;
use n5s\WpCliMove\WpCli\WpCliConnection;
use Stringable;
use WP_CLI;
use WP_CLI\Runner;
use WP_CLI\Utils;

/**
 * @phpstan-type ssh_defaults array{
 *      'ssh-args'?: list<string>,
 *      'runtime-ssh-args'?: list<string>|null,
 *      key?: string,
 *      proxyjump?: string,
 *      ssh_config?: string,
 * }
 * @phpstan-import-type alias_config from MoveCommand
 * @phpstan-import-type ssh_bits from WpCliConnection
 */
final class Alias implements Stringable {

	public const ALL_ALIAS   = '@all';
	public const LOCAL_ALIAS = '@local';

	private const FILE_TMP_DUMP = 'dump';

	/**
	 * SSH settings WP-CLI 3 reads from the root of the configuration as
	 * defaults for every alias.
	 */
	private const SSH_DEFAULT_SETTINGS = [ 'key', 'proxyjump', 'ssh_config' ];

	private readonly string $slug;

	public function __construct(
		private readonly string $name,
		private string $path,
		private readonly Executor $executor,
		private readonly Connection $connection,
		private ?string $url = null,
	) {
		$this->slug = ltrim( $this->name, '@' );
		$this->path = rtrim( $this->path, '/' );
	}

	public function __toString(): string {
		return $this->name;
	}

	public function is_local(): bool {
		// Temporary: a later step tells the stages apart without the connection.
		return $this->connection instanceof LocalConnection;
	}

	public function get_connection(): Connection {
		return $this->connection;
	}

	public function get_name(): string {
		return $this->name;
	}

	public function get_name_colorized( string $prefix = '', string $suffix = '' ): string {
		return WP_CLI::colorize( sprintf( '%s%s%s%s%%N', $this->is_local() ? '%G' : '%R', $prefix, $this->name, $suffix ) );
	}

	public function get_slug(): string {
		return $this->slug;
	}

	public function get_path(): string {
		return $this->path;
	}

	/**
	 * Get the home URL
	 *
	 * Read once: the `url` setting of the alias, else WP_HOME (remote only, the
	 * local one is set as the `url` of the local alias), else the `home`
	 * option, else the fallback (an install with no WordPress database yet).
	 *
	 * @param string|null $fallback
	 * @throws \RuntimeException When there is no way to know it.
	 */
	public function get_url( ?string $fallback = null ): string {
		if ( ! isset( $this->url ) ) {
			$url = $this->read_url() ?? $fallback;
			if ( null === $url || '' === $url ) {
				throw new \RuntimeException(
					sprintf(
						'Could not read the home URL of %s. If WordPress is not installed there yet, set it with the `url` setting of %s.',
						$this->name,
						$this->is_local() ? 'wp-cli.yml (or --url)' : 'the alias'
					)
				);
			}
			$this->url = $url;
		}

		return $this->url;
	}

	/**
	 * Read the home URL from the install
	 *
	 * @return string|null Null when WordPress is not installed.
	 */
	private function read_url(): ?string {
		// WP_HOME is often not defined in wp-config.php, the option is then read.
		$commands = $this->is_local() ? [ 'option get home' ] : [ 'config get WP_HOME', 'option get home' ];
		foreach ( $commands as $command ) {
			try {
				$url = trim( $this->run_wp( $command, Effect::Read )->stdout );
			} catch ( ProcessFailedException ) {
				continue;
			}

			if ( '' !== $url ) {
				return $url;
			}
		}

		return null;
	}

	/**
	 * Whether the database of the install exists
	 *
	 * @throws ProcessFailedException When the database cannot be reached for another reason.
	 */
	public function has_database(): bool {
		try {
			$this->run_wp( 'db query "SELECT 1"', Effect::Read );
		} catch ( ProcessFailedException $e ) {
			if ( self::is_unknown_database_error( $e->get_process_result()->stderr ) ) {
				return false;
			}

			throw $e;
		}

		return true;
	}

	/**
	 * Whether a MySQL/MariaDB client error says the database does not exist (ER_BAD_DB_ERROR)
	 *
	 * @param string $stderr
	 */
	public static function is_unknown_database_error( string $stderr ): bool {
		return 1 === preg_match( '/\bERROR 1049\b|Unknown database/', $stderr );
	}

	/**
	 * Create the database of the install
	 */
	public function create_database(): void {
		$this->run_wp( 'db create' );
	}

	/**
	 * Get the URLs of all sites in a multisite network
	 *
	 * @return list<string>|null Null when the install is not a multisite.
	 */
	public function get_site_urls(): ?array {
		try {
			$result = $this->run_wp( 'site list --field=url --format=json', Effect::Read );
		} catch ( ProcessFailedException ) {
			return null;
		}

		$urls = json_decode( $result->stdout, true );
		if ( ! is_array( $urls ) ) {
			return null;
		}

		return array_values( array_filter( $urls, is_string( ... ) ) );
	}

	/**
	 * Get the base table prefix
	 *
	 * @return string
	 */
	public function get_base_prefix(): string {
		$result = $this->run_wp( 'db prefix', Effect::Read );
		return trim( $result->stdout );
	}

	/**
	 * Get the upload path
	 *
	 * @return string
	 */
	public function get_upload_path(): string {
		$result = $this->run_wp( 'eval "echo wp_get_upload_dir()[\'basedir\'] ?? \'\';"', Effect::Read );
		return $result->stdout;
	}

	/**
	 * Get random hash
	 *
	 * @return string
	 */
	protected function get_random_hash(): string {
		return substr( hash( 'xxh3', random_bytes( 256 ) ), 0, 7 );
	}

	/**
	 * Get the path to a file for the alias
	 *
	 * @param string $file
	 * @return string
	 */
	public function get_file_path( string $file ): string {
		return $this->path . '/' . $file;
	}

	/**
	 * Get default dump file namen eventually randomize it for "anonymous" dumps
	 *
	 * @param boolean $compress
	 * @param boolean $randomize
	 * @return string
	 */
	public function get_filename_tmp( $compress = true, bool $randomize = false ): string {
		return sprintf(
			'%s%s.sql%s',
			self::FILE_TMP_DUMP,
			$randomize ? '-' . $this->get_random_hash() : '',
			$compress ? '.gz' : ''
		);
	}

	/**
	 * Generate a filename for backups
	 *
	 * @return string
	 */
	public function get_filename_backup( bool $compress = true ): string {
		return sprintf(
			'%s_%s.sql%s',
			$this->get_filename_backup_prefix(),
			gmdate( 'Y-m-d_H-i-s' ),
			$compress ? '.gz' : ''
		);
	}

	/**
	 * Get the prefix for backup files
	 *
	 * @return string
	 */
	public function get_filename_backup_prefix(): string {
		return sprintf(
			'%s-backup',
			$this->slug
		);
	}

	/**
	 * Get menu label
	 *
	 * @return string
	 */
	public function get_menu_label(): string {
		$detail = $this->connection->address( $this->path );
		return WP_CLI::colorize( "{$this->get_name_colorized()} - %y({$detail})%n" );
	}

	/**
	 * Import a database dump
	 *
	 * @param string $file
	 * @return void
	 */
	public function import_db( string $file ): void {
		$command = Utils\esc_cmd( 'db import %s', $this->get_file_path( $file ) );
		$this->run_wp( $command );
	}

	/**
	 * Export a database dump
	 *
	 * @param Alias $to
	 * @param string $file
	 * @param boolean $compress
	 * @return ProcessResult
	 */
	public function export_db( Alias $to, string $file, bool $compress = true ): ProcessResult {
		// Formatted before anything else is appended: the SSH command below may
		// contain `%` (e.g. `-oControlPath=~/.ssh/cm-%r@%h:%p`).
		$command = sprintf( 'db export %s -', trim( Utils\assoc_args_to_str( MoveCommand::DEFAULT_MYSQLDUMP_ASSOC_ARGS ) ) );
		if ( $compress ) {
			$command .= ' | gzip -9';
		}

		if ( ! $to->is_local() ) {
			$command .= ' | ' . $to->get_connection()->command(
				sprintf(
					'%s%s > %s',
					$compress ? 'gzip' : 'cat',
					$compress ? ' -d' : '',
					escapeshellarg( $to->get_file_path( $file ) )
				)
			);
		} else {
			$command .= Utils\esc_cmd( ' > %s', $to->get_file_path( $file ) );
		}

		return $this->run_wp( $command );
	}

	/**
	 * Remove a file
	 *
	 * @param string $file Relative path to file
	 * @return void
	 */
	public function remove_file( string $file ): void {
		$this->run_command( 'rm', escapeshellarg( $this->get_file_path( $file ) ) );
	}

	/**
	 * Run a WP-CLI command
	 *
	 * @param string $command What follows `wp` (and the alias, for a remote one).
	 * @return ProcessResult
	 * @throws ProcessFailedException
	 */
	public function run_wp( string $command, Effect $effect = Effect::Write ): ProcessResult {
		return $this->executor->run( Command::wp( $command, $this->name, ! $this->is_local(), $effect ) );
	}

	/**
	 * Run an arbitrary command
	 *
	 * @param string $binary
	 * @param string $command
	 * @return ProcessResult
	 * @throws ProcessFailedException
	 */
	public function run_command( string $binary, string $command, Effect $effect = Effect::Write ): ProcessResult {
		$command = $this->connection->command( $binary . ' ' . trim( $command ) );

		return $this->executor->run( Command::raw( $command, $this->name, ! $this->is_local(), $effect ) );
	}

	/**
	 * Create an alias from its WP-CLI configuration
	 *
	 * @param alias_config $config
	 */
	public static function create( string $name, array $config, Executor $executor ): self {
		return self::from_config( $name, $config, $executor, self::get_ssh_defaults() );
	}

	/**
	 * Create an alias from its configuration and the SSH defaults it inherits
	 *
	 * @param alias_config $config
	 * @param ssh_defaults|null $ssh_defaults Null on WP-CLI 2.x, which has neither
	 *                                        `ssh-args` nor root-level SSH defaults.
	 */
	public static function from_config( string $name, array $config, Executor $executor, ?array $ssh_defaults = null ): self {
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
			$ssh_options[ $setting ] = $config[ $setting ] ?? $ssh_defaults[ $setting ] ?? null;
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
					args: null !== $ssh_defaults ? self::resolve_ssh_args( $name, $config, $ssh_defaults ) : [],
				),
			);
		} else {
			// Only resolved for its warning, which any alias with `ssh` gets:
			// WP-CLI builds the commands of this scheme.
			if ( null !== $ssh_defaults ) {
				self::resolve_ssh_args( $name, $config, $ssh_defaults );
			}

			$connection = new WpCliConnection(
				ssh_bits: $ssh_bits,
				path: $path,
				key: $ssh_options['key'],
				proxyjump: $ssh_options['proxyjump'],
				ssh_config: $ssh_options['ssh_config'],
			);
		}

		return new self(
			name: $name,
			path: $path,
			executor: $executor,
			connection: $connection,
			url: $config['url'] ?? null,
		);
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
	private static function get_ssh_defaults(): ?array {
		// `ssh-args` only exists since WP-CLI 3, like the root-level defaults.
		if ( ! WP_CLI::has_config( 'ssh-args' ) ) {
			return null;
		}

		/** @var Runner $runner */
		$runner = WP_CLI::get_runner();

		$config       = $runner->config;
		$extra_config = $runner->extra_config;

		$defaults = [
			'ssh-args'         => self::to_string_list( WP_CLI::get_config( 'ssh-args' ) ) ?? [],
			'runtime-ssh-args' => self::to_string_list( self::get_runtime_config()['ssh-args'] ?? null ),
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
	private static function get_runtime_config(): array {
		// A magic property: `??` would call the missing __isset().
		return WP_CLI::get_runner()->runtime_config;
	}
}
