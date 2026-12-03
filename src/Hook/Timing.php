<?php

namespace n5s\WpCliMove\Hook;

/**
 * When a hook runs, relative to the sync
 */
enum Timing: string {
	case Before = 'before';
	case After  = 'after';
}
