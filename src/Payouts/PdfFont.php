<?php
/**
 * Embedded fonts of PDF/A documents (Factur-X/ZUGFeRD credit notes, SET-AC-32).
 *
 * PDF/A requires every font to be embedded with widths that match the font program. The fonts
 * are "Captain Sans" (assets/fonts, a Windows-1252 subset of Liberation Sans 2, metric-compatible
 * with Helvetica; SIL OFL 1.1, see assets/fonts/OFL.txt; built with
 * bin/build-fonts.py). This class reads what the PDF font dictionary needs from the TrueType
 * tables (head, hhea, hmtx, cmap 3/1 format 4, OS/2, post). No WordPress dependency → unit tested.
 *
 * @package WPAffiliateCaptain
 */

namespace WPAffiliateCaptain\Payouts;

defined( 'ABSPATH' ) || exit;

final class PdfFont {

	/** First and last character code written to /Widths (Windows-1252). */
	const FIRST = 32;
	const LAST  = 255;

	/** @var array<string,array> Parsed fonts by style. */
	private static $cache = array();

	/**
	 * Path of a font file.
	 *
	 * @param bool $bold Bold style.
	 * @return string
	 */
	public static function file( $bold ) {
		return dirname( __DIR__, 2 ) . '/assets/fonts/CaptainSans-' . ( $bold ? 'Bold' : 'Regular' ) . '.ttf';
	}

