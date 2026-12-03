<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\SshOptions;
use n5s\WpCliMove\Stage\Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Installation.
 */
final class InstallationTest extends TestCase {

	public function test_export_db_keeps_percent_signs_of_the_ssh_options(): void {
		// Regression: the SSH command used to be part of a sprintf() format.
		$executor   = new RecordingExecutor();
		$local      = new Installation( new Stage( '@local', sys_get_temp_dir(), new LocalConnection() ), $executor );
		$connection = new SshConnection( 'example.com', 'deploy', new SshOptions( args: [ '-oControlPath=~/.ssh/cm-%r@%h:%p' ] ) );
		$remote     = new Installation( new Stage( '@prod', '/var/www/html', $connection ), $executor );

		$local->export_db( $remote, 'dump.sql', true );

		$this->assertSame(
			[
				"@local wp db export --add-drop-table --all-tablespaces --single-transaction --quick --lock-tables='false' - | gzip -9 | "
				. $connection->command( "gzip -d > '/var/www/html/dump.sql'" ),
			],
			$executor->lines()
		);
		$this->assertStringContainsString( "'-oControlPath=~/.ssh/cm-%r@%h:%p'", $executor->lines()[0] );
	}

	/**
	 * @return iterable<string, array{string, bool}>
	 */
	public static function database_error_provider(): iterable {
		yield 'unknown database' => [ "ERROR 1049 (42000): Unknown database 'wp'", true ];
		yield 'access denied' => [ "ERROR 1045 (28000): Access denied for user 'wp'@'localhost' (using password: YES)", false ];
		yield 'server down' => [ "ERROR 2002 (HY000): Can't connect to local server through socket '/tmp/mysql.sock' (2)", false ];
	}

	/**
	 * A destination without a database is created instead of backed up, any
	 * other connection error must stop the sync.
	 *
	 * @dataProvider database_error_provider
	 */
	#[DataProvider( 'database_error_provider' )]
	public function test_only_a_missing_database_is_told_apart( string $stderr, bool $expected ): void {
		$this->assertSame( $expected, Installation::is_unknown_database_error( $stderr ) );
	}

	public function test_the_alias_url_setting_wins_over_the_fallback(): void {
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ), 'https://example.org' ), new RecordingExecutor() );

		$this->assertSame( 'https://example.org', $installation->home_url( 'https://example.test' ) );
	}
}
