<?php

namespace n5s\WpCliMove\Exception;

use n5s\WpCliMove\Model\ProcessResult;
use RuntimeException;

class ProcessFailedException extends RuntimeException {

	public function __construct(
		private readonly ProcessResult $result
	) {
		parent::__construct(
			sprintf(
				'The command "%s" failed.' . "\n\nExit Code: %d\n\n(%s)",
				$result->command,
				$result->exit_code,
				self::get_output( $result )
			),
			$result->exit_code
		);
	}

	/**
	 * Some failures only print to stdout (e.g. a fatal error, a Symfony
	 * Console exception raised while WordPress loads).
	 */
	private static function get_output( ProcessResult $result ): string {
		$stderr = trim( $result->stderr );

		return '' === $stderr ? trim( $result->stdout ) : $stderr;
	}

	public function getProcessResult(): ProcessResult {
		return $this->result;
	}
}
