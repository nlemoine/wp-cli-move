<?php

namespace n5s\WpCliMove;

use InvalidArgumentException;
use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Output\ConsoleReporter;
use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ReportingExecutor;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\DatabaseSync;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\DirectorySync;
use n5s\WpCliMove\Sync\Rsync;
use n5s\WpCliMove\Sync\SyncPlan;
use n5s\WpCliMove\Sync\Transfer;
use n5s\WpCliMove\WpCli\AliasRepository;
use n5s\WpCliMove\WpCli\Settings;
use n5s\WpCliMove\WpCli\WpCliExecutor;
use RuntimeException;
use WP_CLI;
use WP_CLI\Utils;
use function cli\menu;

final class MoveCommand {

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
	 * [--verbose]
	 * : Print the commands being run.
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
	 * [--verbose]
	 * : Print the commands being run.
	 *
	 * [--yes]
	 * : Answer yes to the confirmation message.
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
		$verbose          = (bool) Utils\get_flag_value( $assoc_args, 'verbose', false );
		// A push overwrites another stage, often a production: it asks first.
		$ask_confirmation = Direction::Push === $direction && ! $dry_run && ! Utils\get_flag_value( $assoc_args, 'yes', false );

		$contents = self::get_contents( $assoc_args );

		$reporter = new ConsoleReporter( $verbose, $dry_run );
		$executor = new WpCliExecutor();
		if ( $dry_run ) {
			$executor = new DryRunExecutor( $executor );
		}
		$executor = new ReportingExecutor( $executor, $reporter );

		try {
			$aliases  = AliasRepository::from_runner( WP_CLI::get_runner() );
			$settings = Settings::from_runner( WP_CLI::get_runner(), $aliases->local()->path );

			// The source is resolved first, as it always was.
			if ( Direction::Pull === $direction ) {
				$remote = $this->get_installation( $aliases, $executor, $reporter, $alias );
				$local  = new Installation( $aliases->local(), $executor );
			} else {
				$local  = new Installation( $aliases->local(), $executor );
				$remote = $this->get_installation( $aliases, $executor, $reporter, $alias );
			}

			$transfer = new Transfer( $direction, $local, $remote );
			$database = in_array( Content::Database, $contents, true )
				? new DatabaseSync( $reporter, new BackupStore( $local, $settings->backups_directory ), self::get_config_url(), ! $disable_compress )
				: null;
			$rsync    = new Rsync();
			$plan     = new SyncPlan(
				$database,
				...( in_array( Content::Uploads, $contents, true ) ? [ new DirectorySync( $reporter, $rsync, $dry_run ) ] : [] )
			);

			// Nothing is written before the answer.
			$reporter->print_introduction( $transfer, $contents, $ask_confirmation );
			$plan->run( $transfer );
			$reporter->print_success();
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			WP_CLI::error( $reporter->error_message( $e ) );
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
		return WP_CLI::colorize( "%R{$stage->name}%N - %y({$detail})%n" );
	}
}
