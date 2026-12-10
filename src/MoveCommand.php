<?php

namespace n5s\WpCliMove;

use cli\Shell;
use InvalidArgumentException;
use n5s\WpCliMove\Database\Backup;
use n5s\WpCliMove\Database\BackupReason;
use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Hook\HookRunner;
use n5s\WpCliMove\Hook\Hooks;
use n5s\WpCliMove\Hook\Timing;
use n5s\WpCliMove\Output\ConsoleReporter;
use n5s\WpCliMove\Output\FileSize;
use n5s\WpCliMove\Output\Messages;
use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Output\StatusLine;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ReportingExecutor;
use n5s\WpCliMove\Restore\DatabaseRestore;
use n5s\WpCliMove\Restore\RestoreSource;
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
use n5s\WpCliMove\WpCli\ConfigFiles;
use n5s\WpCliMove\WpCli\Settings;
use n5s\WpCliMove\WpCli\StageSettings;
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
	 * [--themes]
	 * : Pull only the themes.
	 *
	 * [--plugins]
	 * : Pull only the plugins.
	 *
	 * [--mu-plugins]
	 * : Pull only the must-use plugins.
	 *
	 * [--languages]
	 * : Pull only the languages.
	 *
	 * [--all]
	 * : Pull the database and every content directory.
	 *
	 * [--[no-]compress]
	 * : Compress the database dumps (default). `--no-compress` writes backups as `.sql`.
	 *
	 * [--dry-run]
	 * : Print the command sequence without making any changes.
	 *
	 * [--verbose]
	 * : Print the commands being run and their output.
	 *
	 * [--skip-hooks]
	 * : Do not run the hooks declared in wp-cli.yml.
	 *
	 * ## EXAMPLES
	 *
	 *     wp move pull staging
	 *     wp move pull staging --plugins --themes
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
	 * [--themes]
	 * : Push only the themes.
	 *
	 * [--plugins]
	 * : Push only the plugins.
	 *
	 * [--mu-plugins]
	 * : Push only the must-use plugins.
	 *
	 * [--languages]
	 * : Push only the languages.
	 *
	 * [--all]
	 * : Push the database and every content directory.
	 *
	 * [--[no-]compress]
	 * : Compress the database dumps (default). `--no-compress` writes backups as `.sql`.
	 *
	 * [--dry-run]
	 * : Print the command sequence without making any changes.
	 *
	 * [--verbose]
	 * : Print the commands being run and their output.
	 *
	 * [--skip-hooks]
	 * : Do not run the hooks declared in wp-cli.yml.
	 *
	 * [--yes]
	 * : Answer yes to the confirmation message.
	 *
	 * ## EXAMPLES
	 *
	 *     wp move push staging
	 *     wp move push staging --all --dry-run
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
	 * Restore a database backup into the stage it was taken from
	 *
	 * A backup holds the URLs of its own stage: nothing is replaced. The
	 * current database of the stage is backed up first.
	 *
	 * ## OPTIONS
	 *
	 * [<alias>]
	 * : Only list the backups of this stage. With --file, the stage to restore
	 * a file whose name does not tell it.
	 *
	 * [--file=<file>]
	 * : The .sql or .sql.gz file to restore: a path, or the name of a file of
	 * the backups directory. A menu of the backups is shown without it.
	 *
	 * [--dry-run]
	 * : Print the command sequence without making any changes.
	 *
	 * [--verbose]
	 * : Print the commands being run and their output.
	 *
	 * [--yes]
	 * : Answer yes to the confirmation message.
	 *
	 * ## EXAMPLES
	 *
	 *     wp move restore
	 *     wp move restore staging
	 *     wp move restore --file=2026-12-03_11-41-48_staging_before-push.sql.gz
	 *     wp move restore staging --file=staging.sql
	 *
	 * @when after_wp_config_load
	 *
	 * @param array<string> $args
	 * @param array<string, bool|string> $assoc_args
	 */
	public function restore( array $args, array $assoc_args ): void {
		$dry_run  = (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$verbose  = (bool) Utils\get_flag_value( $assoc_args, 'verbose', false );
		$file     = Utils\get_flag_value( $assoc_args, 'file' );
		$reporter = self::get_reporter( $verbose, $dry_run );
		$executor = self::get_executor( $reporter, $dry_run );

		try {
			$aliases  = AliasRepository::from_runner( WP_CLI::get_runner() );
			$settings = Settings::from_runner( WP_CLI::get_runner(), $aliases->local()->path );
			$local    = new Installation( $aliases->local(), $executor );
			$backups  = new BackupStore( $local, $settings->backups_directory, $settings->backups_to_keep );

			$stage_name = null;
			if ( isset( $args[0] ) ) {
				if ( '' === $args[0] ) {
					throw new InvalidArgumentException( 'Please provide an alias' );
				}
				$stage_name = '@' . ltrim( $args[0], '@' );
			}

			if ( null === $file ) {
				$source = RestoreSource::from_backup( $this->choose_backup( $backups, $stage_name, $settings->backups_directory ) );
			} elseif ( is_string( $file ) && '' !== $file ) {
				$source = RestoreSource::from_file( $file, $stage_name, $settings->backups_directory );
			} else {
				throw new InvalidArgumentException( 'Please provide a file' );
			}

			$installation = AliasRepository::LOCAL === $source->stage ? $local : new Installation( $aliases->get( $source->stage ), $executor );
			$stage        = $installation->stage;
			$file_name    = basename( $source->dump->path );
			if ( ! $stage->current ) {
				self::assert_not_protected(
					$stage,
					Settings::get_stage_settings( ConfigFiles::from_runner( WP_CLI::get_runner() )->get_alias_settings( $stage->name ), $stage->name ),
					'restore'
				);
			}

			// Restoring another stage, often a production, asks first. The
			// current install is backed up first, like on a pull.
			$ask_confirmation = ! $stage->current && ! $dry_run && ! Utils\get_flag_value( $assoc_args, 'yes', false );

			// Nothing is written before the answer.
			$reporter->print_introduction(
				Messages::restore_introduction( $stage, $file_name ),
				[ $stage, $local->stage ],
				$ask_confirmation ? Messages::restore_confirmation( $stage ) : null
			);
			( new DatabaseRestore( $reporter, $local, $backups ) )->run( $installation, $source->dump );
			$reporter->print_success( Messages::restore_summary( $stage, $file_name ) );
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			WP_CLI::error( $reporter->error_message( $e ) );
		}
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
		$compress   = (bool) Utils\get_flag_value( $assoc_args, 'compress', true );
		$dry_run    = (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$verbose    = (bool) Utils\get_flag_value( $assoc_args, 'verbose', false );
		$skip_hooks = (bool) Utils\get_flag_value( $assoc_args, 'skip-hooks', false );
		// A push overwrites another stage, often a production: it asks first.
		$ask_confirmation = Direction::Push === $direction && ! $dry_run && ! Utils\get_flag_value( $assoc_args, 'yes', false );

		$contents = self::get_contents( $assoc_args );

		$reporter = self::get_reporter( $verbose, $dry_run );
		$executor = self::get_executor( $reporter, $dry_run );
		$synced   = false;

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

			// Validated even with --skip-hooks: a broken configuration must not
			// depend on a flag.
			$stage_settings = Settings::get_stage_settings(
				ConfigFiles::from_runner( WP_CLI::get_runner() )->get_alias_settings( $remote->stage->name ),
				$remote->stage->name
			);
			if ( Direction::Push === $direction ) {
				self::assert_not_protected( $remote->stage, $stage_settings, 'push' );
			}
			$hooks = new HookRunner( $reporter, $skip_hooks ? new Hooks() : $settings->hooks->merge( $stage_settings->hooks ) );

			$transfer = new Transfer( $direction, $local, $remote );
			$database = in_array( Content::Database, $contents, true )
				? new DatabaseSync( $reporter, new BackupStore( $local, $settings->backups_directory, $settings->backups_to_keep ), self::get_config_url(), $compress, $settings->excluded_tables )
				: null;
			$rsync    = new Rsync();
			$plan     = new SyncPlan(
				$database,
				...array_map(
					fn( Content $content ): DirectorySync => new DirectorySync( $content, $reporter, $rsync, $dry_run ),
					array_values( array_filter( $contents, fn( Content $content ): bool => Content::Database !== $content ) )
				)
			);

			// Nothing is written before the answer.
			$reporter->print_introduction(
				Messages::sync_introduction( $transfer, $contents ),
				[ $local->stage, $remote->stage ],
				$ask_confirmation ? Messages::sync_confirmation( $transfer, $contents ) : null
			);
			$hooks->run( Timing::Before, $transfer );
			$plan->run( $transfer );
			$synced = true;
			$hooks->run( Timing::After, $transfer );
			$reporter->print_success( Messages::sync_summary( $transfer, $contents ) );
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			$message = $reporter->error_message( $e );
			// Only an after hook fails once synced: what was synced stays.
			if ( $synced && isset( $transfer ) ) {
				$message .= "\n" . Messages::failed_hook_summary( $transfer, $contents );
			}

			WP_CLI::error( $message );
		}
	}

	/**
	 * Refuse to write to a stage its alias protects
	 *
	 * Even in a dry run: it lists what cannot run.
	 *
	 * @param Stage $stage
	 * @param StageSettings $settings
	 * @param string $command E.g. `push`.
	 * @throws InvalidArgumentException
	 */
	private static function assert_not_protected( Stage $stage, StageSettings $settings, string $command ): void {
		if ( $settings->is_protected ) {
			throw new InvalidArgumentException( sprintf( '%1$s is protected, `wp move %2$s` does not write to it. Remove `protected: true` from the `move` settings of the alias %1$s to allow it.', $stage->name, $command ) );
		}
	}

	/**
	 * Get what tells the user how the command goes
	 *
	 * The running step is shown live only on a terminal that can rewrite a
	 * line, and only when something runs: a dry run runs no long command.
	 */
	private static function get_reporter( bool $verbose, bool $dry_run ): ConsoleReporter {
		$live = ! $dry_run
			&& ! WP_CLI::get_config( 'quiet' )
			&& 'dumb' !== getenv( 'TERM' )
			&& stream_isatty( STDOUT );

		// `--debug` or `--debug=<group>`: WP-CLI decides whether the group is shown.
		return new ConsoleReporter( $verbose, $dry_run, null, $live ? new StatusLine( Shell::columns() ) : null, debug: (bool) WP_CLI::get_config( 'debug' ) );
	}

	/**
	 * Get the executor of every command: reported, and only described in a dry run
	 *
	 * The reporter follows every command while it runs.
	 */
	private static function get_executor( ConsoleReporter $reporter, bool $dry_run ): Executor {
		$executor = new WpCliExecutor( listener: $reporter );
		if ( $dry_run ) {
			$executor = new DryRunExecutor( $executor );
		}

		return new ReportingExecutor( $executor, $reporter );
	}

	/**
	 * Let the user choose a backup of the backups directory
	 *
	 * @param BackupStore $backups
	 * @param string|null $stage_name Only the backups of this stage, e.g. `@prod`.
	 * @param string $backups_directory
	 * @throws RuntimeException When there is no backup to choose.
	 */
	private function choose_backup( BackupStore $backups, ?string $stage_name, string $backups_directory ): Backup {
		$choices = $backups->get_backups( $stage_name );
		if ( [] === $choices ) {
			throw new RuntimeException(
				null !== $stage_name
					? sprintf( 'No backup of %s found in %s.', $stage_name, $backups_directory )
					: sprintf( 'No backup found in %s.', $backups_directory )
			);
		}

		// Keyed by path, which the menu returns.
		$paths = array_map( fn( Backup $backup ): string => $backup->dump->path, $choices );
		$path  = menu(
			items: array_combine( $paths, self::get_backup_menu_labels( $choices ) ),
			title: 'Select a backup to restore',
		);

		return array_combine( $paths, $choices )[ $path ];
	}

	/**
	 * Get the menu labels of backups, in columns
	 *
	 * E.g. `2026-12-03 11:41:48 UTC  @local  before a pull from @prod  4.2 MB`.
	 *
	 * @param list<Backup> $backups
	 * @return list<string>
	 */
	private static function get_backup_menu_labels( array $backups ): array {
		$rows = array_map(
			fn( Backup $backup ): array => [
				$backup->date->format( 'Y-m-d H:i:s' ) . ' UTC',
				$backup->stage,
				match ( $backup->reason ) {
					BackupReason::Pull    => 'before a pull from ' . ( $backup->source ?? 'another stage' ),
					BackupReason::Push    => 'before a push',
					BackupReason::Restore => 'before a restore',
					null                  => '',
				},
				// Backups are stored on the machine `wp move` runs on: the file can be read directly.
				FileSize::format( (int) filesize( $backup->dump->path ) ),
			],
			$backups
		);

		$widths = [];
		foreach ( $rows as $row ) {
			foreach ( $row as $column => $cell ) {
				$widths[ $column ] = max( $widths[ $column ] ?? 0, strlen( $cell ) );
			}
		}

		return array_map(
			fn( array $row ): string => rtrim(
				implode(
					'  ',
					array_map( fn( string $cell, int $width ): string => str_pad( $cell, $width ), $row, $widths )
				)
			),
			$rows
		);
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
	 * Get what to sync, in the order of the cases
	 *
	 * Every content with --all, else the contents whose flag is set, else
	 * the database and uploads.
	 *
	 * @param array<string, bool> $args
	 * @return list<Content>
	 */
	private static function get_contents( array $args ): array {
		if ( Utils\get_flag_value( $args, 'all', false ) ) {
			return Content::cases();
		}

		$contents = array_values( array_filter( Content::cases(), fn( Content $content ): bool => (bool) Utils\get_flag_value( $args, $content->value, false ) ) );

		return [] === $contents ? Content::defaults() : $contents;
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
		// Only the color tokens are colorized: in a name or a path, colorize()
		// would take `%r` or `%y` for one.
		return WP_CLI::colorize( '%R' ) . $stage->name . WP_CLI::colorize( '%N' ) . ' - ' . WP_CLI::colorize( '%y' ) . "({$detail})" . WP_CLI::colorize( '%n' );
	}
}
