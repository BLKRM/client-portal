<?php
/**
 * Resources: what BLKRM picked for this client, and the library free for
 * every client. Staff add, edit, publish and see how often each was opened.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Data\Resources;
use BLKRM\Portal\Files\UploadService;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$rs_kinds   = Resources::kinds();
$rs_formats = Resources::formats();
$rs_mine    = array_values( array_filter( $ctx['resources'], static function ( $r ) { return (int) $r->org_id > 0; } ) );
$rs_free    = array_values( array_filter( $ctx['resources'], static function ( $r ) { return 0 === (int) $r->org_id; } ) );
$rs_icons   = array(
	'training'  => '<path d="M6 4l14 8-14 8z"/>',
	'workshop'  => '<path d="M6 4l14 8-14 8z"/>',
	'worksheet' => '<path d="M4 12l5 5L20 6"/>',
	'template'  => '<path d="M4 4h16v16H4zM4 10h16M4 15h16M10 4v16"/>',
	'guide'     => '<path d="M4 4h6a2 2 0 0 1 2 2v14a2 2 0 0 0-2-2H4zM20 4h-6a2 2 0 0 0-2 2v14a2 2 0 0 1 2-2h6z"/>',
);

/**
 * The resource form (add or edit).
 *
 * @param object|null $r     Resource.
 * @param array       $ctx   Context.
 */
