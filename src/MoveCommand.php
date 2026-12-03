<?php

namespace n5s\WpCliMove;

use InvalidArgumentException;
use n5s\WpCliMove\Output\LegacyReporter;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ReportingExecutor;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use n5s\WpCliMove\WpCli\AliasRepository;
use n5s\WpCliMove\WpCli\WpCliExecutor;
use RuntimeException;
use WP_CLI;
use WP_CLI\Utils;
use function cli\menu;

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
		$this->sync( Direction::Pull, $args[0] ?? null, $assoc_args );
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
		$this->sync( Direction::Push, $args[0] ?? null, $assoc_args );
	}

	/**
	 * Sync content between two aliases
	 *
	 * @param Direction $direction
	 * @param string|null $alias
	 * @param array<string, bool> $assoc_args
	 * @return void
	 */
	private function sync( Direction $direction, ?string $alias, array $assoc_args ): void {
		$disable_compress = (bool) Utils\get_flag_value( $assoc_args, 'disable-compress', false );
		$dry_run          = (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false );

		$data_types = $this->get_data_types( $assoc_args );

		$executor = new WpCliExecutor();
		if ( $dry_run ) {
			$executor = new DryRunExecutor( $executor );
		}
		$executor = new ReportingExecutor( $executor, new LegacyReporter() );

		try {
			$aliases = AliasRepository::from_runner( WP_CLI::get_runner() );

			// The source is resolved first, as it always was.
			if ( Direction::Pull === $direction ) {
				$remote = $this->get_installation( $aliases, $executor, $alias );
				$local  = new Installation( $aliases->local(), $executor );
			} else {
				$local  = new Installation( $aliases->local(), $executor );
				$remote = $this->get_installation( $aliases, $executor, $alias );
			}

			$transfer = new Transfer( $direction, $local, $remote );

			// A destination where WordPress is not installed yet cannot tell
			// where its uploads go: they follow the database in that case.
			$uploads_first = $data_types['uploads'] && ( ! $data_types['db'] || null !== self::get_upload_path( $transfer->destination() ) );

			if ( $uploads_first ) {
				$this->sync_uploads( $transfer, $dry_run );
			}

			if ( $data_types['db'] ) {
				$sync_db = match ( $direction ) {
					Direction::Pull => $this->pull_db( ... ),
					Direction::Push => $this->push_db( ... ),
				};
				$sync_db( $transfer, self::get_config_url(), ! $disable_compress );
			}

			if ( $data_types['uploads'] && ! $uploads_first ) {
				$this->sync_uploads( $transfer, $dry_run );
			}
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * Pulls the database from a remote alias
	 *
	 * @param Transfer $transfer
	 * @param string|null $config_url See {@see self::get_config_url()}.
	 * @param bool $compress
	 */
	private function pull_db( Transfer $transfer, ?string $config_url, bool $compress = true ): void {
		$local  = $transfer->local;
		$remote = $transfer->remote;

		$this->log_section( "⬇️ Pulling database from {$remote->stage->name}" );

		// Read before the import overwrites the local home URL.
		[ $from_url, $to_url ] = self::get_urls( $transfer, $config_url );

		$this->backup_or_create_db( $transfer, $compress );

		// Export remote DB to local
		// TODO: compress for transfer
		$db_tmp_file = $local->get_filename_tmp( false );
		$remote->export_db( $local, $db_tmp_file, false );

		// Import remote database
		$local->import_db( $db_tmp_file );

		// Replace URLs
		$this->replace_urls( $transfer, $from_url, $to_url );

		// Delete tmp file
		$local->remove_file( $db_tmp_file );
	}

	/**
	 * Push the database to a remote alias
	 *
	 * @param Transfer $transfer
	 * @param string|null $config_url See {@see self::get_config_url()}.
	 * @param bool $compress
	 */
	private function push_db( Transfer $transfer, ?string $config_url, bool $compress = true ): void {
		$local  = $transfer->local;
		$remote = $transfer->remote;

		$this->log_section( "⬆️ Pushing database to {$remote->stage->name}" );

		[ $from_url, $to_url ] = self::get_urls( $transfer, $config_url );

		// Backed up on the local side.
		$this->backup_or_create_db( $transfer, $compress );

		// Export local DB (reimported later, store filename)
		$local_dump_tmp = $remote->get_filename_tmp( false );
		$local->export_db( $local, $local_dump_tmp, false );

		// The search-replace modifies the local DB: restore it whatever happens.
		// Nothing in the try block may exit (e.g. WP_CLI::error()), that would
		// skip the finally block: failures are thrown instead.
		try {
			// Search replace URLs
			$this->replace_urls( $transfer, $from_url, $to_url );

			// Export local DB with replaced URLs to remote
			$remote_dump_tmp = $remote->get_filename_tmp( false, true );
			try {
				$local->export_db( $remote, $remote_dump_tmp, $compress );
			} catch ( ProcessFailedException $e ) {
				// Delete tmp remote file in case of failure
				$this->try_remove_file( $remote, $remote_dump_tmp );
				throw $e;
			}

			// Import remote DB
			$remote->import_db( $remote_dump_tmp );

			// Delete tmp remote file
			$remote->remove_file( $remote_dump_tmp );
		} finally {
			$this->restore_local_db( $local, $local_dump_tmp );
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
	 * @param Transfer $transfer
	 * @param string|null $config_url See {@see self::get_config_url()}.
	 * @return array{string, string} The source URL, then the destination one.
	 */
	private static function get_urls( Transfer $transfer, ?string $config_url ): array {
		return array_map(
			fn( Installation $installation ): string => $installation->home_url( $installation === $transfer->local ? $config_url : null ),
			[ $transfer->source(), $transfer->destination() ]
		);
	}

	/**
	 * Back up the destination database, or create it when it does not exist
	 *
	 * The backup is stored on the local side.
	 *
	 * @param Transfer $transfer
	 * @param bool $compress
	 */
	private function backup_or_create_db( Transfer $transfer, bool $compress ): void {
		$destination = $transfer->destination();

		if ( ! $destination->has_database() ) {
			WP_CLI::log( "The database of {$destination->stage->name} does not exist yet, nothing to back up: creating it." );
			$destination->create_database();
			return;
		}

		$destination->export_db( $transfer->local, $destination->get_filename_backup( $compress ), $compress );
	}

	/**
	 * Restore the local database from the dump taken before the search-replace
	 *
	 * @param Installation $local
	 * @param string $dump
	 */
	private function restore_local_db( Installation $local, string $dump ): void {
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
	 * @param Installation $installation
	 * @param string $file
	 */
	private function try_remove_file( Installation $installation, string $file ): void {
		try {
			$installation->remove_file( $file );
		} catch ( ProcessFailedException $e ) {
			WP_CLI::warning( sprintf( 'Could not remove %s on %s: %s', $file, $installation->stage->name, $e->get_process_result()->stderr ) );
		}
	}

	/**
	 * Search and replace URLs
	 *
	 * @param Transfer $transfer
	 * @param string $from_url
	 * @param string $to_url
	 * @return void
	 */
	private function replace_urls( Transfer $transfer, string $from_url, string $to_url ): void {
		if ( $from_url === $to_url ) {
			WP_CLI::warning( 'Home URLs are the same, skipping search-replace' );
			return;
		}

		$source = $transfer->source();

		// Listed on the source side, whose database always matches its own
		// configuration at this point. Null when not a multisite.
		$site_urls = $source->site_urls();

		// Resolved on the source side too: `db prefix` needs a loaded WordPress,
		// which the destination cannot provide until domains are fully replaced.
		$replacements = self::get_url_replacements( $from_url, $to_url, $site_urls, fn(): string => $source->base_prefix() );

		foreach ( $replacements as $replacement ) {
			$this->replace( $transfer->local, $replacement['search'], $replacement['replace'], $replacement['url'], $replacement['tables'] );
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
	 * @param Installation $local Where the replacement runs: the source database on a push, the imported one on a pull.
	 * @param string $from_string
	 * @param string $to_string
	 * @param string|null $url Site to bootstrap (multisite), null on a single site.
	 * @param array<string> $tables Restrict the replacement to these tables.
	 * @return void
	 */
	private function replace( Installation $local, string $from_string, string $to_string, ?string $url = null, array $tables = [] ): void {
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

		$local->wp( $replace_command );
	}

	/**
	 * Rsync uploads between two aliases
	 *
	 * @param Transfer $transfer
	 * @param bool $dry_run
	 * @return void
	 */
	private function sync_uploads( Transfer $transfer, bool $dry_run = false ): void {
		$from = $transfer->source();
		$to   = $transfer->destination();

		$from_path = self::get_upload_path( $from );
		$to_path   = self::get_upload_path( $to );

		if ( null !== $from_path && null === $to_path && $dry_run ) {
			// The database the destination needs was not actually synced.
			WP_CLI::log( "Uploads would be synced once the database is in place, the upload path of {$to->stage->name} cannot be read before." );
			return;
		}

		foreach ( [ [ $from, $from_path ], [ $to, $to_path ] ] as [ $installation, $path ] ) {
			if ( null === $path ) {
				throw new RuntimeException( "Could not read the upload path of {$installation->stage->name}, is WordPress installed there?" );
			}
		}

		$title = match ( $transfer->direction ) {
			Direction::Pull => '⬇️ Pulling uploads from',
			Direction::Push => '⬆️ Pushing uploads to',
		};
		$this->log_section( sprintf( '%s %s', $title, $transfer->remote->stage->name ) );

		$rsync_args = Utils\assoc_args_to_str( self::DEFAULT_RSYNC_ARGS );

		try {
			$source = $from->stage->connection->rsync_location( "{$from_path}/" );
			$target = $to->stage->connection->rsync_location( "{$to_path}/" );
			$rsh    = $transfer->remote->stage->connection->rsync_rsh();
		} catch ( UnsupportedSchemeException $e ) {
			throw new RuntimeException( sprintf( 'Uploads can only be synced over SSH, alias %s uses %s.', $transfer->remote->stage->name, $e->scheme ), 0, $e );
		}

		// The transport is not the connection's shell command: that one is
		// already shell-escaped, so routing it through --rsh escapes it twice.
		// GNU rsync tolerates the extra quotes, but openrsync (macOS 15+/BSD)
		// does not. esc_cmd escapes the transport exactly once; the host
		// travels in the `[user@]host:path` location.
		$command = null === $rsh
			? Utils\esc_cmd( "{$rsync_args} %s %s", $source, $target )
			: Utils\esc_cmd( "{$rsync_args} --rsh=%s %s %s", $rsh, $source, $target );

		$transfer->local->exec( 'rsync', $command );
	}

	/**
	 * Get the upload path of an install
	 *
	 * @param Installation $installation
	 * @return string|null Null when WordPress cannot be loaded there.
	 */
	private static function get_upload_path( Installation $installation ): ?string {
		try {
			$path = trim( $installation->upload_path() );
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
	 * Get the install behind the alias
	 *
	 * @param string|null $alias_name Show a menu of the available aliases when null.
	 * @return Installation
	 * @throws InvalidArgumentException When the alias cannot be synced with.
	 */
	private function get_installation( AliasRepository $aliases, Executor $executor, ?string $alias_name = null ): Installation {
		if ( null === $alias_name ) {
			$choices = $this->get_installations( $aliases, $executor );
			if ( count( $choices ) === 0 ) {
				WP_CLI::error( 'No aliases found' );
			}

			$alias_name = menu(
				items: array_map( self::get_menu_label( ... ), $choices ),
				title: 'Select an alias',
			);

			return $choices[ $alias_name ];
		}

		if ( '' === $alias_name ) {
			WP_CLI::error( 'Please provide an alias' );
		}

		return new Installation( $aliases->get( $alias_name ), $executor );
	}

	/**
	 * Get the installs this command can sync with
	 *
	 * An alias with an invalid configuration is reported.
	 *
	 * @return array<string, Installation>
	 */
	private function get_installations( AliasRepository $aliases, Executor $executor ): array {
		$choices = [];
		foreach ( $aliases->names() as $name ) {
			try {
				$choices[ $name ] = new Installation( $aliases->get( $name ), $executor );
			} catch ( InvalidArgumentException $e ) {
				WP_CLI::warning( "Alias {$name} skipped: {$e->getMessage()}" );
			}
		}

		return $choices;
	}

	/**
	 * Get menu label
	 *
	 * @param Installation $installation
	 * @return string
	 */
	private static function get_menu_label( Installation $installation ): string {
		$stage  = $installation->stage;
		$detail = $stage->connection->address( $stage->path );
		return WP_CLI::colorize( self::get_name_colorized( $stage ) . " - %y({$detail})%n" );
	}

	/**
	 * Get the name of a stage, green when on this machine, red otherwise
	 *
	 * @param Stage $stage
	 * @return string
	 */
	private static function get_name_colorized( Stage $stage ): string {
		// A path-only alias on this machine gets a LocalConnection too.
		return WP_CLI::colorize( sprintf( '%s%s%%N', $stage->connection instanceof LocalConnection ? '%G' : '%R', $stage->name ) );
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
}
