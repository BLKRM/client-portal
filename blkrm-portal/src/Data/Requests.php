<?php
/**
 * Project requests (new project intake).
 *
 * Workflow: draft → new → reviewing → changes ↺ (client updates → reviewing)
 * → accepted (creates a project in Discovery) / declined.
 * Every staff message is kept in request_notes and emailed to the requester.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Request repository and rules.
 */
final class Requests {

	const DRAFT     = 'draft';
	const NEW       = 'new';
	const REVIEWING = 'reviewing';
	const CHANGES   = 'changes';
	const ACCEPTED  = 'accepted';
	const DECLINED  = 'declined';

	/**
	 * Status labels.
	 *
	 * @return array<string, string>
	 */
	public static function statuses() {
		return array(
			self::DRAFT     => __( 'Draft', 'blkrm-portal' ),
			self::NEW       => __( 'New', 'blkrm-portal' ),
			self::REVIEWING => __( 'Reviewing', 'blkrm-portal' ),
			self::CHANGES   => __( 'Changes requested', 'blkrm-portal' ),
			self::ACCEPTED  => __( 'Accepted', 'blkrm-portal' ),
			self::DECLINED  => __( 'Declined', 'blkrm-portal' ),
		);
	}

	/**
	 * Budget ranges.
	 *
	 * @return array<string, string>
	 */
	public static function budgets() {
		return array(
			''         => __( 'Not sure yet', 'blkrm-portal' ),
			'lt500'    => __( 'Under $500', 'blkrm-portal' ),
			'500-2500' => __( '$500 – $2,500', 'blkrm-portal' ),
			'2500-5k'  => __( '$2,500 – $5,000', 'blkrm-portal' ),
			'5k-10k'   => __( '$5,000 – $10,000', 'blkrm-portal' ),
			'10k+'     => __( '$10,000+', 'blkrm-portal' ),
		);
	}

	/**
	 * Label for a stored budget, including ranges offered before 0.6.1
	 * (so older requests still read correctly).
	 *
	 * @param string $key Stored key.
	 * @return string
	 */
	public static function budget_label( $key ) {
		$legacy = array(
			'lt2500'  => __( 'Under $2,500', 'blkrm-portal' ),
			'10k-25k' => __( '$10,000 – $25,000', 'blkrm-portal' ),
			'25k+'    => __( '$25,000+', 'blkrm-portal' ),
		);
		$all = self::budgets() + $legacy;
		return (string) ( $all[ (string) $key ] ?? '' );
	}

	/**
	 * Whether the client can still change a request (pure rule).
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	public static function editable( $status ) {
		return in_array( $status, array( self::DRAFT, self::CHANGES ), true );
	}

	/**
	 * Whether staff can act on a request (pure rule).
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	public static function open_for_staff( $status ) {
		return in_array( $status, array( self::NEW, self::REVIEWING, self::CHANGES ), true );
	}

	/**
	 * Status after the client sends the form (pure rule).
	 *
	 * @param string $status Current status.
	 * @return string|null Null when it can't be sent.
	 */
	public static function after_submit( $status ) {
		if ( self::DRAFT === $status ) {
			return self::NEW;
		}
		return self::CHANGES === $status ? self::REVIEWING : null;
	}

	/**
	 * One request (with decoded rows).
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = Schema::table( 'requests' );
		$o = Schema::table( 'orgs' );
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT r.*, o.name AS org_name, u.display_name AS requester_name, u.user_email AS requester_email FROM {$t} r JOIN {$o} o ON o.id = r.org_id LEFT JOIN {$wpdb->users} u ON u.ID = r.user_id WHERE r.id = %d", $id ) ); // phpcs:ignore
		return $r ? self::decode( $r ) : null;
	}

	/**
	 * Decode JSON columns.
	 *
	 * @param object $r Row.
	 * @return object
	 */
	private static function decode( $r ) {
		$r->deliverables = self::rows( $r->deliverables );
		$r->key_dates    = self::rows( $r->key_dates );
		return $r;
	}

