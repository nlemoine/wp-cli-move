<?php

namespace n5s\WpCliMove\Tests;

use InvalidArgumentException;
use n5s\WpCliMove\Model\Alias;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use WP_CLI;
use WP_CLI\Loggers\Execution;
use WP_CLI\Runner;

/**
 * Unit tests for the SSH transport / rsync command building in Alias.
 */
final class AliasTest extends TestCase {

	protected function setUp(): void {
		// Set by WP-CLI before any command runs.
		$this->set_runtime_config( [] );
	}

	/**
	 * Build a remote alias without touching the filesystem or WP-CLI.
	 *
	 * @param integer|null  $port
	 * @param string|null   $key
	 * @param string|null   $user
	 * @param string        $host
	 * @param string|null   $proxyjump
	 * @param string|null   $ssh_config
	 * @param array<string> $ssh_args
	 * @return Alias
	 */
	private function remote_alias( ?int $port = null, ?string $key = null, ?string $user = 'deploy', string $host = 'example.com', ?string $proxyjump = null, ?string $ssh_config = null, array $ssh_args = [] ): Alias {
		return new Alias(
			name: '@prod',
			path: '/var/www/html',
			ssh_bits: [
				'scheme' => 'ssh',
				'host'   => $host,
			],
			user: $user,
			host: $host,
			port: $port,
			key: $key,
			proxyjump: $proxyjump,
			ssh_config: $ssh_config,
			ssh_args: $ssh_args,
		);
	}

	public function test_rsync_rsh_minimal_is_ssh_without_a_tty(): void {
		$this->assertSame( 'ssh -T', $this->remote_alias()->get_rsync_rsh() );
	}

	public function test_rsync_rsh_carries_port_and_key(): void {
		$this->assertSame(
			"ssh -T -p 2222 -i '/home/me/id_rsa'",
			$this->remote_alias( 2222, '/home/me/id_rsa' )->get_rsync_rsh()
		);
	}

	public function test_rsync_rsh_quotes_a_key_path_containing_spaces(): void {
		$this->assertSame(
			"ssh -T -i '/home/My Key/id_rsa'",
			$this->remote_alias( null, '/home/My Key/id_rsa' )->get_rsync_rsh()
		);
	}

	public function test_rsync_rsh_never_requests_a_tty(): void {
		$rsh = $this->remote_alias( 22, '/home/me/id_rsa' )->get_rsync_rsh();
		$this->assertStringContainsString( '-T', $rsh );
		$this->assertStringNotContainsString( ' -t ', " {$rsh} " );
	}

	public function test_rsync_location_includes_user_host_and_path(): void {
		$this->assertSame(
			'deploy@example.com:/var/www/html/wp-content/uploads/',
			$this->remote_alias()->get_rsync_location( '/var/www/html/wp-content/uploads/' )
		);
	}

	public function test_rsync_location_omits_an_empty_user(): void {
		$this->assertSame(
			'example.com:/srv/uploads/',
			$this->remote_alias( null, null, null )->get_rsync_location( '/srv/uploads/' )
		);
	}

	public function test_rsync_location_never_emits_an_empty_remote_host(): void {
		// Regression: the old ':path' form (empty host, host baked into --rsh) is
		// rejected by openrsync with "empty remote host". The location must always
		// carry an explicit host.
		$this->assertStringStartsWith(
			'example.com:',
			$this->remote_alias( null, null, null )->get_rsync_location( '/srv/uploads/' )
		);
	}

	public function test_rsync_rsh_carries_ssh_config_and_proxyjump(): void {
		$this->assertSame(
			"ssh -T -F '/home/me/ssh_config' -J 'bastion.example.com'",
			$this->remote_alias( proxyjump: 'bastion.example.com', ssh_config: '/home/me/ssh_config' )->get_rsync_rsh()
		);
	}

	public function test_rsync_rsh_passes_each_ssh_arg_as_one_argument(): void {
		$this->assertSame(
			"ssh '-oStrictHostKeyChecking=no' '-o' 'ServerAliveInterval=30' -T",
			$this->remote_alias( ssh_args: [ '-oStrictHostKeyChecking=no', '-o', 'ServerAliveInterval=30' ] )->get_rsync_rsh()
		);
	}

	public function test_ssh_command_runs_the_command_on_the_host_without_a_tty(): void {
		$this->assertSame(
			"ssh -T -p 2222 -i '/home/me/id_rsa' -q 'deploy@example.com' 'cat > dump.sql'",
			$this->remote_alias( 2222, '/home/me/id_rsa' )->generate_ssh_command( 'cat > dump.sql' )
		);
	}

	public function test_ssh_command_shares_the_rsync_transport_options(): void {
		$alias = $this->remote_alias(
			port: 2222,
			key: '/home/me/id_rsa',
			proxyjump: 'bastion.example.com',
			ssh_config: '/home/me/ssh_config',
			ssh_args: [ '-oStrictHostKeyChecking=no' ],
		);

		$this->assertSame(
			$alias->get_rsync_rsh() . " -q 'deploy@example.com' 'ls'",
			$alias->generate_ssh_command( 'ls' )
		);
	}

	public function test_ssh_command_omits_an_empty_user(): void {
		$this->assertSame(
			"ssh -T -q 'example.com' 'ls'",
			$this->remote_alias( user: null )->generate_ssh_command( 'ls' )
		);
	}

