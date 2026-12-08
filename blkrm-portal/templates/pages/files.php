<?php
/**
 * Files: the client's Brand Library (logos, guidelines, fonts) and every
 * project file, by project. Staff pick a client to see their library.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$is_staff = $ctx['is_staff'];
$lib_org  = $ctx['lib_org'];
$total    = 0;
foreach ( array_merge( $ctx['files'], $ctx['library'] ) as $f ) {
	$total += (int) $f->size;
}
?>
<div class="page-head">
	<div class="stack-sm">
		<span class="eyebrow"><?php echo esc_html( sprintf( /* translators: 1: count, 2: size */ __( '%1$d FILES · %2$s', 'blkrm-portal' ), count( $ctx['files'] ) + count( $ctx['library'] ), size_format( $total, 1 ) ) ); ?></span>
		<h1 class="headline"><?php esc_html_e( 'Files + assets', 'blkrm-portal' ); ?><span class="dot">.</span></h1>
	</div>
	<?php if ( $is_staff ) : ?>
		<form class="head-side" method="get" action="<?php echo esc_url( Router::url( 'files' ) ); ?>">
			<label class="field field--inline">
				<span class="field__label"><?php esc_html_e( 'Client', 'blkrm-portal' ); ?></span>
				<select name="org" data-blkrm-autosubmit>
					<option value="0"><?php esc_html_e( 'All clients', 'blkrm-portal' ); ?></option>
					<?php foreach ( $ctx['orgs'] as $o ) : ?>
						<option value="<?php echo (int) $o->id; ?>"<?php selected( $lib_org ? (int) $lib_org->id : 0, (int) $o->id ); ?>><?php echo esc_html( $o->name ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<noscript><button type="submit" class="btn btn--ghost"><?php esc_html_e( 'Show', 'blkrm-portal' ); ?></button></noscript>
		</form>
	<?php endif; ?>
</div>

<section class="panel" id="library">
	<div class="panel__head panel__head--ink">
		<h2 class="title"><?php esc_html_e( 'Brand Library', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
		<span class="small"><?php echo $lib_org ? esc_html( sprintf( /* translators: %s: client */ __( 'Logos, guidelines, fonts and photos for %s, shared across every project.', 'blkrm-portal' ), $lib_org->name ) ) : esc_html__( 'Pick a client to see their Brand Library.', 'blkrm-portal' ); ?></span>
	</div>
	<?php
	if ( $lib_org ) {
		$fv_files    = $ctx['library'];
		$fv_id       = 'library-files';
		$fv_is_staff = $is_staff;
		$fv_target   = array( 'library-org' => (int) $lib_org->id );
		$fv_group    = 'folder';
		$fv_empty    = $is_staff ? __( 'Nothing here yet. Add the client’s logos, brand guidelines and fonts.', 'blkrm-portal' ) : __( 'Nothing here yet. Add your logos, brand guidelines and fonts so BLKRM always has the latest.', 'blkrm-portal' );
		include BLKRM_PORTAL_DIR . 'templates/parts/files.php';
	}
	?>
</section>

<section class="panel">
	<div class="panel__head">
		<h2 class="title"><?php esc_html_e( 'Project files', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
		<span class="muted small"><?php esc_html_e( 'Open a project to upload to it.', 'blkrm-portal' ); ?></span>
	</div>
	<?php
	$fv_files    = $ctx['files'];
	$fv_id       = 'all-files';
	$fv_is_staff = $is_staff;
	$fv_target   = array();
	$fv_group    = 'project';
	$fv_empty    = __( 'No project files yet.', 'blkrm-portal' );
	include BLKRM_PORTAL_DIR . 'templates/parts/files.php';
	?>
</section>
