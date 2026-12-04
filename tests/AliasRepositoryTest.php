<?php

namespace n5s\WpCliMove\Tests;

use InvalidArgumentException;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\WpCli\AliasRepository;
use n5s\WpCliMove\WpCli\WpCliConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_CLI;
use WP_CLI\Loggers\Execution;

/**
 * Unit tests for the resolution of WP-CLI aliases into stages.
 */
final class AliasRepositoryTest extends TestCase {

	private const ALL = 'Run command against every registered alias.';

	/**
	 * @param array<string, mixed> $aliases
	 * @param array<string, mixed>|null $ssh_defaults
	 */
	private static function repository( array $aliases, ?array $ssh_defaults = [] ): AliasRepository {
		return new AliasRepository( $aliases, $ssh_defaults, sys_get_temp_dir() . '/', 'https://example.test' );
	}

	/**
	 * @param array<string, mixed> $config
	 * @param array<string, mixed>|null $ssh_defaults
	 */
	private static function stage_of( array $config, ?array $ssh_defaults = [] ): Stage {
		return self::repository( [ '@prod' => $config ], $ssh_defaults )->get( '@prod' );
	}

	public function test_normalize_keeps_wp_cli_2_aliases(): void {
		// WP-CLI 2.x keys aliases and group members with their `@` prefix.
		$aliases = [
			'@all'     => self::ALL,
			'@staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
			'@group'   => [ '@staging', '@prod' ],
		];

		$this->assertSame( $aliases, AliasRepository::normalize( $aliases ) );
	}

	public function test_normalize_prefixes_wp_cli_3_aliases(): void {
		// WP-CLI 3.x strips the `@` prefix from keys and group members.
		$this->assertSame(
			[
				'@all'     => self::ALL,
				'@staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
				'@group'   => [ '@staging', '@prod' ],
			],
			AliasRepository::normalize(
				[
					'all'     => self::ALL,
					'staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
					'group'   => [ 'staging', 'prod' ],
				]
			)
		);
	}

	public function test_normalize_leaves_alias_config_values_untouched(): void {
		$config = [
			'path' => '/var/www',
			'url'  => 'https://example.com',
		];

		$this->assertSame( [ '@local' => $config ], AliasRepository::normalize( [ 'local' => $config ] ) );
	}

	/**
	 * @return iterable<string, array{array<string, mixed>}>
	 */
	public static function shape_provider(): iterable {
		yield 'WP-CLI 2' => [
			[
				'@all'     => self::ALL,
				'@staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
				'@group'   => [ '@staging', '@prod' ],
				'@prod'    => [ 'ssh' => 'deploy@example.org/var/www' ],
			],
		];
		yield 'WP-CLI 3' => [
			[
				'all'     => self::ALL,
				'staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
				'group'   => [ 'staging', 'prod' ],
				'prod'    => [ 'ssh' => 'deploy@example.org/var/www' ],
			],
		];
	}

	/**
	 * @dataProvider shape_provider
	 *
	 * @param array<string, mixed> $aliases
	 */
	#[DataProvider( 'shape_provider' )]
	public function test_names_leave_out_all_and_groups( array $aliases ): void {
		$this->assertSame( [ '@staging', '@prod' ], self::repository( $aliases )->names() );
	}

	/**
	 * @dataProvider shape_provider
	 *
	 * @param array<string, mixed> $aliases
	 */
	#[DataProvider( 'shape_provider' )]
	public function test_has_any_declared_alias_with_or_without_its_prefix( array $aliases ): void {
		$repository = self::repository( $aliases );

		$this->assertTrue( $repository->has( 'staging' ) );
		$this->assertTrue( $repository->has( '@staging' ) );
		$this->assertTrue( $repository->has( AliasRepository::ALL ) );
		$this->assertTrue( $repository->has( 'group' ) );
		$this->assertFalse( $repository->has( AliasRepository::LOCAL ) );
	}

	/**
	 * @dataProvider shape_provider
	 *
	 * @param array<string, mixed> $aliases
	 */
	#[DataProvider( 'shape_provider' )]
	public function test_get_accepts_a_name_with_or_without_its_prefix( array $aliases ): void {
		$repository = self::repository( $aliases );

		$this->assertSame( '@staging', $repository->get( 'staging' )->name );
		$this->assertSame( '@staging', $repository->get( '@staging' )->name );
	}

	/**
	 * @return iterable<string, array{array<mixed>|string, string}>
	 */
	public static function refused_alias_provider(): iterable {
		yield 'group' => [ [ '@staging', '@prod' ], 'Group of aliases is not supported' ];
		yield 'described by a string' => [ self::ALL, 'Alias @x is not supported' ];
		yield 'empty alias' => [ [], 'A path is required' ];
	}

	/**
	 * @dataProvider refused_alias_provider
	 *
	 * @param array<mixed>|string $config
	 */
	#[DataProvider( 'refused_alias_provider' )]
	public function test_get_refuses_what_cannot_be_synced_with( array|string $config, string $message ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( $message );

		self::repository( [ 'x' => $config ] )->get( 'x' );
	}

	public function test_get_refuses_all(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Alias @all is not supported' );

		self::repository( [ 'all' => self::ALL ] )->get( 'all' );
	}

