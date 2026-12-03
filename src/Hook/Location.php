<?php

namespace n5s\WpCliMove\Hook;

/**
 * Where a hook runs: the `where` key of a hook
 *
 * Local is the install `wp move` runs in, remote the alias it syncs with,
 * whatever the direction.
 */
enum Location: string {
	case Local  = 'local';
	case Remote = 'remote';
}
