<?php
/**
 * Projects and the BLKRM stage pipeline.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Roles;

use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Project repository.
 */
final class Projects {

	/**
	 * Stages in order (Board columns).
	 *
	 * @return array<string, string>
	 */
	public static function stages() {
		return array(
			'discovery'  => __( 'Discovery', 'blkrm-portal' ),
			'scope'      => __( 'Scope + Brief', 'blkrm-portal' ),
			'design'     => __( 'Design', 'blkrm-portal' ),
			'proofing'   => __( 'Proofing', 'blkrm-portal' ),
			'production' => __( 'Production / Print', 'blkrm-portal' ),
			'delivered'  => __( 'Delivered', 'blkrm-portal' ),
		);
	}

	/**
	 * Project types (request form + filters).
	 *
	 * @return array<string, string>
	 */
	public static function types() {
		return array(
			'branding'     => __( 'Brand + Strategy', 'blkrm-portal' ),
			'print'        => __( 'Strategic Design', 'blkrm-portal' ),
			'digital'      => __( 'Digital', 'blkrm-portal' ),
			'illustration' => __( 'Digital Illustration + Art', 'blkrm-portal' ),
			'consult'      => __( 'Creative Development + Consulting', 'blkrm-portal' ),
			'unsure'       => __( 'Not sure yet', 'blkrm-portal' ),
		);
	}

	/**
	 * One-line description of each type (request form).
	 *
	 * @return array<string, string>
	 */
	public static function type_descriptions() {
		return array(
			'branding'     => __( 'Brand audit, refresh/rebrand, identity, messaging, guidelines', 'blkrm-portal' ),
			'print'        => __( 'Graphics, print, packaging, merch, textiles, signage, mockups', 'blkrm-portal' ),
			'digital'      => __( 'Web, UI | UX, social, digital ads', 'blkrm-portal' ),
			'illustration' => __( 'Commissioned art (digital or physical), murals, branded illustration, iconography', 'blkrm-portal' ),
			'consult'      => __( 'Art direction, creative/strategic workshops, campaign planning', 'blkrm-portal' ),
			'unsure'       => __( 'We\'ll help you scope it', 'blkrm-portal' ),
		);
	}

	/**
	 * Parse stored types ("print,illustration") into valid keys.
	 *
	 * @param string|string[] $value Stored value or list.
	 * @return string[]
	 */
	public static function parse_types( $value ) {
		$list = is_array( $value ) ? $value : explode( ',', (string) $value );
		$keys = array_values( array_intersect( array_map( 'sanitize_key', array_map( 'trim', $list ) ), array_keys( self::types() ) ) );
		// "Not sure yet" only makes sense on its own.
		if ( count( $keys ) > 1 ) {
			$keys = array_values( array_diff( $keys, array( 'unsure' ) ) );
		}
		return $keys ? array_values( array_unique( $keys ) ) : array( 'unsure' );
	}

	/**
	 * Human label for stored types, e.g. "Strategic Design · Digital".
	 *
	 * @param string $value Stored value.
	 * @return string
	 */
	public static function type_labels( $value ) {
		$names = self::types();
		return implode( ' · ', array_map( static function ( $k ) use ( $names ) { return $names[ $k ]; }, self::parse_types( $value ) ) );
	}

	/**
	 * Get a project.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = Schema::table( 'projects' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore
	}

	/**
	 * Projects visible to a scope: one org, or all when $org_id is null.
	 *
	 * @param int|null $org_id Org ID or null for all (staff).
	 * @return object[]
	 */
	public static function list_for( $org_id = null ) {
		global $wpdb;
		$p = Schema::table( 'projects' );
		$o = Schema::table( 'orgs' );
		$sql = "SELECT p.*, o.name AS org_name, o.slug AS org_slug, o.logo_attachment_id AS org_logo_id, o.accent_color AS org_accent FROM {$p} p JOIN {$o} o ON o.id = p.org_id";
		if ( null !== $org_id ) {
			$sql = $wpdb->prepare( $sql . ' WHERE p.org_id = %d', $org_id ); // phpcs:ignore
		}
		return $wpdb->get_results( $sql . ' ORDER BY p.due_date IS NULL, p.due_date ASC, p.name ASC' ); // phpcs:ignore
	}

