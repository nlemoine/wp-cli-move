<?php

use n5s\WpCliMove\Model\Alias;

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

$wp_cli_move_autoloader = __DIR__ . '/vendor/autoload.php';

if ( file_exists( $wp_cli_move_autoloader ) ) {
	require_once $wp_cli_move_autoloader;
}

WP_CLI::add_command(
	'move',
	n5s\WpCliMove\MoveCommand::class,
	[
		'before_invoke' => function (): void {
			$runner = WP_CLI::get_runner();

			if ( array_key_exists( Alias::LOCAL_ALIAS, n5s\WpCliMove\MoveCommand::normalize_aliases( $runner->aliases ) ) ) {
				WP_CLI::error(
					sprintf( '"%s" is a reserved alias name by the `move` command, Please rename your alias.', Alias::LOCAL_ALIAS )
				);
			}

			if ( null !== $runner->alias ) {
				WP_CLI::error( 'You cannot use the `move` command with an alias.' );
			}
		},
	]
);
