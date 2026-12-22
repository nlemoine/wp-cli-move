<?php

namespace n5s\WpCliMove\Process;

use Closure;

/**
 * Holds back an interruption (Ctrl-C, a kill) while something that must not stop halfway runs
 *
 * Left alone, PHP dies on the signal and no `finally` block runs. Here the
 * signal is recorded instead. The commands running at that time still get it
 * from the terminal and fail, which ends the callback with their exception,
 * cleanup included. A signal that reached this process alone is delivered
 * once the callback is over. A signal the process ignores (`nohup`) stays
 * ignored.
 *
 * Needs the pcntl extension: without it the callback simply runs.
 */
final class SignalTrap {

	/**
	 * SIGHUP, SIGINT and SIGTERM: their constants only exist with pcntl.
	 */
	private const SIGNALS = [ 1, 2, 15 ];

	/**
	 * @var Closure(int): void
	 */
	private readonly Closure $deliver;

	/**
	 * @param (Closure(int): void)|null $deliver Delivers a signal held back, to end the process as it would have.
	 */
	public function __construct( ?Closure $deliver = null ) {
		$this->deliver = $deliver ?? self::end_process( ... );
	}

	/**
	 * @template T
	 * @param Closure(): T $callback
	 * @return T
	 */
	public function run( Closure $callback ): mixed {
		if ( ! function_exists( 'pcntl_signal' ) || ! function_exists( 'pcntl_async_signals' ) || ! function_exists( 'pcntl_signal_get_handler' ) ) {
			return $callback();
		}

		$received = null;
		$handlers = [];
		// Handlers run as soon as the signal comes, whatever PHP is doing.
		$async = pcntl_async_signals( true );
		foreach ( self::SIGNALS as $signal ) {
			$handler = pcntl_signal_get_handler( $signal );
			// Ignored on purpose (`nohup`): it must not end the command later.
			if ( SIG_IGN === $handler ) {
				continue;
			}

			$handlers[ $signal ] = $handler;
			pcntl_signal(
				$signal,
				static function ( int $signal ) use ( &$received ): void {
					$received ??= $signal;
				}
			);
		}

		try {
			$result = $callback();
		} finally {
			foreach ( $handlers as $signal => $handler ) {
				pcntl_signal( $signal, $handler );
			}
			pcntl_async_signals( $async );
		}

		// Not after an exception: it already ends the command as a failure.
		if ( null !== $received ) {
			( $this->deliver )( $received );
		}

		return $result;
	}

	/**
	 * End the process the way the signal would have
	 */
	private static function end_process( int $signal ): void {
		if ( function_exists( 'posix_kill' ) && function_exists( 'pcntl_signal_dispatch' ) ) {
			// Handled as before the callback: the process ends there, unless
			// a handler of its own decides otherwise.
			posix_kill( (int) getmypid(), $signal );
			pcntl_signal_dispatch();

			return;
		}

		// The exit code a shell gives a process ended by this signal.
		exit( 128 + $signal ); // phpcs:ignore Generic.PHP.ForbiddenFunctions -- Not WP_CLI::halt(): a caller that captures the exit would go on after the interruption.
	}
}
