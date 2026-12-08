<?php
/**
 * Branded project PDF in the BLKRM proposal style: a dark overview cover,
 * then the Scope + Brief, the Timeline (Gantt + key dates), or both.
 *
 * Everything that reads the database happens in from_project(); the layout
 * code below works on plain arrays, so it can be tested without WordPress.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Pdf;

use BLKRM\Portal\Data\Approvals;
use BLKRM\Portal\Data\Milestones;
use BLKRM\Portal\Data\Orgs;
use BLKRM\Portal\Data\Phases;
use BLKRM\Portal\Data\Projects;
use BLKRM\Portal\Data\Timeline;
use BLKRM\Portal\Data\Todos;

defined( 'ABSPATH' ) || exit;

/**
 * Project report.
 */
final class ProjectReport {

	const PARTS = array( 'scope', 'timeline', 'both' );

	// Design-system colours.
	const BLACK    = '#0F0F10';
	const INK      = '#141416';
	const CHARCOAL = '#2D2C33';
	const GRAPHITE = '#444349';
	const SLATE    = '#6E6D73';
	const ASH      = '#A6A5AA';
	const MIST     = '#D5D5D5';
	const LINE     = '#E4E3E6';
	const YELLOW   = '#FDC651';
	const CREAM    = '#FDF7DF';
	const BODY     = '#3B3A40';
	const WHITE    = '#FFFFFF';

	// Page frame.
	const L      = 54.0;
	const R      = 558.0;
	const BOTTOM = 726.0;

	/**
	 * Report data (see from_project()).
	 *
	 * @var array
	 */
	private $d;

	/**
	 * Which part.
	 *
	 * @var string
	 */
	private $part;

	/**
	 * Document.
	 *
	 * @var Document
	 */
	private $doc;

	/**
	 * Running header for continuation pages.
	 *
	 * @var string
	 */
	private $running = '';

	/**
	 * Constructor.
	 *
	 * @param array  $data Report data.
	 * @param string $part scope|timeline|both.
	 */
	public function __construct( array $data, $part ) {
		$this->d    = $data;
		$this->part = in_array( $part, self::PARTS, true ) ? $part : 'both';
	}

	/**
	 * Gather what a client may see about a project.
	 *
	 * @param object $project Project row.
	 * @param string $today   Y-m-d (site time).
	 * @return array
	 */
	public static function from_project( $project, $today ) {
		$pid       = (int) $project->id;
		$org       = Orgs::get( (int) $project->org_id );
		$lead      = $project->lead_user_id ? get_userdata( (int) $project->lead_user_id ) : null;
		$phases    = Phases::for_project( $pid );
		$miles     = Milestones::for_project( $pid );
		$approvals = Approvals::current( $pid );
		$statuses  = Approvals::statuses();

		$docs = array();
		foreach ( array( 'scope', 'brief' ) as $kind ) {
			$a    = $approvals[ $kind ] ?? null;
			$text = 'scope' === $kind ? (string) $project->scope : (string) $project->description;
			// What the client is reviewing is the snapshot they were sent.
			if ( $a && Approvals::IN_REVIEW === $a->status && '' !== trim( (string) $a->snapshot ) ) {
				$text = (string) $a->snapshot;
			}
			$status = $statuses[ $a ? $a->status : 'draft' ] ?? '';
			$note   = '';
			if ( $a && $a->decided_at ) {
				$note = sprintf(
					/* translators: 1: person, 2: date */
					__( 'by %1$s on %2$s', 'blkrm-portal' ),
					$a->decided_name ? $a->decided_name : __( 'someone', 'blkrm-portal' ),
					mysql2date( 'M j, Y', get_date_from_gmt( $a->decided_at ) )
				);
			} elseif ( $a && Approvals::IN_REVIEW === $a->status && $a->requested_at ) {
				$note = sprintf(
					/* translators: %s: date */
					__( 'sent %s', 'blkrm-portal' ),
					mysql2date( 'M j, Y', get_date_from_gmt( $a->requested_at ) )
				);
			}
			$docs[ $kind ] = array(
				'blocks' => self::blocks( $text ),
				'state'  => $a ? (string) $a->status : 'draft',
				'status' => $status,
				'note'   => $note,
			);
		}

		$items = array();
		foreach ( $miles as $m ) {
			$items[] = array(
				'date'   => $m->due_date ? (string) $m->due_date : null,
				'title'  => (string) $m->name,
				'detail' => __( 'Milestone', 'blkrm-portal' ),
				'done'   => Milestones::DONE === $m->status,
			);
		}
		foreach ( Todos::query( array( 'project_id' => $pid, 'client' => true ) ) as $t ) {
			$who     = ! empty( $t->for_client ) ? __( 'Your team', 'blkrm-portal' ) : 'BLKRM';
			$items[] = array(
				'date'   => $t->due_date ? (string) $t->due_date : null,
				'title'  => (string) $t->title,
				'detail' => sprintf( /* translators: %s: who */ __( 'To-do · %s', 'blkrm-portal' ), $t->assignee_name ? $t->assignee_name : $who ),
				'done'   => Todos::DONE === $t->status,
			);
		}

		return array(
			'name'     => (string) $project->name,
			'client'   => $org ? (string) $org->name : '',
			'types'    => Projects::type_labels( $project->type ?? '' ),
			'lead'     => $lead ? (string) $lead->display_name : '',
			'stage'    => (string) $project->stage,
			'stages'   => Projects::stages(),
			'start'    => $project->start_date ? (string) $project->start_date : null,
			'due'      => $project->due_date ? (string) $project->due_date : null,
			'today'    => $today,
			'docs'     => $docs,
			'timeline' => Timeline::build( $phases, $miles, $project->start_date, $project->due_date, $today ),
			'items'    => self::sort_items( $items ),
			'footer'   => apply_filters( 'blkrm_portal_pdf_footer', 'HELLO@BLKRM.COM  |  713-204-4334  |  BLKRM.COM' ),
		);
	}

