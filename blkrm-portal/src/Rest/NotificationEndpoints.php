<?php
/**
 * The bell, and email choices.
 *
 *   GET  /blkrm/v1/notifications?before_id=   newest 20 + unread count
 *   POST /blkrm/v1/notifications/<id>/read
 *   POST /blkrm/v1/notifications/read         mark all read
 *   GET  /blkrm/v1/me/notifications           email choices
 *   POST /blkrm/v1/me/notifications           {category: bool, ...}
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Rest;

use BLKRM\Portal\Data\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Notifications REST controller.
 */
final class NotificationEndpoints extends Controller {

	/**
	 * {@inheritDoc}
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			'/notifications',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_notes' ),
				'permission_callback' => array( $this, 'portal_user' ),
			)
		);
		register_rest_route(
			self::NS,
			'/notifications/read',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'read_all' ),
				'permission_callback' => array( $this, 'portal_user' ),
			)
		);
		register_rest_route(
			self::NS,
			'/notifications/(?P<id>\d+)/read',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'read_one' ),
				'permission_callback' => array( $this, 'portal_user' ),
			)
		);
		register_rest_route(
			self::NS,
			'/me/notifications',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_prefs' ),
					'permission_callback' => array( $this, 'portal_user' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_prefs' ),
					'permission_callback' => array( $this, 'portal_user' ),
				),
			)
		);
	}

	/**
	 * Newest notifications.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function list_notes( $request ) {
		$user_id = get_current_user_id();
		$rows    = Notifications::for_user( $user_id, 21, (int) $request['before_id'] );
		$more    = count( $rows ) > 20;
		$rows    = array_slice( $rows, 0, 20 );
		return $this->respond(
			array(
				'items'  => array_map( array( Notifications::class, 'out' ), $rows ),
				'unread' => Notifications::unread_count( $user_id ),
				'more'   => $more,
			)
		);
	}

	/**
	 * Mark one read.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function read_one( $request ) {
		$user_id = get_current_user_id();
		if ( ! Notifications::mark_read( $user_id, (int) $request['id'] ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Notification not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		return $this->respond( array( 'unread' => Notifications::unread_count( $user_id ) ) );
	}

	/**
	 * Mark all read.
	 *
	 * @return \WP_REST_Response
	 */
	public function read_all() {
		$user_id = get_current_user_id();
		Notifications::mark_all( $user_id );
		return $this->respond( array( 'unread' => 0 ) );
	}

	/**
	 * Email choices.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_prefs() {
		return $this->respond( array( 'prefs' => Notifications::prefs( get_current_user_id() ) ) );
	}

	/**
	 * Save email choices.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save_prefs( $request ) {
		$params = (array) $request->get_json_params();
		if ( ! $params ) {
			$params = (array) $request->get_body_params();
		}
		return $this->respond( array( 'prefs' => Notifications::save_prefs( get_current_user_id(), $params ) ) );
	}
}
