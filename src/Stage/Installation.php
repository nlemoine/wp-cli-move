<?php

namespace n5s\WpCliMove\Stage;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;

/**
 * A stage, and the commands run on it
 */
final class Installation {

	/**
	 * Mutable, unlike the stage: the home URL, once read.
	 */
	private ?string $url = null;

	public function __construct(
		public readonly Stage $stage,
		private readonly Executor $executor,
	) {
	}

	/**
	 * Get the home URL
	 *
	 * Read once, from the first source giving a valid URL
	 * ({@see HomeUrl::normalize()}): the `url` setting of the alias, else
	 * WP_HOME (remote only, the local one is set as the `url` of the local
	 * alias), else the `home` option, else the fallback (an install with no
	 * WordPress database yet).
	 *
	 * @param string|null $fallback
	 * @throws \RuntimeException When there is no way to know it.
	 */
	public function home_url( ?string $fallback = null ): string {
		if ( null !== $this->url ) {
			return $this->url;
		}

		$refused = null;
		foreach ( $this->url_candidates( $fallback ) as $candidate ) {
			if ( '' === trim( $candidate ) ) {
				continue;
			}

			$url = HomeUrl::normalize( $candidate );
			if ( null !== $url ) {
				$this->url = $url;
				return $url;
			}

			$refused = $candidate;
		}

		$message = sprintf(
			'Could not read the home URL of %s. If WordPress is not installed there yet, set it with the `url` setting of %s.',
			$this->stage->name,
			$this->stage->current ? 'wp-cli.yml (or --url)' : 'the alias'
		);

		if ( null !== $refused ) {
			$message .= sprintf( ' The last value read, "%s", is not a home URL: one line, with an http or https scheme and a host, without query or fragment.', trim( $refused ) );
		}

		throw new \RuntimeException( $message );
	}

	/**
	 * The values that may hold the home URL, in the order they are tried
	 *
	 * Lazy: the install is only asked when the settings gave nothing valid.
	 *
	 * @param string|null $fallback
	 * @return \Generator<int, string>
	 */
	private function url_candidates( ?string $fallback ): \Generator {
		if ( null !== $this->stage->url ) {
			yield $this->stage->url;
		}

		// WP_HOME is often not defined in wp-config.php, the option is then read.
		$commands = $this->stage->current ? [ 'option get home' ] : [ 'config get WP_HOME', 'option get home' ];
		foreach ( $commands as $command ) {
			try {
				$value = $this->wp( $command, Effect::Read )->stdout;
			} catch ( ProcessFailedException ) {
				continue;
			}

			yield $value;
		}

		if ( null !== $fallback ) {
			yield $fallback;
		}
	}

	/**
	 * Get the URLs of all sites in a multisite network
	 *
	 * @return list<string>|null Normalized like a home URL, null when the install is not a multisite.
	 * @throws ProcessFailedException When it cannot be told, e.g. the stage cannot be reached.
	 * @throws \RuntimeException When what was printed is not a list of plain http(s) URLs.
	 */
	public function site_urls(): ?array {
		try {
			$result = $this->wp( 'site list --field=url --format=json', Effect::Read );
		} catch ( ProcessFailedException $e ) {
			// Only WP-CLI's answer for a single site: an ssh timeout taken for
			// it would replace the main URL of a multisite alone, and succeed.
			if ( ! str_contains( $e->get_process_result()->stderr, 'This is not a multisite installation.' ) ) {
				throw $e;
			}

			return null;
		}

		$urls = json_decode( $result->stdout, true );
		if ( ! is_array( $urls ) ) {
			// Something printed around the list (a plugin that echoes) must
			// not pass for a single site either.
			if ( '' !== trim( $result->stdout ) ) {
				throw new \RuntimeException( sprintf( 'Could not read the sites of %s: `wp site list` did not print a list.', $this->stage->name ) );
			}

			return null;
		}

		// Searched and replaced like the home URL, held to the same rules.
		$site_urls = [];
		foreach ( $urls as $url ) {
			$site_url = is_string( $url ) ? HomeUrl::normalize( $url ) : null;
			if ( null === $site_url ) {
				throw new \RuntimeException( sprintf( 'Could not read the sites of %s: `wp site list` printed %s, not a plain http(s) URL.', $this->stage->name, is_string( $url ) ? $url : gettype( $url ) ) );
			}
			$site_urls[] = $site_url;
		}

		return $site_urls;
	}

