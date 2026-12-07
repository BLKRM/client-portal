<?php
/**
 * New project / edit project (BLKRM staff). Saves through
 * POST /blkrm/v1/projects[/{id}]; WP-admin → Projects is the fallback.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Data\Approvals;
use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$p      = $ctx['project'];
$v      = static function ( $field, $default = '' ) use ( $p ) {
	return $p && isset( $p->$field ) && null !== $p->$field ? $p->$field : $default;
};
$chosen = Projects::parse_types( $v( 'type', '' ) );
$descs  = Projects::type_descriptions();
$sent   = array_filter( $ctx['approvals'], static function ( $a ) { return $a && in_array( $a->status, array( Approvals::IN_REVIEW, Approvals::APPROVED ), true ); } );
$back   = $p ? Router::url( 'project/' . (int) $p->id ) : Router::url( 'projects' );
?>
<a class="back" href="<?php echo esc_url( $back ); ?>"><?php echo Pages::icon( 'back', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo $p ? esc_html( $p->name ) : esc_html__( 'All projects', 'blkrm-portal' ); ?></a>

<div class="page-head">
	<div class="stack-sm">
		<span class="eyebrow"><?php echo $p ? esc_html__( 'Edit project', 'blkrm-portal' ) : esc_html__( 'Projects', 'blkrm-portal' ); ?></span>
		<h1 class="headline"><?php echo $p ? esc_html( $p->name ) : esc_html__( 'New project', 'blkrm-portal' ); ?><span class="dot">.</span></h1>
	</div>
</div>

<?php if ( ! $ctx['orgs'] ) : ?>
	<div class="panel"><p class="empty"><?php esc_html_e( 'Add a client first. Clients are set up in WP-admin → Client Portal.', 'blkrm-portal' ); ?></p></div>
	<?php
	return;
endif;
?>

<form class="panel stack proj-form" data-blkrm-project-form data-id="<?php echo $p ? (int) $p->id : 0; ?>" novalidate>
	<div class="grid-2">
		<div class="field">
			<label for="pf-name"><?php esc_html_e( 'Project name', 'blkrm-portal' ); ?> *</label>
			<input id="pf-name" name="name" maxlength="255" required value="<?php echo esc_attr( $v( 'name' ) ); ?>" placeholder="<?php esc_attr_e( 'e.g. Patient Welcome Kit', 'blkrm-portal' ); ?>">
		</div>
		<div class="field">
			<label for="pf-org"><?php esc_html_e( 'Client', 'blkrm-portal' ); ?> *</label>
			<select id="pf-org" name="org_id" required>
				<?php if ( ! $ctx['org_pick'] ) : ?>
					<option value=""><?php esc_html_e( 'Choose a client', 'blkrm-portal' ); ?></option>
				<?php endif; ?>
				<?php foreach ( $ctx['orgs'] as $o ) : ?>
					<option value="<?php echo (int) $o->id; ?>"<?php selected( $ctx['org_pick'], (int) $o->id ); ?>><?php echo esc_html( $o->name ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
	</div>

	<fieldset class="field">
		<legend><?php esc_html_e( 'Project type', 'blkrm-portal' ); ?> <span class="opt"><?php esc_html_e( '(choose all that apply)', 'blkrm-portal' ); ?></span></legend>
		<div class="type-picks">
			<?php foreach ( Projects::types() as $key => $label ) : ?>
				<label class="type-pick">
					<input type="checkbox" name="types" value="<?php echo esc_attr( $key ); ?>"<?php checked( in_array( $key, $chosen, true ) ); ?>>
					<span class="type-pick__label"><?php echo esc_html( $label ); ?></span>
					<span class="type-pick__desc"><?php echo esc_html( $descs[ $key ] ?? '' ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>
	</fieldset>

	<div class="grid-2">
		<div class="field">
			<label for="pf-stage"><?php esc_html_e( 'Stage', 'blkrm-portal' ); ?></label>
			<select id="pf-stage" name="stage">
				<?php foreach ( Projects::stages() as $k => $label ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>"<?php selected( $v( 'stage', 'discovery' ), $k ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<div class="field">
			<label for="pf-lead"><?php esc_html_e( 'BLKRM lead', 'blkrm-portal' ); ?></label>
			<select id="pf-lead" name="lead_user_id">
				<option value="0"><?php esc_html_e( 'No lead yet', 'blkrm-portal' ); ?></option>
				<?php foreach ( $ctx['leads'] as $u ) : ?>
					<option value="<?php echo (int) $u->ID; ?>"<?php selected( (int) $v( 'lead_user_id', $p ? 0 : get_current_user_id() ), (int) $u->ID ); ?>><?php echo esc_html( $u->display_name ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<div class="field">
			<label for="pf-start"><?php esc_html_e( 'Start date', 'blkrm-portal' ); ?></label>
			<input id="pf-start" name="start_date" type="date" value="<?php echo esc_attr( $v( 'start_date' ) ); ?>">
		</div>
		<div class="field">
			<label for="pf-due"><?php esc_html_e( 'Due date', 'blkrm-portal' ); ?></label>
			<input id="pf-due" name="due_date" type="date" value="<?php echo esc_attr( $v( 'due_date' ) ); ?>">
		</div>
	</div>

	<div class="field">
		<label for="pf-scope"><?php esc_html_e( 'Scope of work', 'blkrm-portal' ); ?></label>
		<span id="pf-scope-hint" class="hint"><?php esc_html_e( 'Deliverables, rounds of revisions, what’s not included. The client approves this and the brief before the project can move to Design.', 'blkrm-portal' ); ?></span>
		<textarea id="pf-scope" name="scope" rows="7" aria-describedby="pf-scope-hint"><?php echo esc_textarea( $v( 'scope' ) ); ?></textarea>
	</div>
	<div class="field">
		<label for="pf-brief"><?php esc_html_e( 'Creative brief', 'blkrm-portal' ); ?></label>
		<span id="pf-brief-hint" class="hint"><?php esc_html_e( 'Goal, audience, tone and must-haves. A short version shows at the top of the project.', 'blkrm-portal' ); ?></span>
		<textarea id="pf-brief" name="description" rows="7" aria-describedby="pf-brief-hint"><?php echo esc_textarea( $v( 'description' ) ); ?></textarea>
	</div>

	<?php if ( $sent ) : ?>
		<p class="hint hint--box"><?php echo Pages::icon( 'info', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <span><?php esc_html_e( 'The client already has a version of the scope or brief. Editing here doesn’t change what they approved. Send it again from the project’s Overview if it changed.', 'blkrm-portal' ); ?></span></p>
	<?php endif; ?>

	<p class="hint is-error" data-blkrm-form-error role="alert" hidden></p>
	<div class="req-form__foot">
		<a class="btn btn--ghost" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'blkrm-portal' ); ?></a>
		<?php if ( $p ) : ?>
			<a class="link-btn muted small" href="<?php echo esc_url( admin_url( 'admin.php?page=blkrm-portal-projects&project=' . (int) $p->id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open in WP-admin', 'blkrm-portal' ); ?> <span class="sr-only"><?php esc_html_e( '(opens in a new tab)', 'blkrm-portal' ); ?></span><span aria-hidden="true">&#8599;</span></a>
		<?php endif; ?>
		<button type="submit" class="btn btn--accent"><?php echo $p ? esc_html__( 'Save project', 'blkrm-portal' ) : esc_html__( 'Create project', 'blkrm-portal' ); ?></button>
	</div>
</form>
