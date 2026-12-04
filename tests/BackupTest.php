<?php

namespace n5s\WpCliMove\Tests;

use DateTimeImmutable;
use DateTimeZone;
use n5s\WpCliMove\Database\Backup;
use n5s\WpCliMove\Database\BackupReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A backup read back from the name of its file.
 */
final class BackupTest extends TestCase {

	/**
	 * @return iterable<string, array{string, string, BackupReason|null, string|null, bool}>
	 */
	public static function name_provider(): iterable {
		yield 'before a pull' => [ '2026-12-03_11-41-48_local_before-pull-from-prod.sql.gz', '@local', BackupReason::Pull, '@prod', true ];
		yield 'before a push, uncompressed' => [ '2026-12-03_11-41-48_prod_before-push.sql', '@prod', BackupReason::Push, null, false ];
		yield 'before a restore' => [ '2026-12-03_11-41-48_prod_before-restore.sql.gz', '@prod', BackupReason::Restore, null, true ];
		yield 'slugs holding - _ and .' => [ '2026-12-03_11-41-48_my_pre-prod.v2_before-pull-from-live_eu-1.example.sql.gz', '@my_pre-prod.v2', BackupReason::Pull, '@live_eu-1.example', true ];
		yield 'a source slug ending like an extension' => [ '2026-12-03_11-41-48_local_before-pull-from-prod.sql.sql', '@local', BackupReason::Pull, '@prod.sql', false ];
		yield '0.x' => [ 'prod-backup_2026-12-03_11-41-48.sql.gz', '@prod', null, null, true ];
		yield '0.x, uncompressed' => [ 'local-backup_2026-12-03_11-41-48.sql', '@local', null, null, false ];
		yield '0.x, slug holding - _ and .' => [ 'my_pre-prod.v2-backup_2026-12-03_11-41-48.sql.gz', '@my_pre-prod.v2', null, null, true ];
	}

	/**
	 * @dataProvider name_provider
	 */
	#[DataProvider( 'name_provider' )]
	public function test_a_backup_is_read_back_from_its_name( string $file_name, string $stage, ?BackupReason $reason, ?string $source, bool $compressed ): void {
		$backup = Backup::from_path( "/srv/backups/{$file_name}" );

		$this->assertNotNull( $backup );
		$this->assertSame( $stage, $backup->stage );
		$this->assertSame( $reason, $backup->reason );
		$this->assertSame( $source, $backup->source );
		$this->assertSame( "/srv/backups/{$file_name}", $backup->dump->path );
		$this->assertSame( $compressed, $backup->dump->compressed );
		$this->assertSame( '2026-12-03 11:41:48 UTC', $backup->date->format( 'Y-m-d H:i:s T' ) );
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function other_name_provider(): iterable {
		yield 'any dump' => [ 'prod.sql.gz' ];
		yield 'no reason' => [ '2026-12-03_11-41-48_prod.sql.gz' ];
		yield 'an unknown reason' => [ '2026-12-03_11-41-48_prod_before-deploy.sql.gz' ];
		yield 'a pull without source' => [ '2026-12-03_11-41-48_local_before-pull.sql.gz' ];
		yield 'another extension' => [ '2026-12-03_11-41-48_prod_before-push.sql.zip' ];
		yield 'a gzip of something else' => [ '2026-12-03_11-41-48_prod_before-push.gz' ];
		yield 'a date that does not exist' => [ '2026-13-03_11-41-48_prod_before-push.sql.gz' ];
		yield 'a short date' => [ '2026-12-3_11-41-48_prod_before-push.sql.gz' ];
		yield 'an empty slug' => [ '2026-12-03_11-41-48__before-push.sql.gz' ];
		yield 'a slug holding a space' => [ '2026-12-03_11-41-48_my prod_before-push.sql.gz' ];
		yield 'a trailing newline' => [ "2026-12-03_11-41-48_prod_before-push.sql\n" ];
		yield '0.x, an empty slug' => [ '-backup_2026-12-03_11-41-48.sql.gz' ];
		yield '0.x, a date that does not exist' => [ 'prod-backup_2026-02-30_11-41-48.sql.gz' ];
		yield 'a .gitignore' => [ '.gitignore' ];
	}

	/**
	 * @dataProvider other_name_provider
	 */
	#[DataProvider( 'other_name_provider' )]
	public function test_other_names_are_not_backups( string $file_name ): void {
		$this->assertNull( Backup::from_path( "/srv/backups/{$file_name}" ) );
	}

	public function test_only_the_file_name_is_read(): void {
		$backup = Backup::from_path( '/srv/2026-12-03_11-41-48_prod_before-push/dump.sql' );

		$this->assertNull( $backup );
	}

	/**
	 * @return iterable<string, array{BackupReason, string|null, bool, string}>
	 */
	public static function file_name_provider(): iterable {
		yield 'before a pull' => [ BackupReason::Pull, 'prod', true, '2026-12-03_11-41-48_local_before-pull-from-prod.sql.gz' ];
		yield 'before a push' => [ BackupReason::Push, null, false, '2026-12-03_11-41-48_local_before-push.sql' ];
		yield 'before a restore' => [ BackupReason::Restore, null, true, '2026-12-03_11-41-48_local_before-restore.sql.gz' ];
	}

	/**
	 * @dataProvider file_name_provider
	 */
	#[DataProvider( 'file_name_provider' )]
	public function test_a_file_name_reads_back_as_written( BackupReason $reason, ?string $source_slug, bool $compressed, string $file_name ): void {
		$date = new DateTimeImmutable( '2026-12-03 11:41:48', new DateTimeZone( 'UTC' ) );

		$this->assertSame( $file_name, Backup::file_name( 'local', $reason, $date, $compressed, $source_slug ) );

		$backup = Backup::from_path( $file_name );
		$this->assertNotNull( $backup );
		$this->assertSame( $reason, $backup->reason );
		$this->assertEquals( $date, $backup->date );
	}
}
