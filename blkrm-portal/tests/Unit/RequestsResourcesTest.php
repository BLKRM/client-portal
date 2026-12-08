<?php
/**
 * Phase 3: request status rules and form cleaning; resource embeds,
 * "new" badge and input checks.
 *
 * @package BLKRM\Portal
 */

use BLKRM\Portal\Data\Requests;
use BLKRM\Portal\Data\Resources;
use PHPUnit\Framework\TestCase;

final class RequestsResourcesTest extends TestCase {

	public function test_status_rules() {
		$this->assertTrue( Requests::editable( 'draft' ) );
		$this->assertTrue( Requests::editable( 'changes' ) );
		$this->assertFalse( Requests::editable( 'new' ) );
		$this->assertFalse( Requests::editable( 'accepted' ) );
		$this->assertSame( 'new', Requests::after_submit( 'draft' ) );
		$this->assertSame( 'reviewing', Requests::after_submit( 'changes' ) );
		$this->assertNull( Requests::after_submit( 'reviewing' ) );
		$this->assertNull( Requests::after_submit( 'declined' ) );
		foreach ( array( 'new', 'reviewing', 'changes' ) as $s ) {
			$this->assertTrue( Requests::open_for_staff( $s ), $s );
		}
		foreach ( array( 'draft', 'accepted', 'declined' ) as $s ) {
			$this->assertFalse( Requests::open_for_staff( $s ), $s );
		}
	}

	public function test_draft_accepts_partial_input() {
		$out = Requests::clean( array( 'title' => '  Signage  ' ), false );
		$this->assertSame( 'Signage', $out['title'] );
		$this->assertSame( '[]', $out['deliverables'] );
		$this->assertNull( $out['target_date'] );
	}

	public function test_complete_form_lists_what_is_missing() {
		$err = Requests::clean( array( 'title' => 'X', 'types' => array( 'print' ) ), true );
		$this->assertTrue( is_wp_error( $err ) );
		$this->assertSame( array( 'overview', 'goal', 'deliverables', 'target_date' ), $err->get_error_data()['missing'] );
	}

	public function test_complete_form_cleans_rows_and_types() {
		$out = Requests::clean(
			array(
				'title'        => 'Open house',
				'types'        => array( 'unsure', 'print', 'bogus' ),
				'overview'     => 'Signs',
				'goal'         => 'Visits',
				'deliverables' => array( array( 'item' => 'Decal', 'qty' => '2' ), array( 'item' => '', 'size' => '' ) ),
				'target_date'  => '2027-03-06',
				'key_dates'    => array( array( 'label' => 'Opening', 'date' => '2027-03-14' ), array( 'label' => '', 'date' => 'not a date' ) ),
				'budget'       => 'a lot',
			),
			true
		);
		$this->assertSame( 'print', $out['types'], '"Not sure yet" is dropped when a real type is picked' );
		$this->assertCount( 1, json_decode( $out['deliverables'], true ), 'empty rows are dropped' );
		$this->assertSame( array( array( 'label' => 'Opening', 'date' => '2027-03-14' ) ), json_decode( $out['key_dates'], true ) );
		$this->assertSame( '', $out['budget'], 'unknown budget falls back to "not sure"' );
	}

	public function test_budget_ranges() {
		$this->assertSame(
			array( 'Not sure yet', 'Under $500', '$500 – $2,500', '$2,500 – $5,000', '$5,000 – $10,000', '$10,000+' ),
			array_values( Requests::budgets() )
		);
		$this->assertSame( '$500 – $2,500', Requests::budget_label( '500-2500' ) );
		$this->assertSame( '$25,000+', Requests::budget_label( '25k+' ), 'older requests keep their label' );
		$this->assertSame( '', Requests::budget_label( 'nonsense' ) );
	}

	public function test_deliverables_text() {
		$text = Requests::deliverables_text( array( array( 'item' => 'Decal', 'size' => '48 × 72 in', 'material' => '', 'qty' => '2' ), array( 'item' => 'A-frame' ) ) );
		$this->assertSame( "Deliverables:\n- Decal (48 × 72 in, qty 2)\n- A-frame", $text );
		$this->assertSame( '', Requests::deliverables_text( array() ) );
	}

	public function test_embed_urls() {
		$this->assertSame( 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', Resources::embed_url( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) );
		$this->assertSame( 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', Resources::embed_url( 'https://youtu.be/dQw4w9WgXcQ?t=3' ) );
		$this->assertSame( 'https://www.youtube-nocookie.com/embed/abcdefghijk', Resources::embed_url( 'https://www.youtube.com/watch?feature=x&v=abcdefghijk' ) );
		$this->assertSame( 'https://player.vimeo.com/video/76979871', Resources::embed_url( 'https://vimeo.com/76979871' ) );
		$this->assertSame( '', Resources::embed_url( 'https://example.com/video.mp4' ) );
		$this->assertSame( '', Resources::embed_url( 'javascript:alert(1)//youtube.com/watch?v=abcdefghijk' ) );
	}

	public function test_new_badge_lasts_fourteen_days() {
		$now = strtotime( '2026-12-05 12:00:00 UTC' );
		$this->assertTrue( Resources::is_new( '2026-11-22 12:00:00', $now ) );
		$this->assertFalse( Resources::is_new( '2026-11-20 12:00:00', $now ) );
		$this->assertFalse( Resources::is_new( null, $now ) );
	}

	public function test_resource_input_checks() {
		$this->assertSame( 'blkrm_resource_title', Resources::clean( array( 'title' => ' ' ) )->get_error_code() );
		$this->assertSame( 'blkrm_resource_url', Resources::clean( array( 'title' => 'T', 'format' => 'link' ) )->get_error_code() );
		$this->assertSame( 'blkrm_resource_url', Resources::clean( array( 'title' => 'T', 'url' => 'javascript:alert(1)' ) )->get_error_code() );
		$ok = Resources::clean( array( 'title' => 'T', 'kind' => 'nope', 'format' => 'nope', 'published' => 'false' ) );
		$this->assertSame( 'guide', $ok['kind'] );
		$this->assertSame( 'file', $ok['format'] );
		$this->assertSame( 0, $ok['published'] );
		$this->assertSame( 1, Resources::clean( array( 'title' => 'T', 'published' => true ) )['published'] );
	}
}
