<?php

namespace n5s\WpCliMove\Hook;

use n5s\WpCliMove\Sync\Direction;

/**
 * The hooks of both directions, as declared under `move.hooks` in wp-cli.yml,
 * at the root or inside an alias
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

	/**
	 * Get these hooks followed by other ones, per direction and timing
	 *
	 * The hooks of a stage run after the project-wide ones.
	 */
	public function merge( Hooks $hooks ): self {
		$merged = $this->hooks;
		foreach ( $hooks->hooks as $direction => $timings ) {
			foreach ( $timings as $timing => $timing_hooks ) {
				$merged[ $direction ][ $timing ] = [ ...( $merged[ $direction ][ $timing ] ?? [] ), ...$timing_hooks ];
			}
		}

		return new self( $merged );
	}
}
