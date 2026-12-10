<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Database\Dump;
use n5s\WpCliMove\Process\DryRunExecutor;
use n5s\WpCliMove\Process\Effect;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Restore\DatabaseRestore;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Sequence of commands run by a restore.
 */
final class DatabaseRestoreTest extends TestCase {

	private const EXPORT = "wp db export --add-drop-table --no-tablespaces='true' --single-transaction --quick --lock-tables='false' --compact='false' --comments='true' -";

	private const COMPRESSED = '/srv/backups/2026-12-03_11-41-48_prod_before-push.sql.gz';

	private const UNCOMPRESSED = '/srv/backups/2026-12-03_11-41-48_prod_before-push.sql';

	private RecordingReporter $reporter;

	private RecordingExecutor $executor;

	private string $local_path;

	/**
	 * An existing directory, removed after each test.
	 */
	private string $backups_directory;

	protected function setUp(): void {
		$this->reporter          = new RecordingReporter();
		$this->executor          = new RecordingExecutor();
		$this->local_path        = rtrim( sys_get_temp_dir(), '/' );
		$this->backups_directory = $this->local_path . '/wp-move-backups-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->backups_directory );
	}

	protected function tearDown(): void {
		rmdir( $this->backups_directory );
	}

	public function test_a_compressed_backup_into_a_remote_stage(): void {
		$this->restore( $this->remote(), new Dump( self::COMPRESSED, true ) );

		$this->assertSame(
			[
				"@local gzip -t '" . self::COMPRESSED . "'",
				'@prod wp db query "SELECT 1"',
				'@prod ' . self::EXPORT . " > '{$this->backups_directory}/<DATE>_prod_before-restore.sql.part' && gzip -9 '{$this->backups_directory}/<DATE>_prod_before-restore.sql.part'",
				"@local mv '{$this->backups_directory}/<DATE>_prod_before-restore.sql.part.gz' '{$this->backups_directory}/<DATE>_prod_before-restore.sql.gz'",
				"@local gzip -dc '" . self::COMPRESSED . "' | gzip -9 | {$this->ssh( "gzip -d > '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				"@prod wp db import '/var/www/html/.wp-move-dump-<HASH>.sql'",
				"@prod {$this->ssh( "rm '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
			],
			$this->lines()
		);
		$this->assertSame(
			[
				'step @prod Back up the @prod database',
				'step @prod Upload the backup to @prod',
				'step @prod Import the backup into @prod',
			],
			$this->events()
		);
	}

	public function test_an_uncompressed_backup_into_a_remote_stage(): void {
		$this->restore( $this->remote(), new Dump( self::UNCOMPRESSED ) );

		$this->assertSame(
			[
				'@prod wp db query "SELECT 1"',
				'@prod ' . self::EXPORT . " > '{$this->backups_directory}/<DATE>_prod_before-restore.sql.part' && gzip -9 '{$this->backups_directory}/<DATE>_prod_before-restore.sql.part'",
				"@local mv '{$this->backups_directory}/<DATE>_prod_before-restore.sql.part.gz' '{$this->backups_directory}/<DATE>_prod_before-restore.sql.gz'",
				"@local cat '" . self::UNCOMPRESSED . "' | gzip -9 | {$this->ssh( "gzip -d > '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				"@prod wp db import '/var/www/html/.wp-move-dump-<HASH>.sql'",
				"@prod {$this->ssh( "rm '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
			],
			$this->lines()
		);
	}

