<?php

namespace n5s\WpCliMove\Database;

use LogicException;
use n5s\WpCliMove\Stage\Installation;

/**
 * A database dump file on a stage
 */
final readonly class Dump {

	private const TEMPORARY_NAME = 'dump';

	/**
	 * @param string $path Absolute path on the stage holding the file.
	 * @param bool $compressed Whether the file itself is gzipped.
	 */
	public function __construct(
		public string $path,
		public bool $compressed = false,
	) {
	}

	/**
	 * Get the path of the file before it is gzipped
	 *
	 * Named as gzip names it: the path without its `.gz`.
	 *
	 * @throws LogicException When a compressed dump is not named `*.gz`.
	 */
	public function get_uncompressed_path(): string {
		if ( ! $this->compressed ) {
			return $this->path;
		}

		if ( ! str_ends_with( $this->path, '.gz' ) ) {
			throw new LogicException( "A compressed dump must be named *.gz, got {$this->path}." );
		}

		return substr( $this->path, 0, -3 );
	}

	/**
	 * A temporary, uncompressed dump at the root of an installation
	 *
	 * @param Installation $installation
	 * @param bool $randomize Suffix the name with a random hash.
	 */
	public static function temporary( Installation $installation, bool $randomize = false ): self {
		$suffix = $randomize ? '-' . substr( hash( 'xxh3', random_bytes( 256 ) ), 0, 7 ) : '';

		return new self( $installation->path_to( self::TEMPORARY_NAME . $suffix . '.sql' ) );
	}
}
