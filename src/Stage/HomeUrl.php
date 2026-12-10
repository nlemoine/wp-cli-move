<?php

namespace n5s\WpCliMove\Stage;

use WP_CLI\Utils;

/**
 * A home URL as the search-replace needs it
 */
final class HomeUrl {

	/**
	 * Normalize a home URL read from a setting, a constant or the database
	 *
	 * WordPress tolerates a trailing slash, but `https://example.org/` replaced
	 * by `https://example.test` would turn `https://example.org/wp-content`
	 * into `https://example.testwp-content`. Anything that is not a plain
	 * http(s) URL (`example.org` without a scheme, `http://` built from an
	 * HTTP_HOST that is not set on the command line, a BOM or a warning
	 * printed before it) is refused rather than replaced in a database.
	 *
	 * @param string $value
	 * @return string|null Without surrounding blanks nor trailing slashes, null when it is not a valid home URL.
	 */
	public static function normalize( string $value ): ?string {
		$url = rtrim( trim( $value ), '/' );

		// Nor control characters: the URL is printed in titles, an escape
		// sequence would reach the terminal.
		if ( '' === $url || 1 === preg_match( '/[\x00-\x20\x7F]/', $url ) ) {
			return null;
		}

		// No scheme added: a URL without one is refused.
		$parts = Utils\parse_url( $url, -1, false );
		if ( ! is_array( $parts ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] ?? '' );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === ( $parts['host'] ?? '' ) ) {
			return null;
		}

		if ( isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		// The host alone is a search-replace argument for a multisite (the
		// tables `blogs` and `site` hold bare domains): `--exec=…` there would
		// be read by WP-CLI as an option. A name starting and ending with a
		// letter or a digit (non-ASCII bytes too, for a raw IDN), or an IPv6
		// address in brackets.
		if ( 1 !== preg_match( '/^(?:\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9\x80-\xFF](?:[A-Za-z0-9._\x80-\xFF-]*[A-Za-z0-9\x80-\xFF])?)$/', $parts['host'] ) ) {
			return null;
		}

		return $url;
	}
}
