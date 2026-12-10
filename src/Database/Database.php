<?php

namespace n5s\WpCliMove\Database;

use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Stage\Installation;
use WP_CLI\Utils;

/**
 * The database of one installation
 */
final class Database {

	public const DEFAULT_MYSQLDUMP_ASSOC_ARGS = [
		'add-drop-table'     => true,
		// Since MySQL 8.0.21, mysqldump needs the PROCESS privilege to dump
		// tablespaces, which shared hosting accounts seldom have. Recent
		// `wp db export` passes --no-tablespaces itself, an older one on a
		// remote does not. Given a value: WP-CLI reads a bare `--no-x` as
		// `x=false` and hands mysqldump `--tablespaces=`, which it refuses.
		// Not `--all-tablespaces` (0.x): meant for NDB Cluster, it overrides
		// --no-tablespaces.
		'no-tablespaces'     => 'true',
		'single-transaction' => true,
		'quick'              => true,
		'lock-tables'        => 'false',
		// assert_complete() reads the `-- Dump completed` comment, which
		// --skip-comments and --compact leave out. WP-CLI puts the `db export`
		// defaults of wp-cli.yml before the arguments given, and mysqldump
		// keeps the last value of an option: these two undo them.
		'compact'            => 'false',
		'comments'           => 'true',
	];

	public function __construct(
		private readonly Installation $installation,
	) {
	}

	/**
	 * Whether the database exists
	 *
	 * @throws ProcessFailedException When the database cannot be reached for another reason.
	 */
	public function exists(): bool {
		try {
			$this->installation->wp( 'db query "SELECT 1"', Effect::Read );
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
	 * Create the database
	 */
	public function create(): void {
		$this->installation->wp( 'db create' );
	}

	/**
	 * Import a dump stored on this installation
	 *
	 * @param Dump $dump
	 */
	public function import( Dump $dump ): void {
		$this->installation->wp( Utils\esc_cmd( 'db import %s', $dump->path ) );
	}

	/**
	 * Refuse a dump mysqldump did not finish
	 *
	 * mysqldump writes `-- Dump completed` last. A dump streamed through a
	 * pipe (the upload of a push) can be cut short without any command
	 * failing, and importing it would leave a partial database.
	 *
	 * @param Dump $dump An uncompressed dump stored on this installation.
	 * @throws IncompleteDumpException
	 * @throws ProcessFailedException When it cannot be told, e.g. the stage cannot be reached.
	 */
	public function assert_complete( Dump $dump ): void {
		if ( $dump->compressed ) {
			throw new \LogicException( "Only an uncompressed dump can be checked, got {$dump->path}." );
		}

		try {
			// Changes nothing, but not a read: in a dry run the dump it reads
			// was never written.
			$this->installation->exec( 'tail', '-n 1 ' . escapeshellarg( $dump->path ) . " | grep -q '^-- Dump completed'" );
		} catch ( ProcessFailedException $e ) {
			// grep answers 1 when the line is missing; anything else (2, 255
			// for ssh) is not an answer.
			if ( 1 !== $e->get_process_result()->exit_code ) {
				throw $e;
			}

			throw new IncompleteDumpException(
				sprintf(
					'The database dump %s on %s is incomplete: it does not end with the `-- Dump completed` line mysqldump writes last. Nothing was imported.',
					basename( $dump->path ),
					$this->installation->stage->name
				),
				0,
				$e
			);
		}
	}

	/**
	 * Get the tables matching names or patterns
	 *
	 * Patterns are the ones of `wp db tables` (`*`, `?`), matched against
	 * every table of the database, prefixed or not.
	 *
	 * @param list<string> $patterns
	 * @return list<string> Empty when none matches.
	 * @throws ProcessFailedException
	 * @throws \RuntimeException When what was printed is not a list of table names.
	 */
	public function tables( array $patterns ): array {
		if ( [] === $patterns ) {
			return [];
		}

		$command = 'db tables' . str_repeat( ' %s', count( $patterns ) ) . ' --all-tables --format=csv';
		try {
			$result = $this->installation->wp( Utils\esc_cmd( $command, ...$patterns ), Effect::Read );
		} catch ( ProcessFailedException $e ) {
			// What it answers when nothing matches, a table that does not
			// exist on this stage is not an error.
			if ( str_contains( $e->get_process_result()->stderr, "Couldn't find any tables matching" ) ) {
				return [];
			}

			throw $e;
		}

		// Loads WordPress, unlike `db export`: something printed around the
		// list (a plugin that echoes) would make a table name nobody has,
		// and the table meant to be left out would be synced.
		$tables = explode( ',', trim( $result->stdout ) );
		foreach ( $tables as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_$]+$/D', $table ) ) {
				// The entry refused, not the whole output: it can be long.
				throw new \RuntimeException( sprintf( 'Could not read the tables of %s matching %s: `wp db tables` printed "%s", not a table name.', $this->installation->stage->name, implode( ' ', $patterns ), \cli\safe_substr( $table, 0, 100 ) ) );
			}
		}

		return $tables;
	}

