<?php

namespace n5s\WpCliMove\Tests;

use InvalidArgumentException;
use n5s\WpCliMove\Hook\Hook;
use n5s\WpCliMove\Hook\Location;
use n5s\WpCliMove\Hook\Timing;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;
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
		$this->assertSame( $expected, Settings::from_config( $config, '/srv/site', '/home/me' )->backups_directory );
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
			'home directory'             => [ [ 'backups' => [ 'path' => '~' ] ], '/home/me' ],
			'in the home directory'      => [ [ 'backups' => [ 'path' => '~/backups/site/' ] ], '/home/me/backups/site' ],
			'a tilde in a relative path' => [ [ 'backups' => [ 'path' => '~backups' ] ], '/srv/site/~backups' ],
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

	public function test_a_tilde_stands_for_the_home_directory_of_the_user(): void {
		$home = getenv( 'HOME' );
		putenv( 'HOME=/home/someone/' );

		try {
			$this->assertSame( '/home/someone/backups', Settings::from_config( [ 'backups' => [ 'path' => '~/backups' ] ], '/srv/site' )->backups_directory );
		} finally {
			putenv( false === $home ? 'HOME' : "HOME={$home}" );
		}
	}

	public function test_a_tilde_without_a_home_directory_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid setting move.backups.path in wp-cli.yml: the home directory `~` stands for is not known.' );

		Settings::from_config( [ 'backups' => [ 'path' => '~/backups' ] ], '/srv/site', '' );
	}

	public function test_a_trailing_slash_of_the_project_root_is_ignored(): void {
		$this->assertSame( '/srv/site/.wp-move/backups', Settings::from_config( null, '/srv/site/' )->backups_directory );
	}

	public function test_hooks_are_read_for_each_direction_and_timing(): void {
		$hooks = Settings::from_config(
			[
				'hooks' => [
					'pull' => [
						'after' => [
							'wp plugin deactivate wordfence',
							[
								'command' => 'wp cache flush',
								'where'   => 'remote',
								'raise'   => false,
							],
						],
					],
					'push' => [
						'before' => [ 'npm run build' ],
						'after'  => [
							[
								'command' => 'wp cache flush',
								'where'   => 'remote',
							],
							[
								'command' => 'make clean',
								'where'   => 'local',
								'raise'   => true,
							],
						],
					],
				],
			],
			'/srv/site'
		)->hooks;

		$this->assertEquals( [], $hooks->get( Direction::Pull, Timing::Before ) );
		$this->assertEquals(
			[ new Hook( 'wp plugin deactivate wordfence' ), new Hook( 'wp cache flush', Location::Remote, false ) ],
			$hooks->get( Direction::Pull, Timing::After )
		);
		$this->assertEquals( [ new Hook( 'npm run build', Location::Local, true ) ], $hooks->get( Direction::Push, Timing::Before ) );
		$this->assertEquals(
			[ new Hook( 'wp cache flush', Location::Remote, true ), new Hook( 'make clean', Location::Local, true ) ],
			$hooks->get( Direction::Push, Timing::After )
		);
	}

	/**
	 * @dataProvider provide_empty_hooks
	 */
	#[DataProvider( 'provide_empty_hooks' )]
	public function test_no_hook( mixed $config ): void {
		$hooks = Settings::from_config( $config, '/srv/site' )->hooks;

		foreach ( Direction::cases() as $direction ) {
			foreach ( Timing::cases() as $timing ) {
				$this->assertSame( [], $hooks->get( $direction, $timing ) );
			}
		}
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function provide_empty_hooks(): array {
		return [
			'not set'                  => [ null ],
			'hooks empty'              => [ [ 'hooks' => null ] ],
			'hooks empty map'          => [ [ 'hooks' => [] ] ],
			'direction empty'          => [ [ 'hooks' => [ 'pull' => null ] ] ],
			'timing empty'             => [ [ 'hooks' => [ 'pull' => [ 'after' => null ] ] ] ],
			'timing empty list'        => [ [ 'hooks' => [ 'push' => [ 'before' => [] ] ] ] ],
			'merge directives ignored' => [
				[
					'hooks' => [
						'_'    => [ 'merge' => true ],
						'pull' => [
							'_'     => [ 'merge' => true ],
							'after' => [],
						],
					],
				],
			],
		];
	}

	public function test_the_merge_directive_is_ignored_in_a_hook(): void {
		$hooks = Settings::from_config(
			[
				'hooks' => [
					'pull' => [
						'after' => [
							[
								'_'       => [ 'merge' => true ],
								'command' => 'wp cache flush',
							],
						],
					],
				],
			],
			'/srv/site'
		)->hooks;

		$this->assertEquals( [ new Hook( 'wp cache flush' ) ], $hooks->get( Direction::Pull, Timing::After ) );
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
			'move is a string'            => [ 'backups', 'Invalid setting move in wp-cli.yml: it must be a map.' ],
			'move is a list'              => [ [ 'backups' ], 'Invalid setting move in wp-cli.yml: it must be a map.' ],
			'unknown key under move'      => [ [ 'backup' => [ 'path' => '../backups' ] ], 'Unknown setting move.backup in wp-cli.yml.' ],
			'keep is zero'                => [ [ 'backups' => [ 'keep' => 0 ] ], 'Invalid setting move.backups.keep in wp-cli.yml: it must be a whole number, 1 or more.' ],
			'keep is a string'            => [ [ 'backups' => [ 'keep' => '5' ] ], 'Invalid setting move.backups.keep in wp-cli.yml: it must be a whole number, 1 or more.' ],
			'exclude is a string'         => [ [ 'database' => [ 'exclude' => 'wp_logs' ] ], 'Invalid setting move.database.exclude in wp-cli.yml: it must be a list.' ],
			'excluded table is blank'     => [ [ 'database' => [ 'exclude' => [ 'wp_logs', ' ' ] ] ], 'Invalid setting move.database.exclude.1 in wp-cli.yml: it must be a table name or a pattern, without comma nor leading dash.' ],
			'excluded tables in one'      => [ [ 'database' => [ 'exclude' => [ 'wp_logs,wp_sessions' ] ] ], 'Invalid setting move.database.exclude.0 in wp-cli.yml: it must be a table name or a pattern, without comma nor leading dash.' ],
			'excluded table is an option' => [ [ 'database' => [ 'exclude' => [ '--all' ] ] ], 'Invalid setting move.database.exclude.0 in wp-cli.yml: it must be a table name or a pattern, without comma nor leading dash.' ],
			'unknown key under database'  => [ [ 'database' => [ 'excludes' => [ 'wp_logs' ] ] ], 'Unknown setting move.database.excludes in wp-cli.yml.' ],
			'backups is a string'         => [ [ 'backups' => '../backups' ], 'Invalid setting move.backups in wp-cli.yml: it must be a map.' ],
			'backups is a list'           => [ [ 'backups' => [ '../backups' ] ], 'Invalid setting move.backups in wp-cli.yml: it must be a map.' ],
			'unknown key under backups'   => [ [ 'backups' => [ 'paht' => '../backups' ] ], 'Unknown setting move.backups.paht in wp-cli.yml.' ],
			'empty path'                  => [ [ 'backups' => [ 'path' => '' ] ], 'Invalid setting move.backups.path in wp-cli.yml: it must be a non-empty string.' ],
			'null path'                   => [ [ 'backups' => [ 'path' => null ] ], 'Invalid setting move.backups.path in wp-cli.yml: it must be a non-empty string.' ],
			'path is a number'            => [ [ 'backups' => [ 'path' => 42 ] ], 'Invalid setting move.backups.path in wp-cli.yml: it must be a non-empty string.' ],
			'path is a list'              => [ [ 'backups' => [ 'path' => [ '../backups' ] ] ], 'Invalid setting move.backups.path in wp-cli.yml: it must be a non-empty string.' ],
			'hooks is a string'           => [ [ 'hooks' => 'wp cache flush' ], 'Invalid setting move.hooks in wp-cli.yml: it must be a map.' ],
			'hooks is a list'             => [ [ 'hooks' => [ 'wp cache flush' ] ], 'Invalid setting move.hooks in wp-cli.yml: it must be a map.' ],
			'unknown direction'           => [ [ 'hooks' => [ 'restore' => [ 'after' => [ 'wp cache flush' ] ] ] ], 'Unknown setting move.hooks.restore in wp-cli.yml.' ],
			'direction is a list'         => [ [ 'hooks' => [ 'pull' => [ 'wp cache flush' ] ] ], 'Invalid setting move.hooks.pull in wp-cli.yml: it must be a map.' ],
			'unknown timing'              => [ [ 'hooks' => [ 'pull' => [ 'during' => [ 'wp cache flush' ] ] ] ], 'Unknown setting move.hooks.pull.during in wp-cli.yml.' ],
			'timing is a string'          => [ [ 'hooks' => [ 'pull' => [ 'after' => 'wp cache flush' ] ] ], 'Invalid setting move.hooks.pull.after in wp-cli.yml: it must be a list.' ],
			'timing is a map'             => [ [ 'hooks' => [ 'pull' => [ 'after' => [ 'command' => 'wp cache flush' ] ] ] ], 'Invalid setting move.hooks.pull.after in wp-cli.yml: it must be a list.' ],
			'hook is empty'               => [ [ 'hooks' => [ 'pull' => [ 'after' => [ '' ] ] ] ], 'Invalid setting move.hooks.pull.after.0 in wp-cli.yml: it must be a non-empty string or a map.' ],
			'hook is blank'               => [ [ 'hooks' => [ 'pull' => [ 'after' => [ 'wp cache flush', '  ' ] ] ] ], 'Invalid setting move.hooks.pull.after.1 in wp-cli.yml: it must be a non-empty string or a map.' ],
			'hook is null'                => [ [ 'hooks' => [ 'pull' => [ 'after' => [ null ] ] ] ], 'Invalid setting move.hooks.pull.after.0 in wp-cli.yml: it must be a non-empty string or a map.' ],
			'hook is a number'            => [ [ 'hooks' => [ 'push' => [ 'before' => [ 42 ] ] ] ], 'Invalid setting move.hooks.push.before.0 in wp-cli.yml: it must be a non-empty string or a map.' ],
			'hook is a list'              => [ [ 'hooks' => [ 'pull' => [ 'after' => [ [ 'wp cache flush' ] ] ] ] ], 'Invalid setting move.hooks.pull.after.0 in wp-cli.yml: it must be a non-empty string or a map.' ],
			'unknown key in a hook'       => [
				[
					'hooks' => [
						'pull' => [
							'after' => [
								[
									'command' => 'wp cache flush',
									'wher'    => 'remote',
								],
							],
						],
					],
				],
				'Unknown setting move.hooks.pull.after.0.wher in wp-cli.yml.',
			],
			'hook without command'        => [ [ 'hooks' => [ 'pull' => [ 'after' => [ [ 'where' => 'remote' ] ] ] ] ], 'Missing setting move.hooks.pull.after.0.command in wp-cli.yml.' ],
			'hook empty map'              => [ [ 'hooks' => [ 'pull' => [ 'after' => [ [] ] ] ] ], 'Missing setting move.hooks.pull.after.0.command in wp-cli.yml.' ],
			'empty command'               => [ [ 'hooks' => [ 'pull' => [ 'after' => [ [ 'command' => '' ] ] ] ] ], 'Invalid setting move.hooks.pull.after.0.command in wp-cli.yml: it must be a non-empty string.' ],
			'null command'                => [ [ 'hooks' => [ 'pull' => [ 'after' => [ [ 'command' => null ] ] ] ] ], 'Invalid setting move.hooks.pull.after.0.command in wp-cli.yml: it must be a non-empty string.' ],
			'command is a list'           => [ [ 'hooks' => [ 'pull' => [ 'after' => [ [ 'command' => [ 'wp cache flush' ] ] ] ] ] ], 'Invalid setting move.hooks.pull.after.0.command in wp-cli.yml: it must be a non-empty string.' ],
			'unknown where'               => [
				[
					'hooks' => [
						'pull' => [
							'after' => [
								'wp a',
								[
									'command' => 'wp b',
									'where'   => 'server',
								],
							],
						],
					],
				],
				'Invalid setting move.hooks.pull.after.1.where in wp-cli.yml: it must be local or remote.',
			],
			'where in capitals'           => [
				[
					'hooks' => [
						'pull' => [
							'after' => [
								[
									'command' => 'wp b',
									'where'   => 'Remote',
								],
							],
						],
					],
				],
				'Invalid setting move.hooks.pull.after.0.where in wp-cli.yml: it must be local or remote.',
			],
			'null where'                  => [
				[
					'hooks' => [
						'pull' => [
							'after' => [
								[
									'command' => 'wp b',
									'where'   => null,
								],
							],
						],
					],
				],
				'Invalid setting move.hooks.pull.after.0.where in wp-cli.yml: it must be local or remote.',
			],
			'raise is a string'           => [
				[
					'hooks' => [
						'pull' => [
							'after' => [
								[
									'command' => 'wp b',
									'raise'   => 'false',
								],
							],
						],
					],
				],
				'Invalid setting move.hooks.pull.after.0.raise in wp-cli.yml: it must be true or false.',
			],
			'raise is a number'           => [
				[
					'hooks' => [
						'pull' => [
							'after' => [
								[
									'command' => 'wp b',
									'raise'   => 0,
								],
							],
						],
					],
				],
				'Invalid setting move.hooks.pull.after.0.raise in wp-cli.yml: it must be true or false.',
			],
			'null raise'                  => [
				[
					'hooks' => [
						'pull' => [
							'after' => [
								[
									'command' => 'wp b',
									'raise'   => null,
								],
							],
						],
					],
				],
				'Invalid setting move.hooks.pull.after.0.raise in wp-cli.yml: it must be true or false.',
			],
		];
	}

	/**
	 * @dataProvider provide_forbidden_contents
	 * @param mixed $forbid
	 * @param list<Content> $pulls
	 * @param list<Content> $pushes
	 */
	#[DataProvider( 'provide_forbidden_contents' )]
	public function test_a_stage_forbids_what_its_alias_says( mixed $forbid, array $pulls, array $pushes ): void {
		$settings = Settings::get_stage_settings( null === $forbid ? null : [ 'forbid' => $forbid ], '@production' );

		$this->assertSame( $pulls, $settings->forbidden_pulls );
		$this->assertSame( $pushes, $settings->forbidden_pushes );
	}

	/**
	 * @return iterable<string, array{mixed, list<Content>, list<Content>}>
	 */
	public static function provide_forbidden_contents(): iterable {
		yield 'no move settings' => [ null, [], [] ];
		yield 'empty forbid' => [ [], [], [] ];
		yield 'every push' => [ [ 'push' => true ], [], Content::cases() ];
		yield 'false' => [
			[
				'push' => false,
				'pull' => null,
			],
			[],
			[],
		];
		yield 'a list, in the order of the cases, once each' => [
			[
				'push' => [ 'plugins', 'db', 'plugins' ],
				'pull' => [ 'uploads' ],
			],
			[ Content::Uploads ],
			[ Content::Database, Content::Plugins ],
		];
	}

	public function test_the_forbidden_contents_of_a_sync_are_those_asked_for(): void {
		$settings = Settings::get_stage_settings( [ 'forbid' => [ 'push' => [ 'db', 'uploads' ] ] ], '@production' );

		$this->assertSame( [ Content::Uploads, Content::Database ], $settings->get_forbidden_contents( Direction::Push, [ Content::Uploads, Content::Themes, Content::Database ] ) );
		$this->assertSame( [], $settings->get_forbidden_contents( Direction::Push, [ Content::Themes, Content::Plugins ] ) );
		$this->assertSame( [], $settings->get_forbidden_contents( Direction::Pull, [ Content::Database ] ) );
	}

	public function test_how_many_backups_are_kept(): void {
		$this->assertSame( 5, Settings::from_config( [ 'backups' => [ 'keep' => 5 ] ], '/srv/project' )->backups_to_keep );
		$this->assertNull( Settings::from_config( [ 'backups' => [ 'path' => '../backups' ] ], '/srv/project' )->backups_to_keep );
		$this->assertNull( Settings::from_config( null, '/srv/project' )->backups_to_keep );
	}

	public function test_the_excluded_tables(): void {
		$settings = Settings::from_config( [ 'database' => [ 'exclude' => [ '*_actionscheduler_logs', ' wp_wc_sessions ' ] ] ], '/srv/project' );

		$this->assertSame( [ '*_actionscheduler_logs', 'wp_wc_sessions' ], $settings->excluded_tables );
		$this->assertSame( [], Settings::from_config( null, '/srv/project' )->excluded_tables );
	}

	public function test_the_hooks_of_a_stage(): void {
		$hooks = Settings::get_stage_settings(
			[
				'_'     => [ 'merge' => true ],
				'hooks' => [
					'push' => [
						'after' => [
							[
								'command' => 'wp option update blog_public 0',
								'where'   => 'remote',
							],
							'make clean',
						],
					],
				],
			],
			'@staging'
		)->hooks;

		$this->assertEquals(
			[ new Hook( 'wp option update blog_public 0', Location::Remote ), new Hook( 'make clean' ) ],
			$hooks->get( Direction::Push, Timing::After )
		);
		$this->assertSame( [], $hooks->get( Direction::Pull, Timing::After ) );
	}

	/**
	 * @dataProvider provide_empty_stage_settings
	 */
	#[DataProvider( 'provide_empty_stage_settings' )]
	public function test_a_stage_without_hooks( mixed $config ): void {
		$hooks = Settings::get_stage_settings( $config, '@staging' )->hooks;

		foreach ( Direction::cases() as $direction ) {
			foreach ( Timing::cases() as $timing ) {
				$this->assertSame( [], $hooks->get( $direction, $timing ) );
			}
		}
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function provide_empty_stage_settings(): array {
		return [
			'not set'     => [ null ],
			'empty move'  => [ [] ],
			'empty hooks' => [ [ 'hooks' => null ] ],
		];
	}

	/**
	 * @dataProvider provide_invalid_stage_settings
	 */
	#[DataProvider( 'provide_invalid_stage_settings' )]
	public function test_an_invalid_stage_setting_is_refused( mixed $config, string $message ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( $message );

		Settings::get_stage_settings( $config, '@staging' );
	}

	/**
	 * @return array<string, array{mixed, string}>
	 */
	public static function provide_invalid_stage_settings(): array {
		return [
			'move is a string'      => [ 'hooks', 'Invalid setting @staging.move in wp-cli.yml: it must be a map.' ],
			'protected'             => [ [ 'protected' => true ], 'Unknown setting @staging.move.protected in wp-cli.yml.' ],
			'forbid is a list'      => [ [ 'forbid' => [ 'push' ] ], 'Invalid setting @staging.move.forbid in wp-cli.yml: it must be a map.' ],
			'forbid restore'        => [ [ 'forbid' => [ 'restore' => true ] ], 'Unknown setting @staging.move.forbid.restore in wp-cli.yml.' ],
			'forbid is a string'    => [ [ 'forbid' => [ 'push' => 'false' ] ], 'Invalid setting @staging.move.forbid.push in wp-cli.yml: it must be true, false or a list of db, uploads, themes, plugins, mu-plugins, languages.' ],
			'unknown content'       => [ [ 'forbid' => [ 'pull' => [ 'database' ] ] ], 'Invalid setting @staging.move.forbid.pull in wp-cli.yml: it must be true, false or a list of db, uploads, themes, plugins, mu-plugins, languages.' ],
			'database in a stage'   => [ [ 'database' => [ 'exclude' => [ 'wp_logs' ] ] ], 'Unknown setting @staging.move.database in wp-cli.yml.' ],
			'move is a list'        => [ [ 'hooks' ], 'Invalid setting @staging.move in wp-cli.yml: it must be a map.' ],
			'backups in a stage'    => [ [ 'backups' => [ 'path' => '../backups' ] ], 'Unknown setting @staging.move.backups in wp-cli.yml.' ],
			'hooks is a list'       => [ [ 'hooks' => [ 'wp cache flush' ] ], 'Invalid setting @staging.move.hooks in wp-cli.yml: it must be a map.' ],
			'unknown direction'     => [ [ 'hooks' => [ 'restore' => [ 'after' => [ 'wp cache flush' ] ] ] ], 'Unknown setting @staging.move.hooks.restore in wp-cli.yml.' ],
			'timing is a string'    => [ [ 'hooks' => [ 'pull' => [ 'after' => 'wp cache flush' ] ] ], 'Invalid setting @staging.move.hooks.pull.after in wp-cli.yml: it must be a list.' ],
			'hook is blank'         => [ [ 'hooks' => [ 'pull' => [ 'after' => [ ' ' ] ] ] ], 'Invalid setting @staging.move.hooks.pull.after.0 in wp-cli.yml: it must be a non-empty string or a map.' ],
			'hook without command'  => [ [ 'hooks' => [ 'pull' => [ 'after' => [ [ 'where' => 'remote' ] ] ] ] ], 'Missing setting @staging.move.hooks.pull.after.0.command in wp-cli.yml.' ],
			'unknown key in a hook' => [
				[
					'hooks' => [
						'pull' => [
							'after' => [
								[
									'command' => 'wp cache flush',
									'wher'    => 'remote',
								],
							],
						],
					],
				],
				'Unknown setting @staging.move.hooks.pull.after.0.wher in wp-cli.yml.',
			],
			'unknown where'         => [
				[
					'hooks' => [
						'push' => [
							'after' => [
								'wp a',
								[
									'command' => 'wp b',
									'where'   => 'server',
								],
							],
						],
					],
				],
				'Invalid setting @staging.move.hooks.push.after.1.where in wp-cli.yml: it must be local or remote.',
			],
			'raise is a string'     => [
				[
					'hooks' => [
						'pull' => [
							'before' => [
								[
									'command' => 'wp b',
									'raise'   => 'false',
								],
							],
						],
					],
				],
				'Invalid setting @staging.move.hooks.pull.before.0.raise in wp-cli.yml: it must be true or false.',
			],
		];
	}
}
