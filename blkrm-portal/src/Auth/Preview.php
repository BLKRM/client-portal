<?php
/**
 * "Choose your view": a BLKRM staff member previews the portal as one
 * client's team sees it. While it's on, the portal treats them as a member
 * of that client (Access, Orgs::for_user), and every change is refused
 * (see Plugin::block_preview_writes), so nothing is saved by accident.
 *
 * Applies only to the signed-in staff member's own requests. Stored as user
 * meta, so it follows them across tabs until they switch back.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Auth;

use BLKRM\Portal\Data\Orgs;

defined( 'ABSPATH' ) || exit;

/**
 * Client-view preview for staff.
 */
final class Preview {

	const META      = 'blkrm_preview_org';
	const META_LAST = 'blkrm_preview_last_org';

	/**
	 * Cache of the current user's preview org (null = not computed).
	 *
	 * @var int|null
	 */
	private static $org = null;

	/**
	 * Whether the user really is staff, ignoring any preview.
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function is_real_staff( $user_id ) {
		return $user_id && user_can( (int) $user_id, Roles::CAP_MANAGE );
	}

	/**
	 * The client this user is previewing as, or 0.
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	public static function org( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || get_current_user_id() !== $user_id ) {
			return 0;
		}
		// WP-admin is always the real staff view.
		if ( is_admin() && ! wp_doing_ajax() ) {
			return 0;
		}
		if ( null === self::$org ) {
			self::$org = 0;
			$id        = (int) get_user_meta( $user_id, self::META, true );
			if ( $id && self::is_real_staff( $user_id ) ) {
				$org = Orgs::get( $id );
				if ( $org && 'active' === $org->status ) {
					self::$org = $id;
				}
			}
		}
		return self::$org;
	}

	/**
	 * Whether the current user is in client view.
	 *
	 * @return bool
	 */
	public static function active() {
		return self::org( get_current_user_id() ) > 0;
	}

	/**
	 * Switch view. 0 = BLKRM view.
	 *
	 * @param int $user_id User (must be real staff).
	 * @param int $org_id  Client, or 0.
	 * @return true|\WP_Error
	 */
	public static function set( $user_id, $org_id ) {
		$org_id = (int) $org_id;
		if ( ! self::is_real_staff( $user_id ) ) {
			return new \WP_Error( 'blkrm_forbidden', __( 'Only BLKRM staff can switch views.', 'blkrm-portal' ), array( 'status' => 403 ) );
		}
		if ( $org_id ) {
			$org = Orgs::get( $org_id );
			if ( ! $org || 'active' !== $org->status ) {
				return new \WP_Error( 'blkrm_bad_org', __( 'That client isn’t active.', 'blkrm-portal' ), array( 'status' => 400 ) );
			}
			update_user_meta( $user_id, self::META, $org_id );
			update_user_meta( $user_id, self::META_LAST, $org_id );
		} else {
			delete_user_meta( $user_id, self::META );
		}
		self::$org = null;
		Orgs::flush_cache();
		return true;
	}

	/**
	 * Client to preview when staff press "Client" without choosing one:
	 * the last one they previewed, else the first active client.
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	public static function default_org( $user_id ) {
		$last = (int) get_user_meta( (int) $user_id, self::META_LAST, true );
		$org  = $last ? Orgs::get( $last ) : null;
		if ( $org && 'active' === $org->status ) {
			return $last;
		}
		foreach ( Orgs::all() as $o ) {
			if ( 'active' === $o->status ) {
				return (int) $o->id;
			}
		}
		return 0;
	}

	/**
	 * Hook in: refuse changes while previewing.
	 */
	public static function register() {
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'block_writes' ), 10, 3 );
	}

	/**
	 * Refuse every portal change while in client view, except switching
	 * back, personal preferences (theme, board/grid) and asking for a
	 * download link (reading a file, as the client could).
	 *
	 * @param mixed            $result  Pre-dispatch result.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function block_writes( $result, $server, $request ) {
		if ( null !== $result || in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return $result;
		}
		$route = (string) $request->get_route();
		if ( 0 !== strpos( $route, '/blkrm/v1/' ) || 0 === strpos( $route, '/blkrm/v1/me/' ) || preg_match( '#^/blkrm/v1/files/\d+/download-link$#', $route ) ) {
			return $result;
		}
		if ( ! self::active() ) {
			return $result;
		}
		return new \WP_Error(
			'blkrm_preview',
			__( 'You’re in Client view, so nothing is saved. Switch to BLKRM view to make changes.', 'blkrm-portal' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Forget the cached value (tests, after set()).
	 */
	public static function reset_cache() {
		self::$org = null;
	}
}
