<?php

namespace n5s\WpCliMove\Sync;

use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use RuntimeException;

/**
 * Mirrors a directory of the source onto the destination
 *
 * Uploads only for now.
 */
final class DirectorySync {

	public function __construct(
		private readonly Reporter $reporter,
		private readonly Rsync $rsync,
		private readonly bool $dry_run,
	) {
	}

	/**
	 * Whether the destination can tell where the directory is
	 */
	public function is_ready( Transfer $transfer ): bool {
		return null !== $transfer->destination()->upload_path();
	}

	/**
	 * @throws RuntimeException
	 */
	public function run( Transfer $transfer ): void {
		$source      = $transfer->source();
		$destination = $transfer->destination();

		$source_path      = $source->upload_path();
		$destination_path = $destination->upload_path();

		if ( null !== $source_path && null === $destination_path && $this->dry_run ) {
			// The one place where a dry run changes what is done: the database
			// the destination needs was not actually synced, so its upload
			// path cannot be read.
			$this->reporter->note( "Uploads would be synced once the database is in place, the upload path of {$destination->stage->name} cannot be read before." );
			return;
		}

		if ( null === $source_path ) {
			throw $this->unreadable( $source );
		}

		if ( null === $destination_path ) {
			throw $this->unreadable( $destination );
		}

		try {
			$arguments = $this->rsync->arguments( $transfer, $source_path, $destination_path );
		} catch ( UnsupportedSchemeException $e ) {
			throw new RuntimeException( sprintf( 'Uploads can only be synced over SSH, alias %s uses %s.', $transfer->remote->stage->name, $e->scheme ), 0, $e );
		}

		$this->reporter->step(
			$destination->stage,
			"Sync uploads from {$source->stage->name}",
			function () use ( $transfer, $arguments ): void {
				$transfer->local->exec( 'rsync', $arguments );
			}
		);
	}

	private function unreadable( Installation $installation ): RuntimeException {
		return new RuntimeException( "Could not read the upload path of {$installation->stage->name}, is WordPress installed there?" );
	}
}
