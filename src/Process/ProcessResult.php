<?php

namespace n5s\WpCliMove\Process;

use Stringable;

final readonly class ProcessResult implements Stringable {

	public function __construct(
		public string $command,
		public int $exit_code,
		public string $stdout,
		public string $stderr,
	) {
	}

	public function is_successful(): bool {
		return 0 === $this->exit_code;
	}

	/**
	 * What the process said: stderr, else stdout, trimmed
	 *
	 * Some failures only print to stdout (e.g. a fatal error, a Symfony
	 * Console exception raised while WordPress loads).
	 */
	public function get_output(): string {
		$stderr = trim( $this->stderr );

		return '' === $stderr ? trim( $this->stdout ) : $stderr;
	}

	public function __toString(): string {
		return "\n" . implode(
			"\n",
			array_filter(
				[
					$this->command,
					$this->stdout,
					$this->stderr,
				],
				fn( string $line ): bool => ! empty( trim( $line ) )
			)
		);
	}
}
