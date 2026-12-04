<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Hook\Hook;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which hooks are one single WP-CLI command.
 */
final class HookTest extends TestCase {

	/**
	 * @dataProvider provide_commands
	 */
	#[DataProvider( 'provide_commands' )]
	public function test_the_wp_command( string $command, ?string $expected ): void {
		$this->assertSame( $expected, ( new Hook( $command ) )->get_wp_command() );
	}

	/**
	 * @return array<string, array{string, string|null}>
	 */
	public static function provide_commands(): array {
		return [
			'wp command'                       => [ 'wp cache flush', 'cache flush' ],
			'blanks around'                    => [ "  wp  cache flush \n", 'cache flush' ],
			'tab after wp'                     => [ "wp\tcache flush", 'cache flush' ],
			'operator in single quotes'        => [ "wp option update x 'a & b'", "option update x 'a & b'" ],
			'operator in double quotes'        => [ 'wp option update url "https://x/?a=1&b=2"', 'option update url "https://x/?a=1&b=2"' ],
			'escaped quote in double quotes'   => [ 'wp option update x "a \" | b"', 'option update x "a \" | b"' ],
			'escaped operator'                 => [ 'wp a \; b', 'a \; b' ],
			'backslash in single quotes'       => [ "wp a 'b\\' ; c", null ],
			'substitution'                     => [ 'wp post delete $(wp post list --post_type=revision --format=ids) --force', null ],
			'backticks'                        => [ 'wp option update x `date`', null ],
			'variable'                         => [ 'wp option update x $HOME', null ],
			'substitution in double quotes'    => [ 'wp option update x "$(date)"', null ],
			'backticks in double quotes'       => [ 'wp option update x "`date`"', null ],
			'variable in single quotes'        => [ "wp eval 'echo \$wpdb->prefix;'", "eval 'echo \$wpdb->prefix;'" ],
			'backticks in single quotes'       => [ "wp option update x '`date`'", "option update x '`date`'" ],
			'escaped dollar'                   => [ 'wp option update x \$HOME', 'option update x \$HOME' ],
			'escaped dollar in double quotes'  => [ 'wp option update x "\$HOME"', 'option update x "\$HOME"' ],
			'and'                              => [ 'wp a && wp b', null ],
			'semicolon'                        => [ 'wp a; wp b', null ],
			'background'                       => [ 'wp a &', null ],
			'pipe'                             => [ 'wp a | grep b', null ],
			'output redirection'               => [ 'wp db export - > f', null ],
			'input redirection'                => [ 'wp db import - < f', null ],
			'new line'                         => [ "wp a\nwp b", null ],
			'new line after wp'                => [ "wp\ncache flush", null ],
			'wp alone'                         => [ 'wp', null ],
			'wp and blanks'                    => [ 'wp   ', null ],
			'wp command with its own alias'    => [ 'wp @staging cache flush', null ],
			'other binary starting with wp'    => [ 'wpx foo', null ],
			'other binary'                     => [ 'npm run build', null ],
			'wp later in the line'             => [ 'cd x && wp cache flush', null ],
			'unbalanced single quote'          => [ "wp option update x 'a", null ],
			'unbalanced double quote'          => [ 'wp option update x "a', null ],
			'operator after a closed quote'    => [ "wp option update x 'a' | cat", null ],
			'path to wp is not the wp command' => [ '/usr/local/bin/wp cache flush', null ],
		];
	}
}
