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
