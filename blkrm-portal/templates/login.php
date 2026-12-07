<?php
/**
 * Login screen (approved mockup v1): black panel with yellow keys, sign-in
 * form on the right. Client logo appears only when the URL names an org.
 *
 * @package BLKRM\Portal
 *
 * @var object|null $org      Client org for co-branding.
 * @var string      $logo_url Client logo URL.
 * @var string      $action   Form action URL.
 * @var string      $error    Error message.
 * @var string      $username Prefilled username.
 */

use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;
?>
<div class="login">
	<?php include BLKRM_PORTAL_DIR . 'templates/login-room.php'; ?>

	<section class="login__panel" aria-label="<?php esc_attr_e( 'Sign in', 'blkrm-portal' ); ?>">
		<div class="login__bar">
			<button type="button" class="icon-btn" data-blkrm-theme-toggle aria-label="<?php esc_attr_e( 'Switch light / dark mode', 'blkrm-portal' ); ?>">
				<span class="only-light"><?php echo Pages::icon( 'moon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<span class="only-dark"><?php echo Pages::icon( 'sun' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			</button>
		</div>
		<div class="login__form-wrap">
			<div class="login__lockup">
				<?php if ( $org ) : ?>
					<?php if ( $logo_url ) : ?>
						<img class="login__client-logo" src="<?php echo esc_url( $logo_url ); ?>" alt="<?php echo esc_attr( $org->name ); ?>">
					<?php else : ?>
						<span class="login__client-mark" role="img" aria-label="<?php echo esc_attr( $org->name ); ?>"><?php echo esc_html( Pages::initials( $org->name ) ); ?></span>
					<?php endif; ?>
					<span class="login__x" aria-hidden="true">×</span>
				<?php endif; ?>
				<span class="login__blkrm"><?php echo Pages::logo( $org ? 56 : 72 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			</div>
			<div class="stack-sm">
				<span class="eyebrow"><?php echo esc_html( $org ? strtoupper( $org->name ) . ' × BLKRM' : __( 'BLKRM CLIENT PORTAL', 'blkrm-portal' ) ); ?></span>
				<h2 class="headline"><?php esc_html_e( 'Sign in', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
			</div>

			<?php if ( ! empty( $notice ) ) : ?>
				<div class="notice notice--success" role="status"><?php echo esc_html( $notice ); ?></div>
			<?php endif; ?>
			<?php if ( $error ) : ?>
				<div class="notice notice--error" role="alert"><?php echo esc_html( $error ); ?></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( $action ); ?>" class="stack">
				<?php wp_nonce_field( 'blkrm_login', '_blkrm_login' ); ?>
				<div class="field">
					<label for="blkrm-log"><?php esc_html_e( 'Email', 'blkrm-portal' ); ?></label>
					<input id="blkrm-log" name="log" type="text" autocomplete="username" required value="<?php echo esc_attr( $username ); ?>">
				</div>
				<div class="field">
					<label for="blkrm-pwd"><?php esc_html_e( 'Password', 'blkrm-portal' ); ?></label>
					<input id="blkrm-pwd" name="pwd" type="password" autocomplete="current-password" required>
				</div>
				<div class="row-between">
					<label class="check"><input type="checkbox" name="rememberme" value="1"> <?php esc_html_e( 'Keep me signed in', 'blkrm-portal' ); ?></label>
					<a class="link" href="<?php echo esc_url( Router::url( 'forgot' ) ); ?>"><?php esc_html_e( 'Forgot password?', 'blkrm-portal' ); ?></a>
				</div>
				<button type="submit" class="btn btn--accent btn--block"><?php esc_html_e( 'Sign in', 'blkrm-portal' ); ?></button>
			</form>

			<div class="login__foot">
				<span><?php echo Pages::icon( 'lock', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Encrypted file storage + private download links', 'blkrm-portal' ); ?></span>
				<span class="login__help"><?php esc_html_e( 'New here? Your BLKRM lead will send your invite.', 'blkrm-portal' ); ?> <a class="link" href="<?php echo esc_url( Pages::help_mailto() ); ?>"><?php esc_html_e( 'Contact your BLKRM Lead', 'blkrm-portal' ); ?></a></span>
			</div>
		</div>
	</section>
</div>
<script>
document.addEventListener('click',function(e){var b=e.target.closest('[data-blkrm-theme-toggle]');if(!b)return;var r=document.documentElement,n=r.getAttribute('data-theme')==='dark'?'light':'dark';r.setAttribute('data-theme',n);try{localStorage.setItem('blkrm-theme',n);}catch(x){}});
</script>
