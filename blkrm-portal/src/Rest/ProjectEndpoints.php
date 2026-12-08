<?php
/**
 * Projects board, milestones, phase dates and Scope + Brief approvals.
 *
 *   POST   /blkrm/v1/projects                   {name, org_id, ...} staff (create)
 *   POST   /blkrm/v1/projects/{id}              {name, org_id, ...} staff (edit)
 *   POST   /blkrm/v1/projects/{id}/stage        {stage}             staff (enforces the gate)
 *   POST   /blkrm/v1/projects/{id}/milestones   {name, due_date}    staff
 *   POST   /blkrm/v1/milestones/{id}            {name?, due_date?, status?}  staff
 *   DELETE /blkrm/v1/milestones/{id}                                staff
 *   POST   /blkrm/v1/projects/{id}/phases       {phases: {stage: {start, end}}}  staff
 *   POST   /blkrm/v1/projects/{id}/approvals    {kind}              staff (send for approval)
 *   POST   /blkrm/v1/approvals/{id}             {decision, note}    anyone on the client's team, or staff on behalf
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Rest;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Data\Approvals;
use BLKRM\Portal\Data\Milestones;
use BLKRM\Portal\Data\Phases;
use BLKRM\Portal\Data\Projects;

defined( 'ABSPATH' ) || exit;

/**
 * Project REST controller.
 */
final class ProjectEndpoints extends Controller {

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

