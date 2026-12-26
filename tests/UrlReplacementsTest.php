<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Database\UrlReplacement;
use n5s\WpCliMove\Database\UrlReplacements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_CLI;
use WP_CLI\Loggers\Execution;

/**
 * Unit tests for UrlReplacements.
 */
final class UrlReplacementsTest extends TestCase {

	public function test_single_site_needs_one_replacement(): void {
		$replacements = UrlReplacements::between( 'https://example.org', 'https://example.test', null, fn(): string => $this->fail( 'No prefix needed' ) );

		$this->assertEquals( [ new UrlReplacement( 'https://example.org', 'https://example.test', null ) ], $replacements->operations );
		$this->assertSame( [], $replacements->skipped );
	}

	public function test_subdirectory_sites_on_the_same_domain_only_need_the_main_url(): void {
		// Subdirectory sites contain the main URL.
		$replacements = UrlReplacements::between( 'http://example.org', 'https://example.org', [ 'http://example.org/', 'http://example.org/en/' ], fn(): string => $this->fail( 'No prefix needed' ) );

		$this->assertEquals( [ new UrlReplacement( 'http://example.org', 'https://example.org', 'http://example.org' ) ], $replacements->operations );
		$this->assertSame( [], $replacements->skipped );
	}

	public function test_scheme_change_on_the_same_domain_includes_subdomains(): void {
		$replacements = UrlReplacements::between(
			'http://example.org',
			'https://example.org',
			[ 'http://example.org/', 'http://en.example.org/', 'https://fr.example.org/', 'http://dev.example.org:8080/', 'http://mapped.example.com/' ],
			fn(): string => $this->fail( 'No prefix needed' )
		);

		$this->assertEquals(
			[
				new UrlReplacement( 'http://example.org', 'https://example.org', 'http://example.org' ),
				new UrlReplacement( 'http://en.example.org', 'https://en.example.org', 'http://example.org' ),
				new UrlReplacement( 'http://fr.example.org', 'https://fr.example.org', 'http://example.org' ),
			],
			$replacements->operations
		);
		$this->assertSame( [ 'http://mapped.example.com/' ], $replacements->skipped );
	}

	public function test_sites_on_the_port_of_the_network_are_replaced_on_the_same_domain(): void {
		$replacements = UrlReplacements::between(
			'http://example.org:8080',
			'https://example.org:8080',
			[ 'http://example.org:8080/', 'http://en.example.org:8080/', 'http://fr.example.org/' ],
			fn(): string => $this->fail( 'No prefix needed' )
		);

		$this->assertEquals(
			[
				new UrlReplacement( 'http://example.org:8080', 'https://example.org:8080', 'http://example.org:8080' ),
				new UrlReplacement( 'http://en.example.org:8080', 'https://en.example.org:8080', 'http://example.org:8080' ),
			],
			$replacements->operations
		);
	}

	public function test_a_site_on_its_own_port_is_replaced_on_another_domain(): void {
		$replacements = UrlReplacements::between(
			'https://example.org',
			'https://example.test',
			[ 'https://example.org/', 'https://dev.example.org:8080/' ],
			fn(): string => 'wp_'
		);

		$this->assertEquals( new UrlReplacement( 'https://dev.example.org:8080', 'https://dev.example.test', 'https://example.org' ), $replacements->operations[1] );
	}

	public function test_subdomain_sites_are_replaced_across_the_whole_network(): void {
		// Regression: each subdomain pair bootstrapped its own site, whose
		// prefix (wp_2_) limited it to that site's tables. Links to a subsite
		// from the main site content were left untouched.
		$replacements = UrlReplacements::between(
			'https://example.org',
			'https://example.test',
			[ 'https://example.org/', 'https://en.example.org/', 'https://mapped.example.com/' ],
			fn(): string => 'wp_'
		);

		$this->assertEquals(
			[
				new UrlReplacement( 'https://example.org', 'https://example.test', 'https://example.org' ),
				new UrlReplacement( 'https://en.example.org', 'https://en.example.test', 'https://example.org' ),
				new UrlReplacement( 'http://en.example.org', 'https://en.example.test', 'https://example.org' ),
				new UrlReplacement( 'example.org', 'example.test', 'https://example.org', [ 'wp_blogs', 'wp_site' ] ),
			],
			$replacements->operations
		);
	}

	public function test_a_site_on_a_custom_mapped_domain_is_skipped_without_printing(): void {
		$logger = new Execution();
		WP_CLI::set_logger( $logger );

		$replacements = UrlReplacements::between(
			'https://example.org',
			'https://example.test',
			[ 'https://example.org/', 'https://mapped.example.com/', 'https://other.example.net/' ],
			fn(): string => 'wp_'
		);

		$this->assertSame( [ 'https://mapped.example.com/', 'https://other.example.net/' ], $replacements->skipped );
		$this->assertCount( 2, $replacements->operations );
		$this->assertSame( '', $logger->stdout . $logger->stderr );
	}

	public function test_subdomain_sites_keep_the_port_and_path_of_the_destination(): void {
		$replacements = UrlReplacements::between(
			'https://example.org',
			'http://example.test:8080',
			[ 'https://example.org/', 'https://en.example.org/blog/' ],
			fn(): string => 'wp_'
		);

		$this->assertEquals(
			[
				new UrlReplacement( 'http://en.example.org/blog', 'http://en.example.test:8080/blog', 'https://example.org' ),
				new UrlReplacement( 'https://en.example.org/blog', 'http://en.example.test:8080/blog', 'https://example.org' ),
			],
			array_slice( $replacements->operations, 1, 2 )
		);
	}

	public function test_a_subdomain_site_listed_in_http_on_an_https_network_has_its_https_links_replaced(): void {
		// WordPress creates subdomain sites with an http home URL, whatever
		// the scheme of the network.
		$replacements = UrlReplacements::between(
			'https://example.org',
			'https://example.test',
			[ 'https://example.org/', 'http://en.example.org/' ],
			fn(): string => 'wp_'
		);

		$this->assertEquals(
			[
				new UrlReplacement( 'https://en.example.org', 'https://en.example.test', 'https://example.org' ),
				new UrlReplacement( 'http://en.example.org', 'https://en.example.test', 'https://example.org' ),
			],
			array_slice( $replacements->operations, 1, 2 )
		);
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function destination_starting_with_the_source_provider(): iterable {
		yield 'a port added' => [ 'https://example.org:8443', 'https://en.example.org:8443' ];
		yield 'a longer domain' => [ 'https://example.org.test', 'https://en.example.org.test' ];
		yield 'a longer domain, http' => [ 'http://example.org.test', 'http://en.example.org.test' ];
	}

	/**
	 * @dataProvider destination_starting_with_the_source_provider
	 */
	#[DataProvider( 'destination_starting_with_the_source_provider' )]
	public function test_a_link_is_never_replaced_twice( string $to_url, string $expected ): void {
		$replacements = UrlReplacements::between( 'https://example.org', $to_url, [ 'https://example.org/', 'http://en.example.org/' ], fn(): string => 'wp_' );

		$content = 'http://en.example.org/a https://en.example.org/b';
		foreach ( $replacements->operations as $operation ) {
			if ( [] === $operation->tables ) {
				$content = str_replace( $operation->search, $operation->replace, $content );
			}
		}

		$this->assertSame( "{$expected}/a {$expected}/b", $content );
	}
}
