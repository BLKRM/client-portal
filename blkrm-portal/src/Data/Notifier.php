<?php
/**
 * Turns audited portal events into notifications for the right people, and
 * emails unread notifications as a short digest every few minutes.
 *
 * Who hears about what:
 *  - approval / proof requested     → the client's team
 *  - approval / proof decided       → the project lead (or all of BLKRM) and whoever asked
 *  - comment / reply                → the other side (clients hear about BLKRM's
 *                                     comments once a proof has been sent) and
 *                                     everyone already in the thread
 *  - message posted                 → everyone on the project; @mentions get "mentions"
 *  - to-do added                    → its assignee
 *  - request submitted / updated    → BLKRM; request answered → the client who sent it
 *  - client uploaded a file         → the project lead (or all of BLKRM)
 * The person who did the thing is never notified about it.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Data;

use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Install\Schema;
use BLKRM\Portal\Portal\Mailer;

defined( 'ABSPATH' ) || exit;

/**
 * Event → notification mapping and email digest.
 */
final class Notifier {

	/** Cron hook for the digest. */
	const CRON = 'blkrm_portal_notify_digest';

	/** Custom cron schedule name. */
	const SCHEDULE = 'blkrm_five_minutes';

	/** Wait this long before emailing, so things read in the portal aren't emailed. */
	const EMAIL_DELAY = 180;

	/** Don't email notifications older than this (e.g. cron was off for days). */
	const EMAIL_MAX_AGE = 2 * DAY_IN_SECONDS;

