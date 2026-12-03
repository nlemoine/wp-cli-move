<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Output\StatusLine;
use PHPUnit\Framework\TestCase;

/**
 * The bytes StatusLine writes.
 */
final class StatusLineTest extends TestCase {

	/**
	 * @var resource
	 */
	private $stream;

	protected function setUp(): void {
		$stream = fopen( 'php://memory', 'w+' );
		$this->assertIsResource( $stream );
		$this->stream = $stream;
	}

	protected function tearDown(): void {
		fclose( $this->stream );
	}

	public function test_a_line_is_rewritten_then_cleared(): void {
		$status_line = new StatusLine( 80, $this->stream );

		$status_line->show( '@prod  ', 'Export database (0.0s)' );
		$this->assertSame( "\r@prod  Export database (0.0s)\033[K", $this->written() );

		$status_line->show( '@prod  ', 'Export database (0.1s)  Dumping wp_posts' );
		$this->assertSame( "\r@prod  Export database (0.1s)  Dumping wp_posts\033[K", $this->written() );

		$status_line->clear();
		$this->assertSame( "\r\033[K", $this->written() );
	}

	public function test_clearing_nothing_writes_nothing(): void {
		$status_line = new StatusLine( 80, $this->stream );

		$status_line->clear();
		$this->assertSame( '', $this->written() );

		$status_line->show( '@prod  ', 'Export database (0.0s)' );
		$status_line->clear();
		$this->written();
		$status_line->clear();
		$this->assertSame( '', $this->written() );
	}

	public function test_the_text_is_cut_to_the_columns_but_the_last(): void {
		// 7 columns of label, 16 - 1 - 7 = 8 left.
		( new StatusLine( 16, $this->stream ) )->show( '@prod  ', 'Export database (12.4s)' );

		$this->assertSame( "\r@prod  Export d\033[K", $this->written() );
	}

	public function test_multibyte_text_is_cut_on_its_visible_width(): void {
		$status_line = new StatusLine( 12, $this->stream );

		// 12 - 1 - 4 = 7 columns: accented letters take one, CJK ones two.
		$status_line->show( '@p  ', 'Répliqué ça' );
		$this->assertSame( "\r@p  Répliqu\033[K", $this->written() );

		$status_line->show( '@p  ', '日本語のファイル' );
		$this->assertSame( "\r@p  日本語\033[K", $this->written() );
	}

	public function test_the_colors_of_the_label_take_no_column(): void {
		$label = "\033[31;1m@prod\033[0m  ";

		( new StatusLine( 16, $this->stream ) )->show( $label, 'Export database (12.4s)' );

		$this->assertSame( "\r{$label}Export d\033[K", $this->written() );
	}

	public function test_a_label_wider_than_the_terminal_is_cut_too(): void {
		$status_line = new StatusLine( 8, $this->stream );

		// Exactly the room there is: no text.
		$status_line->show( "\033[31;1m@prod\033[0m  ", 'Export database' );
		$this->assertSame( "\r\033[31;1m@prod\033[0m  \033[K", $this->written() );

		$status_line->show( "\033[31;1m@production\033[0m  ", 'Export database' );
		$this->assertSame( "\r@produc\033[K", $this->written() );
	}

	/**
	 * What was written since the last call
	 */
	private function written(): string {
		rewind( $this->stream );
		$written = (string) stream_get_contents( $this->stream );
		ftruncate( $this->stream, 0 );
		rewind( $this->stream );

		return $written;
	}
}
