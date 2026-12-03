<?php

namespace n5s\WpCliMove\Database;

use DateTimeImmutable;

/**
 * A backup of the database of a stage, stored on the local install
 */
final readonly class Backup {

	/**
	 * @param string $stage Name of the stage backed up, e.g. `@prod`.
	 * @param DateTimeImmutable $date When it was taken (UTC).
	 * @param Dump $dump
	 */
	public function __construct(
		public string $stage,
		public DateTimeImmutable $date,
		public Dump $dump,
	) {
	}
}
