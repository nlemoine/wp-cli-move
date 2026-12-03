<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Installation.
 */
final class InstallationTest extends TestCase {

	public function test_the_alias_url_setting_wins_over_the_fallback(): void {
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ), 'https://example.org' ), new RecordingExecutor() );

		$this->assertSame( 'https://example.org', $installation->home_url( 'https://example.test' ) );
	}

	public function test_a_file_is_removed_on_the_stage(): void {
		$executor     = new RecordingExecutor();
		$installation = new Installation( new Stage( '@prod', '/var/www/html/', new SshConnection( 'example.com', 'deploy' ) ), $executor );

		$installation->remove( $installation->path_to( 'dump.sql' ) );

		$this->assertSame( [ "@prod ssh -T -q 'deploy@example.com' 'rm '\\''/var/www/html/dump.sql'\\'''" ], $executor->lines() );
		$this->assertTrue( $executor->commands()[0]->remote );
	}
}
