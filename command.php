<?php

use n5s\WpCliMove\MoveCommand;
use n5s\WpCliMove\WpCli\AliasRepository;

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

$wp_cli_move_autoloader = __DIR__ . '/vendor/autoload.php';

// Only when nothing loads the package yet. Required by a project through a
// Composer path repository, this file is in a checkout (the project links to
// it), whose own vendor directory holds its development dependencies: another
// WP-CLI and its commands, which must not be loaded into the running one.
if ( ! class_exists( MoveCommand::class ) && file_exists( $wp_cli_move_autoloader ) ) {
	require_once $wp_cli_move_autoloader;
}

/*
 * Loads the classes of this copy of the package.
 *
 * Two copies can be installed: one with `wp package install`, one as a
 * dependency of the project. Composer loads this file once, from the first
 * copy it meets, and that copy registers the command. But the autoloader of
 * the project, registered later by wp-config.php, puts itself first: every
 * class still unloaded would come from the other copy, whatever its version.
 * This autoloader is put first again right before the command runs, so the
 * command only runs the classes it was released with.
 */
$wp_cli_move_load_class = static function ( string $class_name ): void {
	$prefix = 'n5s\\WpCliMove\\';
	if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
		return;
	}

	$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
	if ( is_file( $file ) ) {
		require_once $file;
	}
};

WP_CLI::add_command(
	'move',
	MoveCommand::class,
	[
		'before_invoke' => static function () use ( $wp_cli_move_load_class ): void {
			// Unregistered first: registering it again would leave it where it is.
			spl_autoload_unregister( $wp_cli_move_load_class );
			spl_autoload_register( $wp_cli_move_load_class, true, true );
			WP_CLI::debug( sprintf( 'Running wp-cli-move from %s.', __DIR__ ), 'move' );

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