	public function test_single_quotes_are_escaped_for_each_consumer(): void {
		// rsync's -e parser wants a doubled quote, the shell the usual escape.
		$alias = $this->remote_alias( key: "/home/o'brien/id_rsa" );

		$this->assertSame( "ssh -T -i '/home/o''brien/id_rsa'", $alias->get_rsync_rsh() );
		$this->assertSame( "ssh -T -i '/home/o'\\''brien/id_rsa' -q 'deploy@example.com' 'ls'", $alias->generate_ssh_command( 'ls' ) );
	}

	public function test_an_alias_without_host_cannot_be_reached_over_ssh(): void {
		// A path-only alias whose path does not exist locally.
		$alias = Alias::from_config( '@prod', [ 'path' => '/does/not/exist' ], [] );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Alias @prod has no SSH host' );
		$alias->generate_ssh_command( 'ls' );
	}

	public function test_uploads_cannot_be_synced_with_a_container(): void {
		$alias = Alias::from_config( '@docker', [ 'ssh' => 'docker:wordpress/var/www/html' ], [] );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Uploads can only be synced over SSH, alias @docker uses docker.' );
		$alias->get_rsync_rsh();
	}

	public function test_export_db_keeps_percent_signs_of_the_ssh_options(): void {
		// Regression: the SSH command used to be part of a sprintf() format.
		$local  = new Alias( name: '@local', path: sys_get_temp_dir() );
		$remote = $this->remote_alias( ssh_args: [ '-oControlPath=~/.ssh/cm-%r@%h:%p' ] );

		$result = $local->export_db( $remote, 'dump.sql', true, true );

		$this->assertSame(
			"wp db export --add-drop-table --all-tablespaces --single-transaction --quick --lock-tables='false' - | gzip -9 | "
			. $remote->generate_ssh_command( "gzip -d > '/var/www/html/dump.sql'" ),
			$result->command
		);
		$this->assertStringContainsString( "'-oControlPath=~/.ssh/cm-%r@%h:%p'", $result->command );
	}

	public function test_root_ssh_settings_are_defaults_for_the_alias(): void {
		$alias = Alias::from_config(
			'@prod',
			[ 'ssh' => 'deploy@example.com/var/www' ],
			[
				'key'        => '/home/me/id_rsa',
				'proxyjump'  => 'bastion.example.com',
				'ssh_config' => '/home/me/ssh_config',
			]
		);

		$this->assertSame( "ssh -T -F '/home/me/ssh_config' -J 'bastion.example.com' -i '/home/me/id_rsa'", $alias->get_rsync_rsh() );
	}

	public function test_alias_ssh_settings_override_the_root_ones(): void {
		$alias = Alias::from_config(
			'@prod',
			[
				'ssh' => 'deploy@example.com/var/www',
				'key' => '/home/me/prod_rsa',
			],
			[ 'key' => '/home/me/id_rsa' ]
		);

		$this->assertSame( "ssh -T -i '/home/me/prod_rsa'", $alias->get_rsync_rsh() );
	}

	public function test_ssh_settings_starting_with_a_hyphen_are_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid SSH proxyjump for alias @prod' );

		Alias::from_config( '@prod', [ 'ssh' => 'deploy@example.com/var/www' ], [ 'proxyjump' => '-oProxyCommand=touch /tmp/pwned' ] );
	}

	public function test_a_host_starting_with_a_hyphen_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid SSH host for alias @prod' );

		Alias::from_config( '@prod', [ 'ssh' => '-oProxyCommand=x/var/www' ] );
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
		$this->assertSame( $expected, Alias::from_config( '@prod', $config, $ssh_defaults )->get_rsync_rsh() );
	}

	public function test_alias_commands_get_the_global_parameters_after_the_alias(): void {
		// WP-CLI reads an alias from the first argument only: runcommand()
		// would put them before it. Local ones are not forwarded.
		$this->set_runtime_config(
			[
				'debug'    => true,
				'path'     => '/local/wp',
				'url'      => 'https://example.test',
				'ssh-args' => [ '-v' ],
			]
		);

		try {
			$result = $this->remote_alias()->run_wp( 'db prefix', true );
		} finally {
			$this->set_runtime_config( [] );
		}

		$this->assertSame( "wp @prod --debug --ssh-args='-v' db prefix", $result->command );
	}

	public function test_runcommand_sees_no_global_parameter_for_an_alias_command(): void {
		$this->set_runtime_config( [ 'debug' => true ] );
		$argv            = $GLOBALS['argv'];
		$GLOBALS['argv'] = [ '/usr/local/bin/wp', 'move', 'pull', 'prod', '--debug' ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.

		try {
			$seen = ( new ReflectionMethod( Alias::class, 'without_runtime_args' ) )->invoke( null, fn(): mixed => $GLOBALS['argv'] );
			$this->assertSame( [ '/usr/local/bin/wp' ], $seen );
			$this->assertSame( [ '/usr/local/bin/wp', 'move', 'pull', 'prod', '--debug' ], $GLOBALS['argv'] );
		} finally {
			$GLOBALS['argv'] = $argv; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP-CLI global, restored right after.
			$this->set_runtime_config( [] );
		}
	}

	/**
	 * @param array<string, mixed> $runtime_config
	 */
	private function set_runtime_config( array $runtime_config ): void {
		( new ReflectionProperty( Runner::class, 'runtime_config' ) )->setValue( WP_CLI::get_runner(), $runtime_config );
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
			[ 'ssh-args' => [] ]
		);

		$this->assertSame( 'ssh -T', $alias->get_rsync_rsh() );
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
		$alias = new Alias( name: '@prod', path: '/var/www/html', url: 'https://example.org', ssh_bits: [ 'host' => 'example.com' ], host: 'example.com' );

		$this->assertSame( 'https://example.org', $alias->get_url( 'https://example.test' ) );
	}
}
