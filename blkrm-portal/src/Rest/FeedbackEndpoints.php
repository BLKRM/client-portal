<?php
/**
 * Feedback endpoints: pinned comments on file versions, and proof rounds.
 *
 *   GET    /blkrm/v1/files/<id>/comments?version_id=   threads on a version
 *   POST   /blkrm/v1/files/<id>/comments               {version_id, body, page?, x?, y?, parent_id?}
 *   POST   /blkrm/v1/comments/<id>                     {resolved: bool} staff or thread author
 *   DELETE /blkrm/v1/comments/<id>                     staff or author (soft delete)
 *   POST   /blkrm/v1/files/<id>/proofs                 staff: send a version as the next round {version_id}
 *
 * Decisions on a proof use the shared POST /blkrm/v1/approvals/<id>.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Rest;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Data\Approvals;
use BLKRM\Portal\Data\Comments;
use BLKRM\Portal\Data\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Feedback REST controller.
 */
final class FeedbackEndpoints extends Controller {

	/**
	 * {@inheritDoc}
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			'/files/(?P<id>\d+)/comments',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_comments' ),
					'permission_callback' => array( $this, 'portal_user' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'add_comment' ),
					'permission_callback' => array( $this, 'portal_user' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/comments/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update_comment' ),
					'permission_callback' => array( $this, 'portal_user' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_comment' ),
					'permission_callback' => array( $this, 'portal_user' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/files/(?P<id>\d+)/proofs',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'send_proof' ),
				'permission_callback' => array( $this, 'staff' ),
			)
		);
	}

	/**
	 * Threads on one version.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_comments( $request ) {
		$file = $this->file( (int) $request['id'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$version_id = (int) $request['version_id'] ? (int) $request['version_id'] : (int) $file->current_version_id;
		$version    = Files::version( $version_id );
		if ( ! $version || (int) $version->file_id !== (int) $file->id ) {
			return new \WP_Error( 'blkrm_not_found', __( 'File version not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		return $this->respond( $this->payload( $file, $version_id ) );
	}

	/**
	 * Add a comment or reply.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_comment( $request ) {
		$file = $this->file( (int) $request['id'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$version_id = (int) $request['version_id'];
		$new        = Comments::add(
			$file,
			$version_id,
			get_current_user_id(),
			array(
				'body'      => (string) $request['body'],
				'page'      => (int) $request['page'],
				'x'         => $request['x'],
				'y'         => $request['y'],
				'parent_id' => (int) $request['parent_id'],
			)
		);
		if ( is_wp_error( $new ) ) {
			return $this->respond( $new );
		}
		$this->audit( (int) $request['parent_id'] ? 'comment_replied' : 'comment_added', $file, $new, array( 'version_id' => $version_id ) );
		$out       = $this->payload( $file, $version_id );
		$out['id'] = $new;
		return $this->respond( $out, 201 );
	}

	/**
	 * Resolve or reopen a thread.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_comment( $request ) {
		$found = $this->comment( (int) $request['id'] );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		list( $comment, $file ) = $found;
		$user_id = get_current_user_id();
		if ( ! Comments::can_resolve( $comment, $user_id, Access::is_staff( $user_id ) ) ) {
			return new \WP_Error( 'blkrm_forbidden', __( 'Only BLKRM or whoever started this thread can resolve it.', 'blkrm-portal' ), array( 'status' => 403 ) );
		}
		$resolved = rest_sanitize_boolean( $request['resolved'] );
		$ok       = Comments::resolve( $comment, $user_id, $resolved );
		if ( is_wp_error( $ok ) ) {
			return $this->respond( $ok );
		}
		$this->audit( $resolved ? 'comment_resolved' : 'comment_reopened', $file, (int) $comment->id, array( 'version_id' => (int) $comment->version_id ) );
		return $this->respond( $this->payload( $file, (int) $comment->version_id ) );
	}

	/**
	 * Delete a comment.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_comment( $request ) {
		$found = $this->comment( (int) $request['id'] );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		list( $comment, $file ) = $found;
		$user_id = get_current_user_id();
		if ( ! Comments::can_delete( $comment, $user_id, Access::is_staff( $user_id ) ) ) {
			return new \WP_Error( 'blkrm_forbidden', __( 'You can only delete your own comments.', 'blkrm-portal' ), array( 'status' => 403 ) );
		}
		Comments::delete( $comment );
		$this->audit( 'comment_deleted', $file, (int) $comment->id, array( 'version_id' => (int) $comment->version_id ) );
		return $this->respond( $this->payload( $file, (int) $comment->version_id ) );
	}

	/**
	 * Send a version to the client as the next proof round.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send_proof( $request ) {
		$file = $this->file( (int) $request['id'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$version_id = (int) $request['version_id'] ? (int) $request['version_id'] : (int) $file->current_version_id;
		$version    = Files::version( $version_id );
		if ( $version && (int) $version->file_id === (int) $file->id && ! Files::preview_kind( $version->mime, $file->name ) ) {
			return new \WP_Error( 'blkrm_proof_type', __( 'Proofs need an image or a PDF so the client can pin comments.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$new = Approvals::request_proof( $file, $version_id, get_current_user_id() );
		if ( is_wp_error( $new ) ) {
			return $this->respond( $new );
		}
		$row = Approvals::get( $new );
		$this->audit(
			'proof_requested',
			$file,
			$new,
			array(
				'round'      => (int) $row->round,
				'version_id' => $version_id,
			),
			'approval'
		);
		return $this->respond(
			array(
				'id'     => $new,
				'round'  => (int) $row->round,
				'status' => Approvals::IN_REVIEW,
			),
			201
		);
	}

	/**
	 * Comments payload for the review page.
	 *
	 * @param object $file       File.
	 * @param int    $version_id Version.
	 * @return array
	 */
	private function payload( $file, $version_id ) {
		$user_id  = get_current_user_id();
		$is_staff = Access::is_staff( $user_id );
		$threads  = array();
		foreach ( Comments::threads( Comments::rows( (int) $file->id, $version_id ) ) as $t ) {
			$c       = $t['comment'];
			$replies = array();
			foreach ( $t['replies'] as $r ) {
				$replies[] = $this->comment_out( $r, $user_id, $is_staff );
			}
			$threads[] = array_merge(
				$this->comment_out( $c, $user_id, $is_staff ),
				array(
					'pin'         => $t['pin'],
					'page'        => (int) $c->page,
					'x'           => null === $c->x ? null : (float) $c->x,
					'y'           => null === $c->y ? null : (float) $c->y,
					'resolved'    => null !== $c->resolved_at,
					'resolved_by' => $c->resolved_at ? (string) $c->resolver_name : '',
					'can_resolve' => ! $c->deleted_at && Comments::can_resolve( $c, $user_id, $is_staff ),
					'replies'     => $replies,
				)
			);
		}
		return array(
			'version_id' => (int) $version_id,
			'threads'    => $threads,
			'open'       => Comments::open_count( (int) $file->id, $version_id ),
		);
	}

