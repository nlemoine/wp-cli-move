<?php

namespace n5s\WpCliMove\Sync;

/**
 * What to sync, and in which order
 */
final class SyncPlan {

	/**
	 * @var list<DirectorySync>
	 */
	private readonly array $directories;

	public function __construct(
		private readonly ?DatabaseSync $database,
		DirectorySync ...$directories,
	) {
		$this->directories = array_values( $directories );
	}

	/**
	 * @throws \RuntimeException
	 */
	public function run( Transfer $transfer ): void {
		$deferred = [];
		foreach ( $this->directories as $directory ) {
			// A destination where WordPress is not installed yet cannot tell
			// where its directories are: they follow the database in that case.
			if ( null !== $this->database && ! $directory->is_ready( $transfer ) ) {
				$deferred[] = $directory;
				continue;
			}

			$directory->run( $transfer );
		}

		$this->database?->run( $transfer );

		foreach ( $deferred as $directory ) {
			$directory->run( $transfer );
		}
	}
}
