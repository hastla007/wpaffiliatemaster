<?php
/**
 * Parts of a PDF/A-3b document with an embedded electronic invoice (Factur-X 1.0 /
 * ZUGFeRD 2.x, SET-AC-32): the sRGB output intent profile and the XMP metadata.
 * No WordPress dependency → unit tested.
 *
 * @package WPAffiliateCaptain
 */

namespace WPAffiliateCaptain\Payouts;

defined( 'ABSPATH' ) || exit;

final class PdfA {

	/** Namespace of the Factur-X/ZUGFeRD XMP extension. */
	const NS_FX = 'urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#';

	/** Output condition of the output intent. */
	const CONDITION = 'sRGB IEC61966-2.1';

	/**
	 * A small ICC v2 display profile of sRGB (D50-adapted primaries, sRGB tone curve with 256
	 * points), built here instead of shipping a binary file.
	 *
	 * @return string
	 */
	public static function srgb_profile() {
		$s15 = static function ( $v ) {
			return pack( 'N', ( (int) round( $v * 65536 ) ) & 0xFFFFFFFF );
		};
		$xyz = static function ( $x, $y, $z ) use ( $s15 ) {
			return 'XYZ ' . "\0\0\0\0" . $s15( $x ) . $s15( $y ) . $s15( $z );
		};
		$curve = '';
		for ( $i = 0; $i < 256; $i++ ) {
			$c      = $i / 255;
			$lin    = $c <= 0.04045 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
			$curve .= pack( 'n', (int) round( $lin * 65535 ) );
		}
		$desc = 'sRGB IEC61966-2.1';
		$tags = array(
			'desc' => 'desc' . "\0\0\0\0" . pack( 'N', strlen( $desc ) + 1 ) . $desc . "\0" . pack( 'NN', 0, 0 ) . pack( 'nC', 0, 0 ) . str_repeat( "\0", 67 ),
			'cprt' => 'text' . "\0\0\0\0" . "No copyright, use freely\0",
			'wtpt' => $xyz( 0.9642, 1.0, 0.8249 ),
			'rXYZ' => $xyz( 0.4361, 0.2225, 0.0139 ),
			'gXYZ' => $xyz( 0.3851, 0.7169, 0.0971 ),
			'bXYZ' => $xyz( 0.1431, 0.0606, 0.7141 ),
			'rTRC' => 'curv' . "\0\0\0\0" . pack( 'N', 256 ) . $curve,
		);
		$order  = array( 'desc', 'cprt', 'wtpt', 'rXYZ', 'gXYZ', 'bXYZ', 'rTRC', 'gTRC', 'bTRC' );
		$offset = 128 + 4 + 12 * count( $order );
		$table  = pack( 'N', count( $order ) );
		$body   = '';
		$placed = array();
		foreach ( $order as $sig ) {
			$data = isset( $tags[ $sig ] ) ? $tags[ $sig ] : $tags['rTRC']; // g/b share the red curve.
			if ( ! isset( $placed[ $data ] ) ) {
				$placed[ $data ] = $offset + strlen( $body );
				$body           .= $data . str_repeat( "\0", ( 4 - strlen( $data ) % 4 ) % 4 );
			}
			$table .= $sig . pack( 'NN', $placed[ $data ], strlen( $data ) );
		}
		$size   = 128 + strlen( $table ) + strlen( $body );
		$header = pack( 'N', $size ) . "\0\0\0\0" . pack( 'N', 0x02100000 ) . 'mntr' . 'RGB ' . 'XYZ '
			. pack( 'nnnnnn', 2026, 1, 1, 0, 0, 0 ) . 'acsp' . 'APPL' . pack( 'N', 0 ) . "\0\0\0\0" . "\0\0\0\0"
			. "\0\0\0\0\0\0\0\0" . pack( 'N', 0 ) . $s15( 0.9642 ) . $s15( 1.0 ) . $s15( 0.8249 ) . "\0\0\0\0";
		$header = str_pad( $header, 128, "\0" );
		return $header . $table . $body;
	}

