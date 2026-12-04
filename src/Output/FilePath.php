<?php

namespace n5s\WpCliMove\Output;

/**
 * File paths as they are shown
 */
final class FilePath {

	/**
	 * Shorten the path of an existing file to a path relative to a directory holding it
	 *
	 * Shown relative to the working directory, a path is shorter and a
	 * terminal still opens it on a click. Both are resolved first: `/tmp` is
	 * `/private/tmp` on macOS, and the working directory is always given
	 * resolved.
	 *
	 * @param string $path
	 * @param string $directory
	 * @return string The path as given when the file is not inside the directory, or one of them does not exist.
	 */
	public static function relative_to( string $path, string $directory ): string {
		$real_path      = realpath( $path );
		$real_directory = realpath( $directory );
		if ( false === $real_path || false === $real_directory ) {
			return $path;
		}

		$prefix = rtrim( $real_directory, '/' ) . '/';

		return str_starts_with( $real_path, $prefix ) ? substr( $real_path, strlen( $prefix ) ) : $path;
	}
}
