<?php
/**
 * SET-AC-32: ZUGFeRD / Factur-X – credit notes, cancellations and correction credit notes issued
 * with the setting "E-invoice in the PDF" embed their e-invoice in a PDF/A-3b file. Included from
 * run.php after r14-g6.php (helpers check(), t() come from there).
 *
 * @package WPAffiliateCaptain
 */

// phpcs:disable
use WPAffiliateCaptain\Affiliates\AffiliateRepository;
use WPAffiliateCaptain\Commissions\Ledger;
use WPAffiliateCaptain\Core\Settings;
use WPAffiliateCaptain\Payouts\Corrections;
use WPAffiliateCaptain\Payouts\EInvoice;
use WPAffiliateCaptain\Payouts\PayoutService;
use WPAffiliateCaptain\Payouts\ProfileRepository;
use WPAffiliateCaptain\Payouts\Statement;

echo "SET-AC-32 ZUGFeRD / Factur-X (PDF/A-3 with embedded e-invoice)\n";
global $wpdb;
$fx32_keep = get_option( 'wpac_settings' );
$fx32_set  = static function ( array $values ) {
	update_option( 'wpac_settings', array_merge( get_option( 'wpac_settings' ), $values ) );
	Settings::flush_cache();
};
$fx32_set( array( 'min_payout_minor' => 1000, 'self_billing' => 1, 'vat_rate' => '19', 'operator_country' => 'DE', 'operator_address' => "Hafen 1\n20457 Hamburg", 'operator_vat_id' => 'DE999999999', 'debtor_name' => 'Segelschule FX GmbH', 'admin_email' => 'buchhaltung@shop.example', 'terminated_open' => 'pay', 'vies_check' => 0, 'maintenance_mode' => 0, 'einvoice_mail' => 'off', 'einvoice_buyer_reference' => '', 'einvoice_pdf' => 'facturx' ) );

$fx32_partner = static function ( $slug ) use ( $wpdb ) {
	$id = AffiliateRepository::create( array( 'name' => 'FX ' . $slug, 'email' => 'fx-' . $slug . '@example.de', 'status' => 'active' ) );
	ProfileRepository::save( $id, array( 'tax_status' => 'business', 'vat_id' => 'DE12345678' . strlen( $slug ), 'legal_name' => 'FX ' . $slug, 'address' => "Kai 5\n24103 Kiel", 'country' => 'DE', 'account_holder' => 'FX ' . $slug, 'iban' => 'DE89370400440532013000' ) );
	$wpdb->query( 'UPDATE ' . t( 'payout_profiles' ) . " SET updated_at = '2020-01-01 00:00:00' WHERE affiliate_id = " . (int) $id );
	return (int) $id;
};
$fx32_earn = static function ( $aff, $order, $net ) {
	$r = wpac_record_sale( array( 'source' => 'test', 'order_id' => (string) $order, 'currency' => 'EUR', 'partner_code' => WPAffiliateCaptain\Codes\CodeRepository::main_code( $aff ), 'items' => array( array( 'item_id' => '1', 'product_id' => 10, 'name' => 'Kurs', 'net_minor' => $net ) ), 'customer' => array( 'user_id' => 0, 'email' => 'kunde-' . $order . '@example.de' ) ) );
	foreach ( (array) $r['commission_ids'] as $cid ) {
		Ledger::transition( (int) $cid, 'approved' );
	}
};
// Embedded file of a PDF (name => XML) and the Factur-X metadata.
$fx32_read = static function ( $pdf ) {
	$out = array(
		'pdfa'  => 0 === strpos( (string) $pdf, '%PDF-1.7' ),
		'name'  => preg_match( '#/Names \[\((factur-x\.xml|xrechnung\.xml)\) \d+ 0 R\]#', (string) $pdf, $m ) ? $m[1] : '',
		'level' => preg_match( '#<fx:ConformanceLevel>([^<]+)</fx:ConformanceLevel>#', (string) $pdf, $l ) ? $l[1] : '',
		'xml'   => '',
	);
	if ( preg_match( '#/Type /EmbeddedFile .*?/Length (\d+) >>\nstream\n#s', (string) $pdf, $e, PREG_OFFSET_CAPTURE ) ) {
		$out['xml'] = (string) gzuncompress( substr( (string) $pdf, $e[0][1] + strlen( $e[0][0] ), (int) $e[1][0] ) );
	}
	return $out;
};

