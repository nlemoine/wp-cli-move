<?php

namespace n5s\WpCliMove\Output;

use Closure;
use LogicException;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessListener;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Stage\Stage;
use RuntimeException;
use Throwable;
use WP_CLI;

/**
 * Prints a pull, a push or a restore step by step, once each step is over
 *
 * A step is its title, then what it has to tell (one line, e.g. how many
 * replacements were made), then its command lines, dimmed, with `--verbose`
 * and in a dry run. What the commands printed is only shown with `--debug`.
 * Nothing that holds data (a stage name, a command line, a URL) goes through
 * `WP_CLI::colorize()`: it would eat the `%` sequences commands and URLs
 * contain. Only fixed color tokens are colorized.
 *
 * On a terminal, the running step is shown on a status line, rewritten on
 * every tick of the running process with the time elapsed and what the
 * process last printed. Nothing else is printed while it is shown: what a
 * step reports is held until the step is over.
 */
final class ConsoleReporter implements Reporter, ProcessListener {

	/**
	 * Bytes kept of a line the running process has not ended yet.
	 */
	private const PARTIAL_LINE_LIMIT = 1024;

	/**
	 * What a step reports is printed under its title: past its mark and a space.
	 */
	private const INDENTATION = '  ';

	/**
	 * Marks the line of a step that succeeded.
	 */
	private const DONE = '✔';

	/**
	 * Marks the line of a step that failed.
	 */
	private const FAILED = '✖';

	/**
	 * Marks the line of a step a dry run lists: it did not run.
	 */
	private const LISTED = '•';

	/**
	 * Frames of the mark of the running step, one per tenth of a second.
	 */
	private const RUNNING = [ '⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏' ];

	/**
	 * @var Closure(): float
	 */
	private readonly Closure $clock;

	/**
	 * The stages of the command, colored where a title names them.
	 *
	 * @var list<Stage>
	 */
	private array $stages = [];

	/**
	 * When the introduction was printed, null before.
	 */
	private ?float $started_at = null;

	/**
	 * Commands of the running step, null outside a step.
	 *
	 * @var list<ProcessResult>|null
	 */
	private ?array $held_commands = null;

	/**
	 * What the status line shows of the running step, null outside a step.
	 *
	 * @var array{title: string, started_at: float}|null
	 */
	private ?array $running_step = null;

	/**
	 * Last line the running process ended, as the status line shows it.
	 */
	private string $last_output_line = '';

	/**
	 * What the running process printed after its last line feed.
	 */
	private string $partial_output_line = '';

	/**
	 * Notes of the running step, null outside a step.
	 *
	 * @var list<string>|null
	 */
	private ?array $held_notes = null;

	/**
	 * Warnings of the running step, null outside a step.
	 *
	 * @var list<string>|null
	 */
	private ?array $held_warnings = null;

	/**
	 * Steps that failed, to tell which one an exception comes from.
	 *
	 * @var list<array{exception: Throwable, title: string}>
	 */
	private array $failures = [];

	/**
	 * Whether the last line printed is empty (true before anything is).
	 */
	private bool $last_line_blank = true;

	/**
	 * @param bool $verbose Print the command lines of each step.
	 * @param bool $dry_run Print the command lines that would run, without durations.
	 * @param (Closure(): float)|null $clock Current time in seconds, only differences matter.
	 * @param StatusLine|null $status_line Shows the running step, null when the output is not a terminal.
	 * @param Confirmation $confirmation Asks the question of the introduction.
	 * @param bool $debug Whether `--debug` shows what commands printed: the output is not cleaned for nothing.
	 */
	public function __construct(
		private readonly bool $verbose,
		private readonly bool $dry_run,
		?Closure $clock = null,
		private readonly ?StatusLine $status_line = null,
		private readonly Confirmation $confirmation = new Confirmation(),
		private readonly bool $debug = false,
	) {
		$this->clock = $clock ?? static fn(): float => hrtime( true ) / 1e9;
	}

	/**
	 * Print what is about to happen
	 *
	 * The sentences are composed by whoever knows the command ({@see Messages}).
	 *
	 * @param string $introduction One sentence, e.g. `Pulling database from @prod (...).`
	 * @param list<Stage> $stages The stages of the command: titles color their names.
	 * @param string|null $confirmation A question to ask before going on, null to
	 *                                  ask none: the process ends there, as with
	 *                                  any `WP_CLI::confirm()`, unless the answer is yes.
	 * @throws RuntimeException When the question cannot be answered.
	 */
	public function print_introduction( string $introduction, array $stages, ?string $confirmation = null ): void {
		$this->stages = $stages;

		if ( $this->dry_run ) {
			$this->print_line( 'Dry run: nothing is changed, the commands that would run are listed.' );
		}

		$this->print_line( $introduction );

		// Anything but a yes ends the process there, quietly and as a success:
		// what `WP_CLI::confirm()` does.
		if ( null !== $confirmation && ! $this->confirmation->ask( $confirmation ) ) {
			WP_CLI::halt( 0 );
		}

		$this->print_line( '' );

		// Started here: the time spent answering is not part of the command.
		$this->started_at = ( $this->clock )();
	}

