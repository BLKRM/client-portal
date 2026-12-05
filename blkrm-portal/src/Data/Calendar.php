<?php
/**
 * Home calendar: a Monday-first month grid, and the dated items shown on
 * it (milestones, phase starts, approvals waiting, to-do due dates).
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Calendar layout and items.
 */
final class Calendar {

	/**
	 * Project colors: the approved mockup's muted set, which reads on both themes.
	 */
	const COLORS = array( '#A8742A', '#5B8FA0', '#C98A7E', '#7C9A82', '#8E8AA0', '#3E8A5B', '#B5893F', '#8C8B92' );

	/**
	 * Month to show: "YYYY-MM" from the query string, else today's month.
	 *
	 * @param string $input Raw value.
	 * @param string $today Y-m-d.
	 * @return string YYYY-MM.
	 */
	public static function month( $input, $today ) {
		$input = (string) $input;
		if ( preg_match( '/^(\d{4})-(\d{2})$/', $input, $m ) && (int) $m[2] >= 1 && (int) $m[2] <= 12 && (int) $m[1] >= 2000 && (int) $m[1] <= 2100 ) {
			return $input;
		}
		return substr( $today, 0, 7 );
	}

	/**
	 * Previous / next month.
	 *
	 * @param string $month YYYY-MM.
	 * @param int    $step  -1 or 1.
	 * @return string
	 */
	public static function shift( $month, $step ) {
		return gmdate( 'Y-m', strtotime( $month . '-01 00:00:00 UTC ' . ( $step < 0 ? '-1' : '+1' ) . ' month' ) );
	}

	/**
	 * Whole weeks (Monday first) covering a month.
	 *
	 * @param string $month YYYY-MM.
	 * @param string $today Y-m-d.
	 * @return array{from:string, until:string, weeks: array<int, array<int, array{date:string, day:int, in_month:bool, today:bool}>>}
	 */
	public static function grid( $month, $today ) {
		$first = $month . '-01';
		$last  = gmdate( 'Y-m-t', strtotime( $first . ' 00:00:00 UTC' ) );
		$from  = Timeline::monday( $first );
		$until = Timeline::add_days( Timeline::monday( $last ), 7 ); // Exclusive.
		$weeks = array();
		for ( $d = $from, $i = 0; $d < $until; $d = Timeline::add_days( $d, 1 ), $i++ ) {
			$weeks[ intdiv( $i, 7 ) ][] = array(
				'date'     => $d,
				'day'      => (int) substr( $d, 8, 2 ),
				'in_month' => substr( $d, 0, 7 ) === $month,
				'today'    => $d === $today,
			);
		}
		return array(
			'from'  => $from,
			'until' => $until,
			'weeks' => $weeks,
		);
	}

	/**
	 * Color for a project.
	 *
	 * @param int $project_id Project ID.
	 * @return string
	 */
	public static function color( $project_id ) {
		return self::COLORS[ abs( (int) $project_id ) % count( self::COLORS ) ];
	}

	/**
	 * Group items by date, keeping only those in [from, until). Each day is
	 * sorted: approvals, milestones, phases, to-dos.
	 *
	 * @param array[] $items Items with 'date' and 'kind'.
	 * @param string  $from  Y-m-d.
	 * @param string  $until Y-m-d (exclusive).
	 * @return array<string, array[]>
	 */
	public static function by_day( array $items, $from, $until ) {
		$order = array(
			'approval'  => 0,
			'milestone' => 1,
			'phase'     => 2,
			'todo'      => 3,
		);
		$out   = array();
		foreach ( $items as $it ) {
			if ( empty( $it['date'] ) || $it['date'] < $from || $it['date'] >= $until ) {
				continue;
			}
			$out[ $it['date'] ][] = $it;
		}
		foreach ( $out as &$list ) {
			usort(
				$list,
				static function ( $a, $b ) use ( $order ) {
					return ( $order[ $a['kind'] ] ?? 9 ) <=> ( $order[ $b['kind'] ] ?? 9 );
				}
			);
		}
		unset( $list );
		return $out;
	}

	/**
	 * Gather the dated items for some projects.
	 *
	 * @param object[] $projects   Projects (from Projects::list_for).
	 * @param bool     $client     Viewer is a client (only client-visible to-dos).
	 * @param string   $from       Y-m-d.
	 * @param string   $until      Y-m-d (exclusive).
	 * @return array[] kind, date, label, project_id, project, client, color, done.
	 */
	public static function items( array $projects, $client, $from, $until ) {
		$by_id = array();
		foreach ( $projects as $p ) {
			$by_id[ (int) $p->id ] = $p;
		}
		if ( ! $by_id ) {
			return array();
		}
		$ids    = array_keys( $by_id );
		$items  = array();
		$stages = Projects::stages();
		$kinds  = Approvals::gate_kinds();
		$add    = static function ( $kind, $date, $label, $pid, $done = false ) use ( &$items, $by_id ) {
			$p       = $by_id[ $pid ];
			$items[] = array(
				'kind'       => $kind,
				'date'       => (string) $date,
				'label'      => (string) $label,
				'project_id' => (int) $pid,
				'project'    => (string) $p->name,
				'client'     => (string) $p->org_name,
				'color'      => self::color( $pid ),
				'done'       => (bool) $done,
			);
		};

		foreach ( Milestones::for_projects( $ids ) as $pid => $list ) {
			foreach ( $list as $m ) {
				if ( $m->due_date ) {
					$add( 'milestone', $m->due_date, $m->name, (int) $pid, Milestones::DONE === $m->status );
				}
			}
		}

		global $wpdb;
		$in = implode( ',', $ids );
		$ph = \BLKRM\Portal\Install\Schema::table( 'phases' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT project_id, stage, start_date FROM {$ph} WHERE project_id IN ({$in}) AND start_date >= %s AND start_date < %s", $from, $until ) ); // phpcs:ignore
		foreach ( (array) $rows as $r ) {
			/* translators: %s: stage name */
			$add( 'phase', $r->start_date, sprintf( __( '%s begins', 'blkrm-portal' ), $stages[ $r->stage ] ?? $r->stage ), (int) $r->project_id );
		}

		// Approvals waiting on the client sit on the day they were sent.
		$ap   = \BLKRM\Portal\Install\Schema::table( 'approvals' );
		$rows = $wpdb->get_results( "SELECT a.project_id, a.kind, a.requested_at FROM {$ap} a JOIN (SELECT MAX(id) AS id FROM {$ap} WHERE project_id IN ({$in}) GROUP BY project_id, kind) l ON l.id = a.id WHERE a.status = '" . Approvals::IN_REVIEW . "'" ); // phpcs:ignore
		foreach ( (array) $rows as $r ) {
			$date = get_date_from_gmt( $r->requested_at, 'Y-m-d' );
			/* translators: %s: Scope of work / Creative brief */
			$add( 'approval', $date, sprintf( __( '%s: approval', 'blkrm-portal' ), $kinds[ $r->kind ] ?? $r->kind ), (int) $r->project_id );
		}

		foreach ( Todos::query( array( 'client' => $client, 'open_only' => true ) ) as $todo ) {
			if ( $todo->due_date && isset( $by_id[ (int) $todo->project_id ] ) ) {
				$add( 'todo', $todo->due_date, $todo->title, (int) $todo->project_id );
			}
		}
		return $items;
	}
}
