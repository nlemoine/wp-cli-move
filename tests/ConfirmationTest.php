<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Output\Confirmation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The question asked before a push or a restore.
 */
final class ConfirmationTest extends TestCase {

	/**
	 * @return iterable<string, array{string, bool}>
	 */
	public static function answer_provider(): iterable {
		yield 'yes' => [ "y\n", true ];
		yield 'yes, upper case and spaces' => [ " Y \n", true ];
		yield 'the whole word' => [ "yes\n", true ];
		yield 'the whole word, any case' => [ "YeS\n", true ];
		yield 'no' => [ "n\n", false ];
		yield 'another word' => [ "yep\n", false ];
		// What `WP_CLI::confirm()` takes for a no.
		yield 'the enter key alone' => [ "\n", false ];
		yield 'only the first line counts' => [ "n\ny\n", false ];
	}

	/**
	 * @dataProvider answer_provider
	 */
	#[DataProvider( 'answer_provider' )]
	public function test_only_y_or_yes_is_a_yes( string $typed, bool $expected ): void {
		[ $input, $output ] = self::streams( $typed );

		$this->assertSame( $expected, ( new Confirmation( $input, $output ) )->ask( 'The database of @prod will be overwritten. Continue?' ) );

		rewind( $output );
		$this->assertSame( 'The database of @prod will be overwritten. Continue? [y/n] ', stream_get_contents( $output ) );
	}

	public function test_no_answer_is_not_a_no(): void {
		// No terminal and nothing piped: a script or a CI job.
		[ $input, $output ] = self::streams( '' );

		try {
			( new Confirmation( $input, $output ) )->ask( 'Continue?' );
			$this->fail( 'A missing answer should not be taken for a no.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'No answer could be read. Pass --yes to skip the confirmation.', $e->getMessage() );
		}

		// The error starts on its own line.
		rewind( $output );
		$this->assertSame( "Continue? [y/n] \n", stream_get_contents( $output ) );
	}

	/**
	 * @return array{resource, resource} What is typed, and what the terminal shows.
	 */
	private static function streams( string $typed ): array {
		$input  = fopen( 'php://memory', 'w+' );
		$output = fopen( 'php://memory', 'w+' );
		self::assertIsResource( $input );
		self::assertIsResource( $output );
		fwrite( $input, $typed );
		rewind( $input );

		return [ $input, $output ];
	}
}