	/**
	 * Download file name, e.g. BLKRM_Key-Art_Timeline_2026-12-08.pdf.
	 *
	 * @param string $name  Project name.
	 * @param string $part  Part.
	 * @param string $today Y-m-d.
	 * @return string
	 */
	public static function filename( $name, $part, $today ) {
		$labels = array(
			'scope'    => 'Scope-Brief',
			'timeline' => 'Timeline',
			'both'     => 'Overview',
		);
		$slug   = trim( preg_replace( '/[^A-Za-z0-9]+/', '-', remove_accents( (string) $name ) ), '-' );
		return 'BLKRM_' . ( '' === $slug ? 'Project' : substr( $slug, 0, 60 ) ) . '_' . ( $labels[ $part ] ?? 'Overview' ) . '_' . $today . '.pdf';
	}

	/**
	 * Turn stored text (plain or simple HTML) into blocks:
	 * [ 'p'|'li'|'h', runs[] ] where runs are [text, weight].
	 *
	 * @param string $text Text.
	 * @return array
	 */
	public static function blocks( $text ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		if ( '' === trim( wp_strip_all_tags( $text ) ) ) {
			return array();
		}
		// Block-level tags become line breaks; list items get a marker.
		$text = preg_replace( '#<li[^>]*>#i', "\n\x01", $text );
		$text = preg_replace( '#<h[1-6][^>]*>#i', "\n\x02", $text );
		$text = preg_replace( '#</h[1-6]>#i', "\n", $text );
		$text = preg_replace( '#</(p|div|ul|ol|blockquote)>#i', "\n\n", $text );
		$text = preg_replace( '#</li>#i', "\n", $text );
		$text = preg_replace( '#<br\s*/?>#i', "\x05", $text );
		$text = preg_replace( '#<(strong|b)(\s[^>]*)?>#i', "\x03", $text );
		$text = preg_replace( '#</(strong|b)>#i', "\x04", $text );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$out = array();
		$par = array();
		$flush = static function () use ( &$out, &$par ) {
			if ( $par ) {
				// Single line breaks stay line breaks, as on the portal (wpautop).
				$out[] = array( 'p', self::runs( str_replace( "\x05", "\n", implode( "\n", $par ) ) ) );
				$par   = array();
			}
		};
		foreach ( explode( "\n", $text ) as $raw ) {
			$line = trim( preg_replace( '/[ \t\x{00A0}]+/u', ' ', $raw ) );
			$line = trim( preg_replace( '/\s*\x05\s*/', "\x05", $line ), " \x05" );
			if ( '' === trim( $line, "\x01\x02\x03\x04 " ) ) {
				$flush();
				continue;
			}
			if ( "\x01" === $line[0] || preg_match( '/^([-*•▪◦]|\d+[.)])\s+/u', $line ) ) {
				$flush();
				$line  = preg_replace( '/^(\x01\s*)?([-*•▪◦]|\d+[.)])?\s*/u', '', $line );
				$out[] = array( 'li', self::runs( $line ) );
			} elseif ( "\x02" === $line[0] ) {
				$flush();
				$out[] = array( 'h', array( array( trim( str_replace( array( "\x02", "\x03", "\x04" ), '', $line ) ), 'bold' ) ) );
			} else {
				$par[] = $line;
			}
		}
		$flush();
		return $out;
	}

