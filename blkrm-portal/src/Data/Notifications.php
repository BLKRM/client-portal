<?php
/**
 * In-portal notifications (the bell) and each person's email choices.
 * Rows are written by the Notifier; unread rows are emailed as a digest.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Notification repository.
 */
final class Notifications {

	const META_PREFS = 'blkrm_portal_email_prefs';
	const KEEP_DAYS  = 90;

	/**
	 * Categories people can switch email on or off for.
	 *
	 * @return array<string, array{label: string, hint: string}>
	 */
	public static function categories() {
		return array(
			'mentions'  => array(
				'label' => __( 'Mentions', 'blkrm-portal' ),
				'hint'  => __( 'Someone @mentions you in a message.', 'blkrm-portal' ),
			),
			'messages'  => array(
				'label' => __( 'Messages', 'blkrm-portal' ),
				'hint'  => __( 'New messages on your projects.', 'blkrm-portal' ),
			),
			'approvals' => array(
				'label' => __( 'Approvals and proofs', 'blkrm-portal' ),
				'hint'  => __( 'Something needs a decision, or a decision was made.', 'blkrm-portal' ),
			),
			'comments'  => array(
				'label' => __( 'Comments', 'blkrm-portal' ),
				'hint'  => __( 'New comments and replies on files you review.', 'blkrm-portal' ),
			),
			'todos'     => array(
				'label' => __( 'To-dos', 'blkrm-portal' ),
				'hint'  => __( 'A to-do is assigned to you.', 'blkrm-portal' ),
			),
			'files'     => array(
				'label' => __( 'Files', 'blkrm-portal' ),
				'hint'  => __( 'Files added to your projects.', 'blkrm-portal' ),
			),
			'requests'  => array(
				'label' => __( 'Project requests', 'blkrm-portal' ),
				'hint'  => __( 'Updates on project requests. These are emailed as they happen.', 'blkrm-portal' ),
			),
		);
	}

	/**
	 * A user's email choices (every category on unless switched off).
	 *
	 * @param int $user_id User.
	 * @return array<string, bool>
	 */
	public static function prefs( $user_id ) {
		$saved = get_user_meta( (int) $user_id, self::META_PREFS, true );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( array_keys( self::categories() ) as $key ) {
			$out[ $key ] = ! isset( $saved[ $key ] ) || (bool) $saved[ $key ];
		}
		return $out;
	}

	/**
	 * Save email choices. Unknown keys are ignored.
	 *
	 * @param int   $user_id User.
	 * @param array $prefs   category => bool.
	 * @return array<string, bool> The saved choices.
	 */
	public static function save_prefs( $user_id, array $prefs ) {
		$current = self::prefs( $user_id );
		foreach ( $current as $key => $on ) {
			if ( array_key_exists( $key, $prefs ) ) {
				$current[ $key ] = rest_sanitize_boolean( $prefs[ $key ] );
			}
		}
		update_user_meta( (int) $user_id, self::META_PREFS, $current );
		return $current;
	}

