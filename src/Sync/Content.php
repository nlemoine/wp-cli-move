<?php

namespace n5s\WpCliMove\Sync;

/**
 * What a sync can move, backed by its command line flag
 *
 * The order of the cases is the order the contents are synced and named in.
 */
enum Content: string {
	case Database  = 'db';
	case Uploads   = 'uploads';
	case Themes    = 'themes';
	case Plugins   = 'plugins';
	case MuPlugins = 'mu-plugins';
	case Languages = 'languages';

	/**
	 * The contents synced when no content flag is given
	 *
	 * The two contents of 0.x: what `wp move pull` without a flag always did.
	 *
	 * @return list<Content>
	 */
	public static function defaults(): array {
		return [ self::Database, self::Uploads ];
	}

	/**
	 * The name used in sentences and step titles, e.g. `Sync themes from @prod`
	 *
	 * Not `name()`: next to the `name` property every enum case has (`MuPlugins`),
	 * it would read as the same thing.
	 */
	public function label(): string {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- An enum case is an object, the sniff predates enums.
		return match ( $this ) {
			self::Database  => 'database',
			self::Uploads   => 'uploads',
			self::Themes    => 'themes',
			self::Plugins   => 'plugins',
			self::MuPlugins => 'mu-plugins',
			self::Languages => 'languages',
		};
	}

	/**
	 * The PHP expression giving the path of the directory, once WordPress is loaded
	 *
	 * Asked to WordPress rather than derived from the root of the install: a
	 * custom WP_CONTENT_DIR, WP_PLUGIN_DIR or upload path is honored.
	 *
	 * @return string|null Null for the database, which is not a directory.
	 */
	public function path_expression(): ?string {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- An enum case is an object, the sniff predates enums.
		return match ( $this ) {
			self::Database  => null,
			self::Uploads   => "wp_get_upload_dir()['basedir'] ?? ''",
			self::Themes    => 'get_theme_root()',
			self::Plugins   => 'WP_PLUGIN_DIR',
			self::MuPlugins => 'WPMU_PLUGIN_DIR',
			self::Languages => 'WP_LANG_DIR',
		};
	}
}
