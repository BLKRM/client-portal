<?php
/**
 * Forgot password + choose a new password. Same layout as sign in.
 *
 * @package BLKRM\Portal
 *
 * @var string $mode  forgot|reset.
 * @var string $state form|sent|invalid.
 * @var string $error Error message.
 */

use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$back = '<a class="link" href="' . esc_url( Router::url( 'login' ) ) . '">' . esc_html__( 'Return to login', 'blkrm-portal' ) . '</a>';
?>
<div class="login">
	<?php include BLKRM_PORTAL_DIR . 'templates/login-room.php'; ?>

	<section class="login__panel" aria-label="<?php echo esc_attr( $title ); ?>">
		<div class="login__bar">
			<button type="button" class="icon-btn" data-blkrm-theme-toggle aria-label="<?php esc_attr_e( 'Switch light / dark mode', 'blkrm-portal' ); ?>">
				<span class="only-light"><?php echo Pages::icon( 'moon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<span class="only-dark"><?php echo Pages::icon( 'sun' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			</button>
		</div>
		<div class="login__form-wrap">
			<div class="login__lockup"><span class="login__blkrm"><?php echo Pages::logo( 72 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span></div>

			<?php if ( 'forgot' === $mode ) : ?>
				<div class="stack-sm">
					<span class="eyebrow"><?php esc_html_e( 'BLKRM CLIENT PORTAL', 'blkrm-portal' ); ?></span>
					<h2 class="headline"><?php esc_html_e( 'Reset password', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				</div>
				<?php if ( 'sent' === $state ) : ?>
					<div class="notice notice--success" role="status"><?php esc_html_e( 'Check your email. If an account matches that address, we’ve sent a link to reset your password. It works for 24 hours.', 'blkrm-portal' ); ?></div>
					<p class="muted small"><?php esc_html_e( 'Nothing arriving? Check your spam folder, or contact your BLKRM lead.', 'blkrm-portal' ); ?></p>
					<p><?php echo $back; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above. ?></p>
				<?php else : ?>
					<p class="login__lede"><?php esc_html_e( 'Please enter your email, and we’ll send you a link to reset your password.', 'blkrm-portal' ); ?></p>
					<?php if ( $error ) : ?>
						<div class="notice notice--error" role="alert"><?php echo esc_html( $error ); ?></div>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( Router::url( 'forgot' ) ); ?>" class="stack">
						<?php wp_nonce_field( 'blkrm_forgot', '_blkrm_forgot' ); ?>
						<div class="field">
							<label for="blkrm-email"><?php esc_html_e( 'Email', 'blkrm-portal' ); ?></label>
							<input id="blkrm-email" name="email" type="email" autocomplete="email" required value="<?php echo esc_attr( $email ); ?>">
						</div>
						<button type="submit" class="btn btn--accent btn--block"><?php esc_html_e( 'Reset Password', 'blkrm-portal' ); ?></button>
					</form>
					<p><?php echo $back; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above. ?></p>
				<?php endif; ?>

			<?php elseif ( 'invalid' === $state ) : ?>
				<div class="stack-sm">
					<span class="eyebrow"><?php esc_html_e( 'BLKRM CLIENT PORTAL', 'blkrm-portal' ); ?></span>
					<h2 class="headline"><?php esc_html_e( 'Link expired', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				</div>
				<p class="login__lede"><?php esc_html_e( 'This link has expired or was already used. Request a new one and we’ll email it right away.', 'blkrm-portal' ); ?></p>
				<a class="btn btn--accent btn--block" href="<?php echo esc_url( Router::url( 'forgot' ) ); ?>"><?php esc_html_e( 'Send a new link', 'blkrm-portal' ); ?></a>
				<p><?php echo $back; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above. ?></p>

			<?php else : ?>
				<div class="stack-sm">
					<span class="eyebrow"><?php echo esc_html( $user->user_email ); ?></span>
					<h2 class="headline"><?php echo $invite ? esc_html__( 'Create your password', 'blkrm-portal' ) : esc_html__( 'New password', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				</div>
				<?php if ( $invite ) : ?>
					<p class="login__lede"><?php esc_html_e( 'Welcome to the BLKRM client portal. Choose a password, then sign in with your email.', 'blkrm-portal' ); ?></p>
				<?php endif; ?>
				<?php if ( $error ) : ?>
					<div class="notice notice--error" role="alert"><?php echo esc_html( $error ); ?></div>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( Router::url( 'reset' ) ); ?>" class="stack">
					<?php wp_nonce_field( 'blkrm_reset', '_blkrm_reset' ); ?>
					<input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>">
					<input type="hidden" name="login" value="<?php echo esc_attr( $login ); ?>">
					<?php if ( $invite ) : ?><input type="hidden" name="invite" value="1"><?php endif; ?>
					<input type="text" name="username" value="<?php echo esc_attr( $user->user_email ); ?>" autocomplete="username" hidden>
					<div class="field">
						<label for="blkrm-pass1"><?php esc_html_e( 'New password', 'blkrm-portal' ); ?></label>
						<input id="blkrm-pass1" name="pass1" type="password" autocomplete="new-password" minlength="8" required>
						<span class="muted small"><?php esc_html_e( 'At least 8 characters.', 'blkrm-portal' ); ?></span>
					</div>
					<div class="field">
						<label for="blkrm-pass2"><?php esc_html_e( 'Confirm password', 'blkrm-portal' ); ?></label>
						<input id="blkrm-pass2" name="pass2" type="password" autocomplete="new-password" minlength="8" required>
					</div>
					<button type="submit" class="btn btn--accent btn--block"><?php esc_html_e( 'Save password', 'blkrm-portal' ); ?></button>
				</form>
				<p><?php echo $back; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above. ?></p>
			<?php endif; ?>

			<div class="login__foot">
				<span class="login__help"><?php esc_html_e( 'New here? Your BLKRM lead will send your invite.', 'blkrm-portal' ); ?> <a class="link" href="<?php echo esc_url( Pages::help_mailto() ); ?>"><?php esc_html_e( 'Contact your BLKRM Lead', 'blkrm-portal' ); ?></a></span>
			</div>
		</div>
	</section>
</div>
<script>
document.addEventListener('click',function(e){var b=e.target.closest('[data-blkrm-theme-toggle]');if(!b)return;var r=document.documentElement,n=r.getAttribute('data-theme')==='dark'?'light':'dark';r.setAttribute('data-theme',n);try{localStorage.setItem('blkrm-theme',n);}catch(x){}});
</script>
