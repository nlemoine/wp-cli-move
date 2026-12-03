<?php

namespace n5s\WpCliMove\Tests;

use InvalidArgumentException;
use n5s\WpCliMove\Model\Alias;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\SshOptions;
use n5s\WpCliMove\WpCli\WpCliConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_CLI;
use WP_CLI\Loggers\Execution;

/**
 * Unit tests for the configuration resolution of Alias.
 */
final class AliasTest extends TestCase {

	public function test_a_path_only_alias_whose_path_exists_is_local(): void {
		$alias = Alias::from_config( '@local', [ 'path' => sys_get_temp_dir() ], new RecordingExecutor(), [] );

		$this->assertInstanceOf( LocalConnection::class, $alias->get_connection() );
	}

	public function test_a_path_only_alias_whose_path_does_not_exist_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Alias @prod has no SSH host and its path (/does/not/exist) does not exist locally.' );

		Alias::from_config( '@prod', [ 'path' => '/does/not/exist/' ], new RecordingExecutor(), [] );
	}

	public function test_an_ssh_alias_gets_an_ssh_connection(): void {
		$alias = Alias::from_config( '@prod', [ 'ssh' => 'deploy@example.com:2222/var/www' ], new RecordingExecutor(), [] );

		$this->assertInstanceOf( SshConnection::class, $alias->get_connection() );
		$this->assertSame( "ssh -T -p 2222 -q 'deploy@example.com' 'ls'", $alias->get_connection()->command( 'ls' ) );
		$this->assertSame( 'deploy@example.com:/var/www/', $alias->get_connection()->rsync_location( '/var/www/' ) );
	}

	public function test_a_container_alias_is_left_to_wp_cli(): void {
		$alias = Alias::from_config( '@docker', [ 'ssh' => 'docker:wordpress/var/www/html' ], new RecordingExecutor(), [] );

		$this->assertInstanceOf( WpCliConnection::class, $alias->get_connection() );
		$this->assertSame( 'docker://wordpress/var/www/html', $alias->get_connection()->address( $alias->get_path() ) );
	}

	public function test_export_db_keeps_percent_signs_of_the_ssh_options(): void {
		// Regression: the SSH command used to be part of a sprintf() format.
		$executor   = new RecordingExecutor();
		$local      = new Alias( name: '@local', path: sys_get_temp_dir(), executor: $executor, connection: new LocalConnection() );
		$connection = new SshConnection( 'example.com', 'deploy', new SshOptions( args: [ '-oControlPath=~/.ssh/cm-%r@%h:%p' ] ) );
		$remote     = new Alias( name: '@prod', path: '/var/www/html', executor: $executor, connection: $connection );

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

	public function test_root_ssh_settings_are_defaults_for_the_alias(): void {
		$alias = Alias::from_config(
			'@prod',
			[ 'ssh' => 'deploy@example.com/var/www' ],
			new RecordingExecutor(),
			[
				'key'        => '/home/me/id_rsa',
				'proxyjump'  => 'bastion.example.com',
				'ssh_config' => '/home/me/ssh_config',
			]
		);

		$this->assertSame( "ssh -T -F '/home/me/ssh_config' -J 'bastion.example.com' -i '/home/me/id_rsa'", $alias->get_connection()->rsync_rsh() );
	}

	public function test_alias_ssh_settings_override_the_root_ones(): void {
		$alias = Alias::from_config(
			'@prod',
			[
				'ssh' => 'deploy@example.com/var/www',
				'key' => '/home/me/prod_rsa',
			],
			new RecordingExecutor(),
			[ 'key' => '/home/me/id_rsa' ]
		);

		$this->assertSame( "ssh -T -i '/home/me/prod_rsa'", $alias->get_connection()->rsync_rsh() );
	}

	public function test_ssh_settings_starting_with_a_hyphen_are_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid SSH proxyjump for alias @prod' );

		Alias::from_config( '@prod', [ 'ssh' => 'deploy@example.com/var/www' ], new RecordingExecutor(), [ 'proxyjump' => '-oProxyCommand=touch /tmp/pwned' ] );
	}

	public function test_a_host_starting_with_a_hyphen_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid SSH host for alias @prod' );

		Alias::from_config( '@prod', [ 'ssh' => '-oProxyCommand=x/var/www' ], new RecordingExecutor() );
	}

	/**
	 * @return iterable<string, array{array<string, mixed>, array<string, mixed>|null, string}>
	 */
	public static function ssh_args_provider(): iterable {
		$config = [ 'ssh' => 'deploy@example.com/var/www' ];

		yield 'WP-CLI 2 has no ssh-args' => [
			[
				...$config,
				'ssh-args' => [ '-v' ],
			],
			null,
			'ssh -T',
		];
		yield 'configuration files apply when the alias has none' => [
			$config,
			[ 'ssh-args' => [ '-v' ] ],
			"ssh '-v' -T",
		];
		yield 'the alias replaces the configuration files' => [
			[
				...$config,
				'ssh-args' => [ '-4' ],
			],
			[ 'ssh-args' => [ '-v' ] ],
			"ssh '-4' -T",
		];
		yield '--ssh-args replaces the alias ones' => [
			[
				...$config,
				'ssh-args' => [ '-4' ],
			],
			[
				'ssh-args'         => [ '-v', '-6' ],
				'runtime-ssh-args' => [ '-6' ],
			],
			"ssh '-6' -T",
		];
	}

	/**
	 * @dataProvider ssh_args_provider
	 *
	 * @param array<string, mixed>      $config
	 * @param array<string, mixed>|null $ssh_defaults
	 */
	#[DataProvider( 'ssh_args_provider' )]
	public function test_ssh_args_follow_the_wp_cli_precedence( array $config, ?array $ssh_defaults, string $expected ): void {
		$this->assertSame( $expected, Alias::from_config( '@prod', $config, new RecordingExecutor(), $ssh_defaults )->get_connection()->rsync_rsh() );
	}

	public function test_ssh_args_written_as_a_string_are_ignored_with_a_warning(): void {
		$logger = new Execution();
		WP_CLI::set_logger( $logger );

		$alias = Alias::from_config(
			'@prod',
			[
				'ssh'      => 'deploy@example.com/var/www',
				'ssh-args' => '-o ServerAliveInterval=30 -4',
			],
			new RecordingExecutor(),
			[ 'ssh-args' => [] ]
		);

		$this->assertSame( 'ssh -T', $alias->get_connection()->rsync_rsh() );
		$this->assertStringContainsString( 'The ssh-args of alias @prod are ignored', $logger->stderr );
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
		$this->assertSame( $expected, Alias::is_unknown_database_error( $stderr ) );
	}

	public function test_the_alias_url_setting_wins_over_the_fallback(): void {
		$alias = new Alias( name: '@prod', path: '/var/www/html', executor: new RecordingExecutor(), connection: new SshConnection( 'example.com' ), url: 'https://example.org' );

		$this->assertSame( 'https://example.org', $alias->get_url( 'https://example.test' ) );
	}
}
