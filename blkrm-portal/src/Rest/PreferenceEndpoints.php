<?php
/**
 * Per-user preferences (light/dark theme for now).
 *
 *   POST /blkrm/v1/me/preferences  {theme: light|dark|system, projects_view: board|grid}
 *   POST /blkrm/v1/me/view         {org_id}  Staff: preview as a client (0 = BLKRM view)
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Rest;

use BLKRM\Portal\Auth\Preview;

defined( 'ABSPATH' ) || exit;

/**
 * Preferences REST controller.
 */
final class PreferenceEndpoints extends Controller {

	const META_THEME = 'blkrm_portal_theme';
	const META_VIEW  = 'blkrm_portal_projects_view';

	/**
	 * {@inheritDoc}
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			'/me/view',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'view' ),
				'permission_callback' => array( $this, 'real_staff' ),
				'args'                => array(
					'org_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/me/preferences',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $this, 'portal_user' ),
				'args'                => array(
					'theme' => array(
						'type' => 'string',
						'enum' => array( 'light', 'dark', 'system' ),
					),
					'projects_view' => array(
						'type' => 'string',
						'enum' => array( 'board', 'grid' ),
					),
				),
			)
		);
	}

	/**
	 * Switch between BLKRM view and a client's view.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function view( $request ) {
		$user_id = get_current_user_id();
		$org_id  = (int) $request['org_id'];
		if ( $org_id < 0 ) {
			$org_id = Preview::default_org( $user_id );
		}
		$result = Preview::set( $user_id, $org_id );
		if ( is_wp_error( $result ) ) {
			return $this->respond( $result );
		}
		return $this->respond( array( 'org_id' => $org_id ) );
	}

	/**
	 * Permission: really staff (also while previewing).
	 *
	 * @return bool
	 */
	public function real_staff() {
		return Preview::is_real_staff( get_current_user_id() );
	}

	/**
	 * Current user's theme.
	 *
	 * @param int $user_id User ID.
	 * @return string light|dark|system
	 */
	public static function theme( $user_id ) {
		$theme = (string) get_user_meta( $user_id, self::META_THEME, true );
		return in_array( $theme, array( 'light', 'dark' ), true ) ? $theme : 'system';
	}

	/**
	 * Current user's Projects view.
	 *
	 * @param int $user_id User ID.
	 * @return string board|grid
	 */
	public static function projects_view( $user_id ) {
		return 'grid' === get_user_meta( $user_id, self::META_VIEW, true ) ? 'grid' : 'board';
	}

	/**
	 * Save.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save( $request ) {
		if ( null !== $request['theme'] ) {
			update_user_meta( get_current_user_id(), self::META_THEME, $request['theme'] );
		}
		if ( null !== $request['projects_view'] ) {
			update_user_meta( get_current_user_id(), self::META_VIEW, $request['projects_view'] );
		}
		return rest_ensure_response(
			array(
				'theme'         => self::theme( get_current_user_id() ),
				'projects_view' => self::projects_view( get_current_user_id() ),
			)
		);
	}
}
