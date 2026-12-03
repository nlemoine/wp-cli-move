<?php

namespace n5s\WpCliMove\Database;

/**
 * A database dump file on a stage
 */
final readonly class Dump {

	/**
	 * @param string $path Absolute path on the stage holding the file.
	 * @param bool $compressed Whether the file itself is gzipped.
	 */
	public function __construct(
		public string $path,
		public bool $compressed = false,
	) {
	}
}
