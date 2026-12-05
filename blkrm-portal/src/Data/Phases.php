<?php
/**
 * Planned dates for each stage of a project (the Timeline's phase bars).
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Phase dates repository.
 */
final class Phases {

	/**
	 * Dates for a project, keyed by stage (every stage present).
	 *
	 * @param int $project_id Project ID.
	 * @return array<string, array{start:?string,end:?string}>
	 */
	public static function for_project( $project_id ) {
		global $wpdb;
		$t   = Schema::table( 'phases' );
		$out = array();
		foreach ( array_keys( Projects::stages() ) as $stage ) {
			$out[ $stage ] = array(
				'start' => null,
				'end'   => null,
			);
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT stage, start_date, end_date FROM {$t} WHERE project_id = %d", $project_id ) ); // phpcs:ignore
		foreach ( (array) $rows as $row ) {
			if ( isset( $out[ $row->stage ] ) ) {
				$out[ $row->stage ] = array(
					'start' => $row->start_date,
					'end'   => $row->end_date,
				);
			}
		}
		return $out;
	}

	/**
	 * Check a set of dates: known stages, valid dates, start on or before end.
	 *
	 * @param array $input stage => {start, end}.
	 * @return array|\WP_Error Clean stage => {start, end}.
	 */
	public static function validate( array $input ) {
		$stages = Projects::stages();
		$clean  = array();
		foreach ( $input as $stage => $dates ) {
			if ( ! isset( $stages[ $stage ] ) || ! is_array( $dates ) ) {
				continue;
			}
			$start = Projects::date_or_null( $dates['start'] ?? '' );
			$end   = Projects::date_or_null( $dates['end'] ?? '' );
			if ( $start && $end && $end < $start ) {
				return new \WP_Error(
					'blkrm_phase_dates',
					/* translators: %s: stage name */
					sprintf( __( '%s ends before it starts.', 'blkrm-portal' ), $stages[ $stage ] ),
					array( 'status' => 400 )
				);
			}
			$clean[ $stage ] = array(
				'start' => $start,
				'end'   => $end,
			);
		}
		return $clean;
	}

	/**
	 * Save dates for the stages given (others untouched).
	 *
	 * @param int   $project_id Project ID.
	 * @param array $input      stage => {start, end}.
	 * @return true|\WP_Error
	 */
	public static function save( $project_id, array $input ) {
		$clean = self::validate( $input );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		foreach ( $clean as $stage => $dates ) {
			self::put( $project_id, $stage, $dates['start'], $dates['end'] );
		}
		return true;
	}

	/**
	 * Fill in dates when a project moves forward: the stage it leaves gets an
	 * end date (today) and the stage it enters a start date (today), only
	 * where none was planned.
	 *
	 * @param int    $project_id Project ID.
	 * @param string $from       Old stage.
	 * @param string $to         New stage.
	 * @param string $today      Y-m-d.
	 */
	public static function record_move( $project_id, $from, $to, $today ) {
		$keys = array_keys( Projects::stages() );
		if ( array_search( $to, $keys, true ) <= array_search( $from, $keys, true ) ) {
			return;
		}
		$current = self::for_project( $project_id );
		if ( empty( $current[ $from ]['end'] ) ) {
			$start = $current[ $from ]['start'];
			self::put( $project_id, $from, $start && $start > $today ? $today : $start, $today );
		}
		if ( empty( $current[ $to ]['start'] ) ) {
			$end = $current[ $to ]['end'];
			self::put( $project_id, $to, $today, $end && $end < $today ? null : $end );
		}
	}

	/**
	 * Insert or update one stage's dates.
	 *
	 * @param int         $project_id Project ID.
	 * @param string      $stage      Stage.
	 * @param string|null $start      Start.
	 * @param string|null $end        End.
	 */
	private static function put( $project_id, $stage, $start, $end ) {
		global $wpdb;
		$t      = Schema::table( 'phases' );
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE project_id = %d AND stage = %s", $project_id, $stage ) ); // phpcs:ignore
		$fields = array(
			'start_date' => $start,
			'end_date'   => $end,
		);
		if ( $exists ) {
			$wpdb->update( $t, $fields, array( 'id' => (int) $exists ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$wpdb->insert( $t, array_merge( $fields, array( 'project_id' => (int) $project_id, 'stage' => $stage ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}