	/**
	 * One comment as JSON.
	 *
	 * @param object $c        Row.
	 * @param int    $user_id  Viewer.
	 * @param bool   $is_staff Viewer is staff.
	 * @return array
	 */
	private function comment_out( $c, $user_id, $is_staff ) {
		$deleted = null !== $c->deleted_at;
		return array(
			'id'         => (int) $c->id,
			'author'     => $deleted ? '' : (string) $c->author_name,
			'mine'       => (int) $c->user_id === (int) $user_id,
			'staff'      => ! $deleted && Access::is_staff( (int) $c->user_id ),
			'body'       => $deleted ? '' : (string) $c->body,
			'deleted'    => $deleted,
			'created_at' => mysql2date( 'c', $c->created_at . ' +0000' ),
			'when'       => mysql2date( 'M j, g:i a', get_date_from_gmt( $c->created_at ) ),
			'can_delete' => ! $deleted && Comments::can_delete( $c, $user_id, $is_staff ),
		);
	}

	/**
	 * Load a project file the current user can see, or 404.
	 *
	 * @param int $id File ID.
	 * @return object|\WP_Error
	 */
	private function file( $id ) {
		$file = Files::get( $id );
		if ( ! $file || $file->deleted_at || ! (int) $file->project_id || ! Access::can_view_project( get_current_user_id(), (int) $file->project_id ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'File not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		return $file;
	}

	/**
	 * Load a comment and its file, or 404.
	 *
	 * @param int $id Comment ID.
	 * @return array{0: object, 1: object}|\WP_Error
	 */
	private function comment( $id ) {
		$comment = Comments::get( $id );
		if ( ! $comment || $comment->deleted_at ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Comment not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$file = $this->file( (int) $comment->file_id );
		if ( is_wp_error( $file ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Comment not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		return array( $comment, $file );
	}

	/**
	 * Audit a feedback event.
	 *
	 * @param string $action  Action.
	 * @param object $file    File.
	 * @param int    $obj_id  Object ID.
	 * @param array  $details Details.
	 * @param string $type    Object type.
	 */
	private function audit( $action, $file, $obj_id, array $details = array(), $type = 'comment' ) {
		AuditLog::record(
			$action,
			array(
				'org_id'      => (int) $file->org_id,
				'project_id'  => (int) $file->project_id,
				'object_type' => $type,
				'object_id'   => (int) $obj_id,
				'details'     => array_merge( array( 'name' => (string) $file->name, 'file_id' => (int) $file->id ), $details ),
			)
		);
	}
}
