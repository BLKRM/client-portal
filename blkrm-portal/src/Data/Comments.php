<?php
/**
 * Feedback comments on a file version. A comment can be pinned to a spot
 * (x/y as a percentage of the image or PDF page, plus the page number for
 * PDFs) or left general. Replies are one level deep. Threads can be
 * resolved and reopened; nothing is ever hard-deleted.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Comment repository.
 */
final class Comments {

	const MAX_BODY = 2000;

	/**
	 * One comment.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = Schema::table( 'comments' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore
	}

	/**
	 * Every comment on a version, oldest first, with author names.
	 *
	 * @param int $file_id    File.
	 * @param int $version_id Version.
	 * @return object[]
	 */
	public static function rows( $file_id, $version_id ) {
		global $wpdb;
		$t = Schema::table( 'comments' );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT c.*, u.display_name AS author_name, r.display_name AS resolver_name FROM {$t} c LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id LEFT JOIN {$wpdb->users} r ON r.ID = c.resolved_by WHERE c.file_id = %d AND c.version_id = %d ORDER BY c.id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$file_id,
				$version_id
			)
		);
	}

	/**
	 * Group rows into threads and number the pins (1, 2, 3… in the order
	 * they were placed). Deleted comments drop out, except a deleted thread
	 * start that still has replies, which stays as a placeholder.
	 *
	 * @param object[] $rows From rows().
	 * @return array<int, array{comment: object, replies: object[], pin: int}>
	 */
	public static function threads( array $rows ) {
		$threads = array();
		$replies = array();
		foreach ( $rows as $r ) {
			if ( (int) $r->parent_id ) {
				if ( ! $r->deleted_at ) {
					$replies[ (int) $r->parent_id ][] = $r;
				}
			} else {
				$threads[ (int) $r->id ] = $r;
			}
		}
		$out = array();
		$pin = 0;
		foreach ( $threads as $id => $c ) {
			$kids = $replies[ $id ] ?? array();
			if ( $c->deleted_at && ! $kids ) {
				continue;
			}
			$n     = null !== $c->x && ! $c->deleted_at ? ++$pin : 0;
			$out[] = array(
				'comment' => $c,
				'replies' => $kids,
				'pin'     => $n,
			);
		}
		return $out;
	}

	/**
	 * Open (unresolved, not deleted) thread count on a version.
	 *
	 * @param int $file_id    File.
	 * @param int $version_id Version.
	 * @return int
	 */
	public static function open_count( $file_id, $version_id ) {
		global $wpdb;
		$t = Schema::table( 'comments' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE file_id = %d AND version_id = %d AND parent_id = 0 AND resolved_at IS NULL AND deleted_at IS NULL", $file_id, $version_id ) ); // phpcs:ignore
	}

	/**
	 * Per-file totals for the Feedback tab: open threads on the current
	 * version, and whether a file has any comments at all.
	 *
	 * @param int $project_id Project.
	 * @return array<int, array{open: int, total: int}>
	 */
	public static function file_counts( $project_id ) {
		global $wpdb;
		$t    = Schema::table( 'comments' );
		$f    = Schema::table( 'files' );
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT c.file_id, SUM(c.version_id = f.current_version_id AND c.resolved_at IS NULL) AS open_n, COUNT(*) AS total FROM {$t} c JOIN {$f} f ON f.id = c.file_id WHERE c.project_id = %d AND c.parent_id = 0 AND c.deleted_at IS NULL GROUP BY c.file_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$project_id
			)
		);
		$out = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->file_id ] = array(
				'open'  => (int) $r->open_n,
				'total' => (int) $r->total,
			);
		}
		return $out;
	}

	/**
	 * Open thread counts per version of one file.
	 *
	 * @param int $file_id File.
	 * @return array<int, int> version_id => open threads.
	 */
	public static function version_counts( $file_id ) {
		global $wpdb;
		$t   = Schema::table( 'comments' );
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT version_id, COUNT(*) AS n FROM {$t} WHERE file_id = %d AND parent_id = 0 AND resolved_at IS NULL AND deleted_at IS NULL GROUP BY version_id", $file_id ) ) as $r ) { // phpcs:ignore
			$out[ (int) $r->version_id ] = (int) $r->n;
		}
		return $out;
	}

	/**
	 * Normalise a pin position. Both coordinates or neither; each is a
	 * percentage clamped to 0–100 with three decimals.
	 *
	 * @param mixed $x X.
	 * @param mixed $y Y.
	 * @return array{0: float|null, 1: float|null}
	 */
	public static function clean_point( $x, $y ) {
		if ( null === $x || null === $y || '' === $x || '' === $y || ! is_numeric( $x ) || ! is_numeric( $y ) ) {
			return array( null, null );
		}
		$clamp = static function ( $n ) {
			return round( max( 0.0, min( 100.0, (float) $n ) ), 3 );
		};
		return array( $clamp( $x ), $clamp( $y ) );
	}

	/**
	 * Clean a comment body: plain text, trimmed, capped.
	 *
	 * @param string $body Body.
	 * @return string
	 */
	public static function clean_body( $body ) {
		$body = trim( sanitize_textarea_field( (string) $body ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $body, 0, self::MAX_BODY );
		}
		return substr( $body, 0, self::MAX_BODY );
	}

	/**
	 * Add a comment or a reply.
	 *
	 * @param object $file       File (must belong to a project).
	 * @param int    $version_id Version of that file.
	 * @param int    $user_id    Author.
	 * @param array  $args       body, page, x, y, parent_id.
	 * @return int|\WP_Error New ID.
	 */
	public static function add( $file, $version_id, $user_id, array $args ) {
		global $wpdb;
		$version = Files::version( (int) $version_id );
		if ( ! $version || (int) $version->file_id !== (int) $file->id ) {
			return new \WP_Error( 'blkrm_not_found', __( 'File version not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$body = self::clean_body( $args['body'] ?? '' );
		if ( '' === $body ) {
			return new \WP_Error( 'blkrm_comment_empty', __( 'Write a comment first.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$parent_id = (int) ( $args['parent_id'] ?? 0 );
		$page      = max( 0, min( 9999, (int) ( $args['page'] ?? 0 ) ) );
		list( $x, $y ) = self::clean_point( $args['x'] ?? null, $args['y'] ?? null );
		if ( $parent_id ) {
			$parent = self::get( $parent_id );
			if ( ! $parent || (int) $parent->file_id !== (int) $file->id || (int) $parent->version_id !== (int) $version_id || (int) $parent->parent_id || $parent->deleted_at ) {
				return new \WP_Error( 'blkrm_comment_parent', __( 'That comment is gone.', 'blkrm-portal' ), array( 'status' => 400 ) );
			}
			// Replies sit under their thread: no pin of their own.
			$x    = null;
			$y    = null;
			$page = (int) $parent->page;
		}
		$row = array(
			'project_id' => (int) $file->project_id,
			'file_id'    => (int) $file->id,
			'version_id' => (int) $version_id,
			'parent_id'  => $parent_id,
			'page'       => $page,
			'body'       => $body,
			'user_id'    => (int) $user_id,
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( null !== $x ) {
			$row['x'] = $x;
			$row['y'] = $y;
		}
		$ok = $wpdb->insert( Schema::table( 'comments' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $ok ) {
			return new \WP_Error( 'blkrm_db', __( 'Could not save the comment.', 'blkrm-portal' ) );
		}
		$id = (int) $wpdb->insert_id;
		if ( $parent_id && $parent->resolved_at ) {
			// A reply on a resolved thread opens it again.
			self::resolve( $parent, $user_id, false );
		}
		return $id;
	}

	/**
	 * Resolve or reopen a thread.
	 *
	 * @param object $comment  Thread start.
	 * @param int    $user_id  User.
	 * @param bool   $resolved Resolve (true) or reopen (false).
	 * @return true|\WP_Error
	 */
	public static function resolve( $comment, $user_id, $resolved ) {
		global $wpdb;
		if ( (int) $comment->parent_id ) {
			return new \WP_Error( 'blkrm_comment_reply', __( 'Resolve the whole thread instead.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::table( 'comments' ),
			$resolved
				? array( 'resolved_by' => (int) $user_id, 'resolved_at' => gmdate( 'Y-m-d H:i:s' ) )
				: array( 'resolved_by' => 0, 'resolved_at' => null ),
			array( 'id' => (int) $comment->id )
		);
		return true;
	}

	/**
	 * Soft-delete a comment.
	 *
	 * @param object $comment Comment.
	 */
	public static function delete( $comment ) {
		global $wpdb;
		$wpdb->update( Schema::table( 'comments' ), array( 'deleted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $comment->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether a user may resolve this thread: staff, or whoever started it.
	 *
	 * @param object $comment  Comment.
	 * @param int    $user_id  User.
	 * @param bool   $is_staff Staff.
	 * @return bool
	 */
	public static function can_resolve( $comment, $user_id, $is_staff ) {
		return $is_staff || (int) $comment->user_id === (int) $user_id;
	}

	/**
	 * Whether a user may delete this comment: staff, or its author.
	 *
	 * @param object $comment  Comment.
	 * @param int    $user_id  User.
	 * @param bool   $is_staff Staff.
	 * @return bool
	 */
	public static function can_delete( $comment, $user_id, $is_staff ) {
		return $is_staff || (int) $comment->user_id === (int) $user_id;
	}
}
