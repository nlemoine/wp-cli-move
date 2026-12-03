<?php

namespace n5s\WpCliMove\Tests;

use DateTimeImmutable;
use DateTimeZone;
use n5s\WpCliMove\Database\BackupStore;
use n5s\WpCliMove\Stage\Installation;
use n5s\WpCliMove\Stage\LocalConnection;
use n5s\WpCliMove\Stage\SshConnection;
use n5s\WpCliMove\Stage\Stage;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for BackupStore.
 */
final class BackupStoreTest extends TestCase {

	private const EXPORT = "wp db export --add-drop-table --all-tablespaces --single-transaction --quick --lock-tables='false' -";

	private RecordingExecutor $executor;

	private Installation $local;

	private Installation $remote;

	protected function setUp(): void {
		$this->executor = new RecordingExecutor();
		$this->local    = new Installation( new Stage( '@local', '/srv/local', new LocalConnection(), current: true ), $this->executor );
		$this->remote   = new Installation( new Stage( '@prod', '/var/www/html', new SshConnection( 'example.com', 'deploy' ) ), $this->executor );
	}

	public function test_a_remote_database_is_backed_up_on_the_local_install(): void {
		$before = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$backup = ( new BackupStore( $this->local ) )->create( $this->remote, true );
		$after  = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		$file = "/srv/local/prod-backup_{$backup->date->format( 'Y-m-d_H-i-s' )}.sql.gz";
		$this->assertSame( [ '@prod ' . self::EXPORT . " | gzip -9 > '{$file}'" ], $this->executor->lines() );
		$this->assertSame( '@prod', $backup->stage );
		$this->assertSame( $file, $backup->dump->path );
		$this->assertTrue( $backup->dump->compressed );
		$this->assertSame( 'UTC', $backup->date->getTimezone()->getName() );
		$this->assertGreaterThanOrEqual( $before->getTimestamp(), $backup->date->getTimestamp() );
		$this->assertLessThanOrEqual( $after->getTimestamp(), $backup->date->getTimestamp() );
	}

	public function test_an_uncompressed_backup_of_the_local_database(): void {
		$backup = ( new BackupStore( $this->local ) )->create( $this->local, false );

		$this->assertMatchesRegularExpression( '#^/srv/local/local-backup_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.sql$#', $backup->dump->path );
		$this->assertSame( [ '@local ' . self::EXPORT . " > '{$backup->dump->path}'" ], $this->executor->lines() );
		$this->assertSame( '@local', $backup->stage );
		$this->assertFalse( $backup->dump->compressed );
	}
}
