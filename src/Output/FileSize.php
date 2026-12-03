<?php

namespace n5s\WpCliMove\Output;

/**
 * Human readable file sizes
 */
final class FileSize {

	private const UNITS = [ 'KB', 'MB', 'GB', 'TB' ];

	/**
	 * Format a number of bytes, in powers of 1024 like WordPress' `size_format()`
	 *
	 * @param int $bytes
	 * @return string E.g. `512 B`, `4.2 MB`.
	 */
	public static function format( int $bytes ): string {
		if ( $bytes < 1024 ) {
			return "{$bytes} B";
		}

		$size      = $bytes / 1024;
		$unit      = 0;
		$last_unit = count( self::UNITS ) - 1;
		// Rounded before comparing: 1023.96 KB reads 1.0 MB, not 1024.0 KB.
		while ( round( $size, 1 ) >= 1024 && $unit < $last_unit ) {
			$size /= 1024;
			++$unit;
		}

		return sprintf( '%.1f %s', $size, self::UNITS[ $unit ] );
	}
}
