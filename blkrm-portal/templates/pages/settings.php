<?php
/**
 * Settings: which notifications are emailed. Every update also appears
 * under the bell; email is a digest sent a few minutes after something
 * happens (unless it's already been read in the portal).
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="page-head">
	<div class="stack-sm">
		<span class="eyebrow"><?php echo esc_html( $ctx['user']->display_name ); ?> · <?php echo esc_html( $ctx['user']->user_email ); ?></span>
		<h1 class="headline"><?php esc_html_e( 'Email settings', 'blkrm-portal' ); ?><span class="dot">.</span></h1>
	</div>
</div>

<section class="panel panel--approvals settings">
	<div class="panel__head panel__head--ink">
		<h2 class="title"><?php esc_html_e( 'Email me about', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
		<span class="small" data-blkrm-prefs-status aria-live="polite"></span>
	</div>
	<?php if ( $ctx['preview'] ) : ?>
		<p class="empty"><?php esc_html_e( 'Email settings are personal, so they aren’t shown while you preview a client’s view.', 'blkrm-portal' ); ?></p>
	<?php else : ?>
		<form class="settings__list" data-blkrm-email-prefs>
			<?php foreach ( $ctx['categories'] as $key => $cat ) : ?>
				<label class="settings__row">
					<span class="settings__text">
						<span class="settings__label"><?php echo esc_html( $cat['label'] ); ?></span>
						<span class="muted small"><?php echo esc_html( $cat['hint'] ); ?></span>
					</span>
					<input type="checkbox" class="settings__check" name="<?php echo esc_attr( $key ); ?>" <?php checked( ! empty( $ctx['prefs'][ $key ] ) ); ?>>
				</label>
			<?php endforeach; ?>
		</form>
		<p class="settings__note muted small"><?php esc_html_e( 'Everything still shows under the bell. Emails arrive a few minutes after something happens, grouped together, and skip anything you’ve already seen in the portal.', 'blkrm-portal' ); ?></p>
	<?php endif; ?>
</section>
