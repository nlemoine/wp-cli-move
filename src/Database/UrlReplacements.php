<?php

namespace n5s\WpCliMove\Database;

use WP_CLI\Utils;

/**
 * The search-replace operations that move a database from one home URL to another
 */
final class UrlReplacements {

	/**
	 * @param list<UrlReplacement> $operations To run in this order.
	 * @param list<string> $skipped Site URLs on a custom mapped domain, left as they are.
	 */
	private function __construct(
		public readonly array $operations,
		public readonly array $skipped,
	) {
	}

	/**
	 * On a multisite, every operation bootstraps the main site with its source
	 * URL: it still resolves until the last operation replaces the bare
	 * domains in wp_blogs/wp_site, and its prefix is the base one, so
	 * `--all-tables-with-prefix` covers the tables of every site.
	 *
	 * @param string $from_url
	 * @param string $to_url
	 * @param list<string>|null $site_urls Source site URLs, null when not a multisite.
	 * @param callable(): string $base_prefix Only called when bare domains are replaced.
	 */
	public static function between( string $from_url, string $to_url, ?array $site_urls, callable $base_prefix ): self {
		$main_url   = null !== $site_urls ? $from_url : null;
		$operations = [ new UrlReplacement( $from_url, $to_url, $main_url ) ];

		if ( null === $site_urls ) {
			return new self( $operations, [] );
		}

		$from_host = Utils\parse_url( $from_url, PHP_URL_HOST );
		$to_host   = Utils\parse_url( $to_url, PHP_URL_HOST );

		if ( ! is_string( $from_host ) || ! is_string( $to_host ) ) {
			return new self( $operations, [] );
		}

		// Subdomain site URLs do not contain the main site URL, they each need
		// their own replacements (en.example.org => en.example.test).
		$skipped = [];
		foreach ( $site_urls as $site_url ) {
			$site_host = Utils\parse_url( $site_url, PHP_URL_HOST );
			if ( ! is_string( $site_host ) || $site_host === $from_host ) {
				continue;
			}

			if ( ! str_ends_with( $site_host, '.' . $from_host ) ) {
				$skipped[] = $site_url;
				continue;
			}

			// A destination on the same domain only changes the scheme, the port
			// or the path of the home URL: a site on another port than the home
			// URL has its own setup, it is left alone.
			if ( $from_host === $to_host && Utils\parse_url( $site_url, PHP_URL_PORT ) !== Utils\parse_url( $from_url, PHP_URL_PORT ) ) {
				continue;
			}

			$mapped_url = self::map_site_url( $site_url, $site_host, $from_host, $to_url );
			if ( null === $mapped_url ) {
				continue;
			}

			foreach ( self::both_schemes( $site_url, $mapped_url ) as $search ) {
				if ( $search !== $mapped_url ) {
					$operations[] = new UrlReplacement( $search, $mapped_url, $main_url );
				}
			}
		}

		if ( $from_host === $to_host ) {
			return new self( $operations, $skipped );
		}

		// wp_site/wp_blogs store bare domains. Restrict the bare domain
		// replacement to these two tables, so email addresses or domain mentions
		// in content are left untouched. Last: the main site would not resolve
		// with its source URL anymore.
		$prefix       = $base_prefix();
		$operations[] = new UrlReplacement( $from_host, $to_host, $main_url, [ "{$prefix}blogs", "{$prefix}site" ] );

		return new self( $operations, $skipped );
	}

	/**
	 * Get a site URL with each scheme
	 *
	 * The scheme of a subdomain site says nothing about the links in the
	 * content: WordPress creates these sites with an http home URL, even on an
	 * https network.
	 *
	 * The scheme of the destination comes first. A destination URL can start
	 * with the URL searched (https://en.example.org => https://en.example.org:8443):
	 * replaced last, it would match what the other replacement just wrote.
	 *
	 * @see https://github.com/WordPress/wordpress-develop/blob/6.9/src/wp-includes/ms-site.php `$home_scheme` in wp_initialize_site()
	 *
	 * @param string $site_url
	 * @param string $mapped_url The destination URL of the site.
	 * @return list<string>
	 */
	private static function both_schemes( string $site_url, string $mapped_url ): array {
		$without_scheme = (string) preg_replace( '#^https?://#i', '', rtrim( $site_url, '/' ) );
		$schemes        = str_starts_with( $mapped_url, 'https://' ) ? [ 'https', 'http' ] : [ 'http', 'https' ];

		return array_map( fn( string $scheme ): string => "{$scheme}://{$without_scheme}", $schemes );
	}

	/**
	 * Map a subdomain site URL to its destination equivalent, swapping the network domain
	 *
	 * @param string $site_url
	 * @param string $site_host A subdomain of `$from_host`.
	 * @param string $from_host
	 * @param string $to_url
	 * @return string|null Null when the destination URL has no scheme or host.
	 */
	private static function map_site_url( string $site_url, string $site_host, string $from_host, string $to_url ): ?string {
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
}
