<?php
/**
 * Client approvals. Phase 1 uses them for the Scope + Brief gate: a project
 * can only move past Scope + Brief once the client has approved both the
 * scope of work and the creative brief. Phase 4 adds proof approvals on the
 * same table.
 *
 * Every request is a new row, so the full history stays: what was sent (a
 * snapshot of the text), who decided, when, and whether staff recorded it on
 * the client's behalf.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Approval repository.
 */
final class Approvals {

	const PROOF     = 'proof';
	const IN_REVIEW = 'in_review';
	const APPROVED  = 'approved';
	const CHANGES   = 'changes_requested';

	/**
	 * Kinds that gate the move out of Scope + Brief.
	 *
	 * @return array<string, string>
	 */
	public static function gate_kinds() {
		return array(
			'scope' => __( 'Scope of work', 'blkrm-portal' ),
			'brief' => __( 'Creative brief', 'blkrm-portal' ),
		);
	}

	/**
	 * Status labels.
	 *
	 * @return array<string, string>
	 */
	public static function statuses() {
		return array(
			'draft'         => __( 'Not sent yet', 'blkrm-portal' ),
			self::IN_REVIEW => __( 'Waiting for approval', 'blkrm-portal' ),
			self::APPROVED  => __( 'Approved', 'blkrm-portal' ),
			self::CHANGES   => __( 'Changes requested', 'blkrm-portal' ),
		);
	}

