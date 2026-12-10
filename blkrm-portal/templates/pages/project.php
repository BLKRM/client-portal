<?php
/**
 * Project detail: header, approval banner, and tabs
 * (Overview · Timeline · To-dos · Files · Feedback · Messages · Activity).
 * Feedback and Messages arrive in later phases.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Data\Approvals;
use BLKRM\Portal\Data\Milestones;
use BLKRM\Portal\Data\Orgs;
use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$project   = $ctx['project'];
$pid       = (int) $project->id;
$is_staff  = $ctx['is_staff'];
$stages    = Projects::stages();
$keys      = array_keys( $stages );
$idx       = Projects::stage_index( $project->stage );
$org       = Orgs::get( (int) $project->org_id );
$kinds     = Approvals::gate_kinds();
$statuses  = Approvals::statuses();
$approvals = $ctx['approvals'];
$waiting   = array_filter( $approvals, static function ( $a ) { return $a && Approvals::IN_REVIEW === $a->status; } );
$tl        = $ctx['timeline'];
$proof_wait = count( array_filter( $ctx['proofs'], static function ( $p ) { return $p['round'] && Approvals::IN_REVIEW === $p['round']->status; } ) );
$open_todos = count( array_filter( $ctx['todos'], static function ( $t ) { return \BLKRM\Portal\Data\Todos::OPEN === $t->status; } ) );

$tabs = array(
	'overview' => __( 'Overview', 'blkrm-portal' ),
	'timeline' => __( 'Timeline', 'blkrm-portal' ),
	'todos'    => __( 'To-dos', 'blkrm-portal' ),
	'files'    => __( 'Files', 'blkrm-portal' ),
	'feedback' => __( 'Feedback', 'blkrm-portal' ),
	'messages' => __( 'Messages', 'blkrm-portal' ),
	'activity' => __( 'Activity', 'blkrm-portal' ),
);

/**
 * Approve / request-changes controls for one approval.
 *
 * @param object $a Approval row.
 */
$decide = static function ( $a ) use ( $is_staff ) {
	?>
	<form class="decide" data-blkrm-decide="<?php echo (int) $a->id; ?>">
		<div class="decide__btns">
			<button type="submit" class="btn btn--accent" name="decision" value="approved"><?php echo $is_staff ? esc_html__( 'Mark approved', 'blkrm-portal' ) : esc_html__( 'Approve', 'blkrm-portal' ); ?></button>
			<button type="button" class="btn btn--ghost" data-blkrm-changes><?php esc_html_e( 'Request changes', 'blkrm-portal' ); ?></button>
		</div>
		<div class="decide__note" hidden>
			<label class="field">
				<span class="field__label"><?php esc_html_e( 'What should change?', 'blkrm-portal' ); ?></span>
				<textarea name="note" rows="3"></textarea>
			</label>
			<button type="submit" class="btn btn--ghost" name="decision" value="changes_requested"><?php esc_html_e( 'Send change request', 'blkrm-portal' ); ?></button>
		</div>
		<?php if ( $is_staff ) : ?>
			<p class="muted small"><?php esc_html_e( 'You’re recording the client’s decision. It’s saved as “on the client’s behalf”.', 'blkrm-portal' ); ?></p>
		<?php endif; ?>
	</form>
	<?php
};
?>
<a class="back" href="<?php echo esc_url( Router::url( 'projects' ) ); ?>"><?php echo Pages::icon( 'back', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'All projects', 'blkrm-portal' ); ?></a>

