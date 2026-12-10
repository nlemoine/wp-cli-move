<?php

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// WP-CLI's namespaced helpers (`WP_CLI\Utils\*`) are not autoloadable.
require_once dirname( __DIR__ ) . '/vendor/wp-cli/wp-cli/php/utils.php';

// Messages are captured instead of printed, tests can read them back.
WP_CLI::set_logger( new WP_CLI\Loggers\Execution() );

// Numbers are formatted after the locale of the environment: the same
// expectations everywhere, without thousands separator.
putenv( 'LC_ALL=C' );
