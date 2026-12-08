<?php
/**
 * A small PDF writer for BLKRM exports: US Letter pages, filled and
 * stroked shapes, hatching, the BLKRM mark, and Proxima Nova text with
 * kerning, letter-spacing and word wrap. Coordinates are points from the
 * top-left corner of the page.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * Document.
 */
final class Document {

	const W = 612;
	const H = 792;

	/**
	 * Content stream per page.
	 *
	 * @var string[]
	 */
	private $pages = array();

	/**
	 * Current page index.
	 *
	 * @var int
	 */
	private $cur = -1;

	/**
	 * Title (document properties).
	 *
	 * @var string
	 */
	private $title;

	/**
	 * Start a document.
	 *
	 * @param string $title Title shown in the PDF viewer.
	 */
	public function __construct( $title ) {
		$this->title = (string) $title;
		Font::reset_usage();
	}

	/**
	 * Add a page, optionally filled with a background colour.
	 *
	 * @param string|null $bg Hex colour.
	 * @return int Page number (1-based).
	 */
	public function add_page( $bg = null ) {
		$this->pages[] = '';
		$this->cur     = count( $this->pages ) - 1;
		if ( $bg ) {
			$this->rect( 0, 0, self::W, self::H, $bg );
		}
		return $this->cur + 1;
	}

	/**
	 * Number of pages so far.
	 *
	 * @return int
	 */
	public function page_count() {
		return count( $this->pages );
	}

	/**
	 * Switch the drawing target to an earlier page (for page numbers).
	 *
	 * @param int $n 1-based page number.
	 */
	public function go_to( $n ) {
		$this->cur = max( 0, min( count( $this->pages ) - 1, (int) $n - 1 ) );
	}

	/**
	 * Append raw operators to the current page.
	 *
	 * @param string $ops Operators.
	 */
	private function out( $ops ) {
		$this->pages[ $this->cur ] .= $ops . "\n";
	}

