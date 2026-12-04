<?php

namespace n5s\WpCliMove\Process;

/**
 * Whether a command changes anything
 *
 * A read runs even in a dry run, so the printed sequence stays accurate. A
 * command is a write unless declared otherwise: a forgotten declaration then
 * skips a read in a dry run instead of running a write.
 */
enum Effect {
	case Read;
	case Write;
}
