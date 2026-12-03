<?php

namespace n5s\WpCliMove\Tests;

use cli\Colors;
use n5s\WpCliMove\Model\Alias;
use n5s\WpCliMove\Output\LegacyReporter;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ReportingExecutor;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_CLI;
use WP_CLI\Loggers\Execution;

/**
 * Unit tests for ReportingExecutor with the LegacyReporter.
 */
final class ReportingExecutorTest extends TestCase {

	private Execution $logger;

	private RecordingExecutor $inner;

	private ReportingExecutor $executor;

	protected function setUp(): void {
		$this->logger = new Execution();
		WP_CLI::set_logger( $this->logger );

		$this->inner    = new RecordingExecutor();
		$this->executor = new ReportingExecutor( $this->inner, new LegacyReporter() );
	}

	public function test_a_write_is_printed_with_its_stage(): void {
		$this->executor->run( Command::wp( "db import '/x/dump.sql'", '@local', false ) );

		$this->assertSame( "[@local] wp db import '/x/dump.sql'\n\n", $this->logger->stdout );
	}

	public function test_a_read_is_not_printed(): void {
		$this->executor->run( Command::wp( 'db prefix', '@local', false, Effect::Read ) );

		$this->assertSame( [ '@local wp db prefix' ], $this->inner->lines() );
		$this->assertSame( '', $this->logger->stdout );
	}

	public function test_a_failing_write_is_printed_before_the_exception_leaves(): void {
		$this->inner->fail( '@prod', 'db import' );

		try {
			$this->executor->run( Command::wp( "db import '/x/dump.sql'", '@prod', true ) );
			$this->fail( 'The failure must be rethrown.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertSame( "[@prod] wp db import '/x/dump.sql'\n\n", $this->logger->stdout );
			$this->assertSame( 'Error: it failed.', $e->get_process_result()->stderr );
		}
	}

	public function test_the_stage_is_colorized_like_before_but_never_the_line(): void {
		// `%` is common in commands (ssh's ControlPath), colorize() would eat it.
		$line = "ssh -oControlPath=~/.ssh/cm-%r@%h:%p -T -q 'example.com' 'rm x'";

		$remote = new Alias( name: '@prod', path: '/var/www/html', executor: $this->inner, connection: new SshConnection( 'example.com' ) );
		$local  = new Alias( name: '@local', path: sys_get_temp_dir(), executor: $this->inner, connection: new LocalConnection() );

		// Colors are off in tests, and the cache holds the uncolored strings.
		$enabled  = new ReflectionProperty( Colors::class, '_enabled' );
		$previous = $enabled->getValue();
		Colors::enable();
		Colors::clearStringCache();

		try {
			$this->executor->run( Command::raw( $line, '@prod', true ) );
			$this->executor->run( Command::raw( 'rm x', '@local', false ) );

			$expected = "{$remote->get_name_colorized( '[', ']' )} {$line}\n\n{$local->get_name_colorized( '[', ']' )} rm x\n\n";
		} finally {
			$enabled->setValue( null, $previous );
			Colors::clearStringCache();
		}

		$this->assertSame( $expected, $this->logger->stdout );
		$this->assertStringContainsString( "\033[", $this->logger->stdout );
	}
}
