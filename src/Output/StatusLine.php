<?php

namespace n5s\WpCliMove\Output;

/**
 * One line of a terminal, rewritten in place
 *
 * The line never wraps: a rewrite returns to its start with a carriage
 * return, which only reaches the start of the last row of a wrapped line.
 */
final class StatusLine {

	/**
	 * @var resource
	 */
	private $stream;

	/**
	 * Whether something is shown, to be cleared.
	 */
	private bool $shown = false;

	/**
	 * @param int $columns Width of the terminal.
	 * @param resource|null $stream Where to write, STDOUT when null.
	 */
	public function __construct(
		private readonly int $columns,
		$stream = null,
	) {
		$this->stream = $stream ?? STDOUT;
	}

	/**
	 * Replace the line with a new text
	 *
	 * @param string $label Shown first, may hold color escape sequences: only cut on a terminal narrower than it.
	 * @param string $text Shown after the label, plain text: cut to what the terminal has room for.
	 */
	public function show( string $label, string $text ): void {
		// One column is left free: a terminal may wrap as soon as the last
		// one is written to.
		$width       = max( 0, $this->columns - 1 );
		$plain_label = self::strip_escape_sequences( $label );
		$label_width = \cli\strwidth( $plain_label );

		$line = $label_width > $width
			// A terminal narrower than the label: it is cut too, without its colors.
			? self::cut( $plain_label, $width )
			: $label . self::cut( $text, $width - $label_width );

		$this->write( "\r" . $line . "\033[K" );
		$this->shown = true;
	}

	/**
	 * Erase the line, leaving the cursor at its start
	 */
	public function clear(): void {
		if ( ! $this->shown ) {
			return;
		}

		$this->write( "\r\033[K" );
		$this->shown = false;
	}

	private function write( string $bytes ): void {
		fwrite( $this->stream, $bytes );
		fflush( $this->stream );
	}

	/**
	 * Cut a text to a number of columns
	 *
	 * With WP-CLI's own functions: they do without the mbstring extension,
	 * which WP-CLI does not require.
	 */
	private static function cut( string $text, int $columns ): string {
		return (string) \cli\safe_substr( $text, 0, $columns, true );
	}

	private static function strip_escape_sequences( string $text ): string {
		return (string) preg_replace( '/\e\[[0-?]*[ -\/]*[@-~]/', '', $text );
	}
}
