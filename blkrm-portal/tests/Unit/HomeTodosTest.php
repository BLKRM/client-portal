<?php
/**
 * Phase 2: the Home calendar layout and the to-do visibility rules.
 *
 * @package BLKRM\Portal
 */

use BLKRM\Portal\Data\Calendar;
use BLKRM\Portal\Data\Todos;
use PHPUnit\Framework\TestCase;

final class HomeTodosTest extends TestCase {

	public function test_month_param_is_validated() {
		$this->assertSame( '2027-02', Calendar::month( '2027-02', '2026-12-05' ) );
		$this->assertSame( '2026-12', Calendar::month( '2027-13', '2026-12-05' ) );
		$this->assertSame( '2026-12', Calendar::month( '<script>', '2026-12-05' ) );
		$this->assertSame( '2026-12', Calendar::month( '', '2026-12-05' ) );
	}

	public function test_shift_crosses_years() {
		$this->assertSame( '2027-01', Calendar::shift( '2026-12', 1 ) );
		$this->assertSame( '2026-11', Calendar::shift( '2026-12', -1 ) );
		$this->assertSame( '2026-12', Calendar::shift( '2027-01', -1 ) );
	}

	public function test_grid_is_whole_monday_weeks() {
		$g = Calendar::grid( '2026-12', '2026-12-05' );
		$this->assertSame( '2026-11-30', $g['from'] );
		$this->assertSame( '2027-01-04', $g['until'] );
		$this->assertCount( 5, $g['weeks'] );
		$this->assertFalse( $g['weeks'][0][0]['in_month'] );
		$this->assertTrue( $g['weeks'][0][5]['today'] );
		$this->assertSame( 5, $g['weeks'][0][5]['day'] );
		// February 2027 starts on a Monday and fits four weeks exactly.
		$this->assertCount( 4, Calendar::grid( '2027-02', '2026-12-05' )['weeks'] );
		// August 2026 starts on a Saturday: six rows.
		$this->assertCount( 6, Calendar::grid( '2026-08', '2026-12-05' )['weeks'] );
	}

	public function test_by_day_filters_range_and_orders_kinds() {
		$items = array(
			array( 'date' => '2026-12-08', 'kind' => 'todo' ),
			array( 'date' => '2026-12-08', 'kind' => 'milestone' ),
			array( 'date' => '2026-12-08', 'kind' => 'approval' ),
			array( 'date' => '2027-03-01', 'kind' => 'milestone' ),
			array( 'date' => '', 'kind' => 'todo' ),
		);
		$days  = Calendar::by_day( $items, '2026-11-30', '2027-01-04' );
		$this->assertSame( array( '2026-12-08' ), array_keys( $days ) );
		$this->assertSame( array( 'approval', 'milestone', 'todo' ), array_column( $days['2026-12-08'], 'kind' ) );
	}

	public function test_project_colors_are_stable() {
		$this->assertSame( Calendar::color( 3 ), Calendar::color( 3 ) );
		$this->assertSame( Calendar::color( 1 ), Calendar::color( 1 + count( Calendar::COLORS ) ) );
	}

	public function test_visibility_rules() {
		$staff_hidden = array( 'for_client' => 0, 'visible_to_client' => 0 );
		$staff_shared = array( 'for_client' => 0, 'visible_to_client' => 1 );
		$client_task  = array( 'for_client' => 1, 'visible_to_client' => 0 );
		$this->assertFalse( Todos::client_visible( $staff_hidden ) );
		$this->assertTrue( Todos::client_visible( $staff_shared ) );
		$this->assertTrue( Todos::client_visible( $client_task ), 'assigned to a client: always visible' );
		$this->assertFalse( Todos::client_can_complete( $staff_shared ), 'shared BLKRM to-dos are read-only' );
		$this->assertTrue( Todos::client_can_complete( $client_task ) );
	}

	public function test_clean_validates_fields() {
		$this->assertInstanceOf( WP_Error::class, Todos::clean( array( 'title' => '  ' ), true ) );
		$this->assertInstanceOf( WP_Error::class, Todos::clean( array( 'title' => 'x', 'due_date' => '2026-02-30' ), true ) );
		$ok = Todos::clean( array( 'title' => ' Send <b>logo</b> ', 'due_date' => '', 'visible_to_client' => 'false' ), true );
		$this->assertSame( array( 'title' => 'Send logo', 'due_date' => null, 'visible_to_client' => 0 ), $ok );
		$this->assertSame( array(), Todos::clean( array(), false ), 'updates touch only the fields given' );
	}
}
