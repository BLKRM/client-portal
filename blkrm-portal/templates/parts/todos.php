<?php
/**
 * To-do lists, shared by the To-dos page and a project's To-dos tab.
 *
 * Clients: "For your team" (their own to-dos, tickable) and "BLKRM is on
 * it" (staff to-dos marked visible, read-only).
 * Staff: every to-do with assignee, due date and the "Visible to client"
 * switch, inline editing, and an add form.
 *
 * @package BLKRM\Portal
 *
 * @var object[]    $tv_todos     To-dos (Todos::query rows).
 * @var bool        $tv_is_staff  Viewer is staff.
 * @var bool        $tv_project   Show the project name on each row.
 * @var object[]    $tv_projects  Projects for the add form (staff), or array().
 * @var object|null $tv_fixed     Fixed project for the add form (project tab), or null.
 * @var string      $tv_group     Optional: 'assignee' or 'client' to head each group (staff).
 * @var string      $tv_empty     Optional: empty-list text for staff.
 */

use BLKRM\Portal\Data\Orgs;
use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Data\Todos;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$tv_today = current_time( 'Y-m-d' );

$tv_group = isset( $tv_group ) ? (string) $tv_group : '';
$tv_empty = isset( $tv_empty ) ? (string) $tv_empty : '';

// Past due: red. Due today or within Todos::SOON_DAYS: amber.
$tv_due = static function ( $todo ) use ( $tv_today ) {
	if ( ! $todo->due_date ) {
		return '<span class="muted">—</span>';
	}
	$urgency = Todos::urgency( $todo, $tv_today );
	$label   = esc_html( Pages::short_date( $todo->due_date ) );
	if ( 'late' === $urgency ) {
		return '<span class="is-late">' . $label . '<span class="sr-only"> ' . esc_html__( '(past due)', 'blkrm-portal' ) . '</span></span>';
	}
	if ( 'soon' === $urgency ) {
		$days = Todos::days_left( $todo, $tv_today );
		$when = 0 === $days ? __( 'today', 'blkrm-portal' ) : ( 1 === $days ? __( 'tomorrow', 'blkrm-portal' ) : __( 'in 2 days', 'blkrm-portal' ) );
		return '<span class="is-soon" title="' . esc_attr( sprintf( /* translators: %s: today / tomorrow / in 2 days */ __( 'Due %s', 'blkrm-portal' ), $when ) ) . '">' . $label . '<span class="sr-only"> ' . esc_html( sprintf( /* translators: %s: today / tomorrow / in 2 days */ __( '(due %s)', 'blkrm-portal' ), $when ) ) . '</span></span>';
	}
	return '<span>' . $label . '</span>';
};

// Group heading for the staff list when sorted by assignee or client.
$tv_group_key = static function ( $todo ) use ( $tv_group ) {
	if ( 'client' === $tv_group ) {
		return (string) $todo->org_name;
	}
	return $todo->assignee_id && $todo->assignee_name ? (string) $todo->assignee_name : __( 'Unassigned', 'blkrm-portal' );
};
$tv_group_counts = array();
if ( $tv_group ) {
	foreach ( $tv_todos as $todo ) {
		$k = $tv_group_key( $todo );
		if ( ! isset( $tv_group_counts[ $k ] ) ) {
			$tv_group_counts[ $k ] = array( 'open' => 0, 'late' => 0 );
		}
		if ( Todos::OPEN === $todo->status ) {
			++$tv_group_counts[ $k ]['open'];
		}
		if ( 'late' === Todos::urgency( $todo, $tv_today ) ) {
			++$tv_group_counts[ $k ]['late'];
		}
	}
}

$tv_who = static function ( $todo ) {
	if ( ! $todo->assignee_id || ! $todo->assignee_name ) {
		return '<span class="muted">' . esc_html__( 'Unassigned', 'blkrm-portal' ) . '</span>';
	}
	return '<span class="avatar avatar--xs" aria-hidden="true">' . esc_html( Pages::initials( $todo->assignee_name ) ) . '</span>' . esc_html( $todo->assignee_name );
};

$tv_meta = static function ( $todo ) use ( $tv_project, $tv_is_staff ) {
	$bits = array();
	if ( $tv_project ) {
		$bits[] = '<a href="' . esc_url( Router::url( 'project/' . (int) $todo->project_id ) . '#todos' ) . '">' . esc_html( $todo->project_name ) . '</a>';
		if ( $tv_is_staff ) {
			$bits[] = esc_html( $todo->org_name );
		}
	}
	return implode( ' · ', $bits );
};

/*
 * Assignee <select>: BLKRM staff, then each client's team in an optgroup
 * tagged with its org, so the add form can offer only the chosen
 * project's team.
 */
