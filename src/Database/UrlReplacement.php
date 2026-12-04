<?php

namespace n5s\WpCliMove\Database;

/**
 * One search-replace operation
 */
final readonly class UrlReplacement {

	/**
	 * @param string $search
	 * @param string $replace
	 * @param string|null $url Site to bootstrap (multisite), null on a single site.
	 * @param list<string> $tables Restrict the replacement to these tables.
	 */
	public function __construct(
		public string $search,
		public string $replace,
		public ?string $url = null,
		public array $tables = [],
	) {
	}
}
