<?php

namespace n5s\WpCliMove\Hook;

use n5s\WpCliMove\Sync\Direction;

/**
 * The hooks of both directions, as declared under `move.hooks` in wp-cli.yml
 */
final readonly class Hooks {

	/**
	 * @param array<string, array<string, list<Hook>>> $hooks Keyed by direction, then by timing
	 *                                                        (`[ 'pull' => [ 'after' => [ ... ] ] ]`).
	 *                                                        Empty: no hook at all.
	 */
	public function __construct(
		private array $hooks = [],
	) {
	}

	/**
	 * Get the hooks to run, in the order they are declared
	 *
	 * @return list<Hook>
	 */
	public function get( Direction $direction, Timing $timing ): array {
		return $this->hooks[ $direction->value ][ $timing->value ] ?? [];
	}
}
