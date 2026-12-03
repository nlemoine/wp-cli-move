<?php

namespace n5s\WpCliMove\Sync;

/**
 * What a sync can move, backed by its command line flag
 */
enum Content: string {
	case Database = 'db';
	case Uploads  = 'uploads';
}
