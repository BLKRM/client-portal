<?php
/**
 * To-dos. Each belongs to a project (and through it to an org). Assignees
 * are BLKRM staff or members of the project's client team.
 *
 * Visibility: a client sees a to-do when it is assigned to someone on the
 * client's team (always), or when staff switched on "Visible to client".
 * Staff to-dos are hidden by default so internal work never leaks.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * To-do repository and rules.
 */
final class Todos {

	const OPEN = 'open';
	const DONE = 'done';

	/** Open to-dos due within this many days (incl. today) show as "due soon". */
	const SOON_DAYS = 2;

	/**
	 * Whether a client can see a to-do (pure rule).
	 *
	 * @param object|array $todo Row with for_client and visible_to_client.
	 * @return bool
	 */
	public static function client_visible( $todo ) {
		$todo = (object) $todo;
		return ! empty( $todo->for_client ) || ! empty( $todo->visible_to_client );
	}

	/**
	 * Whether a client may tick a to-do: only their team's own to-dos.
	 * BLKRM's shared to-dos are read-only for clients.
	 *
	 * @param object|array $todo Row.
	 * @return bool
	 */
	public static function client_can_complete( $todo ) {
		$todo = (object) $todo;
		return ! empty( $todo->for_client );
	}

	/**
	 * Whether a user may see a to-do.
	 *
	 * @param int    $user_id User ID.
	 * @param object $todo    Row.
	 * @return bool
	 */
	public static function can_view( $user_id, $todo ) {
		if ( ! $todo || ! Access::can_view_project( $user_id, (int) $todo->project_id ) ) {
			return false;
		}
		return Access::is_staff( $user_id ) || self::client_visible( $todo );
	}

	/**
	 * Whether a user may mark a to-do done / not done.
	 *
	 * @param int    $user_id User ID.
	 * @param object $todo    Row.
	 * @return bool
	 */
	public static function can_complete( $user_id, $todo ) {
		if ( ! self::can_view( $user_id, $todo ) ) {
			return false;
		}
		return Access::is_staff( $user_id ) || self::client_can_complete( $todo );
	}

