<?php
/**
 * Project messages: one conversation per project between the client's team
 * and BLKRM. Messages can @mention people on the project and carry
 * attachments (ordinary project files, filed under "Messages", that point
 * back at their message). Deleting keeps the row with deleted_at set.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Message repository.
 */
final class Messages {

	const MAX_BODY     = 5000;
	const MAX_FILES    = 10;
	const FOLDER       = 'Messages';
	const META_READ    = 'blkrm_msg_read_';
	const PAGE         = 50;

	/**
	 * One message.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = Schema::table( 'messages' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore
	}

	/**
	 * A page of a project's messages, oldest first, with author names.
	 *
	 * @param int $project_id Project.
	 * @param int $before_id  Only messages older than this (0: newest page).
	 * @param int $limit      Page size.
	 * @return object[]
	 */
	public static function page( $project_id, $before_id = 0, $limit = self::PAGE ) {
		global $wpdb;
		$t     = Schema::table( 'messages' );
		$older = $before_id ? $wpdb->prepare( ' AND m.id < %d', $before_id ) : '';
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT m.*, u.display_name AS author_name FROM {$t} m LEFT JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.project_id = %d{$older} ORDER BY m.id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$project_id,
				max( 1, min( 200, (int) $limit ) )
			)
		);
		return array_reverse( $rows );
	}

	/**
	 * Attachments for a set of messages.
	 *
	 * @param int[] $ids Message IDs.
	 * @return array<int, object[]> message_id => files.
	 */
	public static function attachments( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$f   = Schema::table( 'files' );
		$v   = Schema::table( 'file_versions' );
		$out = array();
		$rows = $wpdb->get_results( "SELECT f.id, f.name, f.message_id, f.project_id, v.size, v.mime FROM {$f} f LEFT JOIN {$v} v ON v.id = f.current_version_id WHERE f.message_id IN (" . implode( ',', $ids ) . ') AND f.deleted_at IS NULL ORDER BY f.id ASC' ); // phpcs:ignore
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r->message_id ][] = $r;
		}
		return $out;
	}

	/**
	 * Clean a message body: plain text, trimmed, capped.
	 *
	 * @param string $body Body.
	 * @return string
	 */
	public static function clean_body( $body ) {
		$body = trim( sanitize_textarea_field( (string) $body ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $body, 0, self::MAX_BODY ) : substr( $body, 0, self::MAX_BODY );
	}

	/**
	 * People who can be @mentioned on a project: the client's team and BLKRM.
	 *
	 * @param object $project Project.
	 * @return array<int, string> user_id => display name.
	 */
	public static function people( $project ) {
		$out = array();
		foreach ( Orgs::members( (int) $project->org_id ) as $m ) {
			$out[ (int) $m->user_id ] = (string) $m->display_name;
		}
		foreach ( Projects::staff_users() as $u ) {
			$out[ (int) $u->ID ] = (string) $u->display_name;
		}
		return $out;
	}

	/**
	 * Keep only mentions of real project people whose name appears in the
	 * text as "@Name".
	 *
	 * @param string             $body   Message text.
	 * @param int[]              $ids    Requested user IDs.
	 * @param array<int, string> $people From people().
	 * @return int[]
	 */
	public static function clean_mentions( $body, array $ids, array $people ) {
		$out = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( isset( $people[ $id ] ) && '' !== $people[ $id ] && false !== mb_stripos( $body, '@' . $people[ $id ] ) ) {
				$out[] = $id;
			}
		}
		return array_slice( $out, 0, 20 );
	}

	/**
	 * Post a message.
	 *
	 * @param object $project  Project.
	 * @param int    $user_id  Author.
	 * @param string $body     Text.
	 * @param int[]  $mentions Mentioned user IDs.
	 * @param int[]  $file_ids Attachments the author just uploaded to this project.
	 * @return array{id: int, mentions: int[], files: int[]}|\WP_Error
	 */
	public static function post( $project, $user_id, $body, array $mentions = array(), array $file_ids = array() ) {
		global $wpdb;
		$body  = self::clean_body( $body );
		$files = self::claimable( $project, $user_id, $file_ids );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		if ( '' === $body && ! $files ) {
			return new \WP_Error( 'blkrm_message_empty', __( 'Write a message or attach a file.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$mentions = self::clean_mentions( $body, $mentions, self::people( $project ) );
		$ok       = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'messages' ),
			array(
				'project_id' => (int) $project->id,
				'user_id'    => (int) $user_id,
				'body'       => $body,
				'mentions'   => implode( ',', $mentions ),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		if ( ! $ok ) {
			return new \WP_Error( 'blkrm_db', __( 'Could not send the message.', 'blkrm-portal' ) );
		}
		$id = (int) $wpdb->insert_id;
		if ( $files ) {
			$f = Schema::table( 'files' );
			$wpdb->query( $wpdb->prepare( "UPDATE {$f} SET message_id = %d WHERE id IN (" . implode( ',', $files ) . ') AND message_id = 0', $id ) ); // phpcs:ignore
		}
		self::mark_read( $user_id, (int) $project->id, $id );
		return array(
			'id'       => $id,
			'mentions' => $mentions,
			'files'    => $files,
		);
	}

	/**
	 * Attachment IDs the author may attach: files in this project that they
	 * uploaded in the last day and that no message has claimed yet.
	 *
	 * @param object $project  Project.
	 * @param int    $user_id  Author.
	 * @param int[]  $file_ids Requested IDs.
	 * @return int[]|\WP_Error
	 */
	private static function claimable( $project, $user_id, array $file_ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $file_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		if ( count( $ids ) > self::MAX_FILES ) {
			/* translators: %d: max attachments */
			return new \WP_Error( 'blkrm_message_files', sprintf( __( 'Attach up to %d files per message.', 'blkrm-portal' ), self::MAX_FILES ), array( 'status' => 400 ) );
		}
		$f     = Schema::table( 'files' );
		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$ok    = array_map(
			'intval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$f} WHERE id IN (" . implode( ',', $ids ) . ') AND project_id = %d AND created_by = %d AND message_id = 0 AND deleted_at IS NULL AND created_at >= %s', (int) $project->id, (int) $user_id, $since ) ) // phpcs:ignore
		);
		if ( count( $ok ) !== count( $ids ) ) {
			return new \WP_Error( 'blkrm_message_files', __( 'One of the attachments can’t be added. Upload it again.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		sort( $ok );
		return $ok;
	}

	/**
	 * Soft-delete a message. Its attachments stay in the project's files.
	 *
	 * @param object $message Message.
	 */
	public static function delete( $message ) {
		global $wpdb;
		$wpdb->update( Schema::table( 'messages' ), array( 'deleted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $message->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether a user may delete a message: its author, or staff.
	 *
	 * @param object $message  Message.
	 * @param int    $user_id  User.
	 * @param bool   $is_staff Staff.
	 * @return bool
	 */
	public static function can_delete( $message, $user_id, $is_staff ) {
		return ! $message->deleted_at && ( $is_staff || (int) $message->user_id === (int) $user_id );
	}

	/**
	 * Remember the newest message a user has seen in a project.
	 *
	 * @param int $user_id    User.
	 * @param int $project_id Project.
	 * @param int $message_id Newest seen.
	 */
	public static function mark_read( $user_id, $project_id, $message_id ) {
		if ( (int) $message_id > self::last_read( $user_id, $project_id ) ) {
			update_user_meta( (int) $user_id, self::META_READ . (int) $project_id, (int) $message_id );
		}
	}

	/**
	 * Newest message a user has seen in a project.
	 *
	 * @param int $user_id    User.
	 * @param int $project_id Project.
	 * @return int
	 */
	public static function last_read( $user_id, $project_id ) {
		return (int) get_user_meta( (int) $user_id, self::META_READ . (int) $project_id, true );
	}

	/**
	 * Unread messages from other people in a project.
	 *
	 * @param int $user_id    User.
	 * @param int $project_id Project.
	 * @return int
	 */
	public static function unread( $user_id, $project_id ) {
		global $wpdb;
		$t = Schema::table( 'messages' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE project_id = %d AND id > %d AND user_id <> %d AND deleted_at IS NULL", $project_id, self::last_read( $user_id, $project_id ), $user_id ) ); // phpcs:ignore
	}

	/**
	 * A message as JSON for the viewer.
	 *
	 * @param object   $m        Row (with author_name).
	 * @param object[] $files    Its attachments.
	 * @param int      $user_id  Viewer.
	 * @param bool     $is_staff Viewer is staff.
	 * @return array
	 */
	public static function out( $m, array $files, $user_id, $is_staff ) {
		$deleted = null !== $m->deleted_at;
		$att     = array();
		if ( ! $deleted ) {
			foreach ( $files as $f ) {
				$att[] = array(
					'id'      => (int) $f->id,
					'name'    => (string) $f->name,
					'size'    => size_format( (int) $f->size, 1 ),
					'preview' => Files::preview_kind( (string) $f->mime, (string) $f->name ),
				);
			}
		}
		return array(
			'id'         => (int) $m->id,
			'author'     => $deleted ? '' : (string) $m->author_name,
			'author_id'  => (int) $m->user_id,
			'mine'       => (int) $m->user_id === (int) $user_id,
			'staff'      => ! $deleted && Access::is_staff( (int) $m->user_id ),
			'body'       => $deleted ? '' : (string) $m->body,
			'mentions'   => $deleted || '' === $m->mentions ? array() : array_map( 'intval', explode( ',', $m->mentions ) ),
			'deleted'    => $deleted,
			'files'      => $att,
			'created_at' => mysql2date( 'c', $m->created_at . ' +0000' ),
			'when'       => mysql2date( 'M j, g:i a', get_date_from_gmt( $m->created_at ) ),
			'can_delete' => self::can_delete( $m, $user_id, $is_staff ),
		);
	}
}