	/**
	 * Export the database to a dump stored on a target installation
	 *
	 * @param Installation $target Where the dump is stored.
	 * @param Dump $dump
	 * @param bool $compress_transfer Compress the stream while it travels, the
	 *                                dump is stored as `$dump` says.
	 * @param list<string> $excluded_tables Tables left out of the dump, by name.
	 * @return ProcessResult What the export printed: on its way to a remote, a failure of mysqldump only shows there.
	 */
	public function export( Installation $target, Dump $dump, bool $compress_transfer = false, array $excluded_tables = [] ): ProcessResult {
		// Nothing appended is used as a format: the SSH command below may
		// contain `%` (e.g. `-oControlPath=~/.ssh/cm-%r@%h:%p`).
		$command = 'db export ' . trim( Utils\assoc_args_to_str( self::DEFAULT_MYSQLDUMP_ASSOC_ARGS ) );
		if ( [] !== $excluded_tables ) {
			$command .= Utils\esc_cmd( ' --exclude_tables=%s', implode( ',', $excluded_tables ) );
		}
		$command   .= ' -';
		$connection = $target->stage->connection;

		// The file is written first, then gzipped in place. Piping the export
		// to gzip would hide its failure: a pipe returns the exit code of its
		// last command, and a failed mysqldump would leave a truncated file
		// that passes for a backup.
		$path     = $dump->get_uncompressed_path();
		$command .= $connection->write_to( $path, $compress_transfer );
		if ( $dump->compressed ) {
			$command .= ' && ' . $connection->command( 'gzip -9 ' . escapeshellarg( $path ) );
		}

		return $this->installation->wp( $command );
	}

	/**
	 * Run a search-replace
	 *
	 * @param UrlReplacement $replacement
	 * @return int|null How many replacements were made, null when it was not told (a dry run).
	 */
	public function search_replace( UrlReplacement $replacement ): ?int {
		// WP-CLI has no end of options: an argument starting with a dash is
		// read as one (`--exec` runs PHP), however it is quoted. The values
		// come from the stages, which are checked; this is the last guard.
		foreach ( [ $replacement->search, $replacement->replace, ...$replacement->tables ] as $argument ) {
			if ( str_starts_with( $argument, '-' ) ) {
				throw new \RuntimeException( sprintf( 'Refusing to run `wp search-replace` on %s with %s: WP-CLI would read it as an option.', $this->installation->stage->name, $argument ) );
			}
		}

		$command = Utils\esc_cmd( 'search-replace %s %s', $replacement->search, $replacement->replace );

		foreach ( $replacement->tables as $table ) {
			$command .= Utils\esc_cmd( ' %s', $table );
		}

		if ( null !== $replacement->url ) {
			// Bootstrap against a URL the database currently contains, the
			// configured DOMAIN_CURRENT_SITE may not.
			$command .= Utils\esc_cmd( ' --url=%s', $replacement->url );
		}

		if ( [] === $replacement->tables ) {
			// Scope to all prefixed tables. By default search-replace only
			// covers the tables registered on $wpdb (--network too), which
			// misses plugin tables (e.g. Yoast indexables).
			$command .= ' --all-tables-with-prefix';
		}

		// Only the number of replacements is printed, instead of one line per
		// column of every table.
		$count = trim( $this->installation->wp( $command . ' --format=count' )->stdout );

		return ctype_digit( $count ) ? (int) $count : null;
	}
}
