<?php
/**
 * Projects board rules: the Scope + Brief gate, progress, phase-date checks
 * and the Timeline layout.
 *
 * @package BLKRM\Portal
 */

use BLKRM\Portal\Data\Phases;
use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Data\Timeline;
use PHPUnit\Framework\TestCase;

final class ProjectBoardTest extends TestCase {

	private function both( $scope, $brief ) {
		return array( 'scope' => $scope, 'brief' => $brief );
	}

	public function test_gate_blocks_leaving_scope_without_both_approvals() {
		$this->assertSame( array( 'scope', 'brief' ), Projects::gate_missing( 'scope', 'design', $this->both( 'draft', 'draft' ) ) );
		$this->assertSame( array( 'brief' ), Projects::gate_missing( 'scope', 'design', $this->both( 'approved', 'in_review' ) ) );
		$this->assertSame( array( 'scope' ), Projects::gate_missing( 'scope', 'delivered', $this->both( 'changes_requested', 'approved' ) ) );
	}

	public function test_gate_also_blocks_skipping_from_discovery() {
		$this->assertSame( array( 'scope', 'brief' ), Projects::gate_missing( 'discovery', 'proofing', $this->both( 'draft', 'draft' ) ) );
	}

	public function test_gate_allows_approved_moves_back_moves_and_later_stages() {
		$this->assertSame( array(), Projects::gate_missing( 'scope', 'design', $this->both( 'approved', 'approved' ) ) );
		$this->assertSame( array(), Projects::gate_missing( 'discovery', 'scope', $this->both( 'draft', 'draft' ) ) );
		$this->assertSame( array(), Projects::gate_missing( 'design', 'scope', $this->both( 'draft', 'draft' ) ) );
		// Already past the gate (e.g. a project added mid-flight): free to move on.
		$this->assertSame( array(), Projects::gate_missing( 'design', 'proofing', $this->both( 'draft', 'draft' ) ) );
	}

	public function test_progress() {
		$this->assertSame( 0, Projects::progress( 'discovery', 0, 0 ) );
		$this->assertSame( 40, Projects::progress( 'design', 0, 0 ) );
		$this->assertSame( 80, Projects::progress( 'production', 0, 0 ) );
		$this->assertSame( 67, Projects::progress( 'design', 2, 3 ) );
		$this->assertSame( 100, Projects::progress( 'delivered', 0, 4 ) );
		$this->assertSame( 100, Projects::progress( 'proofing', 9, 3 ) );
	}

	public function test_phase_dates_validated() {
		$ok = Phases::validate( array( 'design' => array( 'start' => '2026-12-01', 'end' => '2026-12-12' ), 'bogus' => array( 'start' => '2026-01-01' ) ) );
		$this->assertSame( array( 'design' => array( 'start' => '2026-12-01', 'end' => '2026-12-12' ) ), $ok );
		$bad = Phases::validate( array( 'design' => array( 'start' => '2026-12-12', 'end' => '2026-12-01' ) ) );
		$this->assertInstanceOf( WP_Error::class, $bad );
		$cleared = Phases::validate( array( 'proofing' => array( 'start' => 'not a date', 'end' => '' ) ) );
		$this->assertSame( array( 'proofing' => array( 'start' => null, 'end' => null ) ), $cleared );
	}

	public function test_timeline_layout() {
		$phases = array(
			'discovery' => array( 'start' => '2026-11-02', 'end' => '2026-11-06' ),
			'scope'     => array( 'start' => '2026-11-09', 'end' => '2026-11-20' ),
			'design'    => array( 'start' => null, 'end' => null ),
		);
		$ms     = array( (object) array( 'name' => 'Proof', 'due_date' => '2026-11-27', 'status' => 'upcoming' ) );
		$tl     = Timeline::build( $phases, $ms, null, null, '2026-11-16' );

		// Monday Nov 2 → Monday Nov 30: four whole weeks.
		$this->assertSame( '2026-11-02', $tl['from'] );
		$this->assertSame( '2026-11-30', $tl['until'] );
		$this->assertSame( 28, $tl['days'] );
		$this->assertEquals( 0, $tl['rows']['discovery']['left'] );
		$this->assertEquals( round( 100 * 5 / 28, 3 ), $tl['rows']['discovery']['width'] );
		$this->assertEquals( 25, $tl['rows']['scope']['left'] );
		$this->assertNull( $tl['rows']['design'] );
		$this->assertCount( 4, $tl['ticks'] );
		$this->assertSame( 'week', $tl['ticks'][0]['unit'] );
		$this->assertEqualsWithDelta( 100 * 25.5 / 28, $tl['marks'][0]['left'], 0.01 );
		$this->assertEqualsWithDelta( 100 * 14.5 / 28, $tl['today'], 0.01 );
	}

	public function test_timeline_long_projects_use_months_and_no_dates_is_null() {
		$tl = Timeline::build( array(), array(), '2026-01-14', '2026-09-30', '2027-01-01' );
		$this->assertSame( 'month', $tl['ticks'][0]['unit'] );
		$this->assertSame( '2026-02-01', $tl['ticks'][0]['date'] );
		$this->assertNull( $tl['today'] );
		$this->assertNull( Timeline::build( array( 'design' => array( 'start' => null, 'end' => null ) ), array(), null, null, '2026-01-01' ) );
	}

	public function test_monday() {
		$this->assertSame( '2026-11-30', Timeline::monday( '2026-12-05' ) ); // Saturday.
		$this->assertSame( '2026-11-30', Timeline::monday( '2026-11-30' ) );
		$this->assertSame( '2026-11-30', Timeline::monday( '2026-12-06' ) ); // Sunday.
	}
}
