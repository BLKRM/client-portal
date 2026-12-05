<?php
/**
 * Resources: BLKRM's library of trainings, workshops, worksheets,
 * templates and guides. A resource is for every client (org_id 0) or for
 * one client only, and is an uploaded file, a video (file or embed link) or
 * an external link. Opening one is recorded in the audit log.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Resource repository and rules.
 */
final class Resources {

	const NEW_DAYS = 14;

	/**
	 * Kinds (filter chips + card label).
	 *
	 * @return array<string, array{label:string, plural:string, cta:string}>
	 */
	public static function kinds() {
		return array(
			'training'  => array( 'label' => __( 'Free training', 'blkrm-portal' ), 'plural' => __( 'Trainings', 'blkrm-portal' ), 'cta' => __( 'Start', 'blkrm-portal' ) ),
			'workshop'  => array( 'label' => __( 'Recorded workshop', 'blkrm-portal' ), 'plural' => __( 'Workshops', 'blkrm-portal' ), 'cta' => __( 'Watch', 'blkrm-portal' ) ),
			'worksheet' => array( 'label' => __( 'Worksheet', 'blkrm-portal' ), 'plural' => __( 'Worksheets', 'blkrm-portal' ), 'cta' => __( 'Download', 'blkrm-portal' ) ),
			'template'  => array( 'label' => __( 'Template', 'blkrm-portal' ), 'plural' => __( 'Templates', 'blkrm-portal' ), 'cta' => __( 'Get template', 'blkrm-portal' ) ),
			'guide'     => array( 'label' => __( 'Guide', 'blkrm-portal' ), 'plural' => __( 'Guides', 'blkrm-portal' ), 'cta' => __( 'Open', 'blkrm-portal' ) ),
		);
	}

	/**
	 * Formats.
	 *
	 * @return array<string, string>
	 */
	public static function formats() {
		return array(
			'file'  => __( 'Uploaded file', 'blkrm-portal' ),
			'video' => __( 'Video (upload or YouTube / Vimeo link)', 'blkrm-portal' ),
			'link'  => __( 'External link', 'blkrm-portal' ),
		);
	}

	/**
	 * Whether a resource counts as new (pure rule).
	 *
	 * @param string|null $published_at GMT datetime.
	 * @param int         $now          Unix time.
	 * @return bool
	 */
	public static function is_new( $published_at, $now ) {
		return $published_at && strtotime( $published_at . ' UTC' ) >= $now - self::NEW_DAYS * 86400;
	}

	/**
	 * Embed URL for YouTube / Vimeo links (pure); '' if not embeddable.
	 *
	 * @param string $url Link.
	 * @return string
	 */
	public static function embed_url( $url ) {
		$url = trim( (string) $url );
		if ( preg_match( '~^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{6,20})~', $url, $m ) ) {
			return 'https://www.youtube-nocookie.com/embed/' . $m[1];
		}
		if ( preg_match( '~^https?://(?:www\.)?(?:player\.)?vimeo\.com/(?:video/)?(\d{5,12})~', $url, $m ) ) {
			return 'https://player.vimeo.com/video/' . $m[1];
		}
		return '';
	}

	/**
	 * One resource.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = Schema::table( 'resources' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore
	}

	/**
	 * Whether a user may open a resource.
	 *
	 * @param int    $user_id User ID.
	 * @param object $r       Resource.
	 * @return bool
	 */
	public static function can_view( $user_id, $r ) {
		if ( ! $r || ! Access::can_access_portal( $user_id ) ) {
			return false;
		}
		if ( Access::is_staff( $user_id ) ) {
			return true;
		}
		if ( ! (int) $r->published ) {
			return false;
		}
		return 0 === (int) $r->org_id || Access::org_id( $user_id ) === (int) $r->org_id;
	}

	/**
	 * Resources a viewer sees: a client's (published, theirs + everyone's),
	 * or all for staff, with client name, attached file and open counts.
	 *
	 * @param int|null $org_id Client org, or null for staff.
	 * @return object[] Newest first.
	 */
	public static function list_for( $org_id ) {
		global $wpdb;
		$t   = Schema::table( 'resources' );
		$o   = Schema::table( 'orgs' );
		$sql = "SELECT r.*, o.name AS org_name FROM {$t} r LEFT JOIN {$o} o ON o.id = r.org_id";
		if ( null !== $org_id ) {
			$sql .= $wpdb->prepare( ' WHERE r.published = 1 AND (r.org_id = 0 OR r.org_id = %d)', $org_id );
		}
		$rows = (array) $wpdb->get_results( $sql . ' ORDER BY COALESCE(r.published_at, r.created_at) DESC, r.id DESC' ); // phpcs:ignore
		$ids  = array_map( static function ( $r ) { return (int) $r->id; }, $rows );
		$files = self::files( $ids );
		$opens = null === $org_id ? self::open_counts( $ids ) : array();
		foreach ( $rows as $r ) {
			$r->file  = $files[ (int) $r->id ] ?? null;
			$r->opens = $opens[ (int) $r->id ] ?? 0;
		}
		return $rows;
	}

