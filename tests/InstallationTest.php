<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\CommandKind;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Installation.
 */
final class InstallationTest extends TestCase {

	public function test_the_alias_url_setting_wins_over_the_fallback(): void {
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ), 'https://example.org' ), new RecordingExecutor() );

		$this->assertSame( 'https://example.org', $installation->home_url( 'https://example.test' ) );
	}

	public function test_a_trailing_slash_is_removed_from_the_home_url(): void {
		$executor     = new RecordingExecutor();
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ), 'https://example.org/' ), $executor );

		$this->assertSame( 'https://example.org', $installation->home_url() );
		$this->assertSame( [], $executor->lines() );
	}

	public function test_an_invalid_home_url_falls_back_to_the_next_source(): void {
		// `url: example.org` is valid for WP-CLI, WP_HOME built from HTTP_HOST reads `http://`.
		$executor     = ( new RecordingExecutor() )
			->answer( '@prod', 'config get WP_HOME', "http://\n" )
			->answer( '@prod', 'option get home', "https://example.org/\n" );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ), 'example.org' ), $executor );

		$this->assertSame( 'https://example.org', $installation->home_url() );
		$this->assertSame( [ '@prod wp config get WP_HOME', '@prod wp option get home' ], $executor->lines() );
	}

	public function test_the_fallback_is_normalized_too(): void {
		$executor     = ( new RecordingExecutor() )->fail( '@local', 'option get home' );
		$installation = new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), 'http://', true ), $executor );

		$this->assertSame( 'https://example.test', $installation->home_url( 'https://example.test/' ) );
	}

	public function test_no_valid_home_url_is_an_error_naming_the_last_value_refused(): void {
		$executor     = ( new RecordingExecutor() )
			->answer( '@prod', 'config get WP_HOME', "http://\n" )
			->answer( '@prod', 'option get home', "\xEF\xBB\xBFhttps://example.org" );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ), 'example.org' ), $executor );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( "Could not read the home URL of @prod. If WordPress is not installed there yet, set it with the `url` setting of the alias. The last value read, \"\xEF\xBB\xBFhttps://example.org\", is not a home URL: one line, with an http or https scheme and a host, without query or fragment." );

		$installation->home_url();
	}

	public function test_no_home_url_at_all_is_an_error(): void {
		$executor     = ( new RecordingExecutor() )->fail( '@prod', 'config get WP_HOME' )->answer( '@prod', 'option get home', '' );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		try {
			$installation->home_url();
			$this->fail( 'No home URL should be an error.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Could not read the home URL of @prod. If WordPress is not installed there yet, set it with the `url` setting of the alias.', $e->getMessage() );
		}

		$this->assertSame( [ '@prod wp config get WP_HOME', '@prod wp option get home' ], $executor->lines() );
	}

	public function test_the_sites_of_a_multisite_are_listed(): void {
		$executor     = ( new RecordingExecutor() )->answer( '@prod', 'site list', '["https://example.org/","https://en.example.org/"]' );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->assertSame( [ 'https://example.org', 'https://en.example.org' ], $installation->site_urls() );
		$this->assertSame( Effect::Read, $executor->commands()[0]->effect );
	}

	public function test_a_site_url_that_is_not_a_plain_url_is_refused(): void {
		$executor     = ( new RecordingExecutor() )->answer( '@prod', 'site list', '["https://example.org/","http://--exec=phpinfo();/"]' );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Could not read the sites of @prod: `wp site list` printed http://--exec=phpinfo();/, not a plain http(s) URL.' );
		$installation->site_urls();
	}

	public function test_a_single_site_is_told_by_wp_cli(): void {
		$executor     = ( new RecordingExecutor() )->fail( '@prod', 'site list', 'Error: This is not a multisite installation.' );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->assertNull( $installation->site_urls() );
	}

	public function test_a_site_list_with_something_printed_around_it_is_an_error(): void {
		$executor     = ( new RecordingExecutor() )->answer( '@prod', 'site list', 'Loading the plugin...["https://example.org/","https://en.example.org/"]' );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Could not read the sites of @prod: `wp site list` did not print a list.' );

		$installation->site_urls();
	}

	public function test_a_site_list_that_gets_no_answer_is_an_error(): void {
		$executor     = ( new RecordingExecutor() )->fail( '@prod', 'site list', 'ssh: connect to host example.com port 22: Operation timed out', 255 );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->expectException( ProcessFailedException::class );

		$installation->site_urls();
	}

	public function test_the_table_prefix_is_read_from_wordpress(): void {
		$executor     = ( new RecordingExecutor() )->answer( '@prod', 'db prefix', "wp_\n" );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->assertSame( 'wp_', $installation->base_prefix() );
		$this->assertSame( Effect::Read, $executor->commands()[0]->effect );
	}

	public function test_an_empty_table_prefix_is_an_error(): void {
		$executor     = ( new RecordingExecutor() )->answer( '@prod', 'db prefix', '' );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Could not read the table prefix of @prod, `wp db prefix` printed nothing (a `quiet: true` setting in a wp-cli.yml it reads would do that).' );

		$installation->base_prefix();
	}

	public function test_a_table_prefix_that_would_be_an_option_is_an_error(): void {
		$executor     = ( new RecordingExecutor() )->answer( '@prod', 'db prefix', '--export=/tmp/x/' );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Could not read the table prefix of @prod, `wp db prefix` printed "--export=/tmp/x/": a prefix holds only letters, digits and underscores.' );

		$installation->base_prefix();
	}

	public function test_the_path_of_a_directory_is_read_from_wordpress(): void {
		$executor     = ( new RecordingExecutor() )->answer( '@prod', 'wp_get_upload_dir', "/var/www/html/wp-content/uploads\n" );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->assertSame( '/var/www/html/wp-content/uploads', $installation->directory_path( "wp_get_upload_dir()['basedir'] ?? ''", 'upload path' ) );
		// The command of 0.x, byte for byte.
		$this->assertSame( [ '@prod wp eval "echo wp_get_upload_dir()[\'basedir\'] ?? \'\';"' ], $executor->lines() );
		$this->assertSame( Effect::Read, $executor->commands()[0]->effect );
	}

	public function test_a_directory_path_is_null_when_it_cannot_be_read(): void {
		$executor     = ( new RecordingExecutor() )->fail( '@prod', 'WP_PLUGIN_DIR' )->answer( '@prod', 'WP_LANG_DIR', "\n" );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->assertNull( $installation->directory_path( 'WP_PLUGIN_DIR', 'plugins directory' ) );
		$this->assertNull( $installation->directory_path( 'WP_LANG_DIR', 'languages directory' ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function paths_that_are_not_absolute(): array {
		return [
			'relative'                  => [ 'wp-content/plugins' ],
			'a warning before the path' => [ "Warning: Undefined variable \$x\n/var/www/html/wp-content/plugins" ],
			'a warning alone'           => [ 'PHP Deprecated: something is deprecated' ],
		];
	}

	/**
	 * @dataProvider paths_that_are_not_absolute
	 */
	#[DataProvider( 'paths_that_are_not_absolute' )]
	public function test_a_directory_path_that_is_not_absolute_is_an_error( string $stdout ): void {
		$executor     = ( new RecordingExecutor() )->answer( '@prod', 'WP_PLUGIN_DIR', $stdout );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( sprintf( 'Could not read the plugins directory of @prod: "%s" is not an absolute path.', $stdout ) );

		$installation->directory_path( 'WP_PLUGIN_DIR', 'plugins directory' );
	}

	public function test_a_directory_is_looked_for_on_the_stage(): void {
		$executor     = ( new RecordingExecutor() )->fail( '@prod', 'mu-plugins' );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ) ), $executor );

		$this->assertTrue( $installation->has_directory( '/var/www/html/wp-content/plugins' ) );
		$this->assertFalse( $installation->has_directory( '/var/www/html/wp-content/mu-plugins' ) );
		$this->assertSame(
			[
				"@prod ssh -T -q 'deploy@example.com' 'test -d '\\''/var/www/html/wp-content/plugins'\\'''",
				"@prod ssh -T -q 'deploy@example.com' 'test -d '\\''/var/www/html/wp-content/mu-plugins'\\'''",
			],
			$executor->lines()
		);
		$this->assertSame( CommandKind::Raw, $executor->commands()[0]->kind );
		$this->assertSame( Effect::Read, $executor->commands()[0]->effect );
	}

	public function test_a_directory_check_that_gets_no_answer_is_an_error(): void {
		// 255: ssh could not connect, which says nothing about the directory.
		$executor     = ( new RecordingExecutor() )->fail( '@prod', 'mu-plugins', 'ssh: connect to host example.com port 22: Connection refused', 255 );
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ) ), $executor );

		$this->expectException( ProcessFailedException::class );

		$installation->has_directory( '/var/www/html/wp-content/mu-plugins' );
	}

	public function test_a_file_that_may_not_exist_is_removed_without_failing(): void {
		$executor     = new RecordingExecutor();
		$installation = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ) ), $executor );

		$installation->remove( '/var/www/html/dump.sql', true );

		$this->assertSame( [ "@prod ssh -T -q 'deploy@example.com' 'rm -f '\\''/var/www/html/dump.sql'\\'''" ], $executor->lines() );
	}

	public function test_a_file_is_removed_on_the_stage(): void {
		$executor     = new RecordingExecutor();
		$installation = new Installation( new Stage( '@prod', '/var/www/html/', new SshConnection( 'example.com', 'deploy' ) ), $executor );

		$installation->remove( $installation->path_to( 'dump.sql' ) );

		$this->assertSame( [ "@prod ssh -T -q 'deploy@example.com' 'rm '\\''/var/www/html/dump.sql'\\'''" ], $executor->lines() );
		$this->assertTrue( $executor->commands()[0]->remote );
	}

	public function test_a_shell_command_runs_from_the_root_of_a_remote_stage(): void {
		$executor     = new RecordingExecutor();
		$installation = new Installation( new Stage( '@prod', "/var/www/it's/", new SshConnection( 'example.com', 'deploy' ) ), $executor );

		$installation->shell( 'npm run build && echo "done"' );

		$this->assertSame( [ "@prod ssh -T -q 'deploy@example.com' 'cd '\\''/var/www/it'\\''\\'\\'''\\''s'\\'' || exit; npm run build && echo \"done\"'" ], $executor->lines() );
		$this->assertSame( CommandKind::Raw, $executor->commands()[0]->kind );
		$this->assertTrue( $executor->commands()[0]->remote );
		$this->assertSame( Effect::Write, $executor->commands()[0]->effect );
	}

	public function test_a_shell_command_runs_from_the_root_of_the_running_install(): void {
		$executor     = new RecordingExecutor();
		$installation = new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $executor );

		$installation->shell( 'ls | wc -l', Effect::Read );

		$this->assertSame( [ "@local cd '/srv/local' || exit; ls | wc -l" ], $executor->lines() );
		$this->assertFalse( $executor->commands()[0]->remote );
		$this->assertSame( Effect::Read, $executor->commands()[0]->effect );
	}

	public function test_the_running_install_needs_no_alias(): void {
		$executor     = ( new RecordingExecutor() )->answer( '@local', 'option get home', "https://example.test\n" );
		$installation = new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $executor );

		$this->assertSame( 'https://example.test', $installation->home_url() );
		$installation->remove( '/srv/local/dump.sql' );

		// WP_HOME is not asked for: it is the `url` of the local stage when set.
		$this->assertSame( [ '@local wp option get home', "@local rm '/srv/local/dump.sql'" ], $executor->lines() );
		$this->assertFalse( $executor->commands()[0]->remote );
		$this->assertFalse( $executor->commands()[1]->remote );
	}

	public function test_another_install_on_this_machine_is_reached_through_its_alias(): void {
		// A path-only alias: no ssh, but its `wp` commands must not run in the
		// install `wp move` runs in.
		$executor     = ( new RecordingExecutor() )->answer( '@twin', 'config get WP_HOME', "https://twin.example.test\n" );
		$installation = new Installation( new Stage( '@twin', '/srv/twin', new LocalConnection() ), $executor );

		$this->assertSame( 'https://twin.example.test', $installation->home_url() );
		$installation->remove( '/srv/twin/dump.sql' );

		$this->assertSame( [ '@twin wp config get WP_HOME', "@twin rm '/srv/twin/dump.sql'" ], $executor->lines() );

		[ $read, $removal ] = $executor->commands();
		$this->assertSame( CommandKind::Wp, $read->kind );
		$this->assertTrue( $read->remote );
		$this->assertTrue( $removal->remote );
	}
}
