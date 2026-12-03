<?php

namespace n5s\WpCliMove\Process;

/**
 * Runs reads only, a write is described instead of run
 */
final class DryRunExecutor implements Executor {

	public function __construct(
		private readonly Executor $inner,
	) {
	}

	public function run( Command $command ): ProcessResult {
		if ( Effect::Read === $command->effect ) {
			return $this->inner->run( $command );
		}

		return new ProcessResult(
			command: $this->inner->describe( $command ),
			exit_code: 0,
			stdout: '',
			stderr: '',
		);
	}

	public function describe( Command $command ): string {
		return $this->inner->describe( $command );
	}
}
