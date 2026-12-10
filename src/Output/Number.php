<?php

namespace n5s\WpCliMove\Output;

/**
 * Numbers as they are shown
 */
final class Number {

	/**
	 * Format a whole number with the thousands separator of the user's locale, e.g. `12,654` or `12 654`
	 *
	 * @param int $number
	 * @param string|null $separator Null for the one of the locale set in the
	 *                               environment (`LC_ALL`, `LC_NUMERIC`, `LANG`):
	 *                               none for the C locale.
	 */
	public static function format( int $number, ?string $separator = null ): string {
		return number_format( $number, 0, '.', $separator ?? self::locale_separator() );
	}

	/**
	 * The thousands separator of the locale set in the environment
	 *
	 * PHP runs with the C locale until told otherwise: the environment's is
	 * set for the time of the read, then the previous one is put back, so
	 * nothing else in the process (WordPress, other commands) is affected.
	 */
	private static function locale_separator(): string {
		$previous = setlocale( LC_NUMERIC, '0' );
		if ( false === setlocale( LC_NUMERIC, '' ) ) {
			return '';
		}

		$separator = localeconv()['thousands_sep'];

		if ( false !== $previous ) {
			setlocale( LC_NUMERIC, $previous );
		}

		return $separator;
	}
}
