<?php
/**
 * Append-only audit trail: uploads, downloads, deletions, membership and
 * permission changes.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Audit;

use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Audit log writer.
 */
final class AuditLog {

	/**
	 * Record an event.
	 *
	 * @param string $action  e.g. 'file_uploaded'.
	 * @param array  $context user_id, org_id, project_id, object_type, object_id, details (array).
	 */
	public static function record( $action, array $context = array() ) {
		global $wpdb;
		if ( \BLKRM\Portal\Auth\Preview::active() ) {
			return; // Staff previewing a client's view: don't log their looks as the client's.
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'audit_log' ),
			array(
				'user_id'     => (int) ( $context['user_id'] ?? get_current_user_id() ),
				'org_id'      => (int) ( $context['org_id'] ?? 0 ),
				'project_id'  => (int) ( $context['project_id'] ?? 0 ),
				'action'      => substr( sanitize_key( $action ), 0, 60 ),
				'object_type' => substr( sanitize_key( (string) ( $context['object_type'] ?? '' ) ), 0, 30 ),
				'object_id'   => (int) ( $context['object_id'] ?? 0 ),
				'ip'          => self::ip(),
				'details'     => wp_json_encode( $context['details'] ?? array() ),
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		/**
		 * A portal event happened (notifications listen here).
		 *
		 * @param string $action  Action.
		 * @param array  $context Context, as passed in.
		 */
		do_action( 'blkrm_portal_event', $action, $context );
	}

	/**
	 * Recent events.
	 *
	 * @param int $limit Max rows.
	 * @return object[]
	 */
	public static function recent( $limit = 50 ) {
		global $wpdb;
		$t = Schema::table( 'audit_log' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT a.*, u.display_name FROM {$t} a LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id ORDER BY a.id DESC LIMIT %d", $limit ) ); // phpcs:ignore
	}

	/**
	 * Events for one project (newest first), with the actor's name.
	 *
	 * @param int      $project_id Project ID.
	 * @param string[] $actions    Only these actions.
	 * @param int      $limit      Max rows.
	 * @return object[]
	 */
	public static function for_project( $project_id, array $actions, $limit = 40 ) {
		global $wpdb;
		if ( ! $actions ) {
			return array();
		}
		$t    = Schema::table( 'audit_log' );
		$in   = implode( ',', array_fill( 0, count( $actions ), '%s' ) );
		$args = array_merge( array( (int) $project_id ), array_values( $actions ), array( (int) $limit ) );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.id, a.user_id, a.action, a.details, a.created_at, u.display_name FROM {$t} a LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id WHERE a.project_id = %d AND a.action IN ({$in}) ORDER BY a.id DESC LIMIT %d", $args ) ); // phpcs:ignore
	}

	/**
	 * Recent project events across an org (or every org, for staff), with
	 * the actor's and the project's names. Newest first.
	 *
	 * @param int|null $org_id  Org ID, or null for all.
	 * @param string[] $actions Only these actions.
	 * @param int      $limit   Max rows.
	 * @return object[]
	 */
	public static function for_org( $org_id, array $actions, $limit = 20 ) {
		global $wpdb;
		if ( ! $actions ) {
			return array();
		}
		$t     = Schema::table( 'audit_log' );
		$p     = Schema::table( 'projects' );
		$in    = implode( ',', array_fill( 0, count( $actions ), '%s' ) );
		$where = "a.project_id > 0 AND a.action IN ({$in})";
		$args  = array_values( $actions );
		if ( null !== $org_id ) {
			$where .= ' AND a.org_id = %d';
			$args[] = (int) $org_id;
		}
		$args[] = (int) $limit;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.id, a.user_id, a.project_id, a.action, a.details, a.created_at, u.display_name, p.name AS project_name FROM {$t} a LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id JOIN {$p} p ON p.id = a.project_id WHERE {$where} ORDER BY a.id DESC LIMIT %d", $args ) ); // phpcs:ignore
	}

	/**
	 * Client IP (REMOTE_ADDR only; proxies' headers are spoofable).
	 *
	 * @return string
	 */
	private static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