	/**
	 * One to-do.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = Schema::table( 'todos' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore
	}

	/**
	 * To-dos with project, client and assignee names.
	 *
	 * @param array $args {
	 *     @type int|null $org_id      Only this org (null: all, staff).
	 *     @type int      $project_id  Only this project.
	 *     @type bool     $client      Only what a client may see.
	 *     @type int      $assignee_id Only this assignee.
	 *     @type bool     $open_only   Only open to-dos.
	 *     @type int      $done_days   Keep done to-dos completed in the last N days (0: all).
	 * }
	 * @return object[] Open first (by due date, undated last), then done (newest first).
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$t     = Schema::table( 'todos' );
		$p     = Schema::table( 'projects' );
		$o     = Schema::table( 'orgs' );
		$where = array( '1=1' );
		$vals  = array();
		if ( isset( $args['org_id'] ) && null !== $args['org_id'] ) {
			$where[] = 't.org_id = %d';
			$vals[]  = (int) $args['org_id'];
		}
		if ( ! empty( $args['project_id'] ) ) {
			$where[] = 't.project_id = %d';
			$vals[]  = (int) $args['project_id'];
		}
		if ( ! empty( $args['assignee_id'] ) ) {
			$where[] = 't.assignee_id = %d';
			$vals[]  = (int) $args['assignee_id'];
		}
		if ( ! empty( $args['client'] ) ) {
			$where[] = '(t.for_client = 1 OR t.visible_to_client = 1)';
		}
		if ( ! empty( $args['open_only'] ) ) {
			$where[] = "t.status = '" . self::OPEN . "'";
		} elseif ( ! empty( $args['done_days'] ) ) {
			$where[] = "(t.status = '" . self::OPEN . "' OR t.completed_at >= %s)";
			$vals[]  = gmdate( 'Y-m-d H:i:s', time() - (int) $args['done_days'] * DAY_IN_SECONDS );
		}
		$sql = "SELECT t.*, p.name AS project_name, p.stage AS project_stage, o.name AS org_name, u.display_name AS assignee_name
			FROM {$t} t JOIN {$p} p ON p.id = t.project_id JOIN {$o} o ON o.id = t.org_id
			LEFT JOIN {$wpdb->users} u ON u.ID = t.assignee_id
			WHERE " . implode( ' AND ', $where ) . "
			ORDER BY t.status = '" . self::DONE . "' ASC, t.due_date IS NULL, t.due_date ASC, t.completed_at DESC, t.id ASC";
		if ( $vals ) {
			$sql = $wpdb->prepare( $sql, $vals ); // phpcs:ignore
		}
		return (array) $wpdb->get_results( $sql ); // phpcs:ignore
	}

	/**
	 * Days until a to-do is due (negative = late), or null with no date.
	 *
	 * @param object $todo  To-do row.
	 * @param string $today Y-m-d, defaults to the site's today.
	 * @return int|null
	 */
	public static function days_left( $todo, $today = '' ) {
		if ( empty( $todo->due_date ) ) {
			return null;
		}
		$today = $today ? $today : current_time( 'Y-m-d' );
		return (int) round( ( strtotime( $todo->due_date . ' 00:00:00 UTC' ) - strtotime( $today . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS );
	}

	/**
	 * How urgent an open to-do is: 'late' (past due), 'soon' (due today
	 * or within the next SOON_DAYS days) or '' (later, no date, or done).
	 *
	 * @param object $todo  To-do row.
	 * @param string $today Y-m-d.
	 * @return string
	 */
	public static function urgency( $todo, $today = '' ) {
		if ( self::OPEN !== $todo->status ) {
			return '';
		}
		$d = self::days_left( $todo, $today );
		if ( null === $d ) {
			return '';
		}
		if ( $d < 0 ) {
			return 'late';
		}
		return $d <= self::SOON_DAYS ? 'soon' : '';
	}

	/**
	 * Whether a to-do falls in a due window of the To-dos page filter:
	 * late, today, soon (the next SOON_DAYS days after today), week (next 7
	 * days incl. today), none.
	 * Every window except "none" holds open to-dos only.
	 *
	 * @param object $todo   To-do row.
	 * @param string $window Window key.
	 * @param string $today  Y-m-d.
	 * @return bool
	 */
	public static function in_window( $todo, $window, $today = '' ) {
		if ( 'none' === $window ) {
			return empty( $todo->due_date );
		}
		if ( self::OPEN !== $todo->status ) {
			return false;
		}
		$d = self::days_left( $todo, $today );
		if ( null === $d ) {
			return false;
		}
		switch ( $window ) {
			case 'late':
				return $d < 0;
			case 'today':
				return 0 === $d;
			case 'soon':
				return $d >= 1 && $d <= self::SOON_DAYS;
			case 'week':
				return $d >= 0 && $d <= 7;
		}
		return true;
	}

	/**
	 * The To-dos page snapshot: open to-dos due today, open in total,
	 * past due, and due soon (after today, within SOON_DAYS).
	 *
	 * @param object[] $todos To-do rows.
	 * @param string   $today Y-m-d.
	 * @return array{today:int, open:int, late:int, soon:int}
	 */
	public static function snapshot( array $todos, $today = '' ) {
		$out = array(
			'today' => 0,
			'open'  => 0,
			'late'  => 0,
			'soon'  => 0,
		);
		foreach ( $todos as $t ) {
			if ( self::OPEN !== $t->status ) {
				continue;
			}
			++$out['open'];
			$d = self::days_left( $t, $today );
			if ( null === $d ) {
				continue;
			}
			if ( $d < 0 ) {
				++$out['late'];
			} elseif ( 0 === $d ) {
				++$out['today'];
			} elseif ( $d <= self::SOON_DAYS ) {
				++$out['soon'];
			}
		}
		return $out;
	}

	/**
	 * Sort to-dos by assignee or client, keeping open before done and the
	 * soonest due first inside each group. Unassigned goes last.
	 *
	 * @param object[] $todos To-do rows (already in due order).
	 * @param string   $by    'assignee' or 'client'.
	 * @return object[]
	 */
	public static function sort( array $todos, $by ) {
		$key = static function ( $t ) use ( $by ) {
			if ( 'client' === $by ) {
				return strtolower( (string) $t->org_name );
			}
			return $t->assignee_id && $t->assignee_name ? strtolower( (string) $t->assignee_name ) : "\u{10FFFF}";
		};
		$pos = array();
		foreach ( array_values( $todos ) as $i => $t ) {
			$pos[ spl_object_id( $t ) ] = $i;
		}
		usort(
			$todos,
			static function ( $a, $b ) use ( $key, $pos ) {
				$c = strcmp( $key( $a ), $key( $b ) );
				return $c ? $c : $pos[ spl_object_id( $a ) ] - $pos[ spl_object_id( $b ) ];
			}
		);
		return $todos;
	}

	/**
	 * Open to-do counts per project.
	 *
	 * @param int[] $ids    Project IDs.
	 * @param bool  $client Count only what a client sees.
	 * @return array<int, int>
	 */
	public static function open_counts( array $ids, $client ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$t    = Schema::table( 'todos' );
		$sql  = "SELECT project_id, COUNT(*) AS n FROM {$t} WHERE status = '" . self::OPEN . "' AND project_id IN (" . implode( ',', $ids ) . ')';
		$sql .= $client ? ' AND (for_client = 1 OR visible_to_client = 1)' : '';
		$out  = array();
		foreach ( (array) $wpdb->get_results( $sql . ' GROUP BY project_id' ) as $row ) { // phpcs:ignore
			$out[ (int) $row->project_id ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * Whether an assignee is allowed on a project: staff, someone on the
	 * project's client team, or nobody (0).
	 *
	 * @param int    $assignee_id User ID or 0.
	 * @param object $project     Project.
	 * @return string|false 'staff', 'client', '' (unassigned), or false.
	 */
	public static function assignee_kind( $assignee_id, $project ) {
		$assignee_id = (int) $assignee_id;
		if ( ! $assignee_id ) {
			return '';
		}
		if ( Access::is_staff( $assignee_id ) ) {
			return 'staff';
		}
		$org = Orgs::for_user( $assignee_id );
		return ( $org && (int) $org->id === (int) $project->org_id ) ? 'client' : false;
	}

	/**
	 * Validate input fields (only those given).
	 *
	 * @param array $data     title, notes, due_date, visible_to_client.
	 * @param bool  $creating Whether a title is required.
	 * @return array|\WP_Error
	 */
	public static function clean( array $data, $creating ) {
		$out = array();
		if ( $creating || array_key_exists( 'title', $data ) ) {
			$title = trim( sanitize_text_field( (string) ( $data['title'] ?? '' ) ) );
			if ( '' === $title ) {
				return new \WP_Error( 'blkrm_todo_title', __( 'Give the to-do a title.', 'blkrm-portal' ), array( 'status' => 400 ) );
			}
			$out['title'] = function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 255 ) : substr( $title, 0, 255 );
		}
		if ( array_key_exists( 'notes', $data ) ) {
			$out['notes'] = sanitize_textarea_field( (string) $data['notes'] );
		}
		if ( array_key_exists( 'due_date', $data ) ) {
			$raw = trim( (string) $data['due_date'] );
			$due = Projects::date_or_null( $raw );
			if ( '' !== $raw && null === $due ) {
				return new \WP_Error( 'blkrm_todo_date', __( 'Use a valid due date.', 'blkrm-portal' ), array( 'status' => 400 ) );
			}
			$out['due_date'] = $due;
		}
		if ( array_key_exists( 'visible_to_client', $data ) ) {
			$out['visible_to_client'] = rest_sanitize_boolean( $data['visible_to_client'] ) ? 1 : 0;
		}
		return $out;
	}

	/**
	 * Create a to-do.
	 *
	 * @param object $project Project.
	 * @param array  $data    title, notes, assignee_id, due_date, visible_to_client.
	 * @param int    $user_id Creator.
	 * @return int|\WP_Error
	 */
	public static function create( $project, array $data, $user_id ) {
		global $wpdb;
		$fields = self::clean( $data, true );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$kind = self::assignee_kind( $data['assignee_id'] ?? 0, $project );
		if ( false === $kind ) {
			return new \WP_Error( 'blkrm_todo_assignee', __( 'Assign the to-do to BLKRM staff or someone on this client’s team.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$now    = gmdate( 'Y-m-d H:i:s' );
		$fields = array_merge(
			array(
				'notes'             => '',
				'due_date'          => null,
				'visible_to_client' => 0,
			),
			$fields,
			array(
				'org_id'      => (int) $project->org_id,
				'project_id'  => (int) $project->id,
				'assignee_id' => (int) ( $data['assignee_id'] ?? 0 ),
				'for_client'  => 'client' === $kind ? 1 : 0,
				'status'      => self::OPEN,
				'created_by'  => (int) $user_id,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		$ok = $wpdb->insert( Schema::table( 'todos' ), $fields ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $ok ? (int) $wpdb->insert_id : new \WP_Error( 'blkrm_db', __( 'Could not save the to-do.', 'blkrm-portal' ) );
	}

	/**
	 * Update a to-do (only the fields given).
	 *
	 * @param object $todo    Row.
	 * @param array  $data    title, notes, assignee_id, due_date, visible_to_client, status.
	 * @param int    $user_id Who.
	 * @return true|\WP_Error
	 */
	public static function update( $todo, array $data, $user_id ) {
		global $wpdb;
		$fields = self::clean( $data, false );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( array_key_exists( 'assignee_id', $data ) ) {
			$project = Projects::get( (int) $todo->project_id );
			$kind    = $project ? self::assignee_kind( $data['assignee_id'], $project ) : false;
			if ( false === $kind ) {
				return new \WP_Error( 'blkrm_todo_assignee', __( 'Assign the to-do to BLKRM staff or someone on this client’s team.', 'blkrm-portal' ), array( 'status' => 400 ) );
			}
			$fields['assignee_id'] = (int) $data['assignee_id'];
			$fields['for_client']  = 'client' === $kind ? 1 : 0;
		}
		if ( array_key_exists( 'status', $data ) ) {
			$done = self::DONE === $data['status'];
			if ( $done !== ( self::DONE === $todo->status ) ) {
				$fields['status']       = $done ? self::DONE : self::OPEN;
				$fields['completed_by'] = $done ? (int) $user_id : 0;
				$fields['completed_at'] = $done ? gmdate( 'Y-m-d H:i:s' ) : null;
			}
		}
		if ( $fields ) {
			$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
			$wpdb->update( Schema::table( 'todos' ), $fields, array( 'id' => (int) $todo->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return true;
	}

	/**
	 * Delete a to-do.
	 *
	 * @param int $id ID.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( Schema::table( 'todos' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * People a project's to-dos can be assigned to.
	 *
	 * @param int $org_id Project's org.
	 * @return array{staff: array<int,string>, client: array<int,string>}
	 */
	public static function assignees( $org_id ) {
		$out = array(
			'staff'  => array(),
			'client' => array(),
		);
		foreach ( Projects::staff_users() as $u ) {
			$out['staff'][ (int) $u->ID ] = (string) $u->display_name;
		}
		foreach ( Orgs::members( (int) $org_id ) as $m ) {
			$out['client'][ (int) $m->user_id ] = (string) $m->display_name;
		}
		return $out;
	}
}
