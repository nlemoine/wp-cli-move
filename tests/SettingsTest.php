<?php

namespace n5s\WpCliMove\Tests;

use InvalidArgumentException;
use n5s\WpCliMove\WpCli\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `move` settings of wp-cli.yml.
 */
final class SettingsTest extends TestCase {

	/**
	 * @dataProvider provide_backups_directories
	 */
	#[DataProvider( 'provide_backups_directories' )]
	public function test_the_backups_directory( mixed $config, string $expected ): void {
		$this->assertSame( $expected, Settings::from_config( $config, '/srv/site' )->backups_directory );
	}

	/**
	 * @return array<string, array{mixed, string}>
	 */
	public static function provide_backups_directories(): array {
		return [
			'not set'                    => [ null, '/srv/site/.wp-move/backups' ],
			'empty move map'             => [ [], '/srv/site/.wp-move/backups' ],
			'backups without path'       => [ [ 'backups' => null ], '/srv/site/.wp-move/backups' ],
			'relative'                   => [ [ 'backups' => [ 'path' => '../backups' ] ], '/srv/site/../backups' ],
			'relative, trailing slash'   => [ [ 'backups' => [ 'path' => 'var/backups/' ] ], '/srv/site/var/backups' ],
			'absolute'                   => [ [ 'backups' => [ 'path' => '/var/backups' ] ], '/var/backups' ],
			'absolute, trailing slashes' => [ [ 'backups' => [ 'path' => '/var/backups//' ] ], '/var/backups' ],
			'merge directives ignored'   => [
				[
					'_'       => [ 'merge' => true ],
					'backups' => [
						'_'    => [ 'merge' => true ],
						'path' => '../backups',
					],
				],
				'/srv/site/../backups',
			],
		];
	}

	public function test_a_trailing_slash_of_the_project_root_is_ignored(): void {
		$this->assertSame( '/srv/site/.wp-move/backups', Settings::from_config( null, '/srv/site/' )->backups_directory );
	}

	/**
	 * @dataProvider provide_invalid_settings
	 */
	#[DataProvider( 'provide_invalid_settings' )]
	public function test_an_invalid_setting_is_refused( mixed $config, string $message ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( $message );

		Settings::from_config( $config, '/srv/site' );
	}

	/**
	 * @return array<string, array{mixed, string}>
	 */
	public static function provide_invalid_settings(): array {
		return [
			'move is a string'          => [ 'backups', 'Invalid setting move in wp-cli.yml: it must be a map.' ],
			'move is a list'            => [ [ 'backups' ], 'Invalid setting move in wp-cli.yml: it must be a map.' ],
			'unknown key under move'    => [ [ 'backup' => [ 'path' => '../backups' ] ], 'Unknown setting move.backup in wp-cli.yml.' ],
			'backups is a string'       => [ [ 'backups' => '../backups' ], 'Invalid setting move.backups in wp-cli.yml: it must be a map.' ],
			'backups is a list'         => [ [ 'backups' => [ '../backups' ] ], 'Invalid setting move.backups in wp-cli.yml: it must be a map.' ],
			'unknown key under backups' => [ [ 'backups' => [ 'paht' => '../backups' ] ], 'Unknown setting move.backups.paht in wp-cli.yml.' ],
			'empty path'                => [ [ 'backups' => [ 'path' => '' ] ], 'Invalid setting move.backups.path in wp-cli.yml: it must be a non-empty string.' ],
			'null path'                 => [ [ 'backups' => [ 'path' => null ] ], 'Invalid setting move.backups.path in wp-cli.yml: it must be a non-empty string.' ],
			'path is a number'          => [ [ 'backups' => [ 'path' => 42 ] ], 'Invalid setting move.backups.path in wp-cli.yml: it must be a non-empty string.' ],
			'path is a list'            => [ [ 'backups' => [ 'path' => [ '../backups' ] ] ], 'Invalid setting move.backups.path in wp-cli.yml: it must be a non-empty string.' ],
		];
	}
}