	/**
	 * Print that the command is over
	 *
	 * @param string $summary What was done, e.g. `Pulled database from @prod`:
	 *                        the duration is appended. Not printed in a dry run.
	 * @throws LogicException When the introduction was not printed.
	 */
	public function print_success( string $summary ): void {
		$started_at = $this->started_at;
		if ( null === $started_at ) {
			throw new LogicException( 'The introduction must be printed first.' );
		}

		$this->separate();

		if ( $this->dry_run ) {
			WP_CLI::success( 'Dry run complete, nothing was changed.' );
			return;
		}

		WP_CLI::success( sprintf( '%s in %s.', $summary, self::format_duration( ( $this->clock )() - $started_at ) ) );
	}

	/**
	 * The error message for an exception that stopped the sync
	 *
	 * A failed command names its step and stage, then shows the command line
	 * and what it printed. Any other exception keeps its own message.
	 */
	public function error_message( Throwable $exception ): string {
		// Messages quote what stages printed or hold (a home URL, a path):
		// an escape sequence there would reach the terminal.
		return self::clean_text( $this->describe_error( $exception ) );
	}

	private function describe_error( Throwable $exception ): string {
		if ( ! $exception instanceof ProcessFailedException ) {
			return $exception->getMessage();
		}

		foreach ( $this->failures as $failure ) {
			if ( $failure['exception'] !== $exception ) {
				continue;
			}

			$result = $exception->get_process_result();
			// The title names the stage.
			$lines = [ "{$failure['title']} failed.", $result->command, $result->get_output() ];

			return implode( "\n", array_filter( $lines, fn( string $line ): bool => '' !== $line ) );
		}

		return $exception->getMessage();
	}

	public function step( Stage $stage, string $title, Closure $callback ): mixed {
		$this->held_commands = [];
		$this->held_notes    = [];
		$this->held_warnings = [];
		$started_at          = ( $this->clock )();

		// A read run before the step printed it.
		$this->forget_output();

		if ( $this->shows_commands() ) {
			// Steps followed by their commands are told apart by an empty line,
			// printed before the step runs: its status line is then drawn where
			// its final line will be. What is reported right after a step stays
			// with it.
			$this->separate();
		}

		$this->running_step = [
			'title'      => $title,
			'started_at' => $started_at,
		];
		$this->draw_status_line();

		try {
			$result = $callback();
		} catch ( Throwable $e ) {
			$this->failures[] = [
				'exception' => $e,
				'title'     => $title,
			];
			$this->end_step( false, $title, $this->dry_run ? 'failed' : 'failed after ' . self::format_duration( ( $this->clock )() - $started_at ) );
			throw $e;
		}

		$this->end_step( true, $title, $this->dry_run ? null : self::format_duration( ( $this->clock )() - $started_at ) );

		return $result;
	}

	public function note( string $message ): void {
		if ( null !== $this->held_notes ) {
			$this->held_notes[] = $message;
			return;
		}

		$this->print_note( $message );
	}

	public function warning( string $message ): void {
		if ( null !== $this->held_warnings ) {
			$this->held_warnings[] = $message;
			return;
		}

		$this->print_warning( $message );
	}

	public function command( Command $command, ProcessResult $result ): void {
		// The next command of the step starts from scratch.
		$this->forget_output();

		if ( null !== $this->held_commands ) {
			$this->held_commands[] = $result;
			return;
		}

		if ( $this->shows_commands() ) {
			$this->print_line( self::INDENTATION . $this->dim( "{$command->stage} {$result->command}" ) );
		}

		$this->debug_command_output( $result );
	}