	/**
	 * Split a line on bold markers into runs.
	 *
	 * @param string $line Line.
	 * @return array
	 */
	private static function runs( $line ) {
		$runs = array();
		$bold = false;
		foreach ( preg_split( '/([\x03\x04])/', $line, -1, PREG_SPLIT_DELIM_CAPTURE ) as $p ) {
			if ( "\x03" === $p ) {
				$bold = true;
			} elseif ( "\x04" === $p ) {
				$bold = false;
			} elseif ( '' !== $p ) {
				$runs[] = array( $p, $bold ? 'bold' : 'regular' );
			}
		}
		return $runs ? $runs : array( array( '', 'regular' ) );
	}

	/**
	 * Dated first (earliest first), undated last.
	 *
	 * @param array $items Items.
	 * @return array
	 */
	public static function sort_items( array $items ) {
		usort(
			$items,
			static function ( $a, $b ) {
				if ( $a['date'] === $b['date'] ) {
					return 0;
				}
				if ( null === $a['date'] ) {
					return 1;
				}
				if ( null === $b['date'] ) {
					return -1;
				}
				return strcmp( $a['date'], $b['date'] );
			}
		);
		return $items;
	}

	/**
	 * Build the PDF.
	 *
	 * @return string Bytes.
	 */
	public function render() {
		$labels    = array(
			'scope'    => __( 'Scope + Brief', 'blkrm-portal' ),
			'timeline' => __( 'Timeline', 'blkrm-portal' ),
			'both'     => __( 'Project overview', 'blkrm-portal' ),
		);
		$this->doc = new Document( $this->d['name'] . ' – ' . $labels[ $this->part ] . ' | BLKRM' );
		$this->cover();
		if ( 'timeline' !== $this->part ) {
			$this->text_doc( 'scope', __( 'Scope of work', 'blkrm-portal' ), __( 'Defining the', 'blkrm-portal' ), __( 'Scope of work', 'blkrm-portal' ) );
			$this->text_doc( 'brief', __( 'Creative brief', 'blkrm-portal' ), __( 'The creative', 'blkrm-portal' ), __( 'Brief', 'blkrm-portal' ) );
		}
		if ( 'scope' !== $this->part ) {
			$this->timeline_page();
			$this->items_table();
		}
		$this->footers();
		return $this->doc->output();
	}

	// ---------------------------------------------------------------------
	// Pages.
	// ---------------------------------------------------------------------

	/**
	 * Dark overview cover.
	 */
	private function cover() {
		$doc = $this->doc;
		$d   = $this->d;
		$doc->add_page( self::CHARCOAL );

		$doc->text( self::L, 60, self::up( __( 'Project overview', 'blkrm-portal' ) ), 'bold', 6.5, self::WHITE, 1.6 );
		$doc->text( self::L, 74, sprintf( /* translators: %s: date */ __( 'Exported %s', 'blkrm-portal' ), self::date( $d['today'], 'M j, Y' ) ), 'regular', 7.5, self::ASH );
		$doc->logo( self::R - 58, 44, 58, self::WHITE );

		// Headline: client (light) over project (extrabold) with a yellow full stop.
		$y = 232.0;
		if ( '' !== $d['client'] ) {
			foreach ( $this->lines( self::up( $d['client'] ), 'light', 28, 0.4, 470 ) as $line ) {
				$doc->draw_line( self::L, $y, $line, 28, self::WHITE, 0.4 );
				$y += 32;
			}
		}
		$size  = mb_strlen( $d['name'] ) > 40 ? 26 : 32;
		$lines = $this->lines( self::up( $d['name'] ), 'extrabold', $size, 0, 480 );
		foreach ( $lines as $i => $line ) {
			$y += 2;
			$doc->draw_line( self::L, $y, $line, $size, self::WHITE );
			if ( count( $lines ) - 1 === $i ) {
				$doc->text( self::L + $this->line_width( $line, $size, 0 ), $y, '.', 'extrabold', $size, self::YELLOW );
			}
			$y += $size + 4;
		}

		// Short description: the opening of the brief.
		$intro = self::intro( $d['docs']['brief']['blocks'] ?? array(), 260 );
		if ( '' !== $intro ) {
			$y += 10;
			foreach ( $this->lines( $intro, 'regular', 10.5, 0, 340 ) as $line ) {
				$doc->draw_line( self::L, $y, $line, 10.5, self::MIST );
				$y += 16.5;
			}
		}

		// Details and contents, side by side.
		$y   = max( $y + 34, 470.0 );
		$top = $y;
		foreach (
			array(
				__( 'Client', 'blkrm-portal' )       => $d['client'],
				__( 'Project type', 'blkrm-portal' ) => $d['types'],
				__( 'BLKRM lead', 'blkrm-portal' )   => $d['lead'],
			) as $label => $value
		) {
			if ( '' === (string) $value ) {
				continue;
			}
			$doc->text( self::L, $y, self::up( $label ), 'bold', 6.5, self::ASH, 1.4 );
			$y += 15;
			foreach ( $this->lines( $value, 'regular', 10, 0, 230 ) as $line ) {
				$doc->draw_line( self::L, $y, $line, 10, self::WHITE );
				$y += 14;
			}
			$y += 10;
		}

		$x = 330.0;
		$y = $top;
		$doc->text( $x, $y, self::up( __( 'What’s inside', 'blkrm-portal' ) ), 'bold', 6.5, self::ASH, 1.4 );
		$y     += 16;
		$inside = array();
		if ( 'timeline' !== $this->part ) {
			$inside[] = __( 'Scope of work', 'blkrm-portal' );
			$inside[] = __( 'Creative brief', 'blkrm-portal' );
		}
		if ( 'scope' !== $this->part ) {
			$inside[] = __( 'Project timeline', 'blkrm-portal' );
			$inside[] = __( 'Milestones + to-dos', 'blkrm-portal' );
		}
		foreach ( $inside as $item ) {
			$doc->rect( $x, $y - 6, 5, 5, self::YELLOW );
			$doc->text( $x + 14, $y, $item, 'regular', 10, self::WHITE );
			$y += 18;
		}

		// Bottom strip.
		$sy = 664.0;
		$doc->line( self::L, $sy, self::R, $sy, self::GRAPHITE, 0.8 );
		$cols = array(
			__( 'Started', 'blkrm-portal' )       => $d['start'] ? self::date( $d['start'], 'M j, Y' ) : __( 'Not set', 'blkrm-portal' ),
			__( 'Current stage', 'blkrm-portal' ) => $d['stages'][ $d['stage'] ] ?? '',
			__( 'Due', 'blkrm-portal' )           => $d['due'] ? self::date( $d['due'], 'M j, Y' ) : __( 'Not set', 'blkrm-portal' ),
		);
		$i    = 0;
		foreach ( $cols as $label => $value ) {
			$cx = self::L + $i * 176;
			$doc->text( $cx, $sy + 22, self::up( $label ), 'bold', 6.5, self::ASH, 1.4 );
			$doc->text( $cx, $sy + 40, self::fit( $value, 'bold', 12, 160 ), 'bold', 12, 1 === $i ? self::YELLOW : self::WHITE );
			++$i;
		}
	}

