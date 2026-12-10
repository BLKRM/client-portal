<?php
/**
 * Invites and password resets, inside the portal (no wp-login.php).
 *
 * Both use WordPress's own reset keys (get_password_reset_key /
 * check_password_reset_key), so keys are hashed, single-use and expire.
 * A reset link lasts 24 hours; an invite link lasts 7 days.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Auth;

use BLKRM\Portal\Portal\Mailer;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

/**
 * Passwords + invites.
 */
final class Passwords {

	const INVITE_META = 'blkrm_invite_pending';
	const INVITE_TTL  = WEEK_IN_SECONDS;

	/**
	 * Portal link that sets a password with a fresh key.
	 *
	 * @param \WP_User $user   User.
	 * @param bool     $invite Invite wording on the page.
	 * @return string|\WP_Error
	 */
	public static function link( $user, $invite = false ) {
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$args = array(
			'key'   => $key,
			'login' => rawurlencode( $user->user_login ),
		);
		if ( $invite ) {
			$args['invite'] = 1;
		}
		return add_query_arg( $args, Router::url( 'reset' ) );
	}

	/**
	 * Email a reset link.
	 *
	 * @param \WP_User $user User.
	 * @return bool
	 */
	public static function send_reset( $user ) {
		$url = self::link( $user );
		if ( is_wp_error( $url ) ) {
			return false;
		}
		return Mailer::send(
			$user->user_email,
			__( 'Reset your BLKRM portal password', 'blkrm-portal' ),
			array(
				'heading' => __( 'Reset your password', 'blkrm-portal' ),
				'lines'   => array(
					__( 'We got a request to reset the password for your BLKRM client portal account.', 'blkrm-portal' ),
					__( 'Choose a new password with the button below. The link works for 24 hours.', 'blkrm-portal' ),
				),
				'button'  => __( 'Reset password', 'blkrm-portal' ),
				'url'     => $url,
				'after'   => array( __( 'Didn’t ask for this? You can ignore this email. Your password stays the same.', 'blkrm-portal' ) ),
			)
		);
	}

	/**
	 * Invite someone to create their password.
	 *
	 * @param \WP_User $user     User.
	 * @param string   $org_name Client name, '' for BLKRM team.
	 * @return bool
	 */
	public static function send_invite( $user, $org_name = '' ) {
		update_user_meta( $user->ID, self::INVITE_META, time() );
		$url = self::link( $user, true );
		if ( is_wp_error( $url ) ) {
			return false;
		}
		$inviter = wp_get_current_user();
		$who     = $inviter && $inviter->exists() ? $inviter->display_name : 'BLKRM';
		$lines   = array(
			'' !== $org_name
				/* translators: 1: inviter, 2: client name */
				? sprintf( __( '%1$s invited you to the %2$s workspace in the BLKRM client portal.', 'blkrm-portal' ), $who, $org_name )
				/* translators: %s: inviter */
				: sprintf( __( '%s invited you to the BLKRM client portal.', 'blkrm-portal' ), $who ),
			__( 'It’s where your projects, files, approvals and feedback live. Create your password to get started.', 'blkrm-portal' ),
		);
		return Mailer::send(
			$user->user_email,
			'' !== $org_name
				/* translators: %s: client name */
				? sprintf( __( 'You’re invited to the %s portal', 'blkrm-portal' ), $org_name )
				: __( 'You’re invited to the BLKRM portal', 'blkrm-portal' ),
			array(
				'heading' => __( 'Welcome to your workspace', 'blkrm-portal' ),
				'lines'   => $lines,
				'button'  => __( 'Create your password', 'blkrm-portal' ),
				'url'     => $url,
				'after'   => array(
					/* translators: %s: email address */
					sprintf( __( 'You’ll sign in with this email address: %s. The link works for 7 days.', 'blkrm-portal' ), $user->user_email ),
					__( 'If this email landed in spam or junk, mark it “Not spam” so the next ones from the portal reach your inbox.', 'blkrm-portal' ),
				),
			)
		);
	}

