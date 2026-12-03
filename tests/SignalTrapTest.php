<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\SignalTrap;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Interruptions held back while a callback runs.
 */
final class SignalTrapTest extends TestCase {

	private const SIGINT = 2;

	/**
	 * Signals handed over once the callback is over.
	 *
	 * @var list<int>
	 */
	private array $delivered = [];

	protected function setUp(): void {
		if ( ! function_exists( 'pcntl_signal' ) || ! function_exists( 'posix_kill' ) ) {
			$this->markTestSkipped( 'Needs the pcntl and posix extensions.' );
		}

		$this->delivered = [];
	}

	public function test_the_result_of_the_callback_is_returned(): void {
		$this->assertSame( 'done', $this->signal_trap()->run( fn(): string => 'done' ) );
		$this->assertSame( [], $this->delivered );
	}

	public function test_a_signal_waits_for_the_end_of_the_callback(): void {
		$steps = [];

		$result = $this->signal_trap()->run(
			function () use ( &$steps ): string {
				$steps[] = 'started';
				self::interrupt();
				// Still running: left alone, the process would be dead.
				$steps[] = 'cleaned up after ' . implode( ',', $this->delivered );

				return 'done';
			}
		);

		$this->assertSame( 'done', $result );
		$this->assertSame( [ 'started', 'cleaned up after ' ], $steps );
		$this->assertSame( [ self::SIGINT ], $this->delivered );
	}

	public function test_only_the_first_signal_is_delivered(): void {
		$this->signal_trap()->run(
			static function (): void {
				posix_kill( (int) getmypid(), 15 );
				self::interrupt();
			}
		);

		$this->assertSame( [ 15 ], $this->delivered );
	}

	public function test_an_exception_goes_up_without_the_signal(): void {
		try {
			$this->signal_trap()->run(
				static function (): never {
					self::interrupt();
					throw new RuntimeException( 'The import failed.' );
				}
			);
			$this->fail( 'The exception should go up.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'The import failed.', $e->getMessage() );
		}

		// The exception already ends the command as a failure.
		$this->assertSame( [], $this->delivered );
	}

	public function test_signals_are_handled_as_before_once_the_callback_is_over(): void {
		$caught  = [];
		$handler = static function ( int $signal ) use ( &$caught ): void {
			$caught[] = $signal;
		};
		$before  = pcntl_signal_get_handler( self::SIGINT );
		$async   = pcntl_async_signals();
		pcntl_signal( self::SIGINT, $handler );

		try {
			$this->signal_trap()->run( self::interrupt( ... ) );
			$this->assertSame( [], $caught );
			$this->assertSame( $handler, pcntl_signal_get_handler( self::SIGINT ) );
			$this->assertSame( $async, pcntl_async_signals() );

			try {
				$this->signal_trap()->run(
					static function (): never {
						throw new RuntimeException( 'The import failed.' );
					}
				);
			} catch ( RuntimeException ) {
				$this->assertSame( $handler, pcntl_signal_get_handler( self::SIGINT ) );
			}
		} finally {
			pcntl_signal( self::SIGINT, $before );
		}
	}

	public function test_an_ignored_signal_stays_ignored(): void {
		// `nohup wp move push`: the hangup must not end the command.
		$before = pcntl_signal_get_handler( 1 );
		pcntl_signal( 1, SIG_IGN );

		try {
			$this->signal_trap()->run(
				static function (): void {
					posix_kill( (int) getmypid(), 1 );
				}
			);
			$this->assertSame( SIG_IGN, pcntl_signal_get_handler( 1 ) );
		} finally {
			pcntl_signal( 1, $before );
		}

		$this->assertSame( [], $this->delivered );
	}

	private function signal_trap(): SignalTrap {
		return new SignalTrap(
			function ( int $signal ): void {
				$this->delivered[] = $signal;
			}
		);
	}

	/**
	 * What Ctrl-C sends
	 */
	private static function interrupt(): void {
		posix_kill( (int) getmypid(), self::SIGINT );
	}
}
