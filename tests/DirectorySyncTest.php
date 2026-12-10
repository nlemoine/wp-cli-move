<?php

namespace n5s\WpCliMove\Tests;

use LogicException;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\DirectorySync;
use n5s\WpCliMove\Sync\Rsync;
use n5s\WpCliMove\Sync\Transfer;
use n5s\WpCliMove\WpCli\WpCliConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Sequence of commands run by a directory sync.
 */
final class DirectorySyncTest extends TestCase {

	private const READ = '@%s wp eval "echo wp_get_upload_dir()[\'basedir\'] ?? \'\';"';

	private const FLAGS = ' --progress --recursive --links --copy-unsafe-links --perms --times --omit-dir-times --compress --delete --stats';

	private const EXCLUDES = " --exclude='.git/' --exclude='node_modules/' --exclude='.DS_Store'";

	private RecordingReporter $reporter;

	private RecordingExecutor $executor;

	/**
	 * @var list<string>
	 */
	private array $directories = [];

	protected function tearDown(): void {
		foreach ( $this->directories as $directory ) {
			exec( 'rm -rf ' . escapeshellarg( $directory ) );
		}
	}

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
		$this->assertSame( [ 'step @local Pull uploads from @prod' ], $this->reporter->events() );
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
		$this->assertSame( [ 'step @local Push uploads to @prod' ], $this->reporter->events() );
	}

	public function test_the_step_tells_what_rsync_did(): void {
		$this->executor->answer( '@local', 'rsync', "receiving incremental file list\n\nNumber of files: 14 (reg: 12, dir: 2)\nNumber of deleted files: 1 (reg: 1)\nNumber of regular files transferred: 3\n" );

		$this->run_sync( Direction::Pull );

		$this->assertSame( [ 'step @local Pull uploads from @prod', 'note 3 files transferred, 1 deleted' ], $this->reporter->events() );
	}

	public function test_it_is_ready_when_the_destination_tells_its_path(): void {
		$sync = new DirectorySync( Content::Uploads, $this->reporter, new Rsync(), false );

		$this->assertTrue( $sync->is_ready( $this->transfer( Direction::Pull, $this->executor ) ) );
		$this->assertSame( [ sprintf( self::READ, 'local' ) ], $this->executor->lines() );
	}

	public function test_it_is_not_ready_when_the_destination_cannot_tell_its_path(): void {
		$this->executor->fail( '@local', 'wp_get_upload_dir' );
		$sync = new DirectorySync( Content::Uploads, $this->reporter, new Rsync(), false );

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
		$this->assertSame( [ 'step @local Pull uploads from @prod' ], $this->reporter->events() );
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

		$this->assert_error( 'Uploads can only be synced over SSH, alias @docker uses docker.', fn() => ( new DirectorySync( Content::Uploads, $this->reporter, new Rsync(), false ) )->run( $transfer ) );

		// Refused before the step: no rsync is started.
		$this->assertSame( [], $this->reporter->events() );
	}

	/**
	 * @return iterable<string, array{Content, string}>
	 */
	public static function content_provider(): iterable {
		yield 'themes' => [ Content::Themes, 'get_theme_root()' ];
		yield 'plugins' => [ Content::Plugins, 'WP_PLUGIN_DIR' ];
		yield 'mu-plugins' => [ Content::MuPlugins, 'WPMU_PLUGIN_DIR' ];
		yield 'languages' => [ Content::Languages, 'WP_LANG_DIR' ];
	}

	/**
	 * @dataProvider content_provider
	 */
	#[DataProvider( 'content_provider' )]
	public function test_pull_of_a_content_directory( Content $content, string $expression ): void {
		$this->run_content_sync( $content, Direction::Pull );

		$label = $content->label();
		$this->assertSame(
			[
				"@prod wp eval \"echo {$expression};\"",
				"@local wp eval \"echo {$expression};\"",
				"@prod ssh -T -q 'deploy@example.com' 'test -d '\\''/srv/remote/{$label}'\\'''",
				'@local rsync' . self::FLAGS . self::EXCLUDES . " --rsh='ssh -T' 'deploy@example.com:/srv/remote/{$label}/' '/srv/local/{$label}/'",
			],
			$this->executor->lines()
		);
		$this->assertSame( [ "step @local Pull {$label} from @prod" ], $this->reporter->events() );
	}

	public function test_push_of_a_content_directory(): void {
		$this->run_content_sync( Content::Plugins, Direction::Push );

		$this->assertSame(
			[
				'@local wp eval "echo WP_PLUGIN_DIR;"',
				'@prod wp eval "echo WP_PLUGIN_DIR;"',
				"@local test -d '/srv/local/plugins'",
				'@local rsync' . self::FLAGS . self::EXCLUDES . " --rsh='ssh -T' '/srv/local/plugins/' 'deploy@example.com:/srv/remote/plugins/'",
			],
			$this->executor->lines()
		);
		$this->assertSame( [ 'step @local Push plugins to @prod' ], $this->reporter->events() );
	}

	public function test_a_directory_missing_on_the_source_of_a_pull_is_not_synced(): void {
		$this->executor->fail( '@prod', 'test -d' );

		$this->run_content_sync( Content::MuPlugins, Direction::Pull );

		$this->assertSame( [ 'step @local Pull mu-plugins from @prod', 'note No mu-plugins directory on @prod, nothing to pull.' ], $this->reporter->events() );
		foreach ( $this->executor->lines() as $line ) {
			$this->assertStringNotContainsString( 'rsync', $line );
		}
	}

	public function test_a_directory_missing_on_the_source_of_a_push_is_not_synced(): void {
		$this->executor->fail( '@local', 'test -d' );

		$this->run_content_sync( Content::Languages, Direction::Push );

		$this->assertSame( [ 'step @local Push languages to @prod', 'note No languages directory on @local, nothing to push.' ], $this->reporter->events() );
		$this->assertSame(
			[
				'@local wp eval "echo WP_LANG_DIR;"',
				'@prod wp eval "echo WP_LANG_DIR;"',
				"@local test -d '/srv/local/languages'",
			],
			$this->executor->lines()
		);
	}

	public function test_a_dry_run_of_a_content_directory_only_runs_reads(): void {
		$this->run_content_sync( Content::Themes, Direction::Pull, true, new DryRunExecutor( $this->executor ) );

		// The existence of the source directory is read, the rsync is not run.
		$this->assertSame(
			[
				'@prod wp eval "echo get_theme_root();"',
				'@local wp eval "echo get_theme_root();"',
				"@prod ssh -T -q 'deploy@example.com' 'test -d '\\''/srv/remote/themes'\\'''",
			],
			$this->executor->lines()
		);
		$this->assertSame( [ 'step @local Pull themes from @prod' ], $this->reporter->events() );
	}

	public function test_a_dry_run_notes_a_content_directory_awaiting_the_database(): void {
		$this->executor->fail( '@local', 'get_theme_root' );

		$this->run_content_sync( Content::Themes, Direction::Pull, true );

		$this->assertSame( [ 'note Themes would be synced once the database is in place, the themes directory of @local cannot be read before.' ], $this->reporter->events() );
	}

	public function test_an_unreadable_content_directory_is_an_error(): void {
		$this->executor->fail( '@prod', 'WP_PLUGIN_DIR' );

		$this->assert_error( 'Could not read the plugins directory of @prod, is WordPress installed there?', fn() => $this->run_content_sync( Content::Plugins, Direction::Pull ) );
		$this->assertSame( [], $this->reporter->events() );
	}

	public function test_a_content_directory_that_is_not_an_absolute_path_is_never_mirrored(): void {
		$this->executor->answer( '@prod', 'WP_PLUGIN_DIR', "Notice: a plugin printed something.\n/srv/remote/plugins" );

		$this->assert_error( "Could not read the plugins directory of @prod: \"Notice: a plugin printed something.\n/srv/remote/plugins\" is not an absolute path.", fn() => $this->run_content_sync( Content::Plugins, Direction::Pull ) );
		$this->assertSame( [], $this->reporter->events() );
		foreach ( $this->executor->lines() as $line ) {
			$this->assertStringNotContainsString( 'rsync', $line );
		}
	}

	public function test_a_content_directory_cannot_be_synced_with_a_container(): void {
		$executor = ( new RecordingExecutor() )
			->answer( '@local', 'get_theme_root', '/srv/local/themes' )
			->answer( '@docker', 'get_theme_root', '/var/www/html/themes' );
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

		$this->assert_error( 'Themes can only be synced over SSH, alias @docker uses docker.', fn() => ( new DirectorySync( Content::Themes, $this->reporter, new Rsync(), false ) )->run( $transfer ) );

		// Refused before anything is asked of the container.
		$this->assertSame( [], $this->reporter->events() );
		foreach ( $executor->lines() as $line ) {
			$this->assertStringNotContainsString( 'test -d', $line );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function outside_paths_provider(): array {
		return [
			'another directory'     => [ '/home/developer/Documents' ],
			'a sibling of the root' => [ '/srv/local-other/uploads' ],
			'out through dot dots'  => [ '/srv/local/wp-content/../../elsewhere' ],
		];
	}

	/**
	 * @dataProvider outside_paths_provider
	 */
	#[DataProvider( 'outside_paths_provider' )]
	public function test_a_pull_never_mirrors_a_directory_outside_the_project( string $path ): void {
		$this->executor->answer( '@local', 'wp_get_upload_dir', $path );

		$this->assert_error( "The upload path of @local is {$path}, a pull will not mirror it, deleting what the source does not have: it is outside of the project (/srv/local). If it really is the directory to sync, run `wp move` from a directory holding it (a wp-cli.yml sets the root of the project).", fn() => $this->run_sync( Direction::Pull ) );

		$this->assertSame( [], $this->reporter->events() );
		foreach ( $this->executor->lines() as $line ) {
			$this->assertStringNotContainsString( 'rsync', $line );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function root_paths_provider(): array {
		return [
			'the root'                 => [ '/srv/local' ],
			'a trailing slash'         => [ '/srv/local/' ],
			'upload_path set to a dot' => [ '/srv/local/.' ],
			'back to the root'         => [ '/srv/local/wp-content/..' ],
			'repeated slashes'         => [ '//srv//local//' ],
		];
	}

	/**
	 * @dataProvider root_paths_provider
	 */
	#[DataProvider( 'root_paths_provider' )]
	public function test_a_pull_never_mirrors_the_root_of_the_project( string $path ): void {
		$this->executor->answer( '@local', 'wp_get_upload_dir', $path );

		$this->assert_error( "The upload path of @local is {$path}, a pull will not mirror it, deleting what the source does not have: it is the root of the project (/srv/local).", fn() => $this->run_sync( Direction::Pull ) );
		$this->assertSame( [], $this->reporter->events() );
	}

	public function test_a_pull_never_mirrors_a_wordpress_install(): void {
		$root = $this->project();
		mkdir( "{$root}/web/wp", 0777, true );
		touch( "{$root}/web/wp/wp-load.php" );
		touch( "{$root}/web/wp-config.php" );

		$this->assert_error( "The upload path of @local is {$root}/web/wp, a pull will not mirror it, deleting what the source does not have: it holds a WordPress install (wp-load.php).", fn() => $this->pull_into( $root, "{$root}/web/wp" ) );
		// The first answer scripted wins: a new executor for another path.
		$this->executor = new RecordingExecutor();
		$this->assert_error( "The upload path of @local is {$root}/web/wp/.., a pull will not mirror it, deleting what the source does not have: it holds a WordPress install (wp-config.php).", fn() => $this->pull_into( $root, "{$root}/web/wp/.." ) );
	}

	public function test_a_pull_never_goes_up_from_a_link(): void {
		$root    = $this->project();
		$outside = $this->project();
		mkdir( "{$outside}/plugin" );
		mkdir( "{$root}/plugins" );
		symlink( "{$outside}/plugin", "{$root}/plugins/linked" );

		// Lexically inside the project, but rsync would empty $outside.
		$this->assert_error( "The upload path of @local is {$root}/plugins/linked/../uploads, a pull will not mirror it, deleting what the source does not have: it goes up from the link {$root}/plugins/linked with `..`, which rsync follows to where the link points. Write the path without `..` after a link.", fn() => $this->pull_into( $root, "{$root}/plugins/linked/../uploads" ) );
	}

	public function test_a_linked_directory_inside_the_project_is_pulled(): void {
		$root   = $this->project();
		$shared = $this->project();
		mkdir( "{$root}/wp-content" );
		symlink( $shared, "{$root}/wp-content/uploads" );

		$this->pull_into( $root, "{$root}/wp-content/uploads" );

		$this->assertSame( [ 'step @local Pull uploads from @prod' ], $this->reporter->events() );
	}

	public function test_a_pull_never_mirrors_a_directory_holding_the_backups(): void {
		$this->executor->answer( '@local', 'wp_get_upload_dir', '/srv/local/wp-content/uploads' );

		$this->assert_error( 'The upload path of @local is /srv/local/wp-content/uploads, a pull will not mirror it, deleting what the source does not have: it holds the backups directory (/srv/local/wp-content/uploads/backups).', fn() => $this->pull_into( '/srv/local', '/srv/local/wp-content/uploads', '/srv/local/wp-content/uploads/backups' ) );

		// Next to it is fine.
		$this->executor = new RecordingExecutor();
		$this->pull_into( '/srv/local', '/srv/local/wp-content/uploads', '/srv/local/.wp-move/backups' );
		$this->assertSame( [ 'step @local Pull uploads from @prod' ], $this->reporter->events() );
	}

	public function test_a_directory_inside_the_project_written_with_dot_dots_is_pulled(): void {
		$this->executor->answer( '@local', 'wp_get_upload_dir', '/srv/local/web/wp/../app/uploads' );

		$this->run_sync( Direction::Pull );

		$this->assertSame( [ 'step @local Pull uploads from @prod' ], $this->reporter->events() );
	}

	public function test_a_push_reads_from_wherever_the_local_directory_is(): void {
		$this->executor->answer( '@local', 'wp_get_upload_dir', '/home/developer/shared/uploads' );

		$this->run_sync( Direction::Push );

		$this->assertSame( [ 'step @local Push uploads to @prod' ], $this->reporter->events() );
	}

	public function test_the_database_is_not_a_directory(): void {
		$this->expectException( LogicException::class );

		new DirectorySync( Content::Database, $this->reporter, new Rsync(), false );
	}

	private function run_content_sync( Content $content, Direction $direction, bool $dry_run = false, ?Executor $executor = null ): void {
		// After the failures a test scripted: the first matching rule wins.
		$expression = (string) $content->path_expression();
		$this->executor->answer( '@local', $expression, "/srv/local/{$content->label()}\n" )->answer( '@prod', $expression, "/srv/remote/{$content->label()}" );

		$executor ??= $this->executor;
		$transfer   = new Transfer(
			$direction,
			new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $executor ),
			new Installation( new Stage( '@prod', '/srv/remote', new SshConnection( 'example.com', 'deploy' ) ), $executor )
		);

		( new DirectorySync( $content, $this->reporter, new Rsync(), $dry_run ) )->run( $transfer );
	}

	private function pull_into( string $root, string $path, ?string $backups_directory = null ): void {
		$this->executor->answer( '@local', 'wp_get_upload_dir', $path )->answer( '@prod', 'wp_get_upload_dir', '/srv/remote/uploads' );
		$transfer = new Transfer(
			Direction::Pull,
			new Installation( new Stage( '@local', $root, new LocalConnection(), current: true ), $this->executor ),
			new Installation( new Stage( '@prod', '/srv/remote', new SshConnection( 'example.com', 'deploy' ) ), $this->executor )
		);

		( new DirectorySync( Content::Uploads, $this->reporter, new Rsync(), false, $backups_directory ) )->run( $transfer );
	}

	/**
	 * An empty directory, removed after the test
	 */
	private function project(): string {
		$directory = sys_get_temp_dir() . '/wp-move-project-' . bin2hex( random_bytes( 4 ) );
		mkdir( $directory );
		$this->directories[] = $directory;

		return $directory;
	}

	private function run_sync( Direction $direction, bool $dry_run = false, ?Executor $executor = null ): void {
		( new DirectorySync( Content::Uploads, $this->reporter, new Rsync(), $dry_run ) )->run( $this->transfer( $direction, $executor ?? $this->executor ) );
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
