<?php
/**
 * App shell: black "room" sidebar + header + page content.
 *
 * @package BLKRM\Portal
 *
 * @var array  $ctx           Page context.
 * @var string $page_template Absolute path of the page template.
 */

use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$org_name = $ctx['org'] ? $ctx['org']->name : '';
?>
<a class="skip-link" href="#main"><?php esc_html_e( 'Skip to content', 'blkrm-portal' ); ?></a>
<div class="app">
	<nav class="side" aria-label="<?php esc_attr_e( 'Main', 'blkrm-portal' ); ?>">
		<a class="side__brand" href="<?php echo esc_url( Router::url() ); ?>">
			<?php echo Pages::logo( 42 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
			<span class="side__label"><?php esc_html_e( 'Client', 'blkrm-portal' ); ?><br><?php esc_html_e( 'Portal', 'blkrm-portal' ); ?></span>
		</a>
		<ul class="side__nav">
			<?php foreach ( $ctx['nav'] as $key => $item ) : ?>
				<?php $current = $key === $ctx['route']; ?>
				<li>
					<a class="side__link<?php echo $current ? ' is-current' : ''; ?>" href="<?php echo esc_url( $item['url'] ); ?>"<?php echo $current ? ' aria-current="page"' : ''; ?>>
						<?php echo Pages::icon( $item['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( $item['label'] ); ?></span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
		<div class="side__foot">
			<?php if ( ! $ctx['is_staff'] ) : ?>
				<span class="eyebrow eyebrow--dark"><?php esc_html_e( 'Got a new idea?', 'blkrm-portal' ); ?></span>
				<a class="btn btn--outline-accent" href="<?php echo esc_url( Router::url( 'requests' ) ); ?>"><?php esc_html_e( 'Start a request', 'blkrm-portal' ); ?></a>
			<?php else : ?>
				<a class="side__admin" href="<?php echo esc_url( admin_url( 'admin.php?page=blkrm-portal' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Manage clients + projects', 'blkrm-portal' ); ?> <span class="sr-only"><?php esc_html_e( '(opens in a new tab)', 'blkrm-portal' ); ?></span><span aria-hidden="true">&#8599;</span></a>
			<?php endif; ?>
			<a class="side__signout" href="<?php echo esc_url( $ctx['logout'] ); ?>"><?php esc_html_e( 'Sign out', 'blkrm-portal' ); ?></a>
		</div>
	</nav>

	<div class="main-col">
		<header class="topbar">
			<div class="workspace">
				<?php if ( $ctx['is_staff'] ) : ?>
					<span class="workspace__name"><?php esc_html_e( 'All clients', 'blkrm-portal' ); ?></span>
					<span class="workspace__meta"><?php esc_html_e( 'BLKRM staff view', 'blkrm-portal' ); ?></span>
				<?php else : ?>
					<span class="workspace__mark" aria-hidden="true"><?php echo esc_html( Pages::initials( $org_name ) ); ?></span>
					<span>
						<span class="workspace__name"><?php echo esc_html( $org_name ); ?></span>
						<span class="workspace__meta"><?php esc_html_e( 'Workspace · powered by BLKRM', 'blkrm-portal' ); ?></span>
					</span>
				<?php endif; ?>
			</div>
			<div class="topbar__actions">
				<?php if ( $ctx['real_staff'] ) : ?>
					<div class="viewpick" role="group" aria-labelledby="viewpick-label">
						<span class="viewpick__label" id="viewpick-label"><?php esc_html_e( 'Choose your view', 'blkrm-portal' ); ?></span>
						<span class="seg seg--sm">
							<button type="button" class="seg__btn" data-blkrm-viewas="<?php echo isset( $ctx['project'] ) ? (int) $ctx['project']->org_id : -1; ?>" aria-pressed="<?php echo $ctx['preview'] ? 'true' : 'false'; ?>"<?php echo $ctx['clients'] ? '' : ' disabled'; ?>><?php esc_html_e( 'Client', 'blkrm-portal' ); ?></button>
							<button type="button" class="seg__btn" data-blkrm-viewas="0" aria-pressed="<?php echo $ctx['preview'] ? 'false' : 'true'; ?>"><?php esc_html_e( 'BLKRM', 'blkrm-portal' ); ?></button>
						</span>
					</div>
				<?php endif; ?>
				<button type="button" class="icon-btn" data-blkrm-theme-toggle aria-label="<?php esc_attr_e( 'Switch light / dark mode', 'blkrm-portal' ); ?>">
					<span class="only-light"><?php echo Pages::icon( 'moon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					<span class="only-dark"><?php echo Pages::icon( 'sun' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				</button>
				<?php if ( ! $ctx['preview'] ) : ?>
					<div class="bell" data-blkrm-bell>
						<button type="button" class="icon-btn bell__btn" aria-expanded="false" aria-controls="bell-panel" data-blkrm-bell-btn>
							<?php echo Pages::icon( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<span class="sr-only"><?php esc_html_e( 'Notifications', 'blkrm-portal' ); ?></span>
							<span class="bell__n" data-blkrm-bell-n<?php echo $ctx['notes_unread'] ? '' : ' hidden'; ?>><?php echo (int) min( 99, $ctx['notes_unread'] ); ?><span class="sr-only"> <?php esc_html_e( 'unread', 'blkrm-portal' ); ?></span></span>
						</button>
						<div class="bell__panel" id="bell-panel" role="region" aria-label="<?php esc_attr_e( 'Notifications', 'blkrm-portal' ); ?>" hidden>
							<div class="bell__head">
								<span class="bell__title"><?php esc_html_e( 'Notifications', 'blkrm-portal' ); ?></span>
								<button type="button" class="link small" data-blkrm-bell-all><?php esc_html_e( 'Mark all read', 'blkrm-portal' ); ?></button>
							</div>
							<ul class="bell__list" data-blkrm-bell-list><li class="bell__empty muted small"><?php esc_html_e( 'Loading…', 'blkrm-portal' ); ?></li></ul>
							<div class="bell__foot">
								<a class="link small" href="<?php echo esc_url( Router::url( 'settings' ) ); ?>"><?php esc_html_e( 'Email settings', 'blkrm-portal' ); ?></a>
							</div>
						</div>
					</div>
				<?php endif; ?>
				<a class="avatar" href="<?php echo esc_url( Router::url( 'settings' ) ); ?>" title="<?php esc_attr_e( 'Your settings', 'blkrm-portal' ); ?>"><span aria-hidden="true"><?php echo esc_html( $ctx['initials'] ); ?></span><span class="sr-only"><?php echo esc_html( sprintf( /* translators: %s: name */ __( '%s: your settings', 'blkrm-portal' ), $ctx['user']->display_name ) ); ?></span></a>
			</div>
		</header>

		<?php if ( $ctx['preview'] ) : ?>
			<div class="preview-bar" role="status">
				<?php echo Pages::icon( 'eye', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<p class="preview-bar__text">
					<?php
					/* translators: %s: client name */
					echo esc_html( sprintf( __( 'You’re seeing exactly what %s sees. Nothing you do here is saved.', 'blkrm-portal' ), $org_name ) );
					?>
				</p>
				<?php if ( count( $ctx['clients'] ) > 1 ) : ?>
					<label class="preview-bar__pick">
						<span class="sr-only"><?php esc_html_e( 'Preview another client', 'blkrm-portal' ); ?></span>
						<select data-blkrm-viewas-client>
							<?php foreach ( $ctx['clients'] as $c ) : ?>
								<option value="<?php echo (int) $c->id; ?>" <?php selected( (int) $ctx['org']->id, (int) $c->id ); ?>><?php echo esc_html( $c->name ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
				<?php endif; ?>
				<button type="button" class="btn btn--sm btn--light" data-blkrm-viewas="0"><?php esc_html_e( 'Back to BLKRM view', 'blkrm-portal' ); ?></button>
			</div>
		<?php endif; ?>

		<main id="main" class="content">
			<?php include $page_template; ?>
		</main>
	</div>
</div>