	/**
	 * Latest attached file per resource.
	 *
	 * @param int[] $ids Resource IDs.
	 * @return array<int, object>
	 */
	public static function files( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$f    = Schema::table( 'files' );
		$v    = Schema::table( 'file_versions' );
		$rows = $wpdb->get_results( "SELECT f.id, f.resource_id, f.name, v.size, v.mime FROM {$f} f LEFT JOIN {$v} v ON v.id = f.current_version_id WHERE f.deleted_at IS NULL AND f.resource_id IN (" . implode( ',', $ids ) . ') ORDER BY f.id ASC' ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->resource_id ] = $row; // Latest wins.
		}
		return $out;
	}

	/**
	 * How often each resource was opened (by clients).
	 *
	 * @param int[] $ids Resource IDs.
	 * @return array<int, int>
	 */
	public static function open_counts( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$t   = Schema::table( 'audit_log' );
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT object_id, COUNT(*) AS n FROM {$t} WHERE action = 'resource_opened' AND object_id IN (" . implode( ',', $ids ) . ') GROUP BY object_id' ) as $row ) { // phpcs:ignore
			$out[ (int) $row->object_id ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * Clean input.
	 *
	 * @param array $data kind, title, description, format, url, meta, org_id, published.
	 * @return array|\WP_Error
	 */
	public static function clean( array $data ) {
		$title = trim( sanitize_text_field( (string) ( $data['title'] ?? '' ) ) );
		if ( '' === $title ) {
			return new \WP_Error( 'blkrm_resource_title', __( 'Give the resource a title.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$kind   = (string) ( $data['kind'] ?? '' );
		$format = (string) ( $data['format'] ?? '' );
		$url    = trim( (string) ( $data['url'] ?? '' ) );
		if ( '' !== $url ) {
			$url = esc_url_raw( $url, array( 'https', 'http' ) );
			if ( '' === $url ) {
				return new \WP_Error( 'blkrm_resource_url', __( 'Use a full web address starting with https://.', 'blkrm-portal' ), array( 'status' => 400 ) );
			}
		}
		if ( 'link' === $format && '' === $url ) {
			return new \WP_Error( 'blkrm_resource_url', __( 'Add the link.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$org_id = absint( $data['org_id'] ?? 0 );
		if ( $org_id && ! Orgs::get( $org_id ) ) {
			return new \WP_Error( 'blkrm_resource_org', __( 'Choose a client.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		return array(
			'title'       => function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 255 ) : substr( $title, 0, 255 ),
			'kind'        => array_key_exists( $kind, self::kinds() ) ? $kind : 'guide',
			'format'      => array_key_exists( $format, self::formats() ) ? $format : 'file',
			'url'         => substr( $url, 0, 2048 ),
			'description' => sanitize_textarea_field( (string) ( $data['description'] ?? '' ) ),
			'meta'        => substr( sanitize_text_field( (string) ( $data['meta'] ?? '' ) ), 0, 120 ),
			'org_id'      => $org_id,
			'published'   => ! empty( $data['published'] ) && 'false' !== $data['published'] ? 1 : 0,
		);
	}

	/**
	 * Create or update.
	 *
	 * @param array    $data    Input.
	 * @param int      $user_id Staff.
	 * @param int|null $id      Existing ID.
	 * @return int|\WP_Error
	 */
	public static function save( array $data, $user_id, $id = null ) {
		global $wpdb;
		$fields = self::clean( $data );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$now                  = gmdate( 'Y-m-d H:i:s' );
		$fields['updated_at'] = $now;
		$t                    = Schema::table( 'resources' );
		if ( $id ) {
			$before = self::get( (int) $id );
			if ( $fields['published'] && $before && ! (int) $before->published && ! $before->published_at ) {
				$fields['published_at'] = $now;
			}
			$wpdb->update( $t, $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// Files of a resource follow its audience.
			$wpdb->update( Schema::table( 'files' ), array( 'org_id' => $fields['org_id'] ), array( 'resource_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return (int) $id;
		}
		$fields['created_by']   = (int) $user_id;
		$fields['created_at']   = $now;
		$fields['published_at'] = $fields['published'] ? $now : null;
		$ok                     = $wpdb->insert( $t, $fields ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $ok ? (int) $wpdb->insert_id : new \WP_Error( 'blkrm_db', __( 'Could not save the resource.', 'blkrm-portal' ) );
	}

	/**
	 * Delete a resource and its files.
	 *
	 * @param int $id ID.
	 */
	public static function delete( $id ) {
		global $wpdb;
		foreach ( Files::list_for( array( 'resource_id' => (int) $id ) ) as $f ) {
			Files::soft_delete( (int) $f->id );
		}
		$wpdb->delete( Schema::table( 'resources' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
