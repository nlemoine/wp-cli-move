<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use n5s\WpCliMove\WpCli\WpCliConnection;
use PHPUnit\Framework\TestCase;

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
