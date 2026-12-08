<?php
/**
 * File endpoints.
 *
 *   GET    /blkrm/v1/projects/<id>/files       list files in a project
 *   GET    /blkrm/v1/orgs/<id>/library          list an org's Brand Library
 *   GET    /blkrm/v1/files/<id>                 one file with its versions
 *   GET    /blkrm/v1/files/<id>/versions        version history
 *   POST   /blkrm/v1/files/<id>/download-link   signed link (24 h default) {version_id?, inline?}
 *   POST   /blkrm/v1/files/<id>                 staff only: rename / move {name?, folder?}
 *   POST   /blkrm/v1/files/<id>/restore         staff only: make a version current {version_id}
 *   DELETE /blkrm/v1/files/<id>                 staff only (soft delete)
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Rest;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Data\Files;
use BLKRM\Portal\Files\DownloadService;
use BLKRM\Portal\Files\FileTypes;

defined( 'ABSPATH' ) || exit;

/**
 * File REST controller.
 */
final class FileEndpoints extends Controller {

	/**
	 * {@inheritDoc}
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			'/projects/(?P<id>\d+)/files',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_files' ),
				'permission_callback' => array( $this, 'portal_user' ),
			)
		);
		register_rest_route(
			self::NS,
			'/files/(?P<id>\d+)/versions',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'versions' ),
				'permission_callback' => array( $this, 'portal_user' ),
			)
		);
		register_rest_route(
			self::NS,
			'/files/(?P<id>\d+)/download-link',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'download_link' ),
				'permission_callback' => array( $this, 'portal_user' ),
			)
		);
		register_rest_route(
			self::NS,
			'/orgs/(?P<id>\d+)/library',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'library' ),
				'permission_callback' => array( $this, 'portal_user' ),
			)
		);
		register_rest_route(
			self::NS,
			'/files/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'detail' ),
					'permission_callback' => array( $this, 'portal_user' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'staff' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'staff' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/files/(?P<id>\d+)/restore',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => array( $this, 'staff' ),
			)
		);
	}

	/**
	 * Shape a file row for the client.
	 *
	 * @param object $f Row.
	 * @return array
	 */
	public static function shape( $f ) {
		return array(
			'id'         => (int) $f->id,
			'name'       => $f->name,
			'folder'     => $f->folder,
			'project_id' => (int) $f->project_id,
			'org_id'     => (int) $f->org_id,
			'library'    => Files::in_library( $f ),
			'preview'    => Files::preview_kind( $f->mime ?? '', $f->name ),
			'version'    => (int) $f->version,
			'size'       => (int) $f->size,
			'size_human' => size_format( (int) $f->size, 1 ),
			'updated'    => mysql2date( 'c', $f->updated_at . ' UTC' ),
			'uploader'   => isset( $f->uploader_name ) ? (string) $f->uploader_name : '',
			// Images and PDFs in a project open on the review page for pinned comments.
			'review_url' => (int) $f->project_id && in_array( Files::preview_kind( $f->mime ?? '', $f->name ), array( 'image', 'pdf' ), true ) ? \BLKRM\Portal\Portal\Router::url( 'review/' . (int) $f->id ) : '',
		);
	}