	/**
	 * Invite someone to the BLKRM team (staff). Same 7-day link as a
	 * client invite, with team wording.
	 *
	 * @param \WP_User $user  User.
	 * @param bool     $fresh True for a new login (create a password), false for an existing one (sign in).
	 * @return bool
	 */
	public static function send_team_invite( $user, $fresh = true ) {
		$url = Router::url( 'login' );
		if ( $fresh ) {
			update_user_meta( $user->ID, self::INVITE_META, time() );
			$url = self::link( $user, true );
			if ( is_wp_error( $url ) ) {
				return false;
			}
		}
		$inviter = wp_get_current_user();
		$who     = $inviter && $inviter->exists() ? $inviter->display_name : 'BLKRM';
		return Mailer::send(
			$user->user_email,
			__( 'You’re on the BLKRM team in the client portal', 'blkrm-portal' ),
			array(
				'heading' => __( 'Welcome to the team', 'blkrm-portal' ),
				'lines'   => array(
					/* translators: %s: inviter */
					sprintf( __( '%s added you to the BLKRM team in the client portal.', 'blkrm-portal' ), $who ),
					__( 'You can see every client’s projects, files, requests and approvals, and switch to Client view to see exactly what a client sees.', 'blkrm-portal' ),
				),
				'button'  => $fresh ? __( 'Create your password', 'blkrm-portal' ) : __( 'Sign in', 'blkrm-portal' ),
				'url'     => $url,
				'after'   => array(
					$fresh
						/* translators: %s: email address */
						? sprintf( __( 'You’ll sign in with this email address: %s. The link works for 7 days.', 'blkrm-portal' ), $user->user_email )
						: __( 'Sign in with your usual email and password.', 'blkrm-portal' ),
					__( 'If this email landed in spam or junk, mark it “Not spam” so the next ones from the portal reach your inbox.', 'blkrm-portal' ),
				),
			)
		);
	}

	/**
	 * Tell someone who already has a login that they were added to a client.
	 *
	 * @param \WP_User $user     User.
	 * @param string   $org_name Client name.
	 * @return bool
	 */
	public static function send_added( $user, $org_name ) {
		return Mailer::send(
			$user->user_email,
			/* translators: %s: client name */
			sprintf( __( 'You now have access to %s in the BLKRM portal', 'blkrm-portal' ), $org_name ),
			array(
				'heading' => __( 'You’re in', 'blkrm-portal' ),
				'lines'   => array(
					/* translators: %s: client name */
					sprintf( __( 'You’ve been added to the %s workspace in the BLKRM client portal.', 'blkrm-portal' ), $org_name ),
					__( 'Sign in with your usual email and password.', 'blkrm-portal' ),
				),
				'button'  => __( 'Sign in', 'blkrm-portal' ),
				'url'     => Router::url( 'login' ),
				'after'   => array(
					__( 'Forgot your password? Use “Forgot password?” on the sign-in page.', 'blkrm-portal' ),
					__( 'If this email landed in spam or junk, mark it “Not spam” so the next ones from the portal reach your inbox.', 'blkrm-portal' ),
				),
			)
		);
	}

	/**
	 * Whether this user still has an unused invite.
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function invite_pending( $user_id ) {
		return (bool) get_user_meta( (int) $user_id, self::INVITE_META, true );
	}

	/**
	 * Check a key from a link. Invites get 7 days instead of 24 hours.
	 *
	 * @param string $key   Key.
	 * @param string $login Login.
	 * @return \WP_User|\WP_Error
	 */
	public static function check( $key, $login ) {
		$user    = get_user_by( 'login', $login );
		$longer  = $user && self::invite_pending( $user->ID );
		$extend  = static function () {
			return self::INVITE_TTL;
		};
		if ( $longer ) {
			add_filter( 'password_reset_expiration', $extend );
		}
		$result = check_password_reset_key( $key, $login );
		if ( $longer ) {
			remove_filter( 'password_reset_expiration', $extend );
		}
		return $result;
	}

	/**
	 * Set the new password and clear the invite flag.
	 *
	 * @param \WP_User $user User.
	 * @param string   $pass New password.
	 */
	public static function set( $user, $pass ) {
		reset_password( $user, $pass );
		delete_user_meta( $user->ID, self::INVITE_META );
	}
}
