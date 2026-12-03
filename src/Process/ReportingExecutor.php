<?php

namespace n5s\WpCliMove\Process;

use n5s\WpCliMove\Output\Reporter;

/**
 * Reports every write once it has run, failed or not
 */
final class ReportingExecutor implements Executor {

	public function __construct(
		private readonly Executor $inner,
		private readonly Reporter $reporter,
	) {
	}

	public function run( Command $command ): ProcessResult {
		try {
			$result = $this->inner->run( $command );
		} catch ( ProcessFailedException $e ) {
			$this->report( $command, $e->get_process_result() );
			throw $e;
		}

		$this->report( $command, $result );

		return $result;
	}

	public function describe( Command $command ): string {
		return $this->inner->describe( $command );
	}

	private function report( Command $command, ProcessResult $result ): void {
		if ( Effect::Write === $command->effect ) {
			$this->reporter->command( $command, $result->command );
		}
	}
}