	/**
	 * Hex colour to PDF "r g b".
	 *
	 * @param string $hex e.g. #FDC651.
	 * @return string
	 */
	private static function rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$n = hexdec( substr( $hex . '000000', 0, 6 ) );
		return sprintf( '%.3F %.3F %.3F', ( ( $n >> 16 ) & 255 ) / 255, ( ( $n >> 8 ) & 255 ) / 255, ( $n & 255 ) / 255 );
	}

	/**
	 * Number formatting.
	 *
	 * @param float $v Value.
	 * @return string
	 */
	private static function n( $v ) {
		$s = sprintf( '%.2F', $v );
		return rtrim( rtrim( $s, '0' ), '.' );
	}

	/**
	 * Rectangle.
	 *
	 * @param float       $x      Left.
	 * @param float       $y      Top.
	 * @param float       $w      Width.
	 * @param float       $h      Height.
	 * @param string|null $fill   Fill colour.
	 * @param string|null $stroke Stroke colour.
	 * @param float       $lw     Line width.
	 * @param float[]     $dash   Dash pattern.
	 */
	public function rect( $x, $y, $w, $h, $fill = null, $stroke = null, $lw = 1.0, array $dash = array() ) {
		$ops = 'q ';
		if ( $fill ) {
			$ops .= self::rgb( $fill ) . ' rg ';
		}
		if ( $stroke ) {
			$ops .= self::rgb( $stroke ) . ' RG ' . self::n( $lw ) . ' w ';
			$ops .= '[' . implode( ' ', array_map( array( __CLASS__, 'n' ), $dash ) ) . '] 0 d ';
		}
		$ops .= self::n( $x ) . ' ' . self::n( self::H - $y - $h ) . ' ' . self::n( $w ) . ' ' . self::n( $h ) . ' re ';
		$ops .= $fill && $stroke ? 'B' : ( $fill ? 'f' : 'S' );
		$this->out( $ops . ' Q' );
	}

	/**
	 * Straight line.
	 *
	 * @param float   $x1    From x.
	 * @param float   $y1    From y.
	 * @param float   $x2    To x.
	 * @param float   $y2    To y.
	 * @param string  $color Colour.
	 * @param float   $lw    Width.
	 * @param float[] $dash  Dash pattern.
	 */
	public function line( $x1, $y1, $x2, $y2, $color, $lw = 1.0, array $dash = array() ) {
		$this->out(
			'q ' . self::rgb( $color ) . ' RG ' . self::n( $lw ) . ' w [' . implode( ' ', array_map( array( __CLASS__, 'n' ), $dash ) ) . '] 0 d '
			. self::n( $x1 ) . ' ' . self::n( self::H - $y1 ) . ' m ' . self::n( $x2 ) . ' ' . self::n( self::H - $y2 ) . ' l S Q'
		);
	}

	/**
	 * Diagonal hatching inside a rectangle.
	 *
	 * @param float  $x     Left.
	 * @param float  $y     Top.
	 * @param float  $w     Width.
	 * @param float  $h     Height.
	 * @param string $color Line colour.
	 * @param float  $gap   Distance between lines.
	 * @param float  $lw    Line width.
	 */
	public function hatch( $x, $y, $w, $h, $color, $gap = 5.0, $lw = 1.6 ) {
		$by  = self::H - $y - $h;
		$ops = 'q ' . self::n( $x ) . ' ' . self::n( $by ) . ' ' . self::n( $w ) . ' ' . self::n( $h ) . ' re W n ' . self::rgb( $color ) . ' RG ' . self::n( $lw ) . ' w ';
		for ( $t = -$h; $t < $w; $t += $gap ) {
			$ops .= self::n( $x + $t ) . ' ' . self::n( $by ) . ' m ' . self::n( $x + $t + $h ) . ' ' . self::n( $by + $h ) . ' l ';
		}
		$this->out( $ops . 'S Q' );
	}

	/**
	 * A filled square turned 45° (milestone marker).
	 *
	 * @param float       $cx     Centre x.
	 * @param float       $cy     Centre y.
	 * @param float       $r      Half-diagonal.
	 * @param string      $fill   Fill.
	 * @param string|null $stroke Outline.
	 */
	public function diamond( $cx, $cy, $r, $fill, $stroke = null ) {
		$y   = self::H - $cy;
		$ops = 'q ' . self::rgb( $fill ) . ' rg ';
		if ( $stroke ) {
			$ops .= self::rgb( $stroke ) . ' RG 0.8 w ';
		}
		$ops .= self::n( $cx ) . ' ' . self::n( $y + $r ) . ' m ' . self::n( $cx + $r ) . ' ' . self::n( $y ) . ' l ' . self::n( $cx ) . ' ' . self::n( $y - $r ) . ' l ' . self::n( $cx - $r ) . ' ' . self::n( $y ) . ' l h ' . ( $stroke ? 'B' : 'f' );
		$this->out( $ops . ' Q' );
	}

	/**
	 * The BLKRM condensed mark.
	 *
	 * @param float  $x     Left.
	 * @param float  $y     Top.
	 * @param float  $w     Width.
	 * @param string $color Colour.
	 */
	public function logo( $x, $y, $w, $color ) {
		static $logo = null;
		if ( null === $logo ) {
			$logo = require BLKRM_PORTAL_DIR . 'pdf-assets/logo.php';
		}
		$s = $w / $logo['w'];
		// SVG units are y-down: scale, then flip around the mark's top edge.
		$this->out( 'q ' . self::rgb( $color ) . ' rg ' . self::n( $s ) . ' 0 0 ' . self::n( -$s ) . ' ' . self::n( $x ) . ' ' . self::n( self::H - $y ) . ' cm ' . $logo['ops'] . ' Q' );
		return $logo['h'] * $s;
	}

	/**
	 * Text width.
	 *
	 * @param string $s        Text.
	 * @param string $weight   Weight.
	 * @param float  $size     Size.
	 * @param float  $tracking Letter-spacing in points.
	 * @return float
	 */
	public function width( $s, $weight, $size, $tracking = 0.0 ) {
		return Font::get( $weight )->width( $s, $size, $tracking );
	}

	/**
	 * One line of text at a baseline.
	 *
	 * @param float  $x        Left (or right/centre, see $align).
	 * @param float  $y        Baseline.
	 * @param string $s        Text.
	 * @param string $weight   Weight.
	 * @param float  $size     Size.
	 * @param string $color    Colour.
	 * @param float  $tracking Letter-spacing in points.
	 * @param string $align    left|right|center.
	 * @return float Width drawn.
	 */
	public function text( $x, $y, $s, $weight, $size, $color, $tracking = 0.0, $align = 'left' ) {
		$s = (string) $s;
		if ( '' === $s ) {
			return 0.0;
		}
		$font = Font::get( $weight );
		$w    = $font->width( $s, $size, $tracking );
		if ( 'right' === $align ) {
			$x -= $w;
		} elseif ( 'center' === $align ) {
			$x -= $w / 2;
		}
		$this->out(
			'BT ' . self::rgb( $color ) . ' rg /F' . $font->weight . ' ' . self::n( $size ) . ' Tf ' . self::n( $tracking ) . ' Tc '
			. self::n( $x ) . ' ' . self::n( self::H - $y ) . ' Td ' . $font->tj( $s ) . ' TJ ET'
		);
		return $w;
	}

	/**
	 * Break styled text into lines that fit a width.
	 *
	 * @param array<int, array{0:string,1:string}> $runs     [text, weight] pairs. "\n" starts a new line.
	 * @param float                                $width    Max line width.
	 * @param float                                $size     Size.
	 * @param float                                $tracking Letter-spacing.
	 * @return array<int, array<int, array{0:string,1:string}>> Lines of runs.
	 */
	public function wrap( array $runs, $width, $size, $tracking = 0.0 ) {
		// Words that remember their weight and whether a space comes before them.
		$words   = array();
		$pending = false;
		foreach ( $runs as $run ) {
			$weight = $run[1];
			foreach ( preg_split( '/(\n| +)/u', (string) $run[0], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $p ) {
				if ( "\n" === $p ) {
					$words[] = array( "\n", $weight, false );
					$pending = false;
				} elseif ( '' === trim( $p, ' ' ) ) {
					$pending = true;
				} else {
					$words[] = array( $p, $weight, $pending );
					$pending = false;
				}
			}
		}
		$lines = array();
		$line  = array();
		$lw    = 0.0;
		foreach ( $words as $wd ) {
			if ( "\n" === $wd[0] ) {
				$lines[] = $line;
				$line    = array();
				$lw      = 0.0;
				continue;
			}
			$piece = ( $line && $wd[2] ? ' ' : '' ) . $wd[0];
			$pw    = $this->width( $piece, $wd[1], $size, $tracking ) + ( $line ? $tracking : 0 );
			if ( $line && $lw + $pw > $width ) {
				$lines[] = $line;
				$line    = array();
				$lw      = 0.0;
				$piece   = $wd[0];
				$pw      = $this->width( $piece, $wd[1], $size, $tracking );
			}
			// A single word wider than the line: break it by characters.
			while ( ! $line && $pw > $width && mb_strlen( $piece ) > 1 ) {
				$chars = preg_split( '//u', $piece, -1, PREG_SPLIT_NO_EMPTY );
				$fit   = '';
				foreach ( $chars as $c ) {
					if ( $this->width( $fit . $c, $wd[1], $size, $tracking ) > $width && '' !== $fit ) {
						break;
					}
					$fit .= $c;
				}
				$lines[] = array( array( $fit, $wd[1] ) );
				$piece   = mb_substr( $piece, mb_strlen( $fit ) );
				$pw      = $this->width( $piece, $wd[1], $size, $tracking );
			}
			$n = count( $line );
			if ( $n && $line[ $n - 1 ][1] === $wd[1] ) {
				$line[ $n - 1 ][0] .= $piece;
			} else {
				$line[] = array( $piece, $wd[1] );
			}
			$lw += $pw;
		}
		if ( $line || ! $lines ) {
			$lines[] = $line;
		}
		return $lines;
	}

	/**
	 * Draw one wrapped line of runs.
	 *
	 * @param float  $x        Left.
	 * @param float  $y        Baseline.
	 * @param array  $line     Runs.
	 * @param float  $size     Size.
	 * @param string $color    Colour.
	 * @param float  $tracking Letter-spacing.
	 * @param array  $colors   Optional colour per weight (e.g. bold in black).
	 */
	public function draw_line( $x, $y, array $line, $size, $color, $tracking = 0.0, array $colors = array() ) {
		foreach ( $line as $run ) {
			$x += $this->text( $x, $y, $run[0], $run[1], $size, $colors[ $run[1] ] ?? $color, $tracking ) + $tracking;
		}
	}

	/**
	 * Build the file.
	 *
	 * @return string PDF bytes.
	 */
	public function output() {
		$objs = array();
		$add  = static function ( $body ) use ( &$objs ) {
			$objs[] = $body;
			return count( $objs );
		};
		$stream = static function ( $data, $dict = '' ) {
			$z = gzcompress( $data, 6 );
			return '<< /Filter /FlateDecode /Length ' . strlen( $z ) . ( $dict ? ' ' . $dict : '' ) . " >>\nstream\n" . $z . "\nendstream";
		};

		$catalog = $add( null );
		$pages   = $add( null );

		// Fonts used anywhere in the document.
		$font_refs = array();
		$tag       = 'A';
		foreach ( Font::WEIGHTS as $weight ) {
			$font = Font::get( $weight );
			if ( ! $font->used ) {
				continue;
			}
			$d    = $font->data;
			$name = 'BLKRM' . $tag . '+' . preg_replace( '/[^A-Za-z0-9-]/', '', $d['name'] );
			$tag  = chr( ord( $tag ) + 1 );
			$ttf  = base64_decode( $d['ttf'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$file = $add( $stream( $ttf, '/Length1 ' . strlen( $ttf ) ) );
			$desc = $add(
				'<< /Type /FontDescriptor /FontName /' . $name . ' /Flags 32 /FontBBox [' . implode( ' ', $d['bbox'] ) . '] /ItalicAngle 0'
				. ' /Ascent ' . $d['ascent'] . ' /Descent ' . $d['descent'] . ' /CapHeight ' . $d['cap'] . ' /StemV 80 /FontFile2 ' . $file . ' 0 R >>'
			);
			ksort( $font->used );
			$w = '';
			foreach ( $font->used as $gid => $cp ) {
				$w .= $gid . ' [' . ( $d['w'][ $gid ] ?? 0 ) . '] ';
			}
			$cid    = $add(
				'<< /Type /Font /Subtype /CIDFontType2 /BaseFont /' . $name . ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>'
				. ' /FontDescriptor ' . $desc . ' 0 R /DW 500 /W [' . trim( $w ) . '] /CIDToGIDMap /Identity >>'
			);
			$tounic = $add( $stream( self::to_unicode( $font->used ) ) );
			$type0  = $add( '<< /Type /Font /Subtype /Type0 /BaseFont /' . $name . ' /Encoding /Identity-H /DescendantFonts [' . $cid . ' 0 R] /ToUnicode ' . $tounic . ' 0 R >>' );
			$font_refs[ $weight ] = $type0;
		}
		$res = '<< /Font << ';
		foreach ( $font_refs as $weight => $ref ) {
			$res .= '/F' . $weight . ' ' . $ref . ' 0 R ';
		}
		$res .= '>> >>';
		$res_ref = $add( $res );

		$kids = array();
		foreach ( $this->pages as $content ) {
			$c      = $add( $stream( $content ) );
			$kids[] = $add( '<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] /Resources ' . $res_ref . ' 0 R /Contents ' . $c . ' 0 R >>' );
		}
		$objs[ $pages - 1 ]   = '<< /Type /Pages /Kids [' . implode( ' ', array_map( static function ( $k ) { return $k . ' 0 R'; }, $kids ) ) . '] /Count ' . count( $kids ) . ' >>';
		$objs[ $catalog - 1 ] = '<< /Type /Catalog /Pages ' . $pages . ' 0 R /ViewerPreferences << /DisplayDocTitle true >> >>';
		$info                 = $add( '<< /Title ' . self::pdf_text( $this->title ) . ' /Creator (BLKRM Client Portal) /Producer (BLKRM Client Portal) /CreationDate (D:' . gmdate( 'YmdHis' ) . 'Z) >>' );

		$pdf     = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objs as $i => $body ) {
			$offsets[] = strlen( $pdf );
			$pdf      .= ( $i + 1 ) . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= 'xref' . "\n0 " . ( count( $objs ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $offsets as $o ) {
			$pdf .= sprintf( "%010d 00000 n \n", $o );
		}
		$pdf .= 'trailer << /Size ' . ( count( $objs ) + 1 ) . ' /Root ' . $catalog . ' 0 R /Info ' . $info . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $pdf;
	}

	/**
	 * A string for a PDF dictionary (UTF-16BE with BOM).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function pdf_text( $s ) {
		$hex = 'FEFF';
		foreach ( Font::codepoints( $s ) as $cp ) {
			if ( $cp > 0xFFFF ) {
				$cp -= 0x10000;
				$hex .= sprintf( '%04X%04X', 0xD800 | ( $cp >> 10 ), 0xDC00 | ( $cp & 0x3FF ) );
			} else {
				$hex .= sprintf( '%04X', $cp );
			}
		}
		return '<' . $hex . '>';
	}

	/**
	 * ToUnicode CMap so text can be searched and copied.
	 *
	 * @param array<int, int> $used gid => code point.
	 * @return string
	 */
	private static function to_unicode( array $used ) {
		$out  = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
		$list = array();
		foreach ( $used as $gid => $cp ) {
			if ( $cp <= 0xFFFF ) {
				$list[] = sprintf( '<%04X> <%04X>', $gid, $cp );
			}
		}
		foreach ( array_chunk( $list, 100 ) as $chunk ) {
			$out .= count( $chunk ) . " beginbfchar\n" . implode( "\n", $chunk ) . "\nendbfchar\n";
		}
		return $out . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
	}
}
