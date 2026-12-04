<?php

namespace n5s\WpCliMove\Stage;

/**
 * A WordPress install `wp move` syncs with: the local one or a remote alias
 */
final readonly class Stage {

	public string $path;

	/**
	 * @param string $name The alias name, `@` included (`@prod`, `@local`).
	 * @param string $path
	 * @param Connection $connection
	 * @param string|null $url The `url` setting, not a resolved home URL.
	 * @param bool $current Whether it is the install `wp move` runs in. Not a
	 *                      matter of connection: an alias can be another
	 *                      install on this machine.
	 */
	public function __construct(
		public string $name,
		string $path,
		public Connection $connection,
		public ?string $url = null,
		public bool $current = false,
	) {
		$this->path = rtrim( $path, '/' );
	}

	/**
	 * The name without its `@`
	 */
	public function slug(): string {
		return ltrim( $this->name, '@' );
	}
}
