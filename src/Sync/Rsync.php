<?php

namespace n5s\WpCliMove\Sync;

use n5s\WpCliMove\Stage\UnsupportedSchemeException;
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
	 */
	public function arguments( Transfer $transfer, string $source_path, string $destination_path, array $excludes = [] ): string {
		// Patterns are placeholders too: escaped by esc_cmd like the paths,
		// and a `%` in one never reaches the format.
		$rsync_args = Utils\assoc_args_to_str( self::DEFAULT_RSYNC_ARGS ) . str_repeat( ' --exclude=%s', count( $excludes ) );

		$source      = $transfer->source()->stage->connection->rsync_location( "{$source_path}/" );
		$destination = $transfer->destination()->stage->connection->rsync_location( "{$destination_path}/" );
		$rsh         = $transfer->remote->stage->connection->rsync_rsh();

		// The transport is not the connection's shell command: that one is
		// already shell-escaped, so routing it through --rsh escapes it twice.
		// GNU rsync tolerates the extra quotes, but openrsync (macOS 15+/BSD)
		// does not. esc_cmd escapes the transport exactly once; the host
		// travels in the `[user@]host:path` location.
		return null === $rsh
			? Utils\esc_cmd( "{$rsync_args} %s %s", ...$excludes, ...[ $source, $destination ] )
			: Utils\esc_cmd( "{$rsync_args} --rsh=%s %s %s", ...$excludes, ...[ $rsh, $source, $destination ] );
	}
}
