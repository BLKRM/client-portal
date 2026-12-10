<?php
/**
 * Prints the portal's own HTML document head/foot. The portal deliberately
 * does NOT call wp_head()/wp_footer(), so theme, Elementor and other plugin
 * styles never leak in; only BLKRM assets load.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Portal;

use BLKRM\Portal\Files\UploadService;

defined( 'ABSPATH' ) || exit;

/**
 * Document + asset printer.
 */
final class Assets {

	/**
	 * Adobe Fonts kit carrying Proxima Nova (BLKRM brand face). The portal's
	 * domain must be allowed in the kit's settings. Filter to '' to disable.
	 *
	 * @return string
	 */
	public static function font_css_url() {
		return (string) apply_filters( 'blkrm_portal_font_css', 'https://use.typekit.net/agr6dga.css' );
	}

	/**
	 * Open the document.
	 *
	 * @param string $title      Page title.
	 * @param string $theme      light|dark|system.
	 * @param string $body_class Body class.
	 */
	public static function print_document_start( $title, $theme, $body_class = '' ) {
		$css     = BLKRM_PORTAL_URL . 'assets/css/portal.css?ver=' . rawurlencode( BLKRM_PORTAL_VERSION );
		$font    = self::font_css_url();
		$favicon = BLKRM_PORTAL_URL . 'assets/img/favicon.svg';
		?><!doctype html>
<html <?php language_attributes(); ?> data-theme="<?php echo esc_attr( $theme ); ?>">
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $title . ' · BLKRM Portal' ); ?></title>
<link rel="icon" href="<?php echo esc_url( $favicon ); ?>" type="image/svg+xml">
<?php if ( $font ) : ?>
<link rel="stylesheet" href="<?php echo esc_url( $font ); ?>">
<?php endif; ?>
<link rel="stylesheet" href="<?php echo esc_url( $css ); ?>">
<script>
(function(){var t=document.documentElement.getAttribute('data-theme');try{var s=localStorage.getItem('blkrm-theme');if(s==='light'||s==='dark'){t=s;}}catch(e){}if(t==='system'){t=window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';}document.documentElement.setAttribute('data-theme',t);})();
</script>
</head>
<body class="<?php echo esc_attr( $body_class ); ?>">
		<?php
	}

	/**
	 * Close the document, adding the portal script and its config.
	 *
	 * @param bool     $with_app_js Whether to load portal.js.
	 * @param string[] $scripts     Extra page scripts (file names under assets/js/), loaded after portal.js.
	 */
	public static function print_document_end( $with_app_js = false, array $scripts = array() ) {
		if ( $with_app_js ) {
			$config = array(
				'restUrl'   => esc_url_raw( rest_url( 'blkrm/v1/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'chunkSize' => UploadService::chunk_bytes(),
				'maxBytes'  => UploadService::max_file_bytes(),
				'i18n'      => array(
					'needProjectName' => __( 'Give the project a name.', 'blkrm-portal' ),
					'needClient'      => __( 'Choose a client.', 'blkrm-portal' ),
					'dueBeforeStart'  => __( 'The due date is before the start date.', 'blkrm-portal' ),
					'noPreview'       => __( 'This file type can’t be shown in the browser. Download it to open it.', 'blkrm-portal' ),
					'loading'         => __( 'Loading…', 'blkrm-portal' ),
					'current'         => __( 'Current', 'blkrm-portal' ),
					'view'            => __( 'View', 'blkrm-portal' ),
					'download'        => __( 'Download', 'blkrm-portal' ),
					'makeCurrent'     => __( 'Make current', 'blkrm-portal' ),
					'saved'           => __( 'Saved', 'blkrm-portal' ),
					'delFile'         => __( 'Delete this file and all its versions?', 'blkrm-portal' ),
					'uploading' => __( 'Uploading', 'blkrm-portal' ),
					'paused'    => __( 'Paused. Resume picks up where it left off.', 'blkrm-portal' ),
					'done'      => __( 'Uploaded', 'blkrm-portal' ),
					'failed'    => __( 'Upload failed', 'blkrm-portal' ),
					'pause'     => __( 'Pause', 'blkrm-portal' ),
					'resume'    => __( 'Resume', 'blkrm-portal' ),
					'cancel'    => __( 'Cancel', 'blkrm-portal' ),
					'tooLarge'  => __( 'This file is larger than the upload limit.', 'blkrm-portal' ),
					/* translators: 1: project name, 2: stage */
					'movedTo'   => __( '%1$s moved to %2$s.', 'blkrm-portal' ),
					'saved'     => __( 'Saved.', 'blkrm-portal' ),
					'moveTo'    => __( 'Move to…', 'blkrm-portal' ),
					/* translators: 1: shown, 2: total */
					'shown'     => __( 'Showing %1$d of %2$d', 'blkrm-portal' ),
					'delMs'     => __( 'Remove this milestone?', 'blkrm-portal' ),
					'needNote'  => __( 'Tell us what to change.', 'blkrm-portal' ),
					'todoDone'    => __( 'Marked done.', 'blkrm-portal' ),
					'todoOpen'    => __( 'Reopened.', 'blkrm-portal' ),
					'todoShown'   => __( 'Now visible to the client.', 'blkrm-portal' ),
					'todoHidden'  => __( 'Hidden from the client.', 'blkrm-portal' ),
					'todoDeleted' => __( 'To-do deleted.', 'blkrm-portal' ),
					'delTodo'     => __( 'Delete this to-do?', 'blkrm-portal' ),
					'saving'      => __( 'Saving…', 'blkrm-portal' ),
					'draftSaved'  => __( 'Draft saved.', 'blkrm-portal' ),
					'saveFailed'  => __( 'Couldn’t save the draft. Check your connection.', 'blkrm-portal' ),
					/* translators: %s: list of fields */
					'stillNeeded' => __( 'Still needed: %s.', 'blkrm-portal' ),
					'needMsg'     => __( 'Add a message first.', 'blkrm-portal' ),
					'delDraft'    => __( 'Discard this draft and its files?', 'blkrm-portal' ),
					'removeFile'  => __( 'Remove this file?', 'blkrm-portal' ),
					'delRes'      => __( 'Delete this resource and its file? Clients lose access right away.', 'blkrm-portal' ),
					'resSaved'    => __( 'Resource saved.', 'blkrm-portal' ),
					'waitUploads' => __( 'Wait for the uploads to finish, then send.', 'blkrm-portal' ),
					'pinHere'     => __( 'Click the proof to pin your comment to a spot, or post it as a general comment.', 'blkrm-portal' ),
					/* translators: %d: pin number */
					'pinN'        => __( 'Pin %d', 'blkrm-portal' ),
					/* translators: 1: pin number, 2: page number */
					'pinOnPage'   => __( 'Pin %1$d on page %2$d', 'blkrm-portal' ),
					/* translators: %d: page number */
					'pageN'       => __( 'Page %d', 'blkrm-portal' ),
					'general'     => __( 'General', 'blkrm-portal' ),
					'removePin'   => __( 'Remove pin', 'blkrm-portal' ),
					'reply'       => __( 'Reply', 'blkrm-portal' ),
					'resolve'     => __( 'Resolve', 'blkrm-portal' ),
					'reopen'      => __( 'Reopen', 'blkrm-portal' ),
					'delete'      => __( 'Delete', 'blkrm-portal' ),
					'delComment'  => __( 'Delete this comment?', 'blkrm-portal' ),
					'deleted'     => __( 'Comment deleted', 'blkrm-portal' ),
					/* translators: %s: person */
					'resolvedBy'  => __( 'Resolved by %s', 'blkrm-portal' ),
					'noOpen'      => __( 'No open comments on this version.', 'blkrm-portal' ),
					'noResolved'  => __( 'Nothing resolved yet.', 'blkrm-portal' ),
					'needComment' => __( 'Write a comment first.', 'blkrm-portal' ),
					'posted'      => __( 'Comment posted.', 'blkrm-portal' ),
					'blkrm'       => __( 'BLKRM', 'blkrm-portal' ),
					'pdfFailed'   => __( 'This PDF couldn’t be shown here. Download it to open it.', 'blkrm-portal' ),
					'you'         => __( 'You', 'blkrm-portal' ),
					'msgDeleted'  => __( 'Message deleted', 'blkrm-portal' ),
					'delMsg'      => __( 'Delete this message? Its files stay in the project.', 'blkrm-portal' ),
					'needMessage' => __( 'Write a message or attach a file.', 'blkrm-portal' ),
					'newMsgs'     => __( 'New messages', 'blkrm-portal' ),
					'remove'      => __( 'Remove', 'blkrm-portal' ),
					'noNotes'     => __( 'You’re all caught up.', 'blkrm-portal' ),
					'prefsSaved'  => __( 'Saved', 'blkrm-portal' ),
					'today'       => __( 'Today', 'blkrm-portal' ),
				),
				'stages'    => \BLKRM\Portal\Data\Projects::stages(),
			);
			?>
<script>window.BLKRM_PORTAL = <?php echo wp_json_encode( $config ); ?>;</script>
<script src="<?php echo esc_url( BLKRM_PORTAL_URL . 'assets/js/portal.js?ver=' . rawurlencode( BLKRM_PORTAL_VERSION ) ); ?>" defer></script>
			<?php
			foreach ( $scripts as $script ) {
				printf( '<script src="%s" defer></script>' . "\n", esc_url( BLKRM_PORTAL_URL . 'assets/js/' . sanitize_file_name( $script ) . '?ver=' . rawurlencode( BLKRM_PORTAL_VERSION ) ) );
			}
		}
		echo "</body>\n</html>\n";
	}
}
