<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ReportingExecutor;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ReportingExecutor.
 */
final class ReportingExecutorTest extends TestCase {

	private RecordingReporter $reporter;

	private RecordingExecutor $inner;

	private ReportingExecutor $executor;

	protected function setUp(): void {
		$this->reporter = new RecordingReporter();
		$this->inner    = new RecordingExecutor();
		$this->executor = new ReportingExecutor( $this->inner, $this->reporter );
	}

	public function test_a_write_is_reported_with_its_stage(): void {
		$this->executor->run( Command::wp( "db import '/x/dump.sql'", '@local', false ) );

		$this->assertSame( [ "command @local wp db import '/x/dump.sql'" ], $this->reporter->events() );
	}

	public function test_a_read_is_not_reported(): void {
		$this->executor->run( Command::wp( 'db prefix', '@local', false, Effect::Read ) );

		$this->assertSame( [ '@local wp db prefix' ], $this->inner->lines() );
		$this->assertSame( [], $this->reporter->events() );
	}

	public function test_a_failing_write_is_reported_before_the_exception_leaves(): void {
		$this->inner->fail( '@prod', 'db import' );

		try {
			$this->executor->run( Command::wp( "db import '/x/dump.sql'", '@prod', true ) );
			$this->fail( 'The failure must be rethrown.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertSame( [ "command @prod wp db import '/x/dump.sql'" ], $this->reporter->events() );
			$this->assertSame( 'Error: it failed.', $e->get_process_result()->stderr );
		}
	}
}
