<?php
/**
 * Forgot password (/portal/forgot/) and set a new password (/portal/reset/).
 * Replaces wp-login.php for portal users. The forgot form always answers the
 * same way, so it never reveals whether an email has an account.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Portal;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Auth\Passwords;

defined( 'ABSPATH' ) || exit;

/**
 * Password pages.
 */
final class PasswordPage {

	const MAX_REQUESTS = 5;
	const WINDOW       = 900;
	const MIN_LENGTH   = 8;

	/**
	 * Forgot password: ask for an email, send a link.
	 */
	public function forgot() {
		$state = 'form';
		$error = '';
		$email = '';
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			$nonce = isset( $_POST['_blkrm_forgot'] ) ? sanitize_text_field( wp_unslash( $_POST['_blkrm_forgot'] ) ) : '';
			$email = isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'blkrm_forgot' ) ) {
				$error = __( 'Your session timed out. Please try again.', 'blkrm-portal' );
			} elseif ( '' === $email ) {
				$error = __( 'Enter your email.', 'blkrm-portal' );
			} else {
				$this->request_link( $email );
				$state = 'sent';
			}
		}
		$this->render( 'forgot', compact( 'state', 'error', 'email' ) );
	}

	/**
	 * Throttled: find the account and email a link. Says nothing either way.
	 *
	 * @param string $email Email (or username).
	 */
	private function request_link( $email ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'blkrm_forgot_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= (int) apply_filters( 'blkrm_portal_forgot_limit', self::MAX_REQUESTS ) ) {
			return;
		}
		set_transient( $key, $n + 1, self::WINDOW );

		$user = is_email( $email ) ? get_user_by( 'email', $email ) : get_user_by( 'login', $email );
		if ( ! $user || ! Access::can_access_portal( $user->ID ) ) {
			return;
		}
		Passwords::send_reset( $user );
		AuditLog::record( 'password_reset_requested', array( 'object_type' => 'user', 'object_id' => $user->ID ) );
	}

	/**
	 * Set a new password from an emailed link.
	 */
	public function reset() {
		// phpcs:disable WordPress.Security.NonceVerification -- the reset key is the credential; POST adds a nonce.
		$key    = isset( $_REQUEST['key'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['key'] ) ) : '';
		$login  = isset( $_REQUEST['login'] ) ? sanitize_user( rawurldecode( wp_unslash( $_REQUEST['login'] ) ) ) : '';
		$invite = ! empty( $_REQUEST['invite'] );
		// phpcs:enable
		$error = '';
		$user  = ( '' !== $key && '' !== $login ) ? Passwords::check( $key, $login ) : new \WP_Error( 'missing' );
		$state = is_wp_error( $user ) ? 'invalid' : 'form';

		if ( 'form' === $state && isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			$nonce = isset( $_POST['_blkrm_reset'] ) ? sanitize_text_field( wp_unslash( $_POST['_blkrm_reset'] ) ) : '';
			$pass  = isset( $_POST['pass1'] ) ? (string) wp_unslash( $_POST['pass1'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are not sanitized.
			$pass2 = isset( $_POST['pass2'] ) ? (string) wp_unslash( $_POST['pass2'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are not sanitized.
			if ( ! wp_verify_nonce( $nonce, 'blkrm_reset' ) ) {
				$error = __( 'Your session timed out. Please try again.', 'blkrm-portal' );
			} elseif ( strlen( $pass ) < self::MIN_LENGTH ) {
				/* translators: %d: minimum length */
				$error = sprintf( __( 'Use at least %d characters.', 'blkrm-portal' ), self::MIN_LENGTH );
			} elseif ( $pass !== $pass2 ) {
				$error = __( 'The two passwords don’t match.', 'blkrm-portal' );
			} else {
				Passwords::set( $user, $pass );
				AuditLog::record( $invite ? 'invite_accepted' : 'password_reset', array( 'object_type' => 'user', 'object_id' => $user->ID ) );
				wp_safe_redirect( add_query_arg( 'reset', 'done', Router::url( 'login' ) ) );
				exit;
			}
		}
		$this->render( 'reset', compact( 'state', 'error', 'key', 'login', 'invite', 'user' ) );
	}

	/**
	 * Print a page.
	 *
	 * @param string $mode forgot|reset.
	 * @param array  $vars Template vars.
	 */
	private function render( $mode, array $vars ) {
		extract( $vars ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		$title = 'forgot' === $mode ? __( 'Reset password', 'blkrm-portal' ) : __( 'Choose a password', 'blkrm-portal' );
		Assets::print_document_start( $title, 'system', 'blkrm-login' );
		include BLKRM_PORTAL_DIR . 'templates/password.php';
		Assets::print_document_end();
	}
}
