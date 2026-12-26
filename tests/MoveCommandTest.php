<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Database\Backup;
use n5s\WpCliMove\MoveCommand;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Content;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Unit tests for MoveCommand.
 */
final class MoveCommandTest extends TestCase {

	/**
	 * @return iterable<string, array{array<string, mixed>, list<Content>}>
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
				'dry-run'  => true,
				'compress' => false,
				'verbose'  => true,
			],
			[ Content::Database, Content::Uploads ],
		];
		yield '--themes' => [ [ 'themes' => true ], [ Content::Themes ] ];
		yield '--mu-plugins' => [ [ 'mu-plugins' => true ], [ Content::MuPlugins ] ];
		yield 'a mix, in the order of the cases' => [
			[
				'languages' => true,
				'plugins'   => true,
				'db'        => true,
			],
			[ Content::Database, Content::Plugins, Content::Languages ],
		];
		yield '--all' => [ [ 'all' => true ], Content::cases() ];
		yield '--all wins over a content flag' => [
			[
				'all'     => true,
				'uploads' => true,
			],
			Content::cases(),
		];
		yield '--themes=1' => [ [ 'themes' => '1' ], [ Content::Themes ] ];
		yield '--themes=1 given twice' => [ [ 'themes' => [ '1', '1' ] ], [ Content::Themes ] ];
		yield '--all=false' => [ [ 'all' => false ], [ Content::Database, Content::Uploads ] ];
	}

	/**
	 * @dataProvider contents_provider
	 *
	 * @param array<string, mixed> $assoc_args
	 * @param list<Content> $expected
	 */
	#[DataProvider( 'contents_provider' )]
	public function test_the_content_flags_select_what_is_synced( array $assoc_args, array $expected ): void {
		$this->assertSame( $expected, ( new ReflectionMethod( MoveCommand::class, 'get_contents' ) )->invoke( null, $assoc_args ) );
	}

	public function test_the_backup_menu_tells_when_what_and_why_in_columns(): void {
		$directory = sys_get_temp_dir() . '/wp-move-backups-' . bin2hex( random_bytes( 4 ) );
		mkdir( $directory );
		$sizes = [
			'2026-12-03_11-41-48_local_before-pull-from-production.sql.gz' => 4404019,
			'2026-12-02_09-05-00_production_before-push.sql.gz'            => 512,
			'2026-12-01_18-30-12_staging_before-restore.sql'               => 2048,
		];

		try {
			$backups = [];
			foreach ( $sizes as $file_name => $size ) {
				file_put_contents( "{$directory}/{$file_name}", str_repeat( 'x', $size ) );
				$backups[] = Backup::from_path( "{$directory}/{$file_name}" );
			}

			$labels = ( new ReflectionMethod( MoveCommand::class, 'get_backup_menu_labels' ) )->invoke( null, $backups );
		} finally {
			foreach ( array_keys( $sizes ) as $file_name ) {
				unlink( "{$directory}/{$file_name}" );
			}
			rmdir( $directory );
		}

		$this->assertSame(
			[
				'2026-12-03 11:41:48 UTC  @local       before a pull from @production  4.2 MB',
				'2026-12-02 09:05:00 UTC  @production  before a push                   512 B',
				'2026-12-01 18:30:12 UTC  @staging     before a restore                2.0 KB',
			],
			$labels
		);
	}

	public function test_the_alias_menu_keeps_percent_signs(): void {
		// Regression: the whole label went through colorize(), which takes
		// `%r` for a color token.
		$installation = new Installation( new Stage( '@prod', '/var/www/%red/100%', new SshConnection( 'example.com', 'deploy' ) ), new RecordingExecutor() );

		$label = ( new ReflectionMethod( MoveCommand::class, 'get_menu_label' ) )->invoke( null, $installation );

		$this->assertSame( '@prod - (ssh://deploy@example.com/var/www/%red/100%)', preg_replace( '/\033\[[0-9;]*m/', '', $label ) );
	}
}
