<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\MoveCommand;
use n5s\WpCliMove\Sync\Content;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Unit tests for MoveCommand.
 */
final class MoveCommandTest extends TestCase {

	/**
	 * @return iterable<string, array{array<string, bool>, list<Content>}>
	 */
	public static function contents_provider(): iterable {
		yield 'no flag' => [ [], [ Content::Database, Content::Uploads ] ];
		yield '--db' => [ [ 'db' => true ], [ Content::Database ] ];
		yield '--uploads' => [ [ 'uploads' => true ], [ Content::Uploads ] ];
		yield 'both flags' => [
			[
				'uploads' => true,
				'db'      => true,
			],
			[ Content::Database, Content::Uploads ],
		];
		yield 'other flags only' => [
			[
				'dry-run'          => true,
				'disable-compress' => true,
				'verbose'          => true,
			],
			[ Content::Database, Content::Uploads ],
		];
	}

	/**
	 * @dataProvider contents_provider
	 *
	 * @param array<string, bool> $assoc_args
	 * @param list<Content> $expected
	 */
	#[DataProvider( 'contents_provider' )]
	public function test_no_content_flag_means_everything( array $assoc_args, array $expected ): void {
		$this->assertSame( $expected, ( new ReflectionMethod( MoveCommand::class, 'get_contents' ) )->invoke( null, $assoc_args ) );
	}
}
