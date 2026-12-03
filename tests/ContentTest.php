<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Sync\Content;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Content.
 */
final class ContentTest extends TestCase {

	public function test_the_defaults_are_the_contents_of_0_x(): void {
		$this->assertSame( [ Content::Database, Content::Uploads ], Content::defaults() );
	}

	public function test_every_content_but_the_database_is_a_directory(): void {
		foreach ( Content::cases() as $content ) {
			$this->assertSame( Content::Database === $content, null === $content->path_expression(), $content->name );
		}
	}

	public function test_the_uploads_path_is_read_as_in_0_x(): void {
		$this->assertSame( "wp_get_upload_dir()['basedir'] ?? ''", Content::Uploads->path_expression() );
	}

	public function test_labels_are_the_words_of_the_sentences(): void {
		$this->assertSame(
			[ 'database', 'uploads', 'themes', 'plugins', 'mu-plugins', 'languages' ],
			array_map( fn( Content $content ): string => $content->label(), Content::cases() )
		);
	}
}