$rs_form = static function ( $r, $ctx ) use ( $rs_kinds, $rs_formats ) {
	$id = $r ? (int) $r->id : 0;
	?>
	<form class="res-form" data-blkrm-resource-form="<?php echo (int) $id; ?>">
		<div class="grid-2">
			<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Title', 'blkrm-portal' ); ?> *</span><input name="title" required maxlength="255" value="<?php echo esc_attr( $r ? $r->title : '' ); ?>"></label>
			<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Kind', 'blkrm-portal' ); ?></span>
				<select name="kind">
					<?php foreach ( $rs_kinds as $key => $k ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"<?php selected( $r ? $r->kind : 'guide', $key ); ?>><?php echo esc_html( $k['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</div>
		<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Short description', 'blkrm-portal' ); ?></span><textarea name="description" rows="2"><?php echo esc_textarea( $r ? $r->description : '' ); ?></textarea></label>
		<div class="grid-2">
			<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Format', 'blkrm-portal' ); ?></span>
				<select name="format">
					<?php foreach ( $rs_formats as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"<?php selected( $r ? $r->format : 'file', $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Link (for a link or a YouTube / Vimeo video)', 'blkrm-portal' ); ?></span><input name="url" type="url" inputmode="url" placeholder="https://" value="<?php echo esc_attr( $r ? $r->url : '' ); ?>"></label>
		</div>
		<div class="grid-2">
			<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Detail line (optional)', 'blkrm-portal' ); ?></span><input name="meta" maxlength="120" placeholder="<?php esc_attr_e( 'e.g. Video · 58 min, or PDF + fillable · 12 pages', 'blkrm-portal' ); ?>" value="<?php echo esc_attr( $r ? $r->meta : '' ); ?>"></label>
			<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Who sees it', 'blkrm-portal' ); ?></span>
				<select name="org_id">
					<option value="0"><?php esc_html_e( 'Every client', 'blkrm-portal' ); ?></option>
					<?php foreach ( $ctx['orgs'] as $o ) : ?>
						<option value="<?php echo (int) $o->id; ?>"<?php selected( $r ? (int) $r->org_id : 0, (int) $o->id ); ?>><?php echo esc_html( sprintf( /* translators: %s: client */ __( 'Only %s', 'blkrm-portal' ), $o->name ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</div>
		<label class="check"><input type="checkbox" name="published" value="1"<?php checked( $r ? (int) $r->published : 0, 1 ); ?>> <?php esc_html_e( 'Published (clients can see it)', 'blkrm-portal' ); ?></label>
		<div class="row-gap">
			<button type="submit" class="btn btn--accent btn--sm"><?php echo esc_html( $r ? __( 'Save', 'blkrm-portal' ) : __( 'Add resource', 'blkrm-portal' ) ); ?></button>
			<?php if ( $r ) : ?>
				<button type="button" class="btn btn--ghost btn--sm btn--danger" data-blkrm-resource-delete="<?php echo (int) $id; ?>"><?php esc_html_e( 'Delete', 'blkrm-portal' ); ?></button>
			<?php else : ?>
				<span class="hint"><?php esc_html_e( 'After adding it, attach the file from its card.', 'blkrm-portal' ); ?></span>
			<?php endif; ?>
		</div>
	</form>
	<?php
};

/**
 * One card.
 *
 * @param object $r   Resource.
 * @param array  $ctx Context.
 */
$rs_card = static function ( $r, $ctx ) use ( $rs_kinds, $rs_icons, $rs_form ) {
	$kind = $rs_kinds[ $r->kind ] ?? $rs_kinds['guide'];
	$meta = (string) $r->meta;
	if ( '' === $meta && $r->file ) {
		$meta = strtoupper( (string) pathinfo( $r->file->name, PATHINFO_EXTENSION ) ) . ' · ' . size_format( (int) $r->file->size, 1 );
	} elseif ( '' === $meta && 'video' === $r->format ) {
		$meta = __( 'Video', 'blkrm-portal' );
	}
	$ready    = $r->file || '' !== (string) $r->url;
	$external = ! $r->file && 'link' === $r->format;
	?>
	<article class="res res--<?php echo esc_attr( $r->kind ); ?><?php echo (int) $r->published ? '' : ' is-draft'; ?>" data-kind="<?php echo esc_attr( $r->kind ); ?>">
		<div class="res__cover">
			<span class="res__icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><?php echo $rs_icons[ $r->kind ] ?? $rs_icons['guide']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></svg></span>
			<?php if ( (int) $r->published && Resources::is_new( $r->published_at, $ctx['now'] ) ) : ?>
				<span class="res__new"><?php esc_html_e( 'New', 'blkrm-portal' ); ?></span>
			<?php endif; ?>
		</div>
		<div class="res__body">
			<span class="res__kind"><?php echo esc_html( $kind['label'] ); ?></span>
			<h3 class="res__title"><?php echo esc_html( $r->title ); ?></h3>
			<?php if ( '' !== (string) $r->description ) : ?>
				<p class="res__desc"><?php echo esc_html( $r->description ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== $meta ) : ?>
				<span class="res__meta"><?php echo esc_html( $meta ); ?></span>
			<?php endif; ?>
			<?php if ( $ctx['is_staff'] ) : ?>
				<span class="res__tags">
					<span class="tag"><?php echo esc_html( (int) $r->org_id ? sprintf( /* translators: %s: client */ __( '%s only', 'blkrm-portal' ), $r->org_name ) : __( 'All clients', 'blkrm-portal' ) ); ?></span>
					<?php if ( ! (int) $r->published ) : ?><span class="tag tag--warn"><?php esc_html_e( 'Draft', 'blkrm-portal' ); ?></span><?php endif; ?>
					<?php if ( ! $ready ) : ?><span class="tag tag--warn"><?php esc_html_e( 'No file or link yet', 'blkrm-portal' ); ?></span><?php endif; ?>
					<span class="tag"><?php echo esc_html( sprintf( /* translators: %d: count */ _n( 'Opened %d time', 'Opened %d times', (int) $r->opens, 'blkrm-portal' ), (int) $r->opens ) ); ?></span>
				</span>
			<?php endif; ?>
		</div>
		<?php if ( $ready ) : ?>
			<a class="res__cta" href="<?php echo esc_url( Router::url( 'resource/' . (int) $r->id ) ); ?>"<?php echo $external ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo esc_html( $kind['cta'] ); ?> <span aria-hidden="true">→</span><?php echo $external ? '<span class="sr-only"> ' . esc_html__( '(opens in a new tab)', 'blkrm-portal' ) . '</span>' : ''; ?></a>
		<?php endif; ?>
		<?php if ( $ctx['is_staff'] ) : ?>
			<details class="res__edit">
				<summary><?php esc_html_e( 'Edit', 'blkrm-portal' ); ?></summary>
				<?php $rs_form( $r, $ctx ); ?>
				<div class="uploader uploader--flat" data-blkrm-uploader data-resource-id="<?php echo (int) $r->id; ?>">
					<label class="dropzone dropzone--sm">
						<input type="file" class="sr-only" data-blkrm-file-input>
						<span class="dropzone__title"><?php echo esc_html( $r->file ? __( 'Replace the file', 'blkrm-portal' ) : __( 'Attach the file or video', 'blkrm-portal' ) ); ?></span>
						<span class="muted small"><?php echo esc_html( $r->file ? $r->file->name : sprintf( /* translators: %s: size */ __( 'Up to %s', 'blkrm-portal' ), size_format( UploadService::max_file_bytes() ) ) ); ?></span>
					</label>
					<ul class="uploads" data-blkrm-upload-list aria-live="polite"></ul>
				</div>
			</details>
		<?php endif; ?>
	</article>
	<?php
};

$rs_count = count( $ctx['resources'] );
?>
<div class="page-head">
	<div class="stack-sm res-intro">
		<span class="eyebrow">
			<?php
			echo esc_html(
				$ctx['is_staff']
					? sprintf( /* translators: %d: count */ _n( 'All clients · %d resource', 'All clients · %d resources', $rs_count, 'blkrm-portal' ), $rs_count )
					: ( $ctx['org'] ? $ctx['org']->name . ' · ' . __( 'From BLKRM', 'blkrm-portal' ) : '' )
			);
			?>
		</span>
		<h1 class="headline"><?php esc_html_e( 'Resources', 'blkrm-portal' ); ?><span class="dot">.</span></h1>
		<p class="lede"><?php esc_html_e( 'Trainings, recorded workshops, worksheets + templates to keep your brand strong between projects. On the house.', 'blkrm-portal' ); ?></p>
	</div>
	<?php if ( $ctx['is_staff'] ) : ?>
		<button type="button" class="btn btn--accent" data-blkrm-toggle="#res-add" aria-expanded="false" aria-controls="res-add"><?php echo Pages::icon( 'add', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Add resource', 'blkrm-portal' ); ?></button>
	<?php endif; ?>
</div>

<?php if ( $ctx['is_staff'] ) : ?>
	<section id="res-add" class="panel panel--pad stack-sm" hidden>
		<h2 class="title"><?php esc_html_e( 'New resource', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
		<?php $rs_form( null, $ctx ); ?>
	</section>
<?php endif; ?>

<div class="chips" role="group" aria-label="<?php esc_attr_e( 'Filter resources', 'blkrm-portal' ); ?>">
	<button type="button" class="chip-btn" data-blkrm-res-filter="all" aria-pressed="true"><?php esc_html_e( 'All', 'blkrm-portal' ); ?></button>
	<?php foreach ( $rs_kinds as $key => $k ) : ?>
		<button type="button" class="chip-btn" data-blkrm-res-filter="<?php echo esc_attr( $key ); ?>" aria-pressed="false"><?php echo esc_html( $k['plural'] ); ?></button>
	<?php endforeach; ?>
</div>

<?php if ( $rs_mine ) : ?>
	<section class="shelf" aria-labelledby="shelf-mine" data-blkrm-shelf>
		<div class="shelf__head">
			<h2 id="shelf-mine" class="title"><?php echo esc_html( $ctx['is_staff'] ? __( 'Shared with one client', 'blkrm-portal' ) : __( 'Picked for you', 'blkrm-portal' ) ); ?><span class="dot">.</span></h2>
			<span class="muted small"><?php echo esc_html( $ctx['is_staff'] ? __( 'Only that client sees these', 'blkrm-portal' ) : sprintf( /* translators: %s: client */ __( 'Shared by BLKRM for %s', 'blkrm-portal' ), $ctx['org'] ? $ctx['org']->name : '' ) ); ?></span>
		</div>
		<div class="shelf__grid">
			<?php foreach ( $rs_mine as $r ) { $rs_card( $r, $ctx ); } ?>
		</div>
		<p class="muted" data-blkrm-shelf-empty hidden><?php esc_html_e( 'Nothing in this category yet.', 'blkrm-portal' ); ?></p>
	</section>
<?php endif; ?>

<section class="shelf" aria-labelledby="shelf-free" data-blkrm-shelf>
	<div class="shelf__head">
		<h2 id="shelf-free" class="title"><?php esc_html_e( 'Free for every client', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
		<span class="muted small"><?php esc_html_e( 'Value-add trainings + tools from BLKRM', 'blkrm-portal' ); ?></span>
	</div>
	<div class="shelf__grid">
		<?php foreach ( $rs_free as $r ) { $rs_card( $r, $ctx ); } ?>
	</div>
	<p class="muted" data-blkrm-shelf-empty<?php echo $rs_free ? ' hidden' : ''; ?>><?php echo esc_html( $rs_free ? __( 'Nothing in this category yet.', 'blkrm-portal' ) : __( 'New trainings and tools land here. Check back soon.', 'blkrm-portal' ) ); ?></p>
</section>
<div class="toast" data-blkrm-toast role="status" aria-live="polite" hidden></div>
