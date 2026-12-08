<?php
/**
 * Review a project file: the proof on the left (image, or every PDF page)
 * with numbered pins, and on the right the proof round (approve / request
 * changes), round history and the comment threads for this version.
 *
 * @package BLKRM\Portal
 *
 * @var array $ctx Context.
 */

use BLKRM\Portal\Data\Approvals;
use BLKRM\Portal\Data\Orgs;
use BLKRM\Portal\Portal\Pages;
use BLKRM\Portal\Portal\Router;

defined( 'ABSPATH' ) || exit;

$project  = $ctx['project'];
$file     = $ctx['file'];
$version  = $ctx['version'];
$round    = $ctx['round'];
$last     = $ctx['last_round'];
$is_staff = $ctx['is_staff'];
$statuses = Approvals::statuses();
$org      = Orgs::get( (int) $project->org_id );
$markup   = in_array( $ctx['kind'], array( 'image', 'pdf' ), true ) && '' !== $ctx['view_url'];
$is_curr  = (int) $version->id === (int) $file->current_version_id;
$uploader = $version->uploaded_by ? get_userdata( (int) $version->uploaded_by ) : null;
$next_n   = $last ? (int) $last->round + 1 : 1;
$v_num    = array();
foreach ( $ctx['versions'] as $v ) {
	$v_num[ (int) $v->id ] = (int) $v->version;
}
?>
<a class="back" href="<?php echo esc_url( Router::url( 'project/' . (int) $project->id ) . '#feedback' ); ?>"><?php echo Pages::icon( 'back', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo esc_html( $project->name ); ?></a>

<div class="page-head">
	<div class="stack-sm">
		<span class="eyebrow"><?php echo esc_html( ( $org ? $org->name . ' · ' : '' ) . __( 'Proof review', 'blkrm-portal' ) ); ?></span>
		<h1 class="headline headline--file"><?php echo esc_html( $file->name ); ?><span class="dot">.</span></h1>
		<p class="meta">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: version number, 2: person, 3: date */
					__( 'Version %1$d · uploaded by %2$s on %3$s', 'blkrm-portal' ),
					(int) $version->version,
					$uploader ? $uploader->display_name : __( 'someone', 'blkrm-portal' ),
					mysql2date( 'M j, Y', get_date_from_gmt( $version->created_at ) )
				)
			);
			?>
			<?php if ( $version->note ) : ?>
				&nbsp;·&nbsp; <span class="muted">“<?php echo esc_html( $version->note ); ?>”</span>
			<?php endif; ?>
		</p>
	</div>
	<div class="head-side">
		<?php if ( count( $ctx['versions'] ) > 1 ) : ?>
			<form method="get" action="<?php echo esc_url( Router::url( 'review/' . (int) $file->id ) ); ?>" data-blkrm-autosubmit>
				<label class="filter">
					<span class="sr-only"><?php esc_html_e( 'Version', 'blkrm-portal' ); ?></span>
					<select name="v">
						<?php foreach ( $ctx['versions'] as $v ) : ?>
							<?php
							$bits = array( 'v' . (int) $v->version );
							if ( isset( $ctx['by_version'][ (int) $v->id ] ) ) {
								$bits[] = 'R' . (int) $ctx['by_version'][ (int) $v->id ]->round;
							}
							if ( (int) $v->id === (int) $file->current_version_id ) {
								$bits[] = __( 'current', 'blkrm-portal' );
							}
							if ( ! empty( $ctx['counts'][ (int) $v->id ] ) ) {
								/* translators: %d: open comments */
								$bits[] = sprintf( _n( '%d open', '%d open', $ctx['counts'][ (int) $v->id ], 'blkrm-portal' ), $ctx['counts'][ (int) $v->id ] );
							}
							?>
							<option value="<?php echo (int) $v->id; ?>"<?php selected( (int) $v->id, (int) $version->id ); ?>><?php echo esc_html( implode( ' · ', $bits ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<noscript><button type="submit" class="btn btn--ghost"><?php esc_html_e( 'Show', 'blkrm-portal' ); ?></button></noscript>
			</form>
		<?php endif; ?>
		<button type="button" class="btn btn--ghost" data-blkrm-download="<?php echo (int) $file->id; ?>" data-version="<?php echo (int) $version->id; ?>"><?php echo Pages::icon( 'down', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Download', 'blkrm-portal' ); ?></button>
	</div>
</div>

<?php if ( ! $is_curr ) : ?>
	<p class="notice"><?php echo Pages::icon( 'info', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'You’re looking at an earlier version.', 'blkrm-portal' ); ?> <a class="link" href="<?php echo esc_url( Router::url( 'review/' . (int) $file->id ) ); ?>"><?php esc_html_e( 'See the current one', 'blkrm-portal' ); ?></a></p>
<?php endif; ?>

<div class="review" data-blkrm-review
	data-file="<?php echo (int) $file->id; ?>"
	data-version="<?php echo (int) $version->id; ?>"
	data-kind="<?php echo esc_attr( $markup ? $ctx['kind'] : '' ); ?>"
	data-src="<?php echo esc_url( $ctx['view_url'] ); ?>"
	data-pdfjs="<?php echo esc_url( BLKRM_PORTAL_URL . 'assets/vendor/pdfjs/' ); ?>">

	<div class="review__stage">
		<?php if ( $markup ) : ?>
			<div class="review__bar">
				<span class="small muted" data-blkrm-pin-hint><?php echo Pages::icon( 'pin', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Click anywhere on the proof to pin a comment.', 'blkrm-portal' ); ?></span>
				<label class="small nowrap"><input type="checkbox" data-blkrm-show-resolved> <?php esc_html_e( 'Show resolved pins', 'blkrm-portal' ); ?></label>
			</div>
			<div class="review__pages" data-blkrm-pages aria-label="<?php esc_attr_e( 'Proof', 'blkrm-portal' ); ?>">
				<?php if ( 'image' === $ctx['kind'] ) : ?>
					<div class="rpage" data-page="0">
						<img src="<?php echo esc_url( $ctx['view_url'] ); ?>" alt="<?php echo esc_attr( $file->name ); ?>" draggable="false">
					</div>
				<?php else : ?>
					<p class="review__loading muted" data-blkrm-pdf-loading><?php esc_html_e( 'Loading pages…', 'blkrm-portal' ); ?></p>
				<?php endif; ?>
			</div>
		<?php else : ?>
			<div class="review__none">
				<span class="file__ext file__ext--lg" aria-hidden="true"><?php echo esc_html( substr( strtoupper( (string) pathinfo( $file->name, PATHINFO_EXTENSION ) ), 0, 4 ) ); ?></span>
				<p class="muted"><?php esc_html_e( 'Pinned comments work on images and PDFs. You can still leave general comments on this file.', 'blkrm-portal' ); ?></p>
			</div>
		<?php endif; ?>
	</div>

	<aside class="review__side">
		<?php /* ---------- Proof round ---------- */ ?>
		<section class="panel panel--pad stack-sm round-box">
			<?php if ( $round ) : ?>
				<div class="row-between">
					<h2 class="title"><?php echo esc_html( sprintf( /* translators: %d: round number */ __( 'Round R%d', 'blkrm-portal' ), (int) $round->round ) ); ?><span class="dot">.</span></h2>
					<span class="status status--<?php echo esc_attr( $round->status ); ?>"><?php echo esc_html( $statuses[ $round->status ] ?? $round->status ); ?></span>
				</div>
				<p class="muted small">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: version, 2: person, 3: date */
							__( 'v%1$d sent for review by %2$s on %3$s', 'blkrm-portal' ),
							(int) $version->version,
							$round->requested_name ? $round->requested_name : '—',
							mysql2date( 'M j, Y', get_date_from_gmt( $round->requested_at ) )
						)
					);
					?>
				</p>
				<?php if ( $round->decided_at ) : ?>
					<p class="small">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: status, 2: person, 3: date */
								__( '%1$s by %2$s on %3$s', 'blkrm-portal' ),
								$statuses[ $round->status ] ?? $round->status,
								$round->decided_name ? $round->decided_name : __( 'someone', 'blkrm-portal' ),
								mysql2date( 'M j, Y', get_date_from_gmt( $round->decided_at ) )
							) . ( $round->on_behalf ? ' ' . __( '(on the client’s behalf)', 'blkrm-portal' ) : '' )
						);
						?>
					</p>
					<?php if ( $round->note ) : ?>
						<blockquote class="quote"><?php echo esc_html( $round->note ); ?></blockquote>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( Approvals::IN_REVIEW === $round->status && $ctx['can_approve'] ) : ?>
					<form class="decide" data-blkrm-decide="<?php echo (int) $round->id; ?>" data-note-optional>
						<div class="decide__btns">
							<button type="submit" class="btn btn--accent" name="decision" value="approved"><?php echo $is_staff ? esc_html__( 'Mark approved', 'blkrm-portal' ) : esc_html__( 'Approve this proof', 'blkrm-portal' ); ?></button>
							<button type="button" class="btn btn--ghost" data-blkrm-changes><?php esc_html_e( 'Request changes', 'blkrm-portal' ); ?></button>
						</div>
						<div class="decide__note" hidden>
							<label class="field">
								<span class="field__label"><?php esc_html_e( 'Anything to add?', 'blkrm-portal' ); ?></span>
								<textarea name="note" rows="3" placeholder="<?php esc_attr_e( 'Your open pinned comments are part of the request. Add a summary if it helps.', 'blkrm-portal' ); ?>"></textarea>
							</label>
							<button type="submit" class="btn btn--ghost" name="decision" value="changes_requested"><?php esc_html_e( 'Send change request', 'blkrm-portal' ); ?></button>
						</div>
						<?php if ( $is_staff ) : ?>
							<p class="muted small"><?php esc_html_e( 'You’re recording the client’s decision. It’s saved as “on the client’s behalf”.', 'blkrm-portal' ); ?></p>
						<?php endif; ?>
					</form>
				<?php endif; ?>
			<?php else : ?>
				<div class="row-between">
					<h2 class="title"><?php esc_html_e( 'Review', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
					<span class="status status--draft"><?php esc_html_e( 'Not sent', 'blkrm-portal' ); ?></span>
				</div>
				<p class="muted small">
					<?php
					if ( $last && Approvals::IN_REVIEW === $last->status ) {
						/* translators: 1: round, 2: version */
						echo esc_html( sprintf( __( 'R%1$d is waiting for approval on v%2$d.', 'blkrm-portal' ), (int) $last->round, $v_num[ (int) $last->version_id ] ?? 0 ) );
					} elseif ( $is_staff ) {
						esc_html_e( 'This version hasn’t been sent to the client for approval.', 'blkrm-portal' );
					} else {
						esc_html_e( 'BLKRM hasn’t asked for approval on this version. Comments are welcome.', 'blkrm-portal' );
					}
					?>
				</p>
			<?php endif; ?>
			<?php if ( $ctx['can_send'] ) : ?>
				<button type="button" class="btn btn--accent" data-blkrm-send-proof="<?php echo (int) $version->id; ?>">
					<?php echo esc_html( sprintf( /* translators: 1: version, 2: round */ __( 'Send v%1$d for review as R%2$d', 'blkrm-portal' ), (int) $version->version, $next_n ) ); ?>
				</button>
			<?php elseif ( $is_staff && $last && (int) $last->version_id === (int) $version->id && Approvals::IN_REVIEW !== $last->status ) : ?>
				<p class="muted small"><?php esc_html_e( 'For the next round, upload the revision as a new version (Files tab), then send it from here.', 'blkrm-portal' ); ?></p>
			<?php endif; ?>

			<?php if ( $ctx['rounds'] ) : ?>
				<ol class="rounds">
					<?php foreach ( array_reverse( $ctx['rounds'] ) as $r ) : ?>
						<li class="rounds__r<?php echo (int) $r->version_id === (int) $version->id ? ' is-here' : ''; ?>">
							<a href="<?php echo esc_url( add_query_arg( 'v', (int) $r->version_id, Router::url( 'review/' . (int) $file->id ) ) ); ?>">
								<strong>R<?php echo (int) $r->round; ?></strong>
								<span class="muted">v<?php echo (int) ( $v_num[ (int) $r->version_id ] ?? 0 ); ?> · <?php echo esc_html( mysql2date( 'M j', get_date_from_gmt( $r->requested_at ) ) ); ?></span>
							</a>
							<span class="status status--<?php echo esc_attr( $r->status ); ?>"><?php echo esc_html( $statuses[ $r->status ] ?? $r->status ); ?></span>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</section>

		<?php /* ---------- Comments ---------- */ ?>
		<section class="panel comments" aria-labelledby="comments-title">
			<div class="panel__head">
				<h2 class="title" id="comments-title"><?php esc_html_e( 'Comments', 'blkrm-portal' ); ?><span class="dot">.</span></h2>
				<div class="chips" role="group" aria-label="<?php esc_attr_e( 'Show', 'blkrm-portal' ); ?>">
					<button type="button" class="chip-btn" aria-pressed="true" data-blkrm-cfilter="open"><?php esc_html_e( 'Open', 'blkrm-portal' ); ?> <span data-blkrm-open-n></span></button>
					<button type="button" class="chip-btn" aria-pressed="false" data-blkrm-cfilter="resolved"><?php esc_html_e( 'Resolved', 'blkrm-portal' ); ?></button>
				</div>
			</div>
			<form class="composer" data-blkrm-composer>
				<p class="composer__pin small" data-blkrm-composer-pin><?php echo $markup ? esc_html__( 'Click the proof to pin your comment to a spot, or post it as a general comment.', 'blkrm-portal' ) : esc_html__( 'General comment', 'blkrm-portal' ); ?></p>
				<label class="sr-only" for="comment-body"><?php esc_html_e( 'Comment', 'blkrm-portal' ); ?></label>
				<textarea id="comment-body" name="body" rows="3" maxlength="2000" placeholder="<?php esc_attr_e( 'What should change here?', 'blkrm-portal' ); ?>"></textarea>
				<div class="row-between">
					<button type="button" class="link small" data-blkrm-clear-pin hidden><?php esc_html_e( 'Remove pin', 'blkrm-portal' ); ?></button>
					<button type="submit" class="btn btn--accent btn--sm"><?php echo Pages::icon( 'chat', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Post comment', 'blkrm-portal' ); ?></button>
				</div>
			</form>
			<ol class="threads" data-blkrm-threads aria-live="polite">
				<li class="muted small threads__empty"><?php esc_html_e( 'Loading…', 'blkrm-portal' ); ?></li>
			</ol>
		</section>
	</aside>
</div>

<div class="toast" data-blkrm-toast role="status" aria-live="polite" hidden></div>
