<?php

namespace n5s\WpCliMove\WpCli;

use InvalidArgumentException;
use WP_CLI\Runner;

/**
 * The settings of `wp move`, under the `move` key of wp-cli.yml
 *
 *     move:
 *       backups:
 *         path: ../backups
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
	 */
	public function __construct(
		public string $backups_directory,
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
	 * @throws InvalidArgumentException When a setting is invalid.
	 */
	public static function from_config( mixed $config, string $project_root ): self {
		$project_root = rtrim( $project_root, '/' );

		$settings = self::get_map( $config, self::ROOT_KEY, [ 'backups' ] );
		$backups  = self::get_map( $settings['backups'] ?? null, self::ROOT_KEY . '.backups', [ 'path' ] );

		if ( ! array_key_exists( 'path', $backups ) ) {
			return new self( $project_root . '/' . self::DEFAULT_BACKUPS_PATH );
		}

		$path = $backups['path'];
		if ( ! is_string( $path ) || '' === $path ) {
			throw new InvalidArgumentException( self::invalid( self::ROOT_KEY . '.backups.path', 'it must be a non-empty string' ) );
		}

		if ( ! str_starts_with( $path, '/' ) ) {
			$path = $project_root . '/' . $path;
		}

		// `/` alone stays itself.
		$directory = rtrim( $path, '/' );

		return new self( '' === $directory ? '/' : $directory );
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

	private static function invalid( string $name, string $reason ): string {
		return sprintf( 'Invalid setting %s in wp-cli.yml: %s.', $name, $reason );
	}
}
