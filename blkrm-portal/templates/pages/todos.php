<?php
/**
 * To-dos page. Staff can narrow it to one client.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Data\Todos;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$open = count( array_filter( $ctx['todos'], static function ( $t ) { return Todos::OPEN === $t->status; } ) );
?>
<div class="page-head">
	<div class="stack-sm">
		<span class="eyebrow">
			<?php
			echo esc_html(
				$ctx['is_staff']
					? sprintf( /* translators: %d: count */ _n( '%d open to-do', '%d open to-dos', $open, 'blkrm-portal' ), $open )
					: ( $ctx['org'] ? $ctx['org']->name : '' )
			);
			?>
		</span>
		<h1 class="headline"><?php esc_html_e( 'To-dos', 'blkrm-portal' ); ?><span class="dot">.</span></h1>
	</div>
</div>

<?php
$snap  = $ctx['snapshot'];
$q     = array_filter(
	array(
		'client' => $ctx['filter'] ? (int) $ctx['filter'] : '',
		'who'    => $ctx['who'] ?? '',
		'sort'   => 'due' === ( $ctx['sort'] ?? 'due' ) ? '' : $ctx['sort'],
	),
	'strlen'
);
$tiles = array(
	'today' => array( $snap['today'], __( 'Due today', 'blkrm-portal' ), '' ),
	''      => array( $snap['open'], __( 'Open to-dos', 'blkrm-portal' ), '' ),
	'late'  => array( $snap['late'], __( 'Past due', 'blkrm-portal' ), $snap['late'] ? 'stat--late' : '' ),
	'soon'  => array( $snap['soon'], __( 'Due in 2 days', 'blkrm-portal' ), $snap['soon'] ? 'stat--soon' : '' ),
);
?>
<div class="stats stats--todos" role="group" aria-label="<?php esc_attr_e( 'Today’s snapshot', 'blkrm-portal' ); ?>">
	<?php foreach ( $tiles as $tk => $tile ) : ?>
		<?php
		$cls = trim( 'stat ' . $tile[2] );
		if ( $ctx['is_staff'] ) :
			$on   = ( $ctx['due'] ?? '' ) === $tk;
			$href = add_query_arg( $tk ? array_merge( $q, array( 'due' => $tk ) ) : $q, Router::url( 'todos' ) );
			?>
			<a class="<?php echo esc_attr( $cls . ' stat--link' . ( $on ? ' is-on' : '' ) ); ?>" href="<?php echo esc_url( $href ); ?>"<?php echo $on ? ' aria-current="true"' : ''; ?>>
				<span class="stat__n"><?php echo (int) $tile[0]; ?></span><span class="stat__l"><?php echo esc_html( $tile[1] ); ?></span>
			</a>
		<?php else : ?>
			<div class="<?php echo esc_attr( $cls ); ?>"><span class="stat__n"><?php echo (int) $tile[0]; ?></span><span class="stat__l"><?php echo esc_html( $tile[1] ); ?></span></div>
		<?php endif; ?>
	<?php endforeach; ?>
</div>

