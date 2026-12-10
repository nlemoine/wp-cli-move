<?php

namespace n5s\WpCliMove\WpCli;

use InvalidArgumentException;
use n5s\WpCliMove\Hook\Hook;
use n5s\WpCliMove\Hook\Hooks;
use n5s\WpCliMove\Hook\Location;
use n5s\WpCliMove\Hook\Timing;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;
use WP_CLI\Runner;

/**
 * The settings of `wp move`, under the `move` key of wp-cli.yml
 *
 *     move:
 *       backups:
 *         path: ../backups
 *       database:
 *         exclude:
 *           - '*_actionscheduler_logs'
 *       hooks:
 *         pull:
 *           after:
 *             - wp cache flush
 */
final readonly class Settings {

	public const ROOT_KEY = 'move';

	/**
	 * Relative to the project root.
	 */
	public const DEFAULT_BACKUPS_PATH = '.wp-move/backups';

	/**
	 * Key WP-CLI reads its own merge directive from (`_: { merge: true }`).
	 */
	private const WP_CLI_DIRECTIVE_KEY = '_';

	/**
	 * @param string $backups_directory Absolute path of the directory database backups are stored in, without trailing slash.
	 * @param Hooks $hooks
	 * @param list<string> $excluded_tables Names or `wp db tables` patterns of the tables a sync leaves out.
	 * @param int|null $backups_to_keep How many backups of each stage are kept, null for all of them.
	 */
	public function __construct(
		public string $backups_directory,
		public Hooks $hooks = new Hooks(),
		public array $excluded_tables = [],
		public ?int $backups_to_keep = null,
	) {
	}

	/**
	 * Read the settings from the running WP-CLI
	 *
	 * @param Runner $runner
	 * @param string $project_root Path of the install `wp move` runs in.
	 * @throws InvalidArgumentException When a setting is invalid.
	 */
	public static function from_runner( Runner $runner, string $project_root ): self {
		// Root keys WP-CLI does not know land there, on 2.12 and 3.x. A magic
		// property: `??` would call the missing __isset().
		/** @var array<string, mixed> $extra_config */
		$extra_config = $runner->extra_config;

		return self::from_config( $extra_config[ self::ROOT_KEY ] ?? null, $project_root );
	}

	/**
	 * Validate the settings and resolve them against the project root
	 *
	 * Unknown keys are refused: a typo must not silently send database dumps
	 * to the default directory.
	 *
	 * @param mixed $config The value of the `move` key, null when it is not set.
	 * @param string $project_root Path of the install `wp move` runs in.
	 * @param string|null $home_directory What a leading `~` stands for, the home directory of the user when null.
	 * @throws InvalidArgumentException When a setting is invalid.
	 */
	public static function from_config( mixed $config, string $project_root, ?string $home_directory = null ): self {
		$project_root = rtrim( $project_root, '/' );

		$settings = self::get_map( $config, self::ROOT_KEY, [ 'backups', 'database', 'hooks' ] );

		return new self(
			self::get_backups_directory( $settings['backups'] ?? null, $project_root, $home_directory ),
			self::get_hooks( $settings['hooks'] ?? null, self::ROOT_KEY . '.hooks' ),
			self::get_excluded_tables( $settings['database'] ?? null ),
			self::get_backups_to_keep( $settings['backups'] ?? null )
		);
	}

	/**
	 * Validate the settings of one stage
	 *
	 * They live in a `move` key inside the alias:
	 *
	 *     '@production':
	 *       ssh: deploy@example.com/var/www/html
	 *       move:
	 *         forbid:
	 *           push: [db, uploads]
	 *         hooks:
	 *           pull:
	 *             after:
	 *               - wp option update blog_public 0
	 *
	 * @param mixed $config The value of the `move` key of the alias, null when it is not set.
	 * @param string $stage_name E.g. `@staging`, the start of the names of its settings in messages.
	 * @throws InvalidArgumentException When a setting is invalid.
	 */
	public static function get_stage_settings( mixed $config, string $stage_name ): StageSettings {
		$name     = $stage_name . '.' . self::ROOT_KEY;
		$settings = self::get_map( $config, $name, [ 'hooks', 'forbid' ] );
		$forbid   = self::get_map( $settings['forbid'] ?? null, "{$name}.forbid", [ 'pull', 'push' ] );

		return new StageSettings(
			self::get_hooks( $settings['hooks'] ?? null, "{$name}.hooks" ),
			self::get_forbidden_contents( $forbid['pull'] ?? null, "{$name}.forbid.pull" ),
			self::get_forbidden_contents( $forbid['push'] ?? null, "{$name}.forbid.push" )
		);
	}

	/**
	 * The contents a stage forbids in one direction
	 *
	 * `true` forbids every content, a list the contents named after their
	 * flag. Wordmove's name, not its map of booleans per content.
	 *
	 * @param mixed $config The value of `forbid.pull` or `forbid.push`.
	 * @param string $name
	 * @return list<Content> In the order of the cases.
	 * @throws InvalidArgumentException
	 */
	private static function get_forbidden_contents( mixed $config, string $name ): array {
		// A YAML boolean only: `push: "false"` would be true for PHP.
		if ( null === $config || false === $config ) {
			return [];
		}
		if ( true === $config ) {
			return Content::cases();
		}

		$reason = sprintf( 'it must be true, false or a list of %s', implode( ', ', array_map( fn( Content $content ): string => $content->value, Content::cases() ) ) );
		if ( ! is_array( $config ) || ! array_is_list( $config ) ) {
			throw new InvalidArgumentException( self::invalid( $name, $reason ) );
		}

		$forbidden = [];
		foreach ( $config as $value ) {
			$content = is_string( $value ) ? Content::tryFrom( $value ) : null;
			if ( null === $content ) {
				throw new InvalidArgumentException( self::invalid( $name, $reason ) );
			}
			$forbidden[] = $content;
		}

		return array_values( array_filter( Content::cases(), fn( Content $content ): bool => in_array( $content, $forbidden, true ) ) );
	}

	/**
	 * @param mixed $config The value of `move.database`.
	 * @return list<string>
	 * @throws InvalidArgumentException
	 */
	private static function get_excluded_tables( mixed $config ): array {
		$name     = self::ROOT_KEY . '.database';
		$database = self::get_map( $config, $name, [ 'exclude' ] );

		$tables = [];
		foreach ( self::get_list( $database['exclude'] ?? null, "{$name}.exclude" ) as $index => $table ) {
			// `wp db export --exclude_tables` takes a comma-separated list, and
			// `wp db tables` would read a leading `-` as an option.
			if ( ! is_string( $table ) || '' === trim( $table ) || str_contains( $table, ',' ) || str_starts_with( trim( $table ), '-' ) ) {
				throw new InvalidArgumentException( self::invalid( "{$name}.exclude.{$index}", 'it must be a table name or a pattern, without comma nor leading dash' ) );
			}

			$tables[] = trim( $table );
		}

		return $tables;
	}

	/**
	 * @param mixed $config The value of `move.backups`.
	 * @param string $project_root Without trailing slash.
	 * @param string|null $home_directory What a leading `~` stands for, the home directory of the user when null.
	 * @throws InvalidArgumentException
	 */
	private static function get_backups_directory( mixed $config, string $project_root, ?string $home_directory ): string {
		$backups = self::get_map( $config, self::ROOT_KEY . '.backups', [ 'path', 'keep' ] );

		if ( ! array_key_exists( 'path', $backups ) ) {
			return $project_root . '/' . self::DEFAULT_BACKUPS_PATH;
		}

		$path = $backups['path'];
		if ( ! is_string( $path ) || '' === $path ) {
			throw new InvalidArgumentException( self::invalid( self::ROOT_KEY . '.backups.path', 'it must be a non-empty string' ) );
		}

		// No shell expands it: `~/backups` would be a `~` directory of the project.
		if ( '~' === $path || str_starts_with( $path, '~/' ) ) {
			$home = rtrim( $home_directory ?? self::get_home_directory(), '/' );
			if ( '' === $home ) {
				throw new InvalidArgumentException( self::invalid( self::ROOT_KEY . '.backups.path', 'the home directory `~` stands for is not known' ) );
			}

			$path = $home . substr( $path, 1 );
		} elseif ( ! str_starts_with( $path, '/' ) ) {
			$path = $project_root . '/' . $path;
		}

		// `/` alone stays itself.
		$directory = rtrim( $path, '/' );

		return '' === $directory ? '/' : $directory;
	}

	/**
	 * @param mixed $config The value of `move.backups`, already checked by get_backups_directory().
	 * @throws InvalidArgumentException
	 */
	private static function get_backups_to_keep( mixed $config ): ?int {
		$keep = is_array( $config ) ? ( $config['keep'] ?? null ) : null;
		if ( null === $keep ) {
			return null;
		}

		// Not 0: the backup just taken would go too.
		if ( ! is_int( $keep ) || $keep < 1 ) {
			throw new InvalidArgumentException( self::invalid( self::ROOT_KEY . '.backups.keep', 'it must be a whole number, 1 or more' ) );
		}

		return $keep;
	}

	/**
	 * The home directory of the user, as WP-CLI reads it
	 *
	 * What `Utils\get_home_dir()` returns on 2.12 and `Path::get_home_dir()`
	 * on 3.x, where the first one is deprecated and the second one missing
	 * from 2.12.
	 */
	private static function get_home_directory(): string {
		$home = getenv( 'HOME' );
		if ( ! $home ) {
			// Windows may not define HOME.
			$home = getenv( 'HOMEDRIVE' ) . getenv( 'HOMEPATH' );
		}

		return rtrim( $home, '/\\' );
	}

	/**
	 * Read the hooks of both directions
	 *
	 * The map form of a hook uses the keys of Wordmove (`command`, `where`,
	 * `raise`), so the hooks of a movefile.yml can be pasted.
	 *
	 * @param mixed $config The value of `move.hooks`.
	 * @param string $name Dotted path of the setting, e.g. `move.hooks` or `@staging.move.hooks`.
	 * @throws InvalidArgumentException
	 */
	private static function get_hooks( mixed $config, string $name ): Hooks {
		$directions = self::get_map( $config, $name, array_map( fn( Direction $direction ): string => $direction->value, Direction::cases() ) );
		$timings    = array_map( fn( Timing $timing ): string => $timing->value, Timing::cases() );

		$hooks = [];
		foreach ( Direction::cases() as $direction ) {
			$direction_name = "{$name}.{$direction->value}";
			$by_timing      = self::get_map( $directions[ $direction->value ] ?? null, $direction_name, $timings );

			foreach ( Timing::cases() as $timing ) {
				$timing_name = "{$direction_name}.{$timing->value}";
				foreach ( self::get_list( $by_timing[ $timing->value ] ?? null, $timing_name ) as $index => $entry ) {
					$hooks[ $direction->value ][ $timing->value ][] = self::get_hook( $entry, "{$timing_name}.{$index}" );
				}
			}
		}

		return new Hooks( $hooks );
	}

	/**
	 * Read one hook: a command line, or a map
	 *
	 * @param mixed $config
	 * @param string $name Dotted path of the hook, e.g. `move.hooks.pull.after.0`.
	 * @throws InvalidArgumentException
	 */
	private static function get_hook( mixed $config, string $name ): Hook {
		if ( is_string( $config ) ) {
			if ( '' === trim( $config ) ) {
				throw new InvalidArgumentException( self::invalid( $name, 'it must be a non-empty string or a map' ) );
			}

			return new Hook( $config );
		}

		if ( ! is_array( $config ) || ( [] !== $config && array_is_list( $config ) ) ) {
			throw new InvalidArgumentException( self::invalid( $name, 'it must be a non-empty string or a map' ) );
		}

		$hook = self::get_map( $config, $name, [ 'command', 'where', 'raise' ] );

		if ( ! array_key_exists( 'command', $hook ) ) {
			throw new InvalidArgumentException( sprintf( 'Missing setting %s.command in wp-cli.yml.', $name ) );
		}

		$command = $hook['command'];
		if ( ! is_string( $command ) || '' === trim( $command ) ) {
			throw new InvalidArgumentException( self::invalid( "{$name}.command", 'it must be a non-empty string' ) );
		}

		$location = Location::Local;
		if ( array_key_exists( 'where', $hook ) ) {
			$location = is_string( $hook['where'] ) ? Location::tryFrom( $hook['where'] ) : null;
			if ( null === $location ) {
				throw new InvalidArgumentException( self::invalid( "{$name}.where", 'it must be local or remote' ) );
			}
		}

		// A YAML boolean only: `raise: "false"` would be true for PHP.
		$raise = array_key_exists( 'raise', $hook ) ? $hook['raise'] : true;
		if ( ! is_bool( $raise ) ) {
			throw new InvalidArgumentException( self::invalid( "{$name}.raise", 'it must be true or false' ) );
		}

		return new Hook( $command, $location, $raise );
	}

	/**
	 * Check that a setting is a map holding known keys only
	 *
	 * @param mixed $value Null when the setting is not set.
	 * @param string $name Dotted path of the setting, e.g. `move.backups`.
	 * @param list<string> $keys The keys it may hold, WP-CLI's directive aside.
	 * @return array<mixed>
	 * @throws InvalidArgumentException
	 */
	private static function get_map( mixed $value, string $name, array $keys ): array {
		if ( null === $value ) {
			return [];
		}

		// An empty YAML map and an empty list are the same PHP array.
		if ( ! is_array( $value ) || ( [] !== $value && array_is_list( $value ) ) ) {
			throw new InvalidArgumentException( self::invalid( $name, 'it must be a map' ) );
		}

		foreach ( array_keys( $value ) as $key ) {
			if ( self::WP_CLI_DIRECTIVE_KEY !== $key && ! in_array( $key, $keys, true ) ) {
				throw new InvalidArgumentException( sprintf( 'Unknown setting %s.%s in wp-cli.yml.', $name, $key ) );
			}
		}

		return $value;
	}

	/**
	 * Check that a setting is a list
	 *
	 * @param mixed $value Null when the setting is not set, or left empty.
	 * @param string $name Dotted path of the setting, e.g. `move.hooks.pull.after`.
	 * @return list<mixed>
	 * @throws InvalidArgumentException
	 */
	private static function get_list( mixed $value, string $name ): array {
		if ( null === $value ) {
			return [];
		}

		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new InvalidArgumentException( self::invalid( $name, 'it must be a list' ) );
		}

		return $value;
	}

	private static function invalid( string $name, string $reason ): string {
		return sprintf( 'Invalid setting %s in wp-cli.yml: %s.', $name, $reason );
	}
}
