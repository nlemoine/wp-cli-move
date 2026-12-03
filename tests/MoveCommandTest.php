<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\MoveCommand;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use n5s\WpCliMove\WpCli\WpCliConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Unit tests for MoveCommand.
 */
final class MoveCommandTest extends TestCase {

	public function test_uploads_cannot_be_synced_with_a_container(): void {
		$reporter = new RecordingReporter();
		$executor = ( new RecordingExecutor() )
			->answer( '@local', 'wp_get_upload_dir', '/srv/local/uploads' )
			->answer( '@docker', 'wp_get_upload_dir', '/var/www/html/uploads' );
		$local    = new Installation( new Stage( '@local', sys_get_temp_dir(), new LocalConnection() ), $executor );
		$docker   = new Installation(
			new Stage(
				'@docker',
				'/var/www/html',
				new WpCliConnection(
					[
						'scheme' => 'docker',
						'host'   => 'wordpress',
					],
					'/var/www/html'
				)
			),
			$executor
		);

		try {
			( new ReflectionMethod( MoveCommand::class, 'sync_uploads' ) )->invoke( new MoveCommand(), new Transfer( Direction::Push, $local, $docker ), $reporter );
			$this->fail( 'Uploads cannot be synced with a container.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Uploads can only be synced over SSH, alias @docker uses docker.', $e->getMessage() );
		}

		// Refused once the section is announced, like 0.2.0.
		$this->assertSame( [ 'step uploads push @docker' ], $reporter->events() );
	}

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
