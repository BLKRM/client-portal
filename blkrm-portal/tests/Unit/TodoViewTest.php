<?php
/**
 * 0.8.3: to-do urgency, due windows, the daily snapshot, sorting, and
 * hiding host system accounts from the team list.
 *
 * @package BLKRM\Portal
 */

use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Data\Todos;
use PHPUnit\Framework\TestCase;

final class TodoViewTest extends TestCase {

	const TODAY = '2026-12-11';

	private function t( $due, $status = 'open', $assignee = '', $org = 'Org' ) {
		return (object) array(
			'due_date'      => $due,
			'status'        => $status,
			'assignee_id'   => $assignee ? crc32( $assignee ) : 0,
			'assignee_name' => $assignee,
			'org_name'      => $org,
		);
	}

	public function test_urgency_late_soon_and_later() {
		$this->assertSame( 'late', Todos::urgency( $this->t( '2026-12-10' ), self::TODAY ) );
		$this->assertSame( 'soon', Todos::urgency( $this->t( '2026-12-11' ), self::TODAY ) );
		$this->assertSame( 'soon', Todos::urgency( $this->t( '2026-12-12' ), self::TODAY ) );
		$this->assertSame( 'soon', Todos::urgency( $this->t( '2026-12-13' ), self::TODAY ) );
		$this->assertSame( '', Todos::urgency( $this->t( '2026-12-14' ), self::TODAY ) );
		$this->assertSame( '', Todos::urgency( $this->t( null ), self::TODAY ) );
		$this->assertSame( '', Todos::urgency( $this->t( '2026-12-01', 'done' ), self::TODAY ) );
		// Month boundary.
		$this->assertSame( 'soon', Todos::urgency( $this->t( '2027-01-01' ), '2026-12-31' ) );
	}

	public function test_due_windows() {
		$late  = $this->t( '2026-12-01' );
		$today = $this->t( '2026-12-11' );
		$tmrw  = $this->t( '2026-12-12' );
		$week  = $this->t( '2026-12-18' );
		$none  = $this->t( null );
		$done  = $this->t( '2026-12-11', 'done' );
		$this->assertTrue( Todos::in_window( $late, 'late', self::TODAY ) );
		$this->assertFalse( Todos::in_window( $today, 'late', self::TODAY ) );
		$this->assertTrue( Todos::in_window( $today, 'today', self::TODAY ) );
		$this->assertFalse( Todos::in_window( $done, 'today', self::TODAY ) );
		$this->assertTrue( Todos::in_window( $tmrw, 'soon', self::TODAY ) );
		$this->assertFalse( Todos::in_window( $today, 'soon', self::TODAY ) );
		$this->assertTrue( Todos::in_window( $week, 'week', self::TODAY ) );
		$this->assertFalse( Todos::in_window( $late, 'week', self::TODAY ) );
		$this->assertTrue( Todos::in_window( $none, 'none', self::TODAY ) );
		$this->assertFalse( Todos::in_window( $none, 'week', self::TODAY ) );
	}

	public function test_snapshot_counts_open_only() {
		$snap = Todos::snapshot(
			array(
				$this->t( '2026-12-01' ),
				$this->t( '2026-12-05' ),
				$this->t( '2026-12-11' ),
				$this->t( '2026-12-13' ),
				$this->t( '2026-12-20' ),
				$this->t( null ),
				$this->t( '2026-12-01', 'done' ),
			),
			self::TODAY
		);
		$this->assertSame( array( 'today' => 1, 'open' => 6, 'late' => 2, 'soon' => 1 ), $snap );
	}

	public function test_sort_by_assignee_keeps_due_order_and_unassigned_last() {
		$rows = array(
			$this->t( '2026-12-01', 'open', 'Riley' ),
			$this->t( '2026-12-02', 'open', '' ),
			$this->t( '2026-12-03', 'open', 'Alex' ),
			$this->t( '2026-12-04', 'open', 'Riley' ),
			$this->t( '2026-12-05', 'open', 'Alex' ),
		);
		$out = Todos::sort( $rows, 'assignee' );
		$this->assertSame(
			array( 'Alex|2026-12-03', 'Alex|2026-12-05', 'Riley|2026-12-01', 'Riley|2026-12-04', '|2026-12-02' ),
			array_map( static function ( $t ) { return $t->assignee_name . '|' . $t->due_date; }, $out )
		);
		$by_org = Todos::sort( array( $this->t( '2026-12-01', 'open', '', 'Zed' ), $this->t( '2026-12-02', 'open', '', 'Acme' ) ), 'client' );
		$this->assertSame( 'Acme', $by_org[0]->org_name );
	}

	public function test_host_system_accounts_are_hidden() {
		$this->assertTrue( Projects::is_system_user( (object) array( 'user_login' => 'manage-system-user-278f3dc4' ) ) );
		$this->assertFalse( Projects::is_system_user( (object) array( 'user_login' => 'jessica' ) ) );
		$this->assertFalse( Projects::is_system_user( (object) array( 'user_login' => 'ddixon2bd0807' ) ) );
	}
}
