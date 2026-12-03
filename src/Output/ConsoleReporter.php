<?php

namespace n5s\WpCliMove\Output;

use Closure;
use LogicException;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use Throwable;
use WP_CLI;

/**
 * Prints a sync as one line per step, once the step is over
 *
 * Command lines are printed with `--verbose` and in a dry run. Nothing that
 * holds data (a stage name, a command line, a URL) goes through
 * `WP_CLI::colorize()`: it would eat the `%` sequences commands and URLs
 * contain. Only fixed color tokens are colorized.
 */
final class ConsoleReporter implements Reporter {

	/**
	 * @var Closure(): float
	 */
	private readonly Closure $clock;

	/**
	 * Width of the stage column: the longest stage name of the sync.
	 */
	private int $stage_width = 0;

	private ?Transfer $transfer = null;

	/**
	 * @var list<Content>
	 */
	private array $contents = [];

	private float $started_at = 0.0;

	/**
	 * Commands of the running step, null outside a step.
	 *
	 * @var list<string>|null
	 */
	private ?array $held_commands = null;

	/**
	 * Notes and warnings of the running step, null outside a step.
	 *
	 * @var list<Closure(): void>|null
	 */
	private ?array $held_messages = null;

	/**
	 * Steps that failed, to tell which one an exception comes from.
	 *
	 * @var list<array{exception: Throwable, title: string, stage: string}>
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
	 */
	public function __construct(
		private readonly bool $verbose,
		private readonly bool $dry_run,
		?Closure $clock = null,
	) {
		$this->clock = $clock ?? static fn(): float => hrtime( true ) / 1e9;
	}

	/**
	 * Print what is about to be synced, with what
	 *
	 * @param Transfer $transfer
	 * @param list<Content> $contents
	 * @param bool $ask_confirmation Ask before going on: the process ends here,
	 *                               as with any `WP_CLI::confirm()`, unless the answer is yes.
	 */
	public function print_introduction( Transfer $transfer, array $contents, bool $ask_confirmation = false ): void {
		$this->transfer    = $transfer;
		$this->contents    = $contents;
		$this->stage_width = max( mb_strlen( $transfer->local->stage->name ), mb_strlen( $transfer->remote->stage->name ) );

		if ( $this->dry_run ) {
			$this->print_line( 'Dry run: nothing is changed, the commands that would run are listed.' );
		}

		$remote = $transfer->remote->stage;
		$this->print_line(
			sprintf(
				Direction::Pull === $transfer->direction ? 'Pulling %s from %s (%s).' : 'Pushing %s to %s (%s).',
				$this->describe_contents(),
				$remote->name,
				$remote->connection->address( $remote->path )
			)
		);

		if ( $ask_confirmation ) {
			WP_CLI::confirm( sprintf( 'The %s of %s will be overwritten. Continue?', $this->describe_contents(), $transfer->destination()->stage->name ) );
		}

		$this->print_line( '' );

		// Started here: the time spent answering is not part of the sync.
		$this->started_at = ( $this->clock )();
	}

	/**
	 * Print that the sync is over
	 *
	 * @throws LogicException When the introduction was not printed.
	 */
	public function print_success(): void {
		$transfer = $this->transfer;
		if ( null === $transfer ) {
			throw new LogicException( 'The introduction must be printed first.' );
		}

		$this->separate();

		if ( $this->dry_run ) {
			WP_CLI::success( 'Dry run complete, nothing was changed.' );
			return;
		}

		WP_CLI::success(
			sprintf(
				Direction::Pull === $transfer->direction ? 'Pulled %s from %s in %s.' : 'Pushed %s to %s in %s.',
				$this->describe_contents(),
				$transfer->remote->stage->name,
				self::format_duration( ( $this->clock )() - $this->started_at )
			)
		);
	}

