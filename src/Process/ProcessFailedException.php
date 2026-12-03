<?php

namespace n5s\WpCliMove\Process;

use RuntimeException;

final class ProcessFailedException extends RuntimeException {

	public function __construct(
		private readonly ProcessResult $result
	) {
		parent::__construct(
			sprintf(
				'The command "%s" failed.' . "\n\nExit Code: %d\n\n(%s)",
				$result->command,
				$result->exit_code,
				$result->get_output()
			),
			$result->exit_code
		);
	}

	public function get_process_result(): ProcessResult {
		return $this->result;
	}
}