/* 1. Credit note: stored PDF is PDF/A-3 with the XML that is also offered as a file. --------- */
$fx32_a  = $fx32_partner( 'std' );
$fx32_earn( $fx32_a, 'fx32-1', 123456 );
$fx32_p  = PayoutService::create_for_affiliate( $fx32_a, gmdate( 'Y-m-d' ), 'EUR' );
$fx32_po = PayoutService::find( $fx32_p );
$fx32_op = json_decode( (string) $fx32_po->operator_snapshot, true );
$fx32_b  = Statement::stored_bytes( $fx32_po );
$fx32_r  = $fx32_read( $fx32_b );
check(
	'SET-AC-32 credit note: setting, buyer reference and buyer e-mail frozen in the operator snapshot',
	array( 'facturx', '', 'buchhaltung@shop.example' ),
	array( isset( $fx32_op['einvoice_pdf'] ) ? $fx32_op['einvoice_pdf'] : null, isset( $fx32_op['einvoice_buyer_reference'] ) ? $fx32_op['einvoice_buyer_reference'] : null, isset( $fx32_op['einvoice_email'] ) ? $fx32_op['einvoice_email'] : null )
);
check(
	'SET-AC-32 credit note: stored PDF is PDF/A-3 with factur-x.xml (EN 16931) = the separate XML, which passes the business rules',
	array( true, true, 'factur-x.xml', 'EN 16931', true, array() ),
	array( is_string( $fx32_b ), $fx32_r['pdfa'], $fx32_r['name'], $fx32_r['level'], '' !== $fx32_r['xml'] && EInvoice::payout_xml( $fx32_po ) === $fx32_r['xml'], EInvoice::check( $fx32_r['xml'] ) )
);
// Built again later from the stored data – after the settings changed – the document is identical.
$fx32_set( array( 'einvoice_pdf' => 'separate', 'einvoice_buyer_reference' => '04011000-1-2', 'admin_email' => 'neu@shop.example' ) );
check(
	'SET-AC-32 credit note: built again after the settings changed → same bytes (stored hash), separate XML unchanged',
	array( true, true ),
	array( hash_equals( (string) $fx32_po->statement_hash, hash( 'sha256', Statement::build( PayoutService::find( $fx32_p ) ) ) ), EInvoice::payout_xml( PayoutService::find( $fx32_p ) ) === $fx32_r['xml'] )
);

/* 2. Correction credit note of a credit note issued with ZUGFeRD: frozen with the correction. */
$fx32_set( array( 'einvoice_pdf' => 'facturx' ) );
PayoutService::mark_paid( $fx32_p );
$fx32_k  = Corrections::create( $fx32_p, 15000, 'Satz 12 %', 'fx32-k1', (int) $fx32_po->net_minor );
$fx32_kg = Corrections::find( is_wp_error( $fx32_k ) ? 0 : (int) $fx32_k );
$fx32_kp = $fx32_kg ? Corrections::build( $fx32_kg ) : '';
$fx32_kr = $fx32_read( $fx32_kp );
check(
	'SET-AC-32 correction credit note: PDF/A-3 with its own XML (384), same bytes as stored',
	array( true, 'factur-x.xml', true, '384', true ),
	array( $fx32_kr['pdfa'], $fx32_kr['name'], $fx32_kg && EInvoice::correction_xml( $fx32_kg ) === $fx32_kr['xml'], preg_match( '#<ram:TypeCode>(\d+)</ram:TypeCode>#', $fx32_kr['xml'], $fx32_tc ) ? $fx32_tc[1] : '', $fx32_kg && hash_equals( (string) $fx32_kg->hash, hash( 'sha256', $fx32_kp ) ) )
);

