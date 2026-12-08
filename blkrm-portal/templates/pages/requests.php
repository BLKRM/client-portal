<?php
/**
 * Requests. Clients: a 3-step "start a project" form and their team's
 * requests. Staff: the queue, one request open in full, accept / request
 * changes / decline.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Data\Requests;
use BLKRM\Portal\Files\UploadService;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$rq_url   = Router::url( 'requests' );
$rq_types = $ctx['types'];
$rq_chip  = static function ( $status ) use ( $ctx ) {
	return '<span class="chip chip--' . esc_attr( $status ) . '">' . esc_html( $ctx['statuses'][ $status ] ?? $status ) . '</span>';
};
$rq_types_label = static function ( $types ) {
	return Projects::type_labels( (string) $types );
};
$rq_staff_note  = static function ( $notes ) {
	// Latest message from BLKRM (or the latest event).
	for ( $i = count( $notes ) - 1; $i >= 0; $i-- ) {
		if ( in_array( $notes[ $i ]->kind, array( 'changes', 'accepted', 'declined' ), true ) ) {
			return $notes[ $i ];
		}
	}
	return null;
};
$rq_waiting = count( array_filter( $ctx['requests'], static function ( $r ) { return Requests::open_for_staff( $r->status ); } ) );
?>
<div class="req">
	<section class="req__main stack" aria-labelledby="req-title">
		<?php if ( ! $ctx['is_staff'] ) : ?>
			<div class="stack-sm">
				<span class="eyebrow"><?php esc_html_e( 'Requests', 'blkrm-portal' ); ?></span>
				<h1 id="req-title" class="headline"><?php esc_html_e( 'Start a project', 'blkrm-portal' ); ?><span class="dot">.</span></h1>
				<p class="lede"><?php esc_html_e( 'Tell us what you have in mind. Three short steps, about 5 minutes. Not sure about something? Leave it blank and we’ll fill in the gaps together.', 'blkrm-portal' ); ?></p>
			</div>

			<?php if ( $ctx['sent'] ) : ?>
				<div class="req-done" role="status">
					<span class="req-done__kicker"><?php esc_html_e( 'Thank you', 'blkrm-portal' ); ?></span>
					<span class="req-done__title"><?php echo esc_html( Requests::REVIEWING === $ctx['sent']->status ? __( 'Request updated', 'blkrm-portal' ) : __( 'Request sent', 'blkrm-portal' ) ); ?><span class="dot">.</span></span>
					<p><?php echo wp_kses( __( 'BLKRM will review it within 1 business day. Once it’s accepted, it becomes a project in <strong>Discovery</strong> and lands on your board and calendar.', 'blkrm-portal' ), array( 'strong' => array() ) ); ?></p>
					<div class="row-gap">
						<a class="btn btn--accent" href="<?php echo esc_url( Router::url( 'projects' ) ); ?>"><?php esc_html_e( 'View projects', 'blkrm-portal' ); ?></a>
						<a class="btn btn--light" href="<?php echo esc_url( add_query_arg( 'new', 1, $rq_url ) ); ?>"><?php esc_html_e( 'Start another', 'blkrm-portal' ); ?></a>
					</div>
				</div>
			<?php else : ?>
				<?php
				$f     = $ctx['form'];
				$ftype = $f && $f->types ? explode( ',', $f->types ) : array();
				$deliv = $f && $f->deliverables ? $f->deliverables : array( array(), array() );
				$kdate = $f && $f->key_dates ? $f->key_dates : array( array() );
				?>
				<?php if ( $f && Requests::CHANGES === $f->status ) : ?>
					<?php $fnote = $rq_staff_note( $ctx['notes'][ (int) $f->id ] ?? array() ); ?>
					<p class="hint--box"><?php echo Pages::icon( 'info', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><strong><?php esc_html_e( 'BLKRM asked for changes:', 'blkrm-portal' ); ?></strong> <?php echo esc_html( $fnote ? '“' . $fnote->body . '”' : '' ); ?> <?php esc_html_e( 'Update the form and send it again.', 'blkrm-portal' ); ?></span>
					</p>
				<?php endif; ?>

				<ol class="req-steps" aria-label="<?php esc_attr_e( 'Steps', 'blkrm-portal' ); ?>">
					<?php
					$rq_steps = array( __( 'The project', 'blkrm-portal' ), __( 'Goals + deliverables', 'blkrm-portal' ), __( 'Timing, budget + direction', 'blkrm-portal' ) );
					foreach ( $rq_steps as $i => $label ) :
						?>
						<li class="req-steps__s<?php echo 0 === $i ? ' is-current' : ''; ?>" data-step-tab="<?php echo (int) $i + 1; ?>">
							<span class="req-steps__bar" aria-hidden="true"></span>
							<button type="button" data-blkrm-step="<?php echo (int) $i + 1; ?>"<?php echo 0 === $i ? ' aria-current="step"' : ''; ?>><span class="req-steps__n">0<?php echo (int) $i + 1; ?></span> <?php echo esc_html( $label ); ?></button>
						</li>
					<?php endforeach; ?>
				</ol>

				<form class="panel req-form" data-blkrm-request-form data-id="<?php echo $f ? (int) $f->id : 0; ?>" data-status="<?php echo esc_attr( $f ? $f->status : 'draft' ); ?>" novalidate>
					<div class="req-form__step stack" data-step-panel="1">
						<div class="field">
							<label for="rq-title"><?php esc_html_e( 'Project title', 'blkrm-portal' ); ?> *</label>
							<input id="rq-title" name="title" maxlength="255" value="<?php echo esc_attr( $f ? $f->title : '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. Spring open house signage', 'blkrm-portal' ); ?>">
						</div>
						<fieldset class="field">
							<legend><?php esc_html_e( 'Project type', 'blkrm-portal' ); ?> * <span class="opt"><?php esc_html_e( '(choose all that apply)', 'blkrm-portal' ); ?></span></legend>
							<div class="type-picks">
								<?php foreach ( $rq_types as $key => $label ) : ?>
									<label class="type-pick">
										<input type="checkbox" name="types" value="<?php echo esc_attr( $key ); ?>"<?php checked( in_array( $key, $ftype, true ) ); ?> data-blkrm-type>
										<span class="type-pick__label"><?php echo esc_html( $label ); ?></span>
										<span class="type-pick__desc"><?php echo esc_html( $ctx['descs'][ $key ] ?? '' ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>
						<div class="field">
							<label for="rq-overview"><?php esc_html_e( 'Overview', 'blkrm-portal' ); ?> *</label>
							<span id="rq-overview-hint" class="hint"><?php esc_html_e( 'What’s the idea or problem, and what would you like BLKRM to do?', 'blkrm-portal' ); ?></span>
							<textarea id="rq-overview" name="overview" rows="5" aria-describedby="rq-overview-hint" placeholder="<?php esc_attr_e( 'We’re opening a second location in March and need everything a new office needs: signage, a launch mailer…', 'blkrm-portal' ); ?>"><?php echo esc_textarea( $f ? $f->overview : '' ); ?></textarea>
						</div>
					</div>

					<div class="req-form__step stack" data-step-panel="2" hidden>
						<div class="grid-2">
							<div class="field">
								<label for="rq-goal"><?php esc_html_e( 'Goal', 'blkrm-portal' ); ?> *</label>
								<span id="rq-goal-hint" class="hint"><?php esc_html_e( 'What should people do after seeing this?', 'blkrm-portal' ); ?></span>
								<textarea id="rq-goal" name="goal" rows="3" aria-describedby="rq-goal-hint" placeholder="<?php esc_attr_e( 'Book a first appointment online', 'blkrm-portal' ); ?>"><?php echo esc_textarea( $f ? $f->goal : '' ); ?></textarea>
							</div>
							<div class="field">
								<label for="rq-audience"><?php esc_html_e( 'Audience', 'blkrm-portal' ); ?> <span class="opt"><?php esc_html_e( '(optional)', 'blkrm-portal' ); ?></span></label>
								<span id="rq-audience-hint" class="hint"><?php esc_html_e( 'Who is it for?', 'blkrm-portal' ); ?></span>
								<textarea id="rq-audience" name="audience" rows="3" aria-describedby="rq-audience-hint" placeholder="<?php esc_attr_e( 'Families within 5 miles of the new office', 'blkrm-portal' ); ?>"><?php echo esc_textarea( $f ? $f->audience : '' ); ?></textarea>
							</div>
						</div>
						<fieldset class="field" data-blkrm-rows="deliverables">
							<legend><?php esc_html_e( 'Deliverables + specs', 'blkrm-portal' ); ?> *</legend>
							<span class="hint"><?php esc_html_e( 'List each piece you need. Add print or digital specs where you know them: size, material, quantity, format.', 'blkrm-portal' ); ?></span>
							<div class="rows-wrap">
								<div class="rows rows--deliv">
									<div class="rows__head" aria-hidden="true"><span><?php esc_html_e( 'Deliverable', 'blkrm-portal' ); ?></span><span><?php esc_html_e( 'Size / format', 'blkrm-portal' ); ?></span><span><?php esc_html_e( 'Material', 'blkrm-portal' ); ?></span><span><?php esc_html_e( 'Qty', 'blkrm-portal' ); ?></span><span></span></div>
									<?php
									$rq_ex = array(
										array( __( 'Pocket folder', 'blkrm-portal' ), __( '9 × 12 in, 2 pockets', 'blkrm-portal' ), __( '16 pt silk', 'blkrm-portal' ), '1,000' ),
										array( __( 'Window decal', 'blkrm-portal' ), __( '48 × 72 in', 'blkrm-portal' ), __( 'Perforated vinyl', 'blkrm-portal' ), '2' ),
									);
									foreach ( $deliv as $i => $d ) :
										$ex = $rq_ex[ $i % 2 ];
										?>
										<div class="rows__row" data-row>
											<input name="item" aria-label="<?php esc_attr_e( 'Deliverable', 'blkrm-portal' ); ?>" value="<?php echo esc_attr( $d['item'] ?? '' ); ?>" placeholder="<?php echo esc_attr( $ex[0] ); ?>">
											<input name="size" aria-label="<?php esc_attr_e( 'Size or format', 'blkrm-portal' ); ?>" value="<?php echo esc_attr( $d['size'] ?? '' ); ?>" placeholder="<?php echo esc_attr( $ex[1] ); ?>">
											<input name="material" aria-label="<?php esc_attr_e( 'Material', 'blkrm-portal' ); ?>" value="<?php echo esc_attr( $d['material'] ?? '' ); ?>" placeholder="<?php echo esc_attr( $ex[2] ); ?>">
											<input name="qty" aria-label="<?php esc_attr_e( 'Quantity', 'blkrm-portal' ); ?>" value="<?php echo esc_attr( $d['qty'] ?? '' ); ?>" placeholder="<?php echo esc_attr( $ex[3] ); ?>" inputmode="numeric">
											<button type="button" class="icon-btn" data-blkrm-row-remove aria-label="<?php esc_attr_e( 'Remove deliverable', 'blkrm-portal' ); ?>"><?php echo Pages::icon( 'close', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
										</div>
									<?php endforeach; ?>
								</div>
							</div>
							<button type="button" class="btn-add" data-blkrm-row-add><?php echo Pages::icon( 'add', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Add deliverable', 'blkrm-portal' ); ?></button>
						</fieldset>
					</div>

					<div class="req-form__step stack" data-step-panel="3" hidden>
						<div class="grid-2">
							<div class="field">
								<label for="rq-date"><?php esc_html_e( 'Target date', 'blkrm-portal' ); ?> *</label>
								<span class="hint"><?php esc_html_e( 'When does it need to be in hand or live?', 'blkrm-portal' ); ?></span>
								<input id="rq-date" name="target_date" type="date" value="<?php echo esc_attr( $f ? (string) $f->target_date : '' ); ?>">
							</div>
							<div class="field">
								<label for="rq-budget"><?php esc_html_e( 'Budget', 'blkrm-portal' ); ?> <span class="opt"><?php esc_html_e( '(optional)', 'blkrm-portal' ); ?></span></label>
								<span class="hint"><?php esc_html_e( 'A range helps us recommend the right approach.', 'blkrm-portal' ); ?></span>
								<select id="rq-budget" name="budget">
									<?php foreach ( $ctx['budgets'] as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>"<?php selected( $f ? $f->budget : '', $key ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
						<fieldset class="field" data-blkrm-rows="key_dates">
							<legend><?php esc_html_e( 'Key dates', 'blkrm-portal' ); ?> <span class="opt"><?php esc_html_e( '(optional)', 'blkrm-portal' ); ?></span></legend>
							<span class="hint"><?php esc_html_e( 'Events, launches or deadlines we should plan around.', 'blkrm-portal' ); ?></span>
							<div class="rows rows--dates">
								<?php foreach ( $kdate as $k ) : ?>
									<div class="rows__row" data-row>
										<input name="label" aria-label="<?php esc_attr_e( 'What happens', 'blkrm-portal' ); ?>" value="<?php echo esc_attr( $k['label'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Grand opening event', 'blkrm-portal' ); ?>">
										<input name="date" type="date" aria-label="<?php esc_attr_e( 'Date', 'blkrm-portal' ); ?>" value="<?php echo esc_attr( (string) ( $k['date'] ?? '' ) ); ?>">
										<button type="button" class="icon-btn" data-blkrm-row-remove aria-label="<?php esc_attr_e( 'Remove key date', 'blkrm-portal' ); ?>"><?php echo Pages::icon( 'close', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
									</div>
								<?php endforeach; ?>
							</div>
							<button type="button" class="btn-add" data-blkrm-row-add><?php echo Pages::icon( 'add', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Add a date', 'blkrm-portal' ); ?></button>
						</fieldset>
						<div class="field">
							<label for="rq-direction"><?php esc_html_e( 'Creative direction + files', 'blkrm-portal' ); ?></label>
							<span id="rq-direction-hint" class="hint"><?php esc_html_e( 'Preferred style, inspiration, links. Attach references + working files below.', 'blkrm-portal' ); ?></span>
							<textarea id="rq-direction" name="direction" rows="3" aria-describedby="rq-direction-hint" placeholder="<?php esc_attr_e( 'Clean + calm, like our new lobby. Avoid stock-photo smiles. Pinterest board: …', 'blkrm-portal' ); ?>"><?php echo esc_textarea( $f ? $f->direction : '' ); ?></textarea>
						</div>
						<div class="uploader uploader--flat" data-blkrm-uploader data-request-id="<?php echo $f ? (int) $f->id : 0; ?>" data-no-reload>
							<label class="dropzone">
								<input type="file" multiple class="sr-only" data-blkrm-file-input>
								<?php echo Pages::icon( 'upload', 28 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<span class="dropzone__title"><?php esc_html_e( 'Drop files here, or browse', 'blkrm-portal' ); ?></span>
								<span class="muted small">
									<?php
									/* translators: %s: max upload size */
									printf( esc_html__( 'Up to %s per file · PDF, AI, PSD, INDD, TIFF, ZIP + more · uploads resume if your connection drops', 'blkrm-portal' ), esc_html( size_format( UploadService::max_file_bytes() ) ) );
									?>
								</span>
							</label>
							<ul class="uploads" data-blkrm-upload-list aria-live="polite">
								<?php foreach ( $ctx['files'] as $file ) : ?>
									<li class="upload" data-file="<?php echo (int) $file->id; ?>">
										<div class="upload__row">
											<span class="upload__name"><?php echo esc_html( $file->name ); ?></span>
											<span class="upload__status is-done"><?php echo esc_html( __( 'Uploaded', 'blkrm-portal' ) . ' · ' . size_format( (int) $file->size, 1 ) ); ?></span>
											<button type="button" class="btn btn--ghost btn--sm" data-blkrm-request-file-remove="<?php echo (int) $file->id; ?>"><?php esc_html_e( 'Remove', 'blkrm-portal' ); ?></button>
										</div>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					</div>

					<p class="notice notice--error" data-blkrm-form-error hidden></p>
					<div class="req-form__foot">
						<button type="button" class="btn btn--ghost" data-blkrm-step-back hidden><?php esc_html_e( 'Back', 'blkrm-portal' ); ?></button>
						<span class="hint" data-blkrm-saved><?php esc_html_e( 'Saved as a draft as you go.', 'blkrm-portal' ); ?></span>
						<button type="submit" class="btn btn--accent" data-label-next="<?php esc_attr_e( 'Continue', 'blkrm-portal' ); ?>" data-label-send="<?php echo esc_attr( $f && Requests::CHANGES === $f->status ? __( 'Send update', 'blkrm-portal' ) : __( 'Submit request', 'blkrm-portal' ) ); ?>"><?php esc_html_e( 'Continue', 'blkrm-portal' ); ?> <?php echo Pages::icon( 'next', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
					</div>
				</form>
				<?php if ( $f && Requests::DRAFT === $f->status ) : ?>
					<button type="button" class="link-btn muted small" data-blkrm-request-discard="<?php echo (int) $f->id; ?>"><?php esc_html_e( 'Discard this draft', 'blkrm-portal' ); ?></button>
				<?php endif; ?>
			<?php endif; ?>

		<?php else : ?>
			<div class="stack-sm">
				<span class="eyebrow"><?php echo esc_html( sprintf( /* translators: %d: count */ _n( '%d request to review', '%d requests to review', $rq_waiting, 'blkrm-portal' ), $rq_waiting ) ); ?></span>
				<h1 id="req-title" class="headline"><?php esc_html_e( 'Requests', 'blkrm-portal' ); ?><span class="dot">.</span></h1>
			</div>
			<?php $o = $ctx['open']; ?>
			<?php if ( ! $o ) : ?>
				<div class="panel"><p class="empty"><?php esc_html_e( 'No requests waiting. New ones from clients show up here.', 'blkrm-portal' ); ?></p></div>
			<?php else : ?>
				<article class="panel brief">
					<div class="brief__head">
						<div class="stack-xs">
							<span class="eyebrow"><?php echo esc_html( $o->org_name . ' · ' . $o->requester_name ); ?></span>
							<h2 class="title title--lg"><?php echo esc_html( $o->title ); ?></h2>
							<span class="muted small"><?php echo esc_html( $rq_types_label( $o->types ) . ( $o->submitted_at ? ' · ' . sprintf( /* translators: %s: date */ __( 'sent %s', 'blkrm-portal' ), mysql2date( 'M j, Y', get_date_from_gmt( $o->submitted_at ) ) ) : '' ) ); ?></span>
						</div>
						<?php echo $rq_chip( $o->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
					<dl class="brief__grid">
						<?php
						$rq_rows = array(
							__( 'Overview', 'blkrm-portal' )           => $o->overview,
							__( 'Goal', 'blkrm-portal' )               => $o->goal,
							__( 'Audience', 'blkrm-portal' )           => $o->audience,
							__( 'Target date', 'blkrm-portal' )        => $o->target_date ? Pages::date( $o->target_date ) : '',
							__( 'Budget', 'blkrm-portal' )             => $o->budget ? Requests::budget_label( $o->budget ) : '',
							__( 'Creative direction', 'blkrm-portal' ) => $o->direction,
						);
						foreach ( $rq_rows as $label => $value ) :
							if ( '' === trim( (string) $value ) ) {
								continue;
							}
							?>
							<div class="brief__item"><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo nl2br( esc_html( $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd></div>
						<?php endforeach; ?>
					</dl>
					<?php if ( $o->deliverables ) : ?>
						<div class="brief__block">
							<h3 class="label"><?php esc_html_e( 'Deliverables + specs', 'blkrm-portal' ); ?></h3>
							<div class="table-wrap table-wrap--flat">
								<table class="table table--compact">
									<thead><tr><th><?php esc_html_e( 'Deliverable', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'Size / format', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'Material', 'blkrm-portal' ); ?></th><th><?php esc_html_e( 'Qty', 'blkrm-portal' ); ?></th></tr></thead>
									<tbody>
										<?php foreach ( $o->deliverables as $d ) : ?>
											<tr><td class="strong"><?php echo esc_html( $d['item'] ); ?></td><td><?php echo esc_html( $d['size'] ); ?></td><td><?php echo esc_html( $d['material'] ); ?></td><td><?php echo esc_html( $d['qty'] ); ?></td></tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						</div>
					<?php endif; ?>
					<?php if ( $o->key_dates ) : ?>
						<div class="brief__block">
							<h3 class="label"><?php esc_html_e( 'Key dates', 'blkrm-portal' ); ?></h3>
							<ul class="plain">
								<?php foreach ( $o->key_dates as $k ) : ?>
									<li><strong><?php echo esc_html( $k['date'] ? Pages::date( $k['date'] ) : __( 'No date', 'blkrm-portal' ) ); ?></strong> · <?php echo esc_html( $k['label'] ); ?></li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>
					<?php if ( $ctx['files'] ) : ?>
						<div class="brief__block">
							<h3 class="label"><?php esc_html_e( 'Attached files', 'blkrm-portal' ); ?></h3>
							<ul class="files files--flat">
								<?php foreach ( $ctx['files'] as $file ) : ?>
									<li class="file">
										<span class="file__ext" aria-hidden="true"><?php echo esc_html( substr( strtoupper( (string) pathinfo( $file->name, PATHINFO_EXTENSION ) ), 0, 4 ) ); ?></span>
										<span class="file__info"><span class="file__name"><?php echo esc_html( $file->name ); ?></span><span class="muted small"><?php echo esc_html( size_format( (int) $file->size, 1 ) ); ?></span></span>
										<button type="button" class="btn btn--ghost btn--sm" data-blkrm-download="<?php echo (int) $file->id; ?>"><?php esc_html_e( 'Download', 'blkrm-portal' ); ?></button>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>
					<?php if ( $o->project_id ) : ?>
						<p class="brief__block"><a class="btn btn--ghost" href="<?php echo esc_url( Router::url( 'project/' . (int) $o->project_id ) ); ?>"><?php esc_html_e( 'Open the project', 'blkrm-portal' ); ?></a></p>
					<?php endif; ?>
				</article>
			<?php endif; ?>
		<?php endif; ?>
	</section>

	<aside class="panel req__list" aria-labelledby="req-list-title">
		<div class="req__list-head">
			<h2 id="req-list-title" class="title"><?php echo esc_html( $ctx['is_staff'] ? __( 'Request queue', 'blkrm-portal' ) : __( 'Your requests', 'blkrm-portal' ) ); ?><span class="dot">.</span></h2>
			<span class="muted small">
				<?php
				echo esc_html(
					$ctx['is_staff']
						? sprintf( /* translators: %d: count */ __( '%d to review', 'blkrm-portal' ), $rq_waiting )
						: sprintf( /* translators: %d: count */ __( '%d total', 'blkrm-portal' ), count( $ctx['requests'] ) )
				);
				?>
			</span>
		</div>
		<?php if ( ! $ctx['requests'] ) : ?>
			<p class="empty"><?php echo esc_html( $ctx['is_staff'] ? __( 'Nothing yet.', 'blkrm-portal' ) : __( 'Requests you send show up here.', 'blkrm-portal' ) ); ?></p>
		<?php endif; ?>
		<ul class="list">
			<?php foreach ( $ctx['requests'] as $r ) : ?>
				<?php
				$notes   = $ctx['notes'][ (int) $r->id ] ?? array();
				$note    = $rq_staff_note( $notes );
				$is_open = $ctx['open'] && (int) $ctx['open']->id === (int) $r->id;
				$when    = $r->submitted_at
					? sprintf( /* translators: %s: date */ __( 'Sent %s', 'blkrm-portal' ), mysql2date( 'M j', get_date_from_gmt( $r->submitted_at ) ) )
					: __( 'Not sent yet', 'blkrm-portal' );
				$meta    = $ctx['is_staff']
					? $r->org_name . ' · ' . $rq_types_label( $r->types ) . ( $r->target_date ? ' · ' . Pages::short_date( $r->target_date ) : '' )
					: $when . ( $r->types ? ' · ' . $rq_types_label( $r->types ) : '' );
				?>
				<li class="rq<?php echo $is_open ? ' is-open' : ''; ?>" data-request="<?php echo (int) $r->id; ?>">
					<div class="rq__top">
						<span class="stack-xs">
							<?php if ( $ctx['is_staff'] ) : ?>
								<a class="list__title" href="<?php echo esc_url( add_query_arg( 'open', (int) $r->id, $rq_url ) ); ?>"<?php echo $is_open ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $r->title ); ?></a>
							<?php else : ?>
								<span class="list__title"><?php echo esc_html( '' !== $r->title ? $r->title : __( 'Untitled request', 'blkrm-portal' ) ); ?></span>
							<?php endif; ?>
							<span class="muted small"><?php echo esc_html( $meta ); ?></span>
						</span>
						<?php echo $rq_chip( $r->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
					<?php if ( $note && '' !== $note->body ) : ?>
						<p class="rq__note<?php echo Requests::CHANGES === $r->status ? ' rq__note--ask' : ''; ?>">
							<?php
							if ( Requests::ACCEPTED === $note->kind ) {
								/* translators: %s: staff note */
								echo esc_html( sprintf( __( 'Accepted with a note: “%s”', 'blkrm-portal' ), $note->body ) );
							} else {
								echo esc_html( ( $note->display_name ? $note->display_name . ' (BLKRM): ' : '' ) . '“' . $note->body . '”' );
							}
							?>
						</p>
					<?php elseif ( Requests::ACCEPTED === $r->status ) : ?>
						<p class="rq__note"><?php esc_html_e( 'Now a project in Discovery.', 'blkrm-portal' ); ?></p>
					<?php elseif ( Requests::REVIEWING === $r->status && ! $ctx['is_staff'] && $notes && 'resubmitted' === end( $notes )->kind ) : ?>
						<p class="rq__note"><?php esc_html_e( 'You updated this request. BLKRM has been notified.', 'blkrm-portal' ); ?></p>
					<?php endif; ?>

					<?php if ( ! $ctx['is_staff'] ) : ?>
						<?php if ( Requests::CHANGES === $r->status ) : ?>
							<a class="btn btn--accent btn--sm rq__cta" href="<?php echo esc_url( add_query_arg( 'edit', (int) $r->id, $rq_url ) ); ?>"><?php esc_html_e( 'Update my request', 'blkrm-portal' ); ?></a>
						<?php elseif ( Requests::DRAFT === $r->status && ( ! $ctx['form'] || (int) $ctx['form']->id !== (int) $r->id ) ) : ?>
							<a class="btn btn--ghost btn--sm rq__cta" href="<?php echo esc_url( add_query_arg( 'edit', (int) $r->id, $rq_url ) ); ?>"><?php esc_html_e( 'Continue draft', 'blkrm-portal' ); ?></a>
						<?php elseif ( Requests::ACCEPTED === $r->status && $r->project_id ) : ?>
							<a class="link small rq__cta" href="<?php echo esc_url( Router::url( 'project/' . (int) $r->project_id ) ); ?>"><?php esc_html_e( 'Open the project →', 'blkrm-portal' ); ?></a>
						<?php endif; ?>
					<?php elseif ( Requests::open_for_staff( $r->status ) ) : ?>
						<div class="rq__acts" data-blkrm-rq-acts>
							<button type="button" class="btn btn--accent btn--sm" data-blkrm-compose="accept"><?php esc_html_e( 'Accept', 'blkrm-portal' ); ?></button>
							<button type="button" class="btn btn--ghost btn--sm" data-blkrm-compose="changes"><?php esc_html_e( 'Request changes', 'blkrm-portal' ); ?></button>
							<button type="button" class="btn btn--ghost btn--sm btn--quiet" data-blkrm-compose="decline"><?php esc_html_e( 'Decline', 'blkrm-portal' ); ?></button>
						</div>
						<?php
						$modes = array(
							'accept'  => array( __( 'Accept + create project', 'blkrm-portal' ), __( 'Accept + create project', 'blkrm-portal' ), __( 'Optional: note anything you changed in the brief. The client sees this note.', 'blkrm-portal' ), __( 'e.g. Scoped to 2 window decals + 1 A-frame; install moved to Mar 10.', 'blkrm-portal' ) ),
							'changes' => array( __( 'Request changes', 'blkrm-portal' ), __( 'Send to client', 'blkrm-portal' ), __( 'The client sees your message on their request and can update it.', 'blkrm-portal' ), __( 'e.g. Can you share sizes and quantities, and whether the deadline is flexible?', 'blkrm-portal' ) ),
							'decline' => array( __( 'Decline with a reason', 'blkrm-portal' ), __( 'Decline + notify client', 'blkrm-portal' ), __( 'Required. Say why, and suggest an alternative if there is one.', 'blkrm-portal' ), __( 'e.g. Outside what we can take on before March. Happy to revisit in Q2.', 'blkrm-portal' ) ),
						);
						foreach ( $modes as $mode => $m ) :
							$rtypes = $r->types ? explode( ',', $r->types ) : array();
							?>
							<form class="compose" data-blkrm-decide-request="<?php echo (int) $r->id; ?>" data-mode="<?php echo esc_attr( $mode ); ?>" hidden>
								<span class="label"><?php echo esc_html( $m[0] ); ?></span>
								<?php if ( 'accept' === $mode ) : ?>
									<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Project name', 'blkrm-portal' ); ?></span><input name="name" value="<?php echo esc_attr( $r->title ); ?>"></label>
									<details class="compose__more">
										<summary><?php esc_html_e( 'Edit the brief', 'blkrm-portal' ); ?></summary>
										<fieldset class="field field--sm">
											<legend class="hint"><?php esc_html_e( 'Project type', 'blkrm-portal' ); ?></legend>
											<div class="checks">
												<?php foreach ( $rq_types as $key => $label ) : ?>
													<label class="check"><input type="checkbox" name="types" value="<?php echo esc_attr( $key ); ?>"<?php checked( in_array( $key, $rtypes, true ) ); ?>> <?php echo esc_html( $label ); ?></label>
												<?php endforeach; ?>
											</div>
										</fieldset>
										<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Due date', 'blkrm-portal' ); ?></span><input type="date" name="due_date" value="<?php echo esc_attr( (string) $r->target_date ); ?>"></label>
										<label class="field field--sm"><span class="hint"><?php esc_html_e( 'Scope of work (deliverables)', 'blkrm-portal' ); ?></span><textarea name="scope" rows="5"><?php echo esc_textarea( Requests::deliverables_text( $r->deliverables ) ); ?></textarea></label>
									</details>
								<?php endif; ?>
								<textarea name="message" rows="3" aria-label="<?php echo esc_attr( $m[0] ); ?>" placeholder="<?php echo esc_attr( $m[3] ); ?>"<?php echo 'accept' === $mode ? '' : ' data-required'; ?>></textarea>
								<span class="hint" data-hint="<?php echo esc_attr( $m[2] ); ?>"><?php echo esc_html( $m[2] ); ?></span>
								<div class="row-gap">
									<button type="submit" class="btn btn--accent btn--sm"><?php echo esc_html( $m[1] ); ?></button>
									<button type="button" class="btn btn--ghost btn--sm btn--quiet" data-blkrm-compose-cancel><?php esc_html_e( 'Cancel', 'blkrm-portal' ); ?></button>
								</div>
							</form>
						<?php endforeach; ?>
					<?php endif; ?>

					<?php if ( count( $notes ) > 1 || ( $ctx['is_staff'] && $notes ) ) : ?>
						<details class="rq__history">
							<summary><?php echo esc_html( sprintf( /* translators: %d: count */ _n( 'History (%d)', 'History (%d)', count( $notes ), 'blkrm-portal' ), count( $notes ) ) ); ?></summary>
							<ol class="plain">
								<?php
								$kinds = array(
									'submitted'   => __( 'sent the request', 'blkrm-portal' ),
									'resubmitted' => __( 'updated the request', 'blkrm-portal' ),
									'changes'     => __( 'asked for changes', 'blkrm-portal' ),
									'accepted'    => __( 'accepted it', 'blkrm-portal' ),
									'declined'    => __( 'declined it', 'blkrm-portal' ),
								);
								foreach ( $notes as $n ) :
									?>
									<li>
										<span class="muted small"><?php echo esc_html( mysql2date( 'M j, g:i a', get_date_from_gmt( $n->created_at ) ) ); ?></span>
										<span><strong><?php echo esc_html( $n->display_name ); ?></strong> <?php echo esc_html( $kinds[ $n->kind ] ?? $n->kind ); ?><?php echo '' !== $n->body ? ': “' . esc_html( $n->body ) . '”' : ''; ?></span>
									</li>
								<?php endforeach; ?>
							</ol>
						</details>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</aside>
</div>
<div class="toast" data-blkrm-toast role="status" aria-live="polite" hidden></div>