<div class="page-head">
	<div class="stack-sm">
		<span class="eyebrow"><?php echo esc_html( ( $org ? $org->name : '' ) . ' · ' . Projects::type_labels( $project->type ) ); ?></span>
		<h1 class="headline"><?php echo esc_html( $project->name ); ?><span class="dot">.</span></h1>
		<p class="meta">
			<?php esc_html_e( 'Due', 'blkrm-portal' ); ?> <strong><?php echo esc_html( Pages::date( $project->due_date ) ); ?></strong>
			<?php if ( $ctx['lead'] ) : ?>
				&nbsp;·&nbsp; <?php esc_html_e( 'Lead', 'blkrm-portal' ); ?> <strong><?php echo esc_html( $ctx['lead'] ); ?></strong>
			<?php endif; ?>
			<?php if ( $project->start_date ) : ?>
				&nbsp;·&nbsp; <?php esc_html_e( 'Started', 'blkrm-portal' ); ?> <strong><?php echo esc_html( Pages::date( $project->start_date ) ); ?></strong>
			<?php endif; ?>
		</p>
	</div>
	<div class="head-side">
		<?php if ( $ctx['members'] ) : ?>
			<ul class="people" aria-label="<?php esc_attr_e( 'People on this project', 'blkrm-portal' ); ?>">
				<?php foreach ( array_slice( $ctx['members'], 0, 5 ) as $m ) : ?>
					<li class="people__p" title="<?php echo esc_attr( $m->display_name ); ?>"><span aria-hidden="true"><?php echo esc_html( Pages::initials( $m->display_name ) ); ?></span><span class="sr-only"><?php echo esc_html( $m->display_name ); ?></span></li>
				<?php endforeach; ?>
				<?php if ( count( $ctx['members'] ) > 5 ) : ?>
					<li class="people__p people__more">+<?php echo (int) ( count( $ctx['members'] ) - 5 ); ?></li>
				<?php endif; ?>
			</ul>
		<?php endif; ?>
		<details class="pdfpick" data-blkrm-pdfpick>
			<summary class="btn btn--ghost"><?php echo Pages::icon( 'down', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Download PDF', 'blkrm-portal' ); ?></summary>
			<form class="pdfpick__menu" method="get" action="<?php echo esc_url( Router::url( 'project/' . $pid . '/pdf' ) ); ?>">
				<fieldset class="stack-sm">
					<legend class="eyebrow"><?php esc_html_e( 'What to include', 'blkrm-portal' ); ?></legend>
					<?php
					$pdf_parts = array(
						'scope'    => array( __( 'Scope + Brief', 'blkrm-portal' ), __( 'Scope of work and creative brief, with approval status', 'blkrm-portal' ) ),
						'timeline' => array( __( 'Timeline', 'blkrm-portal' ), __( 'Gantt chart, milestones and to-dos', 'blkrm-portal' ) ),
						'both'     => array( __( 'Both', 'blkrm-portal' ), __( 'Everything, behind a project overview', 'blkrm-portal' ) ),
					);
					?>
					<?php foreach ( $pdf_parts as $pk => $pl ) : ?>
						<label class="pdfpick__opt"><input type="radio" name="part" value="<?php echo esc_attr( $pk ); ?>"<?php checked( 'both', $pk ); ?>> <span><strong><?php echo esc_html( $pl[0] ); ?></strong><span class="muted small"><?php echo esc_html( $pl[1] ); ?></span></span></label>
					<?php endforeach; ?>
				</fieldset>
				<button type="submit" class="btn btn--accent btn--block"><?php esc_html_e( 'Download', 'blkrm-portal' ); ?></button>
			</form>
		</details>
		<?php if ( $is_staff ) : ?>
			<a class="btn btn--ghost" href="<?php echo esc_url( Router::url( 'project/' . $pid . '/edit' ) ); ?>"><?php esc_html_e( 'Edit project', 'blkrm-portal' ); ?></a>
		<?php endif; ?>
	</div>
</div>

<?php foreach ( $waiting as $kind => $a ) : ?>
	<section class="banner" aria-label="<?php esc_attr_e( 'Approval needed', 'blkrm-portal' ); ?>">
		<div class="banner__text">
			<span class="flag"><?php esc_html_e( 'Approval', 'blkrm-portal' ); ?></span>
			<p>
				<strong><?php echo esc_html( $kinds[ $kind ] ); ?></strong>
				<?php
				if ( $ctx['can_approve'] && ! $is_staff ) {
					esc_html_e( 'is ready for your approval. Read it under Overview, then approve or ask for changes.', 'blkrm-portal' );
				} else {
					esc_html_e( 'is waiting for the client’s approval.', 'blkrm-portal' );
				}
				?>
			</p>
		</div>
		<?php if ( $ctx['can_approve'] ) : ?>
			<a class="btn btn--accent" href="#approve-<?php echo esc_attr( $kind ); ?>" data-blkrm-tab-link="overview"><?php esc_html_e( 'Review', 'blkrm-portal' ); ?></a>
		<?php endif; ?>
	</section>
<?php endforeach; ?>

<div class="tabs" data-blkrm-tabs>
	<div class="tabs__list" role="tablist" aria-label="<?php esc_attr_e( 'Project sections', 'blkrm-portal' ); ?>">
		<?php foreach ( $tabs as $tk => $tl_label ) : ?>
			<a class="tabs__tab" role="tab" id="tab-<?php echo esc_attr( $tk ); ?>" href="#<?php echo esc_attr( $tk ); ?>" aria-controls="panel-<?php echo esc_attr( $tk ); ?>" aria-selected="<?php echo 'overview' === $tk ? 'true' : 'false'; ?>"<?php echo 'overview' === $tk ? '' : ' tabindex="-1"'; ?>><?php echo esc_html( $tl_label ); ?><?php echo 'files' === $tk && $ctx['files'] ? ' <span class="tabs__n">' . count( $ctx['files'] ) . '</span>' : ''; ?><?php echo 'todos' === $tk && $open_todos ? ' <span class="tabs__n">' . (int) $open_todos . '</span>' : ''; ?><?php echo 'feedback' === $tk && $proof_wait ? ' <span class="tabs__n tabs__n--wait">' . (int) $proof_wait . '</span>' : ''; ?><?php echo 'messages' === $tk && $ctx['msg_unread'] ? ' <span class="tabs__n tabs__n--wait" data-blkrm-msg-badge>' . (int) $ctx['msg_unread'] . '<span class="sr-only"> ' . esc_html__( 'unread', 'blkrm-portal' ) . '</span></span>' : ''; ?></a>
		<?php endforeach; ?>
	</div>

	<?php /* ---------- Overview ---------- */ ?>
	<section class="tabs__panel stack" role="tabpanel" id="panel-overview" aria-labelledby="tab-overview">
		<div class="panel panel--pad stack-sm">
			<div class="row-between">
				<h2 class="title"><?php esc_html_e( 'Stage', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				<span class="small"><span class="muted"><?php esc_html_e( 'Progress', 'blkrm-portal' ); ?></span> <strong><?php echo (int) $ctx['progress']; ?>%</strong></span>
			</div>
			<ol class="tracker" aria-label="<?php esc_attr_e( 'Project stages', 'blkrm-portal' ); ?>">
				<?php foreach ( $keys as $i => $k ) : ?>
					<li class="tracker__s<?php echo $i < $idx ? ' is-done' : ( $i === $idx ? ' is-current' : '' ); ?>"<?php echo $i === $idx ? ' aria-current="step"' : ''; ?>>
						<span class="tracker__bar"></span>
						<span class="tracker__label"><?php echo esc_html( sprintf( '%02d', $i + 1 ) . '  ' . $stages[ $k ] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ol>
			<?php if ( $is_staff ) : ?>
				<label class="inline-field">
					<span><?php esc_html_e( 'Move to', 'blkrm-portal' ); ?></span>
					<select data-blkrm-move="<?php echo (int) $pid; ?>" data-reload>
						<?php foreach ( $stages as $sk => $sl ) : ?>
							<option value="<?php echo esc_attr( $sk ); ?>" <?php selected( $project->stage, $sk ); ?>><?php echo esc_html( $sl ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			<?php endif; ?>
		</div>

		<div class="panel panel--approvals">
			<div class="panel__head panel__head--ink">
				<h2 class="title"><?php esc_html_e( 'Scope + Brief approvals', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				<span class="small"><?php esc_html_e( 'Both are approved before design starts.', 'blkrm-portal' ); ?></span>
			</div>
			<ul class="approvals">
				<?php foreach ( $kinds as $kind => $kind_label ) : ?>
					<?php
					$a     = $approvals[ $kind ];
					$state = $a ? $a->status : 'draft';
					$text  = 'scope' === $kind ? (string) $project->scope : (string) $project->description;
					?>
					<li class="approval" id="approve-<?php echo esc_attr( $kind ); ?>">
						<div class="row-between">
							<h3 class="approval__title"><?php echo Pages::icon( 'twinkle', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo esc_html( $kind_label ); ?></h3>
							<span class="status status--<?php echo esc_attr( $state ); ?>"><?php echo esc_html( $statuses[ $state ] ); ?></span>
						</div>
						<?php if ( '' !== trim( wp_strip_all_tags( $a && Approvals::IN_REVIEW === $state ? (string) $a->snapshot : $text ) ) ) : ?>
							<div class="prose approval__text"><?php echo wp_kses_post( wpautop( $a && Approvals::IN_REVIEW === $state ? (string) $a->snapshot : $text ) ); ?></div>
						<?php else : ?>
							<p class="muted small"><?php echo $is_staff ? esc_html__( 'Not written yet. Add it with Edit project.', 'blkrm-portal' ) : esc_html__( 'BLKRM is still writing this.', 'blkrm-portal' ); ?></p>
						<?php endif; ?>
						<?php if ( $a && $a->decided_at ) : ?>
							<p class="muted small">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: status, 2: person, 3: date */
										__( '%1$s by %2$s on %3$s', 'blkrm-portal' ),
										$statuses[ $a->status ],
										$a->decided_name ? $a->decided_name : __( 'someone', 'blkrm-portal' ),
										mysql2date( 'M j, Y', get_date_from_gmt( $a->decided_at ) )
									) . ( $a->on_behalf ? ' ' . __( '(on the client’s behalf)', 'blkrm-portal' ) : '' )
								);
								?>
							</p>
							<?php if ( $a->note ) : ?>
								<blockquote class="quote"><?php echo esc_html( $a->note ); ?></blockquote>
							<?php endif; ?>
						<?php endif; ?>
						<?php if ( Approvals::IN_REVIEW === $state && $ctx['can_approve'] ) : ?>
							<?php $decide( $a ); ?>
						<?php elseif ( $is_staff && Approvals::IN_REVIEW !== $state ) : ?>
							<button type="button" class="btn btn--ghost" data-blkrm-request-approval="<?php echo esc_attr( $kind ); ?>" data-project="<?php echo (int) $pid; ?>"><?php echo Approvals::APPROVED === $state ? esc_html__( 'Send again', 'blkrm-portal' ) : esc_html__( 'Send for approval', 'blkrm-portal' ); ?></button>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( count( $ctx['history'] ) > 0 ) : ?>
				<details class="history">
					<summary><?php esc_html_e( 'Approval history', 'blkrm-portal' ); ?></summary>
					<ol class="history__list">
						<?php foreach ( $ctx['history'] as $h ) : ?>
							<li>
								<strong><?php echo esc_html( $kinds[ $h->kind ] ?? $h->kind ); ?></strong> ·
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: person, 2: date */
										__( 'sent by %1$s on %2$s', 'blkrm-portal' ),
										$h->requested_name ? $h->requested_name : '—',
										mysql2date( 'M j, Y', get_date_from_gmt( $h->requested_at ) )
									)
								);
								?>
								· <span class="status status--<?php echo esc_attr( $h->status ); ?>"><?php echo esc_html( $statuses[ $h->status ] ?? $h->status ); ?></span>
								<?php if ( $h->decided_at ) : ?>
									<?php echo esc_html( sprintf( /* translators: 1: person, 2: date */ __( 'by %1$s on %2$s', 'blkrm-portal' ), $h->decided_name ? $h->decided_name : '—', mysql2date( 'M j, Y', get_date_from_gmt( $h->decided_at ) ) ) . ( $h->on_behalf ? ' ' . __( '(on the client’s behalf)', 'blkrm-portal' ) : '' ) ); ?>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				</details>
			<?php endif; ?>
		</div>

		<?php $upcoming = array_values( array_filter( $ctx['milestones'], static function ( $m ) { return Milestones::DONE !== $m->status; } ) ); ?>
		<div class="panel">
			<div class="panel__head">
				<h2 class="title"><?php esc_html_e( 'Coming up', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				<a class="link small" href="#timeline" data-blkrm-tab-link="timeline"><?php esc_html_e( 'View timeline', 'blkrm-portal' ); ?></a>
			</div>
			<?php if ( ! $upcoming ) : ?>
				<p class="empty"><?php esc_html_e( 'No upcoming milestones.', 'blkrm-portal' ); ?></p>
			<?php else : ?>
				<ul class="list">
					<?php foreach ( array_slice( $upcoming, 0, 4 ) as $m ) : ?>
						<li class="list__row list__row--2"><span class="ms-name"><span class="diamond" aria-hidden="true"></span><?php echo esc_html( $m->name ); ?></span><span class="strong small"><?php echo esc_html( Pages::date( $m->due_date ) ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
	</section>

	<?php /* ---------- Timeline ---------- */ ?>
	<section class="tabs__panel stack" role="tabpanel" id="panel-timeline" aria-labelledby="tab-timeline">
		<div class="panel">
			<div class="panel__head">
				<h2 class="title"><?php esc_html_e( 'Timeline', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				<a class="link small pdf-link" href="<?php echo esc_url( add_query_arg( 'part', 'timeline', Router::url( 'project/' . $pid . '/pdf' ) ) ); ?>" data-blkrm-pdf-part="timeline"><?php echo Pages::icon( 'down', 13 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Download PDF', 'blkrm-portal' ); ?></a>
				<span class="legend small muted"><span class="legend__bar"></span> <?php esc_html_e( 'Phase', 'blkrm-portal' ); ?> <span class="diamond" aria-hidden="true"></span> <?php esc_html_e( 'Milestone', 'blkrm-portal' ); ?> <span class="legend__today"></span> <?php esc_html_e( 'Today', 'blkrm-portal' ); ?></span>
			</div>
			<?php if ( ! $tl ) : ?>
				<p class="empty"><?php echo $is_staff ? esc_html__( 'No dates yet. Add phase dates or milestones below.', 'blkrm-portal' ) : esc_html__( 'BLKRM hasn’t planned the dates yet.', 'blkrm-portal' ); ?></p>
			<?php else : ?>
				<div class="gantt-wrap">
					<div class="gantt" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: start date, 2: end date */ __( 'Timeline from %1$s to %2$s. The same dates are listed below.', 'blkrm-portal' ), Pages::date( $tl['from'] ), Pages::date( $tl['until'] ) ) ); ?>">
						<div class="gantt__row gantt__row--head">
							<span class="gantt__label"><?php echo 'week' === ( $tl['ticks'][0]['unit'] ?? 'week' ) ? esc_html__( 'Week of', 'blkrm-portal' ) : esc_html__( 'Month', 'blkrm-portal' ); ?></span>
							<span class="gantt__track">
								<?php foreach ( $tl['ticks'] as $tick ) : ?>
									<span class="gantt__tick" style="left:<?php echo esc_attr( $tick['left'] ); ?>%"><?php echo esc_html( date_i18n( 'week' === $tick['unit'] ? 'M j' : 'M Y', strtotime( $tick['date'] ) ) ); ?></span>
								<?php endforeach; ?>
							</span>
						</div>
						<?php foreach ( $tl['rows'] as $stage => $row ) : ?>
							<?php $si = Projects::stage_index( $stage ); ?>
							<div class="gantt__row">
								<span class="gantt__label<?php echo $si === $idx ? ' is-current' : ''; ?>"><?php echo esc_html( sprintf( '%02d', $si + 1 ) . ' ' . $stages[ $stage ] ); ?></span>
								<span class="gantt__track">
									<?php foreach ( $tl['ticks'] as $tick ) : ?>
										<span class="gantt__grid" style="left:<?php echo esc_attr( $tick['left'] ); ?>%"></span>
									<?php endforeach; ?>
									<?php if ( $row ) : ?>
										<span class="gantt__bar<?php echo $si < $idx ? ' is-done' : ( $si === $idx ? ' is-current' : '' ); ?><?php echo $row['width'] < 8 ? ( $row['left'] + $row['width'] > 85 ? ' is-narrow is-end' : ' is-narrow' ) : ''; ?>" style="left:<?php echo esc_attr( $row['left'] ); ?>%;width:<?php echo esc_attr( $row['width'] ); ?>%" title="<?php echo esc_attr( Pages::short_date( $row['start'] ) . ' – ' . Pages::short_date( $row['end'] ) ); ?>"><span class="gantt__range"><?php echo esc_html( Pages::short_date( $row['start'] ) . ' – ' . Pages::short_date( $row['end'] ) ); ?></span></span>
									<?php endif; ?>
								</span>
							</div>
						<?php endforeach; ?>
						<div class="gantt__row gantt__row--marks">
							<span class="gantt__label"><?php esc_html_e( 'Milestones', 'blkrm-portal' ); ?></span>
							<span class="gantt__track">
								<?php foreach ( $tl['marks'] as $mark ) : ?>
									<span class="gantt__mark<?php echo $mark['done'] ? ' is-done' : ''; ?>" style="left:<?php echo esc_attr( $mark['left'] ); ?>%" title="<?php echo esc_attr( $mark['name'] . ' · ' . Pages::short_date( $mark['date'] ) ); ?>"><span class="diamond"></span></span>
								<?php endforeach; ?>
							</span>
						</div>
						<?php if ( null !== $tl['today'] ) : ?>
							<span class="gantt__today-wrap" aria-hidden="true"><span class="gantt__today" style="left:<?php echo esc_attr( $tl['today'] ); ?>%"><span><?php esc_html_e( 'Today', 'blkrm-portal' ); ?></span></span></span>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>
		</div>

		<div class="panel">
			<div class="panel__head">
				<h2 class="title"><?php esc_html_e( 'Milestones', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				<span class="muted small"><?php esc_html_e( 'Also shown on your Home calendar', 'blkrm-portal' ); ?></span>
			</div>
			<?php if ( ! $ctx['milestones'] ) : ?>
				<p class="empty"><?php esc_html_e( 'No milestones yet.', 'blkrm-portal' ); ?></p>
			<?php else : ?>
				<ul class="list" data-blkrm-milestones>
					<?php foreach ( $ctx['milestones'] as $m ) : ?>
						<?php $done = Milestones::DONE === $m->status; ?>
						<li class="list__row ms<?php echo $done ? ' is-done' : ''; ?>" data-milestone="<?php echo (int) $m->id; ?>">
							<?php if ( $is_staff ) : ?>
								<label class="check ms-name"><input type="checkbox" data-blkrm-ms-done <?php checked( $done ); ?>> <span><?php echo esc_html( $m->name ); ?></span></label>
							<?php else : ?>
								<span class="ms-name"><span class="diamond<?php echo $done ? ' is-done' : ''; ?>" aria-hidden="true"></span><?php echo esc_html( $m->name ); ?><?php echo $done ? ' <span class="sr-only">' . esc_html__( '(done)', 'blkrm-portal' ) . '</span>' : ''; ?></span>
							<?php endif; ?>
							<span class="strong small nowrap"><?php echo esc_html( Pages::date( $m->due_date ) ); ?></span>
							<?php if ( $is_staff ) : ?>
								<button type="button" class="icon-btn icon-btn--sm" data-blkrm-ms-delete aria-label="<?php echo esc_attr( sprintf( /* translators: %s: milestone */ __( 'Remove %s', 'blkrm-portal' ), $m->name ) ); ?>"><?php echo Pages::icon( 'trash', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
							<?php else : ?>
								<span></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $is_staff ) : ?>
				<form class="inline-form" data-blkrm-ms-add="<?php echo (int) $pid; ?>">
					<label class="field field--grow"><span class="field__label"><?php esc_html_e( 'New milestone', 'blkrm-portal' ); ?></span><input type="text" name="name" required maxlength="255" placeholder="<?php esc_attr_e( 'e.g. First proof to client', 'blkrm-portal' ); ?>"></label>
					<label class="field"><span class="field__label"><?php esc_html_e( 'Date', 'blkrm-portal' ); ?></span><input type="date" name="due_date"></label>
					<button type="submit" class="btn btn--accent"><?php esc_html_e( 'Add', 'blkrm-portal' ); ?></button>
				</form>
			<?php endif; ?>
		</div>

		<?php if ( $is_staff ) : ?>
			<details class="panel phase-edit">
				<summary class="panel__head"><span class="title"><?php esc_html_e( 'Phase dates', 'blkrm-portal' ); ?><span class="dot">.</span></span> <span class="muted small"><?php esc_html_e( 'Moving a card fills these in automatically', 'blkrm-portal' ); ?></span></summary>
				<form class="phase-form" data-blkrm-phases="<?php echo (int) $pid; ?>">
					<table class="table table--compact">
						<thead><tr><th scope="col"><?php esc_html_e( 'Stage', 'blkrm-portal' ); ?></th><th scope="col"><?php esc_html_e( 'Starts', 'blkrm-portal' ); ?></th><th scope="col"><?php esc_html_e( 'Ends', 'blkrm-portal' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $ctx['phases'] as $stage => $dates ) : ?>
								<tr>
									<th scope="row"><?php echo esc_html( $stages[ $stage ] ); ?></th>
									<td><input type="date" name="<?php echo esc_attr( $stage ); ?>[start]" value="<?php echo esc_attr( (string) $dates['start'] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: stage */ __( '%s starts', 'blkrm-portal' ), $stages[ $stage ] ) ); ?>"></td>
									<td><input type="date" name="<?php echo esc_attr( $stage ); ?>[end]" value="<?php echo esc_attr( (string) $dates['end'] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: stage */ __( '%s ends', 'blkrm-portal' ), $stages[ $stage ] ) ); ?>"></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<div class="phase-form__foot"><button type="submit" class="btn btn--accent"><?php esc_html_e( 'Save dates', 'blkrm-portal' ); ?></button></div>
				</form>
			</details>
		<?php endif; ?>
	</section>

	<?php /* ---------- To-dos ---------- */ ?>
	<section class="tabs__panel stack" role="tabpanel" id="panel-todos" aria-labelledby="tab-todos">
		<?php
		$tv_todos    = $ctx['todos'];
		$tv_is_staff = $is_staff;
		$tv_project  = false;
		$tv_projects = array();
		$tv_fixed    = $project;
		include BLKRM_PORTAL_DIR . 'templates/parts/todos.php';
		?>
	</section>

	<?php /* ---------- Files ---------- */ ?>
	<section class="tabs__panel stack-sm" role="tabpanel" id="panel-files" aria-labelledby="tab-files">
		<div class="panel">
			<div class="panel__head">
				<h2 class="title"><?php esc_html_e( 'Files', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				<span class="muted small"><?php echo Pages::icon( 'lock', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo esc_html( sprintf( /* translators: %d: hours */ __( 'Encrypted · download links last %d hours', 'blkrm-portal' ), (int) ( \BLKRM\Portal\Files\SignedUrl::default_ttl() / 3600 ) ) ); ?></span>
			</div>

			<?php
			$fv_files    = $ctx['files'];
			$fv_id       = 'project-files';
			$fv_is_staff = $is_staff;
			$fv_target   = array( 'project-id' => $pid );
			$fv_group    = 'folder';
			$fv_empty    = __( 'No files yet.', 'blkrm-portal' );
			include BLKRM_PORTAL_DIR . 'templates/parts/files.php';
			?>
		</div>
		<p class="small muted"><?php echo Pages::icon( 'book', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Logos, guidelines and fonts live in the', 'blkrm-portal' ); ?> <a class="link" href="<?php echo esc_url( add_query_arg( 'org', (int) $project->org_id, Router::url( 'files' ) ) . '#library' ); ?>"><?php esc_html_e( 'Brand Library', 'blkrm-portal' ); ?></a>.</p>
	</section>

	<?php /* ---------- Feedback: proofs, rounds, pinned comments ---------- */ ?>
	<section class="tabs__panel stack-sm" role="tabpanel" id="panel-feedback" aria-labelledby="tab-feedback">
		<div class="panel">
			<div class="panel__head">
				<h2 class="title"><?php esc_html_e( 'Proofs + feedback', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				<span class="muted small"><?php esc_html_e( 'Pin comments on images and PDF pages. Each round of changes is R1, R2…', 'blkrm-portal' ); ?></span>
			</div>
			<?php if ( ! $ctx['proofs'] ) : ?>
				<p class="empty"><?php echo $is_staff ? esc_html__( 'Upload an image or PDF under Files, then open it here to send it to the client for review.', 'blkrm-portal' ) : esc_html__( 'Nothing to review yet. When BLKRM sends you a proof, it shows up here.', 'blkrm-portal' ); ?></p>
			<?php else : ?>
				<ul class="files proofs">
					<?php
					$pf_links = new \BLKRM\Portal\Files\DownloadService();
					foreach ( $ctx['proofs'] as $pf ) :
						$f     = $pf['file'];
						$r     = $pf['round'];
						$thumb = '';
						if ( 'image' === \BLKRM\Portal\Data\Files::preview_kind( $f->mime, $f->name ) ) {
							$link  = $pf_links->link( get_current_user_id(), (int) $f->id, 0, true, HOUR_IN_SECONDS );
							$thumb = is_array( $link ) ? $link['url'] : '';
						}
						$wait = $r && Approvals::IN_REVIEW === $r->status;
						$meta = array( 'v' . (int) $f->version );
						if ( '' !== (string) $f->folder ) {
							array_unshift( $meta, $f->folder );
						}
						if ( $pf['open'] ) {
							/* translators: %d: number of open comments */
							$meta[] = sprintf( _n( '%d open comment', '%d open comments', $pf['open'], 'blkrm-portal' ), $pf['open'] );
						}
						?>
						<li class="file proof">
							<?php if ( $thumb ) : ?>
								<img class="file__thumb" src="<?php echo esc_url( $thumb ); ?>" alt="" loading="lazy" width="44" height="44">
							<?php else : ?>
								<span class="file__ext" aria-hidden="true"><?php echo esc_html( substr( strtoupper( (string) pathinfo( $f->name, PATHINFO_EXTENSION ) ), 0, 4 ) ); ?></span>
							<?php endif; ?>
							<span class="file__info">
								<a class="file__name" href="<?php echo esc_url( Router::url( 'review/' . (int) $f->id ) ); ?>"><?php echo esc_html( $f->name ); ?></a>
								<span class="muted small"><?php echo esc_html( implode( ' · ', $meta ) ); ?></span>
							</span>
							<?php if ( $r ) : ?>
								<span class="round">R<?php echo (int) $r->round; ?></span>
								<span class="status status--<?php echo esc_attr( $r->status ); ?>"><?php echo esc_html( $statuses[ $r->status ] ?? $r->status ); ?></span>
							<?php elseif ( $is_staff ) : ?>
								<span class="muted small nowrap"><?php esc_html_e( 'Not sent', 'blkrm-portal' ); ?></span>
							<?php endif; ?>
							<a class="btn btn--sm <?php echo $wait && ! $is_staff ? 'btn--accent' : 'btn--ghost'; ?>" href="<?php echo esc_url( Router::url( 'review/' . (int) $f->id ) ); ?>"><?php echo Pages::icon( 'pin', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo $wait && ! $is_staff ? esc_html__( 'Review', 'blkrm-portal' ) : esc_html__( 'Open', 'blkrm-portal' ); ?></a>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
	</section>
	<section class="tabs__panel" role="tabpanel" id="panel-messages" aria-labelledby="tab-messages">
		<div class="panel chat" data-blkrm-messages="<?php echo (int) $project->id; ?>" data-me="<?php echo (int) $ctx['user']->ID; ?>">
			<div class="chat__scroll" data-blkrm-chat-scroll>
				<button type="button" class="btn btn--ghost btn--sm chat__more" data-blkrm-chat-more hidden><?php esc_html_e( 'Load earlier messages', 'blkrm-portal' ); ?></button>
				<ol class="chat__list" data-blkrm-chat-list aria-live="polite" aria-label="<?php esc_attr_e( 'Messages', 'blkrm-portal' ); ?>"></ol>
				<p class="empty chat__empty" data-blkrm-chat-empty hidden><?php echo $ctx['is_staff'] ? esc_html__( 'No messages yet. Start the conversation with the client’s team.', 'blkrm-portal' ) : esc_html__( 'No messages yet. Ask BLKRM anything about this project here.', 'blkrm-portal' ); ?></p>
			</div>
			<?php if ( $ctx['preview'] ) : ?>
				<p class="chat__note muted small"><?php esc_html_e( 'Sending is off while you preview the client’s view.', 'blkrm-portal' ); ?></p>
			<?php else : ?>
				<form class="chat__compose" data-blkrm-chat-form>
					<label class="sr-only" for="chat-body"><?php esc_html_e( 'Message', 'blkrm-portal' ); ?></label>
					<div class="chat__field">
						<textarea id="chat-body" rows="2" maxlength="5000" placeholder="<?php esc_attr_e( 'Write a message. Type @ to mention someone.', 'blkrm-portal' ); ?>" data-blkrm-chat-body></textarea>
						<ul class="chat__mention" role="listbox" aria-label="<?php esc_attr_e( 'People', 'blkrm-portal' ); ?>" data-blkrm-chat-mention hidden></ul>
					</div>
					<ul class="uploads chat__files" data-blkrm-chat-files></ul>
					<div class="chat__bar">
						<label class="btn btn--ghost btn--sm chat__attach">
							<?php echo Pages::icon( 'clip', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<span><?php esc_html_e( 'Attach', 'blkrm-portal' ); ?></span>
							<input type="file" multiple class="sr-only" data-blkrm-chat-input>
						</label>
						<span class="muted small chat__hint"><?php esc_html_e( 'Enter to send · Shift+Enter for a new line', 'blkrm-portal' ); ?></span>
						<button type="submit" class="btn btn--accent btn--sm" data-blkrm-chat-send><?php echo Pages::icon( 'send', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <span><?php esc_html_e( 'Send', 'blkrm-portal' ); ?></span></button>
					</div>
				</form>
			<?php endif; ?>
		</div>
	</section>

	<?php /* ---------- Activity ---------- */ ?>
	<section class="tabs__panel" role="tabpanel" id="panel-activity" aria-labelledby="tab-activity">
		<div class="panel">
			<?php if ( ! $ctx['activity'] ) : ?>
				<p class="empty"><?php esc_html_e( 'Nothing has happened yet.', 'blkrm-portal' ); ?></p>
			<?php else : ?>
				<ol class="feed">
					<?php foreach ( $ctx['activity'] as $ev ) : ?>
						<li class="feed__item">
							<span class="avatar avatar--sm" aria-hidden="true"><?php echo esc_html( Pages::initials( $ev->display_name ? $ev->display_name : '?' ) ); ?></span>
							<span class="feed__text"><strong><?php echo esc_html( $ev->display_name ? $ev->display_name : __( 'Someone', 'blkrm-portal' ) ); ?></strong> <?php echo esc_html( Pages::activity_text( $ev, $is_staff ) ); ?></span>
							<time class="muted small nowrap" datetime="<?php echo esc_attr( mysql2date( 'c', $ev->created_at ) ); ?>"><?php echo esc_html( mysql2date( 'M j, g:i a', get_date_from_gmt( $ev->created_at ) ) ); ?></time>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</div>
	</section>
</div>

<div class="toast" data-blkrm-toast role="status" aria-live="polite" hidden></div>
