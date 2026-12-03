<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Model\Alias;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the SSH transport / rsync command building in Alias.
 */
final class AliasTest extends TestCase {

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
}
