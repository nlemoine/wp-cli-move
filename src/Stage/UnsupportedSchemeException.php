<?php

namespace n5s\WpCliMove\Stage;

use RuntimeException;

/**
 * Thrown by a connection rsync cannot use
 *
 * It does not name the stage: the caller composes the message the user sees.
 */
final class UnsupportedSchemeException extends RuntimeException {

	public function __construct( public readonly string $scheme ) {
		parent::__construct( sprintf( 'rsync cannot reach a stage over %s.', $scheme ) );
	}
}