/* 3. Cancellation: embeds the 381 XML; XRechnung profile → xrechnung.xml. --------------------- */
add_filter( 'wpac_einvoice_data', $fx32_phone = static function ( $d ) {
	$d['seller']['phone'] = '+49 431 123456';
	return $d;
} );
$fx32_set( array( 'einvoice_buyer_reference' => '04011000-12345-67' ) );
$fx32_d  = $fx32_partner( 'storno' );
$fx32_earn( $fx32_d, 'fx32-3', 80000 );
$fx32_ps = PayoutService::create_for_affiliate( $fx32_d, gmdate( 'Y-m-d' ), 'EUR' );
$fx32_cr = PayoutService::cancel( $fx32_ps, 'Falscher Zeitraum', true );
$fx32_so = PayoutService::find( $fx32_ps );
$fx32_sb = '' !== (string) $fx32_so->storno_file ? Statement::build( $fx32_so, true ) : '';
$fx32_sr = $fx32_read( $fx32_sb );
check(
	'SET-AC-32 cancellation (XRechnung data known): xrechnung.xml, level XRECHNUNG, type 381, frozen Leitweg-ID, same bytes as stored',
	array( true, true, 'xrechnung.xml', 'XRECHNUNG', '381', '04011000-12345-67', true ),
	array( ! is_wp_error( $fx32_cr ), $fx32_sr['pdfa'], $fx32_sr['name'], $fx32_sr['level'], preg_match( '#<ram:TypeCode>(\d+)</ram:TypeCode>#', $fx32_sr['xml'], $fx32_tc ) ? $fx32_tc[1] : '', preg_match( '#<ram:BuyerReference>([^<]+)</ram:BuyerReference>#', $fx32_sr['xml'], $fx32_br ) ? $fx32_br[1] : '', hash_equals( (string) $fx32_so->storno_hash, hash( 'sha256', $fx32_sb ) ) )
);
remove_filter( 'wpac_einvoice_data', $fx32_phone );

/* 4. Without the setting, or without self-billing: ordinary PDF (no embedded file). ----------- */
$fx32_set( array( 'einvoice_pdf' => 'separate', 'einvoice_buyer_reference' => '' ) );
$fx32_e  = $fx32_partner( 'plain' );
$fx32_earn( $fx32_e, 'fx32-4', 50000 );
$fx32_pe = PayoutService::find( PayoutService::create_for_affiliate( $fx32_e, gmdate( 'Y-m-d' ), 'EUR' ) );
$fx32_oe = json_decode( (string) $fx32_pe->operator_snapshot, true );
$fx32_set( array( 'einvoice_pdf' => 'facturx', 'self_billing' => 0 ) );
$fx32_f  = $fx32_partner( 'noself' );
$fx32_earn( $fx32_f, 'fx32-5', 50000 );
$fx32_pf = PayoutService::find( PayoutService::create_for_affiliate( $fx32_f, gmdate( 'Y-m-d' ), 'EUR' ) );
$fx32_of = json_decode( (string) $fx32_pf->operator_snapshot, true );
check(
	'SET-AC-32 setting off / no self-billing: nothing frozen, ordinary PDF 1.4 without embedded file',
	array( false, false, '%PDF-1.4', false, false, '%PDF-1.4', false ),
	array( isset( $fx32_oe['einvoice_pdf'] ), isset( $fx32_oe['einvoice_email'] ), substr( (string) Statement::build( $fx32_pe ), 0, 8 ), false !== strpos( (string) Statement::build( $fx32_pe ), '/EmbeddedFile' ), isset( $fx32_of['einvoice_pdf'] ), substr( (string) Statement::build( $fx32_pf ), 0, 8 ), false !== strpos( (string) Statement::build( $fx32_pf ), '/EmbeddedFile' ) )
);

