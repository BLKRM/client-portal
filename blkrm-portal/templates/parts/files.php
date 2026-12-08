<?php
/**
 * A file list with folders, search, upload and the file viewer, shared by a
 * project's Files tab, the Files page and the Brand Library.
 *
 * @package BLKRM\Portal
 *
 * @var object[] $fv_files     Files (Files::list_for rows).
 * @var string   $fv_id        Unique id for this list (DOM ids).
 * @var bool     $fv_is_staff  Viewer is staff.
 * @var array    $fv_target    Upload target: array( 'project-id' => N ) or array( 'library-org' => N ); empty: no uploads.
 * @var string   $fv_group     'folder' or 'project'.
 * @var string   $fv_empty     Text when there are no files.
 */

use BLKRM\Portal\Data\Files;
use BLKRM\Portal\Files\DownloadService;
use BLKRM\Portal\Files\UploadService;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$fv_user    = get_current_user_id();
$fv_folders = Files::folders( $fv_files );
$fv_by      = array();
foreach ( $fv_files as $f ) {
	$key                = 'project' === $fv_group ? (string) $f->project_name : (string) $f->folder;
	$fv_by[ $key ][]    = $f;
}
if ( 'project' === $fv_group ) {
	ksort( $fv_by, SORT_NATURAL | SORT_FLAG_CASE );
}
$fv_downloads = new DownloadService();
?>
<div class="fileview" data-blkrm-files id="<?php echo esc_attr( $fv_id ); ?>">
	<?php if ( $fv_files ) : ?>
		<div class="fileview__bar">
			<label class="fileview__search">
				<span class="sr-only"><?php esc_html_e( 'Search files', 'blkrm-portal' ); ?></span>
				<input type="search" placeholder="<?php esc_attr_e( 'Search files', 'blkrm-portal' ); ?>" data-blkrm-file-search>
			</label>
			<?php if ( 'folder' === $fv_group && $fv_folders ) : ?>
				<div class="chips" role="group" aria-label="<?php esc_attr_e( 'Folders', 'blkrm-portal' ); ?>">
					<button type="button" class="chip-btn" aria-pressed="true" data-blkrm-folder-filter="*"><?php esc_html_e( 'All', 'blkrm-portal' ); ?></button>
					<?php foreach ( $fv_folders as $folder ) : ?>
						<button type="button" class="chip-btn" aria-pressed="false" data-blkrm-folder-filter="<?php echo esc_attr( $folder ); ?>"><?php echo esc_html( $folder ); ?></button>
					<?php endforeach; ?>
					<?php if ( isset( $fv_by[''] ) ) : ?>
						<button type="button" class="chip-btn" aria-pressed="false" data-blkrm-folder-filter=""><?php esc_html_e( 'Not in a folder', 'blkrm-portal' ); ?></button>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<?php if ( $fv_target ) : ?>
		<div class="uploader" data-blkrm-uploader<?php foreach ( $fv_target as $k => $v ) { echo ' data-' . esc_attr( $k ) . '="' . (int) $v . '"'; } ?>>
			<label class="dropzone">
				<input type="file" multiple class="sr-only" data-blkrm-file-input>
				<?php echo Pages::icon( 'upload', 28 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<span class="dropzone__title"><?php esc_html_e( 'Drop files or folders here, or browse', 'blkrm-portal' ); ?></span>
				<span class="muted small">
					<?php
					printf(
						/* translators: %s: max upload size */
						esc_html__( 'Up to %s per file · PDF, AI, PSD, INDD, TIFF, ZIP + more · uploads resume if your connection drops', 'blkrm-portal' ),
						esc_html( size_format( UploadService::max_file_bytes() ) )
					);
					?>
				</span>
			</label>
			<label class="field field--inline">
				<span class="field__label"><?php esc_html_e( 'Into folder', 'blkrm-portal' ); ?></span>
				<input type="text" list="<?php echo esc_attr( $fv_id ); ?>-folders" placeholder="<?php esc_attr_e( 'None (optional)', 'blkrm-portal' ); ?>" maxlength="190" data-blkrm-upload-folder>
				<datalist id="<?php echo esc_attr( $fv_id ); ?>-folders">
					<?php foreach ( $fv_folders as $folder ) : ?>
						<option value="<?php echo esc_attr( $folder ); ?>"></option>
					<?php endforeach; ?>
				</datalist>
			</label>
			<ul class="uploads" data-blkrm-upload-list aria-live="polite"></ul>
		</div>
	<?php endif; ?>

	<?php if ( ! $fv_files ) : ?>
		<p class="empty"><?php echo esc_html( $fv_empty ); ?></p>
	<?php else : ?>
		<?php foreach ( $fv_by as $group => $rows ) : ?>
			<section class="fgroup" data-blkrm-fgroup="<?php echo esc_attr( 'folder' === $fv_group ? $group : '*' ); ?>">
				<?php if ( 'project' === $fv_group || '' !== $group || count( $fv_by ) > 1 ) : ?>
					<h3 class="fgroup__head">
						<?php echo Pages::icon( 'folder', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( '' === $group ? ( 'project' === $fv_group ? __( 'Brand Library', 'blkrm-portal' ) : __( 'Not in a folder', 'blkrm-portal' ) ) : $group ); ?></span>
						<span class="fgroup__n"><?php echo (int) count( $rows ); ?></span>
					</h3>
				<?php endif; ?>
				<ul class="files">
					<?php foreach ( $rows as $f ) : ?>
						<?php
						$ext   = strtoupper( (string) pathinfo( $f->name, PATHINFO_EXTENSION ) );
						$kind  = Files::preview_kind( $f->mime, $f->name );
						$thumb = '';
						if ( 'image' === $kind ) {
							$link  = $fv_downloads->link( $fv_user, (int) $f->id, 0, true, HOUR_IN_SECONDS );
							$thumb = is_array( $link ) ? $link['url'] : '';
						}
						$meta = array( 'v' . (int) $f->version, size_format( (int) $f->size, 1 ) );
						if ( 'project' === $fv_group && '' !== (string) $f->folder ) {
							array_unshift( $meta, $f->folder );
						}
						if ( $f->uploader_name ) {
							$meta[] = $f->uploader_name;
						}
						$meta[] = mysql2date( 'M j, Y', get_date_from_gmt( $f->updated_at ) );
						?>
						<li class="file" data-blkrm-file-row data-name="<?php echo esc_attr( strtolower( $f->name . ' ' . $f->folder ) ); ?>">
							<?php if ( $thumb ) : ?>
								<img class="file__thumb" src="<?php echo esc_url( $thumb ); ?>" alt="" loading="lazy" width="44" height="44">
							<?php else : ?>
								<span class="file__ext" aria-hidden="true"><?php echo esc_html( substr( $ext, 0, 4 ) ); ?></span>
							<?php endif; ?>
							<span class="file__info">
								<button type="button" class="file__name file__open" data-blkrm-file-open="<?php echo (int) $f->id; ?>"><?php echo esc_html( $f->name ); ?></button>
								<span class="muted small"><?php echo esc_html( implode( ' · ', $meta ) ); ?></span>
							</span>
							<?php if ( $kind ) : ?>
								<button type="button" class="btn btn--ghost btn--sm" data-blkrm-file-open="<?php echo (int) $f->id; ?>"><?php echo Pages::icon( 'eye', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'View', 'blkrm-portal' ); ?></button>
							<?php endif; ?>
							<button type="button" class="btn btn--ghost btn--sm" data-blkrm-download="<?php echo (int) $f->id; ?>">
								<?php echo Pages::icon( 'down', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Download', 'blkrm-portal' ); ?>
							</button>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endforeach; ?>
		<p class="empty" hidden data-blkrm-file-none><?php esc_html_e( 'No files match.', 'blkrm-portal' ); ?></p>
	<?php endif; ?>
</div>
<?php
// One viewer per page.
if ( empty( $GLOBALS['blkrm_viewer_printed'] ) ) :
	$GLOBALS['blkrm_viewer_printed'] = true;
	?>
	<dialog class="viewer" data-blkrm-viewer data-staff="<?php echo $fv_is_staff ? '1' : '0'; ?>" aria-labelledby="viewer-title">
		<div class="viewer__head">
			<div class="viewer__title">
				<span class="eyebrow" data-blkrm-viewer-meta></span>
				<h2 class="title" id="viewer-title" data-blkrm-viewer-name></h2>
			</div>
			<a class="btn btn--ghost btn--sm" href="#" data-blkrm-viewer-review hidden><?php echo Pages::icon( 'pin', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Comment', 'blkrm-portal' ); ?></a>
			<button type="button" class="btn btn--accent btn--sm" data-blkrm-viewer-download><?php echo Pages::icon( 'down', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Download', 'blkrm-portal' ); ?></button>
			<button type="button" class="icon-btn" data-blkrm-viewer-close aria-label="<?php esc_attr_e( 'Close', 'blkrm-portal' ); ?>"><?php echo Pages::icon( 'close', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
		</div>
		<div class="viewer__body">
			<div class="viewer__stage" data-blkrm-viewer-stage></div>
			<aside class="viewer__side">
				<h3 class="eyebrow"><?php esc_html_e( 'Versions', 'blkrm-portal' ); ?></h3>
				<ol class="versions" data-blkrm-viewer-versions></ol>
				<div class="uploader uploader--version" data-blkrm-version-uploader data-no-reload>
					<label class="btn btn--ghost btn--sm btn--file">
						<input type="file" class="sr-only" data-blkrm-file-input>
						<?php echo Pages::icon( 'upload', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Upload a new version', 'blkrm-portal' ); ?>
					</label>
					<label class="field">
						<span class="field__label"><?php esc_html_e( 'What changed? (optional)', 'blkrm-portal' ); ?></span>
						<input type="text" maxlength="200" data-blkrm-version-note>
					</label>
					<ul class="uploads" data-blkrm-upload-list aria-live="polite"></ul>
				</div>
				<?php if ( $fv_is_staff ) : ?>
					<form class="viewer__edit stack-sm" data-blkrm-file-edit>
						<h3 class="eyebrow"><?php esc_html_e( 'Name + folder', 'blkrm-portal' ); ?></h3>
						<label class="field"><span class="field__label"><?php esc_html_e( 'Name', 'blkrm-portal' ); ?></span><input type="text" name="name" maxlength="200" required></label>
						<label class="field"><span class="field__label"><?php esc_html_e( 'Folder', 'blkrm-portal' ); ?></span><input type="text" name="folder" maxlength="190" placeholder="<?php esc_attr_e( 'None', 'blkrm-portal' ); ?>"></label>
						<div class="row-between">
							<button type="submit" class="btn btn--ghost btn--sm"><?php esc_html_e( 'Save', 'blkrm-portal' ); ?></button>
							<button type="button" class="link link--danger small" data-blkrm-file-delete><?php esc_html_e( 'Delete file', 'blkrm-portal' ); ?></button>
						</div>
					</form>
				<?php endif; ?>
			</aside>
		</div>
	</dialog>
<?php endif; ?>
