<?php

namespace n5s\WpCliMove;

use InvalidArgumentException;
use n5s\WpCliMove\Model\Alias;
use n5s\WpCliMove\Output\LegacyReporter;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ReportingExecutor;
use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use n5s\WpCliMove\WpCli\WpCliExecutor;
use RuntimeException;
use WP_CLI;
use WP_CLI\Runner;
use WP_CLI\Utils;
use function cli\menu;

/**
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
 */
class MoveCommand {

	private const DATA_TYPE_DB      = 'db';
	private const DATA_TYPE_UPLOADS = 'uploads';
	private const DATA_TYPES        = [
		self::DATA_TYPE_DB,
		self::DATA_TYPE_UPLOADS,
	];

	public const DEFAULT_MYSQLDUMP_ASSOC_ARGS = [
		'add-drop-table'     => true,
		'all-tablespaces'    => true,
		'single-transaction' => true,
		'quick'              => true,
		'lock-tables'        => 'false',
	];

	public const DEFAULT_RSYNC_ARGS = [
		'progress'       => true,
		'recursive'      => true,
		'links'          => true,
		'perms'          => true,
		'times'          => true,
		'omit-dir-times' => true,
		'compress'       => true,
		'delete'         => true,
	];

	/**
	 * Pull content from remote alias
	 *
	 * ## OPTIONS
	 *
	 * [<alias>]
	 * : The alias you want to pull from.
	 *
	 * [--db]
	 * : Pull only the database.
	 *
	 * [--uploads]
	 * : Pull only the uploads folder.
	 *
	 * [--disable-compress]
	 * : Disable database dump compression.
	 *
	 * [--dry-run]
	 * : Print the command sequence without making any changes.
	 *
	 * ## EXAMPLES
	 *
	 *     wp move pull staging
	 *
	 * @when after_wp_config_load
	 *
	 * @param array<string> $args
	 * @param array<string, bool> $assoc_args
	 */
	public function pull( array $args, array $assoc_args ): void {
		$this->sync( __FUNCTION__, $args[0] ?? null, $assoc_args );
	}

	/**
	 * Push content to remote alias
	 *
	 * ## OPTIONS
	 *
	 * [<alias>]
	 * : The alias you want to push to.
	 *
	 * [--db]
	 * : Push only the database.
	 *
	 * [--uploads]
	 * : Push only the uploads folder.
	 *
	 * [--disable-compress]
	 * : Disable database dump compression.
	 *
	 * [--dry-run]
	 * : Print the command sequence without making any changes.
	 *
	 * [--v]
	 * : Print the commands being run.
	 *
	 * [--vv]
	 * : Print the commands being run and the output.
	 *
	 * ## EXAMPLES
	 *
	 *     wp move push staging
	 *
	 * @when after_wp_config_load
	 *
	 * @param array<string> $args
	 * @param array<string, bool> $assoc_args
	 */
	public function push( array $args, array $assoc_args ): void {
		$this->sync( __FUNCTION__, $args[0] ?? null, $assoc_args );
	}