	/**
	 * Get the base table prefix
	 *
	 * @return string
	 * @throws \RuntimeException When nothing was read: the bare domain would be replaced in tables `blogs` and `site`.
	 */
	public function base_prefix(): string {
		$prefix = trim( $this->wp( 'db prefix', Effect::Read )->stdout );
		if ( '' === $prefix ) {
			throw new \RuntimeException( sprintf( 'Could not read the table prefix of %s, `wp db prefix` printed nothing (a `quiet: true` setting in a wp-cli.yml it reads would do that).', $this->stage->name ) );
		}

		// What WordPress itself allows. It is written in front of table names
		// on the search-replace command line: a `--` there would be an option.
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) {
			throw new \RuntimeException( sprintf( 'Could not read the table prefix of %s, `wp db prefix` printed "%s": a prefix holds only letters, digits and underscores.', $this->stage->name, $prefix ) );
		}

		return $prefix;
	}

	/**
	 * Get the path of a directory, as WordPress tells it
	 *
	 * @param string $expression PHP expression evaluated once WordPress is loaded,
	 *                           e.g. `WP_PLUGIN_DIR`. Written inside double quotes:
	 *                           it must not hold any.
	 * @param string $directory What the path is, for the error, e.g. `plugins directory`.
	 * @return string|null Null when WordPress cannot be loaded there, or the path is empty.
	 * @throws \RuntimeException When what was read is not an absolute path.
	 */
	public function directory_path( string $expression, string $directory ): ?string {
		try {
			$result = $this->wp( "eval \"echo {$expression};\"", Effect::Read );
		} catch ( ProcessFailedException ) {
			return null;
		}

		$path = trim( $result->stdout );
		if ( '' === $path ) {
			return null;
		}

		// The path is handed to `rsync --delete`: a warning printed before it,
		// or a relative path, would mirror the wrong directory.
		if ( ! str_starts_with( $path, '/' ) || 1 === preg_match( '/[\r\n]/', $path ) ) {
			throw new \RuntimeException( sprintf( 'Could not read the %s of %s: "%s" is not an absolute path.', $directory, $this->stage->name, $path ) );
		}

		return $path;
	}

	/**
	 * Whether a directory exists on the stage
	 *
	 * @param string $path Absolute path on the install.
	 * @return bool
	 * @throws ProcessFailedException When it cannot be told, e.g. the stage cannot be reached.
	 */
	public function has_directory( string $path ): bool {
		try {
			$this->exec( 'test', '-d ' . escapeshellarg( $path ), Effect::Read );
		} catch ( ProcessFailedException $e ) {
			// `test` answers 1; anything else (255 for ssh) is not an answer,
			// and must not be taken for a missing directory.
			if ( 1 !== $e->get_process_result()->exit_code ) {
				throw $e;
			}

			return false;
		}

		return true;
	}

	/**
	 * Get the path to a file of the install
	 *
	 * @param string $file Relative to the root of the install.
	 * @return string
	 */
	public function path_to( string $file ): string {
		return $this->stage->path . '/' . $file;
	}

	/**
	 * Remove a file
	 *
	 * @param string $path Absolute path on the install.
	 * @param bool $force Succeed when the file does not exist.
	 * @return void
	 * @throws ProcessFailedException
	 */
	public function remove( string $path, bool $force = false ): void {
		$this->exec( 'rm', ( $force ? '-f ' : '' ) . escapeshellarg( $path ) );
	}

	/**
	 * Run a WP-CLI command
	 *
	 * @param string $command What follows `wp` (and the alias, for a remote one).
	 * @return ProcessResult
	 * @throws ProcessFailedException
	 */
	public function wp( string $command, Effect $effect = Effect::Write ): ProcessResult {
		return $this->executor->run( Command::wp( $command, $this->stage->name, ! $this->stage->current, $effect ) );
	}

	/**
	 * Run an arbitrary command
	 *
	 * @param string $binary
	 * @param string $arguments
	 * @return ProcessResult
	 * @throws ProcessFailedException
	 */
	public function exec( string $binary, string $arguments, Effect $effect = Effect::Write ): ProcessResult {
		$command = $this->stage->connection->command( $binary . ' ' . trim( $arguments ) );

		return $this->executor->run( Command::raw( $command, $this->stage->name, ! $this->stage->current, $effect ) );
	}

	/**
	 * Run a shell command line from the root of the install
	 *
	 * The line is run as written: it is the user's own (a hook), not built
	 * from values to escape. It is not chained to the `cd` with `&&`: in
	 * `cd dir && a || b`, `b` would run elsewhere when the `cd` fails.
	 *
	 * @param string $command
	 * @return ProcessResult
	 * @throws ProcessFailedException
	 */
	public function shell( string $command, Effect $effect = Effect::Write ): ProcessResult {
		$line = $this->stage->connection->command( 'cd ' . escapeshellarg( $this->stage->path ) . ' || exit; ' . $command );

		return $this->executor->run( Command::raw( $line, $this->stage->name, ! $this->stage->current, $effect ) );
	}
}
