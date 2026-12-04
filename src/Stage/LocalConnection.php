<?php

namespace n5s\WpCliMove\Stage;

/**
 * A stage on the machine `wp move` runs on
 */
final class LocalConnection implements Connection {

	public function command( string $command ): string {
		return $command;
	}

	public function address( string $path ): string {
		return $path;
	}

	/**
	 * Nothing travels: `$compress` has nothing to do.
	 */
	public function write_to( string $path, bool $compress = false ): string {
		return ' > ' . escapeshellarg( $path );
	}

	public function rsync_rsh(): ?string {
		return null;
	}

	public function rsync_location( string $path ): string {
		return $path;
	}
}
