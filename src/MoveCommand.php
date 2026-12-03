<?php

namespace n5s\WpCliMove;

use InvalidArgumentException;
use n5s\WpCliMove\Output\LegacyReporter;
use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ReportingExecutor;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\DatabaseSync;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use n5s\WpCliMove\WpCli\AliasRepository;
use n5s\WpCliMove\WpCli\WpCliExecutor;
use RuntimeException;
use WP_CLI;
use WP_CLI\Utils;
use function cli\menu;

class MoveCommand {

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

		$contents = self::get_contents( $assoc_args );

		$reporter = new LegacyReporter();
		$executor = new WpCliExecutor();
		if ( $dry_run ) {
			$executor = new DryRunExecutor( $executor );
		}
		$executor = new ReportingExecutor( $executor, $reporter );

		try {
			$aliases = AliasRepository::from_runner( WP_CLI::get_runner() );

			// The source is resolved first, as it always was.
			if ( Direction::Pull === $direction ) {
				$remote = $this->get_installation( $aliases, $executor, $reporter, $alias );
				$local  = new Installation( $aliases->local(), $executor );
			} else {
				$local  = new Installation( $aliases->local(), $executor );
				$remote = $this->get_installation( $aliases, $executor, $reporter, $alias );
			}

			$transfer = new Transfer( $direction, $local, $remote );
			$database = in_array( Content::Database, $contents, true );
			$uploads  = in_array( Content::Uploads, $contents, true );

			// A destination where WordPress is not installed yet cannot tell
			// where its uploads go: they follow the database in that case.
			$uploads_first = $uploads && ( ! $database || null !== self::get_upload_path( $transfer->destination() ) );

			if ( $uploads_first ) {
				$this->sync_uploads( $transfer, $reporter, $dry_run );
			}

			if ( $database ) {
				( new DatabaseSync( $reporter, self::get_config_url(), ! $disable_compress ) )->run( $transfer );
			}

			if ( $uploads && ! $uploads_first ) {
				$this->sync_uploads( $transfer, $reporter, $dry_run );
			}
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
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
	 * Rsync uploads between two aliases
	 *
	 * @param Transfer $transfer
	 * @param Reporter $reporter
	 * @param bool $dry_run
	 * @return void
	 */
	private function sync_uploads( Transfer $transfer, Reporter $reporter, bool $dry_run = false ): void {
		$from = $transfer->source();
		$to   = $transfer->destination();

		$from_path = self::get_upload_path( $from );
		$to_path   = self::get_upload_path( $to );

		if ( null !== $from_path && null === $to_path && $dry_run ) {
			// The database the destination needs was not actually synced.
			$reporter->note( "Uploads would be synced once the database is in place, the upload path of {$to->stage->name} cannot be read before." );
			return;
		}

		foreach ( [ [ $from, $from_path ], [ $to, $to_path ] ] as [ $installation, $path ] ) {
			if ( null === $path ) {
				throw new RuntimeException( "Could not read the upload path of {$installation->stage->name}, is WordPress installed there?" );
			}
		}

		$reporter->step( Content::Uploads, $transfer );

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
	 * Get what to sync: the contents whose flag is set, all of them when none is
	 *
	 * @param array<string, bool> $args
	 * @return list<Content>
	 */
	private static function get_contents( array $args ): array {
		$contents = array_values( array_filter( Content::cases(), fn( Content $content ): bool => (bool) Utils\get_flag_value( $args, $content->value, false ) ) );

		return [] === $contents ? Content::cases() : $contents;
	}

	/**
	 * Get the install behind the alias
	 *
	 * @param string|null $alias_name Show a menu of the available aliases when null.
	 * @return Installation
	 * @throws InvalidArgumentException When the alias cannot be synced with.
	 */
	private function get_installation( AliasRepository $aliases, Executor $executor, Reporter $reporter, ?string $alias_name = null ): Installation {
		if ( null === $alias_name ) {
			$choices = $this->get_installations( $aliases, $executor, $reporter );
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
	private function get_installations( AliasRepository $aliases, Executor $executor, Reporter $reporter ): array {
		$choices = [];
		foreach ( $aliases->names() as $name ) {
			try {
				$choices[ $name ] = new Installation( $aliases->get( $name ), $executor );
			} catch ( InvalidArgumentException $e ) {
				$reporter->warning( "Alias {$name} skipped: {$e->getMessage()}" );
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
}
