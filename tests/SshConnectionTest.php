<?php

namespace n5s\WpCliMove\Tests;

use InvalidArgumentException;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\SshOptions;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the SSH transport / rsync command building.
 */
final class SshConnectionTest extends TestCase {

	/**
	 * @param integer|null  $port
	 * @param string|null   $key
	 * @param string|null   $user
	 * @param string        $host
	 * @param string|null   $proxyjump
	 * @param string|null   $ssh_config
	 * @param list<string>  $ssh_args
	 * @return SshConnection
	 */
	private function connection( ?int $port = null, ?string $key = null, ?string $user = 'deploy', string $host = 'example.com', ?string $proxyjump = null, ?string $ssh_config = null, array $ssh_args = [] ): SshConnection {
		return new SshConnection(
			host: $host,
			user: $user,
			options: new SshOptions(
				port: $port,
				key: $key,
				proxyjump: $proxyjump,
				ssh_config: $ssh_config,
				args: $ssh_args,
			),
		);
	}

	public function test_rsync_rsh_minimal_is_ssh_without_a_tty(): void {
		$this->assertSame( 'ssh -T', $this->connection()->rsync_rsh() );
	}

	public function test_rsync_rsh_carries_port_and_key(): void {
		$this->assertSame(
			"ssh -T -p 2222 -i '/home/me/id_rsa'",
			$this->connection( 2222, '/home/me/id_rsa' )->rsync_rsh()
		);
	}

	public function test_rsync_rsh_quotes_a_key_path_containing_spaces(): void {
		$this->assertSame(
			"ssh -T -i '/home/My Key/id_rsa'",
			$this->connection( null, '/home/My Key/id_rsa' )->rsync_rsh()
		);
	}

	public function test_rsync_rsh_never_requests_a_tty(): void {
		$rsh = $this->connection( 22, '/home/me/id_rsa' )->rsync_rsh();
		$this->assertStringContainsString( '-T', $rsh );
		$this->assertStringNotContainsString( ' -t ', " {$rsh} " );
	}

	public function test_rsync_location_includes_user_host_and_path(): void {
		$this->assertSame(
			'deploy@example.com:/var/www/html/wp-content/uploads/',
			$this->connection()->rsync_location( '/var/www/html/wp-content/uploads/' )
		);
	}

	public function test_rsync_location_omits_an_empty_user(): void {
		$this->assertSame(
			'example.com:/srv/uploads/',
			$this->connection( null, null, null )->rsync_location( '/srv/uploads/' )
		);
	}

	public function test_rsync_location_never_emits_an_empty_remote_host(): void {
		// Regression: the old ':path' form (empty host, host baked into --rsh) is
		// rejected by openrsync with "empty remote host". The location must always
		// carry an explicit host.
		$this->assertStringStartsWith(
			'example.com:',
			$this->connection( null, null, null )->rsync_location( '/srv/uploads/' )
		);
	}

	public function test_rsync_rsh_carries_ssh_config_and_proxyjump(): void {
		$this->assertSame(
			"ssh -T -F '/home/me/ssh_config' -J 'bastion.example.com'",
			$this->connection( proxyjump: 'bastion.example.com', ssh_config: '/home/me/ssh_config' )->rsync_rsh()
		);
	}

	public function test_rsync_rsh_passes_each_ssh_arg_as_one_argument(): void {
		$this->assertSame(
			"ssh '-oStrictHostKeyChecking=no' '-o' 'ServerAliveInterval=30' -T",
			$this->connection( ssh_args: [ '-oStrictHostKeyChecking=no', '-o', 'ServerAliveInterval=30' ] )->rsync_rsh()
		);
	}

	public function test_ssh_command_runs_the_command_on_the_host_without_a_tty(): void {
		$this->assertSame(
			"ssh -T -p 2222 -i '/home/me/id_rsa' -q 'deploy@example.com' 'cat > dump.sql'",
			$this->connection( 2222, '/home/me/id_rsa' )->command( 'cat > dump.sql' )
		);
	}

	public function test_ssh_command_shares_the_rsync_transport_options(): void {
		$connection = $this->connection(
			port: 2222,
			key: '/home/me/id_rsa',
			proxyjump: 'bastion.example.com',
			ssh_config: '/home/me/ssh_config',
			ssh_args: [ '-oStrictHostKeyChecking=no' ],
		);

		$this->assertSame(
			$connection->rsync_rsh() . " -q 'deploy@example.com' 'ls'",
			$connection->command( 'ls' )
		);
	}

	public function test_ssh_command_omits_an_empty_user(): void {
		$this->assertSame(
			"ssh -T -q 'example.com' 'ls'",
			$this->connection( user: null )->command( 'ls' )
		);
	}

	public function test_single_quotes_are_escaped_for_each_consumer(): void {
		// rsync's -e parser wants a doubled quote, the shell the usual escape.
		$connection = $this->connection( key: "/home/o'brien/id_rsa" );

		$this->assertSame( "ssh -T -i '/home/o''brien/id_rsa'", $connection->rsync_rsh() );
		$this->assertSame( "ssh -T -i '/home/o'\\''brien/id_rsa' -q 'deploy@example.com' 'ls'", $connection->command( 'ls' ) );
	}

	public function test_percent_signs_of_the_ssh_options_are_kept(): void {
		$connection = $this->connection( ssh_args: [ '-oControlPath=~/.ssh/cm-%r@%h:%p' ] );

		$this->assertSame( "ssh '-oControlPath=~/.ssh/cm-%r@%h:%p' -T -q 'deploy@example.com' 'ls'", $connection->command( 'ls' ) );
		$this->assertSame( "ssh '-oControlPath=~/.ssh/cm-%r@%h:%p' -T", $connection->rsync_rsh() );
	}

	public function test_output_is_piped_to_the_host(): void {
		$this->assertSame(
			" | ssh -T -q 'deploy@example.com' 'cat > '\\''/var/www/html/dump.sql'\\'''",
			$this->connection()->write_to( '/var/www/html/dump.sql' )
		);
	}

	public function test_output_is_compressed_while_it_travels_only(): void {
		$this->assertSame(
			" | gzip -9 | ssh -T -q 'deploy@example.com' 'gzip -d > '\\''/var/www/html/dump.sql'\\'''",
			$this->connection()->write_to( '/var/www/html/dump.sql', true )
		);
	}

	public function test_output_piped_to_the_host_keeps_percent_signs(): void {
		$connection = $this->connection( ssh_args: [ '-oControlPath=~/.ssh/cm-%r@%h:%p' ] );

		$this->assertSame( ' | ' . $connection->command( "cat > '/srv/100%/dump.sql'" ), $connection->write_to( '/srv/100%/dump.sql' ) );
		$this->assertStringContainsString( "'-oControlPath=~/.ssh/cm-%r@%h:%p'", $connection->write_to( '/srv/100%/dump.sql' ) );
	}

	public function test_address_is_an_ssh_url(): void {
		$this->assertSame( 'ssh://deploy@example.com:2222/var/www/html', $this->connection( 2222 )->address( '/var/www/html' ) );
		$this->assertSame( 'ssh://example.com/var/www/html', $this->connection( user: null )->address( 'var/www/html' ) );
	}

	public function test_a_host_is_required(): void {
		$this->expectException( InvalidArgumentException::class );

		new SshConnection( '' );
	}
}
