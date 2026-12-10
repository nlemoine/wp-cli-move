<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Database\Database;
use n5s\WpCliMove\Database\Dump;
use n5s\WpCliMove\Database\IncompleteDumpException;
use n5s\WpCliMove\Database\UrlReplacement;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\SshOptions;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\WpCli\WpCliExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Database.
 */
final class DatabaseTest extends TestCase {

	private const EXPORT = "wp db export --add-drop-table --no-tablespaces='true' --single-transaction --quick --lock-tables='false' --compact='false' --comments='true' -";

	private RecordingExecutor $executor;

	private Installation $local;

	private Installation $remote;

	protected function setUp(): void {
		$this->executor = new RecordingExecutor();
		$this->local    = new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $this->executor );
		$this->remote   = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ) ), $this->executor );
	}

	/**
	 * @return iterable<string, array{string, string, bool, bool, string}>
	 */
	public static function export_provider(): iterable {
		// The five exports of a sync, 0.2.0 command lines.
		yield 'local target, plain dump (pull transfer, push safety dump)' => [
			'local',
			'/srv/local/dump.sql',
			false,
			false,
			" > '/srv/local/dump.sql'",
		];
		yield 'local target, compressed dump (backup)' => [
			'local',
			'/srv/local/prod-backup.sql.gz',
			true,
			false,
			" > '/srv/local/prod-backup.sql' && gzip -9 '/srv/local/prod-backup.sql'",
		];
		yield 'remote target, plain transfer (push with --no-compress)' => [
			'remote',
			'/var/www/html/dump.sql',
			false,
			false,
			" | ssh -T -q 'deploy@example.com' 'cat > '\\''/var/www/html/dump.sql'\\'''",
		];
		yield 'remote target, compressed transfer (push)' => [
			'remote',
			'/var/www/html/dump.sql',
			false,
			true,
			" | gzip -9 | ssh -T -q 'deploy@example.com' 'gzip -d > '\\''/var/www/html/dump.sql'\\'''",
		];
		// Not used by a sync yet: written on the stage, then gzipped there.
		yield 'remote target, compressed dump' => [
			'remote',
			'/var/www/html/dump.sql.gz',
			true,
			true,
			" | gzip -9 | ssh -T -q 'deploy@example.com' 'gzip -d > '\\''/var/www/html/dump.sql'\\''' && ssh -T -q 'deploy@example.com' 'gzip -9 '\\''/var/www/html/dump.sql'\\'''",
		];
		// Nothing travels.
		yield 'local target, compressed transfer' => [
			'local',
			'/srv/local/dump.sql',
			false,
			true,
			" > '/srv/local/dump.sql'",
		];
	}

	/**
	 * @dataProvider export_provider
	 */
	#[DataProvider( 'export_provider' )]
	public function test_export( string $target, string $path, bool $compressed, bool $compress_transfer, string $expected ): void {
		$source = 'local' === $target ? $this->remote : $this->local;

		( new Database( $source ) )->export( 'local' === $target ? $this->local : $this->remote, new Dump( $path, $compressed ), $compress_transfer );

		$this->assertSame( [ "{$source->stage->name} " . self::EXPORT . $expected ], $this->executor->lines() );
		$this->assertSame( Effect::Write, $this->executor->commands()[0]->effect );
	}

	public function test_export_keeps_percent_signs_of_the_ssh_options(): void {
		// Regression: the SSH command used to be part of a sprintf() format.
		$connection = new SshConnection( 'example.com', 'deploy', new SshOptions( args: [ '-oControlPath=~/.ssh/cm-%r@%h:%p' ] ) );
		$remote     = new Installation( new Stage( '@prod', '/var/www/html', $connection ), $this->executor );

		( new Database( $this->local ) )->export( $remote, new Dump( '/var/www/html/dump.sql' ), true );

		$this->assertSame(
			[ '@local ' . self::EXPORT . ' | gzip -9 | ' . $connection->command( "gzip -d > '/var/www/html/dump.sql'" ) ],
			$this->executor->lines()
		);
		$this->assertStringContainsString( "'-oControlPath=~/.ssh/cm-%r@%h:%p'", $this->executor->lines()[0] );
	}

	public function test_import(): void {
		( new Database( $this->remote ) )->import( new Dump( '/var/www/html/dump-abc1234.sql' ) );

		$this->assertSame( [ "@prod wp db import '/var/www/html/dump-abc1234.sql'" ], $this->executor->lines() );
	}

	public function test_the_completeness_of_a_remote_dump_is_checked_on_the_remote(): void {
		( new Database( $this->remote ) )->assert_complete( new Dump( '/var/www/html/dump-abc1234.sql' ) );

		$this->assertSame( [ "@prod ssh -T -q 'deploy@example.com' 'tail -n 1 '\\''/var/www/html/dump-abc1234.sql'\\'' | grep -q '\\''^-- Dump completed'\\'''" ], $this->executor->lines() );
	}

	/**
	 * @return iterable<string, array{string|null, bool}>
	 */
	public static function dump_provider(): iterable {
		yield 'complete' => [ "-- MariaDB dump\nINSERT INTO `wp_options` VALUES (1);\n-- Dump completed on 2026-12-10 10:10:48\n", true ];
		yield 'complete, without the date (--skip-dump-date)' => [ "INSERT INTO `wp_options` VALUES (1);\n-- Dump completed\n", true ];
		yield 'cut short' => [ "-- MariaDB dump\nINSERT INTO `wp_options` VALUES (1),\n(2", false ];
		yield 'the line is not the last one' => [ "-- Dump completed on 2026-12-10 10:10:48\nINSERT INTO `wp_options` VALUES (1);\n", false ];
		yield 'empty' => [ '', false ];
		yield 'missing' => [ null, false ];
	}

	/**
	 * @dataProvider dump_provider
	 */
	#[DataProvider( 'dump_provider' )]
	public function test_a_dump_is_complete_when_its_last_line_says_so( ?string $contents, bool $complete ): void {
		$path = sys_get_temp_dir() . '/wp-move-dump-' . bin2hex( random_bytes( 4 ) ) . '.sql';
		if ( null !== $contents ) {
			file_put_contents( $path, $contents );
		}

		$installation = new Installation( new Stage( '@local', sys_get_temp_dir(), new LocalConnection(), current: true ), new WpCliExecutor() );

		try {
			( new Database( $installation ) )->assert_complete( new Dump( $path ) );
			$this->assertTrue( $complete, 'The dump should have been refused.' );
		} catch ( IncompleteDumpException $e ) {
			$this->assertFalse( $complete, $e->getMessage() );
			$this->assertStringStartsWith( 'The database dump ' . basename( $path ) . ' on @local is incomplete', $e->getMessage() );
		} finally {
			if ( null !== $contents ) {
				unlink( $path );
			}
		}
	}

	public function test_tables_lists_the_tables_matching_names_or_patterns(): void {
		$this->executor->answer( '@prod', 'db tables', "wp_actionscheduler_logs,wp_wc_sessions\n" );

		$this->assertSame( [ 'wp_actionscheduler_logs', 'wp_wc_sessions' ], ( new Database( $this->remote ) )->tables( [ '*_actionscheduler_logs', 'wp_wc_sessions' ] ) );
		$this->assertSame( [ "@prod wp db tables '*_actionscheduler_logs' 'wp_wc_sessions' --all-tables --format=csv" ], $this->executor->lines() );
		$this->assertSame( Effect::Read, $this->executor->commands()[0]->effect );
	}

	public function test_tables_asks_nothing_without_patterns(): void {
		$this->assertSame( [], ( new Database( $this->remote ) )->tables( [] ) );
		$this->assertSame( [], $this->executor->lines() );
	}

	public function test_no_matching_table_is_an_empty_list(): void {
		$this->executor->fail( '@prod', 'db tables', "Error: Couldn't find any tables matching: wp_missing" );

		$this->assertSame( [], ( new Database( $this->remote ) )->tables( [ 'wp_missing' ] ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function unexpected_tables_output_provider(): array {
		return [
			'printed by a plugin' => [ "Debug: loaded\nwp_actionscheduler_logs" ],
			'nothing'             => [ '' ],
			'a name with a quote' => [ "wp_logs'" ],
			'a byte order mark'   => [ "\xEF\xBB\xBFwp_logs" ],
		];
	}

	/**
	 * @dataProvider unexpected_tables_output_provider
	 */
	#[DataProvider( 'unexpected_tables_output_provider' )]
	public function test_tables_refuses_what_is_not_a_list_of_names( string $stdout ): void {
		$this->executor->answer( '@prod', 'db tables', $stdout );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Could not read the tables of @prod matching wp_logs: `wp db tables` printed' );
		( new Database( $this->remote ) )->tables( [ 'wp_logs' ] );
	}

	public function test_another_failure_of_tables_is_thrown(): void {
		$this->executor->fail( '@prod', 'db tables', 'ssh: connect to host example.com port 22: Operation timed out', 255 );

		$this->expectException( ProcessFailedException::class );
		( new Database( $this->remote ) )->tables( [ 'wp_logs' ] );
	}

	public function test_export_leaves_out_tables(): void {
		( new Database( $this->local ) )->export( $this->local, new Dump( '/srv/local/dump.sql' ), false, [ 'wp_actionscheduler_logs', 'wp_wc_sessions' ] );

		$this->assertSame( [ "@local wp db export --add-drop-table --no-tablespaces='true' --single-transaction --quick --lock-tables='false' --compact='false' --comments='true' --exclude_tables='wp_actionscheduler_logs,wp_wc_sessions' - > '/srv/local/dump.sql'" ], $this->executor->lines() );
	}

	/**
	 * @dataProvider provide_arguments_read_as_options
	 */
	#[DataProvider( 'provide_arguments_read_as_options' )]
	public function test_search_replace_refuses_an_argument_read_as_an_option( UrlReplacement $replacement ): void {
		try {
			( new Database( $this->local ) )->search_replace( $replacement );
			$this->fail( 'The search-replace should have been refused.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'WP-CLI would read it as an option.', $e->getMessage() );
		}

		$this->assertSame( [], $this->executor->lines() );
	}

	/**
	 * @return iterable<string, array{UrlReplacement}>
	 */
	public static function provide_arguments_read_as_options(): iterable {
		yield 'search' => [ new UrlReplacement( '--exec=phpinfo();', 'example.test', null, [ 'wp_blogs' ] ) ];
		yield 'replace' => [ new UrlReplacement( 'example.org', '--require=x.php', null, [ 'wp_blogs' ] ) ];
		yield 'table' => [ new UrlReplacement( 'example.org', 'example.test', null, [ '--export=wp-config.php' ] ) ];
	}

	public function test_create(): void {
		( new Database( $this->local ) )->create();

		$this->assertSame( [ '@local wp db create' ], $this->executor->lines() );
	}

	/**
	 * @return iterable<string, array{string|null, list<string>, string}>
	 */
	public static function search_replace_provider(): iterable {
		// Regression: single sites were limited to the tables registered on
		// $wpdb, missing plugin tables such as Yoast indexables.
		yield 'single site' => [
			null,
			[],
			"wp search-replace 'https://example.org' 'https://example.test' --all-tables-with-prefix --format=count",
		];
		yield 'multisite' => [
			'https://example.org',
			[],
			"wp search-replace 'https://example.org' 'https://example.test' --url='https://example.org' --all-tables-with-prefix --format=count",
		];
		yield 'explicit tables' => [
			'https://example.org',
			[ 'wp_blogs', 'wp_site' ],
			"wp search-replace 'https://example.org' 'https://example.test' 'wp_blogs' 'wp_site' --url='https://example.org' --format=count",
		];
	}

	/**
	 * @dataProvider search_replace_provider
	 *
	 * @param list<string> $tables
	 */
	#[DataProvider( 'search_replace_provider' )]
	public function test_search_replace_covers_every_prefixed_table( ?string $url, array $tables, string $expected ): void {
		( new Database( $this->local ) )->search_replace( new UrlReplacement( 'https://example.org', 'https://example.test', $url, $tables ) );

		$this->assertSame( [ "@local {$expected}" ], $this->executor->lines() );
	}

	/**
	 * @return iterable<string, array{string, int|null}>
	 */
	public static function replacement_count_provider(): iterable {
		yield 'some' => [ "8\n", 8 ];
		yield 'none' => [ "0\n", 0 ];
		// A dry run: the command is not run.
		yield 'nothing printed' => [ '', null ];
		yield 'something printed around the number' => [ "Deprecated: something\n8\n", null ];
	}

	/**
	 * @dataProvider replacement_count_provider
	 */
	#[DataProvider( 'replacement_count_provider' )]
	public function test_search_replace_tells_how_many_replacements_were_made( string $stdout, ?int $expected ): void {
		$this->executor->answer( '@local', 'search-replace', $stdout );

		$this->assertSame( $expected, ( new Database( $this->local ) )->search_replace( new UrlReplacement( 'https://example.org', 'https://example.test' ) ) );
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
		$this->assertSame( $expected, Database::is_unknown_database_error( $stderr ) );
	}

	public function test_an_existing_database_is_a_read(): void {
		$this->assertTrue( ( new Database( $this->remote ) )->exists() );
		$this->assertSame( [ '@prod wp db query "SELECT 1"' ], $this->executor->lines() );
		$this->assertSame( Effect::Read, $this->executor->commands()[0]->effect );
	}

	public function test_a_missing_database_does_not_exist(): void {
		$this->executor->fail( '@prod', 'db query', "ERROR 1049 (42000): Unknown database 'wp'" );

		$this->assertFalse( ( new Database( $this->remote ) )->exists() );
	}

	public function test_any_other_database_error_is_thrown(): void {
		$this->executor->fail( '@prod', 'db query', "ERROR 2002 (HY000): Can't connect to local server" );

		$this->expectException( ProcessFailedException::class );

		( new Database( $this->remote ) )->exists();
	}
}
