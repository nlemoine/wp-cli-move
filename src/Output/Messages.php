<?php

namespace n5s\WpCliMove\Output;

use n5s\WpCliMove\Stage\Stage;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Direction;
use n5s\WpCliMove\Sync\Transfer;

/**
 * The sentences that introduce and conclude each command
 *
 * {@see ConsoleReporter} prints them, adding what all commands share (the
 * dry-run line, the duration).
 */
final class Messages {

	/**
	 * E.g. `Pulling database from @prod (ssh://deploy@example.com/var/www/html).`
	 *
	 * @param Transfer $transfer
	 * @param list<Content> $contents
	 */
	public static function sync_introduction( Transfer $transfer, array $contents ): string {
		$remote = $transfer->remote->stage;

		return sprintf(
			Direction::Pull === $transfer->direction ? 'Pulling %s from %s (%s).' : 'Pushing %s to %s (%s).',
			self::describe_contents( $contents ),
			$remote->name,
			self::address( $remote )
		);
	}

	/**
	 * E.g. `The database and uploads of @prod will be overwritten. Continue?`
	 *
	 * @param Transfer $transfer
	 * @param list<Content> $contents
	 */
	public static function sync_confirmation( Transfer $transfer, array $contents ): string {
		return self::overwrite_confirmation( self::describe_contents( $contents ), $transfer->destination()->stage );
	}

	/**
	 * E.g. `Pulled database from @prod`, the duration is appended
	 *
	 * @param Transfer $transfer
	 * @param list<Content> $contents
	 */
	public static function sync_summary( Transfer $transfer, array $contents ): string {
		return sprintf(
			Direction::Pull === $transfer->direction ? 'Pulled %s from %s' : 'Pushed %s to %s',
			self::describe_contents( $contents ),
			$transfer->remote->stage->name
		);
	}

	/**
	 * E.g. `Pulled database from @prod before the hook failed.`
	 *
	 * Follows the error of a hook run after the sync: what it synced stays.
	 *
	 * @param Transfer $transfer
	 * @param list<Content> $contents
	 */
	public static function failed_hook_summary( Transfer $transfer, array $contents ): string {
		return self::sync_summary( $transfer, $contents ) . ' before the hook failed.';
	}

	/**
	 * E.g. `Restoring the database of @prod (ssh://deploy@example.com/var/www/html) from <file name>.`
	 *
	 * @param Stage $stage The stage restored.
	 * @param string $file_name
	 */
	public static function restore_introduction( Stage $stage, string $file_name ): string {
		return sprintf( 'Restoring the database of %s (%s) from %s.', $stage->name, self::address( $stage ), $file_name );
	}

	/**
	 * E.g. `The database of @prod will be overwritten. Continue?`
	 *
	 * @param Stage $stage The stage restored.
	 */
	public static function restore_confirmation( Stage $stage ): string {
		return self::overwrite_confirmation( 'database', $stage );
	}

	/**
	 * E.g. `Restored the database of @prod from <file name>`, the duration is appended
	 *
	 * @param Stage $stage The stage restored.
	 * @param string $file_name
	 */
	public static function restore_summary( Stage $stage, string $file_name ): string {
		return sprintf( 'Restored the database of %s from %s', $stage->name, $file_name );
	}

	/**
	 * E.g. `@prod forbids pushing database and plugins to it (...), nothing was synced.`
	 *
	 * @param Stage $stage The stage of the alias.
	 * @param Direction $direction
	 * @param list<Content> $contents The contents it forbids among those asked for.
	 */
	public static function forbidden_sync( Stage $stage, Direction $direction, array $contents ): string {
		return sprintf(
			Direction::Pull === $direction
				? '%1$s forbids pulling %2$s from it (`forbid.pull` in the `move` settings of its alias), nothing was synced.'
				: '%1$s forbids pushing %2$s to it (`forbid.push` in the `move` settings of its alias), nothing was synced.',
			$stage->name,
			self::describe_contents( $contents )
		);
	}

	/**
	 * E.g. `@prod forbids pushing database to it (...), so wp move restore does not write to it either.`
	 *
	 * @param Stage $stage The stage of the alias.
	 */
	public static function forbidden_restore( Stage $stage ): string {
		return sprintf( '%s forbids pushing database to it (`forbid.push` in the `move` settings of its alias), so `wp move restore` does not write to it either.', $stage->name );
	}

	private static function overwrite_confirmation( string $contents, Stage $stage ): string {
		return sprintf( 'The %s of %s will be overwritten. Continue?', $contents, $stage->name );
	}

	private static function address( Stage $stage ): string {
		return $stage->connection->address( $stage->path );
	}

	/**
	 * The contents synced, e.g. `database and uploads`, `database, uploads and themes`
	 *
	 * @param list<Content> $contents
	 */
	private static function describe_contents( array $contents ): string {
		$labels = array_map( fn( Content $content ): string => $content->label(), $contents );
		$last   = array_pop( $labels );

		return [] === $labels ? (string) $last : implode( ', ', $labels ) . ' and ' . $last;
	}
}
