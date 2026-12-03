<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Output\FileSize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for FileSize.
 */
final class FileSizeTest extends TestCase {

	/**
	 * @return iterable<string, array{int, string}>
	 */
	public static function size_provider(): iterable {
		yield 'empty' => [ 0, '0 B' ];
		yield 'bytes' => [ 1023, '1023 B' ];
		yield 'one kilobyte' => [ 1024, '1.0 KB' ];
		yield 'kilobytes' => [ 1536, '1.5 KB' ];
		yield 'rounded up to the next unit' => [ 1048575, '1.0 MB' ];
		yield 'megabytes' => [ 4404019, '4.2 MB' ];
		yield 'gigabytes' => [ 3 * 1024 ** 3, '3.0 GB' ];
		yield 'terabytes, the largest unit' => [ 2048 * 1024 ** 4, '2048.0 TB' ];
	}

	/**
	 * @dataProvider size_provider
	 */
	#[DataProvider( 'size_provider' )]
	public function test_format( int $bytes, string $expected ): void {
		$this->assertSame( $expected, FileSize::format( $bytes ) );
	}
}
