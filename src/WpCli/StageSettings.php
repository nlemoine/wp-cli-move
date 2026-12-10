<?php

namespace n5s\WpCliMove\WpCli;

use n5s\WpCliMove\Hook\Hooks;

/**
 * The settings of one stage, under the `move` key of its alias
 */
final readonly class StageSettings {

	/**
	 * @param Hooks $hooks
	 * @param bool $is_protected Whether a push and a restore refuse to write to the stage.
	 */
	public function __construct(
		public Hooks $hooks = new Hooks(),
		public bool $is_protected = false,
	) {
	}
}
