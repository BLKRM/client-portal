<?php
/**
 * Settings + Storage: portal address, storage self-check (incl. the
 * WordPress.com "is the storage folder web-served?" test) and recent activity.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Admin;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Roles;
use BLKRM\Portal\Portal\Mailer;
use BLKRM\Portal\Portal\Router;
use BLKRM\Portal\Storage\Backends;
use BLKRM\Portal\Storage\Diagnostics;
use BLKRM\Portal\Storage\Migration;
use BLKRM\Portal\Storage\R2Client;

defined( 'ABSPATH' ) || exit;

/**
 * Settings admin.
 */
final class SettingsPage {

	const PAGE = 'blkrm-portal-settings';

	/**
	 * Form handlers.
	 */
	public static function hooks() {
		add_action( 'admin_post_blkrm_save_settings', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_blkrm_test_email', array( __CLASS__, 'test_email' ) );
		add_action( 'admin_post_blkrm_r2_test', array( __CLASS__, 'r2_test' ) );
		add_action( 'admin_post_blkrm_r2_backend', array( __CLASS__, 'r2_backend' ) );
		add_action( 'wp_ajax_blkrm_r2_move', array( __CLASS__, 'r2_move' ) );
	}

	/**
	 * Render.
	 */
	public static function render() {
		if ( ! current_user_can( Roles::CAP_SETTINGS ) ) {
			return;
		}
		$probe  = isset( $_GET['probe'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'blkrm_probe' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		$checks = Diagnostics::run( $probe );
		?>
		<div class="wrap blkrm-admin">
			<?php AdminMenu::top(); ?>
			<h1><?php esc_html_e( 'BLKRM Portal Settings', 'blkrm-portal' ); ?></h1>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="blkrm_save_settings">
				<?php wp_nonce_field( 'blkrm_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="blkrm-slug"><?php esc_html_e( 'Portal address', 'blkrm-portal' ); ?></label></th>
						<td>
							<code><?php echo esc_html( home_url( '/' ) ); ?></code><input id="blkrm-slug" name="slug" type="text" value="<?php echo esc_attr( Router::slug() ); ?>" class="regular-text">
							<p class="description"><?php esc_html_e( 'Must not match an existing page slug.', 'blkrm-portal' ); ?> <a href="<?php echo esc_url( Router::url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open portal', 'blkrm-portal' ); ?></a></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="blkrm-link-hours"><?php esc_html_e( 'Download links last', 'blkrm-portal' ); ?></label></th>
						<td>
							<?php $hours = (int) get_option( \BLKRM\Portal\Files\SignedUrl::OPTION_HOURS, 24 ); ?>
							<select id="blkrm-link-hours" name="link_hours">
								<?php foreach ( \BLKRM\Portal\Files\SignedUrl::ALLOWED_HOURS as $h ) : ?>
									<option value="<?php echo (int) $h; ?>" <?php selected( $hours, $h ); ?>><?php echo esc_html( 1 === $h ? __( '1 hour', 'blkrm-portal' ) : sprintf( /* translators: %d: hours */ __( '%d hours', 'blkrm-portal' ), $h ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'How long a Download link keeps working. Links only work for the signed-in person who requested them.', 'blkrm-portal' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'blkrm-portal' ) ); ?>
			</form>

			<?php self::render_r2(); ?>

			<h2><?php esc_html_e( 'Storage + security check', 'blkrm-portal' ); ?></h2>
			<table class="widefat striped blkrm-checks">
				<tbody>
				<?php foreach ( $checks as $c ) : ?>
					<tr>
						<td class="blkrm-check blkrm-check--<?php echo esc_attr( $c['status'] ); ?>"><?php echo esc_html( strtoupper( $c['status'] ) ); ?></td>
						<th scope="row"><?php echo esc_html( $c['label'] ); ?></th>
						<td><?php echo esc_html( $c['detail'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=' . self::PAGE . '&probe=1' ), 'blkrm_probe' ) ); ?>"><?php esc_html_e( 'Run web-access test', 'blkrm-portal' ); ?></a>
				<span class="description"><?php esc_html_e( 'Writes a temporary file into storage and checks whether the public can fetch it. Run this once on WordPress.com staging.', 'blkrm-portal' ); ?></span>
			</p>

			<h2><?php esc_html_e( 'Email', 'blkrm-portal' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="blkrm_test_email">
				<?php wp_nonce_field( 'blkrm_test_email' ); ?>
				<p>
					<button type="submit" class="button"><?php esc_html_e( 'Send a test email', 'blkrm-portal' ); ?></button>
					<span class="description">
						<?php
						/* translators: %s: email address */
						echo esc_html( sprintf( __( 'Sends a branded test email to %s. Invites and password links use the same route, so if this doesn’t arrive, they won’t either.', 'blkrm-portal' ), wp_get_current_user()->user_email ) );
						?>
					</span>
				</p>
			</form>

			<h2><?php esc_html_e( 'Recent activity', 'blkrm-portal' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'When (UTC)', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'Who', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'What', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'Details', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'IP', 'blkrm-portal' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( AuditLog::recent( 50 ) as $a ) : ?>
					<tr>
						<td><?php echo esc_html( $a->created_at ); ?></td>
						<td><?php echo esc_html( (string) $a->display_name ); ?></td>
						<td><code><?php echo esc_html( $a->action ); ?></code></td>
						<td><?php echo esc_html( $a->object_type . ' #' . (int) $a->object_id . ' ' . $a->details ); ?></td>
						<td><?php echo esc_html( $a->ip ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php AdminMenu::bottom(); ?>
		</div>
		<?php
	}

	/**
	 * Send a branded test email to the current user.
	 */
	public static function test_email() {
		if ( ! current_user_can( Roles::CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'blkrm-portal' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'blkrm_test_email' );
		$me   = wp_get_current_user();
		$sent = Mailer::send(
			$me->user_email,
			__( 'BLKRM portal test email', 'blkrm-portal' ),
			array(
				'heading' => __( 'It works', 'blkrm-portal' ),
				'lines'   => array( __( 'This is a test from the BLKRM client portal. If you’re reading it, invites and password emails can reach people too.', 'blkrm-portal' ) ),
				'button'  => __( 'Go to portal', 'blkrm-portal' ),
				'url'     => Router::url(),
			)
		);
		AdminMenu::back(
			self::PAGE,
			array(),
			$sent
				/* translators: %s: email */
				? sprintf( __( 'Test email handed off to %s. If it doesn’t arrive within a few minutes (check spam), this site can’t send email yet.', 'blkrm-portal' ), $me->user_email )
				: __( 'WordPress couldn’t send the test email. This site can’t send email yet, so invites and password links won’t arrive.', 'blkrm-portal' ),
			$sent ? 'success' : 'error'
		);
	}

	/**
	 * Cloud storage (Cloudflare R2) section.
	 */
	private static function render_r2() {
		$missing    = R2Client::missing_constants();
		$test       = Backends::last_test();
		$ready      = Backends::r2_ready();
		$active     = Backends::for_new_uploads();
		$remaining  = Migration::remaining();
		$bucket     = defined( 'BLKRM_PORTAL_R2_BUCKET' ) ? (string) constant( 'BLKRM_PORTAL_R2_BUCKET' ) : '';
		?>
		<h2 id="blkrm-r2"><?php esc_html_e( 'Cloud storage (Cloudflare R2)', 'blkrm-portal' ); ?></h2>
		<?php if ( $missing ) : ?>
			<p><?php esc_html_e( 'Not set up. Add these to wp-config.php (values come from your password manager, never from this screen):', 'blkrm-portal' ); ?></p>
			<ul class="ul-disc">
				<?php foreach ( $missing as $name ) : ?>
					<li><code><?php echo esc_html( $name ); ?></code></li>
				<?php endforeach; ?>
			</ul>
			<p class="description"><?php esc_html_e( 'Until then, files are stored (encrypted) on this site.', 'blkrm-portal' ); ?></p>
		<?php else : ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Bucket', 'blkrm-portal' ); ?></th>
					<td><code><?php echo esc_html( $bucket ); ?></code> <span class="description"><?php esc_html_e( '(keys are read from wp-config.php)', 'blkrm-portal' ); ?></span></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection test', 'blkrm-portal' ); ?></th>
					<td>
						<?php if ( $test ) : ?>
							<p>
								<span class="blkrm-check blkrm-check--<?php echo $test['ok'] ? 'ok' : 'fail'; ?>"><?php echo $test['ok'] ? 'OK' : 'FAIL'; ?></span>
								<?php
								/* translators: 1: bucket, 2: date */
								echo esc_html( sprintf( __( 'Last run against %1$s on %2$s UTC.', 'blkrm-portal' ), $test['bucket'] ?? '', gmdate( 'Y-m-d H:i', (int) ( $test['at'] ?? 0 ) ) ) );
								?>
							</p>
							<?php if ( ! empty( $test['steps'] ) ) : ?>
								<ul class="blkrm-steps">
									<?php foreach ( $test['steps'] as $step ) : ?>
										<li><?php echo $step['ok'] ? '✓' : '✗'; ?> <?php echo esc_html( $step['label'] . ': ' . $step['detail'] ); ?></li>
									<?php endforeach; ?>
								</ul>
							<?php endif; ?>
						<?php endif; ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="blkrm_r2_test">
							<?php wp_nonce_field( 'blkrm_r2_test' ); ?>
							<?php submit_button( __( 'Test R2 connection', 'blkrm-portal' ), 'secondary', 'submit', false ); ?>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'New uploads go to', 'blkrm-portal' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="blkrm_r2_backend">
							<?php wp_nonce_field( 'blkrm_r2_backend' ); ?>
							<label><input type="radio" name="backend" value="local" <?php checked( Backends::LOCAL, $active ); ?>> <?php esc_html_e( 'This site', 'blkrm-portal' ); ?></label><br>
							<label><input type="radio" name="backend" value="r2" <?php checked( Backends::R2, $active ); ?> <?php disabled( ! $ready ); ?>> <?php esc_html_e( 'Cloudflare R2 (recommended)', 'blkrm-portal' ); ?></label>
							<?php if ( ! $ready ) : ?>
								<p class="description"><?php esc_html_e( 'Available after a passing connection test.', 'blkrm-portal' ); ?></p>
							<?php endif; ?>
							<p><?php submit_button( __( 'Save', 'blkrm-portal' ), 'secondary', 'submit', false ); ?></p>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Files still on this site', 'blkrm-portal' ); ?></th>
					<td>
						<p data-blkrm-r2-remaining>
							<?php
							/* translators: 1: count, 2: size */
							echo esc_html( sprintf( _n( '%1$d file version (%2$s)', '%1$d file versions (%2$s)', $remaining['count'], 'blkrm-portal' ), $remaining['count'], size_format( $remaining['bytes'], 1 ) ) );
							?>
						</p>
						<?php if ( $remaining['count'] > 0 ) : ?>
							<button type="button" class="button" data-blkrm-r2-move data-nonce="<?php echo esc_attr( wp_create_nonce( 'blkrm_r2_move' ) ); ?>" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Move files to R2', 'blkrm-portal' ); ?></button>
							<p class="description"><?php esc_html_e( 'Copies each encrypted file to R2, checks it arrived complete, then removes the site copy. Keep this tab open until it finishes; you can stop and resume any time.', 'blkrm-portal' ); ?></p>
							<p data-blkrm-r2-status role="status" aria-live="polite"></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
		<?php endif; ?>
		<?php
	}

	/**
	 * Run the R2 connection test.
	 */
	public static function r2_test() {
		if ( ! current_user_can( Roles::CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'blkrm-portal' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'blkrm_r2_test' );
		$result = Backends::test_r2();
		AuditLog::record(
			'r2_connection_test',
			array(
				'object_type' => 'storage',
				'details'     => array( 'ok' => $result['ok'] ),
			)
		);
		AdminMenu::back(
			self::PAGE,
			array(),
			$result['ok'] ? __( 'R2 connection test passed.', 'blkrm-portal' ) : __( 'R2 connection test failed. See the steps below.', 'blkrm-portal' ),
			$result['ok'] ? 'success' : 'error'
		);
	}

	/**
	 * Choose where new uploads go.
	 */
	public static function r2_backend() {
		if ( ! current_user_can( Roles::CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'blkrm-portal' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'blkrm_r2_backend' );
		$want = isset( $_POST['backend'] ) && Backends::R2 === $_POST['backend'] ? Backends::R2 : Backends::LOCAL;
		if ( Backends::R2 === $want && ! Backends::r2_ready() ) {
			AdminMenu::back( self::PAGE, array(), __( 'Run a passing R2 connection test first.', 'blkrm-portal' ), 'error' );
		}
		update_option( Backends::OPTION, $want, false );
		AuditLog::record(
			'storage_backend_changed',
			array(
				'object_type' => 'storage',
				'details'     => array( 'backend' => $want ),
			)
		);
		AdminMenu::back( self::PAGE, array(), Backends::R2 === $want ? __( 'New uploads now go to Cloudflare R2.', 'blkrm-portal' ) : __( 'New uploads now stay on this site.', 'blkrm-portal' ) );
	}

	/**
	 * AJAX: move the next batch of files to R2.
	 */
	public static function r2_move() {
		if ( ! current_user_can( Roles::CAP_SETTINGS ) || ! check_ajax_referer( 'blkrm_r2_move', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'blkrm-portal' ) ), 403 );
		}
		$step = Migration::step( get_current_user_id(), 20 );
		$step['remaining_label'] = sprintf(
			/* translators: 1: count, 2: size */
			_n( '%1$d file version (%2$s)', '%1$d file versions (%2$s)', $step['remaining']['count'], 'blkrm-portal' ),
			$step['remaining']['count'],
			size_format( $step['remaining']['bytes'], 1 )
		);
		wp_send_json_success( $step );
	}

	/**
	 * Save settings.
	 */
	public static function save() {
		if ( ! current_user_can( Roles::CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'blkrm-portal' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'blkrm_save_settings' );
		$slug = isset( $_POST['slug'] ) ? sanitize_title( wp_unslash( $_POST['slug'] ) ) : '';
		if ( '' === $slug || get_page_by_path( $slug ) ) {
			AdminMenu::back( self::PAGE, array(), __( 'That address is empty or already used by a page.', 'blkrm-portal' ), 'error' );
		}
		update_option( Router::OPTION_SLUG, $slug );
		$hours = isset( $_POST['link_hours'] ) ? absint( $_POST['link_hours'] ) : 24;
		if ( in_array( $hours, \BLKRM\Portal\Files\SignedUrl::ALLOWED_HOURS, true ) ) {
			update_option( \BLKRM\Portal\Files\SignedUrl::OPTION_HOURS, $hours );
		}
		AdminMenu::back( self::PAGE, array(), __( 'Settings saved.', 'blkrm-portal' ) );
	}
}
