<?php
/**
 * Files and their versions. A file is a stable record; each upload of a new
 * revision adds a version (v1, v2, …) and moves current_version_id.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * File repository.
 */
final class Files {

	/**
	 * Get a file (with its current version's fields).
	 *
	 * @param int $id File ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$f = Schema::table( 'files' );
		$v = Schema::table( 'file_versions' );
		return $wpdb->get_row( // phpcs:ignore
			$wpdb->prepare(
				"SELECT f.*, v.version, v.size, v.mime, v.storage_key, v.backend, v.uploaded_by, v.created_at AS version_created_at FROM {$f} f LEFT JOIN {$v} v ON v.id = f.current_version_id WHERE f.id = %d AND f.deleted_at IS NULL", // phpcs:ignore
				$id
			)
		);
	}

	/**
	 * Get one version.
	 *
	 * @param int $version_id Version ID.
	 * @return object|null
	 */
	public static function version( $version_id ) {
		global $wpdb;
		$v = Schema::table( 'file_versions' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$v} WHERE id = %d", $version_id ) ); // phpcs:ignore
	}

	/**
	 * All versions of a file, newest first.
	 *
	 * @param int $file_id File ID.
	 * @return object[]
	 */
	public static function versions( $file_id ) {
		global $wpdb;
		$v = Schema::table( 'file_versions' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$v} WHERE file_id = %d ORDER BY version DESC", $file_id ) ); // phpcs:ignore
	}

