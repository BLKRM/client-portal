<?php
/**
 * Uninstall. Removes roles and settings. Client data (tables + stored files)
 * is kept unless "BLKRM_PORTAL_DELETE_DATA" is defined true in wp-config.php,
 * so deleting the plugin by accident never destroys client files. Files in
 * Cloudflare R2 are never deleted here; empty the bucket in Cloudflare.
 *
 * @package BLKRM\Portal
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Auth/Roles.php';
require_once __DIR__ . '/src/Install/Schema.php';

// Roles stay unless data is deleted too: deleting the plugin to upload a new
// version must not strip everyone's access.
if ( defined( 'BLKRM_PORTAL_DELETE_DATA' ) && true === BLKRM_PORTAL_DELETE_DATA ) {
	\BLKRM\Portal\Auth\Roles::uninstall();
}

wp_clear_scheduled_hook( 'blkrm_portal_cleanup_uploads' );
wp_clear_scheduled_hook( 'blkrm_portal_notify_digest' );

foreach ( array( 'blkrm_portal_slug', 'blkrm_portal_rewrites', 'blkrm_portal_r2_test', 'blkrm_portal_r2_move_lock' ) as $option ) {
	delete_option( $option );
}

if ( defined( 'BLKRM_PORTAL_DELETE_DATA' ) && true === BLKRM_PORTAL_DELETE_DATA ) {
	global $wpdb;
	foreach ( \BLKRM\Portal\Install\Schema::tables() as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}
	$dir = (string) get_option( 'blkrm_portal_storage_dir', '' );
	if ( '' !== $dir && is_dir( $dir ) && false !== strpos( basename( $dir ), 'blkrm' ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() ); // phpcs:ignore
		}
		rmdir( $dir ); // phpcs:ignore
	}
	foreach ( array( 'blkrm_portal_db_version', 'blkrm_portal_storage_dir', 'blkrm_portal_master_key', 'blkrm_portal_backend' ) as $option ) {
		delete_option( $option );
	}
	delete_metadata( 'user', 0, 'blkrm_portal_theme', '', true );
	delete_metadata( 'user', 0, 'blkrm_portal_email_prefs', '', true );
	delete_metadata( 'user', 0, 'blkrm_portal_projects_view', '', true );
	$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'blkrm\\_msg\\_read\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
