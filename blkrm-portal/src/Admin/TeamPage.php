<?php
/**
 * WP-admin → BLKRM Portal → Team: the BLKRM staff who can see every
 * client. Invite, resend, remove. Site admins only (CAP_SETTINGS) until
 * roles with their own permissions arrive (e.g. Project Manager).
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Admin;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Passwords;
use BLKRM\Portal\Auth\Roles;
use BLKRM\Portal\Data\Orgs;
use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Team screen.
 */
final class TeamPage {

	const PAGE = 'blkrm-portal-team';

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'admin_post_blkrm_add_staff', array( __CLASS__, 'add' ) );
		add_action( 'admin_post_blkrm_resend_staff', array( __CLASS__, 'resend' ) );
		add_action( 'admin_post_blkrm_remove_staff', array( __CLASS__, 'remove' ) );
	}

	/**
	 * Everyone who can manage the portal: BLKRM staff and site admins.
	 *
	 * @return \WP_User[]
	 */
	public static function members() {
		return get_users(
			array(
				'capability' => Roles::CAP_MANAGE,
				'orderby'    => 'display_name',
			)
		);
	}

	/**
	 * Active projects each person leads.
	 *
	 * @return array<int, int> user ID => count.
	 */
	private static function lead_counts() {
		global $wpdb;
		$t    = Schema::table( 'projects' );
		$rows = $wpdb->get_results( "SELECT lead_user_id AS u, COUNT(*) AS n FROM {$t} WHERE lead_user_id > 0 AND stage <> 'delivered' GROUP BY lead_user_id" ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r->u ] = (int) $r->n;
		}
		return $out;
	}

	/**
	 * Whether this person is on the team through the BLKRM Staff role
	 * (and so can be removed here). Site admins are managed in Users.
	 *
	 * @param \WP_User $user User.
	 * @return bool
	 */
	private static function removable( $user ) {
		return in_array( Roles::STAFF, (array) $user->roles, true ) && ! user_can( $user, 'manage_options' );
	}

	/**
	 * Render.
	 */
	public static function render() {
		if ( ! current_user_can( Roles::CAP_SETTINGS ) ) {
			return;
		}
		$people = self::members();
		$leads  = self::lead_counts();
		$added  = isset( $_GET['added'] ) ? absint( $_GET['added'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$me     = get_current_user_id();
		echo '<div class="wrap blkrm-admin">';
		AdminMenu::top();
		?>
		<h1><?php esc_html_e( 'Team', 'blkrm-portal' ); ?></h1>
		<p class="description"><?php esc_html_e( 'The BLKRM team sees every client’s projects, files, requests and approvals, can create and edit projects, and can switch to Client view. Only site admins can manage the team. Roles with their own permissions come in a later version.', 'blkrm-portal' ); ?></p>

		<table class="widefat striped blkrm-team">
			<thead><tr><th><?php esc_html_e( 'Name', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'Email', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'Access', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'Leads', 'blkrm-portal' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php foreach ( $people as $u ) : ?>
				<?php
				$pending = Passwords::invite_pending( $u->ID );
				$admin   = user_can( $u, 'manage_options' );
				$n       = $leads[ $u->ID ] ?? 0;
				?>
				<tr<?php echo $u->ID === $added ? ' class="blkrm-row-new" id="blkrm-added"' : ''; ?>>
					<td><strong><?php echo esc_html( $u->display_name ); ?></strong><?php if ( $u->ID === $me ) : ?> <span class="description">(<?php esc_html_e( 'you', 'blkrm-portal' ); ?>)</span><?php endif; ?><?php if ( $pending ) : ?> <span class="blkrm-tag"><?php esc_html_e( 'Invite sent', 'blkrm-portal' ); ?></span><?php endif; ?></td>
					<td><?php echo esc_html( $u->user_email ); ?></td>
					<td><?php echo $admin ? esc_html__( 'Site admin', 'blkrm-portal' ) : esc_html__( 'BLKRM team', 'blkrm-portal' ); ?></td>
					<td><?php echo $n ? esc_html( sprintf( /* translators: %d: count */ _n( '%d active project', '%d active projects', $n, 'blkrm-portal' ), $n ) ) : '—'; ?></td>
					<td><div class="blkrm-row-acts">
						<?php if ( $u->ID !== $me ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="blkrm_resend_staff">
								<input type="hidden" name="user_id" value="<?php echo (int) $u->ID; ?>">
								<?php wp_nonce_field( 'blkrm_resend_staff' ); ?>
								<button type="submit" class="button-link"><?php echo $pending ? esc_html__( 'Resend invite', 'blkrm-portal' ) : esc_html__( 'Send password link', 'blkrm-portal' ); ?></button>
							</form>
						<?php endif; ?>
						<?php if ( $u->ID !== $me && self::removable( $u ) ) : ?>
							<?php
							$confirm = $n
								/* translators: 1: person, 2: count */
								? sprintf( _n( 'Remove %1$s from the team? They lead %2$d active project, which will have no lead until you choose one.', 'Remove %1$s from the team? They lead %2$d active projects, which will have no lead until you choose one.', $n, 'blkrm-portal' ), $u->display_name, $n )
								/* translators: %s: person */
								: sprintf( __( 'Remove %s from the team? They’ll be signed out and lose portal access.', 'blkrm-portal' ), $u->display_name );
							?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( $confirm ) ); ?>);">
								<input type="hidden" name="action" value="blkrm_remove_staff">
								<input type="hidden" name="user_id" value="<?php echo (int) $u->ID; ?>">
								<?php wp_nonce_field( 'blkrm_remove_staff' ); ?>
								<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Remove from team', 'blkrm-portal' ); ?></button>
							</form>
						<?php endif; ?>
					</div></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Site admins always have access. Change their role in Users.', 'blkrm-portal' ); ?></p>

		<h2><?php esc_html_e( 'Invite a team member', 'blkrm-portal' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blkrm-form">
			<input type="hidden" name="action" value="blkrm_add_staff">
			<?php wp_nonce_field( 'blkrm_add_staff' ); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="blkrm-s-email"><?php esc_html_e( 'Email', 'blkrm-portal' ); ?></label></th><td><input id="blkrm-s-email" name="email" type="email" class="regular-text" required></td></tr>
				<tr><th scope="row"><label for="blkrm-s-name"><?php esc_html_e( 'Full name', 'blkrm-portal' ); ?></label></th><td><input id="blkrm-s-name" name="display_name" type="text" class="regular-text"> <span class="description"><?php esc_html_e( 'For new accounts.', 'blkrm-portal' ); ?></span></td></tr>
			</table>
			<p class="description"><?php esc_html_e( 'If there’s no account for this email yet, one is created and they get an email to set their password.', 'blkrm-portal' ); ?></p>
			<?php submit_button( __( 'Add to team + send invite', 'blkrm-portal' ), 'primary' ); ?>
		</form>
		<?php
		AdminMenu::bottom();
		echo '</div>';
	}

	/**
	 * Stop unless the current user may manage the team.
	 *
	 * @param string $nonce Nonce action.
	 */
	private static function guard( $nonce ) {
		if ( ! current_user_can( Roles::CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'blkrm-portal' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	/**
	 * Add someone to the team.
	 */
	public static function add() {
		self::guard( 'blkrm_add_staff' );
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$name  = isset( $_POST['display_name'] ) ? sanitize_text_field( wp_unslash( $_POST['display_name'] ) ) : '';
		if ( ! is_email( $email ) ) {
			AdminMenu::back( self::PAGE, array(), __( 'Enter a valid email.', 'blkrm-portal' ), 'error' );
		}
		$user    = get_user_by( 'email', $email );
		$created = false;
		if ( $user ) {
			if ( user_can( $user, Roles::CAP_MANAGE ) ) {
				/* translators: %s: person */
				AdminMenu::back( self::PAGE, array( 'added' => $user->ID ), sprintf( __( '%s is already on the team.', 'blkrm-portal' ), $user->display_name ), 'warning' );
			}
			if ( Roles::is_client( $user ) || Orgs::for_user( $user->ID ) ) {
				AdminMenu::back( self::PAGE, array(), __( 'That email belongs to a client login. Use a different email for team access, so a client never sees other clients’ work.', 'blkrm-portal' ), 'error' );
			}
			$user->add_role( Roles::STAFF );
		} else {
			$user_id = wp_insert_user(
				array(
					'user_login'   => $email,
					'user_email'   => $email,
					'display_name' => $name ? $name : $email,
					'first_name'   => $name ? strtok( $name, ' ' ) : '',
					'user_pass'    => wp_generate_password( 32, true, true ),
					'role'         => Roles::STAFF,
				)
			);
			if ( is_wp_error( $user_id ) ) {
				AdminMenu::back( self::PAGE, array(), $user_id->get_error_message(), 'error' );
			}
			$user    = get_userdata( $user_id );
			$created = true;
		}
		$sent = Passwords::send_team_invite( $user, $created );
		AuditLog::record( 'staff_added', array( 'object_type' => 'user', 'object_id' => $user->ID, 'details' => array( 'invited' => $created, 'emailed' => $sent ) ) );
		$who = $user->display_name ? $user->display_name : $user->user_email;
		if ( ! $sent ) {
			/* translators: %s: person */
			AdminMenu::back( self::PAGE, array( 'added' => $user->ID ), sprintf( __( '%s was added to the team, but the email couldn’t be sent. Check your site’s email setup (Settings + Storage → Send a test email), then use Resend invite.', 'blkrm-portal' ), $who ), 'warning' );
		}
		$text = $created
			/* translators: 1: person, 2: email */
			? sprintf( __( '%1$s added to the team. We emailed %2$s a link to create their password. If it isn’t in their inbox in a few minutes, ask them to check their spam or junk folder.', 'blkrm-portal' ), $who, $user->user_email )
			/* translators: 1: person, 2: email */
			: sprintf( __( '%1$s added to the team. They already had a login, so we emailed %2$s to let them know. If it isn’t in their inbox in a few minutes, ask them to check their spam or junk folder.', 'blkrm-portal' ), $who, $user->user_email );
		AdminMenu::back( self::PAGE, array( 'added' => $user->ID ), $text );
	}

	/**
	 * Resend an invite, or send a password link to someone who's signed in before.
	 */
	public static function resend() {
		self::guard( 'blkrm_resend_staff' );
		$user = get_userdata( isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0 );
		if ( ! $user || ! user_can( $user, Roles::CAP_MANAGE ) ) {
			AdminMenu::back( self::PAGE, array(), __( 'That person isn’t on the team.', 'blkrm-portal' ), 'error' );
		}
		$pending = Passwords::invite_pending( $user->ID );
		$sent    = $pending ? Passwords::send_team_invite( $user, true ) : Passwords::send_reset( $user );
		AuditLog::record( 'staff_invite_resent', array( 'object_type' => 'user', 'object_id' => $user->ID, 'details' => array( 'emailed' => $sent ) ) );
		if ( ! $sent ) {
			AdminMenu::back( self::PAGE, array(), __( 'The email couldn’t be sent. Check your site’s email setup (Settings + Storage → Send a test email).', 'blkrm-portal' ), 'error' );
		}
		$text = $pending
			/* translators: %s: email */
			? sprintf( __( 'Invite sent again to %s. The new link works for 7 days. If it isn’t in their inbox in a few minutes, ask them to check their spam or junk folder.', 'blkrm-portal' ), $user->user_email )
			/* translators: %s: email */
			: sprintf( __( 'Password link sent to %s. If it isn’t in their inbox in a few minutes, ask them to check their spam or junk folder.', 'blkrm-portal' ), $user->user_email );
		AdminMenu::back( self::PAGE, array( 'added' => $user->ID ), $text );
	}

	/**
	 * Remove someone from the team: drop the role, clear them as lead on
	 * active projects, and sign them out everywhere.
	 */
	public static function remove() {
		global $wpdb;
		self::guard( 'blkrm_remove_staff' );
		$user = get_userdata( isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0 );
		if ( ! $user || $user->ID === get_current_user_id() || ! self::removable( $user ) ) {
			AdminMenu::back( self::PAGE, array(), __( 'That person can’t be removed here.', 'blkrm-portal' ), 'error' );
		}
		$user->remove_role( Roles::STAFF );
		if ( ! $user->roles ) {
			$user->set_role( '' ); // No access left; the login stays for the record.
		}
		$t       = Schema::table( 'projects' );
		$cleared = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET lead_user_id = 0 WHERE lead_user_id = %d AND stage <> 'delivered'", $user->ID ) ); // phpcs:ignore WordPress.DB
		\WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
		delete_user_meta( $user->ID, Passwords::INVITE_META );
		AuditLog::record( 'staff_removed', array( 'object_type' => 'user', 'object_id' => $user->ID, 'details' => array( 'leads_cleared' => $cleared ) ) );
		$text = $cleared
			/* translators: 1: person, 2: count */
			? sprintf( _n( '%1$s removed from the team. %2$d project now has no lead.', '%1$s removed from the team. %2$d projects now have no lead.', $cleared, 'blkrm-portal' ), $user->display_name, $cleared )
			/* translators: %s: person */
			: sprintf( __( '%s removed from the team.', 'blkrm-portal' ), $user->display_name );
		AdminMenu::back( self::PAGE, array(), $text );
	}
}
