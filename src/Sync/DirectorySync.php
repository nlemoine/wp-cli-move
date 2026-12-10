<?php

namespace n5s\WpCliMove\Sync;

use LogicException;
use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\UnsupportedSchemeException;
use RuntimeException;

/**
 * Mirrors a content directory of the source onto the destination
 */
final class DirectorySync {

	/**
	 * Files of a development checkout that have no place on another stage
	 *
	 * Not applied to uploads, whose command line is unchanged since 0.x.
	 */
	private const EXCLUDES = [ '.git/', 'node_modules/', '.DS_Store' ];

	private readonly string $path_expression;

	/**
	 * @throws LogicException When the content is not a directory.
	 */
	public function __construct(
		private readonly Content $content,
		private readonly Reporter $reporter,
		private readonly Rsync $rsync,
		private readonly bool $dry_run,
		private readonly ?string $backups_directory = null,
	) {
		$path_expression = $content->path_expression();
		if ( null === $path_expression ) {
			throw new LogicException( "The {$content->label()} is not a directory." );
		}

		$this->path_expression = $path_expression;
	}

	/**
	 * Whether the destination can tell where the directory is
	 */
	public function is_ready( Transfer $transfer ): bool {
		return null !== $transfer->destination()->directory_path( $this->path_expression, $this->path_description() );
	}

	/**
	 * @throws RuntimeException
	 */
	public function run( Transfer $transfer ): void {
		$source      = $transfer->source();
		$destination = $transfer->destination();

		$source_path      = $source->directory_path( $this->path_expression, $this->path_description() );
		$destination_path = $destination->directory_path( $this->path_expression, $this->path_description() );

		if ( null !== $source_path && null === $destination_path && $this->dry_run ) {
			// The one place where a dry run changes what is done: the database
			// the destination needs was not actually synced, so its path cannot
			// be read.
			$this->reporter->note( sprintf( '%s would be synced once the database is in place, the %s of %s cannot be read before.', ucfirst( $this->content->label() ), $this->path_description(), $destination->stage->name ) );
			return;
		}

		if ( null === $source_path ) {
			throw $this->unreadable_path_error( $source );
		}

		if ( null === $destination_path ) {
			throw $this->unreadable_path_error( $destination );
		}

		if ( Direction::Pull === $transfer->direction ) {
			$this->assert_safe_destination( $transfer->local, $destination_path );
		}

		try {
			$arguments = $this->rsync->arguments( $transfer, $source_path, $destination_path, Content::Uploads === $this->content ? [] : self::EXCLUDES );
		} catch ( UnsupportedSchemeException $e ) {
			throw new RuntimeException( sprintf( '%s can only be synced over SSH, alias %s uses %s.', ucfirst( $this->content->label() ), $transfer->remote->stage->name, $e->scheme ), 0, $e );
		}

		// Mirroring a directory missing on the source would empty the
		// destination: mu-plugins and languages often do not exist. Uploads
		// are not checked, their command sequence is unchanged since 0.x.
		$source_exists = Content::Uploads === $this->content || $source->has_directory( $source_path );

		// The direction rather than `Sync`, which does not tell it.
		$pull   = Direction::Pull === $transfer->direction;
		$remote = $transfer->remote->stage->name;

		$this->reporter->step(
			// The local install either way: it pulls from the remote, or pushes to it.
			$transfer->local->stage,
			$pull ? "Pull {$this->content->label()} from {$remote}" : "Push {$this->content->label()} to {$remote}",
			function () use ( $transfer, $arguments, $source, $source_exists, $pull ): void {
				if ( ! $source_exists ) {
					// Under the line of its step, like any note: on its own
					// it would read as part of the step before.
					$this->reporter->note( sprintf( 'No %s directory on %s, nothing to %s.', $this->content->label(), $source->stage->name, $pull ? 'pull' : 'push' ) );
					return;
				}

				$summary = Rsync::summarize( $transfer->local->exec( 'rsync', $arguments )->stdout );
				if ( null !== $summary ) {
					$this->reporter->note( $summary );
				}
			}
		);
	}

	/**
	 * Refuse to mirror onto a local directory a pull must not empty
	 *
	 * The path comes from the database just pulled: the upload directory
	 * follows the `upload_path` option, which the URL replacement leaves
	 * alone, and `.` there is the root of WordPress. rsync mirrors with
	 * `--delete`: a path of the server, or one set by whoever administers
	 * the remote site, would empty a directory of this machine.
	 *
	 * Compared as written, links not followed: an uploads directory linked
	 * to shared storage outside the project is fine. A `..` right after a
	 * link is the exception, rsync climbs from where the link points.
	 *
	 * @throws RuntimeException
	 */
	private function assert_safe_destination( Installation $local, string $path ): void {
		$root  = rtrim( self::normalize( $local->stage->path ), '/' );
		$parts = [];
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}

			if ( '..' === $part ) {
				$parent = '/' . implode( '/', $parts );
				if ( is_link( $parent ) ) {
					throw $this->unsafe_destination_error( $local, $path, "it goes up from the link {$parent} with `..`, which rsync follows to where the link points. Write the path without `..` after a link" );
				}

				array_pop( $parts );
				continue;
			}

			$parts[] = $part;
		}

		$directory = '/' . implode( '/', $parts );
		if ( $directory === $root || '' === $root ) {
			throw $this->unsafe_destination_error( $local, $path, "it is the root of the project ({$local->stage->path})" );
		}

		if ( ! str_starts_with( $directory, $root . '/' ) ) {
			throw $this->unsafe_destination_error( $local, $path, "it is outside of the project ({$local->stage->path}). If it really is the directory to sync, run `wp move` from a directory holding it (a wp-cli.yml sets the root of the project)" );
		}

		// Followed if the directory is a link: what rsync writes into.
		foreach ( [ 'wp-load.php', 'wp-config.php' ] as $file ) {
			if ( file_exists( "{$directory}/{$file}" ) ) {
				throw $this->unsafe_destination_error( $local, $path, "it holds a WordPress install ({$file})" );
			}
		}

		if ( null !== $this->backups_directory ) {
			$backups = self::normalize( $this->backups_directory );
			if ( $backups === $directory || str_starts_with( $backups, $directory . '/' ) ) {
				throw $this->unsafe_destination_error( $local, $path, "it holds the backups directory ({$this->backups_directory})" );
			}
		}
	}

	private function unsafe_destination_error( Installation $local, string $path, string $reason ): RuntimeException {
		return new RuntimeException( sprintf( 'The %s of %s is %s, a pull will not mirror it, deleting what the source does not have: %s.', $this->path_description(), $local->stage->name, $path, $reason ) );
	}

	/**
	 * An absolute path without `.`, `..` and repeated slashes, links not followed
	 */
	private static function normalize( string $path ): string {
		$parts = [];
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}

			if ( '..' === $part ) {
				array_pop( $parts );
				continue;
			}

			$parts[] = $part;
		}

		return '/' . implode( '/', $parts );
	}

	private function unreadable_path_error( Installation $installation ): RuntimeException {
		return new RuntimeException( "Could not read the {$this->path_description()} of {$installation->stage->name}, is WordPress installed there?" );
	}

	/**
	 * E.g. `themes directory`, and `upload path` as uploads always said
	 */
	private function path_description(): string {
		return Content::Uploads === $this->content ? 'upload path' : "{$this->content->label()} directory";
	}
}