	/**
	 * JSON → array of rows.
	 *
	 * @param string|null $json JSON.
	 * @return array[]
	 */
	private static function rows( $json ) {
		$v = json_decode( (string) $json, true );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * Requests visible to a viewer. Clients: their org's requests (drafts only
	 * their own). Staff: everything except drafts.
	 *
	 * @param int      $user_id Viewer.
	 * @param int|null $org_id  Client org, or null for staff.
	 * @return object[] Newest first.
	 */
	public static function list_for( $user_id, $org_id ) {
		global $wpdb;
		$t = Schema::table( 'requests' );
		$o = Schema::table( 'orgs' );
		$sql = "SELECT r.*, o.name AS org_name, u.display_name AS requester_name FROM {$t} r JOIN {$o} o ON o.id = r.org_id LEFT JOIN {$wpdb->users} u ON u.ID = r.user_id WHERE ";
		if ( null === $org_id ) {
			$sql .= $wpdb->prepare( 'r.status <> %s', self::DRAFT );
			$sql .= " ORDER BY CASE r.status WHEN 'new' THEN 0 WHEN 'reviewing' THEN 1 WHEN 'changes' THEN 2 ELSE 3 END, COALESCE(r.submitted_at, r.created_at) DESC";
		} else {
			$sql .= $wpdb->prepare( 'r.org_id = %d AND (r.status <> %s OR r.user_id = %d)', $org_id, self::DRAFT, $user_id );
			$sql .= ' ORDER BY r.updated_at DESC';
		}
		return array_map( array( __CLASS__, 'decode' ), (array) $wpdb->get_results( $sql ) ); // phpcs:ignore
	}

	/**
	 * Count of requests waiting on staff.
	 *
	 * @return int
	 */
	public static function waiting_count() {
		global $wpdb;
		$t = Schema::table( 'requests' );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status IN ('new', 'reviewing')" ); // phpcs:ignore
	}

	/**
	 * Whether a user may see a request.
	 *
	 * @param int    $user_id User ID.
	 * @param object $r       Request.
	 * @return bool
	 */
	public static function can_view( $user_id, $r ) {
		if ( ! $r || ! Access::can_access_portal( $user_id ) ) {
			return false;
		}
		if ( Access::is_staff( $user_id ) ) {
			return self::DRAFT !== $r->status;
		}
		if ( ! Access::can_view_org( $user_id, (int) $r->org_id ) ) {
			return false;
		}
		return self::DRAFT !== $r->status || (int) $r->user_id === (int) $user_id;
	}

	/**
	 * Whether a client may edit a request (their team's, while editable).
	 * Staff never edit the client's form; they edit when accepting.
	 *
	 * @param int    $user_id User ID.
	 * @param object $r       Request.
	 * @return bool
	 */
	public static function can_edit( $user_id, $r ) {
		return self::can_view( $user_id, $r ) && ! Access::is_staff( $user_id ) && self::editable( $r->status );
	}

	/**
	 * Clean form input. Drafts accept anything partial; $complete checks the
	 * required fields.
	 *
	 * @param array $data     Raw input.
	 * @param bool  $complete Require every required field.
	 * @return array|\WP_Error Columns.
	 */
	public static function clean( array $data, $complete ) {
		$text  = static function ( $v, $max = 0 ) {
			$v = sanitize_textarea_field( (string) $v );
			return $max ? ( function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max ) ) : $v;
		};
		$title = trim( sanitize_text_field( (string) ( $data['title'] ?? '' ) ) );
		$types = isset( $data['types'] ) && $data['types'] ? Projects::parse_types( (array) $data['types'] ) : array();

