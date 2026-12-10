<?php
/**
 * Versioned migrations. Each step runs once, in order, and the stored
 * version moves forward only after a step succeeds. Later phases append
 * steps (e.g. approvals, to-dos, requests) without touching earlier ones.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Install;

use BLKRM\Portal\Auth\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Migration runner.
 */
final class Migrator {

	const OPTION = 'blkrm_portal_db_version';

	/**
	 * Ordered list of migrations: version => callable.
	 *
	 * @return array<int, callable>
	 */
	public static function migrations() {
		return array(
			1 => array( __CLASS__, 'migrate_1' ),
			2 => array( __CLASS__, 'migrate_2' ),
			3 => array( __CLASS__, 'migrate_3' ),
			4 => array( __CLASS__, 'migrate_4' ),
			5 => array( __CLASS__, 'migrate_5' ),
			6 => array( __CLASS__, 'migrate_6' ),
			7 => array( __CLASS__, 'migrate_7' ),
			8 => array( __CLASS__, 'migrate_8' ),
			9 => array( __CLASS__, 'migrate_9' ),
			10 => array( __CLASS__, 'migrate_10' ),
		);
	}

	/**
	 * Latest known version.
	 *
	 * @return int
	 */
	public static function latest() {
		$keys = array_keys( self::migrations() );
		return (int) max( $keys );
	}

	/**
	 * Run pending migrations if the stored version is behind.
	 */
	public static function maybe_migrate() {
		$current = (int) get_option( self::OPTION, 0 );
		if ( $current >= self::latest() ) {
			return;
		}
		foreach ( self::migrations() as $version => $callback ) {
			if ( $version <= $current ) {
				continue;
			}
			call_user_func( $callback );
			update_option( self::OPTION, $version, false );
			$current = $version;
		}
	}

	/**
	 * Base tables, roles and capabilities.
	 */
	public static function migrate_1() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::v1() );
		Roles::install();
	}

	/**
	 * 0.1.2: move still-empty storage out of the web root where the host
	 * allows (first installs on WordPress.com landed inside wp-content).
	 */
	public static function migrate_2() {
		\BLKRM\Portal\Storage\LocalPrivateAdapter::relocate_if_empty();
	}

	/**
	 * 0.1.3: projects can have several types (wider column).
	 */
	public static function migrate_3() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::v1() );
	}

	/**
	 * 0.2.0: each file version and upload records its storage backend
	 * (local disk or Cloudflare R2). Existing rows default to local.
	 */
	public static function migrate_4() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::v1() );
	}

	/**
	 * 0.2.1: R2 multipart UploadIds are longer than 255 characters (343
	 * seen in practice), so the uploads.remote_id column is widened.
	 */
	public static function migrate_5() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::v1() );
	}

	/**
	 * 0.3.0: Projects board. Phase dates per stage (Timeline), Scope + Brief
	 * approvals (the gate out of Scope + Brief), and a scope-of-work field.
	 */
	public static function migrate_6() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::v1() );
	}

	/**
	 * 0.4.0: To-dos (staff and client), with a per-to-do "visible to
	 * client" switch.
	 */
	public static function migrate_7() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::v1() );
	}

	/**
	 * 0.5.0: Requests (project intake, notes history) and Resources. Files
	 * and uploads can belong to a request or a resource instead of a project.
	 */
	public static function migrate_8() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::v1() );
	}

	/**
	 * 0.7.1: Feedback. Pinned comments on file versions, and proof
	 * approvals (kind 'proof') that point at a file version and a round.
	 */
	public static function migrate_9() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::v1() );
	}

	/**
	 * 0.8.0: project messages (attachments are project files with a
	 * message_id) and in-app notifications with an email queue.
	 */
	public static function migrate_10() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::v1() );
	}
}