	/**
	 * Scope or brief pages.
	 *
	 * @param string $kind     scope|brief.
	 * @param string $eyebrow  Eyebrow.
	 * @param string $light    Light headline line.
	 * @param string $heavy    Heavy headline line.
	 */
	private function text_doc( $kind, $eyebrow, $light, $heavy ) {
		$doc  = $this->doc;
		$info = $this->d['docs'][ $kind ];
		$y    = $this->page_head( $eyebrow, $light, $heavy );

		// Approval status.
		$colors = array(
			Approvals::APPROVED  => self::INK,
			Approvals::IN_REVIEW => self::YELLOW,
			Approvals::CHANGES   => '#C2410C',
			'draft'              => self::ASH,
		);
		$doc->rect( self::L, $y - 6.5, 7, 7, $colors[ $info['state'] ] ?? self::ASH );
		$w = $doc->text( self::L + 14, $y, self::up( $info['status'] ), 'bold', 7, self::INK, 1.2 );
		if ( '' !== $info['note'] ) {
			$doc->text( self::L + 14 + $w + 8, $y, $info['note'], 'regular', 8.5, self::SLATE );
		}
		$y += 16;
		$doc->line( self::L, $y, self::R, $y, self::LINE, 0.8 );
		$y += 28;

		$this->running = $eyebrow;
		if ( ! $info['blocks'] ) {
			$doc->text( self::L, $y, __( 'BLKRM is still writing this.', 'blkrm-portal' ), 'regular', 10.5, self::SLATE );
			return;
		}

		$size  = 10.5;
		$lh    = 16.5;
		$width = 440.0;
		$prev = '';
		foreach ( $info['blocks'] as $block ) {
			list( $type, $runs ) = $block;
			if ( 'li' === $prev && 'li' !== $type ) {
				$y += 7; // Close the list off.
			}
			$prev = $type;
			if ( 'h' === $type ) {
				$y = $this->room( $y, 40 );
				$y += 6;
				foreach ( $this->doc->wrap( $runs, $width, 12 ) as $line ) {
					$doc->draw_line( self::L, $y, $line, 12, self::INK );
					$y += 17;
				}
				$y += 4;
				continue;
			}
			$indent = 'li' === $type ? 16.0 : 0.0;
			$lines  = $this->doc->wrap( $runs, $width - $indent, $size );
			foreach ( $lines as $i => $line ) {
				$y = $this->room( $y, $lh );
				if ( 0 === $i && 'li' === $type ) {
					$doc->rect( self::L + 1, $y - 6.5, 5, 5, self::YELLOW );
				}
				$doc->draw_line( self::L + $indent, $y, $line, $size, self::BODY, 0, array( 'bold' => self::INK ) );
				$y += $lh;
			}
			$y += 'li' === $type ? 3 : 9;
		}
	}

