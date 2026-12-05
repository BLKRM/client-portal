<?php
/**
 * Resources (staff manage; clients open them through the portal route).
 *
 *   POST   /blkrm/v1/resources        {kind, title, description, format, url, meta, org_id, published}  staff
 *   POST   /blkrm/v1/resources/{id}   same fields                                                       staff
 *   DELETE /blkrm/v1/resources/{id}                                                                     staff
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Rest;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Data\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * Resource REST controller.
 */
final class ResourceEndpoints extends Controller {

	const FIELDS = array( 'kind', 'title', 'description', 'format', 'url', 'meta', 'org_id', 'published' );

	/**
	 * {@inheritDoc}
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			'/resources',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'staff' ),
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
			'/resources/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'staff' ),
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
	 * Create.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( $request ) {
		$id = Resources::save( $this->fields( $request ), get_current_user_id() );
		if ( is_wp_error( $id ) ) {
			return $this->respond( $id );
		}
		$r = Resources::get( $id );
		$this->audit( 'resource_added', $r );
		return $this->respond( $this->out( $r ), 201 );
	}

	/**
	 * Update (all fields are sent by the edit form).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( $request ) {
		$before = Resources::get( (int) $request['id'] );
		if ( ! $before ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Resource not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		// Fields not sent keep their value (e.g. a publish toggle alone).
		$data = array_merge( (array) $before, $this->fields( $request ) );
		$id   = Resources::save( $data, get_current_user_id(), (int) $before->id );
		if ( is_wp_error( $id ) ) {
			return $this->respond( $id );
		}
		$r = Resources::get( $id );
		$this->audit( 'resource_updated', $r );
		return $this->respond( $this->out( $r ) );
	}

	/**
	 * Delete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( $request ) {
		$r = Resources::get( (int) $request['id'] );
		if ( ! $r ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Resource not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		Resources::delete( (int) $r->id );
		$this->audit( 'resource_deleted', $r );
		return $this->respond( array( 'deleted' => true ) );
	}

	/**
	 * Fields present in the request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private function fields( $request ) {
		$data = array();
		foreach ( self::FIELDS as $field ) {
			if ( $request->has_param( $field ) ) {
				$data[ $field ] = $request[ $field ];
			}
		}
		return $data;
	}

	/**
	 * Resource as JSON.
	 *
	 * @param object $r Row.
	 * @return array
	 */
	private function out( $r ) {
		return array(
			'id'        => (int) $r->id,
			'title'     => (string) $r->title,
			'kind'      => (string) $r->kind,
			'format'    => (string) $r->format,
			'org_id'    => (int) $r->org_id,
			'published' => (bool) $r->published,
		);
	}

	/**
	 * Audit (staff-only: these never show in a client's activity).
	 *
	 * @param string $action Action.
	 * @param object $r      Row.
	 */
	private function audit( $action, $r ) {
		AuditLog::record(
			$action,
			array(
				'org_id'      => 0,
				'object_type' => 'resource',
				'object_id'   => (int) $r->id,
				'details'     => array(
					'name'     => (string) $r->title,
					'audience' => (int) $r->org_id,
				),
			)
		);
	}
}