	/**
	 * Get one approval.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = Schema::table( 'approvals' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore
	}

	/**
	 * Full history for a project, newest first, with names.
	 *
	 * @param int  $project_id Project ID.
	 * @param bool $gate_only  Only Scope + Brief rows (no proofs).
	 * @return object[]
	 */
	public static function history( $project_id, $gate_only = false ) {
		global $wpdb;
		$t    = Schema::table( 'approvals' );
		$kind = $gate_only ? " AND a.kind <> '" . self::PROOF . "'" : '';
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT a.*, r.display_name AS requested_name, d.display_name AS decided_name FROM {$t} a LEFT JOIN {$wpdb->users} r ON r.ID = a.requested_by LEFT JOIN {$wpdb->users} d ON d.ID = a.decided_by WHERE a.project_id = %d{$kind} ORDER BY a.id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$project_id
			)
		);
	}

	/**
	 * Latest approval of each gate kind (null when never sent).
	 *
	 * @param int $project_id Project ID.
	 * @return array<string, object|null>
	 */
	public static function current( $project_id ) {
		$out = array_fill_keys( array_keys( self::gate_kinds() ), null );
		foreach ( self::history( $project_id ) as $row ) {
			if ( array_key_exists( $row->kind, $out ) && null === $out[ $row->kind ] ) {
				$out[ $row->kind ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Status of each gate kind ('draft' when never sent).
	 *
	 * @param array<string, object|null> $current From current().
	 * @return array<string, string>
	 */
	public static function states( array $current ) {
		$out = array();
		foreach ( $current as $kind => $row ) {
			$out[ $kind ] = $row ? (string) $row->status : 'draft';
		}
		return $out;
	}

	/**
	 * Project IDs with an approval waiting on the client.
	 *
	 * @param int[] $ids Project IDs.
	 * @return array<int, true>
	 */
	public static function pending_for( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$t   = Schema::table( 'approvals' );
		$out = array();
		// Only the latest row per project + kind counts.
		$rows = $wpdb->get_col( "SELECT a.project_id FROM {$t} a JOIN (SELECT MAX(id) AS id FROM {$t} WHERE project_id IN (" . implode( ',', $ids ) . ") GROUP BY project_id, kind, file_id) l ON l.id = a.id WHERE a.status = '" . self::IN_REVIEW . "'" ); // phpcs:ignore
		foreach ( (array) $rows as $pid ) {
			$out[ (int) $pid ] = true;
		}
		return $out;
	}

	/**
	 * Approvals waiting on the client (latest per project + kind), oldest
	 * request first.
	 *
	 * @param int[] $ids Project IDs.
	 * @return object[] Rows with project_id, kind, requested_at.
	 */
	public static function waiting( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$t = Schema::table( 'approvals' );
		$f = Schema::table( 'files' );
		// A proof whose file was deleted no longer waits on anyone.
		return (array) $wpdb->get_results( "SELECT a.*, f.name AS file_name FROM {$t} a JOIN (SELECT MAX(id) AS id FROM {$t} WHERE project_id IN (" . implode( ',', $ids ) . ") GROUP BY project_id, kind, file_id) l ON l.id = a.id LEFT JOIN {$f} f ON f.id = a.file_id WHERE a.status = '" . self::IN_REVIEW . "' AND (a.file_id = 0 OR f.deleted_at IS NULL) ORDER BY a.requested_at ASC" ); // phpcs:ignore
	}

	/**
	 * Send the scope or brief to the client for approval.
	 *
	 * @param object $project Project.
	 * @param string $kind    scope|brief.
	 * @param int    $user_id Staff user.
	 * @return int|\WP_Error New approval ID.
	 */
	public static function request( $project, $kind, $user_id ) {
		global $wpdb;
		if ( ! isset( self::gate_kinds()[ $kind ] ) ) {
			return new \WP_Error( 'blkrm_approval_kind', __( 'Unknown approval.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$snapshot = 'scope' === $kind ? (string) $project->scope : (string) $project->description;
		if ( '' === trim( wp_strip_all_tags( $snapshot ) ) ) {
			return new \WP_Error(
				'blkrm_approval_empty',
				'scope' === $kind
					? __( 'Write the scope of work first (Edit project in WP Admin).', 'blkrm-portal' )
					: __( 'Write the creative brief first (Edit project in WP Admin).', 'blkrm-portal' ),
				array( 'status' => 400 )
			);
		}
		$current = self::current( (int) $project->id );
		if ( $current[ $kind ] && self::IN_REVIEW === $current[ $kind ]->status ) {
			return new \WP_Error( 'blkrm_approval_open', __( 'This is already waiting for the client.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'approvals' ),
			array(
				'project_id'   => (int) $project->id,
				'kind'         => $kind,
				'status'       => self::IN_REVIEW,
				'snapshot'     => $snapshot,
				'requested_by' => (int) $user_id,
				'requested_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return $ok ? (int) $wpdb->insert_id : new \WP_Error( 'blkrm_db', __( 'Could not send for approval.', 'blkrm-portal' ) );
	}

	/**
	 * Approve or request changes.
	 *
	 * @param object $approval  Approval row.
	 * @param string $decision  approved|changes_requested.
	 * @param string $note      Note (required for changes).
	 * @param int    $user_id   Deciding user.
	 * @param bool   $on_behalf Staff recording the client's decision.
	 * @return true|\WP_Error
	 */
	public static function decide( $approval, $decision, $note, $user_id, $on_behalf ) {
		global $wpdb;
		if ( self::IN_REVIEW !== $approval->status ) {
			return new \WP_Error( 'blkrm_approval_closed', __( 'This approval was already decided.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		if ( ! in_array( $decision, array( self::APPROVED, self::CHANGES ), true ) ) {
			return new \WP_Error( 'blkrm_approval_decision', __( 'Choose approve or request changes.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$note = trim( sanitize_textarea_field( (string) $note ) );
		if ( self::CHANGES === $decision && '' === $note ) {
			// On a proof, open pinned comments say what to change.
			if ( self::PROOF !== $approval->kind || ! Comments::open_count( (int) $approval->file_id, (int) $approval->version_id ) ) {
				return new \WP_Error(
					'blkrm_approval_note',
					self::PROOF === $approval->kind ? __( 'Pin a comment or tell us what to change.', 'blkrm-portal' ) : __( 'Tell us what to change.', 'blkrm-portal' ),
					array( 'status' => 400 )
				);
			}
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'approvals' ),
			array(
				'status'     => $decision,
				'decided_by' => (int) $user_id,
				'decided_at' => gmdate( 'Y-m-d H:i:s' ),
				'on_behalf'  => $on_behalf ? 1 : 0,
				'note'       => $note,
			),
			array(
				'id'     => (int) $approval->id,
				'status' => self::IN_REVIEW,
			)
		);
		return true;
	}

	/**
	 * Proof rounds of one file, oldest first (R1, R2…), with names.
	 *
	 * @param int $file_id File.
	 * @return object[]
	 */
	public static function rounds( $file_id ) {
		global $wpdb;
		$t = Schema::table( 'approvals' );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT a.*, r.display_name AS requested_name, d.display_name AS decided_name FROM {$t} a LEFT JOIN {$wpdb->users} r ON r.ID = a.requested_by LEFT JOIN {$wpdb->users} d ON d.ID = a.decided_by WHERE a.kind = %s AND a.file_id = %d ORDER BY a.round ASC, a.id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::PROOF,
				$file_id
			)
		);
	}

	/**
	 * Latest proof round per file in a project.
	 *
	 * @param int $project_id Project.
	 * @return array<int, object> file_id => latest round.
	 */
	public static function latest_rounds( $project_id ) {
		global $wpdb;
		$t   = Schema::table( 'approvals' );
		$out = array();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE project_id = %d AND kind = %s ORDER BY id ASC", $project_id, self::PROOF ) ); // phpcs:ignore
		foreach ( $rows as $r ) {
			$out[ (int) $r->file_id ] = $r;
		}
		return $out;
	}

	/**
	 * Send a file version to the client as the next proof round.
	 *
	 * Rules: the file belongs to a project; nothing is already waiting on
	 * this file; and each round shows a different version from the round
	 * before it (upload the revision first).
	 *
	 * @param object $file       File.
	 * @param int    $version_id Version to send.
	 * @param int    $user_id    Staff user.
	 * @return int|\WP_Error New approval ID.
	 */
	public static function request_proof( $file, $version_id, $user_id ) {
		global $wpdb;
		if ( ! (int) $file->project_id ) {
			return new \WP_Error( 'blkrm_proof_project', __( 'Only project files can be sent as proofs.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$version = Files::version( (int) $version_id );
		if ( ! $version || (int) $version->file_id !== (int) $file->id ) {
			return new \WP_Error( 'blkrm_not_found', __( 'File version not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$rounds = self::rounds( (int) $file->id );
		$last   = $rounds ? end( $rounds ) : null;
		if ( $last && self::IN_REVIEW === $last->status ) {
			return new \WP_Error( 'blkrm_approval_open', __( 'This proof is already waiting for the client.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		if ( $last && (int) $last->version_id === (int) $version->id ) {
			return new \WP_Error( 'blkrm_proof_same', __( 'This version was already reviewed. Upload the revision as a new version first.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'approvals' ),
			array(
				'project_id'   => (int) $file->project_id,
				'kind'         => self::PROOF,
				'status'       => self::IN_REVIEW,
				'snapshot'     => (string) $file->name,
				'requested_by' => (int) $user_id,
				'requested_at' => gmdate( 'Y-m-d H:i:s' ),
				'file_id'      => (int) $file->id,
				'version_id'   => (int) $version->id,
				'round'        => $last ? (int) $last->round + 1 : 1,
			)
		);
		return $ok ? (int) $wpdb->insert_id : new \WP_Error( 'blkrm_db', __( 'Could not send the proof.', 'blkrm-portal' ) );
	}

	/**
	 * Human label for any approval row ("Scope of work", "Proof R2 · logo.pdf").
	 *
	 * @param object $row Approval.
	 * @return string
	 */
	public static function label( $row ) {
		if ( self::PROOF === $row->kind ) {
			$name = isset( $row->file_name ) && $row->file_name ? $row->file_name : (string) $row->snapshot;
			/* translators: 1: round number, 2: file name */
			return sprintf( __( 'Proof R%1$d · %2$s', 'blkrm-portal' ), (int) $row->round, $name );
		}
		return self::gate_kinds()[ $row->kind ] ?? (string) $row->kind;
	}

	/**
	 * Portal path where an approval is reviewed.
	 *
	 * @param object $row Approval.
	 * @return string Path for Router::url().
	 */
	public static function path( $row ) {
		if ( self::PROOF === $row->kind ) {
			return 'review/' . (int) $row->file_id;
		}
		return 'project/' . (int) $row->project_id;
	}
}
