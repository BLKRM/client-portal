<?php
/**
 * Home: greeting and stats, the month calendar (click a day for its date
 * box), approvals waiting, my to-dos and recent activity. Staff can narrow
 * everything to one client.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Data\Approvals;
use BLKRM\Portal\Data\Calendar;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$is_staff = $ctx['is_staff'];
$active   = array_filter( $ctx['projects'], static function ( $p ) { return 'delivered' !== $p->stage; } );
$first    = strtok( (string) $ctx['user']->display_name, ' ' );
$hour     = (int) current_time( 'G' );
$greeting = $hour < 12 ? __( 'Good morning', 'blkrm-portal' ) : ( $hour < 18 ? __( 'Good afternoon', 'blkrm-portal' ) : __( 'Good evening', 'blkrm-portal' ) );
$kinds    = Approvals::gate_kinds();
$month    = $ctx['month'];
$month_ts = strtotime( $month . '-01 12:00:00' );
$base     = $ctx['filter'] ? array( 'client' => $ctx['filter'] ) : array();
$url      = static function ( $m ) use ( $base ) {
	return add_query_arg( array_merge( $base, array( 'month' => $m ) ), Router::url() );
};
$item_kinds = array(
	'milestone' => __( 'Milestone', 'blkrm-portal' ),
	'approval'  => __( 'Needs approval', 'blkrm-portal' ),
	'phase'     => __( 'Phase', 'blkrm-portal' ),
	'todo'      => __( 'To-do', 'blkrm-portal' ),
);
$awaiting = count( $ctx['waiting'] ) + ( $is_staff ? 0 : count( $ctx['mine'] ) );
?>
<div class="page-head">
	<div class="stack-sm">
		<span class="eyebrow"><?php echo esc_html( strtoupper( date_i18n( 'l · F j, Y' ) ) ); ?></span>
		<h1 class="headline"><?php echo esc_html( $greeting . ', ' . $first ); ?><span class="dot">.</span></h1>
	</div>
	<div class="stats">
		<div class="stat"><span class="stat__n"><?php echo (int) count( $active ); ?></span><span class="stat__l"><?php esc_html_e( 'Active projects', 'blkrm-portal' ); ?></span></div>
		<div class="stat"><span class="stat__n"><?php echo (int) $awaiting; ?></span><span class="stat__l"><?php echo $is_staff ? esc_html__( 'Awaiting clients', 'blkrm-portal' ) : esc_html__( 'Awaiting you', 'blkrm-portal' ); ?></span></div>
		<div class="stat"><span class="stat__n"><?php echo (int) $ctx['upcoming']; ?></span><span class="stat__l"><?php esc_html_e( 'Due in 14 days', 'blkrm-portal' ); ?></span></div>
	</div>
</div>

<?php if ( $is_staff ) : ?>
	<form class="filters" method="get" action="<?php echo esc_url( Router::url() ); ?>" data-blkrm-autosubmit>
		<input type="hidden" name="month" value="<?php echo esc_attr( $month ); ?>">
		<label class="filter">
			<span class="sr-only"><?php esc_html_e( 'Client', 'blkrm-portal' ); ?></span>
			<select name="client">
				<option value="0"><?php esc_html_e( 'All clients', 'blkrm-portal' ); ?></option>
				<?php foreach ( $ctx['orgs'] as $o ) : ?>
					<option value="<?php echo (int) $o->id; ?>"<?php selected( (int) $o->id, (int) $ctx['filter'] ); ?>><?php echo esc_html( $o->name ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<noscript><button type="submit" class="btn btn--ghost"><?php esc_html_e( 'Filter', 'blkrm-portal' ); ?></button></noscript>
	</form>
<?php endif; ?>

<div class="home-grid">
	<section class="panel cal" aria-labelledby="cal-title" data-blkrm-cal>
		<div class="cal__head">
			<div class="cal__title-row">
				<h2 id="cal-title" class="title title--lg"><?php echo esc_html( date_i18n( 'F Y', $month_ts ) ); ?><span class="dot">.</span></h2>
				<div class="cal__nav">
					<a class="icon-btn" href="<?php echo esc_url( $url( Calendar::shift( $month, -1 ) ) ); ?>" aria-label="<?php esc_attr_e( 'Previous month', 'blkrm-portal' ); ?>"><?php echo Pages::icon( 'prev', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></a>
					<a class="icon-btn" href="<?php echo esc_url( $url( Calendar::shift( $month, 1 ) ) ); ?>" aria-label="<?php esc_attr_e( 'Next month', 'blkrm-portal' ); ?>"><?php echo Pages::icon( 'next', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></a>
					<?php if ( substr( $ctx['today'], 0, 7 ) !== $month ) : ?>
						<a class="link small" href="<?php echo esc_url( $url( substr( $ctx['today'], 0, 7 ) ) ); ?>"><?php esc_html_e( 'Today', 'blkrm-portal' ); ?></a>
					<?php endif; ?>
				</div>
			</div>
			<div class="cal__legend">
				<span><span class="mark mark--milestone" aria-hidden="true"></span><?php esc_html_e( 'Milestone', 'blkrm-portal' ); ?></span>
				<span><span class="mark mark--approval" aria-hidden="true"></span><?php esc_html_e( 'Needs approval', 'blkrm-portal' ); ?></span>
				<span><span class="mark mark--phase" aria-hidden="true"></span><?php esc_html_e( 'Phase', 'blkrm-portal' ); ?></span>
				<span><span class="mark mark--todo" aria-hidden="true"></span><?php esc_html_e( 'To-do', 'blkrm-portal' ); ?></span>
			</div>
		</div>
		<div class="cal__body">
			<div class="cal__dow" aria-hidden="true">
				<?php foreach ( $ctx['grid']['weeks'][0] as $cell ) : ?>
					<span><?php echo esc_html( strtoupper( date_i18n( 'D', strtotime( $cell['date'] . ' 12:00:00' ) ) ) ); ?></span>
				<?php endforeach; ?>
			</div>
			<div class="cal__grid">
				<?php foreach ( $ctx['grid']['weeks'] as $week ) : ?>
					<?php foreach ( $week as $cell ) : ?>
						<?php
						$items = $ctx['days'][ $cell['date'] ] ?? array();
						$cls   = 'cal__cell' . ( $cell['in_month'] ? '' : ' is-out' ) . ( $cell['today'] ? ' is-today' : '' );
						$long  = date_i18n( 'l, F j', strtotime( $cell['date'] . ' 12:00:00' ) );
						?>
						<?php if ( $items ) : ?>
							<button type="button" class="<?php echo esc_attr( $cls ); ?>" data-day="<?php echo esc_attr( $cell['date'] ); ?>" aria-expanded="false" aria-controls="day-<?php echo esc_attr( $cell['date'] ); ?>" aria-label="<?php echo esc_attr( $long . ', ' . sprintf( /* translators: %d: count */ _n( '%d item', '%d items', count( $items ), 'blkrm-portal' ), count( $items ) ) ); ?>">
						<?php else : ?>
							<div class="<?php echo esc_attr( $cls ); ?>">
						<?php endif; ?>
							<span class="cal__num"<?php echo $cell['today'] ? ' title="' . esc_attr__( 'Today', 'blkrm-portal' ) . '"' : ''; ?>><?php echo (int) $cell['day']; ?></span>
							<?php foreach ( array_slice( $items, 0, 2 ) as $it ) : ?>
								<span class="cal__chip"><span class="mark mark--<?php echo esc_attr( $it['kind'] ); ?>" style="--c: <?php echo esc_attr( $it['color'] ); ?>" aria-hidden="true"></span><span class="cal__chip-label<?php echo $it['done'] ? ' is-done' : ''; ?>"><?php echo esc_html( $it['label'] ); ?></span></span>
							<?php endforeach; ?>
							<?php if ( count( $items ) > 2 ) : ?>
								<span class="cal__more"><?php echo esc_html( sprintf( /* translators: %d: count */ __( '+%d more', 'blkrm-portal' ), count( $items ) - 2 ) ); ?></span>
							<?php endif; ?>
							<?php if ( $items ) : ?>
								<span class="cal__dots" aria-hidden="true">
									<?php foreach ( array_slice( $items, 0, 4 ) as $it ) : ?>
										<span class="mark mark--<?php echo esc_attr( $it['kind'] ); ?>" style="--c: <?php echo esc_attr( $it['color'] ); ?>"></span>
									<?php endforeach; ?>
								</span>
							<?php endif; ?>
						<?php echo $items ? '</button>' : '</div>'; ?>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</div>

			<?php foreach ( $ctx['days'] as $date => $items ) : ?>
				<?php $long = date_i18n( 'l, F j', strtotime( $date . ' 12:00:00' ) ); ?>
				<div class="daybox" id="day-<?php echo esc_attr( $date ); ?>" role="dialog" aria-label="<?php echo esc_attr( $long ); ?>" data-daybox="<?php echo esc_attr( $date ); ?>" hidden>
					<div class="daybox__head">
						<span class="title"><?php echo esc_html( $long ); ?><span class="dot">.</span></span>
						<button type="button" class="icon-btn icon-btn--sm" data-daybox-close aria-label="<?php esc_attr_e( 'Close', 'blkrm-portal' ); ?>"><?php echo Pages::icon( 'close', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></button>
					</div>
					<ul class="daybox__list">
						<?php foreach ( $items as $it ) : ?>
							<?php $purl = Router::url( 'project/' . (int) $it['project_id'] ); ?>
							<li class="daybox__item">
								<div class="daybox__what">
									<span class="mark mark--<?php echo esc_attr( $it['kind'] ); ?> mark--lg" style="--c: <?php echo esc_attr( $it['color'] ); ?>" aria-hidden="true"></span>
									<div class="stack-xs">
										<span class="strong<?php echo $it['done'] ? ' is-done' : ''; ?>"><?php echo esc_html( $it['label'] ); ?></span>
										<span class="muted small"><?php echo esc_html( $it['project'] . ' · ' . $it['client'] ); ?></span>
										<span class="eyebrow"><?php echo esc_html( $item_kinds[ $it['kind'] ] . ( $it['done'] ? ' · ' . __( 'Done', 'blkrm-portal' ) : '' ) ); ?></span>
									</div>
								</div>
								<div class="daybox__actions">
									<a class="btn btn--accent btn--sm" href="<?php echo esc_url( 'approval' === $it['kind'] ? $purl . '#overview' : $purl ); ?>"><?php esc_html_e( 'Open project', 'blkrm-portal' ); ?></a>
									<a class="btn btn--ghost btn--sm" href="<?php echo esc_url( $purl . '#timeline' ); ?>"><?php esc_html_e( 'View timeline', 'blkrm-portal' ); ?></a>
								</div>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endforeach; ?>
			<?php if ( ! $ctx['days'] ) : ?>
				<p class="empty cal__empty"><?php esc_html_e( 'Nothing scheduled this month.', 'blkrm-portal' ); ?></p>
			<?php endif; ?>
		</div>
	</section>

	<aside class="home-side">
		<?php if ( $ctx['waiting'] && ! $is_staff ) : ?>
			<?php $a = $ctx['waiting'][0]; ?>
			<div class="await">
				<span class="eyebrow eyebrow--dark"><?php esc_html_e( 'Awaiting your approval', 'blkrm-portal' ); ?></span>
				<span class="await__title"><?php echo esc_html( Approvals::label( $a ) ); ?><span class="dot">.</span></span>
				<span class="await__text">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: project, 2: date */
							__( '%1$s · sent %2$s.', 'blkrm-portal' ),
							$a->project->name,
							mysql2date( 'D, M j', get_date_from_gmt( $a->requested_at ) )
						)
					);
					?>
				</span>
				<a class="btn btn--accent" href="<?php echo esc_url( Router::url( Approvals::path( $a ) ) . ( Approvals::PROOF === $a->kind ? '' : '#approve-' . $a->kind ) ); ?>"><?php esc_html_e( 'Review', 'blkrm-portal' ); ?></a>
				<?php if ( count( $ctx['waiting'] ) > 1 ) : ?>
					<ul class="await__more">
						<?php foreach ( array_slice( $ctx['waiting'], 1 ) as $w ) : ?>
							<li><a href="<?php echo esc_url( Router::url( Approvals::path( $w ) ) . ( Approvals::PROOF === $w->kind ? '' : '#approve-' . $w->kind ) ); ?>"><?php echo esc_html( Approvals::label( $w ) . ' · ' . $w->project->name ); ?> →</a></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		<?php elseif ( $ctx['waiting'] ) : ?>
			<section class="panel" aria-labelledby="wait-title">
				<div class="panel__head"><h2 id="wait-title" class="title"><?php esc_html_e( 'Waiting on clients', 'blkrm-portal' ); ?><span class="dot">.</span></h2></div>
				<ul class="list">
					<?php foreach ( $ctx['waiting'] as $w ) : ?>
						<li class="list__row list__row--stack">
							<a class="list__title" href="<?php echo esc_url( Router::url( Approvals::path( $w ) ) . ( Approvals::PROOF === $w->kind ? '' : '#overview' ) ); ?>"><?php echo esc_html( Approvals::label( $w ) ); ?> · <?php echo esc_html( $w->project->name ); ?></a>
							<span class="muted small"><?php echo esc_html( $w->project->org_name . ' · ' . sprintf( /* translators: %s: date */ __( 'sent %s', 'blkrm-portal' ), mysql2date( 'M j', get_date_from_gmt( $w->requested_at ) ) ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>

		<section class="panel" aria-labelledby="todo-title">
			<div class="panel__head">
				<h2 id="todo-title" class="title"><?php esc_html_e( 'My to-dos', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				<a class="link small" href="<?php echo esc_url( Router::url( 'todos' ) ); ?>"><?php esc_html_e( 'View all →', 'blkrm-portal' ); ?></a>
			</div>
			<?php if ( ! $ctx['mine'] ) : ?>
				<p class="empty"><?php esc_html_e( 'Nothing assigned to you. Nice.', 'blkrm-portal' ); ?></p>
			<?php else : ?>
				<ul class="mini-todos">
					<?php foreach ( array_slice( $ctx['mine'], 0, 6 ) as $todo ) : ?>
						<li data-todo="<?php echo (int) $todo->id; ?>">
							<label class="mini-todo">
								<input type="checkbox" data-blkrm-todo-done>
								<span class="stack-xs">
									<span class="mini-todo__title"><?php echo esc_html( $todo->title ); ?></span>
									<span class="muted small"><?php echo esc_html( $todo->project_name ); ?><?php if ( $todo->due_date ) : ?> · <span class="<?php echo $todo->due_date < $ctx['today'] ? 'is-late' : 'strong'; ?>"><?php echo esc_html( Pages::short_date( $todo->due_date ) ); ?></span><?php endif; ?></span>
								</span>
							</label>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>

		<section class="panel" aria-labelledby="act-title">
			<div class="panel__head"><h2 id="act-title" class="title"><?php esc_html_e( 'Recent activity', 'blkrm-portal' ); ?><span class="dot">.</span></h2></div>
			<?php if ( ! $ctx['activity'] ) : ?>
				<p class="empty"><?php esc_html_e( 'Nothing has happened yet.', 'blkrm-portal' ); ?></p>
			<?php else : ?>
				<ol class="feed feed--compact">
					<?php foreach ( $ctx['activity'] as $ev ) : ?>
						<li class="feed__item">
							<span class="avatar avatar--sm" aria-hidden="true"><?php echo esc_html( Pages::initials( $ev->display_name ? $ev->display_name : '?' ) ); ?></span>
							<span class="stack-xs">
								<span class="feed__text"><strong><?php echo esc_html( $ev->display_name ? $ev->display_name : __( 'Someone', 'blkrm-portal' ) ); ?></strong> <?php echo esc_html( Pages::activity_text( $ev, $is_staff ) ); ?> · <a class="strong" href="<?php echo esc_url( Router::url( 'project/' . (int) $ev->project_id ) ); ?>"><?php echo esc_html( $ev->project_name ); ?></a></span>
								<time class="muted small" datetime="<?php echo esc_attr( mysql2date( 'c', $ev->created_at ) ); ?>"><?php echo esc_html( sprintf( /* translators: %s: time span */ __( '%s ago', 'blkrm-portal' ), human_time_diff( strtotime( $ev->created_at . ' UTC' ) ) ) ); ?></time>
							</span>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</section>
	</aside>
</div>
<div class="toast" data-blkrm-toast role="status" aria-live="polite" hidden></div>