	public function test_a_compressed_backup_into_the_local_install(): void {
		$this->restore( $this->local(), new Dump( self::COMPRESSED, true ) );

		$this->assertSame(
			[
				"@local gzip -t '" . self::COMPRESSED . "'",
				'@local wp db query "SELECT 1"',
				'@local ' . self::EXPORT . " > '{$this->backups_directory}/<DATE>_local_before-restore.sql.part' && gzip -9 '{$this->backups_directory}/<DATE>_local_before-restore.sql.part'",
				"@local mv '{$this->backups_directory}/<DATE>_local_before-restore.sql.part.gz' '{$this->backups_directory}/<DATE>_local_before-restore.sql.gz'",
				"@local gzip -dc '" . self::COMPRESSED . "' > '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			$this->lines()
		);
		$this->assertSame( [ 'step @local Back up the @local database', 'step @local Import the backup into @local' ], $this->events() );
	}

	public function test_the_backup_restored_is_not_removed_with_the_older_ones(): void {
		$restored = "{$this->backups_directory}/2026-12-01_09-00-00_local_before-pull-from-prod.sql.gz";
		$older    = "{$this->backups_directory}/2026-11-01_09-00-00_local_before-pull-from-prod.sql.gz";
		file_put_contents( $restored, 'x' );
		file_put_contents( $older, 'x' );

		try {
			$this->restore( $this->local(), new Dump( $restored, true ), keep: 1 );
		} finally {
			unlink( $restored );
			unlink( $older );
		}

		// Once the backup is imported, the older one only.
		$lines = $this->executor->lines();
		$this->assertSame( "@local rm '{$older}'", end( $lines ) );
		$this->assertCount( 1, array_filter( $lines, fn( string $line ): bool => str_starts_with( $line, '@local rm ' ) && str_contains( $line, '_before-' ) ) );
		$this->assertCount( 1, array_filter( $lines, fn( string $line ): bool => str_starts_with( $line, "@local gzip -dc '{$restored}' > " ) ) );
	}

	public function test_a_failed_extraction_removes_the_partial_copy(): void {
		$this->executor->fail( '@local', 'gzip -dc' );

		$this->assert_failure( fn() => $this->restore( $this->local(), new Dump( self::COMPRESSED, true ) ) );

		$this->assertSame(
			[
				"@local gzip -dc '" . self::COMPRESSED . "' > '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm -f '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), -2 )
		);
	}

	public function test_a_failed_local_import_removes_the_extracted_copy(): void {
		$this->executor->fail( '@local', 'db import' );

		$this->assert_failure( fn() => $this->restore( $this->local(), new Dump( self::COMPRESSED, true ) ) );

		$this->assertSame(
			[
				"@local wp db import '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
				"@local rm -f '{$this->local_path}/.wp-move-dump-<HASH>.sql'",
			],
			array_slice( $this->lines(), -2 )
		);
	}

	public function test_an_uncompressed_backup_into_the_local_install_is_imported_where_it_is(): void {
		$this->restore( $this->local(), new Dump( self::UNCOMPRESSED ) );

		$this->assertSame(
			[
				'@local wp db query "SELECT 1"',
				'@local ' . self::EXPORT . " > '{$this->backups_directory}/<DATE>_local_before-restore.sql.part' && gzip -9 '{$this->backups_directory}/<DATE>_local_before-restore.sql.part'",
				"@local mv '{$this->backups_directory}/<DATE>_local_before-restore.sql.part.gz' '{$this->backups_directory}/<DATE>_local_before-restore.sql.gz'",
				"@local wp db import '" . self::UNCOMPRESSED . "'",
			],
			$this->lines()
		);
		$this->assertSame( [ 'step @local Back up the @local database', 'step @local Import the backup into @local' ], $this->events() );
	}

	public function test_another_install_on_this_machine_is_uploaded_to_with_a_redirection(): void {
		$other = new Installation( new Stage( '@other', '/srv/other', new LocalConnection() ), $this->executor );

		$this->restore( $other, new Dump( self::COMPRESSED, true ) );

		$this->assertSame(
			[
				"@local gzip -t '" . self::COMPRESSED . "'",
				'@other wp db query "SELECT 1"',
				'@other ' . self::EXPORT . " > '{$this->backups_directory}/<DATE>_other_before-restore.sql.part' && gzip -9 '{$this->backups_directory}/<DATE>_other_before-restore.sql.part'",
				"@local mv '{$this->backups_directory}/<DATE>_other_before-restore.sql.part.gz' '{$this->backups_directory}/<DATE>_other_before-restore.sql.gz'",
				"@local gzip -dc '" . self::COMPRESSED . "' > '/srv/other/.wp-move-dump-<HASH>.sql'",
				"@other wp db import '/srv/other/.wp-move-dump-<HASH>.sql'",
				"@other rm '/srv/other/.wp-move-dump-<HASH>.sql'",
			],
			$this->lines()
		);
		$this->assertSame( [ 'step @other Back up the @other database', 'step @other Upload the backup to @other', 'step @other Import the backup into @other' ], $this->events() );
	}

	public function test_a_stage_without_database_is_created_instead_of_backed_up(): void {
		$this->executor->fail( '@prod', 'db query', "ERROR 1049 (42000): Unknown database 'wp'" );

		$this->restore( $this->remote(), new Dump( self::COMPRESSED, true ) );

		$this->assertSame( [ "@local gzip -t '" . self::COMPRESSED . "'", '@prod wp db query "SELECT 1"', '@prod wp db create' ], array_slice( $this->lines(), 0, 3 ) );
		$this->assertSame( [ 'No database on @prod yet, nothing to back up.' ], $this->reporter->notes() );
		$this->assertSame( [ '@prod Create the @prod database', '@prod Upload the backup to @prod', '@prod Import the backup into @prod' ], $this->reporter->steps() );
	}

	public function test_a_failed_upload_removes_the_temporary_dump(): void {
		$this->executor->fail( '@local', '| ssh' );

		$this->assert_failure( fn() => $this->restore( $this->remote(), new Dump( self::COMPRESSED, true ) ) );

		$this->assertSame(
			[
				"@local gzip -dc '" . self::COMPRESSED . "' | gzip -9 | {$this->ssh( "gzip -d > '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
				"@prod {$this->ssh( "rm -f '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
			],
			array_slice( $this->lines(), 4 )
		);
		$this->assertSame( [ '@prod Back up the @prod database', '@prod Upload the backup to @prod' ], $this->reporter->steps() );
	}

	public function test_a_failed_removal_after_a_failed_upload_does_not_hide_the_failure(): void {
		$this->executor->fail( '@local', '| ssh', 'Error: the upload failed.' )->fail( '@prod', 'rm ' );

		try {
			$this->restore( $this->remote(), new Dump( self::COMPRESSED, true ) );
			$this->fail( 'The restore should fail.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertStringContainsString( 'Error: the upload failed.', $e->getMessage() );
		}

		$this->assertCount( 1, $this->reporter->warnings() );
		$this->assertMatchesRegularExpression( '/^Could not remove \.wp-move-dump-[0-9a-f]{7}\.sql on @prod: Error: it failed\.$/', $this->reporter->warnings()[0] );
	}

	public function test_a_failed_import_stops_the_restore(): void {
		$this->executor->fail( '@prod', 'db import' );

		$this->assert_failure( fn() => $this->restore( $this->remote(), new Dump( self::COMPRESSED, true ) ) );

		// A database dump must not stay in a remote web root.
		$this->assertSame(
			[
				"@prod wp db import '/var/www/html/.wp-move-dump-<HASH>.sql'",
				"@prod {$this->ssh( "rm -f '/var/www/html/.wp-move-dump-<HASH>.sql'" )}",
			],
			array_slice( $this->lines(), -2 )
		);
		$this->assertSame( [ '@prod Back up the @prod database', '@prod Upload the backup to @prod', '@prod Import the backup into @prod' ], $this->reporter->steps() );
		$this->assertSame( [], $this->reporter->warnings() );
	}

	public function test_a_failed_removal_after_a_failed_import_does_not_hide_the_failure(): void {
		$this->executor->fail( '@prod', 'db import', 'Error: the import failed.' )->fail( '@prod', 'rm ' );

		try {
			$this->restore( $this->remote(), new Dump( self::COMPRESSED, true ) );
			$this->fail( 'The restore should fail.' );
		} catch ( ProcessFailedException $e ) {
			$this->assertStringContainsString( 'Error: the import failed.', $e->getMessage() );
		}

		$this->assertCount( 1, $this->reporter->warnings() );
		$this->assertMatchesRegularExpression( '/^Could not remove \.wp-move-dump-[0-9a-f]{7}\.sql on @prod: Error: it failed\.$/', $this->reporter->warnings()[0] );
	}

	public function test_a_failed_removal_of_the_remote_dump_is_an_error(): void {
		$this->executor->fail( '@prod', 'rm ' );

		$this->assert_failure( fn() => $this->restore( $this->remote(), new Dump( self::COMPRESSED, true ) ) );
		$this->assertSame( [], $this->reporter->warnings() );
	}

	public function test_a_failed_removal_of_the_local_dump_is_only_a_warning(): void {
		$this->executor->fail( '@local', 'rm ' );

		$this->restore( $this->local(), new Dump( self::COMPRESSED, true ) );

		$this->assertSame( [ 'Could not remove .wp-move-dump-<HASH>.sql on @local: Error: it failed.' ], self::mask( $this->reporter->warnings() ) );
	}

	public function test_a_damaged_backup_is_refused_before_anything_is_written(): void {
		$this->executor->fail( '@local', 'gzip -t', 'gzip: /srv/backups/2026-12-03_11-41-48_prod_before-push.sql.gz: unexpected end of file' );

		try {
			$this->restore( $this->remote(), new Dump( self::COMPRESSED, true ) );
			$this->fail( 'The restore should have failed.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'The backup 2026-12-03_11-41-48_prod_before-push.sql.gz is damaged, nothing was restored: gzip: /srv/backups/2026-12-03_11-41-48_prod_before-push.sql.gz: unexpected end of file', $e->getMessage() );
		}

		$this->assertSame( [ "@local gzip -t '" . self::COMPRESSED . "'" ], $this->lines() );
		$this->assertSame( [], $this->reporter->steps() );
	}

	public function test_a_failed_backup_stops_the_restore_before_anything_is_overwritten(): void {
		$this->executor->fail( '@prod', 'db export' );

		$this->assert_failure( fn() => $this->restore( $this->remote(), new Dump( self::COMPRESSED, true ) ) );

		// The export, then the removal of what it wrote.
		$this->assertCount( 4, $this->lines() );
		$this->assertStringStartsWith( "@local rm -f '{$this->backups_directory}/", $this->lines()[3] );
		$this->assertStringEndsWith( "_prod_before-restore.sql.part'", $this->lines()[3] );
		$this->assertSame( [ '@prod Back up the @prod database' ], $this->reporter->steps() );
	}

	public function test_older_backups_stay_when_the_restore_fails(): void {
		$older = "{$this->backups_directory}/2026-11-01_09-00-00_prod_before-restore.sql.gz";
		file_put_contents( $older, 'x' );
		$this->executor->fail( '@prod', 'db import' );

		try {
			$this->assert_failure( fn() => $this->restore( $this->remote(), new Dump( self::COMPRESSED, true ), keep: 1 ) );
		} finally {
			unlink( $older );
		}

		$this->assertSame( [], array_values( array_filter( $this->executor->lines(), fn( string $line ): bool => str_contains( $line, $older ) ) ) );
	}

	public function test_a_dry_run_only_runs_reads(): void {
		$executor = new DryRunExecutor( $this->executor );

		$this->restore( $this->remote( $executor ), new Dump( self::COMPRESSED, true ), $executor );
		$this->restore( $this->local( $executor ), new Dump( self::COMPRESSED, true ), $executor );

		$this->assertSame( [ "@local gzip -t '" . self::COMPRESSED . "'", '@prod wp db query "SELECT 1"', "@local gzip -t '" . self::COMPRESSED . "'", '@local wp db query "SELECT 1"' ], $this->lines() );
		foreach ( $this->executor->commands() as $command ) {
			$this->assertSame( Effect::Read, $command->effect, "{$command->stage} {$command->line}" );
		}
	}

	private function restore( Installation $installation, Dump $dump, ?Executor $executor = null, ?int $keep = null ): void {
		$local = $this->local( $executor );
		( new DatabaseRestore( $this->reporter, $local, new BackupStore( $local, $this->backups_directory, $keep ) ) )->run( $installation, $dump );
	}

	private function local( ?Executor $executor = null ): Installation {
		return new Installation( new Stage( '@local', $this->local_path, new LocalConnection(), current: true ), $executor ?? $this->executor );
	}

	private function remote( ?Executor $executor = null ): Installation {
		return new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ) ), $executor ?? $this->executor );
	}

	private function ssh( string $command ): string {
		return "ssh -T -q 'deploy@example.com' " . escapeshellarg( $command );
	}

	/**
	 * The recorded commands, backup dates and random dump names masked
	 *
	 * @return list<string>
	 */
	private function lines(): array {
		return self::mask( $this->executor->lines() );
	}

	/**
	 * @return list<string>
	 */
	private function events(): array {
		return self::mask( $this->reporter->events() );
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private static function mask( array $lines ): array {
		return array_map(
			fn( string $line ): string => (string) preg_replace(
				[ '/(?<=backups-[0-9a-f]{8}\/)\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}/', '/dump-[0-9a-f]{7}/' ],
				[ '<DATE>', 'dump-<HASH>' ],
				$line
			),
			$lines
		);
	}

	private function assert_failure( callable $restore ): void {
		try {
			$restore();
		} catch ( ProcessFailedException ) {
			return;
		}

		$this->fail( 'The failure must be rethrown.' );
	}
}
