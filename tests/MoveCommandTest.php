<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Model\Alias;
use n5s\WpCliMove\MoveCommand;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\WpCli\WpCliConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use WP_CLI;
use WP_CLI\Loggers\Execution;

/**
 * Unit tests for MoveCommand.
 */
final class MoveCommandTest extends TestCase {

	public function test_normalize_aliases_keeps_wp_cli_2_aliases(): void {
		// WP-CLI 2.x keys aliases and group members with their `@` prefix.
		$aliases = [
			'@all'     => 'Run command against every registered alias.',
			'@staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
			'@group'   => [ '@staging', '@prod' ],
		];

		$this->assertSame( $aliases, MoveCommand::normalize_aliases( $aliases ) );
	}

	public function test_normalize_aliases_prefixes_wp_cli_3_aliases(): void {
		// WP-CLI 3.x strips the `@` prefix from keys and group members.
		$this->assertSame(
			[
				'@all'     => 'Run command against every registered alias.',
				'@staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
				'@group'   => [ '@staging', '@prod' ],
			],
			MoveCommand::normalize_aliases(
				[
					'all'     => 'Run command against every registered alias.',
					'staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
					'group'   => [ 'staging', 'prod' ],
				]
			)
		);
	}

	/**
	 * @return iterable<string, array{array<mixed>|string, bool}>
	 */
	public static function alias_group_provider(): iterable {
		yield 'group' => [ [ '@staging', '@prod' ], true ];
		yield 'alias' => [ [ 'ssh' => 'deploy@example.com/var/www' ], false ];
		// Regression: WP-CLI 3 keeps list settings, they used to reach preg_match().
		yield 'alias with ssh-args' => [
			[
				'ssh'      => 'deploy@example.com/var/www',
				'ssh-args' => [ '-oStrictHostKeyChecking=no' ],
			],
			false,
		];
		yield 'empty alias' => [ [], false ];
		yield '@all description' => [ 'Run command against every registered alias.', false ];
	}

	/**
	 * @dataProvider alias_group_provider
	 *
	 * @param array<mixed>|string $config
	 */
	#[DataProvider( 'alias_group_provider' )]
	public function test_is_alias_group( array|string $config, bool $expected ): void {
		$this->assertSame( $expected, MoveCommand::is_alias_group( $config ) );
	}

	/**
	 * @return iterable<string, array{string|null, list<string>, string}>
	 */
	public static function replace_provider(): iterable {
		// Regression: single sites were limited to the tables registered on
		// $wpdb, missing plugin tables such as Yoast indexables.
		yield 'single site' => [
			null,
			[],
			"wp search-replace 'https://example.org' 'https://example.test' --all-tables-with-prefix",
		];
		yield 'multisite' => [
			'https://example.org',
			[],
			"wp search-replace 'https://example.org' 'https://example.test' --url='https://example.org' --all-tables-with-prefix",
		];
		yield 'explicit tables' => [
			'https://example.org',
			[ 'wp_blogs', 'wp_site' ],
			"wp search-replace 'https://example.org' 'https://example.test' 'wp_blogs' 'wp_site' --url='https://example.org'",
		];
	}

	/**
	 * @dataProvider replace_provider
	 *
	 * @param list<string> $tables
	 */
	#[DataProvider( 'replace_provider' )]
	public function test_replace_covers_every_prefixed_table( ?string $url, array $tables, string $expected ): void {
		$executor = new RecordingExecutor();
		$local    = new Alias( name: '@local', path: sys_get_temp_dir(), executor: $executor, connection: new LocalConnection() );
		$remote   = new Alias( name: '@prod', path: '/var/www/html', executor: $executor, connection: new SshConnection( 'example.com' ) );

		( new ReflectionMethod( MoveCommand::class, 'replace' ) )->invoke( new MoveCommand(), $local, $remote, 'https://example.org', 'https://example.test', $url, $tables );

		$this->assertSame( [ "@local {$expected}" ], $executor->lines() );
	}

	public function test_uploads_cannot_be_synced_with_a_container(): void {
		$logger = new Execution();
		WP_CLI::set_logger( $logger );

		$executor = ( new RecordingExecutor() )
			->answer( '@local', 'wp_get_upload_dir', '/srv/local/uploads' )
			->answer( '@docker', 'wp_get_upload_dir', '/var/www/html/uploads' );
		$local    = new Alias( name: '@local', path: sys_get_temp_dir(), executor: $executor, connection: new LocalConnection() );
		$docker   = new Alias(
			name: '@docker',
			path: '/var/www/html',
			executor: $executor,
			connection: new WpCliConnection(
				[
					'scheme' => 'docker',
					'host'   => 'wordpress',
				],
				'/var/www/html'
			)
		);

		try {
			( new ReflectionMethod( MoveCommand::class, 'sync_uploads' ) )->invoke( new MoveCommand(), $local, $docker );
			$this->fail( 'Uploads cannot be synced with a container.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Uploads can only be synced over SSH, alias @docker uses docker.', $e->getMessage() );
		}

		// Refused once the section is announced, like 0.2.0.
		$this->assertStringContainsString( 'Pushing uploads to @docker', $logger->stdout );
	}

	public function test_single_site_needs_one_replacement(): void {
		$this->assertSame(
			[ self::replacement( 'https://example.org', 'https://example.test', null ) ],
			MoveCommand::get_url_replacements( 'https://example.org', 'https://example.test', null, fn(): string => $this->fail( 'No prefix needed' ) )
		);
	}

	public function test_multisite_on_the_same_domain_only_replaces_the_main_url(): void {
		// Subdirectory sites contain the main URL.
		$this->assertSame(
			[ self::replacement( 'http://example.org', 'https://example.org', 'http://example.org' ) ],
			MoveCommand::get_url_replacements( 'http://example.org', 'https://example.org', [ 'http://example.org/', 'http://example.org/en/' ], fn(): string => $this->fail( 'No prefix needed' ) )
		);
	}

	public function test_subdomain_sites_are_replaced_across_the_whole_network(): void {
		// Regression: each subdomain pair bootstrapped its own site, whose
		// prefix (wp_2_) limited it to that site's tables. Links to a subsite
		// from the main site content were left untouched.
		$this->assertSame(
			[
				self::replacement( 'https://example.org', 'https://example.test', 'https://example.org' ),
				self::replacement( 'https://en.example.org', 'https://en.example.test', 'https://example.org' ),
				self::replacement( 'example.org', 'example.test', 'https://example.org', [ 'wp_blogs', 'wp_site' ] ),
			],
			MoveCommand::get_url_replacements(
				'https://example.org',
				'https://example.test',
				[ 'https://example.org/', 'https://en.example.org/', 'https://mapped.example.com/' ],
				fn(): string => 'wp_'
			)
		);
	}

	/**
	 * @param list<string> $tables
	 * @return array{search: string, replace: string, url: string|null, tables: list<string>}
	 */
	private static function replacement( string $search, string $replace, ?string $url, array $tables = [] ): array {
		return [
			'search'  => $search,
			'replace' => $replace,
			'url'     => $url,
			'tables'  => $tables,
		];
	}

	public function test_normalize_aliases_leaves_alias_config_values_untouched(): void {
		$config = [
			'path' => '/var/www',
			'url'  => 'https://example.com',
		];

		$this->assertSame( [ '@local' => $config ], MoveCommand::normalize_aliases( [ 'local' => $config ] ) );
	}
}
