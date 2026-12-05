<?php
/**
 * Lays out a project's Timeline (Gantt): one bar per stage, milestone
 * diamonds, a "today" line and date ticks. Everything is a percentage of the
 * visible range, so the template only positions blocks.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Timeline layout.
 */
final class Timeline {

	/**
	 * Build the layout.
	 *
	 * @param array       $phases     stage => {start, end} (Y-m-d or null).
	 * @param object[]    $milestones Objects with name, due_date, status.
	 * @param string|null $start      Project start date.
	 * @param string|null $due        Project due date.
	 * @param string      $today      Y-m-d.
	 * @return array|null Null when there are no dates at all.
	 */
	public static function build( array $phases, array $milestones, $start, $due, $today ) {
		$dates = array();
		foreach ( $phases as $p ) {
			foreach ( array( 'start', 'end' ) as $k ) {
				if ( ! empty( $p[ $k ] ) ) {
					$dates[] = $p[ $k ];
				}
			}
		}
		foreach ( $milestones as $m ) {
			if ( ! empty( $m->due_date ) ) {
				$dates[] = $m->due_date;
			}
		}
		foreach ( array( $start, $due ) as $d ) {
			if ( $d ) {
				$dates[] = $d;
			}
		}
		if ( ! $dates ) {
			return null;
		}

		// Whole weeks, Monday to Sunday, around everything we know.
		$from  = self::monday( min( $dates ) );
		$until = self::add_days( self::monday( max( $dates ) ), 7 );
		$days  = max( 7, self::diff( $from, $until ) );

		$pct = static function ( $date ) use ( $from, $days ) {
			return round( 100 * self::diff( $from, $date ) / $days, 3 );
		};

		$rows = array();
		foreach ( $phases as $stage => $p ) {
			$s = $p['start'] ?? null;
			$e = $p['end'] ?? null;
			if ( ! $s && ! $e ) {
				$rows[ $stage ] = null;
				continue;
			}
			$s              = $s ? $s : $e;
			$e              = $e ? $e : $s;
			$left           = $pct( $s );
			$rows[ $stage ] = array(
				'left'  => $left,
				'width' => max( 0.8, round( $pct( self::add_days( $e, 1 ) ) - $left, 3 ) ),
				'start' => $s,
				'end'   => $e,
			);
		}

		$marks = array();
		foreach ( $milestones as $m ) {
			if ( empty( $m->due_date ) ) {
				continue;
			}
			$marks[] = array(
				'left' => round( $pct( $m->due_date ) + 50 / $days, 3 ), // Middle of the day.
				'name' => (string) $m->name,
				'date' => (string) $m->due_date,
				'done' => Milestones::DONE === $m->status,
			);
		}

		// Weekly ticks up to ~16 weeks, then monthly.
		$ticks = array();
		if ( $days <= 16 * 7 ) {
			for ( $d = $from; $d < $until; $d = self::add_days( $d, 7 ) ) {
				$ticks[] = array(
					'left' => $pct( $d ),
					'date' => $d,
					'unit' => 'week',
				);
			}
		} else {
			$d = substr( $from, 0, 8 ) . '01';
			if ( $d < $from ) {
				$d = gmdate( 'Y-m-d', strtotime( $d . ' +1 month' ) );
			}
			for ( ; $d < $until; $d = gmdate( 'Y-m-d', strtotime( $d . ' +1 month' ) ) ) {
				$ticks[] = array(
					'left' => $pct( $d ),
					'date' => $d,
					'unit' => 'month',
				);
			}
		}

		return array(
			'from'  => $from,
			'until' => $until,
			'days'  => $days,
			'rows'  => $rows,
			'marks' => $marks,
			'ticks' => $ticks,
			'today' => ( $today >= $from && $today < $until ) ? round( $pct( $today ) + 50 / $days, 3 ) : null,
		);
	}

	/**
	 * Monday on or before a date.
	 *
	 * @param string $date Y-m-d.
	 * @return string
	 */
	public static function monday( $date ) {
		$ts  = strtotime( $date . ' 00:00:00 UTC' );
		$dow = (int) gmdate( 'N', $ts ); // 1 = Monday.
		return gmdate( 'Y-m-d', $ts - ( $dow - 1 ) * 86400 );
	}

	/**
	 * Add days to a date.
	 *
	 * @param string $date Y-m-d.
	 * @param int    $n    Days.
	 * @return string
	 */
	public static function add_days( $date, $n ) {
		return gmdate( 'Y-m-d', strtotime( $date . ' 00:00:00 UTC' ) + $n * 86400 );
	}

	/**
	 * Whole days from $a to $b.
	 *
	 * @param string $a Y-m-d.
	 * @param string $b Y-m-d.
	 * @return int
	 */
	public static function diff( $a, $b ) {
		return (int) round( ( strtotime( $b . ' 00:00:00 UTC' ) - strtotime( $a . ' 00:00:00 UTC' ) ) / 86400 );
	}
}
