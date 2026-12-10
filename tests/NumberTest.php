<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Output\Number;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Number.
 */
final class NumberTest extends TestCase {

	/**
	 * @return iterable<string, array{int, string, string}>
	 */
	public static function separator_provider(): iterable {
		yield 'English' => [ 37215, ',', '37,215' ];
		// A narrow no-break space, what macOS gives for fr_FR.
		yield 'French' => [ 37215, "\u{202F}", "37\u{202F}215" ];
		yield 'none' => [ 1234567, '', '1234567' ];
		yield 'under a thousand' => [ 999, ',', '999' ];
	}

	/**
	 * @dataProvider separator_provider
	 */
	#[DataProvider( 'separator_provider' )]
	public function test_thousands_are_separated( int $number, string $separator, string $expected ): void {
		$this->assertSame( $expected, Number::format( $number, $separator ) );
	}

	public function test_the_separator_of_the_environment_is_used_and_the_locale_of_the_process_is_kept(): void {
		$previous = getenv( 'LC_ALL' );
		$before   = setlocale( LC_NUMERIC, '0' );

		try {
			putenv( 'LC_ALL=C' );
			$this->assertSame( '37215', Number::format( 37215 ) );

			putenv( 'LC_ALL=en_US.UTF-8' );
			if ( 'en_US.UTF-8' !== setlocale( LC_NUMERIC, 'en_US.UTF-8' ) ) {
				$this->markTestSkipped( 'The en_US.UTF-8 locale is not installed.' );
			}
			setlocale( LC_NUMERIC, (string) $before );

			$this->assertSame( '37,215', Number::format( 37215 ) );
			$this->assertSame( $before, setlocale( LC_NUMERIC, '0' ) );
		} finally {
			putenv( false === $previous ? 'LC_ALL' : "LC_ALL={$previous}" );
			setlocale( LC_NUMERIC, (string) $before );
		}
	}
}
