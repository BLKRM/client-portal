<?php
/**
 * One embedded Proxima Nova weight for the PDF writer: measuring,
 * kerning and encoding text as glyph IDs.
 *
 * The font data lives in pdf-assets/font-<weight>.php, built from the
 * design system's OTFs by bin/build-pdf-assets.py.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * Font.
 */
final class Font {

	const WEIGHTS = array( 'light', 'regular', 'bold', 'extrabold' );

	/**
	 * Loaded fonts by weight.
	 *
	 * @var array<string, Font>
	 */
	private static $loaded = array();

	/**
	 * Font data (see the generated files).
	 *
	 * @var array
	 */
	public $data;

	/**
	 * Weight key.
	 *
	 * @var string
	 */
	public $weight;

	/**
	 * Glyph ID => code point, for every glyph drawn (feeds W and ToUnicode).
	 *
	 * @var array<int, int>
	 */
	public $used = array();

	/**
	 * Load a weight.
	 *
	 * @param string $weight light|regular|bold|extrabold.
	 * @return Font
	 */
	public static function get( $weight ) {
		$weight = in_array( $weight, self::WEIGHTS, true ) ? $weight : 'regular';
		if ( ! isset( self::$loaded[ $weight ] ) ) {
			$f         = new self();
			$f->weight = $weight;
			$f->data   = require BLKRM_PORTAL_DIR . 'pdf-assets/font-' . $weight . '.php';
			self::$loaded[ $weight ] = $f;
		}
		return self::$loaded[ $weight ];
	}

	/**
	 * Forget which glyphs were used (start of a new document).
	 */
	public static function reset_usage() {
		foreach ( self::$loaded as $f ) {
			$f->used = array();
		}
	}

	/**
	 * UTF-8 string to code points.
	 *
	 * @param string $s Text.
	 * @return int[]
	 */
	public static function codepoints( $s ) {
		$out = array();
		$len = strlen( $s );
		for ( $i = 0; $i < $len; ) {
			$c = ord( $s[ $i ] );
			if ( $c < 0x80 ) {
				$cp = $c;
				$n  = 1;
			} elseif ( ( $c & 0xE0 ) === 0xC0 && $i + 1 < $len ) {
				$cp = ( ( $c & 0x1F ) << 6 ) | ( ord( $s[ $i + 1 ] ) & 0x3F );
				$n  = 2;
			} elseif ( ( $c & 0xF0 ) === 0xE0 && $i + 2 < $len ) {
				$cp = ( ( $c & 0x0F ) << 12 ) | ( ( ord( $s[ $i + 1 ] ) & 0x3F ) << 6 ) | ( ord( $s[ $i + 2 ] ) & 0x3F );
				$n  = 3;
			} elseif ( ( $c & 0xF8 ) === 0xF0 && $i + 3 < $len ) {
				$cp = ( ( $c & 0x07 ) << 18 ) | ( ( ord( $s[ $i + 1 ] ) & 0x3F ) << 12 ) | ( ( ord( $s[ $i + 2 ] ) & 0x3F ) << 6 ) | ( ord( $s[ $i + 3 ] ) & 0x3F );
				$n  = 4;
			} else {
				$cp = 0xFFFD;
				$n  = 1;
			}
			$out[] = $cp;
			$i    += $n;
		}
		return $out;
	}

	/**
	 * Glyph IDs for a string (missing characters become "?").
	 *
	 * @param string $s Text.
	 * @return array<int, array{0:int,1:int}> [gid, codepoint] pairs.
	 */
	public function glyphs( $s ) {
		$map = $this->data['cmap'];
		$out = array();
		foreach ( self::codepoints( $s ) as $cp ) {
			if ( 0x09 === $cp || 0x2028 === $cp ) {
				$cp = 0x20;
			}
			if ( ! isset( $map[ $cp ] ) ) {
				$cp = 0x3F;
			}
			$out[] = array( $map[ $cp ], $cp );
		}
		return $out;
	}

	/**
	 * Width in points.
	 *
	 * @param string $s        Text.
	 * @param float  $size     Font size.
	 * @param float  $tracking Extra space after each character, in points.
	 * @return float
	 */
	public function width( $s, $size, $tracking = 0.0 ) {
		$g = $this->glyphs( $s );
		if ( ! $g ) {
			return 0.0;
		}
		$w    = $this->data['w'];
		$kern = $this->data['kern'];
		$sum  = 0;
		$prev = null;
		foreach ( $g as $pair ) {
			$sum += $w[ $pair[0] ] ?? 0;
			if ( null !== $prev ) {
				$sum += $kern[ ( $prev << 16 ) | $pair[0] ] ?? 0;
			}
			$prev = $pair[0];
		}
		return $sum * $size / 1000 + $tracking * ( count( $g ) - 1 );
	}

	/**
	 * A TJ array for the string, with kerning, marking glyphs as used.
	 *
	 * @param string $s Text.
	 * @return string e.g. "[<0012>-40<0034>]".
	 */
	public function tj( $s ) {
		$kern = $this->data['kern'];
		$out  = '[<';
		$prev = null;
		foreach ( $this->glyphs( $s ) as $pair ) {
			list( $gid, $cp ) = $pair;
			if ( null !== $prev ) {
				$k = $kern[ ( $prev << 16 ) | $gid ] ?? 0;
				if ( $k ) {
					$out .= '>' . ( -$k ) . '<';
				}
			}
			$out .= sprintf( '%04X', $gid );
			if ( ! isset( $this->used[ $gid ] ) ) {
				$this->used[ $gid ] = $cp;
			}
			$prev = $gid;
		}
		return $out . '>]';
	}
}
