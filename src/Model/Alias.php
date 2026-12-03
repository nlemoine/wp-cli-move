<?php

namespace n5s\WpCliMove\Model;

use InvalidArgumentException;
use n5s\WpCliMove\Exception\ProcessFailedException;
use n5s\WpCliMove\MoveCommand;
use ReflectionClass;
use Stringable;
use WP_CLI;
use WP_CLI\ProcessRun;
use WP_CLI\Runner;
use WP_CLI\Utils;

/**
 * @phpstan-type ssh_bits array{
 *      scheme?: string,
 *      user?: string,
 *      host?: string,
 *      port?: string,
 *      path?: string,
 * }
 * @phpstan-type ssh_defaults array{
 *      'ssh-args'?: list<string>,
 *      'runtime-ssh-args'?: list<string>|null,
 *      key?: string,
 *      proxyjump?: string,
 *      ssh_config?: string,
 * }
 * @phpstan-import-type alias_config from MoveCommand
 */
final class Alias implements Stringable {

	public const ALL_ALIAS   = '@all';
	public const LOCAL_ALIAS = '@local';

	private const FILE_TMP_DUMP    = 'dump';
	private const COMMAND_TYPE_WP  = 'wp';
	private const COMMAND_TYPE_RAW = 'raw';

	/**
	 * Global parameters bound to the local install or to the connection: an
	 * alias command must not inherit them.
	 */
	private const LOCAL_RUNTIME_ARGS = [ 'path', 'url', 'user', 'ssh', 'http', 'require', 'exec', 'prompt' ];

	/**
	 * SSH settings WP-CLI 3 reads from the root of the configuration as
	 * defaults for every alias.
	 */
	private const SSH_DEFAULT_SETTINGS = [ 'key', 'proxyjump', 'ssh_config' ];

	private readonly string $slug;
	private readonly bool $is_local;

	/**
	 * @param string $name
	 * @param string $path
	 * @param string|null $url
	 * @param ssh_bits|null $ssh_bits
	 * @param string|null $user
	 * @param string|null $host
	 * @param integer|null $port
	 * @param string|null $key
	 * @param string|null $proxyjump
	 * @param string|null $ssh_config
	 * @param list<string> $ssh_args Each entry is passed to `ssh` as one argument.
	 */
	public function __construct(
		private readonly string $name,
		private string $path,
		private ?string $url = null,
		private readonly ?array $ssh_bits = null,
		private readonly ?string $user = null,
		private readonly ?string $host = null,
		private readonly ?int $port = null,
		private readonly ?string $key = null,
		private readonly ?string $proxyjump = null,
		private readonly ?string $ssh_config = null,
		private readonly array $ssh_args = [],
	) {
		$this->slug     = ltrim( $this->name, '@' );
		$this->path     = rtrim( $this->path, '/' );
		$this->is_local = file_exists( $this->path ) && null === $this->ssh_bits;
	}

	public function __toString(): string {
		return $this->name;
	}