	public function test_get_refuses_an_unknown_alias(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Alias @nope not found' );

		self::repository( [ 'prod' => [ 'ssh' => 'deploy@example.org/var/www' ] ] )->get( 'nope' );
	}

	public function test_an_alias_with_list_settings_is_not_a_group(): void {
		// Regression: WP-CLI 3 keeps list settings, they used to reach preg_match().
		$stage = self::stage_of(
			[
				'ssh'      => 'deploy@example.com/var/www',
				'ssh-args' => [ '-oStrictHostKeyChecking=no' ],
			]
		);

		$this->assertSame( "ssh '-oStrictHostKeyChecking=no' -T", $stage->connection->rsync_rsh() );
	}

	public function test_local_is_the_running_install(): void {
		$stage = self::repository( [] )->local();

		$this->assertSame( AliasRepository::LOCAL, $stage->name );
		$this->assertSame( 'local', $stage->slug() );
		$this->assertSame( rtrim( sys_get_temp_dir(), '/' ), $stage->path );
		$this->assertSame( 'https://example.test', $stage->url );
		$this->assertInstanceOf( LocalConnection::class, $stage->connection );
		$this->assertTrue( $stage->current );
	}

	public function test_the_url_setting_is_kept(): void {
		$stage = self::stage_of(
			[
				'ssh' => 'deploy@example.com/var/www/',
				'url' => 'https://example.org',
			]
		);

		$this->assertSame( 'https://example.org', $stage->url );
		$this->assertSame( '/var/www', $stage->path );
	}

	public function test_a_path_only_alias_whose_path_exists_is_another_install_on_this_machine(): void {
		$stage = self::stage_of( [ 'path' => sys_get_temp_dir() ] );

		// Reached without ssh, but not the install `wp move` runs in: its
		// `wp` commands still have to go through the alias.
		$this->assertInstanceOf( LocalConnection::class, $stage->connection );
		$this->assertFalse( $stage->current );
	}

	public function test_a_path_only_alias_whose_path_does_not_exist_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Alias @prod has no SSH host and its path (/does/not/exist) does not exist locally.' );

		self::stage_of( [ 'path' => '/does/not/exist/' ] );
	}

	public function test_an_ssh_alias_gets_an_ssh_connection(): void {
		$stage = self::stage_of( [ 'ssh' => 'deploy@example.com:2222/var/www' ] );

		$this->assertInstanceOf( SshConnection::class, $stage->connection );
		$this->assertSame( "ssh -T -p 2222 -q 'deploy@example.com' 'ls'", $stage->connection->command( 'ls' ) );
		$this->assertSame( 'deploy@example.com:/var/www/', $stage->connection->rsync_location( '/var/www/' ) );
	}

	public function test_a_container_alias_is_left_to_wp_cli(): void {
		$stage = self::repository( [ '@docker' => [ 'ssh' => 'docker:wordpress/var/www/html' ] ] )->get( 'docker' );

		$this->assertInstanceOf( WpCliConnection::class, $stage->connection );
		$this->assertSame( 'docker://wordpress/var/www/html', $stage->connection->address( $stage->path ) );
	}

	public function test_root_ssh_settings_are_defaults_for_the_alias(): void {
		$stage = self::stage_of(
			[ 'ssh' => 'deploy@example.com/var/www' ],
			[
				'key'        => '/home/me/id_rsa',
				'proxyjump'  => 'bastion.example.com',
				'ssh_config' => '/home/me/ssh_config',
			]
		);

		$this->assertSame( "ssh -T -F '/home/me/ssh_config' -J 'bastion.example.com' -i '/home/me/id_rsa'", $stage->connection->rsync_rsh() );
	}

	public function test_alias_ssh_settings_override_the_root_ones(): void {
		$stage = self::stage_of(
			[
				'ssh' => 'deploy@example.com/var/www',
				'key' => '/home/me/prod_rsa',
			],
			[ 'key' => '/home/me/id_rsa' ]
		);

		$this->assertSame( "ssh -T -i '/home/me/prod_rsa'", $stage->connection->rsync_rsh() );
	}

	public function test_ssh_settings_starting_with_a_hyphen_are_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid SSH proxyjump for alias @prod' );

		self::stage_of( [ 'ssh' => 'deploy@example.com/var/www' ], [ 'proxyjump' => '-oProxyCommand=touch /tmp/pwned' ] );
	}

	public function test_a_host_starting_with_a_hyphen_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid SSH host for alias @prod' );

		self::stage_of( [ 'ssh' => '-oProxyCommand=x/var/www' ], null );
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
		$this->assertSame( $expected, self::stage_of( $config, $ssh_defaults )->connection->rsync_rsh() );
	}

	public function test_ssh_args_written_as_a_string_are_ignored_with_a_warning(): void {
		$logger = new Execution();
		WP_CLI::set_logger( $logger );

		$stage = self::stage_of(
			[
				'ssh'      => 'deploy@example.com/var/www',
				'ssh-args' => '-o ServerAliveInterval=30 -4',
			],
			[ 'ssh-args' => [] ]
		);

		$this->assertSame( 'ssh -T', $stage->connection->rsync_rsh() );
		$this->assertStringContainsString( 'The ssh-args of alias @prod are ignored', $logger->stderr );
	}
}
