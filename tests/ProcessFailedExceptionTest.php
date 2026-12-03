<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Exception\ProcessFailedException;
use n5s\WpCliMove\Model\ProcessResult;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ProcessFailedException.
 */
final class ProcessFailedExceptionTest extends TestCase {

	public function test_the_message_shows_stderr(): void {
		$e = new ProcessFailedException( new ProcessResult( command: 'wp db import dump.sql', exit_code: 1, stdout: 'Starting import', stderr: "ERROR 1049 (42000): Unknown database 'wp'" ) );

		$this->assertStringContainsString( "(ERROR 1049 (42000): Unknown database 'wp')", $e->getMessage() );
		$this->assertStringNotContainsString( 'Starting import', $e->getMessage() );
	}

	public function test_the_message_falls_back_to_stdout_when_stderr_is_empty(): void {
		// Regression: an exception thrown while WordPress loads (e.g. by a
		// theme) is printed on stdout, the error message showed `()`.
		$e = new ProcessFailedException( new ProcessResult( command: 'wp search-replace a b', exit_code: 255, stdout: "\n  The given file \"entrypoints.json\" does not exist.\n", stderr: '' ) );

		$this->assertStringContainsString( '(The given file "entrypoints.json" does not exist.)', $e->getMessage() );
	}
}
