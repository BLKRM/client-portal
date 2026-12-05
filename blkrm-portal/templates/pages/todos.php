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
		<noscript><button type="submit" class="btn btn--ghost"><?php esc_html_e( 'Filter', 'blkrm-portal' ); ?></button></noscript>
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
	include BLKRM_PORTAL_DIR . 'templates/parts/todos.php';
	?>
</div>
<div class="toast" data-blkrm-toast role="status" aria-live="polite" hidden></div>
