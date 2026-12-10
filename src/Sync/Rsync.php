<?php

namespace n5s\WpCliMove\Sync;

use n5s\WpCliMove\Output\Number;
use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use RuntimeException;
use WP_CLI\Utils;

/**
 * The arguments of the rsync command that mirrors a directory
 */
final class Rsync {

	// A link pointing outside the synced tree (a plugin linked from a
	// development checkout) would arrive as a dangling link and replace the
	// real directory on the destination: --copy-unsafe-links sends the files
	// it points to. A relative link inside the tree stays a link.
	private const DEFAULT_RSYNC_ARGS = [
		'progress'          => true,
		'recursive'         => true,
		'links'             => true,
		'copy-unsafe-links' => true,
		'perms'             => true,
		'times'             => true,
		'omit-dir-times'    => true,
		'compress'          => true,
		'delete'            => true,
		// Read by summarize().
		'stats'             => true,
	];

	/**
	 * What follows `rsync` on the command line
	 *
	 * @param Transfer $transfer
	 * @param string $source_path Directory of the source, without trailing slash.
	 * @param string $destination_path Directory of the destination, without trailing slash.
	 * @param list<string> $excludes rsync patterns, neither sent nor deleted on the destination.
	 * @return string
	 * @throws UnsupportedSchemeException When rsync cannot reach one of the stages.
	 * @throws RuntimeException When the remote path cannot be passed safely to the remote shell.
	 */
	public function arguments( Transfer $transfer, string $source_path, string $destination_path, array $excludes = [] ): string {
		// Patterns are placeholders too: escaped by esc_cmd like the paths,
		// and a `%` in one never reaches the format.
		$rsync_args = Utils\assoc_args_to_str( self::DEFAULT_RSYNC_ARGS ) . str_repeat( ' --exclude=%s', count( $excludes ) );

		$source      = $transfer->source()->stage->connection->rsync_location( "{$source_path}/" );
		$destination = $transfer->destination()->stage->connection->rsync_location( "{$destination_path}/" );
		$rsh         = $transfer->remote->stage->connection->rsync_rsh();

		if ( null !== $rsh ) {
			self::assert_safe_remote_path( $transfer, Direction::Pull === $transfer->direction ? $source_path : $destination_path );
		}

		// The transport is not the connection's shell command: that one is
		// already shell-escaped, so routing it through --rsh escapes it twice.
		// GNU rsync tolerates the extra quotes, but openrsync (macOS 15+/BSD)
		// does not. esc_cmd escapes the transport exactly once; the host
		// travels in the `[user@]host:path` location.
		return null === $rsh
			? Utils\esc_cmd( "{$rsync_args} %s %s", ...$excludes, ...[ $source, $destination ] )
			: Utils\esc_cmd( "{$rsync_args} --rsh=%s %s %s", ...$excludes, ...[ $rsh, $source, $destination ] );
	}

	/**
	 * What a sync did, in a few words, e.g. `12 files transferred, 3 deleted`
	 *
	 * Read from the statistics rsync prints with `--stats`. Deletions are only
	 * counted by rsync 3.1 and later: openrsync (the macOS default) does not
	 * tell them.
	 *
	 * @param string $output What rsync printed.
	 * @return string|null Null when rsync printed no statistics (a dry run, another implementation).
	 */
	public static function summarize( string $output ): ?string {
		$transferred = self::statistic( $output, 'Number of (?:regular )?files transferred' );
		if ( null === $transferred ) {
			return null;
		}

		$summary = 1 === $transferred ? '1 file transferred' : Number::format( $transferred ) . ' files transferred';
		$deleted = self::statistic( $output, 'Number of deleted files' );

		return null === $deleted || 0 === $deleted ? $summary : $summary . ', ' . Number::format( $deleted ) . ' deleted';
	}

	/**
	 * Read a number from the statistics of rsync
	 *
	 * @param string $output
	 * @param string $label Regular expression matching the name of the statistic.
	 */
	private static function statistic( string $output, string $label ): ?int {
		// Up to a details part, e.g. `1,234 (reg: 1,200, dir: 34)`.
		if ( 1 !== preg_match( '/^' . $label . ': ([^(\r\n]*)/m', $output, $matches ) ) {
			return null;
		}

		// Thousands are separated according to the locale.
		$digits = (string) preg_replace( '/\D/', '', $matches[1] );

		return '' === $digits ? null : (int) $digits;
	}

	/**
	 * Refuse a remote path the remote shell would split or expand
	 *
	 * openrsync (the macOS default) and GNU rsync before 3.2.4 hand the path
	 * of `host:path` to the remote shell unquoted: `/var/www/my site/uploads`
	 * would be synced into `/var/www/my`, with `--delete`. Local paths are
	 * quoted for the local shell and are not concerned.
	 *
	 * @throws RuntimeException
	 */
	private static function assert_safe_remote_path( Transfer $transfer, string $path ): void {
		if ( 1 === preg_match( '#^[A-Za-z0-9_@%+=:,./~-]+$#', $path ) ) {
			return;
		}

		throw new RuntimeException(
			sprintf(
				'Cannot sync %s on %s: rsync cannot pass this path safely to the remote shell. A remote path may only hold letters, digits and %s.',
				$path,
				$transfer->remote->stage->name,
				'_ @ % + = : , . / ~ -'
			)
		);
	}
}
