<?php

namespace n5s\WpCliMove\Tests;

use WP_CLI\Loggers\Execution;

/**
 * Captures what is logged, and also writes it to a stream standing for the terminal
 *
 * A status line writing to the same stream, the stream holds what the
 * terminal received, in order.
 */
final class TerminalLogger extends Execution {

	/**
	 * What `--debug` would show.
	 *
	 * @var list<string>
	 */
	public array $debugged = [];

	/**
	 * @var resource
	 */
	private $terminal;

	/**
	 * @param resource $terminal
	 */
	public function __construct( $terminal ) {
		parent::__construct();
		$this->terminal = $terminal;
	}

	/**
	 * @param string $message
	 * @param string|bool $group
	 */
	public function debug( $message, $group = false ) {
		$this->debugged[] = $message;
	}

	/**
	 * @param resource $handle
	 * @param string $str
	 */
	protected function write( $handle, $str ) {
		parent::write( $handle, $str );
		fwrite( $this->terminal, $str );
	}
}