/* 6. AU-01: the embedded XML is frozen with the document – the partner's e-mail or a filter
 * changing later does not change a rebuild; documents issued before keep being rebuilt and freeze
 * their XML from the original file. ------------------------------------------------------------ */
$fx32_set( array( 'einvoice_pdf' => 'facturx', 'self_billing' => 1, 'einvoice_buyer_reference' => '' ) );
$fx32_lose = static function ( $file ) {
	@unlink( Statement::path( (string) $file ) );
	return ! file_exists( Statement::path( (string) $file ) );
};
$fx32_mail = static function ( $aff, $email ) use ( $wpdb ) {
	$wpdb->update( t( 'affiliates' ), array( 'email' => $email ), array( 'id' => (int) $aff ) );
	AffiliateRepository::clear_cache( (int) $aff );
};
$fx32_snap = static function ( $row ) {
	$s = json_decode( (string) $row->profile_snapshot, true );
	return is_array( $s ) ? $s : array();
};
add_filter( 'wpac_einvoice_data', $fx32_phone );
$fx32_g  = $fx32_partner( 'frozen' );
$fx32_earn( $fx32_g, 'fx32-6', 70000 );
$fx32_pg = PayoutService::find( PayoutService::create_for_affiliate( $fx32_g, gmdate( 'Y-m-d' ), 'EUR' ) );
remove_filter( 'wpac_einvoice_data', $fx32_phone );
$fx32_gb = Statement::stored_bytes( $fx32_pg );
$fx32_gr = $fx32_read( $fx32_gb );
$fx32_mail( $fx32_g, 'fx-neu@example.de' );
add_filter( 'wpac_einvoice_xml', $fx32_xmlf = static function ( $xml ) {
	return str_replace( '</rsm:CrossIndustryInvoice>', '<!-- changed --></rsm:CrossIndustryInvoice>', (string) $xml );
} );
$fx32_lost = $fx32_lose( $fx32_pg->statement_file );
$fx32_gn   = Statement::stored_bytes( PayoutService::find( (int) $fx32_pg->id ) );
check(
	'AU-01 credit note: XML frozen with the document (XRechnung, seller e-mail of issue time); after e-mail change, filter removed and another added, a lost file is rebuilt as the original',
	array( true, 'XRECHNUNG', true, true, true, true, true, 'restored' ),
	array( isset( $fx32_snap( $fx32_pg )['einvoice_xml_credit_note'] ), $fx32_gr['level'], false !== strpos( $fx32_gr['xml'], 'fx-frozen@example.de' ), EInvoice::frozen( $fx32_pg, 'credit_note' ) === $fx32_gr['xml'], $fx32_lost, is_string( $fx32_gn ) && $fx32_gn === $fx32_gb, EInvoice::payout_xml( PayoutService::find( (int) $fx32_pg->id ) ) === $fx32_gr['xml'], (string) $wpdb->get_var( $wpdb->prepare( 'SELECT action FROM ' . t( 'audit' ) . " WHERE object_type = 'payout' AND object_id = %d AND action LIKE 'statement.%%' ORDER BY id DESC LIMIT 1", (int) $fx32_pg->id ) ) === 'statement.restored' ? 'restored' : 'duplicate' )
);
remove_filter( 'wpac_einvoice_xml', $fx32_xmlf );