	/**
	 * The error message for an exception that stopped the sync
	 *
	 * A failed command names its step and stage, then shows the command line
	 * and what it printed. Any other exception keeps its own message.
	 */
	public function error_message( Throwable $exception ): string {
		if ( ! $exception instanceof ProcessFailedException ) {
			return $exception->getMessage();
		}

		foreach ( $this->failures as $failure ) {
			if ( $failure['exception'] !== $exception ) {
				continue;
			}

			$result = $exception->get_process_result();
			$lines  = [ "{$failure['title']} failed on {$failure['stage']}.", $result->command, $result->get_output() ];

			return implode( "\n", array_filter( $lines, fn( string $line ): bool => '' !== $line ) );
		}

		return $exception->getMessage();
	}

	public function step( Stage $stage, string $title, Closure $callback ): mixed {
		$this->held_commands = [];
		$this->held_messages = [];
		$started_at          = ( $this->clock )();

		try {
			$result = $callback();
		} catch ( Throwable $e ) {
			$this->failures[] = [
				'exception' => $e,
				'title'     => $title,
				'stage'     => $stage->name,
			];
			$this->end_step( $stage, $title, $this->dry_run ? 'failed' : 'failed after ' . self::format_duration( ( $this->clock )() - $started_at ) );
			throw $e;
		}

		$this->end_step( $stage, $title, $this->dry_run ? null : self::format_duration( ( $this->clock )() - $started_at ) );

		return $result;
	}

	public function note( string $message ): void {
		$this->print_message(
			function () use ( $message ): void {
				$this->print_line( $this->indentation() . $message );
			}
		);
	}

	public function warning( string $message ): void {
		$this->print_message(
			function () use ( $message ): void {
				WP_CLI::warning( $message );
				$this->last_line_blank = false;
			}
		);
	}

	public function command( Command $command, string $line ): void {
		if ( ! $this->shows_commands() ) {
			return;
		}

		if ( null !== $this->held_commands ) {
			$this->held_commands[] = $line;
			return;
		}

		$this->print_line( $this->stage_label( $command->stage, ! $command->remote ) . '  ' . $line );
	}

	/**
	 * Print the line of a step that is over, then what it reported
	 *
	 * @param Stage $stage
	 * @param string $title
	 * @param string|null $status In parentheses after the title, e.g. the duration.
	 */
	private function end_step( Stage $stage, string $title, ?string $status ): void {
		$commands            = $this->held_commands ?? [];
		$messages            = $this->held_messages ?? [];
		$this->held_commands = null;
		$this->held_messages = null;

		if ( $this->shows_commands() ) {
			// Between steps rather than after each one: a note reported right
			// after a step (e.g. the backup path) stays with it.
			$this->separate();
		}

		$this->print_line( $this->stage_label( $stage->name, $stage->current ) . '  ' . $title . ( null === $status ? '' : " ({$status})" ) );

		foreach ( $commands as $line ) {
			$this->print_line( $this->indentation() . $line );
		}

		foreach ( $messages as $callback ) {
			$callback();
		}
	}

	/**
	 * Print a note or a warning, after the line of the running step if any
	 *
	 * @param Closure(): void $callback Prints the message.
	 */
	private function print_message( Closure $callback ): void {
		if ( null === $this->held_messages ) {
			$callback();
			return;
		}

		$this->held_messages[] = $callback;
	}

	/**
	 * A stage name padded to the stage column, green for the install `wp move` runs in
	 *
	 * @param string $name
	 * @param bool $current
	 */
	private function stage_label( string $name, bool $current ): string {
		$padding = str_repeat( ' ', max( 0, $this->stage_width - mb_strlen( $name ) ) );

		return WP_CLI::colorize( $current ? '%G' : '%R' ) . $name . WP_CLI::colorize( '%n' ) . $padding;
	}

	/**
	 * Spaces up to the title column
	 */
	private function indentation(): string {
		return str_repeat( ' ', $this->stage_width + 2 );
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
	 * The contents synced, e.g. `database and uploads`
	 */
	private function describe_contents(): string {
		$names = array_map(
			fn( Content $content ): string => match ( $content ) {
				Content::Database => 'database',
				Content::Uploads  => 'uploads',
			},
			$this->contents
		);

		return implode( ' and ', $names );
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