	public function on_output( string $output ): void {
		if ( ! $this->shows_status_line() ) {
			return;
		}

		$lines   = explode( "\n", $this->partial_output_line . $output );
		$partial = (string) array_pop( $lines );

		// A process that never ends its line (rsync rewrites its progress
		// with carriage returns) must not fill the memory: only the start of
		// its current state is kept, which is what the status line shows. A
		// carriage return at the end is kept, the next chunk tells whether it
		// ends the line or rewrites it.
		$this->partial_output_line = substr( self::resolve_carriage_returns( $partial ), 0, self::PARTIAL_LINE_LIMIT )
			. ( str_ends_with( $partial, "\r" ) ? "\r" : '' );

		foreach ( array_reverse( $lines ) as $line ) {
			$line = self::status_text( $line );
			if ( '' !== $line ) {
				$this->last_output_line = $line;
				break;
			}
		}
	}

	public function on_tick(): void {
		$this->draw_status_line();
	}

	/**
	 * Print a step that is over: its line, what it has to tell, its commands, what went wrong
	 *
	 * @param bool $succeeded
	 * @param string $title
	 * @param string|null $status After the title, e.g. the duration.
	 */
	private function end_step( bool $succeeded, string $title, ?string $status ): void {
		$commands            = $this->held_commands ?? [];
		$notes               = $this->held_notes ?? [];
		$warnings            = $this->held_warnings ?? [];
		$this->held_commands = null;
		$this->held_notes    = null;
		$this->held_warnings = null;
		$this->running_step  = null;
		$this->forget_output();
		$this->status_line?->clear();

		if ( ! $succeeded ) {
			$mark = $this->color( '%R', self::FAILED );
		} elseif ( $this->dry_run ) {
			$mark = $this->dim( self::LISTED );
		} else {
			$mark = $this->color( '%G', self::DONE );
		}

		$this->print_line( "{$mark} {$this->color_stages( $title )}" . ( null === $status ? '' : '  ' . $this->dim( $status ) ) );

		foreach ( $notes as $note ) {
			$this->print_note( $note );
		}

		foreach ( $commands as $result ) {
			if ( $this->shows_commands() ) {
				$this->print_line( self::INDENTATION . $this->dim( $result->command ) );
			}

			$this->debug_command_output( $result );
		}

		foreach ( $warnings as $warning ) {
			$this->print_warning( $warning );
		}
	}

	/**
	 * Print a note on one line: it may come from what a command printed (the last line of a hook)
	 */
	private function print_note( string $message ): void {
		$this->print_line( self::INDENTATION . self::clean_line( self::resolve_carriage_returns( $message ), true ) );
	}

	private function print_warning( string $message ): void {
		WP_CLI::warning( self::clean_text( $message ) );
		$this->last_line_blank = false;
	}

	/**
	 * Tell what a command printed, with `--debug`
	 *
	 * Verbatim, line by line, but for what only makes sense on a terminal:
	 * a line rewritten with carriage returns (rsync's progress) keeps its
	 * final state, escape sequences and control characters are removed.
	 */
	private function debug_command_output( ProcessResult $result ): void {
		// Up to 16 MB of rsync progress per step otherwise.
		if ( $this->dry_run || ! $this->debug ) {
			return;
		}

		$lines = [];
		foreach ( explode( "\n", $result->stdout . "\n" . $result->stderr ) as $line ) {
			$line = rtrim( self::clean_line( self::resolve_carriage_returns( $line ), false ) );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}

		if ( [] !== $lines ) {
			WP_CLI::debug( "Output of {$result->command}\n" . implode( "\n", $lines ), 'move' );
		}
	}

	/**
	 * Show the running step on the status line, with the time elapsed and what the running process last printed
	 *
	 * The last line it ended, then the line it is printing: for rsync, the
	 * file being transferred then its progress.
	 */
	private function draw_status_line(): void {
		$status_line  = $this->status_line;
		$running_step = $this->running_step;
		if ( null === $status_line || null === $running_step || $this->dry_run ) {
			return;
		}

		$elapsed = ( $this->clock )() - $running_step['started_at'];
		$frame   = self::RUNNING[ (int) round( max( 0.0, $elapsed ) * 10 ) % count( self::RUNNING ) ];
		$texts   = [ $running_step['title'], self::format_duration( $elapsed ), $this->last_output_line, self::status_text( $this->partial_output_line ) ];

		$status_line->show(
			$frame . ' ',
			implode( '  ', array_filter( $texts, static fn( string $text ): bool => '' !== $text ) )
		);
	}

	/**
	 * Forget what the running process printed
	 */
	private function forget_output(): void {
		$this->last_output_line    = '';
		$this->partial_output_line = '';
	}

	/**
	 * A dry run runs no long command, and its steps show no duration.
	 */
	private function shows_status_line(): bool {
		return null !== $this->status_line && ! $this->dry_run;
	}