	/**
	 * Hook up.
	 */
	public static function register() {
		add_action( 'blkrm_portal_event', array( self::class, 'handle' ), 10, 2 );
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::CRON, array( self::class, 'send_digest' ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 300, self::SCHEDULE, self::CRON );
		}
	}

	/**
	 * Add a five-minute schedule.
	 *
	 * @param array $s Schedules.
	 * @return array
	 */
	public static function schedules( $s ) {
		$s[ self::SCHEDULE ] = array(
			'interval' => 300,
			'display'  => __( 'Every five minutes', 'blkrm-portal' ),
		);
		return $s;
	}

	/**
	 * Handle one audited event. Never lets a notification failure break the
	 * action that caused it.
	 *
	 * @param string $action  Action.
	 * @param array  $context Audit context.
	 */
	public static function handle( $action, array $context ) {
		try {
			self::route( (string) $action, $context );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'BLKRM notify: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
	}

	/**
	 * Work out who to notify.
	 *
	 * @param string $action  Action.
	 * @param array  $context Audit context.
	 */
	private static function route( $action, array $context ) {
		$actor   = (int) ( $context['user_id'] ?? get_current_user_id() );
		$pid     = (int) ( $context['project_id'] ?? 0 );
		$obj     = (int) ( $context['object_id'] ?? 0 );
		$details = (array) ( $context['details'] ?? array() );
		$name    = (string) ( $details['name'] ?? '' );
		$project = $pid ? Projects::get( $pid ) : null;
		$base    = array(
			'actor_id'   => $actor,
			'project_id' => $pid,
			'action'     => $action,
		);

		switch ( $action ) {
			case 'approval_requested':
				$row = Approvals::get( $obj );
				if ( ! $project || ! $row ) {
					return;
				}
				/* translators: %s: approval name */
				self::send( self::client_team( $project ), $actor, $project, $base + array( 'category' => 'approvals', 'text' => sprintf( __( 'asked for your approval: %s', 'blkrm-portal' ), Approvals::label( $row ) ), 'url' => Approvals::path( $row ) ) );
				return;

			case 'proof_requested':
				if ( ! $project ) {
					return;
				}
				/* translators: 1: file name, 2: round number */
				self::send( self::client_team( $project ), $actor, $project, $base + array( 'category' => 'approvals', 'text' => sprintf( __( 'sent %1$s (round %2$d) for your review', 'blkrm-portal' ), $name, (int) ( $details['round'] ?? 1 ) ), 'url' => 'review/' . (int) ( Approvals::get( $obj )->file_id ?? 0 ) ) );
				return;

			case 'approval_approved':
			case 'approval_changes_requested':
			case 'proof_approved':
			case 'proof_changes_requested':
				$row = Approvals::get( $obj );
				if ( ! $project || ! $row ) {
					return;
				}
				$to       = array_merge( self::staff_for( $project ), array( (int) $row->requested_by ) );
				$approved = false !== strpos( $action, '_approved' );
				$text     = $approved
					/* translators: %s: approval name */
					? sprintf( __( 'approved %s', 'blkrm-portal' ), Approvals::label( $row ) )
					/* translators: %s: approval name */
					: sprintf( __( 'requested changes on %s', 'blkrm-portal' ), Approvals::label( $row ) );
				if ( ! empty( $details['on_behalf'] ) ) {
					// Staff recorded the client's answer; let the client team see it too.
					$to = array_merge( $to, self::client_team( $project ) );
				}
				self::send( $to, $actor, $project, $base + array( 'category' => 'approvals', 'text' => $text, 'url' => Approvals::path( $row ) ) );
				return;

			case 'comment_added':
			case 'comment_replied':
				self::comment( $obj, $actor, $project, $base, $name );
				return;

			case 'message_posted':
				self::message( $obj, $actor, $project, $base );
				return;

			case 'todo_added':
				$todo = Todos::get( $obj );
				if ( ! $project || ! $todo || ! (int) $todo->assignee_id ) {
					return;
				}
				$assignee = (int) $todo->assignee_id;
				if ( ! Access::is_staff( $assignee ) && ! Todos::client_visible( $todo ) ) {
					return;
				}
				/* translators: %s: to-do title */
				self::send( array( $assignee ), $actor, $project, $base + array( 'category' => 'todos', 'text' => sprintf( __( 'assigned you “%s”', 'blkrm-portal' ), $name ), 'url' => 'project/' . $pid . '#todos' ) );
				return;

			case 'request_submitted':
			case 'request_resubmitted':
				$text = 'request_submitted' === $action
					/* translators: %s: request title */
					? sprintf( __( 'sent a project request: %s', 'blkrm-portal' ), $name )
					/* translators: %s: request title */
					: sprintf( __( 'updated their request: %s', 'blkrm-portal' ), $name );
				// Requests send their own email, so these are in-portal only.
				self::send( self::all_staff(), $actor, null, $base + array( 'category' => 'requests', 'text' => $text, 'url' => 'requests?open=' . $obj, 'emailed' => true ) );
				return;

			case 'request_changes':
			case 'request_accepted':
			case 'request_declined':
				$r = Requests::get( $obj );
				if ( ! $r ) {
					return;
				}
				$texts = array(
					/* translators: %s: request title */
					'request_changes'  => __( 'has a question about your request: %s', 'blkrm-portal' ),
					/* translators: %s: request title */
					'request_accepted' => __( 'turned your request into a project: %s', 'blkrm-portal' ),
					/* translators: %s: request title */
					'request_declined' => __( 'replied to your request: %s', 'blkrm-portal' ),
				);
				$url = 'request_accepted' === $action && $r->project_id ? 'project/' . (int) $r->project_id : 'requests?open=' . $obj;
				self::send( array( (int) $r->user_id ), $actor, null, $base + array( 'category' => 'requests', 'text' => sprintf( $texts[ $action ], $name ), 'url' => $url, 'emailed' => true ) );
				return;

			case 'file_uploaded':
				if ( ! $project || Access::is_staff( $actor ) ) {
					return;
				}
				$file = Files::get( $obj );
				if ( ! $file || Messages::FOLDER === (string) $file->folder ) {
					return; // Message attachments are announced by the message itself.
				}
				/* translators: %s: file name */
				self::send( self::staff_for( $project ), $actor, $project, $base + array( 'category' => 'files', 'text' => sprintf( __( 'uploaded %s', 'blkrm-portal' ), $name ), 'url' => 'project/' . $pid . '#files' ) );
				return;
		}
	}

	/**
	 * Comment or reply on a file.
	 *
	 * @param int         $comment_id Comment.
	 * @param int         $actor      Author.
	 * @param object|null $project    Project.
	 * @param array       $base       Shared fields.
	 * @param string      $file_name  File name.
	 */
	private static function comment( $comment_id, $actor, $project, array $base, $file_name ) {
		global $wpdb;
		$c = Comments::get( $comment_id );
		if ( ! $c || ! $project ) {
			return;
		}
		$root = (int) $c->parent_id ? (int) $c->parent_id : (int) $c->id;
		$t    = Schema::table( 'comments' );
		$in   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$t} WHERE (id = %d OR parent_id = %d) AND deleted_at IS NULL", $root, $root ) ) ); // phpcs:ignore
		if ( Access::is_staff( $actor ) ) {
			$to = Approvals::rounds( (int) $c->file_id ) ? self::client_team( $project ) : array();
		} else {
			$to = self::staff_for( $project );
		}
		$text = (int) $c->parent_id
			/* translators: 1: file name, 2: comment excerpt */
			? sprintf( __( 'replied on %1$s: “%2$s”', 'blkrm-portal' ), $file_name, Notifications::cut( (string) $c->body, 80 ) )
			/* translators: 1: file name, 2: comment excerpt */
			: sprintf( __( 'commented on %1$s: “%2$s”', 'blkrm-portal' ), $file_name, Notifications::cut( (string) $c->body, 80 ) );
		self::send( array_merge( $to, $in ), $actor, $project, $base + array( 'category' => 'comments', 'text' => $text, 'url' => 'review/' . (int) $c->file_id ) );
	}

	/**
	 * New message: mentions first, then everyone else on the project.
	 *
	 * @param int         $message_id Message.
	 * @param int         $actor      Author.
	 * @param object|null $project    Project.
	 * @param array       $base       Shared fields.
	 */
	private static function message( $message_id, $actor, $project, array $base ) {
		$m = Messages::get( $message_id );
		if ( ! $m || ! $project ) {
			return;
		}
		$body     = (string) $m->body;
		$files    = Messages::attachments( array( (int) $m->id ) );
		$count    = count( $files[ (int) $m->id ] ?? array() );
		$excerpt  = '' !== $body ? '“' . Notifications::cut( $body, 90 ) . '”' : sprintf( /* translators: %d: number of files */ _n( 'sent %d file', 'sent %d files', $count, 'blkrm-portal' ), $count );
		$url      = 'project/' . (int) $project->id . '#messages';
		$mentions = '' === (string) $m->mentions ? array() : array_map( 'intval', explode( ',', $m->mentions ) );
		$mentions = self::send( $mentions, $actor, $project, $base + array( 'category' => 'mentions', 'text' => sprintf( /* translators: %s: excerpt */ __( 'mentioned you: %s', 'blkrm-portal' ), $excerpt ), 'url' => $url ) );
		$everyone = array_diff( array_merge( self::client_team( $project ), self::staff_for( $project ) ), $mentions );
		self::send( $everyone, $actor, $project, $base + array( 'category' => 'messages', 'text' => '' !== $body ? sprintf( /* translators: %s: excerpt */ __( 'wrote: %s', 'blkrm-portal' ), $excerpt ) : $excerpt, 'url' => $url ) );
	}

	/**
	 * Write notifications for people who may see the project, minus the actor.
	 *
	 * @param int[]       $to      Candidates.
	 * @param int         $actor   Actor.
	 * @param object|null $project Project (null: no project check).
	 * @param array       $data    Row data.
	 * @return int[] Who was notified.
	 */
	private static function send( array $to, $actor, $project, array $data ) {
		$ids = array();
		foreach ( array_unique( array_map( 'intval', $to ) ) as $uid ) {
			if ( ! $uid || $uid === (int) $actor || ! get_userdata( $uid ) ) {
				continue;
			}
			if ( $project && ! Access::can_view_project( $uid, (int) $project->id ) ) {
				continue;
			}
			$ids[] = $uid;
		}
		if ( $ids ) {
			Notifications::add( $ids, $data );
		}
		return $ids;
	}

	/**
	 * The client's team on a project.
	 *
	 * @param object $project Project.
	 * @return int[]
	 */
	public static function client_team( $project ) {
		return array_map(
			static function ( $m ) {
				return (int) $m->user_id;
			},
			Orgs::members( (int) $project->org_id )
		);
	}

	/**
	 * BLKRM people to tell about a project: its lead, or everyone if it has none.
	 *
	 * @param object $project Project.
	 * @return int[]
	 */
	public static function staff_for( $project ) {
		$lead = (int) $project->lead_user_id;
		return $lead ? array( $lead ) : self::all_staff();
	}

	/**
	 * Every BLKRM staff member.
	 *
	 * @return int[]
	 */
	public static function all_staff() {
		return array_map(
			static function ( $u ) {
				return (int) $u->ID;
			},
			Projects::staff_users()
		);
	}

	/**
	 * Email each person their unread notifications in one message, honouring
	 * their email choices. Runs on cron.
	 *
	 * @return int Emails sent.
	 */
	public static function send_digest() {
		$rows = Notifications::due_for_email( self::EMAIL_DELAY );
		if ( ! $rows ) {
			Notifications::prune();
			return 0;
		}
		$by_user = array();
		foreach ( $rows as $r ) {
			$by_user[ (int) $r->user_id ][] = $r;
		}
		$sent   = 0;
		$cutoff = time() - self::EMAIL_MAX_AGE;
		foreach ( $by_user as $uid => $list ) {
			$user  = get_userdata( $uid );
			$prefs = Notifications::prefs( $uid );
			$mail  = array();
			foreach ( $list as $r ) {
				if ( $user && ! empty( $prefs[ $r->category ] ) && strtotime( $r->created_at . ' UTC' ) >= $cutoff ) {
					$mail[] = $r;
				}
			}
			// Mark everything handled first so a mail failure can't cause repeats.
			Notifications::mark_emailed( wp_list_pluck( $list, 'id' ) );
			if ( $mail && self::email( $user, $mail ) ) {
				++$sent;
			}
		}
		return $sent;
	}

	/**
	 * One digest email.
	 *
	 * @param \WP_User $user Recipient.
	 * @param object[] $rows Notifications.
	 * @return bool
	 */
	private static function email( $user, array $rows ) {
		$n     = count( $rows );
		$first = $rows[0];
		$lines = array();
		foreach ( array_slice( $rows, 0, 12 ) as $r ) {
			$line = trim( $r->actor_name . ' ' . $r->text );
			if ( ! empty( $r->project_name ) ) {
				$line .= ' · ' . $r->project_name;
			}
			$lines[] = $line;
		}
		if ( $n > 12 ) {
			/* translators: %d: number of further updates */
			$lines[] = sprintf( __( '…and %d more.', 'blkrm-portal' ), $n - 12 );
		}
		$subject = 1 === $n
			? Notifications::cut( trim( $first->actor_name . ' ' . $first->text ), 120 )
			/* translators: %d: number of updates */
			: sprintf( __( 'You have %d new updates in the BLKRM portal', 'blkrm-portal' ), $n );
		return Mailer::send(
			$user->user_email,
			$subject,
			array(
				'heading' => 1 === $n ? __( 'There’s an update in your portal', 'blkrm-portal' ) : __( 'Here’s what’s new in your portal', 'blkrm-portal' ),
				'lines'   => $lines,
				'button'  => 1 === $n ? __( 'Open in the portal', 'blkrm-portal' ) : __( 'Open the portal', 'blkrm-portal' ),
				'url'     => 1 === $n && '' !== (string) $first->url ? Notifications::link( (string) $first->url ) : \BLKRM\Portal\Portal\Router::url(),
				'after'   => array(
					/* translators: %s: settings URL */
					sprintf( __( 'Choose which emails you get: %s', 'blkrm-portal' ), \BLKRM\Portal\Portal\Router::url( 'settings' ) ),
				),
			)
		);
	}
}