		$fields = array(
			'name'         => array( 'type' => 'string', 'required' => true ),
			'org_id'       => array( 'type' => 'integer', 'required' => true ),
			'stage'        => array( 'type' => 'string', 'default' => 'discovery', 'enum' => array_keys( Projects::stages() ) ),
			'types'        => array( 'type' => 'array', 'default' => array(), 'items' => array( 'type' => 'string' ) ),
			'start_date'   => array( 'type' => 'string', 'default' => '' ),
			'due_date'     => array( 'type' => 'string', 'default' => '' ),
			'lead_user_id' => array( 'type' => 'integer', 'default' => 0 ),
			'scope'        => array( 'type' => 'string', 'default' => '' ),
			'description'  => array( 'type' => 'string', 'default' => '' ),
		);
		register_rest_route(
			self::NS,
			'/projects',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save_project' ),
				'permission_callback' => array( $this, 'staff' ),
				'args'                => $fields,
			)
		);
		register_rest_route(
			self::NS,
			'/projects/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save_project' ),
				'permission_callback' => array( $this, 'staff' ),
				'args'                => $id + $fields,
			)
		);
		register_rest_route(
			self::NS,
			'/projects/(?P<id>\d+)/stage',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'move' ),
				'permission_callback' => array( $this, 'staff' ),
				'args'                => $id + array(
					'stage' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array_keys( Projects::stages() ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/projects/(?P<id>\d+)/milestones',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'add_milestone' ),
				'permission_callback' => array( $this, 'staff' ),
				'args'                => $id,
			)
		);
		register_rest_route(
			self::NS,
			'/milestones/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update_milestone' ),
					'permission_callback' => array( $this, 'staff' ),
					'args'                => $id,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_milestone' ),
					'permission_callback' => array( $this, 'staff' ),
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/projects/(?P<id>\d+)/phases',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save_phases' ),
				'permission_callback' => array( $this, 'staff' ),
				'args'                => $id + array(
					'phases' => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/projects/(?P<id>\d+)/approvals',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'request_approval' ),
				'permission_callback' => array( $this, 'staff' ),
				'args'                => $id + array(
					'kind' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array_keys( Approvals::gate_kinds() ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/approvals/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'decide' ),
				'permission_callback' => array( $this, 'portal_user' ),
				'args'                => $id + array(
					'decision' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( Approvals::APPROVED, Approvals::CHANGES ),
					),
					'note'     => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * Create or edit a project.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_project( $request ) {
		$id   = (int) $request['id'];
		$data = array(
			'name'         => sanitize_text_field( (string) $request['name'] ),
			'org_id'       => (int) $request['org_id'],
			'stage'        => (string) $request['stage'],
			'types'        => array_map( 'sanitize_key', (array) $request['types'] ),
			'start_date'   => sanitize_text_field( (string) $request['start_date'] ),
			'due_date'     => sanitize_text_field( (string) $request['due_date'] ),
			'lead_user_id' => (int) $request['lead_user_id'],
			'scope'        => (string) $request['scope'],
			'description'  => (string) $request['description'],
		);
		if ( $data['start_date'] && $data['due_date'] && $data['due_date'] < $data['start_date'] ) {
			return $this->respond( new \WP_Error( 'blkrm_project_dates', __( 'The due date is before the start date.', 'blkrm-portal' ), array( 'status' => 400 ) ) );
		}
		$result = Projects::save_logged( $data, $id ? $id : null );
		if ( is_wp_error( $result ) ) {
			return $this->respond( $result );
		}
		return $this->respond(
			array(
				'id'  => $result,
				'url' => \BLKRM\Portal\Portal\Router::url( 'project/' . $result ),
			)
		);
	}

	/**
	 * Move a project to another stage.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function move( $request ) {
		$result = Projects::move( (int) $request['id'], (string) $request['stage'], get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $this->respond( $result );
		}
		return $this->respond(
			array(
				'id'    => (int) $result->id,
				'stage' => $result->stage,
			)
		);
	}

	/**
	 * Add a milestone.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_milestone( $request ) {
		$project = $this->project( (int) $request['id'] );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		$new = Milestones::create( (int) $project->id, array( 'name' => $request['name'], 'due_date' => $request['due_date'] ) );
		if ( is_wp_error( $new ) ) {
			return $this->respond( $new );
		}
		$this->audit( 'milestone_added', $project, 'milestone', $new, array( 'name' => (string) $request['name'] ) );
		return $this->respond( $this->milestone_out( Milestones::get( $new ) ), 201 );
	}

	/**
	 * Update a milestone (rename, re-date, mark done / not done).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_milestone( $request ) {
		$m = Milestones::get( (int) $request['id'] );
		if ( ! $m ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Milestone not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$project = $this->project( (int) $m->project_id );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		$data = array();
		foreach ( array( 'name', 'due_date', 'status' ) as $field ) {
			if ( $request->has_param( $field ) ) {
				$data[ $field ] = (string) $request[ $field ];
			}
		}
		$ok = Milestones::update( (int) $m->id, $data );
		if ( is_wp_error( $ok ) ) {
			return $this->respond( $ok );
		}
		$after = Milestones::get( (int) $m->id );
		$this->audit( isset( $data['status'] ) && $after->status !== $m->status ? ( Milestones::DONE === $after->status ? 'milestone_done' : 'milestone_reopened' ) : 'milestone_updated', $project, 'milestone', (int) $m->id, array( 'name' => $after->name ) );
		return $this->respond( $this->milestone_out( $after ) );
	}

	/**
	 * Delete a milestone.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_milestone( $request ) {
		$m = Milestones::get( (int) $request['id'] );
		if ( ! $m ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Milestone not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$project = $this->project( (int) $m->project_id );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		Milestones::delete( (int) $m->id );
		$this->audit( 'milestone_deleted', $project, 'milestone', (int) $m->id, array( 'name' => $m->name ) );
		return $this->respond( array( 'deleted' => true ) );
	}

	/**
	 * Save phase dates.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_phases( $request ) {
		$project = $this->project( (int) $request['id'] );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		$ok = Phases::save( (int) $project->id, (array) $request['phases'] );
		if ( is_wp_error( $ok ) ) {
			return $this->respond( $ok );
		}
		$this->audit( 'phases_updated', $project, 'project', (int) $project->id );
		return $this->respond( array( 'phases' => Phases::for_project( (int) $project->id ) ) );
	}

	/**
	 * Send the scope or brief for approval.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function request_approval( $request ) {
		$project = $this->project( (int) $request['id'] );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		$new = Approvals::request( $project, (string) $request['kind'], get_current_user_id() );
		if ( is_wp_error( $new ) ) {
			return $this->respond( $new );
		}
		$this->audit( 'approval_requested', $project, 'approval', $new, array( 'kind' => (string) $request['kind'] ) );
		return $this->respond( array( 'id' => $new, 'status' => Approvals::IN_REVIEW ), 201 );
	}

	/**
	 * Approve or request changes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function decide( $request ) {
		$user_id  = get_current_user_id();
		$approval = Approvals::get( (int) $request['id'] );
		// Same answer for "missing" and "not yours", so IDs can't be probed.
		if ( ! $approval || ! Access::can_view_project( $user_id, (int) $approval->project_id ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Approval not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		if ( ! Access::can_approve( $user_id, (int) $approval->project_id ) ) {
			return new \WP_Error( 'blkrm_forbidden', __( 'You can\'t approve this.', 'blkrm-portal' ), array( 'status' => 403 ) );
		}
		$proof = Approvals::PROOF === $approval->kind;
		if ( $proof ) {
			$file = \BLKRM\Portal\Data\Files::get( (int) $approval->file_id );
			if ( ! $file || $file->deleted_at ) {
				return new \WP_Error( 'blkrm_not_found', __( 'This proof’s file was deleted.', 'blkrm-portal' ), array( 'status' => 404 ) );
			}
		}
		$on_behalf = Access::is_staff( $user_id );
		$ok        = Approvals::decide( $approval, (string) $request['decision'], (string) $request['note'], $user_id, $on_behalf );
		if ( is_wp_error( $ok ) ) {
			return $this->respond( $ok );
		}
		$project = Projects::get( (int) $approval->project_id );
		$details = array(
			'kind'      => $approval->kind,
			'on_behalf' => $on_behalf,
		);
		if ( $proof ) {
			$details['name']    = (string) $file->name;
			$details['file_id'] = (int) $file->id;
			$details['round']   = (int) $approval->round;
		}
		$this->audit(
			( $proof ? 'proof_' : 'approval_' ) . ( Approvals::APPROVED === $request['decision'] ? 'approved' : 'changes_requested' ),
			$project,
			'approval',
			(int) $approval->id,
			$details
		);
		return $this->respond( array( 'status' => (string) $request['decision'] ) );
	}

	/**
	 * Load a project or 404.
	 *
	 * @param int $id Project ID.
	 * @return object|\WP_Error
	 */
	private function project( $id ) {
		$project = Projects::get( $id );
		if ( ! $project ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Project not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		return $project;
	}

	/**
	 * Milestone as JSON.
	 *
	 * @param object $m Row.
	 * @return array
	 */
	private function milestone_out( $m ) {
		return array(
			'id'       => (int) $m->id,
			'name'     => (string) $m->name,
			'due_date' => $m->due_date,
			'status'   => (string) $m->status,
		);
	}

	/**
	 * Audit a project event.
	 *
	 * @param string $action  Action.
	 * @param object $project Project.
	 * @param string $type    Object type.
	 * @param int    $obj_id  Object ID.
	 * @param array  $details Details.
	 */
	private function audit( $action, $project, $type, $obj_id, array $details = array() ) {
		AuditLog::record(
			$action,
			array(
				'org_id'      => (int) $project->org_id,
				'project_id'  => (int) $project->id,
				'object_type' => $type,
				'object_id'   => (int) $obj_id,
				'details'     => $details,
			)
		);
	}
}