	/**
	 * Timeline (Gantt) page.
	 */
	private function timeline_page() {
		$doc = $this->doc;
		$d   = $this->d;
		$tl  = $d['timeline'];
		$y   = $this->page_head(
			__( 'Project timeline', 'blkrm-portal' ),
			$d['due'] ? __( 'Working back', 'blkrm-portal' ) : __( 'The plan', 'blkrm-portal' ),
			$d['due'] ? sprintf( /* translators: %s: date like "Dec 4" */ __( 'From %s', 'blkrm-portal' ), self::date( $d['due'], 'M j' ) ) : __( 'So far', 'blkrm-portal' )
		);
		$this->running = __( 'Project timeline', 'blkrm-portal' );

		$bits = array();
		if ( $d['start'] ) {
			$bits[] = sprintf( /* translators: %s: date */ __( 'Started %s', 'blkrm-portal' ), self::date( $d['start'], 'M j, Y' ) );
		}
		if ( $d['due'] ) {
			$bits[] = sprintf( /* translators: %s: date */ __( 'Due %s', 'blkrm-portal' ), self::date( $d['due'], 'M j, Y' ) );
		}
		$bits[] = sprintf( /* translators: %s: stage */ __( 'Now in %s', 'blkrm-portal' ), $d['stages'][ $d['stage'] ] ?? '' );
		$doc->text( self::L, $y, implode( '   ·   ', $bits ), 'regular', 9, self::SLATE );
		$y += 34;

		if ( ! $tl ) {
			$doc->text( self::L, $y, __( 'No dates on the timeline yet.', 'blkrm-portal' ), 'regular', 10.5, self::SLATE );
			$this->items_y = $y + 40;
			return;
		}

		$x0    = 186.0;
		$x1    = self::R;
		$cw    = $x1 - $x0;
		$px    = static function ( $pct ) use ( $x0, $cw ) {
			return $x0 + $cw * $pct / 100;
		};
		$head  = $y;
		$rowh  = 26.0;
		$stage_keys = array_keys( $d['stages'] );
		$current    = array_search( $d['stage'], $stage_keys, true );
		$rows_top   = $head + 26;
		$rows_bot   = $rows_top + ( count( $stage_keys ) + 1 ) * $rowh;

		// Ticks: label above a thick rule, light guides through the rows.
		$n = count( $tl['ticks'] );
		foreach ( $tl['ticks'] as $i => $tick ) {
			$tx   = $px( $tick['left'] );
			$next = $i + 1 < $n ? $px( $tl['ticks'][ $i + 1 ]['left'] ) : $x1;
			$room = $next - $tx;
			if ( 'week' === $tick['unit'] ) {
				$top = (string) ( $i + 1 );
				$sub = self::up( self::date( $tick['date'], 'M j' ) );
			} else {
				$top = self::up( self::date( $tick['date'], 'M' ) );
				$sub = self::date( $tick['date'], 'Y' );
			}
			// Thin out labels when weeks are narrow.
			$every = $room < 22 ? 2 : 1;
			if ( 0 === $i % $every ) {
				$doc->text( $tx + 3, $head + 8, $top, 'bold', 8, self::INK );
				if ( $room * $every >= 30 ) {
					$doc->text( $tx + 3, $head + 17, $sub, 'regular', 6, self::SLATE, 0.3 );
				}
			}
			$doc->line( $tx, $head + 22, $tx, $rows_bot, self::LINE, 0.6 );
		}
		$doc->rect( self::L, $head + 21.5, self::R - self::L, 2.5, self::INK );

		// Stage rows.
		$roman = array( 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII' );
		$ry    = $rows_top;
		foreach ( $stage_keys as $i => $key ) {
			$mid = $ry + $rowh / 2;
			$doc->text( self::L, $mid + 2.5, $roman[ $i ], 'bold', 7, self::SLATE, 0.6 );
			$doc->text( self::L + 22, $mid + 2.5, self::fit( self::up( $d['stages'][ $key ] ), 'bold', 7, 104, 0.9 ), 'bold', 7, self::INK, 0.9 );
			$row = $tl['rows'][ $key ] ?? null;
			if ( $row ) {
				$bx = $px( $row['left'] );
				$bw = max( 3.0, $cw * $row['width'] / 100 );
				$by = $mid - 6;
				if ( false !== $current && ( $i < $current || 'delivered' === $d['stage'] ) ) {
					$doc->rect( $bx, $by, $bw, 12, self::INK );
				} elseif ( $i === $current ) {
					$doc->rect( $bx, $by, $bw, 12, self::YELLOW );
				} else {
					$doc->rect( $bx, $by, $bw, 12, self::WHITE );
					$doc->hatch( $bx, $by, $bw, 12, self::MIST, 4.5, 1.2 );
					$doc->rect( $bx, $by, $bw, 12, null, self::ASH, 0.6, array( 2, 1.5 ) );
				}
			} else {
				$doc->text( $x0 + 4, $mid + 2.5, __( 'No dates yet', 'blkrm-portal' ), 'regular', 7, self::ASH );
			}
			$doc->line( self::L, $ry + $rowh, self::R, $ry + $rowh, self::LINE, 0.5 );
			$ry += $rowh;
		}

		// Milestones row.
		$mid = $ry + $rowh / 2;
		$doc->diamond( self::L + 3, $mid, 3.2, self::YELLOW, self::INK );
		$doc->text( self::L + 22, $mid + 2.5, self::up( __( 'Milestones', 'blkrm-portal' ) ), 'bold', 7, self::INK, 0.9 );
		foreach ( $tl['marks'] as $m ) {
			$doc->diamond( $px( $m['left'] ), $mid, 5, $m['done'] ? self::INK : self::YELLOW, self::INK );
		}

		// Today and due lines, labelled underneath.
		$labels = array();
		if ( null !== $tl['today'] ) {
			$labels[] = array( $px( $tl['today'] ), self::YELLOW, self::up( self::date( $d['today'], 'M j' ) ), __( 'Today', 'blkrm-portal' ) );
		}
		if ( $d['due'] && $d['due'] >= $tl['from'] && $d['due'] < $tl['until'] ) {
			$labels[] = array( $px( 100 * Timeline::diff( $tl['from'], $d['due'] ) / $tl['days'] + 50 / $tl['days'] ), self::INK, self::up( self::date( $d['due'], 'M j' ) ), __( 'Due', 'blkrm-portal' ) );
		}
		$last_end = -1000.0;
		$ly       = $rows_bot + 12;
		foreach ( $labels as $k => $lab ) {
			list( $lx, $color, $date, $caption ) = $lab;
			$doc->line( $lx, $head + 24, $lx, $rows_bot + 4, $color, 1.6 );
			$w     = max( $doc->width( $date, 'bold', 7.5 ), $doc->width( $caption, 'regular', 7 ) );
			$align = $lx + $w + 4 > self::R ? 'right' : 'left';
			$tx    = 'right' === $align ? $lx - 3 : $lx + 3;
			$start = 'right' === $align ? $tx - $w : $tx;
			$yy    = $start < $last_end + 6 ? $ly + 22 : $ly; // Don't let the two labels collide.
			$doc->rect( 'right' === $align ? $lx - 1.6 : $lx - 0.2, $yy - 9, 1.8, 22, $color );
			$doc->text( $tx, $yy - 1, $date, 'bold', 7.5, self::INK, 0.4, $align );
			$doc->text( $tx, $yy + 9, $caption, 'regular', 7, self::SLATE, 0, $align );
			$last_end = $start + $w;
		}

		// Legend.
		$gy = $rows_bot + 60;
		$gx = self::L;
		$doc->rect( $gx, $gy - 7, 16, 7, self::INK );
		$gx += 22 + $doc->text( $gx + 22, $gy, __( 'Done', 'blkrm-portal' ), 'regular', 7.5, self::SLATE ) + 16;
		$doc->rect( $gx, $gy - 7, 16, 7, self::YELLOW );
		$gx += 22 + $doc->text( $gx + 22, $gy, __( 'Current stage', 'blkrm-portal' ), 'regular', 7.5, self::SLATE ) + 16;
		$doc->hatch( $gx, $gy - 7, 16, 7, self::MIST, 3.5, 1 );
		$doc->rect( $gx, $gy - 7, 16, 7, null, self::ASH, 0.6, array( 2, 1.5 ) );
		$gx += 22 + $doc->text( $gx + 22, $gy, __( 'Coming up', 'blkrm-portal' ), 'regular', 7.5, self::SLATE ) + 16;
		$doc->diamond( $gx + 4, $gy - 3.5, 4, self::YELLOW, self::INK );
		$gx += 14 + $doc->text( $gx + 14, $gy, __( 'Milestone', 'blkrm-portal' ), 'regular', 7.5, self::SLATE ) + 16;
		$doc->diamond( $gx + 4, $gy - 3.5, 4, self::INK, self::INK );
		$doc->text( $gx + 14, $gy, __( 'Milestone done', 'blkrm-portal' ), 'regular', 7.5, self::SLATE );

		$this->items_y = $gy + 46;
	}

	/**
	 * Where the key-dates table may start on the timeline page.
	 *
	 * @var float
	 */
	private $items_y = 0.0;

	/**
	 * Milestones + to-dos table.
	 */
	private function items_table() {
		$doc   = $this->doc;
		$items = $this->d['items'];

		// Start under the Gantt when there's room, otherwise on a new page.
		if ( $this->items_y > 0 && $this->items_y + 240 < self::BOTTOM ) { // Header + at least three rows.
			$y = $this->items_y;
			$doc->text( self::L, $y, self::up( __( 'Milestones + to-dos', 'blkrm-portal' ) ), 'bold', 6.5, self::YELLOW, 1.6 );
			$y += 26;
			$doc->text( self::L, $y, self::up( __( 'Key dates', 'blkrm-portal' ) ), 'light', 20, self::INK, 0.3 );
			$y += 23;
			$w  = $doc->text( self::L, $y, self::up( __( '+ Next steps', 'blkrm-portal' ) ), 'extrabold', 22, self::INK );
			$doc->text( self::L + $w, $y, '.', 'extrabold', 22, self::YELLOW );
			$y += 22;
		} else {
			$y = $this->page_head( __( 'Milestones + to-dos', 'blkrm-portal' ), __( 'Key dates', 'blkrm-portal' ), __( '+ Next steps', 'blkrm-portal' ) );
		}
		$this->running = __( 'Milestones + to-dos', 'blkrm-portal' );

		if ( ! $items ) {
			$doc->text( self::L, $y + 8, __( 'Nothing scheduled yet.', 'blkrm-portal' ), 'regular', 10.5, self::SLATE );
			return;
		}

		// The next open item gets the yellow highlight.
		$key = null;
		foreach ( $items as $i => $it ) {
			if ( ! $it['done'] ) {
				$key = $i;
				break;
			}
		}

		$y      = $this->table_head( $y );
		$tx     = self::L + 112;
		$twidth = self::R - $tx - 8;
		foreach ( $items as $i => $it ) {
			$title = $this->lines( $it['title'], 'bold', 9.5, 0, $twidth );
			$h     = 14 + count( $title ) * 13 + 12 + 10;
			if ( $y + $h > self::BOTTOM ) {
				$y = $this->table_head( $this->continued() );
			}
			if ( $i === $key ) {
				$doc->rect( self::L, $y, self::R - self::L, $h, self::YELLOW );
			}
			$base = $y + 18;
			$date = $it['date'] ? self::up( self::date( $it['date'], 'D, M j' ) ) : self::up( __( 'No date', 'blkrm-portal' ) );
			$doc->text( self::L + 8, $base, $date, 'bold', 7.5, $it['done'] ? self::SLATE : self::INK, 0.8 );
			if ( $it['done'] ) {
				$doc->rect( self::L + 92, $base - 7, 7, 7, self::INK );
			} else {
				$doc->rect( self::L + 92, $base - 7, 7, 7, $i === $key ? self::WHITE : self::YELLOW, self::INK, 0.7 );
			}
			foreach ( $title as $line ) {
				$doc->draw_line( $tx, $base, $line, 9.5, $it['done'] ? self::SLATE : self::INK );
				$base += 13;
			}
			$detail = $it['detail'] . ( $it['done'] ? ' · ' . __( 'Done', 'blkrm-portal' ) : '' );
			$doc->text( $tx, $base + 1, self::fit( $detail, 'regular', 8.5, $twidth ), 'regular', 8.5, $i === $key ? self::BODY : self::SLATE );
			$y += $h;
			$doc->line( self::L, $y, self::R, $y, self::LINE, 0.6 );
		}
	}

	/**
	 * Table column header.
	 *
	 * @param float $y Top.
	 * @return float Next y.
	 */
	private function table_head( $y ) {
		$doc = $this->doc;
		$doc->text( self::L + 8, $y + 10, self::up( __( 'Date', 'blkrm-portal' ) ), 'bold', 6.5, self::SLATE, 1.4 );
		$doc->text( self::L + 112, $y + 10, self::up( __( 'What’s happening', 'blkrm-portal' ) ), 'bold', 6.5, self::SLATE, 1.4 );
		$doc->rect( self::L, $y + 17, self::R - self::L, 2, self::INK );
		return $y + 19;
	}

	// ---------------------------------------------------------------------
	// Page furniture.
	// ---------------------------------------------------------------------

	/**
	 * New white page with eyebrow, mark and two-line headline.
	 *
	 * @param string $eyebrow Eyebrow.
	 * @param string $light   Light line.
	 * @param string $heavy   Heavy line.
	 * @return float Y below the headline.
	 */
	private function page_head( $eyebrow, $light, $heavy ) {
		$doc = $this->doc;
		$doc->add_page();
		$doc->text( self::L, 60, self::up( $eyebrow ), 'bold', 6.5, self::YELLOW, 1.6 );
		$doc->text( self::L, 74, self::fit( $this->d['name'], 'regular', 7.5, 360 ), 'regular', 7.5, self::SLATE );
		$doc->logo( self::R - 34, 46, 34, self::INK );
		$doc->text( self::L, 140, self::up( $light ), 'light', 26, self::INK, 0.3 );
		$w = $doc->text( self::L, 170, self::up( $heavy ), 'extrabold', 28, self::INK );
		$doc->text( self::L + $w, 170, '.', 'extrabold', 28, self::YELLOW );
		return 206.0;
	}

	/**
	 * Continue on a new page with a small running header.
	 *
	 * @return float Y to continue at.
	 */
	private function continued() {
		$doc = $this->doc;
		$doc->add_page();
		$doc->text( self::L, 60, self::up( $this->running . ' ' . __( '(continued)', 'blkrm-portal' ) ), 'bold', 6.5, self::YELLOW, 1.6 );
		$doc->text( self::L, 74, self::fit( $this->d['name'], 'regular', 7.5, 360 ), 'regular', 7.5, self::SLATE );
		$doc->logo( self::R - 34, 46, 34, self::INK );
		return 118.0;
	}

	/**
	 * Make sure there's room for $need points, breaking the page if not.
	 *
	 * @param float $y    Current baseline.
	 * @param float $need Height needed.
	 * @return float
	 */
	private function room( $y, $need ) {
		return $y + $need > self::BOTTOM + 12 ? $this->continued() : $y;
	}

	/**
	 * Footer and page number on every page.
	 */
	private function footers() {
		$doc   = $this->doc;
		$count = $doc->page_count();
		for ( $n = 1; $n <= $count; $n++ ) {
			$doc->go_to( $n );
			$dark = 1 === $n;
			$doc->text( self::L, 760, (string) $this->d['footer'], 'bold', 6.5, $dark ? self::ASH : self::SLATE, 1.2 );
			$doc->text( self::R, 760, (string) $n, 'bold', 7.5, $dark ? self::WHITE : self::INK, 0, 'right' );
		}
	}

	// ---------------------------------------------------------------------
	// Helpers.
	// ---------------------------------------------------------------------

	/**
	 * Wrap a plain string.
	 *
	 * @param string $s        Text.
	 * @param string $weight   Weight.
	 * @param float  $size     Size.
	 * @param float  $tracking Tracking.
	 * @param float  $width    Width.
	 * @return array
	 */
	private function lines( $s, $weight, $size, $tracking, $width ) {
		return $this->doc->wrap( array( array( (string) $s, $weight ) ), $width, $size, $tracking );
	}

	/**
	 * Width of a wrapped line.
	 *
	 * @param array $line     Runs.
	 * @param float $size     Size.
	 * @param float $tracking Tracking.
	 * @return float
	 */
	private function line_width( array $line, $size, $tracking ) {
		$w = 0.0;
		foreach ( $line as $run ) {
			$w += $this->doc->width( $run[0], $run[1], $size, $tracking ) + $tracking;
		}
		return $w;
	}

	/**
	 * Shorten text with an ellipsis to fit a width.
	 *
	 * @param string $s        Text.
	 * @param string $weight   Weight.
	 * @param float  $size     Size.
	 * @param float  $width    Width.
	 * @param float  $tracking Tracking.
	 * @return string
	 */
	private static function fit( $s, $weight, $size, $width, $tracking = 0.0 ) {
		$s    = (string) $s;
		$font = Font::get( $weight );
		if ( $font->width( $s, $size, $tracking ) <= $width ) {
			return $s;
		}
		while ( '' !== $s && $font->width( $s . '…', $size, $tracking ) > $width ) {
			$s = mb_substr( $s, 0, -1 );
		}
		return rtrim( $s ) . '…';
	}

	/**
	 * Plain opening of a document, cut at a word boundary.
	 *
	 * @param array $blocks Blocks.
	 * @param int   $max    Max characters.
	 * @return string
	 */
	public static function intro( array $blocks, $max ) {
		$text = '';
		foreach ( $blocks as $block ) {
			if ( 'h' === $block[0] ) {
				continue;
			}
			$text = trim( str_replace( "\n", " ", implode( '', array_map( static function ( $r ) { return $r[0]; }, $block[1] ) ) ) );
			if ( '' !== $text ) {
				break;
			}
		}
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max );
		$sp  = mb_strrpos( $cut, ' ' );
		return rtrim( $sp > $max * 0.6 ? mb_substr( $cut, 0, $sp ) : $cut, ' ,;:—–-' ) . '…';
	}

	/**
	 * Upper-case (multibyte).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function up( $s ) {
		return mb_strtoupper( (string) $s, 'UTF-8' );
	}

	/**
	 * Format a Y-m-d date.
	 *
	 * @param string $ymd    Date.
	 * @param string $format PHP date format.
	 * @return string
	 */
	private static function date( $ymd, $format ) {
		return date_i18n( $format, strtotime( $ymd . ' 12:00:00 UTC' ), true );
	}
}
