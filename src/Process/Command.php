<?php

namespace n5s\WpCliMove\Process;

/**
 * A process to run on one stage
 */
final readonly class Command {

	/**
	 * @param string $line  See {@see self::wp()} and {@see self::raw()}.
	 * @param string $stage Name of the stage the command acts on, e.g. `@prod`.
	 */
	private function __construct(
		public CommandKind $kind,
		public string $line,
		public string $stage,
		public bool $remote,
		public Effect $effect,
	) {
	}

	/**
	 * A WP-CLI command
	 *
	 * @param string $line What follows `wp`, without the alias nor the
	 *                     forwarded global parameters (`db import '/x/dump.sql'`).
	 *                     It may hold a shell pipeline.
	 */
	public static function wp( string $line, string $stage, bool $remote, Effect $effect = Effect::Write ): self {
		return new self( CommandKind::Wp, $line, $stage, $remote, $effect );
	}

	/**
	 * A shell command
	 *
	 * @param string $line The complete command, already wrapped for a remote
	 *                     stage (`ssh ... 'rm ...'`).
	 */
	public static function raw( string $line, string $stage, bool $remote, Effect $effect = Effect::Write ): self {
		return new self( CommandKind::Raw, $line, $stage, $remote, $effect );
	}
}
