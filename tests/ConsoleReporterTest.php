<?php

namespace n5s\WpCliMove\Tests;

use cli\Colors;
use LogicException;
use n5s\WpCliMove\Output\ConsoleReporter;
use n5s\WpCliMove\Output\Messages;
use n5s\WpCliMove\Output\StatusLine;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use WP_CLI;

/**
 * What ConsoleReporter prints (colors off, unless a test turns them on).
 */
final class ConsoleReporterTest extends TestCase {

	private const BACKUP = '/srv/local/local-backup_2026-12-03_10-12-01.sql.gz';

	private TerminalLogger $logger;

	/**
	 * What a terminal would receive: the logged lines and the status line, in order.
	 *
	 * @var resource
	 */
	private $terminal;

	/**
	 * The time the reporter reads, in seconds: steps move it forward.
	 */
	private float $now = 0.0;

	protected function setUp(): void {
		$terminal = fopen( 'php://memory', 'w+' );
		$this->assertIsResource( $terminal );
		$this->terminal = $terminal;
		$this->logger   = new TerminalLogger( $terminal );
		WP_CLI::set_logger( $this->logger );
		$this->now = 0.0;
	}

	protected function tearDown(): void {
		fclose( $this->terminal );
	}

	public function test_a_database_pull(): void {
		$this->pull_database( $this->reporter() );

		$this->assertSame(
			<<<'EOT'
			Pulling database from @prod (ssh://deploy@example.com/var/www/html).

			✔ Back up the @local database  2.1s
			  /srv/local/local-backup_2026-12-03_10-12-01.sql.gz (4.2 MB)
			✔ Export the @prod database  5.0s
			✔ Import the database into @local  3.0s
			✔ Replace URLs: https://example.org → https://example.test  1.2s
			  12 replacements

			Success: Pulled database from @prod in 11.3s.

			EOT,
			$this->logger->stdout
		);
		$this->assertSame( '', $this->logger->stderr );
	}

	public function test_a_verbose_database_pull(): void {
		$this->pull_database( $this->reporter( verbose: true ) );

		$this->assertSame(
			<<<'EOT'
			Pulling database from @prod (ssh://deploy@example.com/var/www/html).

			✔ Back up the @local database  2.1s
			  /srv/local/local-backup_2026-12-03_10-12-01.sql.gz (4.2 MB)
			  wp db export - | gzip -9 > '/srv/local/local-backup_2026-12-03_10-12-01.sql.gz'

			✔ Export the @prod database  5.0s
			  wp @prod db export - > '/srv/local/dump.sql'

			✔ Import the database into @local  3.0s
			  wp db import '/srv/local/dump.sql'
			  rm '/srv/local/dump.sql'

			✔ Replace URLs: https://example.org → https://example.test  1.2s
			  12 replacements
			  wp search-replace 'https://example.org' 'https://example.test' --all-tables-with-prefix --format=count

			Success: Pulled database from @prod in 11.3s.

			EOT,
			$this->logger->stdout
		);
	}

	public function test_a_dry_run_database_pull(): void {
		$this->pull_database( $this->reporter( dry_run: true ), true );

		$this->assertSame(
			<<<'EOT'
			Dry run: nothing is changed, the commands that would run are listed.
			Pulling database from @prod (ssh://deploy@example.com/var/www/html).

			• Back up the @local database
			  wp db export - | gzip -9 > '/srv/local/local-backup_2026-12-03_10-12-01.sql.gz'

			• Export the @prod database
			  wp @prod db export - > '/srv/local/dump.sql'

			• Import the database into @local
			  wp db import '/srv/local/dump.sql'
			  rm '/srv/local/dump.sql'

			• Replace URLs: https://example.org → https://example.test
			  wp search-replace 'https://example.org' 'https://example.test' --all-tables-with-prefix --format=count

			Success: Dry run complete, nothing was changed.

			EOT,
			$this->logger->stdout
		);
	}

	public function test_steps_follow_each_other_without_empty_line_by_default(): void {
		$transfer = $this->transfer( Direction::Push, '@production' );
		$reporter = $this->reporter();
		$this->print_sync_introduction( $reporter, $transfer, [ Content::Database ] );
		$this->logger->stdout = '';

		$this->run_step( $reporter, $transfer->local->stage, 'Export the @local database', 1.0 );
		$this->run_step( $reporter, $transfer->remote->stage, 'Import the database into @production', 3.0 );
		$reporter->note( 'A note' );

		// What a step tells is under its title, whatever the stage names.
		$this->assertSame(
			"✔ Export the @local database  1.0s\n✔ Import the database into @production  3.0s\n  A note\n",
			$this->logger->stdout
		);
	}

	public function test_a_failed_step(): void {
		$transfer = $this->transfer( Direction::Push );
		$reporter = $this->reporter( verbose: true );
		$this->print_sync_introduction( $reporter, $transfer, [ Content::Database ] );
		$this->logger->stdout = '';
		$exception            = new ProcessFailedException( new ProcessResult( "wp @prod db import '/var/www/html/dump.sql'", 1, '', "ERROR 1045 (28000): Access denied\n" ) );

		try {
			$reporter->step(
				$transfer->remote->stage,
				'Import database',
				function () use ( $reporter, $exception ): void {
					$this->now += 3.3;
					$reporter->command( Command::wp( "db import '/var/www/html/dump.sql'", '@prod', true ), self::process_result( "wp @prod db import '/var/www/html/dump.sql'" ) );
					throw $exception;
				}
			);
			$this->fail( 'The exception must be let through.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertSame( $exception, $e );
		}

		$this->assertSame( "✖ Import database  failed after 3.3s\n  wp @prod db import '/var/www/html/dump.sql'\n", $this->logger->stdout );
		$this->assertSame( "Import database failed.\nwp @prod db import '/var/www/html/dump.sql'\nERROR 1045 (28000): Access denied", $reporter->error_message( $exception ) );
	}

	public function test_a_failed_step_in_a_dry_run_has_no_duration(): void {
		$reporter = $this->reporter( dry_run: true );

		try {
			$reporter->step( $this->transfer()->local->stage, 'Pull uploads from @prod', fn() => throw new RuntimeException( 'No rsync.' ) );
			$this->fail( 'The failure of the step must go up.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'No rsync.', $e->getMessage() );
		}

		$this->assertSame( "✖ Pull uploads from @prod  failed\n", $this->logger->stdout );
	}

	public function test_the_error_message_of_a_failed_step_falls_back_to_stdout(): void {
		$reporter  = $this->reporter();
		$exception = new ProcessFailedException( new ProcessResult( 'wp search-replace a b', 255, "\n  The given file does not exist.\n", '' ) );

		try {
			$reporter->step( $this->transfer()->local->stage, 'Replace URLs: a → b', fn() => throw $exception );
			$this->fail( 'The failure of the step must go up.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertSame( $exception, $e );
		}

		$this->assertSame( "Replace URLs: a → b failed.\nwp search-replace a b\nThe given file does not exist.", $reporter->error_message( $exception ) );
	}

	public function test_the_error_message_of_any_other_exception_is_its_message(): void {
		$reporter = $this->reporter();
		$failure  = new ProcessFailedException( new ProcessResult( 'wp @prod db query "SELECT 1"', 1, '', 'ERROR 2002' ) );

		$this->assertSame( 'Could not read the home URL of @prod.', $reporter->error_message( new RuntimeException( 'Could not read the home URL of @prod.' ) ) );
		// A failed read, outside any step.
		$this->assertSame( $failure->getMessage(), $reporter->error_message( $failure ) );

		// Not a command that failed: the step does not name it.
		try {
			$reporter->step( $this->transfer()->local->stage, 'Import database', fn() => throw new RuntimeException( 'Something else.' ) );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Something else.', $reporter->error_message( $e ) );
		}
	}

	public function test_an_error_message_never_reaches_the_terminal_with_escape_sequences(): void {
		$reporter = $this->reporter();

		$this->assertSame(
			"The home URL of @prod is https://example.org/blog, refused.\nSecond line\twith a tab.",
			$reporter->error_message( new RuntimeException( "The home URL of @prod is https://example.org/\e[2Jblog, refused.\nSecond line\twith a tab.\x07" ) )
		);
	}

	public function test_notes_and_warnings_of_a_step_wait_for_its_line(): void {
		$transfer = $this->transfer();
		$reporter = $this->reporter();
		$this->print_sync_introduction( $reporter, $transfer, [ Content::Database ] );
		$this->logger->stdout = '';

		$reporter->note( 'Before the step.' );
		$reporter->step(
			$transfer->local->stage,
			'Import database',
			function () use ( $reporter ): void {
				$reporter->note( 'First note.' );
				$reporter->warning( 'A warning.' );
				$reporter->note( 'Second note.' );

				$this->assertSame( "  Before the step.\n", $this->logger->stdout );
				$this->assertSame( '', $this->logger->stderr );
			}
		);
		$reporter->warning( 'After the step.' );

		$this->assertSame( "  Before the step.\n✔ Import database  0.0s\n  First note.\n  Second note.\n", $this->logger->stdout );
		$this->assertSame( "Warning: A warning.\nWarning: After the step.\n", $this->logger->stderr );
	}

	public function test_command_lines_are_dimmed_and_percent_sequences_come_out_untouched(): void {
		$line  = "ssh -oControlPath=~/.ssh/cm-%r@%h:%p -T -q 'example.com' 'rm /x/dump.sql'";
		$title = 'Replace URLs: https://example.org/a%20b → https://example.test/a%20b';
		$stage = $this->transfer()->remote->stage;

		// Colors are off in tests, and the cache holds the uncolored strings.
		$enabled  = new ReflectionProperty( Colors::class, '_enabled' );
		$previous = $enabled->getValue();
		Colors::enable();
		Colors::clearStringCache();

		try {
			$reporter = $this->reporter( verbose: true );
			$this->print_sync_introduction( $reporter, $this->transfer(), [ Content::Database ] );
			$this->logger->stdout = '';
			$reporter->step(
				$stage,
				$title,
				function () use ( $reporter, $line ): void {
					$reporter->command( Command::raw( $line, '@prod', true ), self::process_result( $line ) );
				}
			);
			$reporter->command( Command::raw( $line, '@prod', true ), self::process_result( $line ) );
			$reporter->command( Command::raw( 'rm x', '@local', false ), self::process_result( 'rm x' ) );

			$green = WP_CLI::colorize( '%G' );
			$reset = WP_CLI::colorize( '%n' );
		} finally {
			$enabled->setValue( null, $previous );
			Colors::clearStringCache();
		}

		// Faint: the one attribute WP_CLI::colorize() has no token for.
		$dim = "\033[2m";

		$this->assertNotSame( '', $green );
		$this->assertSame(
			"{$green}✔{$reset} {$title}  {$dim}0.0s{$reset}\n  {$dim}{$line}{$reset}\n  {$dim}@prod {$line}{$reset}\n  {$dim}@local rm x{$reset}\n",
			$this->logger->stdout
		);
	}

	public function test_stage_names_are_colored_in_titles(): void {
		$transfer = $this->transfer( Direction::Push, '@production' );

		// Colors are off in tests, and the cache holds the uncolored strings.
		$enabled  = new ReflectionProperty( Colors::class, '_enabled' );
		$previous = $enabled->getValue();
		Colors::enable();
		Colors::clearStringCache();

		try {
			$reporter = $this->reporter();
			$this->print_sync_introduction( $reporter, $transfer, [ Content::Database ] );
			$this->logger->stdout = '';
			$this->run_step( $reporter, $transfer->local->stage, 'Push uploads to @production', 1.0 );
			// Only whole names: not an alias that starts the same, not an address.
			$this->run_step( $reporter, $transfer->remote->stage, 'Run hook on @production: wp @production-copy option get home > 100%G@local.txt', 1.0 );

			$red   = WP_CLI::colorize( '%R' );
			$green = WP_CLI::colorize( '%G' );
			$reset = WP_CLI::colorize( '%n' );
			$dim   = "\033[2m";
		} finally {
			$enabled->setValue( null, $previous );
			Colors::clearStringCache();
		}

		$this->assertSame(
			"{$green}✔{$reset} Push uploads to {$red}@production{$reset}  {$dim}1.0s{$reset}\n"
			. "{$green}✔{$reset} Run hook on {$red}@production{$reset}: wp @production-copy option get home > 100%G@local.txt  {$dim}1.0s{$reset}\n",
			$this->logger->stdout
		);
	}

	public function test_the_local_stage_is_green_and_a_shorter_name_is_not_found_in_a_longer_one(): void {
		$local    = new Stage( '@prod', '/srv/local', new LocalConnection(), current: true );
		$remote   = new Stage( '@production', '/var/www/html', new SshConnection( 'example.com' ) );
		$enabled  = new ReflectionProperty( Colors::class, '_enabled' );
		$previous = $enabled->getValue();
		Colors::enable();
		Colors::clearStringCache();

		try {
			$reporter = $this->reporter();
			$reporter->print_introduction( 'Pulling.', [ $local, $remote ] );
			$this->logger->stdout = '';
			$this->run_step( $reporter, $local, 'Pull uploads from @production into @prod', 1.0 );

			$red   = WP_CLI::colorize( '%R' );
			$green = WP_CLI::colorize( '%G' );
			$reset = WP_CLI::colorize( '%n' );
		} finally {
			$enabled->setValue( null, $previous );
			Colors::clearStringCache();
		}

		$this->assertStringStartsWith( "{$green}✔{$reset} Pull uploads from {$red}@production{$reset} into {$green}@prod{$reset}  ", $this->logger->stdout );
	}

	public function test_a_note_is_printed_on_one_line_without_what_only_makes_sense_on_a_terminal(): void {
		$reporter = $this->reporter();
		// The last line of a hook: its colors, a progress rewritten in place.
		$reporter->note( "Flushing  50%\r\033[32;1mSuccess:\033[0m 100%G of the cache\twas flushed.\x07" );

		$this->assertSame( "  Success: 100%G of the cache was flushed.\n", $this->logger->stdout );
	}

	public function test_command_lines_are_not_dimmed_without_colors(): void {
		$reporter = $this->reporter( verbose: true );
		$reporter->command( Command::raw( 'rm x', '@local', false ), self::process_result( 'rm x' ) );
		$this->run_step( $reporter, $this->transfer()->local->stage, 'Import database', 1.0, 'rm y' );

		$this->assertSame( "  @local rm x\n\n✔ Import database  1.0s\n  rm y\n", $this->logger->stdout );
	}

	public function test_commands_are_not_shown_by_default(): void {
		$reporter = $this->reporter();
		$reporter->command( Command::raw( 'rm x', '@local', false ), self::process_result( 'rm x' ) );
		$this->run_step( $reporter, $this->transfer()->local->stage, 'Import database', 1.0, 'rm x' );

		$this->assertSame( "✔ Import database  1.0s\n", $this->logger->stdout );
	}

	public function test_the_running_step_is_shown_on_a_status_line(): void {
		$reporter = $this->live_reporter();
		$this->print_sync_introduction( $reporter, $this->transfer(), [ Content::Uploads ] );
		$this->logger->stdout = '';
		$this->terminal();

		$reporter->step(
			$this->transfer()->local->stage,
			'Pull uploads from @prod',
			function () use ( $reporter ): void {
				$this->now += 0.1;
				$reporter->on_tick();
				$reporter->on_output( "receiving incremental file list\n2024/05/photo-1.jpg\n2024/05/pho" );
				$reporter->on_output( "to-2.jpg\n" );

				// Received output is drawn on the next tick only.
				$this->assertSame(
					"\r⠋ Pull uploads from @prod  0.0s\033[K\r⠙ Pull uploads from @prod  0.1s\033[K",
					$this->terminal()
				);

				$this->now += 12.3;
				$reporter->on_tick();
			}
		);

		$this->assertSame(
			"\r⠼ Pull uploads from @prod  12.4s  2024/05/photo-2.jpg\033[K\r\033[K✔ Pull uploads from @prod  12.4s\n",
			$this->terminal()
		);
		$this->assertSame( "✔ Pull uploads from @prod  12.4s\n", $this->logger->stdout );
	}

	/**
	 * @return iterable<string, array{list<string>, string}>
	 */
	public static function last_output_line_provider(): iterable {
		yield 'nothing printed' => [ [], '' ];
		yield 'empty lines' => [ [ "\n\n  \n" ], '' ];
		yield 'the last line' => [ [ "first\nsecond\n" ], 'second' ];
		yield 'a line not ended yet, after the last one ended' => [ [ "first\nsec" ], 'first  sec' ];
		yield 'a line split between two chunks' => [ [ "first\nsec", "ond\n" ], 'second' ];
		yield 'empty lines after the last one' => [ [ "done\n\n   \n" ], 'done' ];
		yield 'Windows line endings' => [ [ "one\r\ntwo\r\n" ], 'two' ];
		yield 'a Windows line ending split between two chunks' => [ [ "one\r\ntwo\r", "\n" ], 'two' ];
		yield 'rsync progress: the file, then its progress' => [ [ "photo.jpg\n     32768  50%   31.25MB/s    0:00:01" ], 'photo.jpg  32768 50% 31.25MB/s 0:00:01' ];
		yield 'rsync progress being rewritten' => [ [ "photo.jpg\n     32768  50%   31.25MB/s\r", "     49152  75%   31.25MB/s\r", '     57344  87%   31.25MB/s' ], 'photo.jpg  57344 87% 31.25MB/s' ];
		yield 'rsync progress, about to be rewritten' => [ [ "photo.jpg\n     32768  50%   31.25MB/s\r     49152  75%   31.25MB/s\r" ], 'photo.jpg  49152 75% 31.25MB/s' ];
		yield 'rsync progress, final' => [ [ "photo.jpg\n     32768  50%\r     65536 100%   (xfr#1, to-chk=0/1)\n" ], '65536 100% (xfr#1, to-chk=0/1)' ];
		yield 'rsync, the next file' => [ [ "photo.jpg\n     65536 100%   (xfr#1, to-chk=1/2)\nvideo.mp4\n" ], 'video.mp4' ];
		yield 'colors and other escape sequences' => [ [ "\033[32;1mSuccess:\033[0m Exported\033[K to \033]8;;file:///x\033\\dump.sql\033]8;;\033\\.\n" ], 'Success: Exported to dump.sql.' ];
		yield 'control characters and tabs' => [ [ "a\tb\x07c\x00d\n" ], 'a bcd' ];
		yield 'percent sequences' => [ [ "100%G of /srv/a%20b %s %n\n" ], '100%G of /srv/a%20b %s %n' ];
		yield 'multibyte text' => [ [ "2024/05/été-日本.jpg\n" ], '2024/05/été-日本.jpg' ];
	}

	/**
	 * @dataProvider last_output_line_provider
	 *
	 * @param list<string> $chunks
	 */
	#[DataProvider( 'last_output_line_provider' )]
	public function test_the_status_line_shows_the_last_line_printed( array $chunks, string $expected ): void {
		$reporter = $this->live_reporter();
		$this->print_sync_introduction( $reporter, $this->transfer(), [ Content::Database ] );

		$reporter->step(
			$this->transfer()->local->stage,
			'Import database',
			function () use ( $reporter, $chunks, $expected ): void {
				$this->terminal();
				foreach ( $chunks as $chunk ) {
					$reporter->on_output( $chunk );
				}
				$reporter->on_tick();

				$this->assertSame( "\r⠋ Import database  0.0s" . ( '' === $expected ? '' : "  {$expected}" ) . "\033[K", $this->terminal() );
			}
		);
	}

	public function test_the_last_line_printed_is_forgotten_by_the_next_command_and_the_next_step(): void {
		$reporter = $this->live_reporter();
		$transfer = $this->transfer();
		$this->print_sync_introduction( $reporter, $transfer, [ Content::Database ] );

		$reporter->step(
			$transfer->local->stage,
			'Import database',
			function () use ( $reporter ): void {
				$reporter->on_output( "Success: Imported.\n" );
				$reporter->on_tick();
				$reporter->command( Command::wp( "db import '/x/dump.sql'", '@local', false ), self::process_result( "wp db import '/x/dump.sql'", "Success: Imported.\n" ) );
				$this->terminal();
				$reporter->on_tick();

				$this->assertSame( "\r⠋ Import database  0.0s\033[K", $this->terminal() );
				$reporter->on_output( 'Removing' );
			}
		);

		// Printed by a read, between two steps.
		$reporter->on_output( "wp_\n" );
		$this->terminal();
		$reporter->step(
			$transfer->remote->stage,
			'Export database',
			function () use ( $reporter ): void {
				$reporter->on_tick();
			}
		);

		// The empty line first: the status line is drawn where the final line will be.
		$this->assertSame( "\r⠋ Export database  0.0s\033[K\r⠋ Export database  0.0s\033[K\r\033[K✔ Export database  0.0s\n", $this->terminal() );
	}

	public function test_a_failed_step_clears_its_status_line(): void {
		$reporter  = $this->live_reporter();
		$transfer  = $this->transfer( Direction::Push );
		$exception = new ProcessFailedException( new ProcessResult( "wp @prod db import '/var/www/html/dump.sql'", 1, '', "ERROR 1045 (28000): Access denied\n" ) );
		$this->print_sync_introduction( $reporter, $transfer, [ Content::Database ] );
		$this->terminal();

		try {
			$reporter->step(
				$transfer->remote->stage,
				'Import database',
				function () use ( $reporter, $exception ): void {
					$reporter->on_output( "ERROR 1045 (28000): Access denied\n" );
					$this->now += 3.3;
					$reporter->on_tick();
					throw $exception;
				}
			);
			$this->fail( 'The exception must be let through.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertSame( $exception, $e );
		}

		$this->assertSame(
			"\r⠋ Import database  0.0s\033[K\r⠸ Import database  3.3s  ERROR 1045 (28000): Access denied\033[K\r\033[K✖ Import database  failed after 3.3s\n",
			$this->terminal()
		);
	}

	public function test_what_a_step_reports_waits_for_its_status_line_to_be_cleared(): void {
		$reporter = $this->live_reporter( verbose: true );
		$transfer = $this->transfer();
		$this->print_sync_introduction( $reporter, $transfer, [ Content::Database ] );
		$this->terminal();

		$reporter->note( 'Before the step.' );
		$reporter->step(
			$transfer->local->stage,
			'Import database',
			function () use ( $reporter ): void {
				$reporter->command( Command::raw( 'rm x', '@local', false ), self::process_result( 'rm x' ) );
				$reporter->note( 'A note.' );
				$reporter->warning( 'A warning.' );
				$reporter->on_tick();
			}
		);
		$reporter->warning( 'After the step.' );

		$this->assertSame(
			"  Before the step.\n\n"
			. "\r⠋ Import database  0.0s\033[K\r⠋ Import database  0.0s\033[K\r\033[K"
			. "✔ Import database  0.0s\n  A note.\n  rm x\nWarning: A warning.\nWarning: After the step.\n",
			$this->terminal()
		);
	}

	public function test_nothing_is_drawn_without_a_status_line(): void {
		$reporter = $this->reporter( verbose: true );
		$this->print_sync_introduction( $reporter, $this->transfer(), [ Content::Database ] );
		$this->logger->stdout = '';
		$this->terminal();

		$reporter->step(
			$this->transfer()->local->stage,
			'Import database',
			function () use ( $reporter ): void {
				$this->now += 1.0;
				$reporter->on_tick();
				$reporter->on_output( "Success: Imported.\n" );
				$reporter->on_tick();
			}
		);

		$this->assertSame( "✔ Import database  1.0s\n", $this->logger->stdout );
		$this->assertSame( "✔ Import database  1.0s\n", $this->terminal() );
	}

	public function test_a_dry_run_draws_no_status_line(): void {
		$reporter = $this->live_reporter( dry_run: true );
		$this->print_sync_introduction( $reporter, $this->transfer(), [ Content::Database ] );
		$this->logger->stdout = '';
		$this->terminal();

		$reporter->step(
			$this->transfer()->local->stage,
			'Import database',
			function () use ( $reporter ): void {
				$reporter->on_output( "Success: Imported.\n" );
				$reporter->on_tick();
				$reporter->command( Command::raw( 'rm x', '@local', false ), self::process_result( 'rm x', "Would not run.\n" ) );
			}
		);

		$this->assertSame( "• Import database\n  rm x\n", $this->logger->stdout );
		$this->assertSame( "• Import database\n  rm x\n", $this->terminal() );
	}

	/**
	 * @return iterable<string, array{bool, string}>
	 */
	public static function command_lines_provider(): iterable {
		yield 'by default' => [ false, '' ];
		yield 'verbose' => [ true, "  rsync -az --delete 'deploy@example.com:/var/www/html/wp-content/uploads/' '/srv/local/wp-content/uploads/'\n  rm '/x'\n" ];
	}

	/**
	 * @dataProvider command_lines_provider
	 */
	#[DataProvider( 'command_lines_provider' )]
	public function test_what_commands_printed_is_only_told_with_debug( bool $verbose, string $command_lines ): void {
		$reporter = $this->reporter( verbose: $verbose );
		$transfer = $this->transfer();
		$this->print_sync_introduction( $reporter, $transfer, [ Content::Uploads ] );
		$this->logger->stdout = '';
		$rsync                = "rsync -az --delete 'deploy@example.com:/var/www/html/wp-content/uploads/' '/srv/local/wp-content/uploads/'";

		$reporter->step(
			$transfer->local->stage,
			'Pull uploads from @prod',
			function () use ( $reporter, $rsync ): void {
				$this->now += 12.4;
				$reporter->command(
					Command::raw( $rsync, '@local', false ),
					self::process_result(
						$rsync,
						"receiving incremental file list\n2024/05/photo-1.jpg\n         32768  50%   31.25MB/s    0:00:00\r         65536 100%   31.25MB/s    0:00:00 (xfr#1, to-chk=0/1)   \n\nsent 1,234 bytes  received 65,600 bytes\r\n",
						"\033[33mWarning:\033[0m file has vanished: \"/var/www/html/wp-content/uploads/100%G.jpg\"\x07\n"
					)
				);
				$reporter->command( Command::raw( "rm '/x'", '@local', false ), self::process_result( "rm '/x'" ) );
				$reporter->note( 'A note.' );
			}
		);

		// The note first: what the step has to tell, then how it was done.
		$this->assertSame( "✔ Pull uploads from @prod  12.4s\n  A note.\n{$command_lines}", $this->logger->stdout );

		// Cleaned of what only makes sense on a terminal; a command that
		// printed nothing is not mentioned.
		$this->assertSame(
			[
				<<<EOT
				Output of {$rsync}
				receiving incremental file list
				2024/05/photo-1.jpg
				         65536 100%   31.25MB/s    0:00:00 (xfr#1, to-chk=0/1)
				sent 1,234 bytes  received 65,600 bytes
				Warning: file has vanished: "/var/www/html/wp-content/uploads/100%G.jpg"
				EOT,
			],
			$this->logger->debugged
		);
	}

	public function test_a_dry_run_tells_no_command_output(): void {
		$reporter = $this->reporter( dry_run: true );
		$reporter->command( Command::raw( 'rm x', '@local', false ), self::process_result( 'rm x', "Would not run.\n" ) );
		$this->run_step( $reporter, $this->transfer()->local->stage, 'Import database', 1.0, 'rm y' );

		$this->assertSame( [], $this->logger->debugged );
	}

	public function test_command_output_is_left_alone_without_debug(): void {
		$reporter = $this->reporter( debug: false );
		$reporter->command( Command::raw( 'rm x', '@local', false ), self::process_result( 'rm x', "Removed.\n" ) );
		$this->run_step( $reporter, $this->transfer()->local->stage, 'Import database', 1.0, 'rm y' );

		$this->assertSame( [], $this->logger->debugged );
	}

	public function test_a_failed_step_prints_its_commands_with_verbose(): void {
		$reporter = $this->reporter( verbose: true );
		$transfer = $this->transfer();
		$this->print_sync_introduction( $reporter, $transfer, [ Content::Database ] );
		$this->logger->stdout = '';
		$result               = new ProcessResult( "wp @prod db export - > '/srv/local/dump.sql'", 1, '', 'Error: Error establishing a database connection.' );

		try {
			$reporter->step(
				$transfer->remote->stage,
				'Export database',
				function () use ( $reporter, $result ): void {
					$this->now += 0.4;
					$reporter->command( Command::wp( "db export - > '/srv/local/dump.sql'", '@prod', true ), $result );
					throw new ProcessFailedException( $result );
				}
			);
		} catch ( ProcessFailedException $e ) {
			$this->assertSame( $result, $e->get_process_result() );
		}

		$this->assertSame(
			"✖ Export database  failed after 0.4s\n  wp @prod db export - > '/srv/local/dump.sql'\n",
			$this->logger->stdout
		);
		$this->assertSame( [ "Output of wp @prod db export - > '/srv/local/dump.sql'\nError: Error establishing a database connection." ], $this->logger->debugged );
	}

	/**
	 * @return iterable<string, array{float, string}>
	 */
	public static function duration_provider(): iterable {
		yield 'nothing' => [ 0.0, '0.0s' ];
		yield 'under a second' => [ 0.4, '0.4s' ];
		yield 'seconds' => [ 12.44, '12.4s' ];
		yield 'rounded to a minute' => [ 59.96, '1m 00s' ];
		yield 'a minute' => [ 65.2, '1m 05s' ];
		yield 'minutes' => [ 754.0, '12m 34s' ];
	}

	/**
	 * @dataProvider duration_provider
	 */
	#[DataProvider( 'duration_provider' )]
	public function test_durations( float $seconds, string $expected ): void {
		$this->run_step( $this->reporter(), $this->transfer()->local->stage, 'Import database', $seconds );

		$this->assertSame( "✔ Import database  {$expected}\n", $this->logger->stdout );
	}

	/**
	 * @return iterable<string, array{Direction, list<Content>, bool, string, string}>
	 */
	public static function sentence_provider(): iterable {
		// The introduction ends with an empty line: none is added before the success.
		yield 'pull of both contents' => [
			Direction::Pull,
			[ Content::Database, Content::Uploads ],
			false,
			"Pulling database and uploads from @prod (ssh://deploy@example.com/var/www/html).\n\n",
			"Success: Pulled database and uploads from @prod in 27.3s.\n",
		];
		yield 'push of the database' => [
			Direction::Push,
			[ Content::Database ],
			false,
			"Pushing database to @prod (ssh://deploy@example.com/var/www/html).\n\n",
			"Success: Pushed database to @prod in 27.3s.\n",
		];
		yield 'pull of the uploads' => [
			Direction::Pull,
			[ Content::Uploads ],
			false,
			"Pulling uploads from @prod (ssh://deploy@example.com/var/www/html).\n\n",
			"Success: Pulled uploads from @prod in 27.3s.\n",
		];
		yield 'pull of three contents' => [
			Direction::Pull,
			[ Content::Database, Content::Uploads, Content::Themes ],
			false,
			"Pulling database, uploads and themes from @prod (ssh://deploy@example.com/var/www/html).\n\n",
			"Success: Pulled database, uploads and themes from @prod in 27.3s.\n",
		];
		yield 'push of the must-use plugins' => [
			Direction::Push,
			[ Content::MuPlugins ],
			false,
			"Pushing mu-plugins to @prod (ssh://deploy@example.com/var/www/html).\n\n",
			"Success: Pushed mu-plugins to @prod in 27.3s.\n",
		];
		yield 'dry run' => [
			Direction::Push,
			[ Content::Database, Content::Uploads ],
			true,
			"Dry run: nothing is changed, the commands that would run are listed.\nPushing database and uploads to @prod (ssh://deploy@example.com/var/www/html).\n\n",
			"Success: Dry run complete, nothing was changed.\n",
		];
	}

	/**
	 * @dataProvider sentence_provider
	 *
	 * @param list<Content> $contents
	 */
	#[DataProvider( 'sentence_provider' )]
	public function test_introduction_and_success( Direction $direction, array $contents, bool $dry_run, string $introduction, string $success ): void {
		$reporter = $this->reporter( dry_run: $dry_run );
		$transfer = $this->transfer( $direction );

		$this->print_sync_introduction( $reporter, $transfer, $contents );
		$this->assertSame( $introduction, $this->logger->stdout );

		$this->logger->stdout = '';
		$this->now            = 27.3;
		$reporter->print_success( Messages::sync_summary( $transfer, $contents ) );
		$this->assertSame( $success, $this->logger->stdout );
	}

	/**
	 * @return iterable<string, array{Direction, list<Content>, string}>
	 */
	public static function confirmation_provider(): iterable {
		yield 'push of both contents' => [ Direction::Push, [ Content::Database, Content::Uploads ], 'The database and uploads of @prod will be overwritten. Continue?' ];
		yield 'push of the uploads' => [ Direction::Push, [ Content::Uploads ], 'The uploads of @prod will be overwritten. Continue?' ];
		yield 'push of everything' => [ Direction::Push, Content::cases(), 'The database, uploads, themes, plugins, mu-plugins and languages of @prod will be overwritten. Continue?' ];
	}

	/**
	 * @dataProvider confirmation_provider
	 *
	 * @param list<Content> $contents
	 */
	#[DataProvider( 'confirmation_provider' )]
	public function test_sync_confirmation( Direction $direction, array $contents, string $question ): void {
		$this->assertSame( $question, Messages::sync_confirmation( $this->transfer( $direction ), $contents ) );
	}

	public function test_failed_hook_summary(): void {
		$this->assertSame( 'Pulled database and uploads from @prod before the hook failed.', Messages::failed_hook_summary( $this->transfer( Direction::Pull ), [ Content::Database, Content::Uploads ] ) );
		$this->assertSame( 'Pushed uploads to @prod before the hook failed.', Messages::failed_hook_summary( $this->transfer( Direction::Push ), [ Content::Uploads ] ) );
	}

	/**
	 * @return iterable<string, array{bool, bool, string, string}>
	 */
	public static function restore_sentence_provider(): iterable {
		yield 'a remote stage' => [
			false,
			false,
			"Restoring the database of @prod (ssh://deploy@example.com/var/www/html) from 2026-12-03_11-41-48_prod_before-push.sql.gz.\n\n",
			"Success: Restored the database of @prod from 2026-12-03_11-41-48_prod_before-push.sql.gz in 27.3s.\n",
		];
		yield 'the local install' => [
			true,
			false,
			"Restoring the database of @local (/srv/local) from 2026-12-03_11-41-48_prod_before-push.sql.gz.\n\n",
			"Success: Restored the database of @local from 2026-12-03_11-41-48_prod_before-push.sql.gz in 27.3s.\n",
		];
		yield 'dry run' => [
			false,
			true,
			"Dry run: nothing is changed, the commands that would run are listed.\nRestoring the database of @prod (ssh://deploy@example.com/var/www/html) from 2026-12-03_11-41-48_prod_before-push.sql.gz.\n\n",
			"Success: Dry run complete, nothing was changed.\n",
		];
	}

	/**
	 * @dataProvider restore_sentence_provider
	 */
	#[DataProvider( 'restore_sentence_provider' )]
	public function test_restore_introduction_and_success( bool $local, bool $dry_run, string $introduction, string $success ): void {
		$reporter  = $this->reporter( dry_run: $dry_run );
		$transfer  = $this->transfer();
		$stage     = $local ? $transfer->local->stage : $transfer->remote->stage;
		$file_name = '2026-12-03_11-41-48_prod_before-push.sql.gz';

		$reporter->print_introduction( Messages::restore_introduction( $stage, $file_name ), [ $stage ] );
		$this->assertSame( $introduction, $this->logger->stdout );

		$this->logger->stdout = '';
		$this->now            = 27.3;
		$reporter->print_success( Messages::restore_summary( $stage, $file_name ) );
		$this->assertSame( $success, $this->logger->stdout );
	}

	public function test_restore_confirmation(): void {
		$this->assertSame( 'The database of @prod will be overwritten. Continue?', Messages::restore_confirmation( $this->transfer()->remote->stage ) );
	}


	public function test_success_needs_the_introduction(): void {
		$this->expectException( LogicException::class );

		$this->reporter()->print_success( 'Pulled database from @prod' );
	}

	/**
	 * What DatabaseSync reports on a pull
	 */
	private function pull_database( ConsoleReporter $reporter, bool $dry_run = false ): void {
		$transfer = $this->transfer();
		$local    = $transfer->local->stage;
		$remote   = $transfer->remote->stage;

		$this->print_sync_introduction( $reporter, $transfer, [ Content::Database ] );
		// A dry run has nothing to tell: no backup was written, nothing was replaced.
		$this->run_step_with_note( $reporter, $local, 'Back up the @local database', 2.1, $dry_run ? null : self::BACKUP . ' (4.2 MB)', 'wp db export - | gzip -9 > ' . escapeshellarg( self::BACKUP ) );
		$this->run_step( $reporter, $remote, 'Export the @prod database', 5.0, "wp @prod db export - > '/srv/local/dump.sql'" );
		$this->run_step( $reporter, $local, 'Import the database into @local', 3.0, "wp db import '/srv/local/dump.sql'", "rm '/srv/local/dump.sql'" );
		$this->run_step_with_note( $reporter, $local, 'Replace URLs: https://example.org → https://example.test', 1.2, $dry_run ? null : '12 replacements', "wp search-replace 'https://example.org' 'https://example.test' --all-tables-with-prefix --format=count" );
		$reporter->print_success( Messages::sync_summary( $transfer, [ Content::Database ] ) );
	}

	/**
	 * Print the introduction of a pull or a push, as MoveCommand does without confirmation
	 *
	 * @param list<Content> $contents
	 */
	private function print_sync_introduction( ConsoleReporter $reporter, Transfer $transfer, array $contents ): void {
		$reporter->print_introduction( Messages::sync_introduction( $transfer, $contents ), [ $transfer->local->stage, $transfer->remote->stage ] );
	}

	/**
	 * Run a step that takes some time and reports commands
	 *
	 * @param string ...$lines Command lines, all run on the stage of the step.
	 */
	private function run_step( ConsoleReporter $reporter, Stage $stage, string $title, float $seconds, string ...$lines ): void {
		$this->run_step_with_note( $reporter, $stage, $title, $seconds, null, ...$lines );
	}

	/**
	 * Run a step that takes some time, reports commands, then has something to tell
	 *
	 * @param string|null $note Reported once the commands have run, as a step does.
	 * @param string ...$lines Command lines, all run on the stage of the step.
	 */
	private function run_step_with_note( ConsoleReporter $reporter, Stage $stage, string $title, float $seconds, ?string $note, string ...$lines ): void {
		$reporter->step(
			$stage,
			$title,
			function () use ( $reporter, $stage, $seconds, $note, $lines ): void {
				$this->now += $seconds;
				foreach ( $lines as $line ) {
					$reporter->command( Command::raw( $line, $stage->name, ! $stage->current ), self::process_result( $line ) );
				}

				if ( null !== $note ) {
					$reporter->note( $note );
				}
			}
		);
	}

	/**
	 * The result of a command that succeeded
	 */
	private static function process_result( string $line, string $stdout = '', string $stderr = '' ): ProcessResult {
		return new ProcessResult( $line, 0, $stdout, $stderr );
	}

	private function reporter( bool $verbose = false, bool $dry_run = false, bool $debug = true ): ConsoleReporter {
		return new ConsoleReporter( $verbose, $dry_run, fn(): float => $this->now, debug: $debug );
	}

	/**
	 * A reporter on a terminal, its status line written to {@see self::$terminal}
	 */
	private function live_reporter( bool $verbose = false, bool $dry_run = false ): ConsoleReporter {
		return new ConsoleReporter( $verbose, $dry_run, fn(): float => $this->now, new StatusLine( 80, $this->terminal ), debug: true );
	}

	/**
	 * What the terminal received since the last call
	 */
	private function terminal(): string {
		rewind( $this->terminal );
		$received = (string) stream_get_contents( $this->terminal );
		ftruncate( $this->terminal, 0 );
		rewind( $this->terminal );

		return $received;
	}

	private function transfer( Direction $direction = Direction::Pull, string $remote_name = '@prod' ): Transfer {
		$executor = new RecordingExecutor();

		return new Transfer(
			$direction,
			new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $executor ),
			new Installation( new Stage( $remote_name, '/var/www/html', new SshConnection( 'example.com', 'deploy' ) ), $executor )
		);
	}
}