$tv_people = array();
$tv_staff  = null;
$tv_select = static function ( $org_ids, $selected, $attrs = '' ) use ( &$tv_people, &$tv_staff ) {
	if ( null === $tv_staff ) {
		$tv_staff = array();
		foreach ( Projects::staff_users() as $u ) {
			$tv_staff[ (int) $u->ID ] = $u->display_name;
		}
	}
	$staff = $tv_staff;
	$html  = '<select name="assignee_id" ' . $attrs . '>';
	$html .= '<option value="0"' . selected( 0, (int) $selected, false ) . '>' . esc_html__( 'Unassigned', 'blkrm-portal' ) . '</option>';
	$html .= '<optgroup label="BLKRM" data-org="0">';
	foreach ( $staff as $id => $name ) {
		$html .= '<option value="' . (int) $id . '" data-kind="staff"' . selected( $id, (int) $selected, false ) . '>' . esc_html( $name ) . '</option>';
	}
	$html .= '</optgroup>';
	foreach ( array_unique( $org_ids ) as $org_id ) {
		if ( ! isset( $tv_people[ $org_id ] ) ) {
			$org                  = Orgs::get( $org_id );
			$tv_people[ $org_id ] = array(
				'name'    => $org ? $org->name : '',
				'members' => $org ? Orgs::members( $org_id ) : array(),
			);
		}
		if ( ! $tv_people[ $org_id ]['members'] ) {
			continue;
		}
		$html .= '<optgroup label="' . esc_attr( $tv_people[ $org_id ]['name'] ) . '" data-org="' . (int) $org_id . '">';
		foreach ( $tv_people[ $org_id ]['members'] as $m ) {
			$html .= '<option value="' . (int) $m->user_id . '" data-kind="client"' . selected( (int) $m->user_id, (int) $selected, false ) . '>' . esc_html( $m->display_name ) . '</option>';
		}
		$html .= '</optgroup>';
	}
	return $html . '</select>';
};