	/**
	 * Notify people.
	 *
	 * @param int[] $user_ids Recipients.
	 * @param array $data     actor_id, project_id, category, action, text, url, emailed (bool: already emailed elsewhere).
	 * @return int Rows written.
	 */
	public static function add( array $user_ids, array $data ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$n   = 0;
		foreach ( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) as $uid ) {
			$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Schema::table( 'notifications' ),
				array(
					'user_id'    => $uid,
					'actor_id'   => (int) ( $data['actor_id'] ?? 0 ),
					'project_id' => (int) ( $data['project_id'] ?? 0 ),
					'category'   => substr( sanitize_key( (string) ( $data['category'] ?? '' ) ), 0, 20 ),
					'action'     => substr( sanitize_key( (string) ( $data['action'] ?? '' ) ), 0, 60 ),
					'text'       => self::cut( (string) ( $data['text'] ?? '' ), 255 ),
					'url'        => substr( (string) ( $data['url'] ?? '' ), 0, 500 ),
					'created_at' => $now,
					'emailed_at' => empty( $data['emailed'] ) ? null : $now,
				)
			);
			$n += $ok ? 1 : 0;
		}
		return $n;
	}

	/**
	 * A user's newest notifications, with the actor's name.
	 *
	 * @param int $user_id   User.
	 * @param int $limit     Max rows.
	 * @param int $before_id Only rows older than this.
	 * @return object[]
	 */
	public static function for_user( $user_id, $limit = 20, $before_id = 0 ) {
		global $wpdb;
		$t     = Schema::table( 'notifications' );
		$p     = Schema::table( 'projects' );
		$older = $before_id ? $wpdb->prepare( ' AND n.id < %d', $before_id ) : '';
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT n.*, u.display_name AS actor_name, p.name AS project_name FROM {$t} n LEFT JOIN {$wpdb->users} u ON u.ID = n.actor_id LEFT JOIN {$p} p ON p.id = n.project_id WHERE n.user_id = %d{$older} ORDER BY n.id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				max( 1, min( 50, (int) $limit ) )
			)
		);
	}

	/**
	 * Unread count.
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	public static function unread_count( $user_id ) {
		global $wpdb;
		$t = Schema::table( 'notifications' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE user_id = %d AND read_at IS NULL", $user_id ) ); // phpcs:ignore
	}

	/**
	 * Mark one of a user's notifications read.
	 *
	 * @param int $user_id User.
	 * @param int $id      Notification.
	 * @return bool Whether it was theirs.
	 */
	public static function mark_read( $user_id, $id ) {
		global $wpdb;
		$t   = Schema::table( 'notifications' );
		$own = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE id = %d AND user_id = %d", $id, $user_id ) ); // phpcs:ignore
		if ( ! $own ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET read_at = %s WHERE id = %d AND read_at IS NULL", gmdate( 'Y-m-d H:i:s' ), $id ) ); // phpcs:ignore
		return true;
	}

	/**
	 * Mark all read, or all for one project, or all matching a URL (opening
	 * a page clears the notifications that point at it).
	 *
	 * @param int    $user_id    User.
	 * @param int    $project_id Only this project (0: all).
	 * @param string $url        Only this URL ('' : any).
	 * @return int Rows changed.
	 */
	public static function mark_all( $user_id, $project_id = 0, $url = '' ) {
		global $wpdb;
		$t     = Schema::table( 'notifications' );
		$where = $wpdb->prepare( 'user_id = %d AND read_at IS NULL', $user_id );
		if ( $project_id ) {
			$where .= $wpdb->prepare( ' AND project_id = %d', $project_id );
		}
		if ( '' !== $url ) {
			$where .= $wpdb->prepare( ' AND url = %s', $url );
		}
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET read_at = %s WHERE {$where}", gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore
	}

	/**
	 * Unread rows not yet emailed and at least $age seconds old.
	 *
	 * @param int $age Seconds.
	 * @return object[]
	 */
	public static function due_for_email( $age ) {
		global $wpdb;
		$t = Schema::table( 'notifications' );
		$p = Schema::table( 'projects' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT n.*, u.display_name AS actor_name, p.name AS project_name FROM {$t} n LEFT JOIN {$wpdb->users} u ON u.ID = n.actor_id LEFT JOIN {$p} p ON p.id = n.project_id WHERE n.emailed_at IS NULL AND n.read_at IS NULL AND n.created_at <= %s ORDER BY n.user_id ASC, n.id ASC LIMIT 500", gmdate( 'Y-m-d H:i:s', time() - (int) $age ) ) ); // phpcs:ignore
	}

	/**
	 * Mark rows emailed (or deliberately skipped).
	 *
	 * @param int[] $ids Rows.
	 */
	public static function mark_emailed( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return;
		}
		$t = Schema::table( 'notifications' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET emailed_at = %s WHERE id IN (" . implode( ',', $ids ) . ')', gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore
	}

	/**
	 * Delete old read notifications.
	 */
	public static function prune() {
		global $wpdb;
		$t = Schema::table( 'notifications' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore
	}

	/**
	 * A notification as JSON.
	 *
	 * @param object $n Row (with actor_name).
	 * @return array
	 */
	public static function out( $n ) {
		return array(
			'id'       => (int) $n->id,
			'category' => (string) $n->category,
			'actor'    => (string) $n->actor_name,
			'text'     => (string) $n->text,
			'project'  => (string) ( $n->project_name ?? '' ),
			'url'      => self::link( (string) $n->url ),
			'read'     => null !== $n->read_at,
			'ago'      => human_time_diff( (int) strtotime( $n->created_at . ' UTC' ) ),
		);
	}

	/**
	 * Full URL for a stored portal path ("review/12", "requests?open=3", "project/4#messages").
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function link( $path ) {
		if ( '' === $path ) {
			return '';
		}
		$cut = strcspn( $path, '?#' );
		return \BLKRM\Portal\Portal\Router::url( substr( $path, 0, $cut ) ) . substr( $path, $cut );
	}

	/**
	 * Cut text to a length on a character boundary, with an ellipsis.
	 *
	 * @param string $s   Text.
	 * @param int    $max Length.
	 * @return string
	 */
	public static function cut( $s, $max ) {
		$s = trim( preg_replace( '/\s+/u', ' ', $s ) );
		if ( mb_strlen( $s ) <= $max ) {
			return $s;
		}
		return rtrim( mb_substr( $s, 0, $max - 1 ) ) . '…';
	}
}
