<?php

use n5s\WpCliMove\WpCli\AliasRepository;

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

			if ( AliasRepository::from_runner( $runner )->has( AliasRepository::LOCAL ) ) {
				WP_CLI::error(
					sprintf( '"%s" is a reserved alias name by the `move` command, Please rename your alias.', AliasRepository::LOCAL )
				);
			}

			if ( null !== $runner->alias ) {
				WP_CLI::error( 'You cannot use the `move` command with an alias.' );
			}
		},
	]
);
