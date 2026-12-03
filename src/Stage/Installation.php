<?php

namespace n5s\WpCliMove\Stage;

use n5s\WpCliMove\MoveCommand;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;
use WP_CLI\Utils;

/**
 * A stage, and the commands run on it
 */
final class Installation {

	private const FILE_TMP_DUMP = 'dump';

	/**
	 * Mutable, unlike the stage: the home URL, once read.
	 */
	private ?string $url;

	public function __construct(
		public readonly Stage $stage,
		private readonly Executor $executor,
	) {
		$this->url = $stage->url;
	}

	/**
	 * Whether this is the install `wp move` runs in
	 */
	private function is_local(): bool {
		// Temporary: a later step tells the stages apart without the connection.
		return $this->stage->connection instanceof LocalConnection;
	}

	/**
	 * Get the home URL
	 *
	 * Read once: the `url` setting of the alias, else WP_HOME (remote only, the
	 * local one is set as the `url` of the local alias), else the `home`
	 * option, else the fallback (an install with no WordPress database yet).
	 *
	 * @param string|null $fallback
	 * @throws \RuntimeException When there is no way to know it.
	 */
	public function home_url( ?string $fallback = null ): string {
		if ( ! isset( $this->url ) ) {
			$url = $this->read_url() ?? $fallback;
			if ( null === $url || '' === $url ) {
				throw new \RuntimeException(
					sprintf(
						'Could not read the home URL of %s. If WordPress is not installed there yet, set it with the `url` setting of %s.',
						$this->stage->name,
						$this->is_local() ? 'wp-cli.yml (or --url)' : 'the alias'
					)
				);
			}
			$this->url = $url;
		}

		return $this->url;
	}

	/**
	 * Read the home URL from the install
	 *
	 * @return string|null Null when WordPress is not installed.
	 */
	private function read_url(): ?string {
		// WP_HOME is often not defined in wp-config.php, the option is then read.
		$commands = $this->is_local() ? [ 'option get home' ] : [ 'config get WP_HOME', 'option get home' ];
		foreach ( $commands as $command ) {
			try {
				$url = trim( $this->wp( $command, Effect::Read )->stdout );
			} catch ( ProcessFailedException ) {
				continue;
			}

			if ( '' !== $url ) {
				return $url;
			}
		}

		return null;
	}

	/**
	 * Whether the database of the install exists
	 *
	 * @throws ProcessFailedException When the database cannot be reached for another reason.
	 */
	public function has_database(): bool {
		try {
			$this->wp( 'db query "SELECT 1"', Effect::Read );
		} catch ( ProcessFailedException $e ) {
			if ( self::is_unknown_database_error( $e->get_process_result()->stderr ) ) {
				return false;
			}

			throw $e;
		}

		return true;
	}

	/**
	 * Whether a MySQL/MariaDB client error says the database does not exist (ER_BAD_DB_ERROR)
	 *
	 * @param string $stderr
	 */
	public static function is_unknown_database_error( string $stderr ): bool {
		return 1 === preg_match( '/\bERROR 1049\b|Unknown database/', $stderr );
	}

	/**
	 * Create the database of the install
	 */
	public function create_database(): void {
		$this->wp( 'db create' );
	}

	/**
	 * Get the URLs of all sites in a multisite network
	 *
	 * @return list<string>|null Null when the install is not a multisite.
	 */
	public function site_urls(): ?array {
		try {
			$result = $this->wp( 'site list --field=url --format=json', Effect::Read );
		} catch ( ProcessFailedException ) {
			return null;
		}

		$urls = json_decode( $result->stdout, true );
		if ( ! is_array( $urls ) ) {
			return null;
		}

		return array_values( array_filter( $urls, is_string( ... ) ) );
	}

	/**
	 * Get the base table prefix
	 *
	 * @return string
	 */
	public function base_prefix(): string {
		$result = $this->wp( 'db prefix', Effect::Read );
		return trim( $result->stdout );
	}

