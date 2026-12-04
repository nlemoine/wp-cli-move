<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\WpCli\WpCliExecutor;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_CLI;
use WP_CLI\Runner;

/**
 * Unit tests for DryRunExecutor.
 */
final class DryRunExecutorTest extends TestCase {

	public function test_a_write_never_reaches_the_inner_executor(): void {
		$inner = new RecordingExecutor();

		$result = ( new DryRunExecutor( $inner ) )->run( Command::wp( "db import '/x/dump.sql'", '@local', false ) );

		$this->assertSame( [], $inner->commands() );
		$this->assertTrue( $result->is_successful() );
		$this->assertSame( '', $result->stdout );
		$this->assertSame( '', $result->stderr );
	}

	public function test_a_read_runs(): void {
		$inner = ( new RecordingExecutor() )->answer( '@local', 'db prefix', "wp_\n" );

		$result = ( new DryRunExecutor( $inner ) )->run( Command::wp( 'db prefix', '@local', false, Effect::Read ) );

		$this->assertSame( [ '@local wp db prefix' ], $inner->lines() );
		$this->assertSame( "wp_\n", $result->stdout );
	}

	public function test_a_write_is_described_by_the_inner_executor(): void {
		( new ReflectionProperty( Runner::class, 'runtime_config' ) )->setValue( WP_CLI::get_runner(), [] );

		$executor = new DryRunExecutor( new WpCliExecutor() );
		$command  = Command::wp( "db import '/x/dump.sql'", '@prod', true );

		$this->assertSame( "wp @prod db import '/x/dump.sql'", $executor->run( $command )->command );
		$this->assertSame( "wp @prod db import '/x/dump.sql'", $executor->describe( $command ) );
	}
}
