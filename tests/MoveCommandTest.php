<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\MoveCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the alias handling in MoveCommand.
 */
final class MoveCommandTest extends TestCase {

	public function test_normalize_aliases_keeps_wp_cli_2_aliases(): void {
		// WP-CLI 2.x keys aliases and group members with their `@` prefix.
		$aliases = [
			'@all'     => 'Run command against every registered alias.',
			'@staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
			'@group'   => [ '@staging', '@prod' ],
		];

		$this->assertSame( $aliases, MoveCommand::normalize_aliases( $aliases ) );
	}

	public function test_normalize_aliases_prefixes_wp_cli_3_aliases(): void {
		// WP-CLI 3.x strips the `@` prefix from keys and group members.
		$this->assertSame(
			[
				'@all'     => 'Run command against every registered alias.',
				'@staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
				'@group'   => [ '@staging', '@prod' ],
			],
			MoveCommand::normalize_aliases(
				[
					'all'     => 'Run command against every registered alias.',
					'staging' => [ 'ssh' => 'deploy@example.com/var/www' ],
					'group'   => [ 'staging', 'prod' ],
				]
			)
		);
	}

	/**
	 * @return iterable<string, array{array<mixed>|string, bool}>
	 */
	public static function alias_group_provider(): iterable {
		yield 'group' => [ [ '@staging', '@prod' ], true ];
		yield 'alias' => [ [ 'ssh' => 'deploy@example.com/var/www' ], false ];
		// Regression: WP-CLI 3 keeps list settings, they used to reach preg_match().
		yield 'alias with ssh-args' => [
			[
				'ssh'      => 'deploy@example.com/var/www',
				'ssh-args' => [ '-oStrictHostKeyChecking=no' ],
			],
			false,
		];
		yield 'empty alias' => [ [], false ];
		yield '@all description' => [ 'Run command against every registered alias.', false ];
	}

	/**
	 * @dataProvider alias_group_provider
	 *
	 * @param array<mixed>|string $config
	 */
	#[DataProvider( 'alias_group_provider' )]
	public function test_is_alias_group( array|string $config, bool $expected ): void {
		$this->assertSame( $expected, MoveCommand::is_alias_group( $config ) );
	}

	public function test_normalize_aliases_leaves_alias_config_values_untouched(): void {
		$config = [
			'path' => '/var/www',
			'url'  => 'https://example.com',
		];

		$this->assertSame( [ '@local' => $config ], MoveCommand::normalize_aliases( [ 'local' => $config ] ) );
	}
}