	/**
	 * Sync content between two aliases
	 *
	 * @param string $direction
	 * @param string|null $alias
	 * @param array<string, bool> $assoc_args
	 * @return void
	 */
	private function sync( string $direction, ?string $alias, array $assoc_args ): void {
		$disable_compress = (bool) Utils\get_flag_value( $assoc_args, 'disable-compress', false );
		$dry_run          = (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false );

		$data_types = $this->get_data_types( $assoc_args );

		$executor = new WpCliExecutor();
		if ( $dry_run ) {
			$executor = new DryRunExecutor( $executor );
		}
		$executor = new ReportingExecutor( $executor, new LegacyReporter() );

		try {
			$from = 'push' === $direction ? $this->get_local_alias( $executor ) : $this->get_alias( $executor, $alias );
			$to   = 'push' === $direction ? $this->get_alias( $executor, $alias ) : $this->get_local_alias( $executor );

			// A destination where WordPress is not installed yet cannot tell
			// where its uploads go: they follow the database in that case.
			$uploads_first = $data_types['uploads'] && ( ! $data_types['db'] || null !== self::get_upload_path( $to ) );

			if ( $uploads_first ) {
				$this->sync_uploads( $from, $to, $dry_run );
			}

			if ( $data_types['db'] ) {
				$this->{"{$direction}_db"}( $from, $to, self::get_config_url(), ! $disable_compress );
			}

			if ( $data_types['uploads'] && ! $uploads_first ) {
				$this->sync_uploads( $from, $to, $dry_run );
			}
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * Pulls the database from a remote alias
	 *
	 * @param Alias $from
	 * @param Alias $to
	 * @param string|null $config_url See {@see self::get_config_url()}.
	 * @param bool $compress
	 */
	private function pull_db( Alias $from, Alias $to, ?string $config_url, bool $compress = true ): void {
		$this->log_section( "⬇️ Pulling database from {$from}" );

		// Read before the import overwrites the local home URL.
		[ $from_url, $to_url ] = self::get_urls( $from, $to, $config_url );

		$this->backup_or_create_db( $to, $to, $compress );

		// Export remote DB to local
		// TODO: compress for transfer
		$db_tmp_file = $to->get_filename_tmp( false );
		$from->export_db( $to, $db_tmp_file, false );

		// Import remote database
		$to->import_db( $db_tmp_file );

		// Replace URLs
		$this->replace_urls( $from, $to, $from_url, $to_url );

		// Delete tmp file
		$to->remove_file( $db_tmp_file );
	}

	/**
	 * Push the database to a remote alias
	 *
	 * @param Alias $from
	 * @param Alias $to
	 * @param string|null $config_url See {@see self::get_config_url()}.
	 * @param bool $compress
	 */
	private function push_db( Alias $from, Alias $to, ?string $config_url, bool $compress = true ): void {
		$this->log_section( "⬆️ Pushing database to {$to}" );

		[ $from_url, $to_url ] = self::get_urls( $from, $to, $config_url );

		// Backed up on the local side.
		$this->backup_or_create_db( $to, $from, $compress );

		// Export local DB (reimported later, store filename)
		$from_dump_tmp = $to->get_filename_tmp( false );
		$from->export_db( $from, $from_dump_tmp, false );

		// The search-replace modifies the local DB: restore it whatever happens.
		// Nothing in the try block may exit (e.g. WP_CLI::error()), that would
		// skip the finally block: failures are thrown instead.
		try {
			// Search replace URLs
			$this->replace_urls( $from, $to, $from_url, $to_url );

			// Export local DB with replaced URLs to remote
			$to_dump_tmp = $to->get_filename_tmp( false, true );
			try {
				$from->export_db( $to, $to_dump_tmp, $compress );
			} catch ( ProcessFailedException $e ) {
				// Delete tmp remote file in case of failure
				$this->try_remove_file( $to, $to_dump_tmp );
				throw $e;
			}

			// Import remote DB
			$to->import_db( $to_dump_tmp );

			// Delete tmp remote file
			$to->remove_file( $to_dump_tmp );
		} finally {
			$this->restore_local_db( $from, $from_dump_tmp );
		}
	}

	/**
	 * Get the `url` setting of wp-cli.yml (or `--url`)
	 *
	 * Read here rather than where it is used: the database sync stays
	 * callable without an initialized WP-CLI runner (unit tests).
	 *
	 * @return string|null
	 */
	private static function get_config_url(): ?string {
		$config_url = WP_CLI::get_config( 'url' );
		return is_string( $config_url ) && '' !== $config_url ? $config_url : null;
	}

	/**
	 * Get the home URLs of both sides, before anything is written
	 *
	 * Without WordPress installed yet, a local install falls back to the
	 * `url` setting of wp-cli.yml (or `--url`), a remote one has to set the
	 * `url` of its alias.
	 *
	 * @param Alias $from
	 * @param Alias $to
	 * @param string|null $config_url See {@see self::get_config_url()}.
	 * @return array{string, string}
	 */
	private static function get_urls( Alias $from, Alias $to, ?string $config_url ): array {
		return array_map(
			fn( Alias $alias ): string => $alias->get_url( $alias->is_local() ? $config_url : null ),
			[ $from, $to ]
		);
	}

	/**
	 * Back up the destination database, or create it when it does not exist
	 *
	 * @param Alias $to
	 * @param Alias $local Where the backup is stored.
	 * @param bool $compress
	 */
	private function backup_or_create_db( Alias $to, Alias $local, bool $compress ): void {
		if ( ! $to->has_database() ) {
			WP_CLI::log( "The database of {$to} does not exist yet, nothing to back up: creating it." );
			$to->create_database();
			return;
		}

		$to->export_db( $local, $to->get_filename_backup( $compress ), $compress );
	}

	/**
	 * Restore the local database from the dump taken before the search-replace
	 *
	 * @param Alias $local
	 * @param string $dump
	 */
	private function restore_local_db( Alias $local, string $dump ): void {
		try {
			$local->import_db( $dump );
		} catch ( ProcessFailedException $e ) {
			// Keep the dump: it is the only copy of the original database.
			WP_CLI::warning( sprintf( "Could not restore the local database, import %s manually.\n%s", $local->get_file_path( $dump ), $e->getMessage() ) );
			return;
		}

		$this->try_remove_file( $local, $dump );
	}

	/**
	 * Remove a temporary file, a failure is only reported
	 *
	 * @param Alias $alias
	 * @param string $file
	 */
	private function try_remove_file( Alias $alias, string $file ): void {
		try {
			$alias->remove_file( $file );
		} catch ( ProcessFailedException $e ) {
			WP_CLI::warning( sprintf( 'Could not remove %s on %s: %s', $file, $alias, $e->get_process_result()->stderr ) );
		}
	}

	/**
	 * Search and replace URLs
	 *
	 * @param Alias $from
	 * @param Alias $to
	 * @param string $from_url
	 * @param string $to_url
	 * @return void
	 */
	private function replace_urls( Alias $from, Alias $to, string $from_url, string $to_url ): void {
		if ( $from_url === $to_url ) {
			WP_CLI::warning( 'Home URLs are the same, skipping search-replace' );
			return;
		}

		// Listed on the source side, whose database always matches its own
		// configuration at this point. Null when not a multisite.
		$site_urls = $from->get_site_urls();

		// Resolved on the source side too: `db prefix` needs a loaded WordPress,
		// which the destination cannot provide until domains are fully replaced.
		$replacements = self::get_url_replacements( $from_url, $to_url, $site_urls, fn(): string => $from->get_base_prefix() );

		foreach ( $replacements as $replacement ) {
			$this->replace( $from, $to, $replacement['search'], $replacement['replace'], $replacement['url'], $replacement['tables'] );
		}
	}

	/**
	 * Get the search-replace operations that move a database from one home URL to another
	 *
	 * On a multisite, every operation bootstraps the main site with its source
	 * URL: it still resolves until the last operation replaces the bare
	 * domains in wp_blogs/wp_site, and its prefix is the base one, so
	 * `--all-tables-with-prefix` covers the tables of every site.
	 *
	 * @param string $from_url
	 * @param string $to_url
	 * @param list<string>|null $site_urls Source site URLs, null when not a multisite.
	 * @param callable(): string $base_prefix Only called when bare domains are replaced.
	 * @return list<array{search: string, replace: string, url: string|null, tables: list<string>}>
	 */
	public static function get_url_replacements( string $from_url, string $to_url, ?array $site_urls, callable $base_prefix ): array {
		$main_url     = null !== $site_urls ? $from_url : null;
		$replacements = [ self::url_replacement( $from_url, $to_url, $main_url ) ];

		if ( null === $site_urls ) {
			return $replacements;
		}

		$from_host = Utils\parse_url( $from_url, PHP_URL_HOST );
		$to_host   = Utils\parse_url( $to_url, PHP_URL_HOST );

		if ( ! is_string( $from_host ) || ! is_string( $to_host ) || $from_host === $to_host ) {
			return $replacements;
		}

		// Subdomain site URLs do not contain the main site URL, they each need
		// their own replacement pair (en.example.org => en.example.test).
		foreach ( $site_urls as $site_url ) {
			$mapped_url = self::map_site_url( $site_url, $from_host, $to_url );
			if ( null !== $mapped_url ) {
				$replacements[] = self::url_replacement( rtrim( $site_url, '/' ), $mapped_url, $main_url );
			}
		}

		// wp_site/wp_blogs store bare domains. Restrict the bare domain
		// replacement to these two tables, so email addresses or domain mentions
		// in content are left untouched. Last: the main site would not resolve
		// with its source URL anymore.
		$prefix         = $base_prefix();
		$replacements[] = self::url_replacement( $from_host, $to_host, $main_url, [ "{$prefix}blogs", "{$prefix}site" ] );

		return $replacements;
	}

	/**
	 * @param string $search
	 * @param string $replace
	 * @param string|null $url Site to bootstrap, null on a single site.
	 * @param list<string> $tables
	 * @return array{search: string, replace: string, url: string|null, tables: list<string>}
	 */
	private static function url_replacement( string $search, string $replace, ?string $url, array $tables = [] ): array {
		return [
			'search'  => $search,
			'replace' => $replace,
			'url'     => $url,
			'tables'  => $tables,
		];
	}

	/**
	 * Map a site URL to its destination equivalent, swapping the network domain
	 *
	 * @param string $site_url
	 * @param string $from_host
	 * @param string $to_url
	 * @return string|null Null when the site needs no dedicated replacement
	 *                     (main host) or cannot be mapped (custom mapped domain).
	 */
	private static function map_site_url( string $site_url, string $from_host, string $to_url ): ?string {
		$site_host = Utils\parse_url( $site_url, PHP_URL_HOST );
		if ( ! is_string( $site_host ) || $site_host === $from_host ) {
			return null;
		}

		if ( ! str_ends_with( $site_host, '.' . $from_host ) ) {
			WP_CLI::warning( "Site {$site_url} uses a custom mapped domain, skipping its URL replacement" );
			return null;
		}

		$to_scheme = Utils\parse_url( $to_url, PHP_URL_SCHEME );
		$to_host   = Utils\parse_url( $to_url, PHP_URL_HOST );
		if ( ! is_string( $to_scheme ) || ! is_string( $to_host ) ) {
			return null;
		}

		$to_port   = Utils\parse_url( $to_url, PHP_URL_PORT );
		$site_path = Utils\parse_url( $site_url, PHP_URL_PATH );

		return sprintf(
			'%s://%s%s%s',
			$to_scheme,
			substr( $site_host, 0, -strlen( $from_host ) ) . $to_host,
			is_int( $to_port ) ? ':' . $to_port : '',
			is_string( $site_path ) ? rtrim( $site_path, '/' ) : ''
		);
	}

	/**
	 * Run replace command
	 *
	 * @param Alias $from
	 * @param Alias $to
	 * @param string $from_string
	 * @param string $to_string
	 * @param string|null $url Site to bootstrap (multisite), null on a single site.
	 * @param array<string> $tables Restrict the replacement to these tables.
	 * @return void
	 */
	private function replace( Alias $from, Alias $to, string $from_string, string $to_string, ?string $url = null, array $tables = [] ): void {
		$where = $from;
		if ( ! $where->is_local() ) {
			$where = $to;
		}

		$replace_command = Utils\esc_cmd( 'search-replace %s %s', $from_string, $to_string );

		foreach ( $tables as $table ) {
			$replace_command .= Utils\esc_cmd( ' %s', $table );
		}

		if ( null !== $url ) {
			// Bootstrap against a URL the database currently contains, the
			// configured DOMAIN_CURRENT_SITE may not.
			$replace_command .= Utils\esc_cmd( ' --url=%s', $url );
		}

		if ( [] === $tables ) {
			// Scope to all prefixed tables. By default search-replace only
			// covers the tables registered on $wpdb (--network too), which
			// misses plugin tables (e.g. Yoast indexables).
			$replace_command .= ' --all-tables-with-prefix';
		}

		$where->run_wp( $replace_command );
	}

	/**
	 * Rsync uploads between two aliases
	 *
	 * @param Alias $from
	 * @param Alias $to
	 * @return void
	 */
	private function sync_uploads( Alias $from, Alias $to, bool $dry_run = false ): void {
		$remote = $from->is_local() ? $to : $from;
		$local  = $from->is_local() ? $from : $to;

		$from_path = self::get_upload_path( $from );
		$to_path   = self::get_upload_path( $to );

		if ( null !== $from_path && null === $to_path && $dry_run ) {
			// The database the destination needs was not actually synced.
			WP_CLI::log( "Uploads would be synced once the database is in place, the upload path of {$to} cannot be read before." );
			return;
		}

		foreach ( [ [ $from, $from_path ], [ $to, $to_path ] ] as [ $alias, $path ] ) {
			if ( null === $path ) {
				throw new RuntimeException( "Could not read the upload path of {$alias}, is WordPress installed there?" );
			}
		}

		$this->log_section( sprintf( '%s %s', $to->is_local() ? '⬇️ Pulling uploads from' : '⬆️ Pushing uploads to', $remote ) );

		$rsync_args = Utils\assoc_args_to_str( self::DEFAULT_RSYNC_ARGS );

		try {
			$source = $from->get_connection()->rsync_location( "{$from_path}/" );
			$target = $to->get_connection()->rsync_location( "{$to_path}/" );
			$rsh    = $remote->get_connection()->rsync_rsh();
		} catch ( UnsupportedSchemeException $e ) {
			throw new RuntimeException( sprintf( 'Uploads can only be synced over SSH, alias %s uses %s.', $remote->get_name(), $e->scheme ), 0, $e );
		}

		// The transport is not the connection's shell command: that one is
		// already shell-escaped, so routing it through --rsh escapes it twice.
		// GNU rsync tolerates the extra quotes, but openrsync (macOS 15+/BSD)
		// does not. esc_cmd escapes the transport exactly once; the host
		// travels in the `[user@]host:path` location.
		$command = null === $rsh
			? Utils\esc_cmd( "{$rsync_args} %s %s", $source, $target )
			: Utils\esc_cmd( "{$rsync_args} --rsh=%s %s %s", $rsh, $source, $target );

		$local->run_command( 'rsync', $command );
	}

	/**
	 * Get the upload path of an alias
	 *
	 * @param Alias $alias
	 * @return string|null Null when WordPress cannot be loaded there.
	 */
	private static function get_upload_path( Alias $alias ): ?string {
		try {
			$path = trim( $alias->get_upload_path() );
		} catch ( ProcessFailedException ) {
			return null;
		}

		return '' !== $path ? $path : null;
	}

	/**
	 * Get data types to sync
	 *
	 * @param array<string, bool> $args
	 * @return array<value-of<self::DATA_TYPES>, bool>
	 */
	private function get_data_types( array $args ): array {
		$data_types = array_combine( self::DATA_TYPES, array_map( fn( string $type ): bool => (bool) Utils\get_flag_value( $args, $type, false ), self::DATA_TYPES ) );

		return count( array_filter( $data_types ) ) === 0 ? array_fill_keys( self::DATA_TYPES, true ) : $data_types;
	}

	/**
	 * Get the alias
	 *
	 * @param string|null $alias_name Show a menu of the available aliases when null.
	 * @return Alias
	 * @throws InvalidArgumentException When the alias cannot be synced with.
	 */
	private function get_alias( Executor $executor, ?string $alias_name = null ): Alias {
		if ( null === $alias_name ) {
			$aliases = $this->get_aliases( $executor );
			if ( count( $aliases ) === 0 ) {
				WP_CLI::error( 'No aliases found' );
			}

			$alias_name = menu(
				items: array_map( fn( Alias $a ): string => $a->get_menu_label(), $aliases ),
				title: 'Select an alias',
			);

			return $aliases[ $alias_name ];
		}

		if ( '' === $alias_name ) {
			WP_CLI::error( 'Please provide an alias' );
		}

		$alias_name = self::prefix_alias( $alias_name );

		$aliases = $this->get_runner_aliases();
		if ( ! array_key_exists( $alias_name, $aliases ) ) {
			WP_CLI::error( "Alias {$alias_name} not found" );
		}

		return self::create_alias( $alias_name, $aliases[ $alias_name ], $executor );
	}

	/**
	 * Create an alias, if it is one this command can sync with
	 *
	 * @param string $name
	 * @param alias_config|string $config
	 * @return Alias
	 * @throws InvalidArgumentException
	 */
	private static function create_alias( string $name, array|string $config, Executor $executor ): Alias {
		// `@all` is described by a string, not configured.
		if ( Alias::ALL_ALIAS === $name || is_string( $config ) ) {
			throw new InvalidArgumentException( sprintf( 'Alias %s is not supported', $name ) );
		}

		if ( self::is_alias_group( $config ) ) {
			throw new InvalidArgumentException( 'Group of aliases is not supported' );
		}

		return Alias::create( $name, $config, $executor );
	}

	/**
	 * Whether a configuration is a group of aliases
	 *
	 * A group is a list of alias names, an alias is a map of settings. Its
	 * values are not inspected: an alias setting can be a list too (WP-CLI 3
	 * `ssh-args`).
	 *
	 * @param alias_config|string $config
	 * @return bool
	 */
	public static function is_alias_group( array|string $config ): bool {
		return is_array( $config ) && [] !== $config && array_is_list( $config );
	}

	/**
	 * Get the aliases this command can sync with
	 *
	 * Groups and `@all` are left out, an alias with an invalid configuration
	 * is reported.
	 *
	 * @return array<string, Alias>
	 */
	private function get_aliases( Executor $executor ): array {
		$aliases = [];
		foreach ( $this->get_runner_aliases() as $name => $config ) {
			if ( Alias::ALL_ALIAS === $name || is_string( $config ) || self::is_alias_group( $config ) ) {
				continue;
			}

			try {
				$aliases[ $name ] = self::create_alias( $name, $config, $executor );
			} catch ( InvalidArgumentException $e ) {
				WP_CLI::warning( "Alias {$name} skipped: {$e->getMessage()}" );
			}
		}

		return $aliases;
	}

	/**
	 * Get local alias
	 *
	 * @return Alias
	 */
	private function get_local_alias( Executor $executor ): Alias {
		$config = [ 'path' => $this->get_local_path() ];

		// The command runs once wp-config.php is loaded: WP_HOME, when set,
		// is the home URL WordPress uses, even read from a `.env` file.
		$home = defined( 'WP_HOME' ) ? constant( 'WP_HOME' ) : null;
		if ( is_string( $home ) && '' !== $home ) {
			$config['url'] = $home;
		}

		return Alias::create( Alias::LOCAL_ALIAS, $config, $executor );
	}

	/**
	 * Get local path, prefer project config path to wp root
	 *
	 * @return string
	 */
	private function get_local_path(): string {
		$path = $this->get_runner()->get_project_config_path();
		return $path ? dirname( $path ) : $this->get_runner()->find_wp_root();
	}

	/**
	 * Display a section
	 *
	 * @param string $title
	 * @return void
	 */
	private function log_section( string $title ): void {
		$length       = 100;
		$title_length = mb_strlen( $title );

		$left  = str_repeat( '▬', 2 );
		$right = str_repeat( '▬', $length - $title_length - 4 );

		WP_CLI::log( WP_CLI::colorize( "\n{$left} %9{$title}%n {$right}\n" ) );
	}

	/**
	 * Get runner aliases
	 *
	 * @return array<string, alias_config|string>
	 */
	private function get_runner_aliases(): array {
		/** @var array<string, alias_config|string> $aliases */
		$aliases = $this->get_runner()->aliases;

		return self::normalize_aliases( $aliases );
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
	public static function normalize_aliases( array $aliases ): array {
		$normalized = [];
		foreach ( $aliases as $name => $config ) {
			if ( is_array( $config ) && array_is_list( $config ) ) {
				$config = array_map( self::prefix_alias( ... ), $config );
			}

			$normalized[ self::prefix_alias( $name ) ] = $config;
		}

		return $normalized;
	}

	private static function prefix_alias( string $name ): string {
		return str_starts_with( $name, '@' ) ? $name : '@' . $name;
	}

	private function get_runner(): Runner {
		return WP_CLI::get_runner();
	}
}
