<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Stage\LocalConnection;
use PHPUnit\Framework\TestCase;

final class LocalConnectionTest extends TestCase {

	public function test_commands_run_as_they_are(): void {
		$this->assertSame( "rm '/tmp/dump.sql'", ( new LocalConnection() )->command( "rm '/tmp/dump.sql'" ) );
	}

	public function test_paths_are_used_as_they_are(): void {
		$connection = new LocalConnection();

		$this->assertSame( '/var/www/html', $connection->address( '/var/www/html' ) );
		$this->assertSame( '/var/www/html/uploads/', $connection->rsync_location( '/var/www/html/uploads/' ) );
		$this->assertNull( $connection->rsync_rsh() );
	}

	public function test_output_is_redirected_to_the_file(): void {
		$connection = new LocalConnection();

		$this->assertSame( " > '/srv/local/dump.sql'", $connection->write_to( '/srv/local/dump.sql' ) );
		// Nothing travels, the stream is stored as it comes.
		$this->assertSame( " > '/srv/local/dump.sql'", $connection->write_to( '/srv/local/dump.sql', true ) );
	}
}
