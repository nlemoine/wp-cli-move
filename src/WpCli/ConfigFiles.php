<?php

namespace n5s\WpCliMove\WpCli;

use Mustangostang\Spyc;
use ReflectionClass;
use WP_CLI\Runner;

/**
 * The WP-CLI configuration files, read again for what WP-CLI drops
 *
 * `Runner::aliases` only keeps the keys of WP-CLI's alias spec: a `move` key
 * inside an alias is accepted, then lost. This reads the files the way
 * `Configurator::merge_yml()` does (2.12 and 3.x), for that key only.
 */
final readonly class ConfigFiles {

	/**
	 * Key WP-CLI reads its own directives from (`_: { inherit: … }`).
	 */
	private const WP_CLI_DIRECTIVE_KEY = '_';

	/**
	 * Root map WP-CLI 3 also reads aliases from, keyed with or without `@`.
	 */
	private const ALIASES_KEY = 'aliases';

	/**
	 * @param list<string> $paths In the order WP-CLI merges them: a later file wins.
	 */
	public function __construct(
		private array $paths,
	) {
	}

	/**
	 * Collect the files the running WP-CLI merged
	 *
	 * Same order as `Runner::init_config()`: the system file (WP-CLI 3 only),
	 * the global file, then the project file.
	 */
	public static function from_runner( Runner $runner ): self {
		$paths = [];
		// The path `init_config()` merged, absent from WP-CLI 2.12, which has
		// no system file. Checked by reflection and read with an explicit
		// `__get()`: static analysis only knows one of the two versions, for
		// which `property_exists()` is always true or the property undefined.
		if ( ( new ReflectionClass( $runner ) )->hasProperty( 'system_config_path' ) ) {
			$paths[] = $runner->__get( 'system_config_path' );
		}
		$paths[] = $runner->get_global_config_path();
		$paths[] = $runner->get_project_config_path();

		// A path is false when there is no such file.
		return new self( array_values( array_filter( $paths, fn( mixed $path ): bool => is_string( $path ) && '' !== $path ) ) );
	}

	/**
	 * Get the value of the `move` key of an alias
	 *
	 * WP-CLI resets an alias each time it is defined: only its last definition
	 * counts, and one without `move` has no settings, whatever the files read
	 * before held.
	 *
	 * @param string $alias_name With or without its `@`.
	 * @return mixed Null when the alias is not defined or has no `move` key.
	 */
	public function get_alias_settings( string $alias_name ): mixed {
		$alias = null;
		foreach ( $this->paths as $path ) {
			$alias = $this->find_alias( $path, ltrim( $alias_name, '@' ), [] ) ?? $alias;
		}

		return $alias[ Settings::ROOT_KEY ] ?? null;
	}

	/**
	 * Find the last definition of an alias in a file and the files it inherits
	 *
	 * Inherited files are read first, so the inheriting file wins. Like WP-CLI
	 * 3, a file already read in the chain is not read again: WP-CLI 2.12 would
	 * recurse until it runs out of memory.
	 *
	 * @param string $path
	 * @param string $name Without its `@`.
	 * @param list<string> $visited Real paths of the files of the chain already read.
	 * @return array<mixed>|null Null when the alias is not defined there.
	 */
	private function find_alias( string $path, string $name, array $visited ): ?array {
		$real_path = realpath( $path );
		if ( false === $real_path || in_array( $real_path, $visited, true ) || ! is_file( $real_path ) || ! is_readable( $real_path ) ) {
			return null;
		}
		$visited[] = $real_path;

		// Given a path that is not a file, Spyc would parse the path itself as YAML.
		$yaml = Spyc::YAMLLoad( $real_path );

		$alias   = null;
		$inherit = $yaml[ self::WP_CLI_DIRECTIVE_KEY ]['inherit'] ?? null;
		if ( is_string( $inherit ) && '' !== $inherit ) {
			$alias = $this->find_alias( self::is_absolute( $inherit ) ? $inherit : dirname( $path ) . '/' . $inherit, $name, $visited );
		}

		// Definitions replace each other in the order of the file, as in `Configurator::merge_yml()`.
		foreach ( $yaml as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			if ( '@' . $name === $key ) {
				$alias = $value;
			} elseif ( self::ALIASES_KEY === $key ) {
				foreach ( $value as $alias_key => $alias_config ) {
					if ( is_array( $alias_config ) && in_array( $alias_key, [ $name, '@' . $name ], true ) ) {
						$alias = $alias_config;
					}
				}
			}
		}

		return $alias;
	}

	/**
	 * Same test as WP-CLI 2.12's `Utils\is_path_absolute()`, deprecated in 3.x
	 */
	private static function is_absolute( string $path ): bool {
		return str_starts_with( $path, '/' ) || ( isset( $path[1] ) && ':' === $path[1] );
	}
}
