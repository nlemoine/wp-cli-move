<?php

namespace n5s\WpCliMove\Database;

use DateTimeImmutable;

/**
 * A backup of the database of a stage, stored on the local install
 */
final readonly class Backup {

	/**
	 * @param string $stage Name of the stage backed up, e.g. `@prod`.
	 * @param BackupReason $reason What it was taken before.
	 * @param DateTimeImmutable $date When it was taken (UTC).
	 * @param Dump $dump
	 * @param string|null $source Name of the stage pulled from, e.g. `@prod`,
	 *                            for a backup taken before a pull.
	 */
	public function __construct(
		public string $stage,
		public BackupReason $reason,
		public DateTimeImmutable $date,
		public Dump $dump,
		public ?string $source = null,
	) {
	}
}