	/**
	 * Font program and metrics of a style.
	 *
	 * @param bool $bold Bold style.
	 * @return array|null name, data (TrueType bytes), widths (code => width in 1/1000 em),
	 *                    bbox, ascent, descent, cap_height, italic_angle, stem_v, flags;
	 *                    null if the font is missing or unreadable.
	 */
	public static function load( $bold ) {
		$key = $bold ? 'bold' : 'regular';
		if ( ! array_key_exists( $key, self::$cache ) ) {
			$data                = is_readable( self::file( $bold ) ) ? (string) file_get_contents( self::file( $bold ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			self::$cache[ $key ] = '' !== $data ? self::parse( $data, $bold ) : null;
		}
		return self::$cache[ $key ];
	}

	/**
	 * Read the metrics of a TrueType font.
	 *
	 * @param string $data TrueType bytes.
	 * @param bool   $bold Bold style (StemV).
	 * @return array|null Null if a needed table is missing or broken.
	 */
	public static function parse( $data, $bold = false ) {
		$tables = array();
		if ( strlen( $data ) < 12 ) {
			return null;
		}
		$count = self::u16( $data, 4 );
		for ( $i = 0; $i < $count; $i++ ) {
			$rec = 12 + 16 * $i;
			if ( $rec + 16 > strlen( $data ) ) {
				return null;
			}
			$tables[ substr( $data, $rec, 4 ) ] = array( self::u32( $data, $rec + 8 ), self::u32( $data, $rec + 12 ) );
		}
		foreach ( array( 'head', 'hhea', 'hmtx', 'cmap', 'OS/2', 'post', 'glyf' ) as $tag ) {
			if ( ! isset( $tables[ $tag ] ) || $tables[ $tag ][0] + $tables[ $tag ][1] > strlen( $data ) ) {
				return null;
			}
		}
		$head  = $tables['head'][0];
		$units = self::u16( $data, $head + 18 );
		if ( $units <= 0 ) {
			return null;
		}
		$scale  = static function ( $v ) use ( $units ) {
			return (int) round( $v * 1000 / $units );
		};
		$bbox   = array( $scale( self::s16( $data, $head + 36 ) ), $scale( self::s16( $data, $head + 38 ) ), $scale( self::s16( $data, $head + 40 ) ), $scale( self::s16( $data, $head + 42 ) ) );
		$hhea   = $tables['hhea'][0];
		$metric = self::u16( $data, $hhea + 34 );
		$os2    = $tables['OS/2'][0];
		$ascent = self::s16( $data, $os2 + 68 );
		$descnt = self::s16( $data, $os2 + 70 );
		$cap    = self::u16( $data, $os2 ) >= 2 ? self::s16( $data, $os2 + 88 ) : $ascent;
		$post   = $tables['post'][0];
		$italic = self::s16( $data, $post + 4 ) + self::u16( $data, $post + 6 ) / 65536;
		$map    = self::cmap( $data, $tables['cmap'][0] );
		if ( null === $map ) {
			return null;
		}
		$hmtx   = $tables['hmtx'][0];
		$advance = static function ( $gid ) use ( $data, $hmtx, $metric ) {
			$gid = min( $gid, $metric - 1 );
			return self::u16( $data, $hmtx + 4 * $gid );
		};
		$widths = array();
		for ( $code = self::FIRST; $code <= self::LAST; $code++ ) {
			$uni             = self::unicode( $code );
			$gid             = null !== $uni && isset( $map[ $uni ] ) ? $map[ $uni ] : 0;
			$widths[ $code ] = $scale( $advance( $gid ) );
		}
		return array(
			'name'         => $bold ? 'CaptainSans-Bold' : 'CaptainSans-Regular',
			'data'         => $data,
			'widths'       => $widths,
			'bbox'         => $bbox,
			'ascent'       => $scale( $ascent ),
			'descent'      => $scale( $descnt ),
			'cap_height'   => $scale( $cap ),
			'italic_angle' => round( $italic, 2 ),
			'stem_v'       => $bold ? 120 : 80,
			// Nonsymbolic (32), plus ForceBold (262144) for the bold style.
			'flags'        => 32 | ( $bold ? 262144 : 0 ),
		);
	}

	/**
	 * Unicode code point of a Windows-1252 code (null for the five undefined codes).
	 *
	 * @param int $code 0-255.
	 * @return int|null
	 */
	public static function unicode( $code ) {
		static $high = array(
			0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021,
			0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152, 0x8E => 0x017D, 0x91 => 0x2018,
			0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC,
			0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A, 0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178,
		);
		$code = (int) $code;
		if ( $code >= 0x80 && $code <= 0x9F ) {
			return isset( $high[ $code ] ) ? $high[ $code ] : null;
		}
		return $code;
	}

	/**
	 * Character → glyph map of the Windows Unicode (3,1) cmap, format 4.
	 *
	 * @param string $data   Font bytes.
	 * @param int    $offset Offset of the cmap table.
	 * @return array<int,int>|null
	 */
	private static function cmap( $data, $offset ) {
		$n   = self::u16( $data, $offset + 2 );
		$sub = null;
		for ( $i = 0; $i < $n; $i++ ) {
			$rec = $offset + 4 + 8 * $i;
			if ( 3 === self::u16( $data, $rec ) && 1 === self::u16( $data, $rec + 2 ) ) {
				$sub = $offset + self::u32( $data, $rec + 4 );
			}
		}
		if ( null === $sub || 4 !== self::u16( $data, $sub ) ) {
			return null;
		}
		$segs   = self::u16( $data, $sub + 6 ) / 2;
		$ends   = $sub + 14;
		$starts = $ends + 2 * $segs + 2;
		$deltas = $starts + 2 * $segs;
		$ranges = $deltas + 2 * $segs;
		$map    = array();
		for ( $s = 0; $s < $segs; $s++ ) {
			$end   = self::u16( $data, $ends + 2 * $s );
			$start = self::u16( $data, $starts + 2 * $s );
			$delta = self::s16( $data, $deltas + 2 * $s );
			$range = self::u16( $data, $ranges + 2 * $s );
			for ( $c = $start; $c <= $end && $c < 0xFFFF; $c++ ) {
				if ( 0 === $range ) {
					$gid = ( $c + $delta ) & 0xFFFF;
				} else {
					$at  = $ranges + 2 * $s + $range + 2 * ( $c - $start );
					$gid = self::u16( $data, $at );
					$gid = 0 !== $gid ? ( $gid + $delta ) & 0xFFFF : 0;
				}
				if ( $gid ) {
					$map[ $c ] = $gid;
				}
			}
		}
		return $map;
	}

	/**
	 * Unsigned 16-bit big-endian value.
	 *
	 * @param string $d Bytes.
	 * @param int    $o Offset.
	 * @return int
	 */
	private static function u16( $d, $o ) {
		$v = unpack( 'n', (string) substr( $d, (int) $o, 2 ) );
		return is_array( $v ) ? (int) $v[1] : 0;
	}

	/**
	 * Signed 16-bit big-endian value.
	 *
	 * @param string $d Bytes.
	 * @param int    $o Offset.
	 * @return int
	 */
	private static function s16( $d, $o ) {
		$v = self::u16( $d, $o );
		return $v >= 0x8000 ? $v - 0x10000 : $v;
	}

	/**
	 * Unsigned 32-bit big-endian value.
	 *
	 * @param string $d Bytes.
	 * @param int    $o Offset.
	 * @return int
	 */
	private static function u32( $d, $o ) {
		$v = unpack( 'N', (string) substr( $d, (int) $o, 4 ) );
		return is_array( $v ) ? (int) $v[1] : 0;
	}
}
