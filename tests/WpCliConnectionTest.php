<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use n5s\WpCliMove\WpCli\WpCliConnection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_CLI;
use WP_CLI\Runner;

final class WpCliConnectionTest extends TestCase {

	private function docker(): WpCliConnection {
		return new WpCliConnection(
			[
				'scheme' => 'docker',
				'host'   => 'wordpress',
				'path'   => '/var/www/html',
			],
			'/var/www/html'
		);
	}

	public function test_address_uses_the_scheme_of_the_alias(): void {
		$this->assertSame( 'docker://wordpress/var/www/html', $this->docker()->address( '/var/www/html' ) );
	}

	public function test_address_carries_user_and_port(): void {
		$connection = new WpCliConnection(
			[
				'scheme' => 'docker-compose',
				'user'   => 'www-data',
				'host'   => 'wordpress',
				'port'   => '2222',
			],
			'/var/www/html'
		);

		$this->assertSame( 'docker-compose://www-data@wordpress:2222/var/www/html', $connection->address( '/var/www/html' ) );
	}

	public function test_output_is_piped_to_the_command_of_the_scheme(): void {
		// generate_ssh_command() logs debug messages, which read the `debug`
		// setting: unset outside of a real run on WP-CLI 2.12.
		$config   = new ReflectionProperty( Runner::class, 'config' );
		$previous = $config->getValue( WP_CLI::get_runner() );
		$config->setValue( WP_CLI::get_runner(), [ 'debug' => false ] + (array) $previous );

		try {
			$this->assert_output_is_piped_to_the_command_of_the_scheme();
		} finally {
			$config->setValue( WP_CLI::get_runner(), $previous );
		}
	}

	private function assert_output_is_piped_to_the_command_of_the_scheme(): void {
		$connection = $this->docker();

		$this->assertSame( ' | ' . $connection->command( "cat > '/var/www/html/dump.sql'" ), $connection->write_to( '/var/www/html/dump.sql' ) );
		$this->assertSame( ' | gzip -9 | ' . $connection->command( "gzip -d > '/var/www/html/dump.sql'" ), $connection->write_to( '/var/www/html/dump.sql', true ) );
		$this->assertStringContainsString( 'docker', $connection->command( 'ls' ) );
	}

	public function test_rsync_location_is_refused_with_the_scheme(): void {
		try {
			$this->docker()->rsync_location( '/var/www/html/uploads/' );
			$this->fail( 'rsync cannot reach a container.' );
		} catch ( UnsupportedSchemeException $e ) {
			$this->assertSame( 'docker', $e->scheme );
		}
	}

	public function test_rsync_rsh_is_refused_with_the_scheme(): void {
		try {
			$this->docker()->rsync_rsh();
			$this->fail( 'rsync cannot reach a container.' );
		} catch ( UnsupportedSchemeException $e ) {
			$this->assertSame( 'docker', $e->scheme );
		}
	}
}
