<?php
/**
 * Project messages.
 *
 *   GET    /blkrm/v1/projects/<id>/messages?before_id=   a page (newest 50, oldest first); marks read
 *   POST   /blkrm/v1/projects/<id>/messages              {body, mentions[], file_ids[]}
 *   DELETE /blkrm/v1/messages/<id>                       author or staff (soft delete)
 *
 * Attachments are uploaded first with the normal upload API into the
 * project's "Messages" folder, then passed here as file_ids.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Rest;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Auth\Preview;
use BLKRM\Portal\Data\Messages;
use BLKRM\Portal\Data\Notifications;
use BLKRM\Portal\Data\Projects;

defined( 'ABSPATH' ) || exit;

/**
 * Messages REST controller.
 */
final class MessageEndpoints extends Controller {

	/**
	 * {@inheritDoc}
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			'/projects/(?P<id>\d+)/messages',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_messages' ),
					'permission_callback' => array( $this, 'portal_user' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'post_message' ),
					'permission_callback' => array( $this, 'portal_user' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/messages/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'delete_message' ),
				'permission_callback' => array( $this, 'portal_user' ),
			)
		);
	}

	/**
	 * A page of messages.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_messages( $request ) {
		$project = $this->project( (int) $request['id'] );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		$user_id = get_current_user_id();
		$before  = (int) $request['before_id'];
		$out     = self::payload( $project, $user_id, $before );
		if ( ! $before && $out['messages'] && ! Preview::active() ) {
			Messages::mark_read( $user_id, (int) $project->id, (int) end( $out['messages'] )['id'] );
			Notifications::mark_all( $user_id, 0, 'project/' . (int) $project->id . '#messages' );
		}
		return $this->respond( $out );
	}

	/**
	 * Post a message.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function post_message( $request ) {
		$project = $this->project( (int) $request['id'] );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		$user_id = get_current_user_id();
		$result  = Messages::post(
			$project,
			$user_id,
			(string) $request['body'],
			(array) ( $request['mentions'] ?? array() ),
			(array) ( $request['file_ids'] ?? array() )
		);
		if ( is_wp_error( $result ) ) {
			return $this->respond( $result );
		}
		AuditLog::record(
			'message_posted',
			array(
				'org_id'      => (int) $project->org_id,
				'project_id'  => (int) $project->id,
				'object_type' => 'message',
				'object_id'   => $result['id'],
				'details'     => array(
					'mentions' => count( $result['mentions'] ),
					'files'    => count( $result['files'] ),
				),
			)
		);
		$out       = self::payload( $project, $user_id, 0 );
		$out['id'] = $result['id'];
		return $this->respond( $out, 201 );
	}

	/**
	 * Delete a message.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_message( $request ) {
		$user_id = get_current_user_id();
		$message = Messages::get( (int) $request['id'] );
		if ( ! $message || ! Access::can_view_project( $user_id, (int) $message->project_id ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Message not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		if ( ! Messages::can_delete( $message, $user_id, Access::is_staff( $user_id ) ) ) {
			return new \WP_Error( 'blkrm_forbidden', __( 'You can only delete your own messages.', 'blkrm-portal' ), array( 'status' => 403 ) );
		}
		Messages::delete( $message );
		$project = Projects::get( (int) $message->project_id );
		AuditLog::record(
			'message_deleted',
			array(
				'org_id'      => (int) $project->org_id,
				'project_id'  => (int) $project->id,
				'object_type' => 'message',
				'object_id'   => (int) $message->id,
			)
		);
		return $this->respond( array( 'deleted' => true ) );
	}

	/**
	 * Messages, people who can be mentioned and paging info.
	 *
	 * @param object $project Project.
	 * @param int    $user_id Viewer.
	 * @param int    $before  Before this message ID.
	 * @return array
	 */
	public static function payload( $project, $user_id, $before ) {
		$is_staff = Access::is_staff( $user_id );
		$rows     = Messages::page( (int) $project->id, $before, Messages::PAGE + 1 );
		$more     = count( $rows ) > Messages::PAGE;
		if ( $more ) {
			array_shift( $rows );
		}
		$files = Messages::attachments( wp_list_pluck( $rows, 'id' ) );
		$list  = array();
		foreach ( $rows as $m ) {
			$list[] = Messages::out( $m, $files[ (int) $m->id ] ?? array(), $user_id, $is_staff );
		}
		$people = array();
		foreach ( Messages::people( $project ) as $id => $name ) {
			if ( (int) $id !== (int) $user_id ) {
				$people[] = array(
					'id'    => (int) $id,
					'name'  => $name,
					'staff' => Access::is_staff( (int) $id ),
				);
			}
		}
		return array(
			'messages'  => $list,
			'more'      => $more,
			'people'    => $people,
			'me'        => (string) wp_get_current_user()->display_name,
			'last_read' => Messages::last_read( $user_id, (int) $project->id ),
		);
	}

	/**
	 * Load a project the user can see, or 404.
	 *
	 * @param int $id Project.
	 * @return object|\WP_Error
	 */
	private function project( $id ) {
		$project = Projects::get( $id );
		if ( ! $project || ! Access::can_view_project( get_current_user_id(), (int) $project->id ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Project not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		return $project;
	}
}
