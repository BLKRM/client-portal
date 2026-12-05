<?php
/**
 * Project requests.
 *
 *   POST   /blkrm/v1/requests                     {form fields}            client: start a draft
 *   POST   /blkrm/v1/requests/{id}                {form fields}            client: save the draft / changes
 *   POST   /blkrm/v1/requests/{id}/submit         {form fields?}           client: send to BLKRM
 *   DELETE /blkrm/v1/requests/{id}                                         client: delete a draft
 *   POST   /blkrm/v1/requests/{id}/decide         {action, message, name?, types?, due_date?, scope?}  staff
 *   DELETE /blkrm/v1/requests/{id}/files/{file_id}                         client while editable
 *
 * Form fields: title, types[], overview, goal, audience, deliverables[{item,size,material,qty}],
 * target_date, key_dates[{label,date}], budget, direction.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Rest;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Data\Files;
use BLKRM\Portal\Data\Requests;

defined( 'ABSPATH' ) || exit;

/**
 * Request REST controller.
 */
final class RequestEndpoints extends Controller {

	const FIELDS = array( 'title', 'types', 'overview', 'goal', 'audience', 'deliverables', 'target_date', 'key_dates', 'budget', 'direction' );

	/**
	 * {@inheritDoc}
	 */
	public function routes() {
		$id = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
			),
		);
		register_rest_route(
			self::NS,
			'/requests',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'client' ),
			)
		);
		register_rest_route(
			self::NS,
			'/requests/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'client' ),
					'args'                => $id,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'client' ),
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/requests/(?P<id>\d+)/submit',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'submit' ),
				'permission_callback' => array( $this, 'client' ),
				'args'                => $id,
			)
		);
		register_rest_route(
			self::NS,
			'/requests/(?P<id>\d+)/decide',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'decide' ),
				'permission_callback' => array( $this, 'staff' ),
				'args'                => $id + array(
					'action' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'accept', 'changes', 'decline' ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/requests/(?P<id>\d+)/files/(?P<file_id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'delete_file' ),
				'permission_callback' => array( $this, 'client' ),
				'args'                => $id,
			)
		);
	}

	/**
	 * Permission callback: a client user with a workspace.
	 *
	 * @return bool
	 */
	public function client() {
		$user_id = get_current_user_id();
		return Access::can_access_portal( $user_id ) && ! Access::is_staff( $user_id ) && Access::org_id( $user_id ) > 0;
	}

	/**
	 * Start a draft.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( $request ) {
		$user_id = get_current_user_id();
		$id      = Requests::create( $user_id, Access::org_id( $user_id ), $this->form( $request ) );
		if ( is_wp_error( $id ) ) {
			return $this->respond( $id );
		}
		return $this->respond( $this->out( Requests::get( $id ) ), 201 );
	}

	/**
	 * Save the form.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( $request ) {
		$r = $this->editable( $request );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		Requests::update( $r, $this->form( $request ) );
		return $this->respond( $this->out( Requests::get( (int) $r->id ) ) );
	}

	/**
	 * Send to BLKRM.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function submit( $request ) {
		$user_id = get_current_user_id();
		$r       = $this->editable( $request );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$form = $this->form( $request );
		if ( $form ) {
			Requests::update( $r, $form );
			$r = Requests::get( (int) $r->id );
		}
		$was    = $r->status;
		$status = Requests::submit( $r, $user_id );
		if ( is_wp_error( $status ) ) {
			return $this->respond( $status );
		}
		$after = Requests::get( (int) $r->id );
		$kind  = Requests::DRAFT === $was ? 'submitted' : 'resubmitted';
		$this->audit( 'request_' . $kind, $after );
		Requests::notify( $after, $kind );
		return $this->respond( $this->out( $after ) );
	}

	/**
	 * Delete a draft.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( $request ) {
		$r = $this->editable( $request );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( Requests::DRAFT !== $r->status ) {
			return new \WP_Error( 'blkrm_request_state', __( 'Only drafts can be deleted.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		Requests::delete_draft( $r );
		return $this->respond( array( 'deleted' => true ) );
	}

	/**
	 * Remove an attached file while the request is editable.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_file( $request ) {
		$r = $this->editable( $request );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$file = Files::get( (int) $request['file_id'] );
		if ( ! $file || (int) $file->request_id !== (int) $r->id ) {
			return new \WP_Error( 'blkrm_not_found', __( 'File not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		Files::soft_delete( (int) $file->id );
		return $this->respond( array( 'deleted' => true ) );
	}

	/**
	 * Staff decision: accept (creates the project), request changes, decline.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function decide( $request ) {
		$user_id = get_current_user_id();
		$r       = Requests::get( (int) $request['id'] );
		if ( ! $r || ! Requests::can_view( $user_id, $r ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Request not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$message = (string) $request['message'];
		$action  = (string) $request['action'];
		if ( 'accept' === $action ) {
			$edits = array( 'message' => $message );
			foreach ( array( 'name', 'types', 'due_date', 'scope' ) as $field ) {
				if ( $request->has_param( $field ) ) {
					$edits[ $field ] = $request[ $field ];
				}
			}
			$result = Requests::accept( $r, $edits, $user_id );
			$kind   = 'accepted';
		} else {
			$kind   = 'decline' === $action ? 'declined' : 'changes';
			$result = Requests::respond( $r, $kind, $message, $user_id );
		}
		if ( is_wp_error( $result ) ) {
			return $this->respond( $result );
		}
		$after = Requests::get( (int) $r->id );
		$this->audit( 'request_' . $kind, $after );
		Requests::notify( $after, $kind, trim( sanitize_textarea_field( $message ) ) );
		return $this->respond( $this->out( $after ) );
	}

	/**
	 * Load a request the current client may edit (404 otherwise).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return object|\WP_Error
	 */
	private function editable( $request ) {
		$user_id = get_current_user_id();
		$r       = Requests::get( (int) $request['id'] );
		if ( ! $r || ! Requests::can_view( $user_id, $r ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Request not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		if ( ! Requests::can_edit( $user_id, $r ) ) {
			return new \WP_Error( 'blkrm_request_state', __( 'This request can’t be changed now.', 'blkrm-portal' ), array( 'status' => 409 ) );
		}
		return $r;
	}

	/**
	 * Form fields present in the request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private function form( $request ) {
		$data = array();
		foreach ( self::FIELDS as $field ) {
			if ( $request->has_param( $field ) ) {
				$data[ $field ] = $request[ $field ];
			}
		}
		return $data;
	}

	/**
	 * Request as JSON.
	 *
	 * @param object $r Row.
	 * @return array
	 */
	private function out( $r ) {
		return array(
			'id'         => (int) $r->id,
			'status'     => (string) $r->status,
			'title'      => (string) $r->title,
			'project_id' => (int) $r->project_id,
		);
	}

	/**
	 * Audit a request event.
	 *
	 * @param string $action Action.
	 * @param object $r      Row.
	 */
	private function audit( $action, $r ) {
		AuditLog::record(
			$action,
			array(
				'org_id'      => (int) $r->org_id,
				'project_id'  => (int) $r->project_id,
				'object_type' => 'request',
				'object_id'   => (int) $r->id,
				'details'     => array( 'name' => (string) $r->title ),
			)
		);
	}
}
