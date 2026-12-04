<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Transfer.
 */
final class TransferTest extends TestCase {

	/**
	 * @return iterable<string, array{Direction, string, string}>
	 */
	public static function direction_provider(): iterable {
		yield 'pull' => [ Direction::Pull, '@prod', '@local' ];
		yield 'push' => [ Direction::Push, '@local', '@prod' ];
	}

	/**
	 * @dataProvider direction_provider
	 */
	#[DataProvider( 'direction_provider' )]
	public function test_the_direction_tells_the_source_from_the_destination( Direction $direction, string $source, string $destination ): void {
		$executor = new RecordingExecutor();
		$local    = new Installation( new Stage( '@local', sys_get_temp_dir(), new LocalConnection(), current: true ), $executor );
		$remote   = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor );

		$transfer = new Transfer( $direction, $local, $remote );

		$this->assertSame( $source, $transfer->source()->stage->name );
		$this->assertSame( $destination, $transfer->destination()->stage->name );
		$this->assertSame( $local, $transfer->local );
		$this->assertSame( $remote, $transfer->remote );
	}
}
