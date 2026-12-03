<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\DirectorySync;
use n5s\WpCliMove\Sync\Rsync;
use n5s\WpCliMove\Sync\Transfer;
use n5s\WpCliMove\WpCli\WpCliConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Sequence of commands run by the uploads sync.
 */
final class DirectorySyncTest extends TestCase {

	private const READ = '@%s wp eval "echo wp_get_upload_dir()[\'basedir\'] ?? \'\';"';

	private const FLAGS = ' --progress --recursive --links --perms --times --omit-dir-times --compress --delete';

	private RecordingReporter $reporter;

	private RecordingExecutor $executor;

	protected function setUp(): void {
		$this->reporter = new RecordingReporter();
		$this->executor = new RecordingExecutor();
	}

	public function test_pull(): void {
		$this->run_sync( Direction::Pull );

		$this->assertSame(
			[
				sprintf( self::READ, 'prod' ),
				sprintf( self::READ, 'local' ),
				'@local rsync' . self::FLAGS . " --rsh='ssh -T' 'deploy@example.com:/srv/remote/uploads/' '/srv/local/uploads/'",
			],
			$this->executor->lines()
		);
		$this->assertSame( [ 'step @local Sync uploads from @prod' ], $this->reporter->events() );
	}

	public function test_push(): void {
		$this->run_sync( Direction::Push );

		$this->assertSame(
			[
				sprintf( self::READ, 'local' ),
				sprintf( self::READ, 'prod' ),
				'@local rsync' . self::FLAGS . " --rsh='ssh -T' '/srv/local/uploads/' 'deploy@example.com:/srv/remote/uploads/'",
			],
			$this->executor->lines()
		);
		$this->assertSame( [ 'step @prod Sync uploads from @local' ], $this->reporter->events() );
	}

	public function test_it_is_ready_when_the_destination_tells_its_path(): void {
		$sync = new DirectorySync( $this->reporter, new Rsync(), false );

		$this->assertTrue( $sync->is_ready( $this->transfer( Direction::Pull, $this->executor ) ) );
		$this->assertSame( [ sprintf( self::READ, 'local' ) ], $this->executor->lines() );
	}

	public function test_it_is_not_ready_when_the_destination_cannot_tell_its_path(): void {
		$this->executor->fail( '@local', 'wp_get_upload_dir' );
		$sync = new DirectorySync( $this->reporter, new Rsync(), false );

		$this->assertFalse( $sync->is_ready( $this->transfer( Direction::Pull, $this->executor ) ) );
	}

	public function test_a_dry_run_notes_the_uploads_awaiting_the_database(): void {
		$this->executor->fail( '@local', 'wp_get_upload_dir' );

		$this->run_sync( Direction::Pull, true );

		$this->assertSame( [ 'note Uploads would be synced once the database is in place, the upload path of @local cannot be read before.' ], $this->reporter->events() );
		$this->assertSame( [ sprintf( self::READ, 'prod' ), sprintf( self::READ, 'local' ) ], $this->executor->lines() );
	}

	public function test_a_dry_run_only_runs_reads(): void {
		$this->run_sync( Direction::Pull, true, new DryRunExecutor( $this->executor ) );

		// The rsync is not run.
		$this->assertSame( [ sprintf( self::READ, 'prod' ), sprintf( self::READ, 'local' ) ], $this->executor->lines() );
		$this->assertSame( [ 'step @local Sync uploads from @prod' ], $this->reporter->events() );
	}

	public function test_an_unreadable_source_path_is_an_error(): void {
		$this->executor->fail( '@prod', 'wp_get_upload_dir' );

		$this->assert_error( 'Could not read the upload path of @prod, is WordPress installed there?', fn() => $this->run_sync( Direction::Pull, true ) );
		$this->assertSame( [], $this->reporter->events() );
	}

	public function test_an_unreadable_destination_path_is_an_error_outside_a_dry_run(): void {
		$this->executor->fail( '@local', 'wp_get_upload_dir' );

		$this->assert_error( 'Could not read the upload path of @local, is WordPress installed there?', fn() => $this->run_sync( Direction::Pull ) );
		$this->assertSame( [], $this->reporter->events() );
	}

	public function test_uploads_cannot_be_synced_with_a_container(): void {
		$executor = ( new RecordingExecutor() )
			->answer( '@local', 'wp_get_upload_dir', '/srv/local/uploads' )
			->answer( '@docker', 'wp_get_upload_dir', '/var/www/html/uploads' );
		$transfer = new Transfer(
			Direction::Push,
			new Installation( new Stage( '@local', sys_get_temp_dir(), new LocalConnection(), current: true ), $executor ),
			new Installation(
				new Stage(
					'@docker',
					'/var/www/html',
					new WpCliConnection(
						[
							'scheme' => 'docker',
							'host'   => 'wordpress',
						],
						'/var/www/html'
					)
				),
				$executor
			)
		);

		$this->assert_error( 'Uploads can only be synced over SSH, alias @docker uses docker.', fn() => ( new DirectorySync( $this->reporter, new Rsync(), false ) )->run( $transfer ) );

		// Refused before the step: no rsync is started.
		$this->assertSame( [], $this->reporter->events() );
	}

	private function run_sync( Direction $direction, bool $dry_run = false, ?Executor $executor = null ): void {
		( new DirectorySync( $this->reporter, new Rsync(), $dry_run ) )->run( $this->transfer( $direction, $executor ?? $this->executor ) );
	}

	private function transfer( Direction $direction, Executor $executor ): Transfer {
		// After the failures a test scripted: the first matching rule wins.
		$this->executor->answer( '@local', 'wp_get_upload_dir', "/srv/local/uploads\n" )->answer( '@prod', 'wp_get_upload_dir', '/srv/remote/uploads' );

		return new Transfer(
			$direction,
			new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $executor ),
			new Installation( new Stage( '@prod', '/srv/remote', new SshConnection( 'example.com', 'deploy' ) ), $executor )
		);
	}

	private function assert_error( string $message, callable $sync ): void {
		try {
			$sync();
		} catch ( RuntimeException $e ) {
			$this->assertSame( $message, $e->getMessage() );
			return;
		}

		$this->fail( 'A RuntimeException must be thrown.' );
	}
}
