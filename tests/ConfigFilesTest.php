<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\WpCli\ConfigFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_CLI\Runner;

/**
 * The `move` key of an alias, read again from the WP-CLI configuration files.
 */
final class ConfigFilesTest extends TestCase {

	private const STAGING_HOOKS = "  move:\n    hooks:\n      push:\n        after:\n          - wp option update blog_public 0\n";

	/**
	 * A directory holding the configuration files, removed after each test.
	 */
	private string $directory;

	protected function setUp(): void {
		$this->directory = (string) realpath( sys_get_temp_dir() ) . '/wp-move-config-' . bin2hex( random_bytes( 4 ) );
		mkdir( "{$this->directory}/global", 0777, true );
	}

	protected function tearDown(): void {
		foreach ( [ "{$this->directory}/global", $this->directory ] as $directory ) {
			foreach ( scandir( $directory ) ?: [] as $file_name ) {
				if ( is_file( "{$directory}/{$file_name}" ) ) {
					unlink( "{$directory}/{$file_name}" );
				}
			}
		}
		rmdir( "{$this->directory}/global" );
		rmdir( $this->directory );
	}

	public function test_an_alias_of_the_project_file(): void {
		$project = $this->write( 'wp-cli.yml', "path: web\n@staging:\n  ssh: deploy@staging.example.com/var/www/html\n" . self::STAGING_HOOKS );

		$this->assertSame(
			[ 'hooks' => [ 'push' => [ 'after' => [ 'wp option update blog_public 0' ] ] ] ],
			( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' )
		);
	}

	public function test_an_alias_of_the_global_file(): void {
		$global  = $this->write( 'global/config.yml', "@staging:\n  ssh: staging/var/www\n  move:\n    hooks: []\n" );
		$project = $this->write( 'wp-cli.yml', "@prod:\n  ssh: prod/var/www\n" );

		$this->assertSame( [ 'hooks' => [] ], ( new ConfigFiles( [ $global, $project ] ) )->get_alias_settings( '@staging' ) );
	}

	public function test_the_last_definition_of_an_alias_wins_entirely(): void {
		$global  = $this->write( 'global/config.yml', "@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );
		$project = $this->write( 'wp-cli.yml', "@staging:\n  ssh: staging/srv/www\n" );

		$files = new ConfigFiles( [ $global, $project ] );

		$this->assertNull( $files->get_alias_settings( '@staging' ) );
	}

	public function test_a_later_definition_replaces_the_move_key(): void {
		$global  = $this->write( 'global/config.yml', "@staging:\n  ssh: staging/var/www\n  move:\n    hooks:\n      pull:\n        after:\n          - wp a\n" );
		$project = $this->write( 'wp-cli.yml', "@staging:\n  ssh: staging/srv/www\n  move:\n    hooks:\n      push:\n        before:\n          - wp b\n" );

		$this->assertSame(
			[ 'hooks' => [ 'push' => [ 'before' => [ 'wp b' ] ] ] ],
			( new ConfigFiles( [ $global, $project ] ) )->get_alias_settings( '@staging' )
		);
	}

	public function test_an_alias_of_a_file_inherited_with_a_relative_path(): void {
		$this->write( 'global/config.yml', "@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );
		$project = $this->write( 'wp-cli.yml', "_:\n  inherit: global/config.yml\n@prod:\n  ssh: prod/var/www\n" );

		$this->assertSame(
			[ 'hooks' => [ 'push' => [ 'after' => [ 'wp option update blog_public 0' ] ] ] ],
			( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' )
		);
	}

	public function test_an_alias_of_a_file_inherited_with_an_absolute_path(): void {
		$inherited = $this->write( 'global/config.yml', "@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );
		$project   = $this->write( 'wp-cli.yml', "_:\n  inherit: {$inherited}\n" );

		$this->assertSame(
			[ 'hooks' => [ 'push' => [ 'after' => [ 'wp option update blog_public 0' ] ] ] ],
			( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' )
		);
	}

	public function test_the_inheriting_file_wins_over_the_inherited_one(): void {
		$this->write( 'global/config.yml', "@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );
		$project = $this->write( 'wp-cli.yml', "_:\n  inherit: global/config.yml\n@staging:\n  ssh: staging/srv/www\n" );

		$this->assertNull( ( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' ) );
	}

	public function test_an_inheritance_cycle_is_read_once(): void {
		$this->write( 'global/config.yml', "_:\n  inherit: ../wp-cli.yml\n@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );
		$project = $this->write( 'wp-cli.yml', "_:\n  inherit: global/config.yml\n@prod:\n  ssh: prod/var/www\n" );

		$this->assertSame(
			[ 'hooks' => [ 'push' => [ 'after' => [ 'wp option update blog_public 0' ] ] ] ],
			( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' )
		);
	}

	public function test_a_missing_inherited_file_is_skipped(): void {
		$project = $this->write( 'wp-cli.yml', "_:\n  inherit: missing.yml\n@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );

		$this->assertSame(
			[ 'hooks' => [ 'push' => [ 'after' => [ 'wp option update blog_public 0' ] ] ] ],
			( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' )
		);
	}

	/**
	 * @dataProvider provide_aliases_maps
	 */
	#[DataProvider( 'provide_aliases_maps' )]
	public function test_an_alias_of_the_aliases_map( string $key ): void {
		// The hooks of the alias, two spaces deeper.
		$hooks   = (string) preg_replace( '/^/m', '  ', rtrim( self::STAGING_HOOKS ) );
		$project = $this->write( 'wp-cli.yml', "aliases:\n  {$key}:\n    ssh: staging/var/www\n{$hooks}\n" );

		$this->assertSame(
			[ 'hooks' => [ 'push' => [ 'after' => [ 'wp option update blog_public 0' ] ] ] ],
			( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' )
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function provide_aliases_maps(): array {
		return [
			'key with @'    => [ "'@staging'" ],
			'key without @' => [ 'staging' ],
		];
	}

	public function test_an_alias_name_without_at(): void {
		$project = $this->write( 'wp-cli.yml', "@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );

		$this->assertSame(
			[ 'hooks' => [ 'push' => [ 'after' => [ 'wp option update blog_public 0' ] ] ] ],
			( new ConfigFiles( [ $project ] ) )->get_alias_settings( 'staging' )
		);
	}

	public function test_a_root_key_without_at_is_not_an_alias(): void {
		$project = $this->write( 'wp-cli.yml', "staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );

		$this->assertNull( ( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' ) );
	}

	public function test_an_alias_without_move(): void {
		$project = $this->write( 'wp-cli.yml', "@staging:\n  ssh: staging/var/www\nmove:\n  backups:\n    path: ../backups\n" );

		$this->assertNull( ( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' ) );
	}

	public function test_an_unknown_alias(): void {
		$project = $this->write( 'wp-cli.yml', "@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );

		$this->assertNull( ( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@prod' ) );
	}

	public function test_a_missing_file_is_skipped(): void {
		$project = $this->write( 'wp-cli.yml', "@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS );

		$this->assertSame(
			[ 'hooks' => [ 'push' => [ 'after' => [ 'wp option update blog_public 0' ] ] ] ],
			( new ConfigFiles( [ $project, "{$this->directory}/wp-cli.local.yml" ] ) )->get_alias_settings( '@staging' )
		);
	}

	public function test_an_empty_file(): void {
		$project = $this->write( 'wp-cli.yml', '' );

		$this->assertNull( ( new ConfigFiles( [ $project ] ) )->get_alias_settings( '@staging' ) );
	}

	public function test_no_file(): void {
		$this->assertNull( ( new ConfigFiles( [] ) )->get_alias_settings( '@staging' ) );
	}

	public function test_the_files_of_the_runner_global_first(): void {
		$global = $this->write( 'global/config.yml', "@staging:\n  ssh: staging/var/www\n" . self::STAGING_HOOKS . "@prod:\n  ssh: prod/var/www\n  move:\n    hooks: []\n" );
		$this->write( 'wp-cli.yml', "@staging:\n  ssh: staging/srv/www\n" );

		$previous_directory   = (string) getcwd();
		$previous_config_path = getenv( 'WP_CLI_CONFIG_PATH' );
		chdir( $this->directory );
		putenv( "WP_CLI_CONFIG_PATH={$global}" );

		try {
			// Not initialized: no system file on WP-CLI 3 either.
			$files = ConfigFiles::from_runner( new Runner() );
		} finally {
			chdir( $previous_directory );
			putenv( false === $previous_config_path ? 'WP_CLI_CONFIG_PATH' : "WP_CLI_CONFIG_PATH={$previous_config_path}" );
		}

		$this->assertNull( $files->get_alias_settings( '@staging' ) );
		$this->assertSame( [ 'hooks' => [] ], $files->get_alias_settings( '@prod' ) );
	}

	private function write( string $file_name, string $content ): string {
		$path = "{$this->directory}/{$file_name}";
		file_put_contents( $path, $content );

		return $path;
	}
}