	/**
	 * Color the names of the stages in a title: green for the install `wp move` runs in, red for the other
	 *
	 * The status line shows titles uncolored: it measures its text, colors
	 * would count as columns.
	 */
	private function color_stages( string $title ): string {
		$colors = [];
		foreach ( $this->stages as $stage ) {
			$colors[ $stage->name ] = $stage->current ? '%G' : '%R';
		}

		if ( [] === $colors ) {
			return $title;
		}

		// The longest names first: `@prod` must not be found in `@production`.
		$names = array_keys( $colors );
		usort( $names, static fn( string $a, string $b ): int => strlen( $b ) - strlen( $a ) );
		$pattern = '/(?<![\w.@-])(' . implode( '|', array_map( static fn( string $name ): string => preg_quote( $name, '/' ), $names ) ) . ')(?![\w.-])/';

		// The name is put between the color tokens, never colorized itself.
		return (string) preg_replace_callback(
			$pattern,
			fn( array $matches ): string => $this->color( $colors[ $matches[1] ], $matches[1] ),
			$title
		);
	}

	/**
	 * A fixed text in a color
	 *
	 * @param string $token A `WP_CLI::colorize()` token, e.g. `%G`.
	 * @param string $text Never data: only the token is colorized.
	 */
	private function color( string $token, string $text ): string {
		return WP_CLI::colorize( $token ) . $text . WP_CLI::colorize( '%n' );
	}

	/**
	 * A text that matters less than what surrounds it: a command line
	 *
	 * Faint rather than gray: a terminal that does not know the attribute
	 * shows the text as usual, where a gray may be the background color of
	 * the theme (Solarized).
	 */
	private function dim( string $text ): string {
		$reset = WP_CLI::colorize( '%n' );

		// Empty when colors are off (--no-color, or an output that is not a terminal).
		return '' === $reset ? $text : "\033[2m" . $text . $reset;
	}

	private function shows_commands(): bool {
		return $this->verbose || $this->dry_run;
	}

	/**
	 * Print an empty line, unless the last line printed is one
	 */
	private function separate(): void {
		if ( ! $this->last_line_blank ) {
			$this->print_line( '' );
		}
	}

	private function print_line( string $line ): void {
		WP_CLI::log( $line );
		$this->last_line_blank = '' === $line;
	}

	/**
	 * What a terminal shows of a line rewritten with carriage returns: what follows the last one
	 *
	 * A carriage return at the end of the line rewrites nothing (a Windows
	 * line ending, or a rewrite to come).
	 */
	private static function resolve_carriage_returns( string $line ): string {
		$line     = rtrim( $line, "\r" );
		$position = strrpos( $line, "\r" );

		return false === $position ? $line : substr( $line, $position + 1 );
	}

	/**
	 * A line of output as the status line shows it: on one row, without the columns padding of a progress
	 */
	private static function status_text( string $line ): string {
		$line = self::clean_line( self::resolve_carriage_returns( $line ), true );

		return trim( (string) preg_replace( '/ {2,}/', ' ', $line ) );
	}

	/**
	 * Remove from a line of output what only makes sense on a terminal: escape sequences, control characters
	 *
	 * @param string $line
	 * @param bool $expand_tabs Replace tabs with a space, for a line whose width must be known.
	 */
	/**
	 * Clean every line of a text, line breaks kept
	 */
	private static function clean_text( string $text ): string {
		return implode( "\n", array_map( fn( string $line ): string => self::clean_line( self::resolve_carriage_returns( $line ), false ), explode( "\n", $text ) ) );
	}

	private static function clean_line( string $line, bool $expand_tabs ): string {
		// CSI sequences (colors, cursor moves), OSC sequences (titles, links), then any other escape.
		$line = (string) preg_replace( '/\e\[[0-?]*[ -\/]*[@-~]|\e\][^\a\e]*(?:\a|\e\\\\)?|\e[@-_]?/', '', $line );
		if ( $expand_tabs ) {
			$line = str_replace( "\t", ' ', $line );
		}

		return (string) preg_replace( '/[\x00-\x08\x0A-\x1F\x7F]/', '', $line );
	}

	/**
	 * Format a duration, e.g. `0.4s`, `12.4s`, `1m 05s`
	 *
	 * @param float $seconds
	 */
	private static function format_duration( float $seconds ): string {
		$tenths = (int) round( max( 0.0, $seconds ) * 10 );
		if ( $tenths < 600 ) {
			return sprintf( '%.1fs', $tenths / 10 );
		}

		$whole = (int) round( $seconds );

		return sprintf( '%dm %02ds', intdiv( $whole, 60 ), $whole % 60 );
	}
}
