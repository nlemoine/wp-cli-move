<?php

namespace n5s\WpCliMove\Process;

enum CommandKind {
	/**
	 * A WP-CLI command, run by WP-CLI itself (`wp @alias ...` when remote).
	 */
	case Wp;

	/**
	 * A shell command, already wrapped for the side it runs on.
	 */
	case Raw;
}
