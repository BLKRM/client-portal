<?php
/**
 * Feedback helpers: pin positions, comment bodies, thread grouping and pin
 * numbering, and proof labels.
 *
 * @package BLKRM\Portal
 */

use BLKRM\Portal\Data\Approvals;
use BLKRM\Portal\Data\Comments;
use PHPUnit\Framework\TestCase;

final class FeedbackTest extends TestCase {

	public function test_clean_point() {
		$this->assertSame( array( 12.346, 50.0 ), Comments::clean_point( '12.3456', 50 ) );
		$this->assertSame( array( 0.0, 100.0 ), Comments::clean_point( -4, 140 ), 'clamped to the page' );
		$this->assertSame( array( null, null ), Comments::clean_point( 10, null ), 'both or neither' );
		$this->assertSame( array( null, null ), Comments::clean_point( '', '' ) );
		$this->assertSame( array( null, null ), Comments::clean_point( 'abc', 3 ) );
	}

	public function test_clean_body() {
		$this->assertSame( 'Bigger logo', Comments::clean_body( "  Bigger logo \n" ) );
		$this->assertSame( Comments::MAX_BODY, strlen( Comments::clean_body( str_repeat( 'a', 5000 ) ) ) );
	}

	private function row( $id, $parent = 0, $pinned = true, $deleted = false ) {
		return (object) array(
			'id'         => $id,
			'parent_id'  => $parent,
			'x'          => $pinned ? '10.000' : null,
			'y'          => $pinned ? '20.000' : null,
			'deleted_at' => $deleted ? '2026-12-08 10:00:00' : null,
		);
	}

	public function test_threads_number_pins_in_order() {
		$threads = Comments::threads(
			array(
				$this->row( 1 ),
				$this->row( 2, 0, false ),   // General comment: no pin number.
				$this->row( 3, 1 ),          // Reply to 1.
				$this->row( 4 ),
				$this->row( 5, 0, true, true ), // Deleted, no replies: gone.
				$this->row( 6 ),
			)
		);
		$this->assertSame( array( 1, 2, 4, 6 ), array_map( static function ( $t ) { return (int) $t['comment']->id; }, $threads ) );
		$this->assertSame( array( 1, 0, 2, 3 ), array_column( $threads, 'pin' ) );
		$this->assertCount( 1, $threads[0]['replies'] );
	}

	public function test_deleted_thread_with_replies_stays_as_placeholder() {
		$threads = Comments::threads(
			array(
				$this->row( 1, 0, true, true ),
				$this->row( 2, 1 ),
				$this->row( 3, 1, false, true ), // Deleted reply drops out.
				$this->row( 4 ),
			)
		);
		$this->assertCount( 2, $threads );
		$this->assertSame( 0, $threads[0]['pin'], 'a deleted thread has no pin' );
		$this->assertCount( 1, $threads[0]['replies'] );
		$this->assertSame( 1, $threads[1]['pin'] );
	}

	public function test_can_resolve_and_delete() {
		$c = (object) array( 'user_id' => 7 );
		$this->assertTrue( Comments::can_resolve( $c, 7, false ) );
		$this->assertFalse( Comments::can_resolve( $c, 8, false ) );
		$this->assertTrue( Comments::can_resolve( $c, 8, true ) );
		$this->assertFalse( Comments::can_delete( $c, 8, false ) );
		$this->assertTrue( Comments::can_delete( $c, 8, true ) );
	}

	public function test_proof_label_and_path() {
		$proof = (object) array(
			'kind'       => Approvals::PROOF,
			'round'      => 2,
			'snapshot'   => 'old-name.pdf',
			'file_name'  => 'logo.pdf',
			'file_id'    => 41,
			'project_id' => 3,
		);
		$this->assertSame( 'Proof R2 · logo.pdf', Approvals::label( $proof ) );
		$this->assertSame( 'review/41', Approvals::path( $proof ) );
		unset( $proof->file_name );
		$this->assertSame( 'Proof R2 · old-name.pdf', Approvals::label( $proof ) );

		$scope = (object) array( 'kind' => 'scope', 'project_id' => 3 );
		$this->assertSame( 'Scope of work', Approvals::label( $scope ) );
		$this->assertSame( 'project/3', Approvals::path( $scope ) );
	}
}