	/**
	 * XMP metadata of a PDF/A-3b document with an embedded Factur-X/ZUGFeRD invoice. The values
	 * must equal those of the document information dictionary.
	 *
	 * @param array $meta title, author, subject, producer, created (Unix time), file (attachment
	 *                    name), level (Factur-X conformance level: EN 16931 or XRECHNUNG).
	 * @return string
	 */
	public static function xmp( array $meta ) {
		$x = static function ( $text ) {
			return htmlspecialchars( (string) $text, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		};
		$date    = gmdate( 'Y-m-d\TH:i:s', (int) $meta['created'] ) . '+00:00';
		$subject = isset( $meta['subject'] ) && '' !== (string) $meta['subject']
			? '<dc:description><rdf:Alt><rdf:li xml:lang="x-default">' . $x( $meta['subject'] ) . '</rdf:li></rdf:Alt></dc:description>'
			: '';
		$field = static function ( $name, $type, $text ) {
			return '<rdf:li rdf:parseType="Resource"><pdfaProperty:name>' . $name . '</pdfaProperty:name><pdfaProperty:valueType>' . $type . '</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category><pdfaProperty:description>' . $text . '</pdfaProperty:description></rdf:li>';
		};
		return '<?xpacket begin="' . "\xEF\xBB\xBF" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>' . "\n"
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:pdfaid="http://www.aiim.org/pdfa/ns/id/"><pdfaid:part>3</pdfaid:part><pdfaid:conformance>B</pdfaid:conformance></rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:format>application/pdf</dc:format>'
			. '<dc:title><rdf:Alt><rdf:li xml:lang="x-default">' . $x( $meta['title'] ) . '</rdf:li></rdf:Alt></dc:title>'
			. '<dc:creator><rdf:Seq><rdf:li>' . $x( $meta['author'] ) . '</rdf:li></rdf:Seq></dc:creator>' . $subject . '</rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:pdf="http://ns.adobe.com/pdf/1.3/"><pdf:Producer>' . $x( $meta['producer'] ) . '</pdf:Producer></rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/"><xmp:CreateDate>' . $date . '</xmp:CreateDate><xmp:ModifyDate>' . $date . '</xmp:ModifyDate></rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:fx="' . self::NS_FX . '"><fx:DocumentType>INVOICE</fx:DocumentType><fx:DocumentFileName>' . $x( $meta['file'] ) . '</fx:DocumentFileName><fx:Version>1.0</fx:Version><fx:ConformanceLevel>' . $x( $meta['level'] ) . '</fx:ConformanceLevel></rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:pdfaExtension="http://www.aiim.org/pdfa/ns/extension/" xmlns:pdfaSchema="http://www.aiim.org/pdfa/ns/schema#" xmlns:pdfaProperty="http://www.aiim.org/pdfa/ns/property#">'
			. '<pdfaExtension:schemas><rdf:Bag><rdf:li rdf:parseType="Resource"><pdfaSchema:schema>Factur-X PDFA Extension Schema</pdfaSchema:schema><pdfaSchema:namespaceURI>' . self::NS_FX . '</pdfaSchema:namespaceURI><pdfaSchema:prefix>fx</pdfaSchema:prefix>'
			. '<pdfaSchema:property><rdf:Seq>'
			. $field( 'DocumentFileName', 'Text', 'The name of the embedded XML document' )
			. $field( 'DocumentType', 'Text', 'The type of the hybrid document in capital letters, e.g. INVOICE or ORDER' )
			. $field( 'Version', 'Text', 'The actual version of the standard applying to the embedded XML document' )
			. $field( 'ConformanceLevel', 'Text', 'The conformance level of the embedded XML document' )
			. '</rdf:Seq></pdfaSchema:property></rdf:li></rdf:Bag></pdfaExtension:schemas></rdf:Description>'
			. '</rdf:RDF></x:xmpmeta>' . "\n"
			// Padding so the packet can be edited in place, as the XMP specification recommends.
			. str_repeat( str_repeat( ' ', 99 ) . "\n", 20 )
			. '<?xpacket end="w"?>';
	}

	/**
	 * PDF date string (D:YYYYMMDDHHmmSS+00'00') of a Unix time, matching xmp().
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function pdf_date( $time ) {
		return 'D:' . gmdate( 'YmdHis', (int) $time ) . "+00'00'";
	}
}
