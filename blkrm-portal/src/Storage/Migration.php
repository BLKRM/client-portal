<?php
/**
 * "Move files to R2": copies stored files from the site's disk to the R2
 * bucket, a few at a time, so each admin request stays short.
 *
 * Per file version:
 *   1. copy the encrypted object to R2 (no decryption; same bytes);
 *   2. check R2 now holds exactly as many bytes as the local file;
 *   3. switch the version to R2;
 *   4. delete the local copy.
 * If any step fails the version stays local and nothing is deleted.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Storage;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Local → R2 mover.
 */
final class Migration {

	const LOCK = 'blkrm_portal_r2_move_lock';

	/**
	 * Files still stored on the site.
	 *
	 * @return array{count:int,bytes:int}
	 */
	public static function remaining() {
		global $wpdb;
		$v   = Schema::table( 'file_versions' );
		$row = $wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(SUM(stored_size),0) AS b FROM {$v} WHERE backend = 'local' AND storage_key <> ''" ); // phpcs:ignore
		return array(
			'count' => $row ? (int) $row->n : 0,
			'bytes' => $row ? (int) $row->b : 0,
		);
	}

	/**
	 * Move files for up to $seconds (always at least one file).
	 *
	 * @param int $user_id Admin running the move.
	 * @param int $seconds Time budget.
	 * @return array{moved:int,bytes:int,remaining:array,error:string}
	 */
	public static function step( $user_id, $seconds = 20 ) {
		global $wpdb;
		$out = array(
			'moved'     => 0,
			'bytes'     => 0,
			'remaining' => array(),
			'error'     => '',
		);
		if ( ! Backends::r2_ready() ) {
			$out['error']     = __( 'Run a passing R2 connection test first.', 'blkrm-portal' );
			$out['remaining'] = self::remaining();
			return $out;
		}
		// One mover at a time (a lock older than 15 minutes is stale).
		$lock = (int) get_option( self::LOCK, 0 );
		if ( $lock && $lock > time() - 900 ) {
			$out['error']     = __( 'A move is already running. Try again in a minute.', 'blkrm-portal' );
			$out['remaining'] = self::remaining();
			return $out;
		}
		update_option( self::LOCK, time(), false );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$v       = Schema::table( 'file_versions' );
		$local   = new LocalPrivateAdapter();
		$r2      = Backends::get( Backends::R2 );
		$started = time();
		$skip    = array();

		try {
			do {
				$exclude = $skip ? ' AND id NOT IN (' . implode( ',', array_map( 'intval', $skip ) ) . ')' : '';
				$row     = $wpdb->get_row( "SELECT id, file_id, storage_key FROM {$v} WHERE backend = 'local' AND storage_key <> ''{$exclude} ORDER BY id ASC LIMIT 1" ); // phpcs:ignore
				if ( ! $row ) {
					break;
				}
				$path = $local->object_path( $row->storage_key );
				if ( ! is_file( $path ) ) {
					// Nothing on disk (e.g. removed by hand): report and move on.
					$skip[]       = (int) $row->id;
					$out['error'] = sprintf( /* translators: %d: version id */ __( 'File version #%d is missing from the site\'s storage and was skipped.', 'blkrm-portal' ), (int) $row->id );
					continue;
				}
				$local_size = (int) filesize( $path );
				$r2_size    = $r2->import_file( $path, $row->storage_key );
				if ( $r2_size !== $local_size ) {
					$r2->delete( $row->storage_key );
					throw new \RuntimeException( sprintf( 'Size check failed for version #%d (site %d bytes, R2 %d bytes).', (int) $row->id, $local_size, $r2_size ) );
				}
				$wpdb->update( $v, array( 'backend' => Backends::R2 ), array( 'id' => (int) $row->id, 'backend' => Backends::LOCAL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$local->delete( $row->storage_key );
				++$out['moved'];
				$out['bytes'] += $local_size;
			} while ( time() - $started < $seconds );
		} catch ( \Exception $e ) {
			$out['error'] = $e->getMessage();
		} finally {
			delete_option( self::LOCK );
		}

		if ( $out['moved'] ) {
			AuditLog::record(
				'files_moved_to_r2',
				array(
					'user_id'     => (int) $user_id,
					'object_type' => 'storage',
					'details'     => array(
						'files' => $out['moved'],
						'bytes' => $out['bytes'],
					),
				)
			);
		}
		$out['remaining'] = self::remaining();
		return $out;
	}
}
