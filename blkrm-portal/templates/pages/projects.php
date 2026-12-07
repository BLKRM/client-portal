<?php
/**
 * Projects: Board (one column per stage) and Grid (sortable, filterable
 * table). Staff drag cards between columns (or use "Move to"); clients see
 * the same board read-only. The chosen view is remembered per user.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$stages   = Projects::stages();
$keys     = array_keys( $stages );
$types    = Projects::types();
$is_staff = $ctx['is_staff'];
$view     = $ctx['view'];
$projects = $ctx['projects'];

$by_stage = array_fill_keys( $keys, array() );
$clients  = array();
$leads    = array();
$active   = 0;
foreach ( $projects as $p ) {
	$by_stage[ isset( $by_stage[ $p->stage ] ) ? $p->stage : 'discovery' ][] = $p;
	$clients[ (int) $p->org_id ] = $p->org_name;
	if ( $p->lead_user_id ) {
		$leads[ (int) $p->lead_user_id ] = $p->lead_name;
	}
	if ( 'delivered' !== $p->stage ) {
		++$active;
	}
}
asort( $clients );
asort( $leads );

$eyebrow = $is_staff ? __( 'All clients', 'blkrm-portal' ) : $ctx['org']->name;
/* translators: %d: number of active projects */
$eyebrow .= ' · ' . sprintf( _n( '%d active', '%d active', $active, 'blkrm-portal' ), $active );

/**
 * Client logo or initials block.
 *
 * @param object $p Project.
 */
