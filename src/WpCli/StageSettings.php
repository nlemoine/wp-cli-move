<?php

namespace n5s\WpCliMove\WpCli;

use n5s\WpCliMove\Hook\Hooks;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;

/**
 * The settings of one stage, under the `move` key of its alias
 */
final readonly class StageSettings {

	/**
	 * @param Hooks $hooks
	 * @param list<Content> $forbidden_pulls What a pull may not bring from the stage.
	 * @param list<Content> $forbidden_pushes What a push may not send to the stage. A forbidden database push forbids restoring the stage too.
	 */
	public function __construct(
		public Hooks $hooks = new Hooks(),
		public array $forbidden_pulls = [],
		public array $forbidden_pushes = [],
	) {
	}

	/**
	 * The contents of a sync the stage forbids
	 *
	 * @param Direction $direction
	 * @param list<Content> $contents The contents asked for.
	 * @return list<Content> In the order given, empty when the sync is allowed.
	 */
	public function get_forbidden_contents( Direction $direction, array $contents ): array {
		$forbidden = Direction::Pull === $direction ? $this->forbidden_pulls : $this->forbidden_pushes;

		return array_values( array_filter( $contents, fn( Content $content ): bool => in_array( $content, $forbidden, true ) ) );
	}
}