<?php if ( $ctx['is_staff'] ) : ?>
	<form class="filters" method="get" action="<?php echo esc_url( Router::url( 'todos' ) ); ?>" data-blkrm-autosubmit>
		<label class="filter">
			<span class="sr-only"><?php esc_html_e( 'Client', 'blkrm-portal' ); ?></span>
			<select name="client">
				<option value="0"><?php esc_html_e( 'All clients', 'blkrm-portal' ); ?></option>
				<?php foreach ( $ctx['orgs'] as $o ) : ?>
					<option value="<?php echo (int) $o->id; ?>"<?php selected( (int) $o->id, (int) $ctx['filter'] ); ?>><?php echo esc_html( $o->name ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label class="filter">
			<span class="sr-only"><?php esc_html_e( 'Assignee', 'blkrm-portal' ); ?></span>
			<select name="who">
				<option value=""><?php esc_html_e( 'Everyone', 'blkrm-portal' ); ?></option>
				<?php foreach ( $ctx['staff'] as $u ) : ?>
					<option value="<?php echo (int) $u->ID; ?>"<?php selected( (string) (int) $u->ID, $ctx['who'] ); ?>><?php echo esc_html( (int) $u->ID === get_current_user_id() ? sprintf( /* translators: %s: name */ __( '%s (me)', 'blkrm-portal' ), $u->display_name ) : $u->display_name ); ?></option>
				<?php endforeach; ?>
				<option value="clients"<?php selected( 'clients', $ctx['who'] ); ?>><?php esc_html_e( 'Assigned to clients', 'blkrm-portal' ); ?></option>
				<option value="none"<?php selected( 'none', $ctx['who'] ); ?>><?php esc_html_e( 'Unassigned', 'blkrm-portal' ); ?></option>
			</select>
		</label>
		<label class="filter">
			<span class="sr-only"><?php esc_html_e( 'Due', 'blkrm-portal' ); ?></span>
			<select name="due">
				<option value=""><?php esc_html_e( 'Any due date', 'blkrm-portal' ); ?></option>
				<option value="late"<?php selected( 'late', $ctx['due'] ); ?>><?php esc_html_e( 'Past due', 'blkrm-portal' ); ?></option>
				<option value="today"<?php selected( 'today', $ctx['due'] ); ?>><?php esc_html_e( 'Due today', 'blkrm-portal' ); ?></option>
				<option value="soon"<?php selected( 'soon', $ctx['due'] ); ?>><?php esc_html_e( 'Due in the next 2 days', 'blkrm-portal' ); ?></option>
				<option value="week"<?php selected( 'week', $ctx['due'] ); ?>><?php esc_html_e( 'Due in the next 7 days', 'blkrm-portal' ); ?></option>
				<option value="none"<?php selected( 'none', $ctx['due'] ); ?>><?php esc_html_e( 'No due date', 'blkrm-portal' ); ?></option>
			</select>
		</label>
		<label class="filter">
			<span class="filter__label"><?php esc_html_e( 'Sort', 'blkrm-portal' ); ?></span>
			<select name="sort">
				<option value="due"<?php selected( 'due', $ctx['sort'] ); ?>><?php esc_html_e( 'Due date', 'blkrm-portal' ); ?></option>
				<option value="assignee"<?php selected( 'assignee', $ctx['sort'] ); ?>><?php esc_html_e( 'Assignee', 'blkrm-portal' ); ?></option>
				<option value="client"<?php selected( 'client', $ctx['sort'] ); ?>><?php esc_html_e( 'Client', 'blkrm-portal' ); ?></option>
			</select>
		</label>
		<noscript><button type="submit" class="btn btn--ghost"><?php esc_html_e( 'Filter', 'blkrm-portal' ); ?></button></noscript>
		<?php if ( $ctx['filter'] || $ctx['who'] || $ctx['due'] || 'due' !== $ctx['sort'] ) : ?>
			<a class="link small" href="<?php echo esc_url( Router::url( 'todos' ) ); ?>"><?php esc_html_e( 'Clear', 'blkrm-portal' ); ?></a>
		<?php endif; ?>
		<span class="filters__count muted small"><?php esc_html_e( 'Done to-dos stay listed for 14 days.', 'blkrm-portal' ); ?></span>
	</form>
<?php endif; ?>

<div class="stack">
	<?php
	$tv_todos    = $ctx['todos'];
	$tv_is_staff = $ctx['is_staff'];
	$tv_project  = true;
	$tv_projects = $ctx['projects'];
	$tv_fixed    = null;
	$tv_empty    = ( $ctx['filter'] || $ctx['who'] || $ctx['due'] ) ? __( 'No to-dos match these filters.', 'blkrm-portal' ) : '';
	$tv_group    = $ctx['is_staff'] && 'due' !== $ctx['sort'] ? $ctx['sort'] : '';
	include BLKRM_PORTAL_DIR . 'templates/parts/todos.php';
	?>
</div>
<div class="toast" data-blkrm-toast role="status" aria-live="polite" hidden></div>
