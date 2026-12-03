<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Output\LegacyReporter;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_CLI;
use WP_CLI\Loggers\Execution;

/**
 * The strings LegacyReporter prints, as 0.2.0 printed them (colors off).
 */
final class LegacyReporterTest extends TestCase {

	private Execution $logger;

	protected function setUp(): void {
		$this->logger = new Execution();
		WP_CLI::set_logger( $this->logger );
	}

	/**
	 * @return iterable<string, array{Direction, Content, string}>
	 */
	public static function step_provider(): iterable {
		// The titles and rule lengths of the 0.2.0 transcripts.
		yield 'pulling database' => [ Direction::Pull, Content::Database, "\n▬▬ ⬇️ Pulling database from @prod " . str_repeat( '▬', 66 ) . "\n\n" ];
		yield 'pulling uploads' => [ Direction::Pull, Content::Uploads, "\n▬▬ ⬇️ Pulling uploads from @prod " . str_repeat( '▬', 67 ) . "\n\n" ];
		yield 'pushing database' => [ Direction::Push, Content::Database, "\n▬▬ ⬆️ Pushing database to @prod " . str_repeat( '▬', 68 ) . "\n\n" ];
		yield 'pushing uploads' => [ Direction::Push, Content::Uploads, "\n▬▬ ⬆️ Pushing uploads to @prod " . str_repeat( '▬', 69 ) . "\n\n" ];
	}

	/**
	 * @dataProvider step_provider
	 */
	#[DataProvider( 'step_provider' )]
	public function test_a_step_is_a_section( Direction $direction, Content $content, string $expected ): void {
		$executor = new RecordingExecutor();
		$transfer = new Transfer(
			$direction,
			new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $executor ),
			new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com' ) ), $executor )
		);

		( new LegacyReporter() )->step( $content, $transfer );

		$this->assertSame( $expected, $this->logger->stdout );
		$this->assertSame( '', $this->logger->stderr );
	}

	public function test_a_note_is_a_line(): void {
		( new LegacyReporter() )->note( 'The database of @local does not exist yet, nothing to back up: creating it.' );

		$this->assertSame( "The database of @local does not exist yet, nothing to back up: creating it.\n", $this->logger->stdout );
		$this->assertSame( '', $this->logger->stderr );
	}

	public function test_a_warning_goes_to_stderr(): void {
		( new LegacyReporter() )->warning( 'Home URLs are the same, skipping search-replace' );

		$this->assertSame( '', $this->logger->stdout );
		$this->assertSame( "Warning: Home URLs are the same, skipping search-replace\n", $this->logger->stderr );
	}

	public function test_a_command_is_its_stage_and_line_then_an_empty_line(): void {
		$line = "ssh -oControlPath=~/.ssh/cm-%r@%h:%p -T -q 'example.com' 'rm /x/dump.sql'";

		( new LegacyReporter() )->command( Command::raw( $line, '@prod', true ), $line );

		$this->assertSame( "[@prod] {$line}\n\n", $this->logger->stdout );
	}
}
