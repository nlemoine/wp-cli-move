<?php

namespace n5s\WpCliMove\Sync;

/**
 * Which way a sync goes, seen from the install `wp move` runs in
 */
enum Direction: string {
	case Pull = 'pull';
	case Push = 'push';
}
