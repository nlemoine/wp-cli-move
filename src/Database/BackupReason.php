<?php

namespace n5s\WpCliMove\Database;

/**
 * What a database backup was taken before, part of its file name
 */
enum BackupReason: string {

	case Pull    = 'pull';
	case Push    = 'push';
	case Restore = 'restore';
}