	/**
	 * Get the upload path
	 *
	 * @return string
	 */
	public function upload_path(): string {
		$result = $this->wp( 'eval "echo wp_get_upload_dir()[\'basedir\'] ?? \'\';"', Effect::Read );
		return $result->stdout;
	}

	/**
	 * Get random hash
	 *
	 * @return string
	 */
	private function get_random_hash(): string {
		return substr( hash( 'xxh3', random_bytes( 256 ) ), 0, 7 );
	}

	/**
	 * Get the path to a file of the install
	 *
	 * @param string $file
	 * @return string
	 */
	public function get_file_path( string $file ): string {
		return $this->stage->path . '/' . $file;
	}

	/**
	 * Get default dump file namen eventually randomize it for "anonymous" dumps
	 *
	 * @param boolean $compress
	 * @param boolean $randomize
	 * @return string
	 */
	public function get_filename_tmp( $compress = true, bool $randomize = false ): string {
		return sprintf(
			'%s%s.sql%s',
			self::FILE_TMP_DUMP,
			$randomize ? '-' . $this->get_random_hash() : '',
			$compress ? '.gz' : ''
		);
	}

	/**
	 * Generate a filename for backups
	 *
	 * @return string
	 */
	public function get_filename_backup( bool $compress = true ): string {
		return sprintf(
			'%s_%s.sql%s',
			$this->get_filename_backup_prefix(),
			gmdate( 'Y-m-d_H-i-s' ),
			$compress ? '.gz' : ''
		);
	}

	/**
	 * Get the prefix for backup files
	 *
	 * @return string
	 */
	public function get_filename_backup_prefix(): string {
		return sprintf(
			'%s-backup',
			$this->stage->slug()
		);
	}

	/**
	 * Import a database dump
	 *
	 * @param string $file
	 * @return void
	 */
	public function import_db( string $file ): void {
		$command = Utils\esc_cmd( 'db import %s', $this->get_file_path( $file ) );
		$this->wp( $command );
	}

	/**
	 * Export a database dump
	 *
	 * @param Installation $to
	 * @param string $file
	 * @param boolean $compress
	 * @return ProcessResult
	 */
	public function export_db( Installation $to, string $file, bool $compress = true ): ProcessResult {
		// Formatted before anything else is appended: the SSH command below may
		// contain `%` (e.g. `-oControlPath=~/.ssh/cm-%r@%h:%p`).
		$command = sprintf( 'db export %s -', trim( Utils\assoc_args_to_str( MoveCommand::DEFAULT_MYSQLDUMP_ASSOC_ARGS ) ) );
		if ( $compress ) {
			$command .= ' | gzip -9';
		}

		if ( ! $to->stage->connection instanceof LocalConnection ) {
			$command .= ' | ' . $to->stage->connection->command(
				sprintf(
					'%s%s > %s',
					$compress ? 'gzip' : 'cat',
					$compress ? ' -d' : '',
					escapeshellarg( $to->get_file_path( $file ) )
				)
			);
		} else {
			$command .= Utils\esc_cmd( ' > %s', $to->get_file_path( $file ) );
		}

		return $this->wp( $command );
	}

	/**
	 * Remove a file
	 *
	 * @param string $file Relative path to file
	 * @return void
	 */
	public function remove_file( string $file ): void {
		$this->exec( 'rm', escapeshellarg( $this->get_file_path( $file ) ) );
	}

	/**
	 * Run a WP-CLI command
	 *
	 * @param string $command What follows `wp` (and the alias, for a remote one).
	 * @return ProcessResult
	 * @throws ProcessFailedException
	 */
	public function wp( string $command, Effect $effect = Effect::Write ): ProcessResult {
		return $this->executor->run( Command::wp( $command, $this->stage->name, ! $this->is_local(), $effect ) );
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

		return $this->executor->run( Command::raw( $command, $this->stage->name, ! $this->is_local(), $effect ) );
	}
}