		$deliv = array();
		foreach ( array_slice( (array) ( $data['deliverables'] ?? array() ), 0, 30 ) as $row ) {
			$row = (array) $row;
			$one = array(
				'item'     => $text( $row['item'] ?? '', 200 ),
				'size'     => $text( $row['size'] ?? '', 120 ),
				'material' => $text( $row['material'] ?? '', 120 ),
				'qty'      => $text( $row['qty'] ?? '', 20 ),
			);
			if ( implode( '', $one ) !== '' ) {
				$deliv[] = $one;
			}
		}
		$dates = array();
		foreach ( array_slice( (array) ( $data['key_dates'] ?? array() ), 0, 20 ) as $row ) {
			$row   = (array) $row;
			$label = $text( $row['label'] ?? '', 160 );
			$date  = Projects::date_or_null( $row['date'] ?? '' );
			if ( '' !== $label || $date ) {
				$dates[] = array(
					'label' => $label,
					'date'  => $date,
				);
			}
		}
		$budget = (string) ( $data['budget'] ?? '' );
		$out    = array(
			'title'        => function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 255 ) : substr( $title, 0, 255 ),
			'types'        => implode( ',', $types ),
			'overview'     => $text( $data['overview'] ?? '' ),
			'goal'         => $text( $data['goal'] ?? '' ),
			'audience'     => $text( $data['audience'] ?? '' ),
			'deliverables' => wp_json_encode( $deliv ),
			'target_date'  => Projects::date_or_null( $data['target_date'] ?? '' ),
			'key_dates'    => wp_json_encode( $dates ),
			'budget'       => array_key_exists( $budget, self::budgets() ) ? $budget : '',
			'direction'    => $text( $data['direction'] ?? '' ),
		);
		if ( ! $complete ) {
			return $out;
		}
		$missing = array();
		if ( '' === $out['title'] ) {
			$missing['title'] = __( 'Project title', 'blkrm-portal' );
		}
		if ( ! $types ) {
			$missing['types'] = __( 'Project type', 'blkrm-portal' );
		}
		if ( '' === trim( $out['overview'] ) ) {
			$missing['overview'] = __( 'Overview', 'blkrm-portal' );
		}
		if ( '' === trim( $out['goal'] ) ) {
			$missing['goal'] = __( 'Goal', 'blkrm-portal' );
		}
		if ( ! array_filter( $deliv, static function ( $d ) { return '' !== $d['item']; } ) ) {
			$missing['deliverables'] = __( 'At least one deliverable', 'blkrm-portal' );
		}
		if ( ! $out['target_date'] ) {
			$missing['target_date'] = __( 'Target date', 'blkrm-portal' );
		}
		if ( $missing ) {
			return new \WP_Error(
				'blkrm_request_missing',
				/* translators: %s: list of fields */
				sprintf( __( 'Still needed: %s.', 'blkrm-portal' ), implode( ', ', $missing ) ),
				array(
					'status'  => 400,
					'missing' => array_keys( $missing ),
				)
			);
		}
		return $out;
	}

	/**
	 * Create a draft.
	 *
	 * @param int   $user_id Client user.
	 * @param int   $org_id  Their org.
	 * @param array $data    Form input.
	 * @return int|\WP_Error
	 */
	public static function create( $user_id, $org_id, array $data ) {
		global $wpdb;
		$fields = self::clean( $data, false );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$ok     = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'requests' ),
			array_merge(
				$fields,
				array(
					'org_id'     => (int) $org_id,
					'user_id'    => (int) $user_id,
					'status'     => self::DRAFT,
					'created_at' => $now,
					'updated_at' => $now,
				)
			)
		);
		return $ok ? (int) $wpdb->insert_id : new \WP_Error( 'blkrm_db', __( 'Could not save the request.', 'blkrm-portal' ) );
	}

	/**
	 * Save the form (draft or changes requested).
	 *
	 * @param object $r    Request.
	 * @param array  $data Form input.
	 * @return true
	 */
	public static function update( $r, array $data ) {
		global $wpdb;
		// Only the fields sent are saved, so a partial save keeps the rest.
		$fields               = array_intersect_key( self::clean( $data, false ), $data );
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update( Schema::table( 'requests' ), $fields, array( 'id' => (int) $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	/**
	 * Send the request to BLKRM (first time, or after changes).
	 *
	 * @param object $r       Request (fresh from get()).
	 * @param int    $user_id Who.
	 * @return string|\WP_Error New status.
	 */
	public static function submit( $r, $user_id ) {
		global $wpdb;
		$next = self::after_submit( $r->status );
		if ( ! $next ) {
			return new \WP_Error( 'blkrm_request_state', __( 'This request has already been sent.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		$check = self::clean(
			array(
				'title'        => $r->title,
				'types'        => $r->types ? explode( ',', $r->types ) : array(),
				'overview'     => $r->overview,
				'goal'         => $r->goal,
				'audience'     => $r->audience,
				'deliverables' => $r->deliverables,
				'target_date'  => $r->target_date,
				'key_dates'    => $r->key_dates,
				'budget'       => $r->budget,
				'direction'    => $r->direction,
			),
			true
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'requests' ),
			array(
				'status'       => $next,
				'submitted_at' => self::DRAFT === $r->status ? $now : $r->submitted_at,
				'updated_at'   => $now,
			),
			array( 'id' => (int) $r->id )
		);
		self::add_note( (int) $r->id, $user_id, self::DRAFT === $r->status ? 'submitted' : 'resubmitted', '' );
		return $next;
	}

	/**
	 * Mark a new request as being reviewed (staff opened it).
	 *
	 * @param object $r Request.
	 */
	public static function mark_reviewing( $r ) {
		global $wpdb;
		if ( self::NEW === $r->status ) {
			$wpdb->update( Schema::table( 'requests' ), array( 'status' => self::REVIEWING ), array( 'id' => (int) $r->id, 'status' => self::NEW ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$r->status = self::REVIEWING;
		}
	}

	/**
	 * Request changes or decline (message required).
	 *
	 * @param object $r       Request.
	 * @param string $action  changes|declined.
	 * @param string $message Note to the client.
	 * @param int    $user_id Staff.
	 * @return true|\WP_Error
	 */
	public static function respond( $r, $action, $message, $user_id ) {
		global $wpdb;
		if ( ! self::open_for_staff( $r->status ) ) {
			return new \WP_Error( 'blkrm_request_state', __( 'This request has already been decided.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		$message = trim( sanitize_textarea_field( (string) $message ) );
		if ( '' === $message ) {
			return new \WP_Error( 'blkrm_request_message', __( 'Add a message for the client first.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$status = self::DECLINED === $action ? self::DECLINED : self::CHANGES;
		$now    = gmdate( 'Y-m-d H:i:s' );
		$fields = array(
			'status'     => $status,
			'updated_at' => $now,
		);
		if ( self::DECLINED === $status ) {
			$fields['decided_by'] = (int) $user_id;
			$fields['decided_at'] = $now;
		}
		$wpdb->update( Schema::table( 'requests' ), $fields, array( 'id' => (int) $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::add_note( (int) $r->id, $user_id, self::DECLINED === $status ? 'declined' : 'changes', $message );
		return true;
	}

	/**
	 * Accept: create the project in Discovery (brief edited by staff), move
	 * the attached files in, add key dates as milestones.
	 *
	 * @param object $r       Request.
	 * @param array  $edits   name, types, due_date, scope (deliverables text), message.
	 * @param int    $user_id Staff.
	 * @return int|\WP_Error Project ID.
	 */
	public static function accept( $r, array $edits, $user_id ) {
		global $wpdb;
		if ( ! self::open_for_staff( $r->status ) ) {
			return new \WP_Error( 'blkrm_request_state', __( 'This request has already been decided.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		// Claim it first so a double click can't create two projects.
		$claimed = $wpdb->update( Schema::table( 'requests' ), array( 'status' => self::ACCEPTED ), array( 'id' => (int) $r->id, 'status' => $r->status ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $claimed ) {
			return new \WP_Error( 'blkrm_request_state', __( 'This request has already been decided.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		$name  = trim( sanitize_text_field( (string) ( $edits['name'] ?? '' ) ) );
		$types = ! empty( $edits['types'] ) ? (array) $edits['types'] : explode( ',', (string) $r->types );
		$due   = array_key_exists( 'due_date', $edits ) ? Projects::date_or_null( $edits['due_date'] ) : $r->target_date;
		$scope = array_key_exists( 'scope', $edits ) ? sanitize_textarea_field( (string) $edits['scope'] ) : self::deliverables_text( $r->deliverables );

		$project_id = Projects::save(
			array(
				'org_id'       => (int) $r->org_id,
				'name'         => '' !== $name ? $name : $r->title,
				'types'        => $types,
				'stage'        => 'discovery',
				'description'  => self::brief_text( $r ),
				'scope'        => $scope,
				'start_date'   => current_time( 'Y-m-d' ),
				'due_date'     => $due,
				'lead_user_id' => (int) $user_id,
			)
		);
		if ( is_wp_error( $project_id ) ) {
			$wpdb->update( Schema::table( 'requests' ), array( 'status' => $r->status ), array( 'id' => (int) $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $project_id;
		}

		foreach ( $r->key_dates as $kd ) {
			if ( ! empty( $kd['date'] ) ) {
				Milestones::create( $project_id, array( 'name' => '' !== $kd['label'] ? $kd['label'] : __( 'Key date', 'blkrm-portal' ), 'due_date' => $kd['date'] ) );
			}
		}
		// Attached files move into the project, in a "Request" folder.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'files' ),
			array(
				'project_id' => $project_id,
				'request_id' => 0,
				'folder'     => __( 'From the request', 'blkrm-portal' ),
			),
			array( 'request_id' => (int) $r->id )
		);
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'requests' ),
			array(
				'project_id' => $project_id,
				'decided_by' => (int) $user_id,
				'decided_at' => $now,
				'updated_at' => $now,
			),
			array( 'id' => (int) $r->id )
		);
		self::add_note( (int) $r->id, $user_id, 'accepted', trim( sanitize_textarea_field( (string) ( $edits['message'] ?? '' ) ) ) );
		return $project_id;
	}

	/**
	 * Delete a draft (and its files).
	 *
	 * @param object $r Request.
	 */
	public static function delete_draft( $r ) {
		global $wpdb;
		foreach ( self::files( (int) $r->id ) as $f ) {
			Files::soft_delete( (int) $f->id );
		}
		$wpdb->delete( Schema::table( 'requests' ), array( 'id' => (int) $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Files attached to a request.
	 *
	 * @param int $request_id ID.
	 * @return object[]
	 */
	public static function files( $request_id ) {
		return Files::list_for( array( 'request_id' => (int) $request_id ) );
	}

	/**
	 * Add a history note.
	 *
	 * @param int    $request_id Request.
	 * @param int    $user_id    Who.
	 * @param string $kind       submitted|resubmitted|changes|accepted|declined.
	 * @param string $body       Message.
	 */
	public static function add_note( $request_id, $user_id, $kind, $body ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'request_notes' ),
			array(
				'request_id' => (int) $request_id,
				'user_id'    => (int) $user_id,
				'kind'       => sanitize_key( $kind ),
				'body'       => (string) $body,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * History of several requests, oldest first, grouped by request.
	 *
	 * @param int[] $ids Request IDs.
	 * @return array<int, object[]>
	 */
	public static function notes( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$t   = Schema::table( 'request_notes' );
		$out = array();
		$rows = $wpdb->get_results( "SELECT n.*, u.display_name FROM {$t} n LEFT JOIN {$wpdb->users} u ON u.ID = n.user_id WHERE n.request_id IN (" . implode( ',', $ids ) . ') ORDER BY n.id ASC' ); // phpcs:ignore
		foreach ( (array) $rows as $n ) {
			$out[ (int) $n->request_id ][] = $n;
		}
		return $out;
	}

	/**
	 * Deliverables as plain lines (for the project's scope of work).
	 *
	 * @param array[] $rows Deliverable rows.
	 * @return string
	 */
	public static function deliverables_text( array $rows ) {
		$lines = array();
		foreach ( $rows as $d ) {
			$bits    = array_filter( array( $d['size'] ?? '', $d['material'] ?? '', '' !== ( $d['qty'] ?? '' ) ? sprintf( /* translators: %s: quantity */ __( 'qty %s', 'blkrm-portal' ), $d['qty'] ) : '' ) );
			$lines[] = '- ' . ( $d['item'] ?? '' ) . ( $bits ? ' (' . implode( ', ', $bits ) . ')' : '' );
		}
		return $lines ? __( 'Deliverables:', 'blkrm-portal' ) . "\n" . implode( "\n", $lines ) : '';
	}

	/**
	 * The client's brief as text (the new project's description).
	 *
	 * @param object $r Request.
	 * @return string
	 */
	public static function brief_text( $r ) {
		$parts   = array(
			__( 'Overview', 'blkrm-portal' )           => $r->overview,
			__( 'Goal', 'blkrm-portal' )               => $r->goal,
			__( 'Audience', 'blkrm-portal' )           => $r->audience,
			__( 'Budget', 'blkrm-portal' )             => $r->budget ? self::budget_label( $r->budget ) : '',
			__( 'Creative direction', 'blkrm-portal' ) => $r->direction,
		);
		$out = array();
		foreach ( $parts as $label => $value ) {
			if ( '' !== trim( (string) $value ) ) {
				$out[] = $label . ': ' . trim( (string) $value );
			}
		}
		return implode( "\n\n", $out );
	}

	/**
	 * Email the requester (staff messages) or BLKRM (new / updated request).
	 *
	 * @param object $r    Request (fresh).
	 * @param string $kind submitted|resubmitted|changes|accepted|declined.
	 * @param string $body Staff message.
	 */
	public static function notify( $r, $kind, $body = '' ) {
		$url  = \BLKRM\Portal\Portal\Router::url( 'requests' );
		$name = get_bloginfo( 'name' );
		if ( in_array( $kind, array( 'submitted', 'resubmitted' ), true ) ) {
			$to      = (string) apply_filters( 'blkrm_portal_request_notify', get_option( 'admin_email' ), $r );
			/* translators: 1: client, 2: request title */
			$subject = 'submitted' === $kind ? sprintf( __( 'New project request from %1$s: %2$s', 'blkrm-portal' ), $r->org_name, $r->title ) : sprintf( __( '%1$s updated their request: %2$s', 'blkrm-portal' ), $r->org_name, $r->title );
			$message = $subject . "\n\n" . __( 'Review it in the portal:', 'blkrm-portal' ) . ' ' . add_query_arg( 'open', (int) $r->id, $url );
		} else {
			$to     = (string) $r->requester_email;
			$titles = array(
				/* translators: %s: request title */
				'changes'  => __( 'BLKRM has a question about your request: %s', 'blkrm-portal' ),
				/* translators: %s: request title */
				'accepted' => __( 'Your request is now a project: %s', 'blkrm-portal' ),
				/* translators: %s: request title */
				'declined' => __( 'An update on your request: %s', 'blkrm-portal' ),
			);
			$subject = sprintf( $titles[ $kind ] ?? '%s', $r->title );
			$message = $subject . "\n\n" . ( '' !== $body ? '“' . $body . "”\n\n" : '' );
			if ( 'changes' === $kind ) {
				$message .= __( 'You can update your request here:', 'blkrm-portal' ) . ' ' . $url;
			} elseif ( 'accepted' === $kind && $r->project_id ) {
				$message .= __( 'It starts in Discovery. Open the project:', 'blkrm-portal' ) . ' ' . \BLKRM\Portal\Portal\Router::url( 'project/' . (int) $r->project_id );
			} else {
				$message .= __( 'See your requests:', 'blkrm-portal' ) . ' ' . $url;
			}
		}
		if ( is_email( $to ) ) {
			wp_mail( $to, '[' . $name . '] ' . $subject, $message );
		}
	}
}
