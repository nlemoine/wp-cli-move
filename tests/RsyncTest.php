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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Arguments of the rsync command.
 */
final class RsyncTest extends TestCase {

	private const FLAGS = ' --progress --recursive --links --copy-unsafe-links --perms --times --omit-dir-times --compress --delete --stats';

	/**
	 * @return iterable<string, array{string, string|null}>
	 */
	public static function statistics_provider(): iterable {
		yield 'rsync 3' => [
			"receiving incremental file list\ndeleting 2024/05/old.jpg\n2024/05/photo-1.jpg\n         65536 100%   31.25MB/s    0:00:00 (xfr#1, to-chk=0/14)\n\nNumber of files: 14 (reg: 12, dir: 2)\nNumber of created files: 3 (reg: 3)\nNumber of deleted files: 1 (reg: 1)\nNumber of regular files transferred: 3\nTotal file size: 1,234,567 bytes\nTotal transferred file size: 65,536 bytes\n\nsent 117 bytes  received 54 bytes  342.00 bytes/sec\ntotal size is 1,234,567  speedup is 0.03\n",
			'3 files transferred, 1 deleted',
		];
		yield 'rsync 3, nothing to do' => [
			"sending incremental file list\n\nNumber of files: 2 (reg: 1, dir: 1)\nNumber of created files: 0\nNumber of deleted files: 0\nNumber of regular files transferred: 0\nTotal file size: 5 bytes\n",
			'0 files transferred',
		];
		// Deletions are not counted: the macOS default, and rsync before 3.1.
		yield 'openrsync' => [
			"one.txt\n              5 100%   23,27KB/s   00:00:00 (xfer#1, to-check=1/2)\nNumber of files: 2\nNumber of files transferred: 1\nTotal file size: 5 B\n",
			'1 file transferred',
		];
		yield 'thousands separated by a comma' => [ "Number of deleted files: 1,024 (reg: 1,000, dir: 24)\nNumber of regular files transferred: 12,345\n", '12345 files transferred, 1024 deleted' ];
		yield 'thousands separated by a dot' => [ "Number of regular files transferred: 12.345\n", '12345 files transferred' ];
		yield 'thousands separated by a space' => [ "Number of regular files transferred: 12 345\n", '12345 files transferred' ];
		yield 'Windows line endings' => [ "Number of deleted files: 2\r\nNumber of regular files transferred: 4\r\n", '4 files transferred, 2 deleted' ];
		// A dry run, or an implementation without --stats.
		yield 'no statistics' => [ "receiving incremental file list\n2024/05/photo-1.jpg\n", null ];
		yield 'nothing printed' => [ '', null ];
		yield 'a statistic without number' => [ "Number of regular files transferred: \n", null ];
		yield 'a file named like a statistic' => [ "2024/Number of files transferred: 3.jpg\n", null ];
	}

	/**
	 * @dataProvider statistics_provider
	 */
	#[DataProvider( 'statistics_provider' )]
	public function test_what_a_sync_did_is_read_from_the_statistics( string $output, ?string $expected ): void {
		$this->assertSame( $expected, Rsync::summarize( $output ) );
	}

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

	public function test_a_remote_path_of_safe_characters_is_accepted(): void {
		$transfer = $this->transfer( Direction::Pull, new SshConnection( 'example.com', 'deploy' ) );

		$this->assertSame(
			self::FLAGS . " --rsh='ssh -T' 'deploy@example.com:~/www/site_1/a@b%c+d=e:f,g.h-i/' '/srv/local/my site/uploads/'",
			( new Rsync() )->arguments( $transfer, '~/www/site_1/a@b%c+d=e:f,g.h-i', '/srv/local/my site/uploads' )
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function unsafe_remote_paths(): array {
		return [
			'a space'          => [ '/var/www/my site/wp-content/uploads' ],
			'a quote'          => [ "/var/www/it's/uploads" ],
			'a substitution'   => [ '/var/www/$(id)/uploads' ],
			'a semicolon'      => [ '/var/www/a;b/uploads' ],
			'a glob'           => [ '/var/www/*/uploads' ],
			'a non-ASCII name' => [ '/var/www/café/uploads' ],
		];
	}

	/**
	 * @dataProvider unsafe_remote_paths
	 */
	#[DataProvider( 'unsafe_remote_paths' )]
	public function test_a_remote_path_the_remote_shell_would_split_is_refused( string $path ): void {
		foreach ( [ Direction::Pull, Direction::Push ] as $direction ) {
			$transfer = $this->transfer( $direction, new SshConnection( 'example.com', 'deploy' ) );

			try {
				Direction::Pull === $direction
					? ( new Rsync() )->arguments( $transfer, $path, '/srv/local/uploads' )
					: ( new Rsync() )->arguments( $transfer, '/srv/local/uploads', $path );
				$this->fail( 'The remote path must be refused.' );
			} catch ( RuntimeException $e ) {
				$this->assertSame( "Cannot sync {$path} on @prod: rsync cannot pass this path safely to the remote shell. A remote path may only hold letters, digits and _ @ % + = : , . / ~ -.", $e->getMessage() );
			}
		}
	}

	public function test_paths_between_two_local_connections_are_not_concerned(): void {
		$transfer = $this->transfer( Direction::Pull, new LocalConnection() );

		$this->assertSame(
			self::FLAGS . " '/srv/my remote/uploads/' '/srv/my local/uploads/'",
			( new Rsync() )->arguments( $transfer, '/srv/my remote/uploads', '/srv/my local/uploads' )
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
