<?php
/**
 * To-dos.
 *
 *   POST   /blkrm/v1/todos        {project_id, title, notes?, assignee_id?, due_date?, visible_to_client?}  staff
 *   POST   /blkrm/v1/todos/{id}   staff: any field; client: {status} on their team's to-dos only
 *   DELETE /blkrm/v1/todos/{id}                                                                              staff
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Rest;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Data\Todos;

defined( 'ABSPATH' ) || exit;

/**
 * To-do REST controller.
 */
final class TodoEndpoints extends Controller {

	/**
	 * {@inheritDoc}
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			'/todos',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'staff' ),
				'args'                => array(
					'project_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'title'      => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		$id = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
			),
		);
		register_rest_route(
			self::NS,
			'/todos/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'portal_user' ),
					'args'                => $id,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'staff' ),
					'args'                => $id,
				),
			)
		);
	}

	/**
	 * Create a to-do.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( $request ) {
		$project = Projects::get( (int) $request['project_id'] );
		if ( ! $project ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Project not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$data = array();
		foreach ( array( 'title', 'notes', 'assignee_id', 'due_date', 'visible_to_client' ) as $field ) {
			if ( $request->has_param( $field ) ) {
				$data[ $field ] = $request[ $field ];
			}
		}
		$new = Todos::create( $project, $data, get_current_user_id() );
		if ( is_wp_error( $new ) ) {
			return $this->respond( $new );
		}
		$todo = Todos::get( $new );
		$this->audit( 'todo_added', $todo );
		return $this->respond( $this->out( $todo ), 201 );
	}

	/**
	 * Update a to-do. Clients may only tick / untick their team's to-dos.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( $request ) {
		$user_id = get_current_user_id();
		$todo    = Todos::get( (int) $request['id'] );
		// Same answer for "missing" and "not yours", so IDs can't be probed.
		if ( ! $todo || ! Todos::can_view( $user_id, $todo ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'To-do not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$staff  = Access::is_staff( $user_id );
		$fields = $staff ? array( 'title', 'notes', 'assignee_id', 'due_date', 'visible_to_client', 'status' ) : array( 'status' );
		$data   = array();
		foreach ( $fields as $field ) {
			if ( $request->has_param( $field ) ) {
				$data[ $field ] = $request[ $field ];
			}
		}
		if ( ! $staff && ! Todos::can_complete( $user_id, $todo ) ) {
			return new \WP_Error( 'blkrm_forbidden', __( 'You can’t change this to-do.', 'blkrm-portal' ), array( 'status' => 403 ) );
		}
		if ( isset( $data['status'] ) && ! in_array( $data['status'], array( Todos::OPEN, Todos::DONE ), true ) ) {
			return new \WP_Error( 'blkrm_todo_status', __( 'Unknown status.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$ok = Todos::update( $todo, $data, $user_id );
		if ( is_wp_error( $ok ) ) {
			return $this->respond( $ok );
		}
		$after = Todos::get( (int) $todo->id );
		if ( $after->status !== $todo->status ) {
			$this->audit( Todos::DONE === $after->status ? 'todo_done' : 'todo_reopened', $after );
		} elseif ( (int) $after->visible_to_client !== (int) $todo->visible_to_client && count( $data ) === 1 ) {
			$this->audit( $after->visible_to_client ? 'todo_shared' : 'todo_hidden', $after, true );
		} elseif ( $data ) {
			$this->audit( 'todo_updated', $after );
		}
		return $this->respond( $this->out( $after ) );
	}

	/**
	 * Delete a to-do.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( $request ) {
		$todo = Todos::get( (int) $request['id'] );
		if ( ! $todo ) {
			return new \WP_Error( 'blkrm_not_found', __( 'To-do not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		Todos::delete( (int) $todo->id );
		$this->audit( 'todo_deleted', $todo );
		return $this->respond( array( 'deleted' => true ) );
	}

	/**
	 * To-do as JSON.
	 *
	 * @param object $t Row.
	 * @return array
	 */
	private function out( $t ) {
		return array(
			'id'                => (int) $t->id,
			'project_id'        => (int) $t->project_id,
			'title'             => (string) $t->title,
			'notes'             => (string) $t->notes,
			'assignee_id'       => (int) $t->assignee_id,
			'for_client'        => (bool) $t->for_client,
			'visible_to_client' => (bool) $t->visible_to_client,
			'due_date'          => $t->due_date,
			'status'            => (string) $t->status,
		);
	}

	/**
	 * Audit a to-do event. "visible" records whether the client could see the
	 * to-do, so a client's activity feed never shows internal work.
	 *
	 * @param string $action   Action.
	 * @param object $todo     Row.
	 * @param bool   $internal Staff-only event even if the to-do is shared.
	 */
	private function audit( $action, $todo, $internal = false ) {
		AuditLog::record(
			$action,
			array(
				'org_id'      => (int) $todo->org_id,
				'project_id'  => (int) $todo->project_id,
				'object_type' => 'todo',
				'object_id'   => (int) $todo->id,
				'details'     => array(
					'name'    => (string) $todo->title,
					'visible' => ! $internal && Todos::client_visible( $todo ),
				),
			)
		);
	}
}
