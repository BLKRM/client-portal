<?php
/**
 * Project milestones (Timeline diamonds, board "Next:", and later the Home
 * calendar).
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Milestone repository.
 */
final class Milestones {

	const UPCOMING = 'upcoming';
	const DONE     = 'done';

	/**
	 * Get one milestone.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = Schema::table( 'milestones' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore
	}

	/**
	 * Milestones of one project, by date (undated last).
	 *
	 * @param int $project_id Project ID.
	 * @return object[]
	 */
	public static function for_project( $project_id ) {
		$all = self::for_projects( array( (int) $project_id ) );
		return $all[ (int) $project_id ] ?? array();
	}

	/**
	 * Milestones of several projects, grouped by project ID.
	 *
	 * @param int[] $ids Project IDs.
	 * @return array<int, object[]>
	 */
	public static function for_projects( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$t    = Schema::table( 'milestones' );
		$rows = $wpdb->get_results( "SELECT * FROM {$t} WHERE project_id IN (" . implode( ',', $ids ) . ') ORDER BY due_date IS NULL, due_date ASC, sort_order ASC, id ASC' ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->project_id ][] = $row;
		}
		return $out;
	}

	/**
	 * The next milestone that is not done (earliest date first).
	 *
	 * @param object[] $milestones Milestones, sorted as for_project() returns them.
	 * @return object|null
	 */
	public static function next( array $milestones ) {
		foreach ( $milestones as $m ) {
			if ( self::DONE !== $m->status ) {
				return $m;
			}
		}
		return null;
	}

	/**
	 * Create a milestone.
	 *
	 * @param int   $project_id Project ID.
	 * @param array $data       name, due_date.
	 * @return int|\WP_Error
	 */
	public static function create( $project_id, array $data ) {
		global $wpdb;
		$fields = self::clean( $data, true );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$fields['project_id'] = (int) $project_id;
		$fields['kind']       = 'milestone';
		$fields['status']     = self::UPCOMING;
		$ok                   = $wpdb->insert( Schema::table( 'milestones' ), $fields ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $ok ? (int) $wpdb->insert_id : new \WP_Error( 'blkrm_db', __( 'Could not save the milestone.', 'blkrm-portal' ) );
	}

	/**
	 * Update a milestone (only the fields given).
	 *
	 * @param int   $id   ID.
	 * @param array $data name, due_date, status.
	 * @return true|\WP_Error
	 */
	public static function update( $id, array $data ) {
		global $wpdb;
		$fields = self::clean( $data, false );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( array_key_exists( 'status', $data ) ) {
			$fields['status'] = self::DONE === $data['status'] ? self::DONE : self::UPCOMING;
		}
		if ( $fields ) {
			$wpdb->update( Schema::table( 'milestones' ), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return true;
	}

	/**
	 * Delete a milestone.
	 *
	 * @param int $id ID.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( Schema::table( 'milestones' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Validate name / due date.
	 *
	 * @param array $data     Input.
	 * @param bool  $creating Whether a name is required.
	 * @return array|\WP_Error
	 */
	private static function clean( array $data, $creating ) {
		$fields = array();
		if ( $creating || array_key_exists( 'name', $data ) ) {
			$name = trim( sanitize_text_field( (string) ( $data['name'] ?? '' ) ) );
			if ( '' === $name ) {
				return new \WP_Error( 'blkrm_milestone_name', __( 'Give the milestone a name.', 'blkrm-portal' ), array( 'status' => 400 ) );
			}
			$fields['name'] = mb_substr( $name, 0, 255 );
		}
		if ( $creating || array_key_exists( 'due_date', $data ) ) {
			$fields['due_date'] = Projects::date_or_null( $data['due_date'] ?? '' );
		}
		return $fields;
	}
}
