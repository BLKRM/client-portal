<?php
/**
 * Renders portal pages inside the BLKRM app shell (sidebar + header).
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Portal;

use BLKRM\Portal\Audit\AuditLog;
use BLKRM\Portal\Auth\Access;
use BLKRM\Portal\Auth\Preview;
use BLKRM\Portal\Data\Approvals;
use BLKRM\Portal\Data\Calendar;
use BLKRM\Portal\Data\Comments;
use BLKRM\Portal\Data\Files;
use BLKRM\Portal\Data\Messages;
use BLKRM\Portal\Data\Milestones;
use BLKRM\Portal\Data\Notifications;
use BLKRM\Portal\Data\Phases;
use BLKRM\Portal\Data\Timeline;
use BLKRM\Portal\Data\Orgs;
use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Data\Requests;
use BLKRM\Portal\Data\Resources;
use BLKRM\Portal\Data\Todos;
use BLKRM\Portal\Files\DownloadService;
use BLKRM\Portal\Pdf\ProjectReport;
use BLKRM\Portal\Rest\PreferenceEndpoints;

defined( 'ABSPATH' ) || exit;

/**
 * Page controller.
 */
final class Pages {

	/**
	 * Render a route.
	 *
	 * @param string $route Route.
	 * @param string $arg   Route argument.
	 */
	public function render( $route, $arg ) {
		$user_id  = get_current_user_id();
		$user     = wp_get_current_user();
		$is_staff = Access::is_staff( $user_id );
		$org      = $is_staff ? null : Orgs::for_user( $user_id );
		$scope    = $is_staff ? null : (int) $org->id;

		$real_staff = Preview::is_real_staff( $user_id );
		$ctx        = array(
			'user'       => $user,
			'is_staff'   => $is_staff,
			'real_staff' => $real_staff,
			'preview'    => $real_staff && ! $is_staff,
			'clients'    => $real_staff ? array_values( array_filter( Orgs::all(), static function ( $o ) { return 'active' === $o->status; } ) ) : array(),
			'org'      => $org,
			'route'    => $route,
			'nav'      => self::nav(),
			'theme'    => PreferenceEndpoints::theme( $user_id ),
			'logout'   => Router::logout_url(),
			'initials' => self::initials( $user->display_name ),
		);
		$ctx['notes_unread'] = $ctx['preview'] ? 0 : Notifications::unread_count( $user_id );

		switch ( $route ) {
			case 'home':
				$ctx['title'] = __( 'Home', 'blkrm-portal' );
				$ctx          = $this->home( $ctx, $scope );
				$template     = 'home';
				break;

			case 'projects':
				$ctx['title']    = __( 'Projects', 'blkrm-portal' );
				$ctx['projects'] = Projects::board( $scope, ! $is_staff );
				$ctx['view']     = PreferenceEndpoints::projects_view( $user_id );
				$template        = 'projects';
				break;

			case 'project':
				$project = Projects::get( (int) $arg );
				if ( $project && $ctx['preview'] && ! Access::can_view_project( $user_id, (int) $project->id ) ) {
					// Previewing another client: follow the project to its client's view.
					Preview::set( $user_id, (int) $project->org_id );
					wp_safe_redirect( Router::url( 'project/' . (int) $project->id ) );
					exit;
				}
				if ( ! $project || ! Access::can_view_project( $user_id, (int) $project->id ) ) {
					$this->not_found( $ctx );
					return;
				}
				$pid                = (int) $project->id;
				$ctx['title']       = $project->name;
				$ctx['project']     = $project;
				$ctx['files']       = Files::list_for( array( 'project_id' => $pid ) );
				$ctx['phases']      = Phases::for_project( $pid );
				$ctx['milestones']  = Milestones::for_project( $pid );
				$ctx['approvals']   = Approvals::current( $pid );
				$ctx['history']     = Approvals::history( $pid, true );
				$ctx['proofs']      = self::proof_list( $ctx['files'], $pid, $is_staff );
				$ctx['can_approve'] = Access::can_approve( $user_id, $pid );
				$ctx['members']     = Orgs::members( (int) $project->org_id );
				$ctx['activity']    = self::visible_events( AuditLog::for_project( $pid, array_keys( self::activity_labels( $is_staff ) ), 80 ), $is_staff, 40 );
				$ctx['todos']       = Todos::query( array( 'project_id' => $pid, 'client' => ! $is_staff, 'done_days' => 30 ) );
				$ctx['timeline']    = Timeline::build( $ctx['phases'], $ctx['milestones'], $project->start_date, $project->due_date, current_time( 'Y-m-d' ) );
				$done               = count( array_filter( $ctx['milestones'], static function ( $m ) { return Milestones::DONE === $m->status; } ) );
				$ctx['progress']    = Projects::progress( $project->stage, $done, count( $ctx['milestones'] ) );
				$lead               = $project->lead_user_id ? get_userdata( (int) $project->lead_user_id ) : null;
				$ctx['lead']        = $lead ? $lead->display_name : '';
				$ctx['msg_unread']  = Messages::unread( $user_id, $pid );
				$ctx['scripts']     = array( 'messages.js' );
				$template           = 'project';
				self::seen( $ctx, 'project/' . $pid );
				$ctx['route']       = 'projects';
				break;

			case 'review':
				$ctx = $this->review( $ctx, (int) $arg );
				if ( ! $ctx ) {
					return;
				}
				$template = 'review';
				break;

			case 'project_pdf':
				$project = Projects::get( (int) $arg );
				if ( ! $project || ! Access::can_view_project( $user_id, (int) $project->id ) ) {
					$this->not_found( $ctx );
					return;
				}
				$part = isset( $_GET['part'] ) ? sanitize_key( wp_unslash( $_GET['part'] ) ) : 'both'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$part = in_array( $part, ProjectReport::PARTS, true ) ? $part : 'both';
				$today = current_time( 'Y-m-d' );
				$bytes = ( new ProjectReport( ProjectReport::from_project( $project, $today ), $part ) )->render();
				AuditLog::record(
					'project_pdf_downloaded',
					array(
						'org_id'     => (int) $project->org_id,
						'project_id' => (int) $project->id,
						'details'    => array( 'part' => $part ),
					)
				);
				header( 'Content-Type: application/pdf' );
				header( 'Content-Disposition: attachment; filename="' . ProjectReport::filename( $project->name, $part, $today ) . '"' );
				header( 'Content-Length: ' . strlen( $bytes ) );
				echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				return;

			case 'project_form':
				$project = (int) $arg ? Projects::get( (int) $arg ) : null;
				if ( ! $is_staff || ( (int) $arg && ! $project ) ) {
					if ( $ctx['preview'] ) {
						// Client view has no editor: show the project as the client sees it.
						wp_safe_redirect( $project ? Router::url( 'project/' . (int) $project->id ) : Router::url( 'projects' ) );
						exit;
					}
					$this->not_found( $ctx );
					return;
				}
				$org_pick         = isset( $_GET['org'] ) ? absint( $_GET['org'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$ctx['project']   = $project;
				$ctx['title']     = $project ? sprintf( /* translators: %s: project name */ __( 'Edit %s', 'blkrm-portal' ), $project->name ) : __( 'New project', 'blkrm-portal' );
				$ctx['orgs']      = array_values( array_filter( Orgs::all(), static function ( $o ) use ( $project ) { return 'active' === $o->status || ( $project && (int) $o->id === (int) $project->org_id ); } ) );
				$ctx['org_pick']  = $project ? (int) $project->org_id : $org_pick;
				$ctx['leads']     = Projects::staff_users();
				$ctx['approvals'] = $project ? Approvals::current( (int) $project->id ) : array();
				$template         = 'project-form';
				$ctx['route']     = 'projects';
				break;

			case 'files':
				$ctx['title']    = __( 'Files', 'blkrm-portal' );
				$lib_org         = $is_staff ? ( isset( $_GET['org'] ) ? absint( $_GET['org'] ) : 0 ) : (int) $scope; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$lib_org         = $lib_org && Orgs::get( $lib_org ) ? $lib_org : 0;
				$ctx['lib_org']  = $lib_org ? Orgs::get( $lib_org ) : null;
				$ctx['library']  = $lib_org ? Files::list_for( array( 'org_id' => $lib_org, 'library' => true ) ) : array();
				$ctx['files']    = Files::list_for( $lib_org ? array( 'org_id' => $lib_org, 'projects_only' => true ) : array( 'projects_only' => true ) );
				$ctx['orgs']     = $is_staff ? array_values( array_filter( Orgs::all(), static function ( $o ) { return 'active' === $o->status; } ) ) : array();
				$template        = 'files';
				break;

			case 'todos':
				$ctx['title'] = __( 'To-dos', 'blkrm-portal' );
				$ctx          = $this->todos( $ctx, $scope );
				$template     = 'todos';
				break;

			case 'requests':
				$ctx['title'] = __( 'Requests', 'blkrm-portal' );
				$ctx          = $this->requests( $ctx, $scope );
				$template     = 'requests';
				break;

			case 'resources':
				$ctx['title']     = __( 'Resources', 'blkrm-portal' );
				$ctx['resources'] = Resources::list_for( $scope );
				$ctx['orgs']      = $is_staff ? Orgs::all() : array();
				$ctx['now']       = time();
				$template         = 'resources';
				break;

			case 'settings':
				$ctx['title']      = __( 'Email settings', 'blkrm-portal' );
				$ctx['categories'] = Notifications::categories();
				$ctx['prefs']      = Notifications::prefs( $user_id );
				$ctx['route']      = '';
				$template          = 'settings';
				break;

			case 'resource':
				$this->open_resource( (int) $arg, $ctx );
				return;

			default:
				$this->not_found( $ctx );
				return;
		}

		$this->output( $template, $ctx );
	}

	/**
	 * Home: stats, calendar month, approvals waiting, my to-dos, activity.
	 *
	 * @param array    $ctx   Context.
	 * @param int|null $scope Client's org, or null for staff.
	 * @return array
	 */
	private function home( array $ctx, $scope ) {
		$user_id = get_current_user_id();
		$client  = ! $ctx['is_staff'];
		$today   = current_time( 'Y-m-d' );
		// Staff can narrow everything to one client.
		$filter = 0;
		if ( ! $client && isset( $_GET['client'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$filter = absint( $_GET['client'] ); // phpcs:ignore WordPress.Security.NonceVerification
			$filter = $filter && Orgs::get( $filter ) ? $filter : 0;
			$scope  = $filter ? $filter : null;
		}
		$month    = Calendar::month( isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '', $today ); // phpcs:ignore WordPress.Security.NonceVerification
		$projects = Projects::list_for( $scope );
		$ids      = array_map( static function ( $p ) { return (int) $p->id; }, $projects );
		$names    = array();
		foreach ( $projects as $p ) {
			$names[ (int) $p->id ] = $p;
		}
		$grid    = Calendar::grid( $month, $today );
		$soon    = Timeline::add_days( $today, 14 );
		$waiting = Approvals::waiting( $ids );
		foreach ( $waiting as $a ) {
			$a->project = $names[ (int) $a->project_id ] ?? null;
		}
		$upcoming = array_filter(
			Calendar::items( $projects, $client, $today, $soon ),
			static function ( $it ) { return in_array( $it['kind'], array( 'milestone', 'todo' ), true ) && ! $it['done']; }
		);
		$mine = Todos::query(
			array(
				'org_id'      => $scope,
				'assignee_id' => $user_id,
				'open_only'   => true,
			)
		);

		$ctx['projects'] = $projects;
		$ctx['today']    = $today;
		$ctx['month']    = $month;
		$ctx['grid']     = $grid;
		$ctx['days']     = Calendar::by_day( Calendar::items( $projects, $client, $grid['from'], $grid['until'] ), $grid['from'], $grid['until'] );
		$ctx['waiting']  = array_values( array_filter( $waiting, static function ( $a ) { return null !== $a->project; } ) );
		$ctx['mine']     = $mine;
		$ctx['upcoming'] = count( $upcoming );
		$ctx['filter']   = $filter;
		$ctx['orgs']     = $client ? array() : Orgs::all();
		$ctx['activity'] = self::visible_events( AuditLog::for_org( $scope, array_keys( self::activity_labels( ! $client ) ), 40 ), ! $client, 8 );
		return $ctx;
	}

	/**
	 * To-dos page. Clients: their team's to-dos and what BLKRM shared.
	 * Staff: every to-do, filterable by client, with the add form.
	 *
	 * @param array    $ctx   Context.
	 * @param int|null $scope Client's org, or null for staff.
	 * @return array
	 */
	private function todos( array $ctx, $scope ) {
		$client = ! $ctx['is_staff'];
		$filter = 0;
		if ( ! $client && isset( $_GET['client'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$filter = absint( $_GET['client'] ); // phpcs:ignore WordPress.Security.NonceVerification
			$filter = $filter && Orgs::get( $filter ) ? $filter : 0;
			$scope  = $filter ? $filter : null;
		}
		$ctx['filter']   = $filter;
		$ctx['orgs']     = $client ? array() : Orgs::all();
		$todos           = Todos::query(
			array(
				'org_id'    => $scope,
				'client'    => $client,
				'done_days' => 14,
			)
		);

		// Staff: narrow by assignee and due window, and sort. phpcs:disable WordPress.Security.NonceVerification
		$who  = $client ? '' : sanitize_key( wp_unslash( $_GET['who'] ?? '' ) );
		$due  = $client ? '' : sanitize_key( wp_unslash( $_GET['due'] ?? '' ) );
		$sort = $client ? '' : sanitize_key( wp_unslash( $_GET['sort'] ?? '' ) );
		// phpcs:enable
		$who  = in_array( $who, array( '', 'none', 'clients' ), true ) || ctype_digit( $who ) ? $who : '';
		$due  = in_array( $due, array( 'late', 'today', 'soon', 'week', 'none' ), true ) ? $due : '';
		$sort = in_array( $sort, array( 'assignee', 'client' ), true ) ? $sort : 'due';

		if ( '' !== $who ) {
			$todos = array_values(
				array_filter(
					$todos,
					static function ( $t ) use ( $who ) {
						if ( 'none' === $who ) {
							return ! (int) $t->assignee_id;
						}
						if ( 'clients' === $who ) {
							return (int) $t->for_client;
						}
						return (int) $t->assignee_id === (int) $who;
					}
				)
			);
		}

		// The snapshot counts what this view covers (client + assignee), before the due filter.
		// Clients: count their own team's to-dos, not what BLKRM shared.
		$ctx['snapshot'] = Todos::snapshot(
			$client ? array_filter( $todos, static function ( $t ) { return (int) $t->for_client; } ) : $todos
		);

		if ( '' !== $due ) {
			$todos = array_values(
				array_filter(
					$todos,
					static function ( $t ) use ( $due ) {
						return Todos::in_window( $t, $due );
					}
				)
			);
		}
		if ( 'due' !== $sort ) {
			$todos = Todos::sort( $todos, $sort );
		}

		$ctx['todos']    = $todos;
		$ctx['who']      = $who;
		$ctx['due']      = $due;
		$ctx['sort']     = $sort;
		$ctx['staff']    = $client ? array() : Projects::staff_users();
		$ctx['projects'] = $client ? array() : array_values( array_filter( Projects::list_for( $scope ), static function ( $p ) { return 'delivered' !== $p->stage; } ) );
		return $ctx;
	}

	/**
	 * Requests. Clients: the 3-step form (new, or ?edit=ID while editable),
	 * the thank-you screen (?sent=ID) and their team's requests. Staff: the
	 * queue with one request open (?open=ID); opening a new one marks it
	 * Reviewing.
	 *
	 * @param array    $ctx   Context.
	 * @param int|null $scope Client's org, or null for staff.
	 * @return array
	 */
	private function requests( array $ctx, $scope ) {
		$user_id  = get_current_user_id();
		$list     = Requests::list_for( $user_id, $scope );
		$ctx['open']  = null;
		$ctx['form']  = null;
		$ctx['sent']  = null;
		$ctx['files'] = array();
		if ( $ctx['is_staff'] ) {
			$want = isset( $_GET['open'] ) ? absint( $_GET['open'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
			foreach ( $list as $r ) {
				if ( $want ? (int) $r->id === $want : Requests::open_for_staff( $r->status ) ) {
					$ctx['open'] = Requests::get( (int) $r->id );
					break;
				}
			}
			if ( $ctx['open'] ) {
				Requests::mark_reviewing( $ctx['open'] );
				foreach ( $list as $r ) {
					if ( (int) $r->id === (int) $ctx['open']->id ) {
						$r->status = $ctx['open']->status;
					}
				}
				$ctx['files'] = Requests::files( (int) $ctx['open']->id );
			}
		} else {
			$edit = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
			$sent = isset( $_GET['sent'] ) ? absint( $_GET['sent'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
			if ( $sent ) {
				$r           = Requests::get( $sent );
				$ctx['sent'] = $r && Requests::can_view( $user_id, $r ) ? $r : null;
			}
			if ( ! $ctx['sent'] ) {
				$r = $edit ? Requests::get( $edit ) : null;
				if ( ! $r && ! isset( $_GET['new'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
					// Pick up the user's latest unsent draft.
					foreach ( $list as $row ) {
						if ( Requests::DRAFT === $row->status && (int) $row->user_id === $user_id ) {
							$r = Requests::get( (int) $row->id );
							break;
						}
					}
				}
				if ( $r && Requests::can_edit( $user_id, $r ) ) {
					$ctx['form']  = $r;
					$ctx['files'] = Requests::files( (int) $r->id );
				}
			}
		}
		$ctx['requests'] = $list;
		$ctx['notes']    = Requests::notes( array_map( static function ( $r ) { return (int) $r->id; }, $list ) );
		$ctx['types']    = Projects::types();
		$ctx['descs']    = Projects::type_descriptions();
		$ctx['budgets']  = Requests::budgets();
		$ctx['statuses'] = Requests::statuses();
		return $ctx;
	}

	/**
	 * Open a resource: record it, then send a link or file on, or show a
	 * video in the shell.
	 *
	 * @param int   $id  Resource ID.
	 * @param array $ctx Context.
	 */
	private function open_resource( $id, array $ctx ) {
		$user_id = get_current_user_id();
		$r       = Resources::get( $id );
		if ( ! $r || ! Resources::can_view( $user_id, $r ) ) {
			$this->not_found( $ctx );
			return;
		}
		if ( ! $ctx['is_staff'] ) {
			AuditLog::record(
				'resource_opened',
				array(
					'org_id'      => (int) Access::org_id( $user_id ),
					'object_type' => 'resource',
					'object_id'   => (int) $r->id,
					'details'     => array( 'name' => (string) $r->title ),
				)
			);
		}
		$files = Resources::files( array( (int) $r->id ) );
		$file  = $files[ (int) $r->id ] ?? null;
		$link  = null;
		if ( $file ) {
			$link = ( new \BLKRM\Portal\Files\DownloadService() )->link( $user_id, (int) $file->id );
			$link = is_wp_error( $link ) ? null : $link['url'];
		}
		$embed = Resources::embed_url( (string) $r->url );
		if ( 'video' !== $r->format || ( ! $embed && ! $link ) ) {
			$to = $link ? $link : ( '' !== (string) $r->url ? (string) $r->url : '' );
			if ( '' === $to ) {
				$this->not_found( $ctx );
				return;
			}
			wp_redirect( $to ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- staff-entered resource links go off-site by design.
			return;
		}
		$ctx['title']    = $r->title;
		$ctx['resource'] = $r;
		$ctx['embed']    = $embed;
		$ctx['video']    = $embed ? '' : $link;
		$ctx['route']    = 'resources';
		$this->output( 'resource', $ctx );
	}

	/**
	 * Drop events a client mustn't see (internal to-dos) and cap the list.
	 *
	 * @param object[] $events   Audit rows, newest first.
	 * @param bool     $is_staff Viewer is staff.
	 * @param int      $limit    Max rows.
	 * @return object[]
	 */
	public static function visible_events( array $events, $is_staff, $limit ) {
		if ( ! $is_staff ) {
			$events = array_filter(
				$events,
				static function ( $e ) {
					if ( 0 !== strpos( (string) $e->action, 'todo_' ) ) {
						return true;
					}
					$d = json_decode( (string) $e->details, true );
					return is_array( $d ) && ! empty( $d['visible'] );
				}
			);
		}
		return array_slice( array_values( $events ), 0, $limit );
	}

	/**
	 * Print the shell around a page template.
	 *
	 * @param string $template Page template name.
	 * @param array  $ctx      Context (extracted into the templates' scope).
	 */
	private function output( $template, array $ctx ) {
		Assets::print_document_start( $ctx['title'], $ctx['theme'], 'blkrm-app' );
		$page_template = BLKRM_PORTAL_DIR . 'templates/pages/' . $template . '.php';
		include BLKRM_PORTAL_DIR . 'templates/shell.php';
		Assets::print_document_end( true, isset( $ctx['scripts'] ) ? (array) $ctx['scripts'] : array() );
	}

	/**
	 * 404 inside the shell.
	 *
	 * @param array $ctx Context.
	 */
	private function not_found( array $ctx ) {
		status_header( 404 );
		$ctx['title'] = __( 'Not found', 'blkrm-portal' );
		$this->output( 'not-found', $ctx );
	}

	/**
	 * Sidebar navigation.
	 *
	 * @return array<string, array{label:string,url:string,icon:string}>
	 */
	public static function nav() {
		return array(
			'home'     => array( 'label' => __( 'Home', 'blkrm-portal' ), 'url' => Router::url(), 'icon' => 'home' ),
			'projects' => array( 'label' => __( 'Projects', 'blkrm-portal' ), 'url' => Router::url( 'projects' ), 'icon' => 'board' ),
			'todos'    => array( 'label' => __( 'To-dos', 'blkrm-portal' ), 'url' => Router::url( 'todos' ), 'icon' => 'check' ),
			'requests' => array( 'label' => __( 'Requests', 'blkrm-portal' ), 'url' => Router::url( 'requests' ), 'icon' => 'plus' ),
			'files'     => array( 'label' => __( 'Files', 'blkrm-portal' ), 'url' => Router::url( 'files' ), 'icon' => 'folder' ),
			'resources' => array( 'label' => __( 'Resources', 'blkrm-portal' ), 'url' => Router::url( 'resources' ), 'icon' => 'book' ),
		);
	}

	/**
	 * Opening a page clears the bell items that point at it.
	 *
	 * @param array  $ctx  Context.
	 * @param string $path Portal path.
	 */
	private static function seen( array &$ctx, $path ) {
		if ( ! $ctx['preview'] && $ctx['notes_unread'] ) {
			Notifications::mark_all( (int) $ctx['user']->ID, 0, $path );
			$ctx['notes_unread'] = Notifications::unread_count( (int) $ctx['user']->ID );
		}
	}

	/**
	 * Review page context: one project file with its versions, proof
	 * rounds and pinned comments (loaded by the page script).
	 *
	 * @param array $ctx     Context.
	 * @param int   $file_id File.
	 * @return array|null Null when a 404 was already sent.
	 */
	private function review( array $ctx, $file_id ) {
		$user_id = get_current_user_id();
		$file    = Files::get( $file_id );
		$project = $file && ! $file->deleted_at && (int) $file->project_id ? Projects::get( (int) $file->project_id ) : null;
		if ( $project && $ctx['preview'] && ! Access::can_view_project( $user_id, (int) $project->id ) ) {
			Preview::set( $user_id, (int) $project->org_id );
			wp_safe_redirect( Router::url( 'review/' . (int) $file->id ) );
			exit;
		}
		if ( ! $project || ! Access::can_view_project( $user_id, (int) $project->id ) ) {
			$this->not_found( $ctx );
			return null;
		}
		$versions = Files::versions( (int) $file->id );
		$by_id    = array();
		foreach ( $versions as $v ) {
			$by_id[ (int) $v->id ] = $v;
		}
		$want    = isset( $_GET['v'] ) ? absint( $_GET['v'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$version = $by_id[ $want ] ?? ( $by_id[ (int) $file->current_version_id ] ?? reset( $versions ) );
		if ( ! $version ) {
			$this->not_found( $ctx );
			return null;
		}
		$rounds     = Approvals::rounds( (int) $file->id );
		$by_version = array();
		foreach ( $rounds as $r ) {
			$by_version[ (int) $r->version_id ] = $r; // Latest round wins.
		}
		$last  = $rounds ? end( $rounds ) : null;
		$kind  = Files::preview_kind( $version->mime, $file->name );
		$links = new DownloadService();
		$view  = in_array( $kind, array( 'image', 'pdf' ), true ) ? $links->link( $user_id, (int) $file->id, (int) $version->id, true, 2 * HOUR_IN_SECONDS ) : null;

		$ctx['title']      = $file->name;
		$ctx['route']      = 'projects';
		$ctx['scripts']    = array( 'review.js' );
		self::seen( $ctx, 'review/' . (int) $file->id );
		$ctx['project']    = $project;
		$ctx['file']       = $file;
		$ctx['versions']   = $versions;
		$ctx['version']    = $version;
		$ctx['kind']       = $kind;
		$ctx['view_url']   = is_array( $view ) ? $view['url'] : '';
		$ctx['rounds']     = $rounds;
		$ctx['round']      = $by_version[ (int) $version->id ] ?? null;
		$ctx['by_version'] = $by_version;
		$ctx['last_round'] = $last;
		$ctx['counts']     = Comments::version_counts( (int) $file->id );
		$ctx['can_approve'] = Access::can_approve( $user_id, (int) $project->id );
		$ctx['can_send']   = $ctx['is_staff'] && in_array( $kind, array( 'image', 'pdf' ), true )
			&& ( ! $last || ( Approvals::IN_REVIEW !== $last->status && (int) $last->version_id !== (int) $version->id ) );
		return $ctx;
	}

	/**
	 * Files for a project's Feedback tab: images and PDFs, with their latest
	 * proof round and open comment count. Clients see only files that are
	 * (or were) up for review or have comments; staff see every candidate.
	 *
	 * @param object[] $files      Project files.
	 * @param int      $project_id Project.
	 * @param bool     $is_staff   Viewer is staff.
	 * @return array<int, array{file: object, round: object|null, open: int, total: int}>
	 */
	public static function proof_list( array $files, $project_id, $is_staff ) {
		$rounds = Approvals::latest_rounds( $project_id );
		$counts = Comments::file_counts( $project_id );
		$out    = array();
		foreach ( $files as $f ) {
			if ( ! in_array( Files::preview_kind( $f->mime, $f->name ), array( 'image', 'pdf' ), true ) ) {
				continue;
			}
			$round = $rounds[ (int) $f->id ] ?? null;
			$c     = $counts[ (int) $f->id ] ?? array( 'open' => 0, 'total' => 0 );
			if ( ! $is_staff && ! $round && ! $c['total'] ) {
				continue;
			}
			$out[] = array(
				'file'  => $f,
				'round' => $round,
				'open'  => $c['open'],
				'total' => $c['total'],
			);
		}
		// Waiting first, then anything with a round or comments, then the rest; newest first within each.
		usort(
			$out,
			static function ( $a, $b ) {
				$rank = static function ( $x ) {
					if ( $x['round'] && Approvals::IN_REVIEW === $x['round']->status ) {
						return 0;
					}
					return ( $x['round'] || $x['total'] ) ? 1 : 2;
				};
				return array( $rank( $a ), $b['file']->updated_at ) <=> array( $rank( $b ), $a['file']->updated_at );
			}
		);
		return $out;
	}

	/**
	 * Activity feed wording, by audit action. Clients don't see downloads.
	 *
	 * @param bool $is_staff Viewer is staff.
	 * @return array<string, string> action => sentence ending, after the actor's name.
	 */
	public static function activity_labels( $is_staff ) {
		$labels = array(
			'project_created'            => __( 'created the project', 'blkrm-portal' ),
			'project_updated'            => __( 'updated the project details', 'blkrm-portal' ),
			'project_stage_changed'      => __( 'moved the project to %s', 'blkrm-portal' ),
			'phases_updated'             => __( 'updated the phase dates', 'blkrm-portal' ),
			'milestone_added'            => __( 'added the milestone “%s”', 'blkrm-portal' ),
			'milestone_updated'          => __( 'updated the milestone “%s”', 'blkrm-portal' ),
			'milestone_done'             => __( 'completed the milestone “%s”', 'blkrm-portal' ),
			'milestone_reopened'         => __( 'reopened the milestone “%s”', 'blkrm-portal' ),
			'milestone_deleted'          => __( 'removed the milestone “%s”', 'blkrm-portal' ),
			'approval_requested'         => __( 'sent the %s for approval', 'blkrm-portal' ),
			'approval_approved'          => __( 'approved the %s', 'blkrm-portal' ),
			'approval_changes_requested' => __( 'requested changes to the %s', 'blkrm-portal' ),
			'todo_added'                 => __( 'added the to-do “%s”', 'blkrm-portal' ),
			'todo_updated'               => __( 'updated the to-do “%s”', 'blkrm-portal' ),
			'todo_done'                  => __( 'completed “%s”', 'blkrm-portal' ),
			'todo_reopened'              => __( 'reopened “%s”', 'blkrm-portal' ),
			'todo_deleted'               => __( 'removed the to-do “%s”', 'blkrm-portal' ),
			'file_uploaded'              => __( 'uploaded %s', 'blkrm-portal' ),
			'file_deleted'               => __( 'deleted %s', 'blkrm-portal' ),
			'file_renamed'               => __( 'renamed a file to %s', 'blkrm-portal' ),
			'file_moved'                 => __( 'moved %s', 'blkrm-portal' ),
			'file_restored'              => __( 'went back to an earlier version of %s', 'blkrm-portal' ),
			'proof_requested'            => __( 'sent %s for review', 'blkrm-portal' ),
			'proof_approved'             => __( 'approved %s', 'blkrm-portal' ),
			'proof_changes_requested'    => __( 'requested changes to %s', 'blkrm-portal' ),
			'comment_added'              => __( 'commented on %s', 'blkrm-portal' ),
			'comment_replied'            => __( 'replied to a comment on %s', 'blkrm-portal' ),
			'comment_resolved'           => __( 'resolved a comment on %s', 'blkrm-portal' ),
			'request_submitted'          => __( 'sent the request “%s”', 'blkrm-portal' ),
			'request_resubmitted'        => __( 'updated the request “%s”', 'blkrm-portal' ),
			'request_changes'            => __( 'asked for changes to the request “%s”', 'blkrm-portal' ),
			'request_accepted'           => __( 'accepted the request “%s”', 'blkrm-portal' ),
			'request_declined'           => __( 'declined the request “%s”', 'blkrm-portal' ),
		);
		if ( $is_staff ) {
			$labels['file_downloaded'] = __( 'downloaded %s', 'blkrm-portal' );
			$labels['file_viewed']     = __( 'viewed %s', 'blkrm-portal' );
			$labels['todo_shared']     = __( 'made “%s” visible to the client', 'blkrm-portal' );
			$labels['todo_hidden']     = __( 'hid “%s” from the client', 'blkrm-portal' );
			$labels['resource_opened'] = __( 'opened the resource “%s”', 'blkrm-portal' );
			$labels['project_pdf_downloaded'] = __( 'downloaded the %s PDF', 'blkrm-portal' );
			$labels['comment_reopened']       = __( 'reopened a comment on %s', 'blkrm-portal' );
			$labels['comment_deleted']        = __( 'deleted a comment on %s', 'blkrm-portal' );
		}
		return $labels;
	}

	/**
	 * One activity sentence (without the actor).
	 *
	 * @param object $event    Audit row.
	 * @param bool   $is_staff Viewer is staff.
	 * @return string
	 */
	public static function activity_text( $event, $is_staff ) {
		$labels  = self::activity_labels( $is_staff );
		$details = json_decode( (string) $event->details, true );
		$details = is_array( $details ) ? $details : array();
		$label   = $labels[ $event->action ] ?? $event->action;
		$arg     = '';
		if ( 'project_stage_changed' === $event->action ) {
			$arg = Projects::stages()[ $details['to'] ?? '' ] ?? '';
		} elseif ( 0 === strpos( $event->action, 'approval_' ) ) {
			$arg = strtolower( Approvals::gate_kinds()[ $details['kind'] ?? '' ] ?? '' );
			if ( ! empty( $details['on_behalf'] ) ) {
				$label .= ' ' . __( '(on the client’s behalf)', 'blkrm-portal' );
			}
		} elseif ( 0 === strpos( $event->action, 'proof_' ) ) {
			/* translators: 1: file name, 2: round number */
			$arg = sprintf( __( '%1$s (R%2$d)', 'blkrm-portal' ), (string) ( $details['name'] ?? '' ), (int) ( $details['round'] ?? 0 ) );
			if ( ! empty( $details['on_behalf'] ) ) {
				$label .= ' ' . __( '(on the client’s behalf)', 'blkrm-portal' );
			}
		} elseif ( 'project_pdf_downloaded' === $event->action ) {
			$parts = array(
				'scope'    => __( 'Scope + Brief', 'blkrm-portal' ),
				'timeline' => __( 'Timeline', 'blkrm-portal' ),
				'both'     => __( 'project overview', 'blkrm-portal' ),
			);
			$arg   = $parts[ $details['part'] ?? '' ] ?? $parts['both'];
		} else {
			$arg = (string) ( $details['name'] ?? '' );
		}
		return false !== strpos( $label, '%s' ) ? sprintf( $label, $arg ) : $label;
	}

	/**
	 * mailto: link for portal access help.
	 *
	 * @return string
	 */
	public static function help_mailto() {
		return 'mailto:help@blkrm.com?subject=' . rawurlencode( __( 'Client Portal Access', 'blkrm-portal' ) );
	}

	/**
	 * Inline SVG icon.
	 *
	 * @param string $name Icon name.
	 * @param int    $size Pixel size.
	 * @return string
	 */
	public static function icon( $name, $size = 18 ) {
		$paths = array(
			'home'   => '<path d="M3 10.5 12 3l9 7.5V21h-6v-6H9v6H3z"/>',
			'board'  => '<rect x="3" y="4" width="5" height="16"/><rect x="10" y="4" width="5" height="10"/><rect x="17" y="4" width="4" height="13"/>',
			'check'  => '<path d="m4 12 4 4 8-9"/><path d="M14 18h7M17 12h4"/>',
			'plus'   => '<rect x="3" y="3" width="18" height="18"/><path d="M12 8v8M8 12h8"/>',
			'folder' => '<path d="M3 6h7l2 2h9v12H3z"/>',
			'book'   => '<path d="M4 4h6a2 2 0 0 1 2 2v14a2 2 0 0 0-2-2H4z"/><path d="M20 4h-6a2 2 0 0 0-2 2v14a2 2 0 0 1 2-2h6z"/>',
			'moon'   => '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>',
			'sun'    => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>',
			'upload' => '<path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v4h16v-4"/>',
			'down'   => '<path d="M12 4v12M7 11l5 5 5-5"/><path d="M4 20h16"/>',
			'lock'   => '<rect x="4" y="11" width="16" height="10"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
			'back'   => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
			'rows'   => '<path d="M3 5h18M3 12h18M3 19h18"/>',
			'cal'    => '<rect x="3" y="5" width="18" height="16"/><path d="M3 10h18M8 3v4M16 3v4"/>',
			'user'   => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
			'add'    => '<path d="M12 5v14M5 12h14"/>',
			'trash'  => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 14h10l1-14M9 7V4h6v3"/>',
			'arrows' => '<path d="m8 9 4-4 4 4M8 15l4 4 4-4"/>',
			'diamond' => '<path d="m12 3 9 9-9 9-9-9z"/>',
			'prev'    => '<path d="m15 6-6 6 6 6"/>',
			'next'    => '<path d="m9 6 6 6-6 6"/>',
			'close'   => '<path d="M6 6l12 12M18 6 6 18"/>',
			'eye'     => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
			'pin'     => '<path d="M12 21s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12Z"/><circle cx="12" cy="9" r="2.5"/>',
			'chat'    => '<path d="M4 4h16v12H9l-5 4z"/>',
			'bell'    => '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 21h4"/>',
			'clip'    => '<path d="m20 11-8.5 8.5a5 5 0 0 1-7-7L13 4a3.5 3.5 0 0 1 5 5l-8.5 8.5a2 2 0 0 1-3-3L14 7"/>',
			'send'    => '<path d="M4 12 20 4l-6 16-3-7z"/>',
			'info'    => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
			'twinkle' => '<path fill="currentColor" stroke="none" d="M12 1C12.6 7.6 16.4 11.4 23 12 16.4 12.6 12.6 16.4 12 23 11.4 16.4 7.6 12.6 1 12 7.6 11.4 11.4 7.6 12 1Z"/>',
		);
		$inner = isset( $paths[ $name ] ) ? $paths[ $name ] : '';
		return sprintf(
			'<svg width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%2$s</svg>',
			(int) $size,
			$inner
		);
	}

	/**
	 * BLKRM condensed mark as inline SVG (fill currentColor).
	 *
	 * @param int $width Width in px.
	 * @return string
	 */
	public static function logo( $width = 42 ) {
		$h = (int) round( $width * 126.88 / 159.4 );
		return '<svg viewBox="0 0 159.4 126.88" width="' . (int) $width . '" height="' . $h . '" fill="currentColor" role="img" aria-label="BLKRM"><path d="M49.38,126.88L0,114.7.65,15.91,48.44,0l.94,126.88ZM40.59,68.13c0-3.03-2.52-5.57-5.55-5.59-3.04-.02-5.59,2.47-5.63,5.51-.04,3.1,2.53,5.7,5.63,5.67,3.03-.02,5.56-2.56,5.56-5.59Z"/><path d="M87.23,15.03h11.81v35.86h18.35V15.07h11.97v18.35l.36.15c4.62-6.17,9.23-12.34,13.88-18.54h14.9c-6.07,7.34-11.98,14.47-18.01,21.76,6.27,8.17,12.52,16.33,18.92,24.67h-14.82c-3.88-5.57-7.89-11.32-12.06-17.29-1.09,1.34-2.09,2.57-3.14,3.87v13.46h-42.15V15.03Z"/><path d="M57.51,61.56v-10.03s8.45.02,11.68,0c2.75-.02,4.51-1.65,4.52-4.11.02-2.54-1.77-4.26-4.53-4.28-3.84-.03-7.68,0-11.63,0v-10.04c3.75,0,7.43.04,11.11-.01,3.09-.04,4.95-2.85,3.79-5.65-.7-1.69-2.06-2.4-3.84-2.4-3.64,0-7.28,0-11.04,0v-10.19s10.31.08,15.05.15c5.99.1,10.92,3.89,12.1,9.18,1.33,5.97-1.07,10.7-6.99,13.51,3.82,1.15,6.34,3.58,7.58,7.21,2.16,6.31-.39,15.7-11.08,16.59-5.47.46-16.71.08-16.71.08Z"/><path d="M107.5,105.75s12.34-23.88,18.44-35.69h3.65v45.82h-2.34v-42.03s-.26-.08-.39-.12c-6.39,12.23-19.43,37.17-19.43,37.17,0,0-19.5-37.02-19.59-37v41.97h-2.47v-45.82h3.68l18.45,35.7Z"/><path d="M78.38,115.89h-3.27c-4.72-6.68-9.49-13.43-14.33-20.27h-3.26c0-.79-.05-2.55-.05-2.55,0,0,3.98.12,5.88-.25,7.25-1.38,10.7-8.61,7.27-15.19-1.98-5.65-11.75-5.21-13.08-5.27v-2.33c4.15-.2,8.14.12,11.74,2.32,3.92,2.4,5.87,7.47,5.02,12.58-.27,8.65-10.05,10.25-10.62,10.4,4.87,6.81,9.64,13.49,14.69,20.56Z"/><path d="M142.85,105.92c2.9,0,5.33,2.45,5.31,5.38-.01,2.92-2.46,5.34-5.37,5.31-2.81-.03-5.24-2.47-5.28-5.29-.04-2.86,2.47-5.39,5.34-5.39Z"/></svg>';
	}

	/**
	 * Initials for an avatar.
	 *
	 * @param string $name Display name.
	 * @return string
	 */
	public static function initials( $name ) {
		// Words that start with a letter or digit ("Harbor + Pine" → "HP").
		$parts = preg_split( '/\s+/', trim( (string) $name ) );
		$parts = array_values( array_filter( (array) $parts, static function ( $w ) { return (bool) preg_match( '/^[\p{L}\p{N}]/u', $w ); } ) );
		$out   = '';
		foreach ( array_slice( $parts, 0, 2 ) as $p ) {
			$out .= function_exists( 'mb_substr' ) ? mb_substr( $p, 0, 1 ) : substr( $p, 0, 1 );
		}
		return strtoupper( $out );
	}

	/**
	 * Human date from Y-m-d.
	 *
	 * @param string|null $date Date.
	 * @return string
	 */
	public static function date( $date ) {
		return $date ? date_i18n( 'M j, Y', strtotime( $date ) ) : '—';
	}

	/**
	 * Short date (e.g. "Dec 5") from Y-m-d.
	 *
	 * @param string|null $date Date.
	 * @return string
	 */
	public static function short_date( $date ) {
		return $date ? date_i18n( 'M j', strtotime( $date ) ) : '—';
	}
}