$logo = static function ( $p ) {
	if ( $p->logo_url ) {
		return '<img class="card__logo" src="' . esc_url( $p->logo_url ) . '" alt="" width="28" height="28" loading="lazy">';
	}
	$style = preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $p->org_accent ) ? ' style="background:' . esc_attr( $p->org_accent ) . '"' : '';
	return '<span class="card__logo card__logo--text" aria-hidden="true"' . $style . '>' . esc_html( Pages::initials( $p->org_name ) ) . '</span>';
};
?>
<div class="page-head">
	<div class="stack-sm">
		<span class="eyebrow"><?php echo esc_html( $eyebrow ); ?></span>
		<h1 class="headline"><?php esc_html_e( 'Projects', 'blkrm-portal' ); ?><span class="dot">.</span></h1>
	</div>
	<div class="toolbar" data-blkrm-projects-tools>
		<div class="seg" role="group" aria-label="<?php esc_attr_e( 'View', 'blkrm-portal' ); ?>">
			<button type="button" class="seg__btn" data-blkrm-view="board" aria-pressed="<?php echo 'board' === $view ? 'true' : 'false'; ?>"><?php echo Pages::icon( 'board', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Board', 'blkrm-portal' ); ?></button>
			<button type="button" class="seg__btn" data-blkrm-view="grid" aria-pressed="<?php echo 'grid' === $view ? 'true' : 'false'; ?>"><?php echo Pages::icon( 'rows', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Grid', 'blkrm-portal' ); ?></button>
		</div>
		<?php if ( $is_staff ) : ?>
			<a class="btn btn--accent" href="<?php echo esc_url( admin_url( 'admin.php?page=blkrm-portal-projects&new=1' ) ); ?>" target="_blank" rel="noopener"><?php echo Pages::icon( 'add', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'New project', 'blkrm-portal' ); ?></a>
		<?php else : ?>
			<a class="btn btn--accent" href="<?php echo esc_url( Router::url( 'requests' ) ); ?>"><?php echo Pages::icon( 'add', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Request a project', 'blkrm-portal' ); ?></a>
		<?php endif; ?>
	</div>
</div>

<div class="filters" data-blkrm-filters>
	<label class="filter"><span><?php esc_html_e( 'Type', 'blkrm-portal' ); ?></span>
		<select data-filter="type">
			<option value=""><?php esc_html_e( 'All types', 'blkrm-portal' ); ?></option>
			<?php foreach ( $types as $k => $label ) : ?>
				<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
	</label>
	<?php if ( $is_staff && count( $clients ) > 1 ) : ?>
		<label class="filter"><span><?php esc_html_e( 'Client', 'blkrm-portal' ); ?></span>
			<select data-filter="org">
				<option value=""><?php esc_html_e( 'All clients', 'blkrm-portal' ); ?></option>
				<?php foreach ( $clients as $id => $name ) : ?>
					<option value="<?php echo (int) $id; ?>"><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
	<?php endif; ?>
	<label class="filter" data-grid-only<?php echo 'grid' === $view ? '' : ' hidden'; ?>><span><?php esc_html_e( 'Stage', 'blkrm-portal' ); ?></span>
		<select data-filter="stage">
			<option value=""><?php esc_html_e( 'All stages', 'blkrm-portal' ); ?></option>
			<?php foreach ( $stages as $k => $label ) : ?>
				<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
	</label>
	<?php if ( $leads ) : ?>
		<label class="filter"><span><?php esc_html_e( 'Lead', 'blkrm-portal' ); ?></span>
			<select data-filter="lead">
				<option value=""><?php esc_html_e( 'Anyone', 'blkrm-portal' ); ?></option>
				<?php foreach ( $leads as $id => $name ) : ?>
					<option value="<?php echo (int) $id; ?>"><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
	<?php endif; ?>
	<span class="filters__count muted small" data-blkrm-filter-count aria-live="polite"></span>
</div>

<?php if ( $is_staff ) : ?>
	<p class="muted small hint" data-board-only<?php echo 'board' === $view ? '' : ' hidden'; ?>>
		<?php
		printf(
			/* translators: %s: "Scope + Brief" */
			esc_html__( 'Drag a card to change its stage, or use Move to. Moving past %s needs the client’s approval of the scope and the brief.', 'blkrm-portal' ),
			'<strong>' . esc_html( $stages['scope'] ) . '</strong>'
		);
		?>
	</p>
<?php endif; ?>

<?php /* ---------- Board ---------- */ ?>
<div class="board-wrap" data-blkrm-board<?php echo 'board' === $view ? '' : ' hidden'; ?><?php echo $is_staff ? ' data-editable' : ''; ?>>
	<div class="board">
		<?php foreach ( $keys as $i => $k ) : ?>
			<section class="col" data-stage="<?php echo esc_attr( $k ); ?>" aria-labelledby="col-<?php echo esc_attr( $k ); ?>">
				<header class="col__head">
					<h2 class="col__title" id="col-<?php echo esc_attr( $k ); ?>"><span class="col__num"><?php echo esc_html( sprintf( '%02d', $i + 1 ) ); ?></span> <?php echo esc_html( $stages[ $k ] ); ?></h2>
					<span class="col__count" data-col-count><?php echo count( $by_stage[ $k ] ); ?></span>
				</header>
				<div class="col__cards" data-col-cards>
					<?php foreach ( $by_stage[ $k ] as $p ) : ?>
						<article class="card" data-project="<?php echo (int) $p->id; ?>" data-stage="<?php echo esc_attr( $p->stage ); ?>" data-org="<?php echo (int) $p->org_id; ?>" data-lead="<?php echo (int) $p->lead_user_id; ?>" data-types="<?php echo esc_attr( implode( ' ', Projects::parse_types( $p->type ) ) ); ?>"<?php echo $is_staff ? ' draggable="true"' : ''; ?>>
							<div class="card__top">
								<span class="card__client"><?php echo $logo( $p ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><span class="card__org"><?php echo esc_html( $p->org_name ); ?></span></span>
								<?php if ( $p->needs_approval ) : ?>
									<span class="flag"><?php esc_html_e( 'Approval', 'blkrm-portal' ); ?></span>
								<?php endif; ?>
							</div>
							<a class="card__name" href="<?php echo esc_url( Router::url( 'project/' . (int) $p->id ) ); ?>"><?php echo esc_html( $p->name ); ?></a>
							<span class="chip"><?php echo esc_html( Projects::type_labels( $p->type ) ); ?></span>
							<div class="card__progress">
								<span class="bar bar--grow" aria-hidden="true"><span class="bar__fill" style="width:<?php echo (int) $p->progress; ?>%"></span></span>
								<span class="small strong"><?php echo (int) $p->progress; ?>%</span>
							</div>
							<?php if ( $p->next_name ) : ?>
								<p class="card__next"><span class="muted"><?php esc_html_e( 'Next:', 'blkrm-portal' ); ?></span> <?php echo esc_html( $p->next_name ); ?><?php echo $p->next_date ? ' · ' . esc_html( Pages::short_date( $p->next_date ) ) : ''; ?></p>
							<?php endif; ?>
							<div class="card__foot">
								<span class="card__meta" title="<?php esc_attr_e( 'Due', 'blkrm-portal' ); ?>"><?php echo Pages::icon( 'cal', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo esc_html( Pages::short_date( $p->due_date ) ); ?></span>
								<?php if ( $p->open_todos ) : ?>
									<span class="card__meta" title="<?php esc_attr_e( 'Open to-dos', 'blkrm-portal' ); ?>"><?php echo Pages::icon( 'check', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo (int) $p->open_todos; ?><span class="sr-only"> <?php esc_html_e( 'open to-dos', 'blkrm-portal' ); ?></span></span>
								<?php endif; ?>
								<?php if ( $is_staff ) : ?>
									<label class="card__move">
										<span class="sr-only"><?php echo esc_html( sprintf( /* translators: %s: project name */ __( 'Move %s to', 'blkrm-portal' ), $p->name ) ); ?></span>
										<select data-blkrm-move="<?php echo (int) $p->id; ?>">
											<?php foreach ( $stages as $sk => $sl ) : ?>
												<option value="<?php echo esc_attr( $sk ); ?>" <?php selected( $p->stage, $sk ); ?>><?php echo esc_html( $sk === $p->stage ? __( 'Move to…', 'blkrm-portal' ) : $sl ); ?></option>
											<?php endforeach; ?>
										</select>
									</label>
								<?php elseif ( $p->lead_name ) : ?>
									<span class="card__meta" title="<?php esc_attr_e( 'Lead', 'blkrm-portal' ); ?>"><?php echo Pages::icon( 'user', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo esc_html( $p->lead_name ); ?></span>
								<?php endif; ?>
							</div>
						</article>
					<?php endforeach; ?>
					<p class="col__empty"<?php echo $by_stage[ $k ] ? ' hidden' : ''; ?>><?php esc_html_e( 'Nothing here yet', 'blkrm-portal' ); ?></p>
				</div>
			</section>
		<?php endforeach; ?>
	</div>
</div>

<?php /* ---------- Grid ---------- */ ?>
<div class="table-wrap" data-blkrm-grid<?php echo 'grid' === $view ? '' : ' hidden'; ?>>
	<table class="table table--grid">
		<thead>
			<tr>
				<?php
				$cols = array(
					'name'     => __( 'Project', 'blkrm-portal' ),
					'stage'    => __( 'Stage', 'blkrm-portal' ),
					'type'     => __( 'Type', 'blkrm-portal' ),
					'next'     => __( 'Next', 'blkrm-portal' ),
					'due'      => __( 'Due', 'blkrm-portal' ),
					'progress' => __( 'Progress', 'blkrm-portal' ),
					'lead'     => __( 'Lead', 'blkrm-portal' ),
				);
				foreach ( $cols as $ck => $cl ) :
					?>
					<th scope="col" aria-sort="<?php echo 'due' === $ck ? 'ascending' : 'none'; ?>"><button type="button" class="sort" data-sort="<?php echo esc_attr( $ck ); ?>"><?php echo esc_html( $cl ); ?> <span class="sort__arrow" aria-hidden="true"></span></button></th>
				<?php endforeach; ?>
			</tr>
		</thead>
		<tbody data-grid-body>
			<?php foreach ( $projects as $p ) : ?>
				<?php $idx = Projects::stage_index( $p->stage ); ?>
				<tr data-project="<?php echo (int) $p->id; ?>" data-stage="<?php echo esc_attr( $p->stage ); ?>" data-org="<?php echo (int) $p->org_id; ?>" data-lead="<?php echo (int) $p->lead_user_id; ?>" data-types="<?php echo esc_attr( implode( ' ', Projects::parse_types( $p->type ) ) ); ?>"
					data-sort-name="<?php echo esc_attr( strtolower( $p->name ) ); ?>" data-sort-stage="<?php echo (int) $idx; ?>" data-sort-type="<?php echo esc_attr( strtolower( Projects::type_labels( $p->type ) ) ); ?>" data-sort-next="<?php echo esc_attr( $p->next_date ? $p->next_date : '9999' ); ?>" data-sort-due="<?php echo esc_attr( $p->due_date ? $p->due_date : '9999' ); ?>" data-sort-progress="<?php echo (int) $p->progress; ?>" data-sort-lead="<?php echo esc_attr( strtolower( $p->lead_name ? $p->lead_name : '~' ) ); ?>">
					<td>
						<a class="list__title" href="<?php echo esc_url( Router::url( 'project/' . (int) $p->id ) ); ?>"><?php echo esc_html( $p->name ); ?></a>
						<div class="muted small"><?php echo esc_html( $p->org_name ); ?><?php if ( $p->needs_approval ) : ?> <span class="flag flag--sm"><?php esc_html_e( 'Approval', 'blkrm-portal' ); ?></span><?php endif; ?></div>
					</td>
					<td>
						<span class="steps" aria-hidden="true">
							<?php foreach ( $keys as $i => $k ) : ?>
								<span class="steps__s<?php echo $i < $idx ? ' is-done' : ( $i === $idx ? ' is-current' : '' ); ?>"></span>
							<?php endforeach; ?>
						</span>
						<span class="small strong" data-stage-label><?php echo esc_html( $stages[ $p->stage ] ?? $p->stage ); ?></span>
					</td>
					<td class="muted"><?php echo esc_html( Projects::type_labels( $p->type ) ); ?></td>
					<td><?php echo $p->next_name ? esc_html( $p->next_name ) . '<div class="muted small">' . esc_html( Pages::short_date( $p->next_date ) ) . '</div>' : '<span class="muted">—</span>'; ?></td>
					<td class="strong nowrap"><?php echo esc_html( Pages::date( $p->due_date ) ); ?></td>
					<td>
						<span class="card__progress">
							<span class="bar bar--grow" aria-hidden="true"><span class="bar__fill" style="width:<?php echo (int) $p->progress; ?>%"></span></span>
							<span class="small strong"><?php echo (int) $p->progress; ?>%</span>
						</span>
					</td>
					<td class="muted"><?php echo $p->lead_name ? esc_html( $p->lead_name ) : '—'; ?></td>
				</tr>
			<?php endforeach; ?>
			<tr class="grid-empty" data-grid-empty<?php echo $projects ? ' hidden' : ''; ?>><td colspan="7" class="empty"><?php echo $projects ? esc_html__( 'No projects match these filters.', 'blkrm-portal' ) : esc_html__( 'No projects yet.', 'blkrm-portal' ); ?></td></tr>
		</tbody>
	</table>
</div>

<div class="toast" data-blkrm-toast role="status" aria-live="polite" hidden></div>