	/**
	 * List files in a project.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_files( $request ) {
		$project_id = (int) $request['id'];
		if ( ! Access::can_view_project( get_current_user_id(), $project_id ) ) {
			return new \WP_Error( 'blkrm_forbidden', __( 'Not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array_map( array( __CLASS__, 'shape' ), Files::list_for( array( 'project_id' => $project_id ) ) ) );
	}

	/**
	 * Files in an org's Brand Library.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function library( $request ) {
		$org_id = (int) $request['id'];
		if ( ! Access::can_view_org( get_current_user_id(), $org_id ) ) {
			return new \WP_Error( 'blkrm_forbidden', __( 'Not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array_map( array( __CLASS__, 'shape' ), Files::list_for( array( 'org_id' => $org_id, 'library' => true ) ) ) );
	}

	/**
	 * One file, with its versions.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function detail( $request ) {
		$file = Files::get( (int) $request['id'] );
		if ( ! $file || ! DownloadService::can_read( get_current_user_id(), $file ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$out             = self::shape( $file );
		$out['versions'] = $this->versions( $request )->get_data();
		return rest_ensure_response( $out );
	}

	/**
	 * Rename or move a file (staff). The extension can't change.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( $request ) {
		$file = Files::get( (int) $request['id'] );
		if ( ! $file || (int) $file->request_id || (int) $file->resource_id ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$data = array();
		if ( null !== $request['name'] ) {
			$name = trim( sanitize_text_field( (string) $request['name'] ) );
			$old  = strtolower( (string) pathinfo( $file->name, PATHINFO_EXTENSION ) );
			if ( '' !== $old && strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) !== $old ) {
				$name .= '.' . $old; // Keep the file type: "Logo" → "Logo.pdf".
			}
			$check = FileTypes::check_name( $name );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$data['name'] = $check['name'];
		}
		if ( null !== $request['folder'] ) {
			$data['folder'] = Files::clean_folder( sanitize_text_field( (string) $request['folder'] ) );
		}
		if ( ! $data ) {
			return new \WP_Error( 'blkrm_nothing', __( 'Nothing to change.', 'blkrm-portal' ), array( 'status' => 400 ) );
		}
		Files::update( (int) $file->id, $data );
		AuditLog::record(
			isset( $data['name'] ) && $data['name'] !== $file->name ? 'file_renamed' : 'file_moved',
			array(
				'org_id'      => (int) $file->org_id,
				'project_id'  => (int) $file->project_id,
				'object_type' => 'file',
				'object_id'   => (int) $file->id,
				'details'     => array(
					'name'   => $data['name'] ?? $file->name,
					'from'   => $file->name,
					'folder' => $data['folder'] ?? $file->folder,
				),
			)
		);
		return rest_ensure_response( self::shape( Files::get( (int) $file->id ) ) );
	}

	/**
	 * Make an earlier version current (staff).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore( $request ) {
		$file = Files::get( (int) $request['id'] );
		if ( ! $file || ! Files::restore( (int) $file->id, (int) $request['version_id'] ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'File version not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$v = Files::version( (int) $request['version_id'] );
		AuditLog::record(
			'file_restored',
			array(
				'org_id'      => (int) $file->org_id,
				'project_id'  => (int) $file->project_id,
				'object_type' => 'file',
				'object_id'   => (int) $file->id,
				'details'     => array(
					'name'    => $file->name,
					'version' => (int) $v->version,
				),
			)
		);
		return rest_ensure_response( self::shape( Files::get( (int) $file->id ) ) );
	}

	/**
	 * Version history.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function versions( $request ) {
		$file = Files::get( (int) $request['id'] );
		if ( ! $file || ! DownloadService::can_read( get_current_user_id(), $file ) ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		$out = array();
		foreach ( Files::versions( (int) $file->id ) as $v ) {
			$user  = get_userdata( (int) $v->uploaded_by );
			$out[] = array(
				'id'       => (int) $v->id,
				'version'  => (int) $v->version,
				'size'     => (int) $v->size,
				'size_human' => size_format( (int) $v->size, 1 ),
				'preview'  => Files::preview_kind( $v->mime, $file->name ),
				'note'     => $v->note,
				'uploader' => $user ? $user->display_name : '',
				'created'  => mysql2date( 'c', $v->created_at . ' UTC' ),
				'current'  => (int) $v->id === (int) $file->current_version_id,
			);
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Signed download link.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function download_link( $request ) {
		return $this->respond( ( new DownloadService() )->link( get_current_user_id(), (int) $request['id'], (int) $request['version_id'], (bool) $request['inline'] ) );
	}

	/**
	 * Soft-delete a file (staff).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( $request ) {
		$file = Files::get( (int) $request['id'] );
		if ( ! $file ) {
			return new \WP_Error( 'blkrm_not_found', __( 'Not found.', 'blkrm-portal' ), array( 'status' => 404 ) );
		}
		Files::soft_delete( (int) $file->id );
		AuditLog::record(
			'file_deleted',
			array(
				'org_id'      => (int) $file->org_id,
				'project_id'  => (int) $file->project_id,
				'object_type' => 'file',
				'object_id'   => (int) $file->id,
				'details'     => array( 'name' => $file->name ),
			)
		);
		return rest_ensure_response( array( 'deleted' => true ) );
	}
}
