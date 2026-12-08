<?php
/**
 * File helpers: folders, preview kinds, Content-Disposition.
 *
 * @package BLKRM\Portal
 */

use BLKRM\Portal\Data\Files;
use BLKRM\Portal\Files\DownloadService;
use PHPUnit\Framework\TestCase;

final class FilesTest extends TestCase {

	public function test_clean_folder() {
		$this->assertSame( 'Logos/Final', Files::clean_folder( ' Logos / Final// ' ) );
		$this->assertSame( 'etc/passwd', Files::clean_folder( '../etc/./passwd' ) );
		$this->assertSame( 'a/b', Files::clean_folder( 'a\\b' ) );
		$this->assertSame( 'a/b/c/d', Files::clean_folder( 'a/b/c/d/e/f' ), 'four levels at most' );
		$this->assertSame( 'xy', Files::clean_folder( 'x?y*' ) );
		$this->assertSame( '', Files::clean_folder( ' / ' ) );
	}

	public function test_folders_sorted_and_unique() {
		$rows = array_map( static function ( $f ) { return (object) array( 'folder' => $f ); }, array( 'Logos', '', 'brand/Fonts', 'Logos', 'Art 10', 'Art 2' ) );
		$this->assertSame( array( 'Art 2', 'Art 10', 'brand/Fonts', 'Logos' ), Files::folders( $rows ) );
	}

	public function test_preview_kind() {
		$this->assertSame( 'image', Files::preview_kind( 'image/png', 'logo.PNG' ) );
		$this->assertSame( 'pdf', Files::preview_kind( 'application/pdf', 'guide.pdf' ) );
		$this->assertSame( 'video', Files::preview_kind( 'video/mp4', 'reel.mp4' ) );
		$this->assertSame( 'audio', Files::preview_kind( 'audio/mpeg', 'vo.mp3' ) );
		$this->assertNull( Files::preview_kind( 'image/svg+xml', 'mark.svg' ), 'SVG can carry script' );
		$this->assertNull( Files::preview_kind( 'image/tiff', 'scan.tif' ) );
		$this->assertNull( Files::preview_kind( 'application/postscript', 'logo.ai' ) );
		$this->assertNull( Files::preview_kind( 'text/html', 'fake.png' ), 'type must match the extension' );
		$this->assertNull( Files::preview_kind( 'application/pdf', 'x.png' ) );
	}

	public function test_in_library() {
		$this->assertTrue( Files::in_library( (object) array( 'project_id' => 0, 'request_id' => 0, 'resource_id' => 0, 'org_id' => 3 ) ) );
		$this->assertFalse( Files::in_library( (object) array( 'project_id' => 2, 'request_id' => 0, 'resource_id' => 0, 'org_id' => 3 ) ) );
		$this->assertFalse( Files::in_library( (object) array( 'project_id' => 0, 'request_id' => 0, 'resource_id' => 5, 'org_id' => 0 ) ) );
	}

	public function test_disposition_inline() {
		$this->assertStringStartsWith( 'attachment; filename="a b.pdf"', DownloadService::disposition( 'a b.pdf' ) );
		$this->assertStringStartsWith( 'inline; filename="caf__.png"; filename*=UTF-8\'\'caf%C3%A9.png', DownloadService::disposition( 'café.png', true ) );
	}
}