	/**
	 * Files in a project, or every project of an org, or everywhere (null).
	 *
	 * @param array $where project_id, org_id, request_id, resource_id.
	 * @return object[]
	 */
	public static function list_for( array $where ) {
		global $wpdb;
		$f   = Schema::table( 'files' );
		$v   = Schema::table( 'file_versions' );
		$p   = Schema::table( 'projects' );
		$sql = "SELECT f.*, v.version, v.size, v.mime, v.created_at AS version_created_at, u.display_name AS uploader_name, p.name AS project_name
			FROM {$f} f
			LEFT JOIN {$v} v ON v.id = f.current_version_id
			LEFT JOIN {$p} p ON p.id = f.project_id
			LEFT JOIN {$wpdb->users} u ON u.ID = v.uploaded_by
			WHERE f.deleted_at IS NULL";
		$args = array();
		if ( isset( $where['project_id'] ) ) {
			$sql   .= ' AND f.project_id = %d';
			$args[] = (int) $where['project_id'];
		}
		if ( isset( $where['org_id'] ) ) {
			$sql   .= ' AND f.org_id = %d';
			$args[] = (int) $where['org_id'];
		}
		if ( ! empty( $where['library'] ) ) {
			// The Brand Library: org files that belong to no project.
			$sql .= ' AND f.project_id = 0 AND f.org_id > 0';
		} elseif ( ! empty( $where['projects_only'] ) ) {
			$sql .= ' AND f.project_id > 0';
		}
		// Request attachments and resource files live apart from project
		// files until a request is accepted.
		foreach ( array( 'request_id', 'resource_id' ) as $col ) {
			if ( isset( $where[ $col ] ) ) {
				$sql   .= " AND f.{$col} = %d";
				$args[] = (int) $where[ $col ];
			} else {
				$sql .= " AND f.{$col} = 0";
			}
		}
		$sql .= ' ORDER BY f.folder = \'\' DESC, f.folder ASC, f.updated_at DESC';
		return $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql ); // phpcs:ignore
	}

	/**
	 * Record a finished upload: new file, or new version of an existing file.
	 *
	 * @param array $data org_id, project_id, folder, name, file_id (optional), storage_key, size, stored_size, mime, user_id.
	 * @return array{file_id:int,version_id:int,version:int}
	 */
	public static function record_upload( array $data ) {
		global $wpdb;
		$now     = gmdate( 'Y-m-d H:i:s' );
		$files   = Schema::table( 'files' );
		$file_id = absint( $data['file_id'] ?? 0 );

		if ( $file_id ) {
			$version = 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(version) FROM ' . Schema::table( 'file_versions' ) . ' WHERE file_id = %d', $file_id ) ); // phpcs:ignore
		} else {
			$wpdb->insert( // phpcs:ignore
				$files,
				array(
					'org_id'     => (int) $data['org_id'],
					'project_id' => (int) $data['project_id'],
					'request_id' => (int) ( $data['request_id'] ?? 0 ),
					'resource_id' => (int) ( $data['resource_id'] ?? 0 ),
					'folder'     => self::clean_folder( (string) ( $data['folder'] ?? '' ) ),
					'name'       => (string) $data['name'],
					'created_by' => (int) $data['user_id'],
					'created_at' => $now,
					'updated_at' => $now,
				)
			);
			$file_id = (int) $wpdb->insert_id;
			$version = 1;
		}

		$wpdb->insert( // phpcs:ignore
			Schema::table( 'file_versions' ),
			array(
				'file_id'     => $file_id,
				'version'     => $version,
				'storage_key' => (string) $data['storage_key'],
				'backend'     => (string) ( $data['backend'] ?? 'local' ),
				'size'        => (int) $data['size'],
				'stored_size' => (int) $data['stored_size'],
				'mime'        => (string) $data['mime'],
				'note'        => (string) ( $data['note'] ?? '' ),
				'uploaded_by' => (int) $data['user_id'],
				'created_at'  => $now,
			)
		);
		$version_id = (int) $wpdb->insert_id;

		$wpdb->update( $files, array( 'current_version_id' => $version_id, 'updated_at' => $now ), array( 'id' => $file_id ) ); // phpcs:ignore

		return array(
			'file_id'    => $file_id,
			'version_id' => $version_id,
			'version'    => $version,
		);
	}

	/**
	 * Whether a file is in an org's Brand Library.
	 *
	 * @param object $file File row.
	 * @return bool
	 */
	public static function in_library( $file ) {
		return 0 === (int) $file->project_id && 0 === (int) ( $file->request_id ?? 0 ) && 0 === (int) ( $file->resource_id ?? 0 ) && (int) $file->org_id > 0;
	}

	/**
	 * Clean a folder path: "Logos / Final//" → "Logos/Final". Up to four
	 * levels, no "." or ".." parts, 190 characters at most.
	 *
	 * @param string $folder Folder path.
	 * @return string
	 */
	public static function clean_folder( $folder ) {
		$parts = array();
		foreach ( preg_split( '#[/\\\\]+#', (string) $folder ) as $part ) {
			$part = trim( preg_replace( '/[\x00-\x1F<>:"|?*]+/', '', $part ) );
			$part = trim( preg_replace( '/\s+/', ' ', $part ), ' .' );
			if ( '' !== $part ) {
				$parts[] = function_exists( 'mb_substr' ) ? mb_substr( $part, 0, 60 ) : substr( $part, 0, 60 );
			}
		}
		$path = implode( '/', array_slice( $parts, 0, 4 ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $path, 0, 190 ) : substr( $path, 0, 190 );
	}

	/**
	 * Distinct folders used by a set of files, sorted.
	 *
	 * @param object[] $files Files.
	 * @return string[]
	 */
	public static function folders( array $files ) {
		$out = array();
		foreach ( $files as $f ) {
			if ( '' !== (string) $f->folder ) {
				$out[ (string) $f->folder ] = true;
			}
		}
		$out = array_keys( $out );
		natcasesort( $out );
		return array_values( $out );
	}

	/**
	 * How the browser can show a file inline (null: download only). TIFF,
	 * AI, PSD and SVG are left out: browsers can't show the first three, and
	 * SVG can carry script.
	 *
	 * @param string $mime MIME type.
	 * @param string $name File name.
	 * @return string|null image|pdf|video|audio
	 */
	public static function preview_kind( $mime, $name = '' ) {
		$ext = strtolower( (string) pathinfo( (string) $name, PATHINFO_EXTENSION ) );
		$map = array(
			'jpg'  => 'image',
			'jpeg' => 'image',
			'png'  => 'image',
			'gif'  => 'image',
			'webp' => 'image',
			'avif' => 'image',
			'pdf'  => 'pdf',
			'mp4'  => 'video',
			'm4v'  => 'video',
			'webm' => 'video',
			'mov'  => 'video',
			'mp3'  => 'audio',
			'm4a'  => 'audio',
			'wav'  => 'audio',
		);
		$kind = $map[ $ext ] ?? null;
		if ( ! $kind ) {
			return null;
		}
		// The stored MIME type must agree with the extension.
		$mime = strtolower( (string) $mime );
		$ok   = array(
			'image' => 0 === strpos( $mime, 'image/' ) && 'image/svg+xml' !== $mime && 'image/tiff' !== $mime,
			'pdf'   => 'application/pdf' === $mime,
			'video' => 0 === strpos( $mime, 'video/' ),
			'audio' => 0 === strpos( $mime, 'audio/' ),
		);
		return $ok[ $kind ] ? $kind : null;
	}

	/**
	 * Rename or move a file.
	 *
	 * @param int   $file_id File ID.
	 * @param array $data    name, folder.
	 */
	public static function update( $file_id, array $data ) {
		global $wpdb;
		$set = array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
		if ( isset( $data['name'] ) ) {
			$set['name'] = (string) $data['name'];
		}
		if ( isset( $data['folder'] ) ) {
			$set['folder'] = self::clean_folder( $data['folder'] );
		}
		$wpdb->update( Schema::table( 'files' ), $set, array( 'id' => (int) $file_id ) ); // phpcs:ignore
	}

	/**
	 * Make an earlier version the current one (the history is kept).
	 *
	 * @param int $file_id    File ID.
	 * @param int $version_id Version ID.
	 * @return bool
	 */
	public static function restore( $file_id, $version_id ) {
		global $wpdb;
		$v = self::version( $version_id );
		if ( ! $v || (int) $v->file_id !== (int) $file_id ) {
			return false;
		}
		$wpdb->update( Schema::table( 'files' ), array( 'current_version_id' => (int) $v->id, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $file_id ) ); // phpcs:ignore
		return true;
	}

	/**
	 * Soft-delete a file (versions and stored objects are purged separately).
	 *
	 * @param int $file_id File ID.
	 */
	public static function soft_delete( $file_id ) {
		global $wpdb;
		$wpdb->update( Schema::table( 'files' ), array( 'deleted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $file_id ) ); // phpcs:ignore
	}
}
