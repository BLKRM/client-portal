<?php
/**
 * PDF writer and project report helpers.
 *
 * @package BLKRM\Portal
 */

use BLKRM\Portal\Pdf\Document;
use BLKRM\Portal\Pdf\Font;
use BLKRM\Portal\Pdf\ProjectReport;
use PHPUnit\Framework\TestCase;

final class PdfTest extends TestCase {

	public function test_font_metrics_and_kerning() {
		$f = Font::get( 'regular' );
		$this->assertGreaterThan( 0, $f->width( 'Hello', 10 ) );
		// Kerning pulls "AV" tighter than "A" + "V".
		$this->assertLessThan( $f->width( 'A', 10 ) + $f->width( 'V', 10 ), $f->width( 'AV', 10 ) );
		// Tracking adds between characters (not after the last).
		$this->assertEqualsWithDelta( $f->width( 'abc', 10 ) + 2, $f->width( 'abc', 10, 1 ), 0.01 );
	}

	public function test_wrap_respects_width_and_breaks() {
		$doc   = new Document( 'Test' );
		$lines = $doc->wrap( array( array( 'one two three four five six seven eight nine ten', 'regular' ) ), 60, 10 );
		$this->assertGreaterThan( 1, count( $lines ) );
		foreach ( $lines as $line ) {
			$this->assertLessThanOrEqual( 60.5, $doc->width( $line[0][0], 'regular', 10 ) );
		}
		$this->assertCount( 2, $doc->wrap( array( array( "a\nb", 'regular' ) ), 500, 10 ) );
		// A word too long for the line is broken by characters.
		$long = $doc->wrap( array( array( str_repeat( 'w', 80 ), 'regular' ) ), 50, 10 );
		$this->assertGreaterThan( 3, count( $long ) );
	}

	public function test_output_is_a_pdf_with_embedded_fonts() {
		$doc = new Document( 'Test – café' );
		$doc->add_page( '#2D2C33' );
		$doc->text( 54, 100, 'Hello “world”', 'bold', 12, '#FFFFFF' );
		$pdf = $doc->output();
		$this->assertStringStartsWith( '%PDF-1.', $pdf );
		$this->assertStringContainsString( '/FontFile2', $pdf );
		$this->assertStringContainsString( '/ToUnicode', $pdf );
		$this->assertStringEndsWith( "%%EOF\n", $pdf );
		$this->assertSame( 1, preg_match_all( '#/Type /Page\b#', $pdf ) );
	}

	public function test_blocks_from_html_and_plain_text() {
		$b = ProjectReport::blocks( '<p>One <strong>bold</strong> idea.</p><p>Two</p><h3>Deliverables</h3><ul><li>Folder</li><li>Inserts &amp; card</li></ul>' );
		$this->assertSame( array( 'p', 'p', 'h', 'li', 'li' ), array_column( $b, 0 ) );
		$this->assertSame( array( array( 'One ', 'regular' ), array( 'bold', 'bold' ), array( ' idea.', 'regular' ) ), $b[0][1] );
		$this->assertSame( 'Inserts & card', $b[4][1][0][0] );

		$plain = ProjectReport::blocks( "Intro line\nsecond line\n\n- first\n* second\n\nOutro" );
		$this->assertSame( array( 'p', 'li', 'li', 'p' ), array_column( $plain, 0 ) );
		$this->assertSame( "Intro line\nsecond line", $plain[0][1][0][0] );
		$this->assertSame( 'first', $plain[1][1][0][0] );
		$this->assertSame( array(), ProjectReport::blocks( '  <p> </p> ' ) );
	}

	public function test_intro_cuts_at_a_word() {
		$blocks = ProjectReport::blocks( 'A calm, local and premium welcome kit for new patients.' );
		$this->assertSame( 'A calm, local and premium…', ProjectReport::intro( $blocks, 30 ) );
		$this->assertSame( '', ProjectReport::intro( array(), 30 ) );
	}

	public function test_items_sort_dated_first_and_filename() {
		$items = ProjectReport::sort_items(
			array(
				array( 'date' => null, 'title' => 'c' ),
				array( 'date' => '2026-12-04', 'title' => 'b' ),
				array( 'date' => '2026-11-02', 'title' => 'a' ),
			)
		);
		$this->assertSame( array( 'a', 'b', 'c' ), array_column( $items, 'title' ) );
		$this->assertSame( 'BLKRM_Mural-Lobby-Wall_Timeline_2026-12-08.pdf', ProjectReport::filename( 'Mural: Lobby Wall', 'timeline', '2026-12-08' ) );
		$this->assertSame( 'BLKRM_Project_Scope-Brief_2026-12-08.pdf', ProjectReport::filename( '***', 'scope', '2026-12-08' ) );
	}
}
