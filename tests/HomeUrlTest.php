<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Stage\HomeUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Normalization of a home URL.
 */
final class HomeUrlTest extends TestCase {

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function valid_urls(): array {
		return [
			'plain'                   => [ 'https://example.org', 'https://example.org' ],
			'http'                    => [ 'http://example.test', 'http://example.test' ],
			'trailing slash'          => [ 'https://example.org/', 'https://example.org' ],
			'trailing slashes'        => [ 'https://example.org//', 'https://example.org' ],
			'surrounding blanks'      => [ " \thttps://example.org/\n", 'https://example.org' ],
			'subdirectory install'    => [ 'https://example.org/blog/', 'https://example.org/blog' ],
			'port'                    => [ 'http://localhost:8080', 'http://localhost:8080' ],
			'scheme in capital cases' => [ 'HTTPS://example.org', 'HTTPS://example.org' ],
			'a single label'          => [ 'http://wordpress', 'http://wordpress' ],
			'an underscore'           => [ 'http://my_app.test', 'http://my_app.test' ],
			'a raw IDN'               => [ 'https://exämple.org', 'https://exämple.org' ],
			'IPv6'                    => [ 'http://[::1]:8080', 'http://[::1]:8080' ],
			'IPv4'                    => [ 'http://127.0.0.1', 'http://127.0.0.1' ],
		];
	}

	/**
	 * @dataProvider valid_urls
	 */
	#[DataProvider( 'valid_urls' )]
	public function test_a_valid_url_is_trimmed( string $value, string $expected ): void {
		$this->assertSame( $expected, HomeUrl::normalize( $value ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function invalid_urls(): array {
		return [
			'empty'                       => [ '' ],
			'blank'                       => [ " \n" ],
			'no scheme'                   => [ 'example.org' ],
			'no host'                     => [ 'http://' ],
			'another scheme'              => [ 'ftp://example.org' ],
			'a query'                     => [ 'https://example.org/?lang=fr' ],
			'an empty query'              => [ 'https://example.org?' ],
			'a fragment'                  => [ 'https://example.org/#top' ],
			'a BOM before it'             => [ "\xEF\xBB\xBFhttps://example.org" ],
			'a warning before it'         => [ "Warning: something happened.\nhttps://example.org" ],
			'a carriage return inside it' => [ "https://example.org\rhttps://example.test" ],
			'an escape sequence'          => [ "https://example.org/\e[2Jblog" ],
			'a space inside it'           => [ 'https://example.org/my blog' ],
			'a host read as an option'    => [ "http://--exec=system(hex2bin('6964'));" ],
			'a host starting with a dash' => [ 'http://-x.example.org' ],
			'a host ending with a dot'    => [ 'http://example.org.' ],
			'credentials'                 => [ 'https://user:secret@example.org' ],
		];
	}

	/**
	 * @dataProvider invalid_urls
	 */
	#[DataProvider( 'invalid_urls' )]
	public function test_an_invalid_url_is_refused( string $value ): void {
		$this->assertNull( HomeUrl::normalize( $value ) );
	}
}
