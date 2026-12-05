<?php
/**
 * A video resource, played inside the portal.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Data\Resources;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$rv   = $ctx['resource'];
$kind = Resources::kinds()[ $rv->kind ] ?? null;
?>
<a class="back" href="<?php echo esc_url( Router::url( 'resources' ) ); ?>"><?php echo Pages::icon( 'back', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Resources', 'blkrm-portal' ); ?></a>
<div class="stack-sm">
	<span class="eyebrow"><?php echo esc_html( $kind ? $kind['label'] : '' ); ?><?php echo '' !== (string) $rv->meta ? ' · ' . esc_html( $rv->meta ) : ''; ?></span>
	<h1 class="headline headline--md"><?php echo esc_html( $rv->title ); ?><span class="dot">.</span></h1>
	<?php if ( '' !== (string) $rv->description ) : ?>
		<p class="lede"><?php echo esc_html( $rv->description ); ?></p>
	<?php endif; ?>
</div>
<div class="player">
	<?php if ( $ctx['embed'] ) : ?>
		<iframe src="<?php echo esc_url( $ctx['embed'] ); ?>" title="<?php echo esc_attr( $rv->title ); ?>" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe>
	<?php else : ?>
		<video src="<?php echo esc_url( $ctx['video'] ); ?>" controls preload="metadata" playsinline></video>
	<?php endif; ?>
</div>
<?php if ( '' !== (string) $rv->url && ! $ctx['embed'] ) : ?>
	<p><a class="link" href="<?php echo esc_url( $rv->url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the video on its site', 'blkrm-portal' ); ?></a></p>
<?php endif; ?>
