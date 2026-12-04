<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Output\FilePath;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for FilePath.
 */
final class FilePathTest extends TestCase {

	/**
	 * A project directory, removed after each test.
	 */
	private string $project;

	protected function setUp(): void {
		$this->project = rtrim( sys_get_temp_dir(), '/' ) . '/wp-move-path-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->project . '/.wp-move/backups', 0777, true );
		mkdir( $this->project . '/web' );
		mkdir( $this->project . '-other' );
		touch( $this->project . '/.wp-move/backups/local.sql.gz' );
		touch( $this->project . '-other/local.sql.gz' );
	}

	protected function tearDown(): void {
		unlink( $this->project . '/.wp-move/backups/local.sql.gz' );
		unlink( $this->project . '-other/local.sql.gz' );
		rmdir( $this->project . '/.wp-move/backups' );
		rmdir( $this->project . '/.wp-move' );
		rmdir( $this->project . '/web' );
		rmdir( $this->project . '-other' );
		rmdir( $this->project );
	}

	public function test_a_file_inside_the_directory_is_shown_relative_to_it(): void {
		$this->assertSame( '.wp-move/backups/local.sql.gz', FilePath::relative_to( $this->project . '/.wp-move/backups/local.sql.gz', $this->project ) );
	}

	public function test_a_trailing_slash_of_the_directory_changes_nothing(): void {
		$this->assertSame( '.wp-move/backups/local.sql.gz', FilePath::relative_to( $this->project . '/.wp-move/backups/local.sql.gz', $this->project . '/' ) );
	}

	public function test_paths_are_resolved_before_they_are_compared(): void {
		// On macOS the temporary directory is itself behind a link.
		$this->assertSame( '.wp-move/backups/local.sql.gz', FilePath::relative_to( $this->project . '/web/../.wp-move/backups/local.sql.gz', (string) realpath( $this->project ) ) );
	}

	public function test_a_file_outside_the_directory_keeps_its_path(): void {
		$path = $this->project . '/.wp-move/backups/local.sql.gz';

		// Run from a subdirectory of the project.
		$this->assertSame( $path, FilePath::relative_to( $path, $this->project . '/web' ) );
	}

	public function test_a_directory_whose_name_starts_the_same_does_not_hold_the_file(): void {
		$path = $this->project . '-other/local.sql.gz';

		$this->assertSame( $path, FilePath::relative_to( $path, $this->project ) );
	}

	public function test_a_missing_file_or_directory_keeps_the_path(): void {
		$this->assertSame( $this->project . '/missing.sql.gz', FilePath::relative_to( $this->project . '/missing.sql.gz', $this->project ) );
		$this->assertSame( $this->project . '/.wp-move/backups/local.sql.gz', FilePath::relative_to( $this->project . '/.wp-move/backups/local.sql.gz', $this->project . '/missing' ) );
		$this->assertSame( $this->project . '/.wp-move/backups/local.sql.gz', FilePath::relative_to( $this->project . '/.wp-move/backups/local.sql.gz', '' ) );
	}
}