	/**
	 * Create or update a project.
	 *
	 * @param array    $data Fields.
	 * @param int|null $id   Existing ID for update.
	 * @return int|\WP_Error Project ID.
	 */
	public static function save( array $data, $id = null ) {
		global $wpdb;
		$name = trim( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'blkrm_project_name', __( 'Project name is required.', 'blkrm-portal' ) );
		}
		$org_id = absint( $data['org_id'] ?? 0 );
		if ( ! Orgs::get( $org_id ) ) {
			return new \WP_Error( 'blkrm_project_org', __( 'Choose a client organization.', 'blkrm-portal' ) );
		}
		$stage = (string) ( $data['stage'] ?? 'discovery' );
		if ( ! array_key_exists( $stage, self::stages() ) ) {
			$stage = 'discovery';
		}
		$type = implode( ',', self::parse_types( $data['types'] ?? ( $data['type'] ?? '' ) ) );
		$fields = array(
			'org_id'       => $org_id,
			'name'         => $name,
			'type'         => $type,
			'stage'        => $stage,
			'description'  => wp_kses_post( (string) ( $data['description'] ?? '' ) ),
			'scope'        => wp_kses_post( (string) ( $data['scope'] ?? '' ) ),
			'start_date'   => self::date_or_null( $data['start_date'] ?? '' ),
			'due_date'     => self::date_or_null( $data['due_date'] ?? '' ),
			'lead_user_id' => absint( $data['lead_user_id'] ?? 0 ),
			'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
		);
		$t = Schema::table( 'projects' );
		if ( $id ) {
			$before = self::get( (int) $id );
			if ( $before && $before->stage !== $stage ) {
				$gate = self::gate_error( $before, $stage );
				if ( $gate ) {
					return $gate;
				}
			}
			$wpdb->update( $t, $fields, array( 'id' => (int) $id ) ); // phpcs:ignore
			if ( $before && $before->stage !== $stage ) {
				Phases::record_move( (int) $id, $before->stage, $stage, current_time( 'Y-m-d' ) );
			}
			return (int) $id;
		}
		$fields['created_at'] = $fields['updated_at'];
		$ok                   = $wpdb->insert( $t, $fields ); // phpcs:ignore
		return $ok ? (int) $wpdb->insert_id : new \WP_Error( 'blkrm_db', __( 'Could not save the project.', 'blkrm-portal' ) );
	}

	/**
	 * Save a project from a staff form (portal or WP-admin) and log it.
	 * A lead who isn't BLKRM staff is dropped.
	 *
	 * @param array    $data Fields (see save()).
	 * @param int|null $id   Existing ID for update.
	 * @return int|\WP_Error Project ID.
	 */
	public static function save_logged( array $data, $id = null ) {
		if ( ! empty( $data['lead_user_id'] ) && ! user_can( (int) $data['lead_user_id'], Roles::CAP_MANAGE ) ) {
			$data['lead_user_id'] = 0;
		}
		$before = $id ? self::get( (int) $id ) : null;
		if ( $id && ! $before ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Project not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$result = self::save( $data, $id ? (int) $id : null );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$log = array(
			'org_id'      => (int) $data['org_id'],
			'project_id'  => $result,
			'object_type' => 'project',
			'object_id'   => $result,
		);
		$stage = (string) ( $data['stage'] ?? '' );
		if ( $before && '' !== $stage && $before->stage !== $stage ) {
			AuditLog::record( 'project_stage_changed', $log + array( 'details' => array( 'from' => $before->stage, 'to' => $stage ) ) );
		}
		AuditLog::record( $id ? 'project_updated' : 'project_created', $log );
		return $result;
	}

	/**
	 * Index of a stage in the pipeline (0-based; -1 if unknown).
	 *
	 * @param string $stage Stage key.
	 * @return int
	 */
	public static function stage_index( $stage ) {
		$i = array_search( (string) $stage, array_keys( self::stages() ), true );
		return false === $i ? -1 : (int) $i;
	}

	/**
	 * Whether a move is blocked by the Scope + Brief gate: going from
	 * Discovery or Scope + Brief to Design or later needs both approvals.
	 * Moving back is always allowed.
	 *
	 * @param string               $from   Current stage.
	 * @param string               $to     Target stage.
	 * @param array<string,string> $states Approval states by kind (from Approvals::states()).
	 * @return string[] Kinds still missing approval (empty = allowed).
	 */
	public static function gate_missing( $from, $to, array $states ) {
		$gate = self::stage_index( 'scope' );
		if ( self::stage_index( $from ) > $gate || self::stage_index( $to ) <= $gate ) {
			return array();
		}
		$missing = array();
		foreach ( array_keys( Approvals::gate_kinds() ) as $kind ) {
			if ( Approvals::APPROVED !== ( $states[ $kind ] ?? 'draft' ) ) {
				$missing[] = $kind;
			}
		}
		return $missing;
	}

	/**
	 * Gate check for a real project, as a WP_Error (409) or null.
	 *
	 * @param object $project Project.
	 * @param string $to      Target stage.
	 * @return \WP_Error|null
	 */
	public static function gate_error( $project, $to ) {
		$missing = self::gate_missing( $project->stage, $to, Approvals::states( Approvals::current( (int) $project->id ) ) );
		if ( ! $missing ) {
			return null;
		}
		$kinds = Approvals::gate_kinds();
		$names = array_map( static function ( $k ) use ( $kinds ) { return $kinds[ $k ]; }, $missing );
		return new \WP_Error(
			'blkrm_gate',
			sprintf(
				/* translators: %s: "Scope of work and Creative brief" */
				__( 'This project can\'t move past Scope + Brief yet. Waiting on the client\'s approval of: %s.', 'blkrm-portal' ),
				implode( ' + ', $names )
			),
			array(
				'status'  => 409,
				'missing' => $missing,
			)
		);
	}

	/**
	 * Move a project to another stage (staff), enforcing the gate.
	 *
	 * @param int    $id      Project ID.
	 * @param string $to      Target stage.
	 * @param int    $user_id Staff user.
	 * @return object|\WP_Error Updated project.
	 */
	public static function move( $id, $to, $user_id ) {
		global $wpdb;
		$project = self::get( $id );
		if ( ! $project ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Project not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		if ( ! isset( self::stages()[ $to ] ) ) {
			return new \WP_Error( 'blkrm_stage', __( 'Unknown stage.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		if ( $project->stage === $to ) {
			return $project;
		}
		$gate = self::gate_error( $project, $to );
		if ( $gate ) {
			return $gate;
		}
		$wpdb->update( Schema::table( 'projects' ), array( 'stage' => $to, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Phases::record_move( (int) $id, $project->stage, $to, current_time( 'Y-m-d' ) );
		\BLKRM\Portal\Audit\AuditLog::record(
			'project_stage_changed',
			array(
				'user_id'     => (int) $user_id,
				'org_id'      => (int) $project->org_id,
				'project_id'  => (int) $id,
				'object_type' => 'project',
				'object_id'   => (int) $id,
				'details'     => array(
					'from' => $project->stage,
					'to'   => $to,
				),
			)
		);
		return self::get( $id );
	}

	/**
	 * Progress %: share of milestones done when there are milestones,
	 * otherwise how far along the pipeline the project is. Delivered = 100.
	 *
	 * @param string $stage Stage.
	 * @param int    $done  Milestones done.
	 * @param int    $total Milestones in total.
	 * @return int 0-100
	 */
	public static function progress( $stage, $done, $total ) {
		if ( 'delivered' === $stage ) {
			return 100;
		}
		if ( $total > 0 ) {
			return (int) round( 100 * max( 0, min( $done, $total ) ) / $total );
		}
		$last = count( self::stages() ) - 1;
		return (int) round( 100 * max( 0, self::stage_index( $stage ) ) / $last );
	}

	/**
	 * Projects with everything the Board and Grid show: progress, next
	 * milestone, approval flag, lead, client logo.
	 *
	 * @param int|null $org_id Org ID, or null for all (staff).
	 * @param bool     $client Viewer is a client (count only to-dos they see).
	 * @return object[]
	 */
	public static function board( $org_id = null, $client = false ) {
		$projects   = self::list_for( $org_id );
		$ids        = array_map( static function ( $p ) { return (int) $p->id; }, $projects );
		$milestones = Milestones::for_projects( $ids );
		$pending    = Approvals::pending_for( $ids );
		$todos      = Todos::open_counts( $ids, $client );
		$names      = array();
		foreach ( $projects as $p ) {
			$list  = $milestones[ (int) $p->id ] ?? array();
			$done  = count( array_filter( $list, static function ( $m ) { return Milestones::DONE === $m->status; } ) );
			$next  = Milestones::next( $list );
			$lead  = (int) $p->lead_user_id;
			if ( $lead && ! isset( $names[ $lead ] ) ) {
				$u              = get_userdata( $lead );
				$names[ $lead ] = $u ? $u->display_name : '';
			}
			$p->progress       = self::progress( $p->stage, $done, count( $list ) );
			$p->next_name      = $next ? $next->name : '';
			$p->next_date      = $next ? $next->due_date : null;
			$p->needs_approval = isset( $pending[ (int) $p->id ] );
			$p->open_todos     = $todos[ (int) $p->id ] ?? 0;
			$p->lead_name      = $lead ? $names[ $lead ] : '';
			$p->logo_url       = ! empty( $p->org_logo_id ) ? (string) wp_get_attachment_image_url( (int) $p->org_logo_id, 'thumbnail' ) : '';
		}
		return $projects;
	}

	/**
	 * Staff users (project lead choices).
	 *
	 * @return \WP_User[]
	 */
	public static function staff_users() {
		$users = get_users(
			array(
				'capability' => \BLKRM\Portal\Auth\Roles::CAP_MANAGE,
				'orderby'    => 'display_name',
				'fields'     => array( 'ID', 'display_name', 'user_login' ),
			)
		);
		return array_values(
			array_filter(
				$users,
				static function ( $u ) {
					return ! self::is_system_user( $u );
				}
			)
		);
	}

	/**
	 * Host-managed service accounts (e.g. WordPress.com's
	 * "manage-system-user-…" admin) are not people: keep them out of the
	 * portal's team lists, assignee pickers and emails. They still show
	 * in WP Admin → Users.
	 *
	 * Filter: blkrm_portal_is_system_user( bool $hidden, object $user ).
	 *
	 * @param object $user User with user_login (WP_User or a get_users row).
	 * @return bool
	 */
	public static function is_system_user( $user ) {
		$login  = isset( $user->user_login ) ? (string) $user->user_login : '';
		$hidden = (bool) preg_match( '/^(manage-system-user|wpcomsupport|a8c-support)/i', $login );
		return (bool) apply_filters( 'blkrm_portal_is_system_user', $hidden, $user );
	}

	/**
	 * Validate a Y-m-d date.
	 *
	 * @param string $value Input.
	 * @return string|null
	 */
	public static function date_or_null( $value ) {
		$value = trim( (string) $value );
		$d     = \DateTime::createFromFormat( 'Y-m-d', $value );
		return ( $d && $d->format( 'Y-m-d' ) === $value ) ? $value : null;
	}
}