	public function is_local(): bool {
		return $this->is_local;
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
	 * @return array{
	 *      scheme?: string,
	 *      user?: string,
	 *      host?: string,
	 *      port?: string,
	 *      path?: string,
	 *      key?: string,
	 *      proxyjump?: string
	 * }|null
	 */
	public function get_ssh_bits(): ?array {
		return $this->ssh_bits;
	}

	public function get_user(): ?string {
		return $this->user;
	}

	public function get_host(): ?string {
		return $this->host;
	}

	public function get_port(): ?int {
		return $this->port;
	}

	public function get_key(): ?string {
		return $this->key;
	}

	public function get_ssh_url(): ?string {
		if ( null === $this->user && null === $this->host ) {
			return null;
		}

		$ssh_url  = $this->ssh_bits['scheme'] ?? 'ssh';
		$ssh_url .= '://';
		$ssh_url .= $this->user ?? '';
		$ssh_url .= $this->user ? '@' : '';
		$ssh_url .= $this->host ?? '';
		$ssh_url .= $this->port ? ':' . $this->port : '';
		$ssh_url .= $this->path ? '/' . ltrim( $this->path, '/' ) : '';

		return $ssh_url;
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
				$url = trim( $this->run_wp( command: $command, quiet: true )->stdout );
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
			$this->run_wp( command: 'db query "SELECT 1"', quiet: true );
		} catch ( ProcessFailedException $e ) {
			if ( self::is_unknown_database_error( $e->getProcessResult()->stderr ) ) {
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
	 *
	 * @param bool $dry_run
	 */
	public function create_database( bool $dry_run = false ): void {
		$this->run_wp( 'db create', $dry_run );
	}

	/**
	 * Get the URLs of all sites in a multisite network
	 *
	 * @return list<string>|null Null when the install is not a multisite.
	 */
	public function get_site_urls(): ?array {
		try {
			$result = $this->run_wp( command: 'site list --field=url --format=json', quiet: true );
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
		$result = $this->run_wp( command: 'db prefix', quiet: true );
		return trim( $result->stdout );
	}

	/**
	 * Get the upload path
	 *
	 * @return string
	 */
	public function get_upload_path(): string {
		$result = $this->run_wp( command: 'eval "echo wp_get_upload_dir()[\'basedir\'] ?? \'\';"', quiet: true );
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
		$detail = $this->is_local() ? $this->get_path() : $this->get_ssh_url();
		return WP_CLI::colorize( "{$this->get_name_colorized()} - %y({$detail})%n" );
	}

	/**
	 * Import a database dump
	 *
	 * @param string $file
	 * @param boolean $dry_run
	 * @return void
	 */
	public function import_db( string $file, bool $dry_run = false ): void {
		$command = Utils\esc_cmd( 'db import %s', $this->get_file_path( $file ) );
		$this->run_wp( $command, $dry_run );
	}

	/**
	 * Export a database dump
	 *
	 * @param Alias $to
	 * @param string $file
	 * @param boolean $compress
	 * @param boolean $dry_run
	 * @return ProcessResult
	 */
	public function export_db( Alias $to, string $file, bool $compress = true, bool $dry_run = false ): ProcessResult {
		// Formatted before anything else is appended: the SSH command below may
		// contain `%` (e.g. `-oControlPath=~/.ssh/cm-%r@%h:%p`).
		$command = sprintf( 'db export %s -', trim( Utils\assoc_args_to_str( MoveCommand::DEFAULT_MYSQLDUMP_ASSOC_ARGS ) ) );
		if ( $compress ) {
			$command .= ' | gzip -9';
		}

		if ( ! $to->is_local() ) {
			$command .= ' | ' . $to->generate_ssh_command(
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

		return $this->run_wp( $command, $dry_run );
	}

	/**
	 * Remove a file
	 *
	 * @param string $file Relative path to file
	 * @param boolean $dry_run
	 * @return void
	 */
	public function remove_file( string $file, bool $dry_run = false ): void {
		$this->run_command( 'rm', escapeshellarg( $this->get_file_path( $file ) ), $dry_run );
	}

	/**
	 * Generate SSH command
	 *
	 * Plain SSH commands are built from {@see self::get_ssh_options()}, the
	 * transport rsync uses too, so both honor the same alias settings. They
	 * always disable the TTY: every remote command this tool runs either moves
	 * binary data (e.g. the gzip'd SQL piped by {@see self::export_db()}) or needs
	 * no terminal at all, and a real PTY (forced by an `~/.ssh/config`
	 * `RequestTTY force`/`yes`) mangles the stream.
	 *
	 * Other schemes (docker, vagrant...) are left to WP-CLI.
	 *
	 * @param string $command
	 * @return string
	 */
	public function generate_ssh_command( string $command ): string {
		if ( $this->is_local() ) {
			throw new \RuntimeException( 'Cannot generate SSH command for local alias' );
		}

		if ( 'ssh' === ( $this->ssh_bits['scheme'] ?? 'ssh' ) ) {
			return implode(
				' ',
				[
					'ssh',
					...$this->get_ssh_options( escapeshellarg( ... ) ),
					'-q',
					escapeshellarg( $this->get_ssh_destination() ),
					escapeshellarg( $command ),
				]
			);
		}

		/** @var Runner $runner */
		$runner       = WP_CLI::get_runner();
		$generate_ssh = ( new ReflectionClass( $runner ) )->getMethod( 'generate_ssh_command' );

		$ssh_bits = $this->get_ssh_bits() ?? [];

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
	 * Get the `[user@]host` SSH destination
	 *
	 * @return string
	 * @throws \RuntimeException When the alias has no host, e.g. a path-only alias whose path does not exist locally.
	 */
	private function get_ssh_destination(): string {
		if ( null === $this->host || '' === $this->host ) {
			throw new \RuntimeException( sprintf( 'Alias %s has no SSH host and its path (%s) does not exist locally.', $this->name, $this->path ) );
		}

		return null !== $this->user ? "{$this->user}@{$this->host}" : $this->host;
	}

	/**
	 * Build the SSH options shared by rsync and the SSH commands.
	 *
	 * Mirrors what WP-CLI passes to `ssh` for an active alias: `ssh-args`,
	 * `ssh_config`, `proxyjump`, `port` and `key`. `-T` is forced so a binary
	 * stream is never attached to a TTY.
	 *
	 * Values are quoted by the consumer: the shell and rsync's `-e` parser do
	 * not unquote the same way.
	 *
	 * @param callable(string): string $quote
	 * @return list<string>
	 */
	private function get_ssh_options( callable $quote ): array {
		$options = array_map( $quote, $this->ssh_args );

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

	/**
	 * Build the SSH transport for rsync's `--rsh`/`-e` option.
	 *
	 * This intentionally does NOT reuse {@see self::generate_ssh_command()}.
	 * That method returns a fully shell-escaped command meant to be executed
	 * as-is (`ssh 'user@host' 'cmd'`); handing it to rsync's `--rsh` escapes it
	 * a second time. GNU rsync peels the extra quotes back off, but stricter
	 * `-e` parsers -- notably openrsync, the `/usr/bin/rsync` on macOS 15+ and
	 * the BSDs -- do not, so the literal quotes reach `ssh` and the host fails
	 * to resolve.
	 *
	 * Instead we emit a transport-only string, quoted for rsync's own parser,
	 * that the caller shell-escapes exactly once. The host is not part of the
	 * transport; it travels in the location built by
	 * {@see self::get_rsync_location()}.
	 *
	 * @return string
	 */
	public function get_rsync_rsh(): string {
		$scheme = $this->ssh_bits['scheme'] ?? 'ssh';
		if ( 'ssh' !== $scheme ) {
			throw new \RuntimeException( sprintf( 'Uploads can only be synced over SSH, alias %s uses %s.', $this->name, $scheme ) );
		}

		return implode( ' ', [ 'ssh', ...$this->get_ssh_options( self::quote_rsync_arg( ... ) ) ] );
	}

	/**
	 * Build a remote rsync location (`[user@]host:path`) for this alias.
	 *
	 * @param string $path
	 * @return string
	 */
	public function get_rsync_location( string $path ): string {
		return "{$this->get_ssh_destination()}:{$path}";
	}

	/**
	 * Run a WP-CLI command
	 *
	 * @param string $command
	 * @param boolean $dry_run
	 * @return ProcessResult
	 */
	public function run_wp( string $command, bool $dry_run = false, bool $quiet = false ): ProcessResult {
		$command = trim( $command );
		if ( ! $this->is_local() ) {
			$runtime_args = self::get_forwarded_runtime_args();
			$command      = implode( ' ', array_filter( [ $this->name, $runtime_args, $command ] ) );
		}

		return $this->dispatch_command( $command, self::COMMAND_TYPE_WP, $dry_run, $quiet );
	}

	/**
	 * Get the global parameters `wp move` was called with, for an alias command
	 *
	 * `WP_CLI::runcommand()` puts them before the command, but WP-CLI only
	 * reads an alias from the very first argument: `wp --debug @prod ...` is
	 * not a valid command. They are moved after the alias instead (see
	 * {@see self::dispatch_command()}), without the ones that point to the
	 * local install or would override the alias connection.
	 *
	 * @return string
	 */
	private static function get_forwarded_runtime_args(): string {
		$forwarded = array_diff_key( self::get_runtime_config(), array_flip( self::LOCAL_RUNTIME_ARGS ) );
		$forwarded = array_filter( $forwarded, fn( mixed $value ): bool => is_string( $value ) || true === $value || is_array( $value ) );

		/** @var array<string, string|true|list<string>> $forwarded */
		return trim( Utils\assoc_args_to_str( $forwarded ) );
	}

	/**
	 * Run an arbitrary command
	 *
	 * @param string $binary
	 * @param string $command
	 * @param boolean $dry_run
	 * @return ProcessResult
	 */
	public function run_command( string $binary, string $command, bool $dry_run = false ): ProcessResult {
		$command = $binary . ' ' . trim( $command );

		if ( ! $this->is_local() ) {
			$command = $this->generate_ssh_command( $command );
		}

		return $this->dispatch_command( $command, self::COMMAND_TYPE_RAW, $dry_run );
	}

	/**
	 * Dispatch command
	 *
	 * @param string $command
	 * @param string $type
	 * @return ProcessResult
	 * @throws ProcessFailedException
	 */
	private function dispatch_command( string $command, string $type = self::COMMAND_TYPE_WP, bool $dry_run = false, bool $quiet = false ): ProcessResult {
		$result = (object) [
			'command'     => $command,
			'stdout'      => '',
			'stderr'      => '',
			'return_code' => 0,
		];

		if ( ! $dry_run ) {
			switch ( $type ) {
				case self::COMMAND_TYPE_WP:
					$runcommand = fn(): object => WP_CLI::runcommand(
						$command,
						[
							'return'     => 'all',
							'exit_error' => false,
						]
					);

					/** @var object{'command': string, 'stdout': string, 'stderr': string, 'return_code': int} $result */
					$result = $this->is_local() ? $runcommand() : self::without_runtime_args( $runcommand );

					// @phpstan-ignore assign.propertyReadOnly
					$result->command = $command;
					break;
				case self::COMMAND_TYPE_RAW:
					/** @var ProcessRun $result */
					$result = WP_CLI::launch(
						command: $command,
						exit_on_error: false,
						return_detailed: true
					);
					break;
				default:
					throw new InvalidArgumentException( 'Invalid command type' );
			}
		}

		$process_result = new ProcessResult(
			command: sprintf( '%s%s', self::COMMAND_TYPE_WP === $type ? 'wp ' : '', $result->command ),
			exit_code: $result->return_code,
			stdout: $result->stdout,
			stderr: $result->stderr,
		);

		if ( ! $quiet ) {
			// Not colorized: `%` is common in commands (e.g. ssh's ControlPath).
			$where = $this->get_name_colorized( '[', ']' );
			WP_CLI::log( "{$where} {$process_result->command}\n" );
		}

		if ( ! $process_result->is_successful() ) {
			throw new ProcessFailedException( $process_result );
		}

		return $process_result;
	}

	/**
	 * Run a callback while `WP_CLI::runcommand()` sees no global parameter
	 *
	 * `runcommand()` reads them back from `$GLOBALS['argv']`, there is no
	 * option to leave them out.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private static function without_runtime_args( callable $callback ): mixed {
		$argv = $GLOBALS['argv'] ?? null;
		if ( ! is_array( $argv ) || [] === self::get_runtime_config() ) {
			return $callback();
		}

		// The script path only: what follows is the `move` command and its
		// global parameters, which runcommand() would parse again.
		$GLOBALS['argv'] = array_slice( $argv, 0, 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.
		try {
			return $callback();
		} finally {
			$GLOBALS['argv'] = $argv; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.
		}
	}

	/**
	 * Create an alias from its WP-CLI configuration
	 *
	 * @param alias_config $config
	 */
	public static function create( string $name, array $config = [] ): self {
		return self::from_config( $name, $config, self::get_ssh_defaults() );
	}

	/**
	 * Create an alias from its configuration and the SSH defaults it inherits
	 *
	 * @param alias_config $config
	 * @param ssh_defaults|null $ssh_defaults Null on WP-CLI 2.x, which has neither
	 *                                        `ssh-args` nor root-level SSH defaults.
	 */
	public static function from_config( string $name, array $config, ?array $ssh_defaults = null ): self {
		$ssh = $config['ssh'] ?? null;
		if ( null !== $ssh ) {
			/** @var ssh_bits $ssh_bits */
			$ssh_bits = Utils\parse_ssh_url( $ssh );
		}

		$path = $ssh_bits['path'] ?? $config['path'] ?? null;

		if ( ! $path ) {
			throw new InvalidArgumentException( 'A path is required' );
		}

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

		return new self(
			name: $name,
			path: $path,
			url: $config['url'] ?? null,
			ssh_bits: $ssh_bits ?? null,
			user: $ssh_options['user'],
			host: $ssh_options['host'],
			port: isset( $ssh_bits['port'] ) ? (int) $ssh_bits['port'] : null,
			key: $ssh_options['key'],
			proxyjump: $ssh_options['proxyjump'],
			ssh_config: $ssh_options['ssh_config'],
			ssh_args: null !== $ssh && null !== $ssh_defaults ? self::resolve_ssh_args( $name, $config, $ssh_defaults ) : [],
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