// Cancellation and correction credit note freeze their own XML; the correction does not copy the
// credit note's.
$fx32_so2 = PayoutService::find( $fx32_ps );
PayoutService::mark_paid( (int) $fx32_pg->id );
$fx32_k2  = Corrections::create( (int) $fx32_pg->id, 50000, 'Satz 12 %', 'fx32-k6', (int) $fx32_pg->net_minor );
$fx32_kg2 = Corrections::find( is_wp_error( $fx32_k2 ) ? 0 : (int) $fx32_k2 );
$fx32_mail( $fx32_d, 'fx-storno-neu@example.de' );
check(
	'AU-01 cancellation (issued while the phone filter was active) and correction: own frozen XML, rebuilt identically after the filter was removed and the e-mail changed',
	array( true, true, true, false, true ),
	array(
		isset( $fx32_snap( $fx32_so2 )['einvoice_xml_cancellation'] ),
		hash_equals( (string) $fx32_so2->storno_hash, hash( 'sha256', Statement::build( $fx32_so2, true ) ) ),
		$fx32_kg2 && isset( $fx32_snap( $fx32_kg2 )['einvoice_xml_correction'] ),
		$fx32_kg2 && isset( $fx32_snap( $fx32_kg2 )['einvoice_xml_credit_note'] ),
		$fx32_kg2 && hash_equals( (string) $fx32_kg2->hash, hash( 'sha256', Corrections::build( Corrections::find( (int) $fx32_k2 ) ) ) ),
	)
);

// Issued before AU-01 (no frozen XML): still rebuilt byte for byte from the stored data; reading
// the original freezes its embedded XML, and from then on an e-mail change no longer matters.
$fx32_h  = $fx32_partner( 'legacy' );
$fx32_earn( $fx32_h, 'fx32-7', 60000 );
$fx32_ph = PayoutService::find( PayoutService::create_for_affiliate( $fx32_h, gmdate( 'Y-m-d' ), 'EUR' ) );
$fx32_hs = $fx32_snap( $fx32_ph );
unset( $fx32_hs['einvoice_xml_credit_note'] );
$wpdb->update( t( 'payouts' ), array( 'profile_snapshot' => wp_json_encode( $fx32_hs ) ), array( 'id' => (int) $fx32_ph->id ) );
$fx32_ph = PayoutService::find( (int) $fx32_ph->id );
$fx32_hb = Statement::build( $fx32_ph );
$fx32_hx = $fx32_read( $fx32_hb )['xml'];
$fx32_h1 = array( null === EInvoice::frozen( $fx32_ph, 'credit_note' ), hash_equals( (string) $fx32_ph->statement_hash, hash( 'sha256', $fx32_hb ) ) );
$fx32_hr = Statement::stored_bytes( $fx32_ph ); // Original read from the store: XML frozen.
$fx32_ph = PayoutService::find( (int) $fx32_ph->id );
$fx32_mail( $fx32_h, 'deleted-' . $fx32_h . '@invalid' );
$fx32_lose( $fx32_ph->statement_file );
check(
	'AU-01 legacy document: rebuilt identically without frozen XML; reading the original freezes the embedded XML; after the e-mail was erased the lost file is rebuilt as the original',
	array( true, true, true, true, true ),
	array( $fx32_h1[0], $fx32_h1[1], $fx32_hr === $fx32_hb, EInvoice::frozen( $fx32_ph, 'credit_note' ) === $fx32_hx, Statement::stored_bytes( $fx32_ph ) === $fx32_hb )
);
check(
	'AU-01 from_pdf(): embedded XML of a written PDF; none for a tampered checksum or a PDF without embedded file',
	array( true, null, null ),
	array( EInvoice::from_pdf( $fx32_hb ) === $fx32_hx, EInvoice::from_pdf( preg_replace( '#/CheckSum <[0-9a-f]{32}>#', '/CheckSum <' . str_repeat( '0', 32 ) . '>', $fx32_hb ) ), EInvoice::from_pdf( (string) Statement::build( $fx32_pe ) ) )
);

/* 5. Settings register: choice with two options, default separate, legal. ------------------- */
$fx32_field = WPAffiliateCaptain\Core\SettingsSchema::field( 'einvoice_pdf' );
check( 'SET-AC-32 setting einvoice_pdf in the register', array( 'choice', 'separate', array( 'separate', 'facturx' ), true ), array( $fx32_field['type'], $fx32_field['default'], $fx32_field['options'], ! empty( $fx32_field['legal'] ) ) );

update_option( 'wpac_settings', $fx32_keep );
Settings::flush_cache();
