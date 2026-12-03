<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Stage\Connection;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Rsync;
use n5s\WpCliMove\Sync\Transfer;
use n5s\WpCliMove\WpCli\WpCliConnection;
use PHPUnit\Framework\TestCase;

/**
 * Arguments of the rsync command.
 */
final class RsyncTest extends TestCase {

	private const FLAGS = ' --progress --recursive --links --copy-unsafe-links --perms --times --omit-dir-times --compress --delete';

	public function test_a_pull_over_ssh(): void {
		$transfer = $this->transfer( Direction::Pull, new SshConnection( 'example.com', 'deploy' ) );

		$this->assertSame(
			self::FLAGS . " --rsh='ssh -T' 'deploy@example.com:/srv/remote/uploads/' '/srv/local/uploads/'",
			( new Rsync() )->arguments( $transfer, '/srv/remote/uploads', '/srv/local/uploads' )
		);
	}

	public function test_a_push_over_ssh(): void {
		$transfer = $this->transfer( Direction::Push, new SshConnection( 'example.com', 'deploy' ) );

		$this->assertSame(
			self::FLAGS . " --rsh='ssh -T' '/srv/local/uploads/' 'deploy@example.com:/srv/remote/uploads/'",
			( new Rsync() )->arguments( $transfer, '/srv/local/uploads', '/srv/remote/uploads' )
		);
	}

	public function test_no_transport_between_two_local_connections(): void {
		$transfer = $this->transfer( Direction::Pull, new LocalConnection() );

		$this->assertSame(
			self::FLAGS . " '/srv/remote/uploads/' '/srv/local/uploads/'",
			( new Rsync() )->arguments( $transfer, '/srv/remote/uploads', '/srv/local/uploads' )
		);
	}

	public function test_excludes_follow_the_default_arguments(): void {
		$transfer = $this->transfer( Direction::Pull, new SshConnection( 'example.com', 'deploy' ) );

		$this->assertSame(
			self::FLAGS . " --exclude='.git/' --exclude='node_modules/' --rsh='ssh -T' 'deploy@example.com:/srv/remote/themes/' '/srv/local/themes/'",
			( new Rsync() )->arguments( $transfer, '/srv/remote/themes', '/srv/local/themes', [ '.git/', 'node_modules/' ] )
		);
	}

	public function test_excludes_are_escaped(): void {
		$transfer = $this->transfer( Direction::Pull, new LocalConnection() );

		$this->assertSame(
			self::FLAGS . " --exclude='it'\\''s 100%' '/srv/remote/themes/' '/srv/local/themes/'",
			( new Rsync() )->arguments( $transfer, '/srv/remote/themes', '/srv/local/themes', [ "it's 100%" ] )
		);
	}

	public function test_a_container_cannot_be_reached(): void {
		$transfer = $this->transfer(
			Direction::Push,
			new WpCliConnection(
				[
					'scheme' => 'docker',
					'host'   => 'wordpress',
				],
				'/var/www/html'
			)
		);

		$this->expectException( UnsupportedSchemeException::class );
		( new Rsync() )->arguments( $transfer, '/srv/local/uploads', '/var/www/html/uploads' );
	}

	private function transfer( Direction $direction, Connection $remote ): Transfer {
		$executor = $this->createStub( Executor::class );

		return new Transfer(
			$direction,
			new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $executor ),
			new Installation( new Stage( '@prod', '/srv/remote', $remote ), $executor )
		);
	}
}
