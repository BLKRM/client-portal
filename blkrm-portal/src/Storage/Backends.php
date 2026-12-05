<?php
/**
 * Which storage backend holds what.
 *
 * - Every file version and upload session records its backend ('local' or
 *   'r2'), so files keep working wherever they were saved.
 * - New uploads go to R2 only after an admin switches it on in Settings
 *   (which requires a passing connection test). Otherwise: local.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Backend registry.
 */
final class Backends {

	const LOCAL = 'local';
	const R2    = 'r2';

	/** Option: backend for new uploads. */
	const OPTION = 'blkrm_portal_backend';

	/** Option: last R2 connection test {ok, at, bucket}. */
	const OPTION_TEST = 'blkrm_portal_r2_test';

	/**
	 * Adapters built this request.
	 *
	 * @var array<string,StorageAdapter>
	 */
	private static $cache = array();

	/**
	 * Adapter for a backend name.
	 *
	 * @param string $name Backend name.
	 * @return StorageAdapter
	 */
	public static function get( $name ) {
		$name = self::R2 === $name ? self::R2 : self::LOCAL;
		if ( ! isset( self::$cache[ $name ] ) ) {
			self::$cache[ $name ] = self::R2 === $name ? new R2Adapter() : new LocalPrivateAdapter();
		}
		return self::$cache[ $name ];
	}

	/**
	 * Backend new uploads should use.
	 *
	 * @return string
	 */
	public static function for_new_uploads() {
		$chosen = (string) get_option( self::OPTION, self::LOCAL );
		if ( self::R2 === $chosen && self::r2_ready() ) {
			return self::R2;
		}
		return self::LOCAL;
	}

	/**
	 * R2 can take new uploads: configured, tested OK against this bucket, and
	 * upload chunks are big enough for R2 multipart parts.
	 *
	 * @return bool
	 */
	public static function r2_ready() {
		if ( ! R2Client::is_configured() ) {
			return false;
		}
		$test = self::last_test();
		if ( ! $test || empty( $test['ok'] ) || ( $test['bucket'] ?? '' ) !== trim( (string) constant( 'BLKRM_PORTAL_R2_BUCKET' ) ) ) {
			return false;
		}
		return \BLKRM\Portal\Files\UploadService::chunk_bytes() >= R2Adapter::MIN_PART;
	}

	/**
	 * Last R2 connection test result, or null.
	 *
	 * @return array|null
	 */
	public static function last_test() {
		$t = get_option( self::OPTION_TEST, null );
		return is_array( $t ) ? $t : null;
	}

	/**
	 * Run the R2 self-test and remember the outcome.
	 *
	 * @return array{ok:bool,steps:array}
	 */
	public static function test_r2() {
		try {
			$result = ( new R2Adapter( R2Client::from_constants() ) )->self_test();
		} catch ( \Exception $e ) {
			$result = array(
				'ok'    => false,
				'steps' => array(
					array(
						'label'  => __( 'Read settings from wp-config.php', 'blkrm-portal' ),
						'ok'     => false,
						'detail' => $e->getMessage(),
					),
				),
			);
		}
		update_option(
			self::OPTION_TEST,
			array(
				'ok'     => (bool) $result['ok'],
				'at'     => time(),
				'bucket' => defined( 'BLKRM_PORTAL_R2_BUCKET' ) ? trim( (string) constant( 'BLKRM_PORTAL_R2_BUCKET' ) ) : '',
				'steps'  => $result['steps'],
			),
			false
		);
		if ( ! $result['ok'] && self::R2 === get_option( self::OPTION ) ) {
			// Keep uploads working: fall back to local until R2 passes again.
			update_option( self::OPTION, self::LOCAL, false );
		}
		return $result;
	}

	/**
	 * Clear cached adapters (tests).
	 */
	public static function reset() {
		self::$cache = array();
	}
}
