<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Hook\Hook;
use n5s\WpCliMove\Hook\Hooks;
use n5s\WpCliMove\Hook\Location;
use n5s\WpCliMove\Hook\Timing;
use n5s\WpCliMove\Sync\Direction;
use PHPUnit\Framework\TestCase;

/**
 * The project-wide hooks followed by the hooks of a stage.
 */
final class HooksTest extends TestCase {

	public function test_hooks_are_appended_per_direction_and_timing(): void {
		$project = new Hooks(
			[
				'pull' => [ 'after' => [ new Hook( 'wp cache flush' ) ] ],
				'push' => [
					'before' => [ new Hook( 'npm run build' ) ],
					'after'  => [ new Hook( 'wp cache flush', Location::Remote ) ],
				],
			]
		);
		$stage   = new Hooks(
			[
				'pull' => [ 'before' => [ new Hook( 'wp maintenance-mode activate' ) ] ],
				'push' => [ 'after' => [ new Hook( 'wp option update blog_public 0', Location::Remote ), new Hook( 'make clean' ) ] ],
			]
		);

		$merged = $project->merge( $stage );

		$this->assertEquals( [ new Hook( 'wp maintenance-mode activate' ) ], $merged->get( Direction::Pull, Timing::Before ) );
		$this->assertEquals( [ new Hook( 'wp cache flush' ) ], $merged->get( Direction::Pull, Timing::After ) );
		$this->assertEquals( [ new Hook( 'npm run build' ) ], $merged->get( Direction::Push, Timing::Before ) );
		$this->assertEquals(
			[ new Hook( 'wp cache flush', Location::Remote ), new Hook( 'wp option update blog_public 0', Location::Remote ), new Hook( 'make clean' ) ],
			$merged->get( Direction::Push, Timing::After )
		);
	}

	public function test_neither_operand_is_modified(): void {
		$project = new Hooks( [ 'push' => [ 'after' => [ new Hook( 'wp cache flush' ) ] ] ] );
		$stage   = new Hooks( [ 'push' => [ 'after' => [ new Hook( 'make clean' ) ] ] ] );

		$project->merge( $stage );

		$this->assertEquals( [ new Hook( 'wp cache flush' ) ], $project->get( Direction::Push, Timing::After ) );
		$this->assertEquals( [ new Hook( 'make clean' ) ], $stage->get( Direction::Push, Timing::After ) );
	}

	public function test_no_hook_on_either_side(): void {
		$hooks = new Hooks( [ 'pull' => [ 'after' => [ new Hook( 'wp cache flush' ) ] ] ] );

		$this->assertEquals( [ new Hook( 'wp cache flush' ) ], $hooks->merge( new Hooks() )->get( Direction::Pull, Timing::After ) );
		$this->assertEquals( [ new Hook( 'wp cache flush' ) ], ( new Hooks() )->merge( $hooks )->get( Direction::Pull, Timing::After ) );
	}
}
