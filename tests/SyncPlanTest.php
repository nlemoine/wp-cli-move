<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\DatabaseSync;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\DirectorySync;
use n5s\WpCliMove\Sync\Rsync;
use n5s\WpCliMove\Sync\SyncPlan;
use n5s\WpCliMove\Sync\Transfer;
use PHPUnit\Framework\TestCase;

/**
 * Order of the directories and the database.
 */
final class SyncPlanTest extends TestCase {

	private const DATABASE_PULL = [
		'@local Back up the @local database',
		'@prod Export the @prod database',
		'@local Import the database into @local',
		'@local Replace URLs: https://example.org → https://example.test',
	];

	private RecordingReporter $reporter;

	private RecordingExecutor $executor;

	protected function setUp(): void {
		$this->reporter = new RecordingReporter();
		$this->executor = new RecordingExecutor();
	}

	public function test_uploads_run_before_the_database_when_the_destination_is_ready(): void {
		$transfer = $this->transfer();
		$this->plan( $transfer, true )->run( $transfer );

		$this->assertSame( [ '@local Pull uploads from @prod', ...self::DATABASE_PULL ], $this->reporter->steps() );
	}

	public function test_uploads_run_after_the_database_when_the_destination_is_not_ready(): void {
		$this->executor->fail( '@local', 'wp_get_upload_dir' );

		// A dry run reports the uploads awaiting the database instead of failing
		// on the path the fake database never makes readable.
		$transfer = $this->transfer( new DryRunExecutor( $this->executor ) );
		$this->plan( $transfer, true, true )->run( $transfer );

		$this->assertSame(
			[
				...array_map( fn( string $step ): string => "step {$step}", self::DATABASE_PULL ),
				'note Uploads would be synced once the database is in place, the upload path of @local cannot be read before.',
			],
			array_values( array_filter( $this->reporter->events(), fn( string $event ): bool => str_starts_with( $event, 'step' ) || str_starts_with( $event, 'note Uploads' ) ) )
		);
	}

	public function test_uploads_alone_do_not_ask_whether_they_are_ready(): void {
		$transfer = $this->transfer();
		$this->plan( $transfer, false )->run( $transfer );

		$this->assertSame( [ '@local Pull uploads from @prod' ], $this->reporter->steps() );
		$reads = array_filter( $this->executor->lines(), fn( string $line ): bool => str_contains( $line, 'wp_get_upload_dir' ) );
		$this->assertCount( 2, $reads );
	}

	public function test_directories_run_in_their_order_before_the_database(): void {
		$transfer = $this->transfer();
		$this->plan_with_directories( $transfer, true, false, Content::Uploads, Content::Themes, Content::Plugins )->run( $transfer );

		$this->assertSame( [ '@local Pull uploads from @prod', '@local Pull themes from @prod', '@local Pull plugins from @prod', ...self::DATABASE_PULL ], $this->reporter->steps() );
	}

	public function test_only_a_directory_whose_destination_is_not_ready_follows_the_database(): void {
		$this->executor->fail( '@local', 'get_theme_root' );

		$transfer = $this->transfer( new DryRunExecutor( $this->executor ) );
		$this->plan_with_directories( $transfer, true, true, Content::Uploads, Content::Themes, Content::Plugins )->run( $transfer );

		$this->assertSame(
			[
				'step @local Pull uploads from @prod',
				'step @local Pull plugins from @prod',
				...array_map( fn( string $step ): string => "step {$step}", self::DATABASE_PULL ),
				'note Themes would be synced once the database is in place, the themes directory of @local cannot be read before.',
			],
			array_values( array_filter( $this->reporter->events(), fn( string $event ): bool => str_starts_with( $event, 'step' ) || str_starts_with( $event, 'note Themes' ) ) )
		);
	}

	public function test_the_database_alone(): void {
		$transfer = $this->transfer();
		( new SyncPlan( $this->database_sync( $transfer ) ) )->run( $transfer );

		$this->assertSame( self::DATABASE_PULL, $this->reporter->steps() );
		foreach ( $this->executor->lines() as $line ) {
			$this->assertStringNotContainsString( 'wp_get_upload_dir', $line );
		}
	}

	private function plan( Transfer $transfer, bool $with_database, bool $dry_run = false ): SyncPlan {
		return new SyncPlan(
			$with_database ? $this->database_sync( $transfer ) : null,
			new DirectorySync( Content::Uploads, $this->reporter, new Rsync(), $dry_run )
		);
	}

	private function plan_with_directories( Transfer $transfer, bool $with_database, bool $dry_run, Content ...$contents ): SyncPlan {
		return new SyncPlan(
			$with_database ? $this->database_sync( $transfer ) : null,
			...array_map( fn( Content $content ): DirectorySync => new DirectorySync( $content, $this->reporter, new Rsync(), $dry_run ), $contents )
		);
	}

	private function database_sync( Transfer $transfer ): DatabaseSync {
		// An existing directory: nothing is run to create it.
		return new DatabaseSync( $this->reporter, new BackupStore( $transfer->local, sys_get_temp_dir() ), null, true );
	}

	private function transfer( ?Executor $executor = null ): Transfer {
		// After the failures a test scripted: the first matching rule wins.
		// Local directories are inside the local install, as a pull requires.
		$local = rtrim( sys_get_temp_dir(), '/' );
		$this->executor->answer( '@local', 'wp_get_upload_dir', "{$local}/uploads" )->answer( '@prod', 'wp_get_upload_dir', '/srv/remote/uploads' )
			->answer( '@local', 'get_theme_root', "{$local}/themes" )->answer( '@prod', 'get_theme_root', '/srv/remote/themes' )
			->answer( '@local', 'WP_PLUGIN_DIR', "{$local}/plugins" )->answer( '@prod', 'WP_PLUGIN_DIR', '/srv/remote/plugins' );

		return new Transfer(
			Direction::Pull,
			new Installation( new Stage( '@local', $local, new LocalConnection(), 'https://example.test', true ), $executor ?? $this->executor ),
			new Installation( new Stage( '@prod', '/srv/remote', new SshConnection( 'example.com', 'deploy' ), 'https://example.org' ), $executor ?? $this->executor )
		);
	}
}