if ( ! $tv_is_staff ) :
	$tv_team   = array_filter( $tv_todos, static function ( $t ) { return (int) $t->for_client; } );
	$tv_shared = array_filter( $tv_todos, static function ( $t ) { return ! (int) $t->for_client && Todos::OPEN === $t->status; } );
	$tv_open   = count( array_filter( $tv_team, static function ( $t ) { return Todos::OPEN === $t->status; } ) );
	?>
	<section class="panel" aria-labelledby="todos-team">
		<div class="panel__head">
			<h2 id="todos-team" class="title"><?php esc_html_e( 'For your team', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
			<span class="muted small"><?php echo esc_html( sprintf( /* translators: %d: count */ _n( '%d open', '%d open', $tv_open, 'blkrm-portal' ), $tv_open ) ); ?></span>
		</div>
		<?php if ( ! $tv_team ) : ?>
			<p class="empty"><?php esc_html_e( 'Nothing for your team right now.', 'blkrm-portal' ); ?></p>
		<?php else : ?>
			<ul class="todos">
				<?php foreach ( $tv_team as $todo ) : ?>
					<li class="todo<?php echo Todos::DONE === $todo->status ? ' is-done' : ''; ?>" data-todo="<?php echo (int) $todo->id; ?>">
						<input type="checkbox" class="todo__check" data-blkrm-todo-done aria-label="<?php echo esc_attr( sprintf( /* translators: %s: to-do */ __( 'Done: %s', 'blkrm-portal' ), $todo->title ) ); ?>"<?php checked( Todos::DONE, $todo->status ); ?>>
						<span class="todo__main">
							<span class="todo__title"><?php echo esc_html( $todo->title ); ?></span>
							<?php if ( $todo->notes ) : ?><span class="todo__notes"><?php echo esc_html( $todo->notes ); ?></span><?php endif; ?>
							<?php $m = $tv_meta( $todo ); ?>
							<?php if ( $m ) : ?><span class="todo__meta"><?php echo $m; // phpcs:ignore WordPress.Security.EscapeOutput ?></span><?php endif; ?>
						</span>
						<span class="todo__who"><?php echo $tv_who( $todo ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<span class="todo__due"><?php echo $tv_due( $todo ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</section>

	<section class="panel" aria-labelledby="todos-ours">
		<div class="panel__head">
			<h2 id="todos-ours" class="title"><?php esc_html_e( 'BLKRM is on it', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
			<span class="muted small"><?php esc_html_e( 'What we’re working on for you right now', 'blkrm-portal' ); ?></span>
		</div>
		<?php if ( ! $tv_shared ) : ?>
			<p class="empty"><?php esc_html_e( 'Nothing shared right now.', 'blkrm-portal' ); ?></p>
		<?php else : ?>
			<ul class="todos">
				<?php foreach ( $tv_shared as $todo ) : ?>
					<li class="todo">
						<span class="todo__check todo__check--ro" aria-hidden="true"></span>
						<span class="todo__main">
							<span class="todo__title"><?php echo esc_html( $todo->title ); ?></span>
							<?php if ( $todo->notes ) : ?><span class="todo__notes"><?php echo esc_html( $todo->notes ); ?></span><?php endif; ?>
							<?php $m = $tv_meta( $todo ); ?>
							<?php if ( $m ) : ?><span class="todo__meta"><?php echo $m; // phpcs:ignore WordPress.Security.EscapeOutput ?></span><?php endif; ?>
						</span>
						<span class="todo__who"><?php echo $tv_who( $todo ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<span class="todo__due"><?php echo $tv_due( $todo ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</section>
	<?php
	return;
endif;

/* ---------- Staff ---------- */
$tv_add_projects = $tv_fixed ? array( $tv_fixed ) : $tv_projects;
$tv_org_ids      = array_map( static function ( $p ) { return (int) $p->org_id; }, $tv_add_projects );
?>
<div class="hint hint--box">
	<?php echo Pages::icon( 'info', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
	<span><?php echo wp_kses( __( 'BLKRM to-dos are <strong>hidden from clients by default</strong>. Turn on <strong>Visible to client</strong> to show one in their “BLKRM is on it” list. To-dos assigned to a client are always visible to them.', 'blkrm-portal' ), array( 'strong' => array() ) ); ?></span>
</div>

<section class="panel" aria-label="<?php esc_attr_e( 'All to-dos', 'blkrm-portal' ); ?>">
	<div class="todos-head" aria-hidden="true">
		<span></span><span><?php esc_html_e( 'To-do', 'blkrm-portal' ); ?></span><span><?php esc_html_e( 'Assignee', 'blkrm-portal' ); ?></span><span><?php esc_html_e( 'Due', 'blkrm-portal' ); ?></span><span><?php esc_html_e( 'Visible to client', 'blkrm-portal' ); ?></span><span></span>
	</div>
	<?php if ( ! $tv_todos ) : ?>
		<p class="empty"><?php echo esc_html( $tv_empty ? $tv_empty : __( 'No to-dos yet. Add the first one below.', 'blkrm-portal' ) ); ?></p>
	<?php else : ?>
		<ul class="todos todos--staff">
			<?php $tv_last = null; ?>
			<?php foreach ( $tv_todos as $todo ) : ?>
				<?php
				if ( $tv_group ) :
					$k = $tv_group_key( $todo );
					if ( $k !== $tv_last ) :
						$tv_last = $k;
						$gc      = $tv_group_counts[ $k ];
						?>
						<li class="todos__group">
							<span class="todos__group-name"><?php echo esc_html( $k ); ?></span>
							<span class="todos__group-n">
								<?php echo esc_html( sprintf( /* translators: %d: count */ _n( '%d open', '%d open', $gc['open'], 'blkrm-portal' ), $gc['open'] ) ); ?>
								<?php if ( $gc['late'] ) : ?>
									· <span class="is-late"><?php echo esc_html( sprintf( /* translators: %d: count */ _n( '%d past due', '%d past due', $gc['late'], 'blkrm-portal' ), $gc['late'] ) ); ?></span>
								<?php endif; ?>
							</span>
						</li>
						<?php
					endif;
				endif;
				?>
				<li class="todo<?php echo Todos::DONE === $todo->status ? ' is-done' : ''; ?>" data-todo="<?php echo (int) $todo->id; ?>">
					<input type="checkbox" class="todo__check" data-blkrm-todo-done aria-label="<?php echo esc_attr( sprintf( /* translators: %s: to-do */ __( 'Done: %s', 'blkrm-portal' ), $todo->title ) ); ?>"<?php checked( Todos::DONE, $todo->status ); ?>>
					<span class="todo__main">
						<span class="todo__title"><?php echo esc_html( $todo->title ); ?></span>
						<?php if ( $todo->notes ) : ?><span class="todo__notes"><?php echo esc_html( $todo->notes ); ?></span><?php endif; ?>
						<?php $m = $tv_meta( $todo ); ?>
						<?php if ( $m ) : ?><span class="todo__meta"><?php echo $m; // phpcs:ignore WordPress.Security.EscapeOutput ?></span><?php endif; ?>
					</span>
					<span class="todo__who"><?php echo $tv_who( $todo ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="todo__due"><?php echo $tv_due( $todo ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="todo__vis">
						<?php if ( (int) $todo->for_client ) : ?>
							<span class="tag"><?php echo Pages::icon( 'eye', 13 ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php esc_html_e( 'Assigned to client', 'blkrm-portal' ); ?></span>
						<?php else : ?>
							<button type="button" class="switch" role="switch" data-blkrm-todo-vis aria-checked="<?php echo (int) $todo->visible_to_client ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: to-do */ __( 'Visible to client: %s', 'blkrm-portal' ), $todo->title ) ); ?>">
								<span class="switch__track" aria-hidden="true"><span class="switch__thumb"></span></span>
								<span class="switch__text" data-on="<?php esc_attr_e( 'Visible', 'blkrm-portal' ); ?>" data-off="<?php esc_attr_e( 'Hidden', 'blkrm-portal' ); ?>"><?php echo (int) $todo->visible_to_client ? esc_html__( 'Visible', 'blkrm-portal' ) : esc_html__( 'Hidden', 'blkrm-portal' ); ?></span>
							</button>
						<?php endif; ?>
					</span>
					<span class="todo__act">
						<button type="button" class="icon-btn icon-btn--sm" data-blkrm-todo-edit aria-expanded="false" aria-controls="todo-edit-<?php echo (int) $todo->id; ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: to-do */ __( 'Edit: %s', 'blkrm-portal' ), $todo->title ) ); ?>"><?php echo Pages::icon( 'rows', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></button>
					</span>
					<form class="todo__edit" id="todo-edit-<?php echo (int) $todo->id; ?>" data-blkrm-todo-save hidden>
						<label class="field field--grow"><span class="field__label"><?php esc_html_e( 'To-do', 'blkrm-portal' ); ?></span><input type="text" name="title" required maxlength="255" value="<?php echo esc_attr( $todo->title ); ?>"></label>
						<label class="field"><span class="field__label"><?php esc_html_e( 'Assignee', 'blkrm-portal' ); ?></span><?php echo $tv_select( array( (int) $todo->org_id ), (int) $todo->assignee_id ); // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
						<label class="field"><span class="field__label"><?php esc_html_e( 'Due', 'blkrm-portal' ); ?></span><input type="date" name="due_date" value="<?php echo esc_attr( (string) $todo->due_date ); ?>"></label>
						<label class="field todo__edit-notes"><span class="field__label"><?php esc_html_e( 'Notes', 'blkrm-portal' ); ?></span><textarea name="notes" rows="2"><?php echo esc_textarea( (string) $todo->notes ); ?></textarea></label>
						<div class="todo__edit-btns">
							<button type="submit" class="btn btn--accent btn--sm"><?php esc_html_e( 'Save', 'blkrm-portal' ); ?></button>
							<button type="button" class="btn btn--ghost btn--sm" data-blkrm-todo-edit><?php esc_html_e( 'Cancel', 'blkrm-portal' ); ?></button>
							<button type="button" class="btn btn--ghost btn--sm btn--danger" data-blkrm-todo-delete><?php esc_html_e( 'Delete', 'blkrm-portal' ); ?></button>
						</div>
					</form>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ( $tv_add_projects ) : ?>
		<form class="todo-add" data-blkrm-todo-add>
			<span class="todo-add__icon" aria-hidden="true"><?php echo Pages::icon( 'add', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
			<input class="todo-add__title" type="text" name="title" required maxlength="255" aria-label="<?php esc_attr_e( 'New to-do', 'blkrm-portal' ); ?>" placeholder="<?php esc_attr_e( 'Add a to-do… (press Enter)', 'blkrm-portal' ); ?>">
			<?php if ( $tv_fixed ) : ?>
				<input type="hidden" name="project_id" value="<?php echo (int) $tv_fixed->id; ?>" data-org="<?php echo (int) $tv_fixed->org_id; ?>">
			<?php else : ?>
				<select name="project_id" required aria-label="<?php esc_attr_e( 'Project', 'blkrm-portal' ); ?>">
					<option value=""><?php esc_html_e( 'Project…', 'blkrm-portal' ); ?></option>
					<?php foreach ( $tv_add_projects as $p ) : ?>
						<option value="<?php echo (int) $p->id; ?>" data-org="<?php echo (int) $p->org_id; ?>"><?php echo esc_html( $p->name . ' · ' . $p->org_name ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php endif; ?>
			<?php echo $tv_select( $tv_org_ids, get_current_user_id(), 'aria-label="' . esc_attr__( 'Assignee', 'blkrm-portal' ) . '"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<input type="date" name="due_date" aria-label="<?php esc_attr_e( 'Due date', 'blkrm-portal' ); ?>">
			<label class="check todo-add__vis"><input type="checkbox" name="visible_to_client"> <?php esc_html_e( 'Visible to client', 'blkrm-portal' ); ?></label>
			<button type="submit" class="btn btn--accent" data-label-hidden="<?php esc_attr_e( 'Add · Hidden', 'blkrm-portal' ); ?>" data-label-visible="<?php esc_attr_e( 'Add · Visible', 'blkrm-portal' ); ?>"><?php esc_html_e( 'Add · Hidden', 'blkrm-portal' ); ?></button>
		</form>
	<?php endif; ?>
</section>
