<?php
/**
 * Dependency-free unit tests for the pure (WordPress independent) core logic:
 * money math, IBAN, CSV safety, commission rules/calculation, refunds, SEPA XML.
 *
 * Run: php tests/run.php
 *
 * @package WPAffiliateCaptain
 */

// Pure classes only; the guard constant lets files with an ABSPATH check load.
define( 'ABSPATH', __DIR__ . '/' );

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'WPAffiliateCaptain\\';
		if ( 0 === strpos( $class, $prefix ) ) {
			$file = __DIR__ . '/../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require $file;
			}
		}
	}
);

use WPAffiliateCaptain\Commissions\Calculator;
use WPAffiliateCaptain\Commissions\Tiers;
use WPAffiliateCaptain\Payouts\Pdf;
use WPAffiliateCaptain\Payouts\Vat;
use WPAffiliateCaptain\Promotion\Qr;
use WPAffiliateCaptain\Core\Csv;
use WPAffiliateCaptain\Core\Fx;
use WPAffiliateCaptain\Tracking\FraudCheck;
use WPAffiliateCaptain\Tracking\RateLimiter;
use WPAffiliateCaptain\Core\Iban;
use WPAffiliateCaptain\Core\Money;
use WPAffiliateCaptain\Payouts\SepaXml;

$GLOBALS['wpac_failures'] = 0;
$GLOBALS['wpac_count']    = 0;

function check( $name, $expected, $actual ) {
	++$GLOBALS['wpac_count'];
	if ( $expected !== $actual ) {
		++$GLOBALS['wpac_failures'];
		echo "FAIL  {$name}\n      expected: " . var_export( $expected, true ) . "\n      actual:   " . var_export( $actual, true ) . "\n";
	}
}

function throws( $name, callable $fn ) {
	++$GLOBALS['wpac_count'];
	try {
		$fn();
		++$GLOBALS['wpac_failures'];
		echo "FAIL  {$name}: no exception\n";
	} catch ( \Throwable $e ) {
		// Expected.
	}
}

/* Money ---------------------------------------------------------------- */
check( 'decimals EUR', 2, Money::decimals( 'EUR' ) );
check( 'decimals JPY', 0, Money::decimals( 'jpy' ) );
check( 'normalize de', '1234.56', Money::normalize_decimal( '1.234,56' ) );
check( 'normalize en', '1234.56', Money::normalize_decimal( '1,234.56' ) );
check( 'normalize comma', '10.5', Money::normalize_decimal( '10,5' ) );
check( 'normalize invalid', null, Money::normalize_decimal( 'abc' ) );
check( 'normalize negative', '-3.2', Money::normalize_decimal( '-3,2' ) );
check( 'to_minor string', 1999, Money::to_minor( '19.99', 'EUR' ) );
check( 'to_minor float', 1999, Money::to_minor( 19.99, 'EUR' ) );
check( 'to_minor float 0.1+0.2', 30, Money::to_minor( 0.1 + 0.2, 'EUR' ) );
check( 'to_minor half up', 1235, Money::to_minor( '12.345', 'EUR' ) );
check( 'to_minor negative half', -1235, Money::to_minor( '-12.345', 'EUR' ) );
check( 'to_minor JPY', 1500, Money::to_minor( '1500', 'JPY' ) );
check( 'to_minor KWD', 1235, Money::to_minor( '1.2345', 'KWD' ) );
check( 'to_decimal', '12.05', Money::to_decimal( 1205, 'EUR' ) );
check( 'to_decimal small', '0.05', Money::to_decimal( 5, 'EUR' ) );
check( 'to_decimal negative', '-0.50', Money::to_decimal( -50, 'EUR' ) );
check( 'percent 10% of 99.99', 1000, Money::percent_of( 9999, '10' ) );
check( 'percent 12.5% of 80.00', 1000, Money::percent_of( 8000, '12.5' ) );
check( 'percent 7.25% of 33.33', 242, Money::percent_of( 3333, '7.25' ) );
check( 'prorate half', 500, Money::prorate( 1000, 50, 100 ) );
check( 'prorate rounding', 333, Money::prorate( 1000, 1, 3 ) );
check( 'prorate zero whole', 0, Money::prorate( 1000, 1, 0 ) );
check( 'round_div half away from zero', -3, Money::round_div( -5, 2 ) );
check( 'round_div negative below half', -2, Money::round_div( -9, 4 ) );

/* IBAN ----------------------------------------------------------------- */
check( 'iban valid DE', true, Iban::is_valid( 'DE89 3704 0044 0532 0130 00' ) );
check( 'iban valid AT', true, Iban::is_valid( 'AT611904300234573201' ) );
check( 'iban invalid checksum', false, Iban::is_valid( 'DE89370400440532013001' ) );
check( 'iban invalid format', false, Iban::is_valid( '1234' ) );
check( 'iban mask', 'DE •••• •••• 3000', Iban::mask( '3000', 'DE' ) );

/* CSV ------------------------------------------------------------------ */
check( 'csv formula', "'=HYPERLINK(1)", Csv::safe_cell( '=HYPERLINK(1)' ) );
check( 'csv plus', "'+1+1", Csv::safe_cell( '+1+1' ) );
check( 'csv at', "'@SUM", Csv::safe_cell( '@SUM' ) );
check( 'csv negative number kept', '-12.50', Csv::safe_cell( '-12.50' ) );
check( 'csv dash formula', "'-1+2", Csv::safe_cell( '-1+2' ) );
check( 'csv plain', 'abc', Csv::safe_cell( 'abc' ) );
$csv = Csv::build( array( 'a', 'b' ), array( array( '=1', 'x;y' ) ) );
check( 'csv build', "\xEF\xBB\xBFa;b\n'=1;\"x;y\"\n", $csv );

/* Calculator ------------------------------------------------------------ */
$default = array( 'rate_type' => 'percent', 'rate' => '10' );
$item    = array( 'product_id' => 5, 'parent_id' => 0, 'sku' => 'SBF-SEE', 'category_ids' => array( 3 ), 'quantity' => 1, 'net_minor' => 50000 );
$rule    = static function ( $id, $scope, $scope_id, $target, $value, $type, $rate, $prio = 0 ) {
	return array( 'id' => $id, 'scope' => $scope, 'scope_id' => $scope_id, 'target' => $target, 'target_value' => $value, 'rate_type' => $type, 'rate' => $rate, 'priority' => $prio, 'active' => 1 );
};

$r = Calculator::calculate( $item, array(), 7, 0, $default );
check( 'default 10%', 5000, $r['amount_minor'] );
check( 'default rule id', 0, $r['rule_id'] );

$rules = array(
	$rule( 1, 'global', 0, 'all', '', 'percent', '8' ),
	$rule( 2, 'global', 0, 'category', '3', 'percent', '12' ),
	$rule( 3, 'group', 2, 'all', '', 'percent', '15' ),
	$rule( 4, 'affiliate', 7, 'sku', 'SBF-*', 'fixed', '2500' ),
	$rule( 5, 'global', 0, 'sku', 'GROUP-*', 'exclude', '0' ),
);
check( 'global category beats global all', 2, Calculator::calculate( $item, array_slice( $rules, 0, 2 ), 9, 0, $default )['rule_id'] );
check( 'group beats global category', 3, Calculator::calculate( $item, array_slice( $rules, 0, 3 ), 9, 2, $default )['rule_id'] );
$r = Calculator::calculate( $item, $rules, 7, 2, $default );
check( 'affiliate sku wildcard wins', 4, $r['rule_id'] );
check( 'fixed amount', 2500, $r['amount_minor'] );

$group_item = array_merge( $item, array( 'sku' => 'GROUP-10', 'net_minor' => 100000 ) );
$r          = Calculator::calculate( $group_item, $rules, 7, 2, $default );
check( 'exclusion wins over affiliate rule', true, $r['excluded'] );
check( 'excluded amount', 0, $r['amount_minor'] );

$r = Calculator::calculate( array_merge( $item, array( 'quantity' => 3, 'net_minor' => 6000 ) ), array( $rule( 9, 'global', 0, 'all', '', 'fixed', '2500' ) ), 1, 0, $default );
check( 'fixed per unit capped by base', 6000, $r['amount_minor'] );

$r = Calculator::calculate( array_merge( $item, array( 'product_id' => 11, 'parent_id' => 10 ) ), array( $rule( 9, 'global', 0, 'product', '10, 20', 'percent', '20' ) ), 1, 0, $default );
check( 'variation matches parent product', 9, $r['rule_id'] );

$r = Calculator::calculate( $item, array( $rule( 1, 'global', 0, 'all', '', 'percent', '5', 0 ), $rule( 2, 'global', 0, 'all', '', 'percent', '6', 10 ) ), 1, 0, $default );
check( 'priority tiebreak', 2, $r['rule_id'] );

$inactive         = $rule( 1, 'global', 0, 'all', '', 'percent', '50' );
$inactive['active'] = 0;
check( 'inactive ignored', 0, Calculator::calculate( $item, array( $inactive ), 1, 0, $default )['rule_id'] );
check( 'group rule needs group', 0, Calculator::calculate( $item, array( $rule( 3, 'group', 2, 'all', '', 'percent', '15' ) ), 1, 0, $default )['rule_id'] );

/* Refund adjustments ---------------------------------------------------- */
check( 'partial refund 50%', -2500, Calculator::refund_adjustment( 5000, 50000, 0, 25000 ) );
check( 'nothing left', 0, Calculator::refund_adjustment( 5000, 50000, -5000, 10000 ) );
check( 'full reversal remaining', -3000, Calculator::refund_adjustment( 5000, 50000, -2000, 0, true ) );
check( 'refund rounding', -333, Calculator::refund_adjustment( 1000, 3000, 0, 1000 ) );
$sum      = 0;
$refunded = 0;
$steps    = array();
foreach ( array( 1000, 1000, 1000 ) as $part ) {
	$adj      = Calculator::refund_adjustment( 1000, 3000, $sum, $part, false, $refunded );
	$steps[]  = $adj;
	$sum     += $adj;
	$refunded += $part;
}
check( 'three thirds: cumulative rounding', array( -333, -334, -333 ), $steps );
check( 'three thirds sum exactly original', -1000, $sum );
$sum = 0;
$ref = 0;
foreach ( array( 333, 333, 334 ) as $part ) {
	$sum += Calculator::refund_adjustment( 100, 1000, $sum, $part, false, $ref );
	$ref += $part;
}
check( 'no cent left after full refund in parts', -100, $sum );
check( 'refund beyond base capped', -2500, Calculator::refund_adjustment( 5000, 50000, -2500, 40000, false, 25000 ) );

/* SEPA ------------------------------------------------------------------ */
$xml = SepaXml::build(
	array( 'name' => 'Segelschule Müller GmbH', 'iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX' ),
	array(
		array( 'end_to_end_id' => 'AC-2026-00001', 'name' => 'Anna Österreicher', 'iban' => 'AT611904300234573201', 'bic' => '', 'amount_minor' => 12345, 'remittance' => 'Provision AC-2026-00001' ),
		array( 'end_to_end_id' => 'AC-2026-00002', 'name' => 'Ben', 'iban' => 'DE89370400440532013000', 'bic' => '', 'amount_minor' => 5000, 'remittance' => 'Provision AC-2026-00002' ),
	),
	'ACSEPA20261111',
	'2026-11-12',
	'2026-11-11T10:00:00'
);
$doc = new DOMDocument();
check( 'sepa well-formed', true, $doc->loadXML( $xml ) );
$xp = new DOMXPath( $doc );
$xp->registerNamespace( 'p', 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.03' );
check( 'sepa ctrl sum', '173.45', $xp->evaluate( 'string(//p:GrpHdr/p:CtrlSum)' ) );
check( 'sepa nb tx', '2', $xp->evaluate( 'string(//p:GrpHdr/p:NbOfTxs)' ) );
check( 'sepa transliteration', 'Anna Oesterreicher', $xp->evaluate( 'string(//p:CdtTrfTxInf[1]/p:Cdtr/p:Nm)' ) );
check( 'sepa amount', '123.45', $xp->evaluate( 'string(//p:CdtTrfTxInf[1]/p:Amt/p:InstdAmt)' ) );
check( 'sepa currency attr', 'EUR', $xp->evaluate( 'string(//p:CdtTrfTxInf[1]/p:Amt/p:InstdAmt/@Ccy)' ) );
check( 'sepa debtor name', 'Segelschule Mueller GmbH', $xp->evaluate( 'string(//p:Dbtr/p:Nm)' ) );
throws( 'sepa rejects invalid creditor iban', static function () {
	SepaXml::build( array( 'name' => 'X', 'iban' => 'DE89370400440532013000', 'bic' => '' ), array( array( 'end_to_end_id' => '1', 'name' => 'A', 'iban' => 'DE00123', 'bic' => '', 'amount_minor' => 1, 'remittance' => '' ) ), 'M', '2026-01-01' );
} );
throws( 'sepa rejects non-positive amount', static function () {
	SepaXml::build( array( 'name' => 'X', 'iban' => 'DE89370400440532013000', 'bic' => '' ), array( array( 'end_to_end_id' => '1', 'name' => 'A', 'iban' => 'DE89370400440532013000', 'bic' => '', 'amount_minor' => -5, 'remittance' => '' ) ), 'M', '2026-01-01' );
} );

/* Tag rules -------------------------------------------------------------- */
$tag_item = array_merge( $item, array( 'tag_ids' => array( 42 ) ) );
$r        = Calculator::calculate( $tag_item, array( $rule( 1, 'global', 0, 'all', '', 'percent', '5' ), $rule( 2, 'global', 0, 'tag', '41,42', 'percent', '9' ) ), 1, 0, $default );
check( 'tag rule beats all', 2, $r['rule_id'] );
check( 'tag rule amount', 4500, $r['amount_minor'] );
check( 'tag rule needs tag', 1, Calculator::calculate( $item, array( $rule( 1, 'global', 0, 'all', '', 'percent', '5' ), $rule( 2, 'global', 0, 'tag', '42', 'percent', '9' ) ), 1, 0, $default )['rule_id'] );
check( 'tag exclusion', true, Calculator::calculate( $tag_item, array( $rule( 3, 'global', 0, 'tag', '42', 'exclude', '0' ) ), 1, 0, $default )['excluded'] );

/* Monthly tiers ---------------------------------------------------------- */
$steps = Tiers::parse_steps( "5000:3\n1000:2", 'revenue', 'EUR' );
check( 'tiers parse sorted', array( array( 'threshold' => 100000, 'rate' => '2' ), array( 'threshold' => 500000, 'rate' => '3' ) ), $steps );
check( 'tiers parse invalid', null, Tiers::parse_steps( 'abc', 'revenue', 'EUR' ) );
check( 'tiers parse rate > 100', null, Tiers::parse_steps( '10:150', 'revenue', 'EUR' ) );
$orders = array( array( 'revenue' => 300000 ), array( 'revenue' => 400000 ) ); // 7.000 €.
$r      = Tiers::bonus( $orders, $steps, 'revenue', 'retroactive' );
check( 'retroactive: 3% of 7000', 21000, $r['amount'] );
$r = Tiers::bonus( $orders, $steps, 'revenue', 'marginal' );
// 2% of (5000-1000) + 3% of (7000-5000) = 80 + 60 = 140 €.
check( 'marginal revenue bands', 14000, $r['amount'] );
check( 'below first step', 0, Tiers::bonus( array( array( 'revenue' => 50000 ) ), $steps, 'revenue', 'marginal' )['amount'] );
$ostep  = Tiers::parse_steps( "3:1\n5:2", 'orders', 'EUR' );
$orders = array_fill( 0, 6, array( 'revenue' => 10000 ) );
// Orders 3,4 → 1 %, orders 5,6 → 2 %: 2*100 + 2*200 = 600.
check( 'marginal orders', 600, Tiers::bonus( $orders, $ostep, 'orders', 'marginal' )['amount'] );
check( 'retroactive orders', 1200, Tiers::bonus( $orders, $ostep, 'orders', 'retroactive' )['amount'] );
$orders[1]['revenue'] = 0; // Fully refunded order does not count.
check( 'refunded order not counted', 5, Tiers::bonus( $orders, $ostep, 'orders', 'retroactive' )['orders'] );

/* PDF -------------------------------------------------------------------- */
$pdf = new Pdf( array( 'title' => 'Test', 'created' => 0 ) );
$pdf->text( 50, 50, 'Größe (1) \\ 12,00 €' );
$pdf->add_page();
$out = $pdf->output();
check( 'pdf header', '%PDF-1.4', substr( $out, 0, 8 ) );
check( 'pdf eof', "%%EOF\n", substr( $out, -6 ) );
check( 'pdf escaping + winansi', true, false !== strpos( $out, '(Gr' . "\xF6\xDF" . 'e \\(1\\) \\\\ 12,00 ' . "\x80" . ')' ) );
check( 'pdf page count', true, false !== strpos( $out, '/Count 2' ) );
preg_match( '/startxref\n(\d+)/', $out, $m );
check( 'pdf xref offset', 'xref', substr( $out, (int) $m[1], 4 ) );
check( 'pdf wrap', array( 'aaaa bbbb', 'cccc' ), Pdf::wrap( 'aaaa bbbb cccc', 50, 10 ) );

/* QR (structure; decoding is verified with tests/qr_decode_check.py) ------ */
$q = Qr::matrix( 'https://example.com/?partner=ANNA' );
check( 'qr version 3 size', 29, count( $q ) );
$finder = static function ( $m, $x0, $y0 ) {
	$ok = true;
	for ( $i = 0; $i < 7; $i++ ) {
		$ok = $ok && $m[ $y0 ][ $x0 + $i ] && $m[ $y0 + 6 ][ $x0 + $i ] && $m[ $y0 + $i ][ $x0 ] && $m[ $y0 + $i ][ $x0 + 6 ];
	}
	return $ok && $m[ $y0 + 3 ][ $x0 + 3 ] && ! $m[ $y0 + 1 ][ $x0 + 1 ];
};
check( 'qr finder top-left', true, $finder( $q, 0, 0 ) );
check( 'qr finder top-right', true, $finder( $q, 22, 0 ) );
check( 'qr finder bottom-left', true, $finder( $q, 0, 22 ) );
check( 'qr v10 for 213 bytes', 57, count( Qr::matrix( str_repeat( 'x', 213 ) ) ) );
throws( 'qr too long', static function () {
	Qr::matrix( str_repeat( 'x', 214 ) );
} );
check( 'qr svg', 0, strpos( Qr::svg( 'A' ), '<svg' ) );

/* Multi-currency -------------------------------------------------------- */
$rates = Fx::parse( "usd = 0,92\nCHF:1.05\nbad line\nJPY=0.0062" );
check( 'fx parse', array( 'USD' => '0.92', 'CHF' => '1.05', 'JPY' => '0.0062' ), $rates );
check( 'fx same currency', 1234, Fx::to_program( 1234, 'EUR', 'EUR', $rates ) );
check( 'fx usd→eur', 9200, Fx::to_program( 10000, 'USD', 'EUR', $rates ) );
check( 'fx jpy (0 decimals)→eur', 620, Fx::to_program( 1000, 'JPY', 'EUR', $rates ) );
check( 'fx unknown currency', null, Fx::to_program( 100, 'GBP', 'EUR', $rates ) );
check( 'fx min payout in usd', 5435, Fx::from_program( 5000, 'USD', 'EUR', $rates ) );
check( 'fx min payout in jpy', 8065, Fx::from_program( 5000, 'JPY', 'EUR', $rates ) );

/* Fraud: e-mail domains -------------------------------------------------- */
check( 'disposable domain', true, FraudCheck::domain_blocked( 'x@Mailinator.com' ) );
check( 'subdomain of blocked', true, FraudCheck::domain_blocked( 'x@mx.yopmail.com' ) );
check( 'custom blocked', true, FraudCheck::domain_blocked( 'a@spam.example', array( 'spam.example' ) ) );
check( 'normal domain', false, FraudCheck::domain_blocked( 'kunde@segelschule.de' ) );
check( 'no false suffix match', false, FraudCheck::domain_blocked( 'a@notmailinator.com' ) );

/* SEPA execution date ---------------------------------------------------- */
check( 'easter 2026', '2026-04-05', gmdate( 'Y-m-d', SepaXml::easter( 2026 ) ) );
check( 'easter 2027', '2027-03-28', gmdate( 'Y-m-d', SepaXml::easter( 2027 ) ) );
check( 'friday → monday', '2026-11-16', SepaXml::next_business_day( gmmktime( 10, 0, 0, 11, 13, 2026 ) ) );
check( 'thursday before good friday → easter tuesday', '2026-04-07', SepaXml::next_business_day( gmmktime( 10, 0, 0, 4, 2, 2026 ) ) );
check( 'christmas eve → 28 dec', '2026-12-28', SepaXml::next_business_day( gmmktime( 10, 0, 0, 12, 24, 2026 ) ) );
check( 'normal weekday', '2026-11-12', SepaXml::next_business_day( gmmktime( 10, 0, 0, 11, 11, 2026 ) ) );
// P2-15: day, weekday and holidays of the site's time zone, not UTC (just after midnight in Berlin).
$p215_berlin = new DateTimeZone( 'Europe/Berlin' );
check( 'P2-15 Berlin 24.12. 00:30 (23.12. in UTC) → 28.12.', '2026-12-28', SepaXml::next_business_day( gmmktime( 23, 30, 0, 12, 23, 2026 ), $p215_berlin ) );
check( 'P2-15 Berlin 31.12. 00:30 (30.12. in UTC) → 04.01.', '2027-01-04', SepaXml::next_business_day( gmmktime( 23, 30, 0, 12, 30, 2026 ), $p215_berlin ) );
check( 'P2-15 Berlin Saturday 00:30 (Friday in UTC) → Monday', '2026-11-16', SepaXml::next_business_day( gmmktime( 23, 30, 0, 11, 13, 2026 ), $p215_berlin ) );
check( 'P2-15 Berlin 23.12. 23:30 (22:30 in UTC) → 24.12.', '2026-12-24', SepaXml::next_business_day( gmmktime( 22, 30, 0, 12, 23, 2026 ), $p215_berlin ) );
check( 'P2-15 New York Friday 22:00 (Saturday in UTC) → Monday', '2026-11-16', SepaXml::next_business_day( gmmktime( 3, 0, 0, 11, 14, 2026 ), new DateTimeZone( 'America/New_York' ) ) );
check( 'P2-15 New York Thursday 22:00 before Good Friday (Friday in UTC) → Easter Tuesday', '2026-04-07', SepaXml::next_business_day( gmmktime( 2, 0, 0, 4, 3, 2026 ), new DateTimeZone( 'America/New_York' ) ) );

/* Client IP / proxies ----------------------------------------------------- */
$cf = array( '173.245.48.0/20', '2400:cb00::/32' );
check( 'no proxy: remote addr', '203.0.113.5', RateLimiter::client_ip( array( 'REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4' ), array() ) );
check( 'untrusted peer: XFF ignored', '203.0.113.5', RateLimiter::client_ip( array( 'REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4' ), $cf ) );
check( 'trusted CF: CF-Connecting-IP when enabled', '198.51.100.7', RateLimiter::client_ip( array( 'REMOTE_ADDR' => '173.245.50.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7' ), $cf, array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR' ) ) );
check( 'trusted: right-most untrusted XFF hop', '198.51.100.9', RateLimiter::client_ip( array( 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.9, 10.0.0.2' ), array( '10.0.0.0/8' ) ) );
check( 'cidr v4', true, RateLimiter::in_cidr( '173.245.63.255', '173.245.48.0/20' ) );
check( 'cidr v4 outside', false, RateLimiter::in_cidr( '173.245.64.0', '173.245.48.0/20' ) );
check( 'cidr v6', true, RateLimiter::in_cidr( '2400:cb00:2049::1', '2400:cb00::/32' ) );
check( 'cidr mixed families', false, RateLimiter::in_cidr( '10.0.0.1', '2400:cb00::/32' ) );
check( 'ipv6 /64 bucket', '2001:db8:1:2::/64', RateLimiter::bucket_ip( '2001:db8:1:2:aaaa:bbbb:cccc:dddd' ) );
check( 'ipv4 bucket unchanged', '203.0.113.5', RateLimiter::bucket_ip( '203.0.113.5' ) );

/* VAT treatment of credit notes ------------------------------------------- */
check( 'vat domestic business', array( 'mode' => 'standard', 'rate' => '19' ), Vat::treatment( 'business', 'de', 'DE', '19' ) );
check( 'vat business without country = domestic', 'standard', Vat::treatment( 'business', '', 'DE', '19' )['mode'] );
check( 'vat foreign business', array( 'mode' => 'reverse_charge', 'rate' => '0' ), Vat::treatment( 'business', 'AT', 'DE', '19' ) );
check( 'vat small business', array( 'mode' => 'small_business', 'rate' => '0' ), Vat::treatment( 'small_business', 'DE', 'DE', '19' ) );
check( 'vat foreign small business = reverse charge', 'reverse_charge', Vat::treatment( 'small_business', 'AT', 'DE', '19' )['mode'] );
check( 'vat private', 'private', Vat::treatment( 'private', 'DE', 'DE', '19' )['mode'] );
check( 'vat amount 19 % of 100,00', 1900, Vat::amount( 10000, '19' ) );
check( 'vat amount rounding', 2, Vat::amount( 13, '19' ) );
check( 'vat amount zero rate', 0, Vat::amount( 10000, '0' ) );

/* ZE: CSV partner import (parsing only) and SEPA prerequisites ------------- */
$ze = \WPAffiliateCaptain\Migration\PartnerImport::parse( "\xEF\xBB\xBFName;E-Mail;Website;Status;Codes;Rate;Rate Type;Group;Foo\nAnna;anna@example.com;anna.example;active;ANNA10 ANNA-2;12,5;percent;Influencer;x\n\n\"Bob, Jr.\";bob@example.com;;inactive;;5,00 €;;;\n" );
check( 'ZE import: header aliases, BOM and ";" detected', array( 'name', 'email', 'website', 'status', 'codes', 'rate', 'rate_type', 'group' ), $ze['fields'] );
check( 'ZE import: unknown columns reported', array( 'Foo' ), $ze['unknown'] );
check( 'ZE import: rows keyed by file line, empty lines skipped', array( 2, 4 ), array_keys( $ze['rows'] ) );
check( 'ZE import: quoted cell', 'Bob, Jr.', $ze['rows'][4]['name'] );
$ze = \WPAffiliateCaptain\Migration\PartnerImport::parse( "affiliate_id,first_name,last_name,payment_email,status,rate,rate_type\n7,Kim,Kunde,kim@example.com,active,20,percentage\n" );
$ze_row = $ze['rows'][2];
ksort( $ze_row );
check( 'ZE import: AffiliateWP-style columns (first/last name, payment e-mail, "," separator)', array( 'email' => 'kim@example.com', 'name' => 'Kim Kunde', 'rate' => '20', 'rate_type' => 'percentage', 'status' => 'active' ), $ze_row );
check( 'ZE import: file without e-mail column refused', 'no_email_column', \WPAffiliateCaptain\Migration\PartnerImport::parse( "name;website\nA;b\n" )['error'] );
check( 'ZE import: empty file', 'empty', \WPAffiliateCaptain\Migration\PartnerImport::parse( '' )['error'] );
check( 'ZE import: formula protection of an export is removed', '=SUM', \WPAffiliateCaptain\Migration\PartnerImport::parse( "email;name\na@b.de;'=SUM\n" )['rows'][2]['name'] );
check( 'ZE import: codes split', array( 'A1B', 'C2D', 'E3F' ), \WPAffiliateCaptain\Migration\PartnerImport::split_codes( 'A1B, C2D|E3F  A1B' ) );
check( 'ZE import: percent rate', array( 'percent', '12.5' ), \WPAffiliateCaptain\Migration\PartnerImport::parse_rate( '12,5 %' ) );
check( 'ZE import: fixed rate by currency sign', array( 'fixed', '5.00' ), \WPAffiliateCaptain\Migration\PartnerImport::parse_rate( '5,00 €' ) );
check( 'ZE import: fixed rate by type (AffiliateWP "flat")', array( 'fixed', '7' ), \WPAffiliateCaptain\Migration\PartnerImport::parse_rate( '7', 'flat' ) );
check( 'ZE import: empty rate = no rule', array(), \WPAffiliateCaptain\Migration\PartnerImport::parse_rate( '' ) );
check( 'ZE import: percent over 100 refused', null, \WPAffiliateCaptain\Migration\PartnerImport::parse_rate( '120' ) );
check( 'ZE import: unknown rate type refused', null, \WPAffiliateCaptain\Migration\PartnerImport::parse_rate( '10', 'tiered' ) );
check( 'ZE SEPA: ext-dom available in the test run', true, SepaXml::dom_available() );

// A2: the free core plugin never contains license checks, gated features or its own updater
// (WordPress.org guidelines 5 and 8). Those belong to the separate premium add-on.
$wpac_guard_patterns = array(
	'LicenseClient'                          => '/LicenseClient/',
	'license server route wplc/v1'           => '#wplc/v1#',
	'wplc_ prefix'                           => '/\bwplc_/i',
	'Update URI header'                      => '/Update URI\s*:/i',
	'pre_set_site_transient_update_plugins'  => '/pre_set_site_transient_update_plugins/',
	'site_transient_update_plugins filter'   => '/[\'"]site_transient_update_plugins[\'"]/',
	'plugins_api filter'                     => '/[\'"]plugins_api[\'"]/',
	'entitlement checks'                     => '/allows_entitlement|entitlement/i',
	'license key handling'                   => '/license_key|licence_key/i',
);
$wpac_guard_files = array( 'affiliate-captain.php', 'uninstall.php' );
foreach ( array( 'src', 'assets', 'blocks', 'tools' ) as $wpac_guard_dir ) {
	$wpac_it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/' . $wpac_guard_dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $wpac_it as $wpac_f ) {
		if ( preg_match( '/\.(php|js|json)$/', $wpac_f->getFilename() ) ) {
			$wpac_guard_files[] = substr( $wpac_f->getPathname(), strlen( dirname( __DIR__ ) ) + 1 );
		}
	}
}
// P6-10: any mention of a licence (is_licensed(), wpac_pro_license_status …) and any "pro" switch
// (is_pro, pro_active) – only the GPL lines of the plugin header and licence notices are allowed.
$wpac_guard_patterns['pro switch (is_pro / pro_active)'] = '/\bis_pro(?:_|\b)|pro_active/i';
$wpac_guard_scan = static function ( $src ) use ( $wpac_guard_patterns ) {
	$labels = array();
	foreach ( $wpac_guard_patterns as $label => $re ) {
		if ( preg_match( $re, $src ) ) {
			$labels[] = $label;
		}
	}
	foreach ( preg_split( '/\R/', (string) $src ) as $line ) {
		if ( preg_match( '/licen[cs]e/i', $line ) && ! preg_match( '/^\s*(?:\*|\/\/|#)?\s*License(?: URI)?\s*:|GPL|GNU General Public|gnu\.org\/licenses/i', $line ) ) {
			$labels[] = 'licence mention: ' . trim( substr( $line, 0, 80 ) );
		}
	}
	return array_values( array_unique( $labels ) );
};
$wpac_guard_hits = array();
foreach ( $wpac_guard_files as $wpac_f ) {
	foreach ( $wpac_guard_scan( (string) file_get_contents( dirname( __DIR__ ) . '/' . $wpac_f ) ) as $wpac_label ) {
		$wpac_guard_hits[] = $wpac_f . ': ' . $wpac_label;
	}
}
check( 'A2 core plugin contains no license client, gating or own updater (' . count( $wpac_guard_files ) . ' files)', array(), $wpac_guard_hits );
check(
	'P6-10 A2 guard catches a probe with is_licensed(), the licence status option and pro_active(); the GPL header passes',
	array( 3, array() ),
	array(
		count( $wpac_guard_scan( "<?php\nif ( is_licensed() ) {}\n\$s = get_option( 'wpac_pro_license_status' );\nif ( pro_active() ) {}\n" ) ),
		$wpac_guard_scan( "<?php\n/**\n * License:           GPL-2.0-or-later\n * License URI:       https://www.gnu.org/licenses/gpl-2.0.html\n */\n" ),
	)
);

// D13 (owner decision of 16 Nov 2026) and AFF-WF-08 (closed 23 Nov 2026, AC-3): the core has no
// workflow interface of its own – no envelope, no workflow read functions (suite spec R-4.4/R-4.5);
// a consumer uses the domain actions of docs/CONTRACT.md and the read API. This scan stays active
// for good and fails when the action, the read function, their classes or their document reappear
// in the shipped files. The domain actions (wpac_commission_created etc.) are not affected.
$d13_root = dirname( __DIR__ );
$d13_todo = is_readable( $d13_root . '/TODO.md' ) ? (string) file_get_contents( $d13_root . '/TODO.md' ) : '';
if ( '' !== $d13_todo ) {
	check( 'D13 TODO.md keeps task AFF-WF-08 (decision: no workflow interface in the core)', 1, preg_match( '/^\s*- \[[ x]\] \*\*AFF-WF-08\b/mu', $d13_todo ) );
}
{
	$d13_patterns = array(
		'wpac_workflow_event'            => '/wpac_workflow_event/',
		'wpac_workflow_read'             => '/wpac_workflow_read/',
		'WorkflowEvents/WorkflowRead'    => '/\bWorkflow(Events|Read)\b/',
		'docs/WORKFLOW-PROVIDER.md'      => '/WORKFLOW-PROVIDER/',
	);
	$d13_hits     = array();
	foreach ( array_merge( $wpac_guard_files, array( 'docs/CONTRACT.md', 'docs/HANDBOOK.md', 'languages/affiliate-captain.pot' ) ) as $d13_f ) {
		$d13_src = (string) file_get_contents( $d13_root . '/' . $d13_f );
		foreach ( $d13_patterns as $d13_label => $d13_re ) {
			if ( preg_match( $d13_re, $d13_src ) ) {
				$d13_hits[] = $d13_f . ': ' . $d13_label;
			}
		}
	}
	foreach ( array( 'docs/WORKFLOW-PROVIDER.md', 'src/Core/WorkflowEvents.php', 'src/Core/WorkflowRead.php' ) as $d13_f ) {
		if ( file_exists( $d13_root . '/' . $d13_f ) ) {
			$d13_hits[] = $d13_f . ': file exists';
		}
	}
	check( 'D13 no workflow interface in the core (permanent since AFF-WF-08) (' . ( count( $wpac_guard_files ) + 3 ) . ' files)', array(), $d13_hits );
}

// R6-CC3: behind a trusted proxy only X-Forwarded-For is read by default; CF-Connecting-IP and
// X-Real-IP (any client can send them) only when enabled.
check( 'R6-CC3 forged CF-Connecting-IP via a trusted non-Cloudflare proxy ignored', '198.51.100.9', RateLimiter::client_ip( array( 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_CF_CONNECTING_IP' => '6.6.6.6', 'HTTP_X_FORWARDED_FOR' => '198.51.100.9' ), array( '10.0.0.0/8' ) ) );
check( 'R6-CC3 forged X-Real-IP ignored, peer address used', '10.0.0.1', RateLimiter::client_ip( array( 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_REAL_IP' => '6.6.6.6' ), array( '10.0.0.0/8' ) ) );
check( 'R6-CC3 X-Real-IP when enabled', '198.51.100.3', RateLimiter::client_ip( array( 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_REAL_IP' => '198.51.100.3' ), array( '10.0.0.0/8' ), array( 'HTTP_X_REAL_IP' ) ) );
// R7-TR5: prefetch/prerender requests are recognised.
check(
	'R7-TR5 speculative requests (Sec-Purpose, Purpose, X-Moz) vs. normal navigation',
	array( true, true, true, true, false ),
	array(
		WPAffiliateCaptain\Tracking\Tracker::is_speculative( array( 'HTTP_SEC_PURPOSE' => 'prefetch' ) ),
		WPAffiliateCaptain\Tracking\Tracker::is_speculative( array( 'HTTP_SEC_PURPOSE' => 'prefetch;prerender' ) ),
		WPAffiliateCaptain\Tracking\Tracker::is_speculative( array( 'HTTP_PURPOSE' => 'prefetch' ) ),
		WPAffiliateCaptain\Tracking\Tracker::is_speculative( array( 'HTTP_X_MOZ' => 'prefetch' ) ),
		WPAffiliateCaptain\Tracking\Tracker::is_speculative( array( 'HTTP_USER_AGENT' => 'Mozilla/5.0' ) ),
	)
);
/* G6: CI and release hygiene --------------------------------------------- */
$g6_root = dirname( __DIR__ );
// R5-K2: every CI step that pipes into tee runs with pipefail (otherwise the step cannot fail).
$g6_ci    = (string) file_get_contents( $g6_root . '/.github/workflows/ci.yml' );
$g6_steps = preg_split( '/\n\s+- (?=name:|uses:|run:)/', $g6_ci );
$g6_bad   = array();
foreach ( $g6_steps as $g6_step ) {
	if ( preg_match( '/\|\s*tee\b/', $g6_step ) && false === strpos( $g6_step, 'set -o pipefail' ) && ! preg_match( '/shell:\s*bash\s*$/m', $g6_step ) ) {
		$g6_bad[] = strtok( trim( $g6_step ), "\n" );
	}
}
check( 'R5-K2 CI steps piping into tee use pipefail', array(), $g6_bad );
// R5-K2: two phpcs:ignore comments for the same line (one above, one trailing) – the second one
// replaces the first, the first code is reported again (rename_rename in Installer.php).
$g6_double = array();
$g6_it     = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $g6_root . '/src', FilesystemIterator::SKIP_DOTS ) );
$g6_files  = array( $g6_root . '/affiliate-captain.php', $g6_root . '/uninstall.php' );
foreach ( $g6_it as $g6_file ) {
	if ( '.php' === substr( (string) $g6_file, -4 ) ) {
		$g6_files[] = (string) $g6_file;
	}
}
foreach ( $g6_files as $g6_file ) {
	$g6_lines = file( $g6_file );
	foreach ( $g6_lines as $g6_i => $g6_line ) {
		if ( $g6_i > 0 && preg_match( '#^\s*// phpcs:ignore#', $g6_lines[ $g6_i - 1 ] ) && preg_match( '#\S.*// phpcs:ignore#', $g6_line ) && ! preg_match( '#^\s*//#', $g6_line ) ) {
			$g6_double[] = substr( $g6_file, strlen( $g6_root ) + 1 ) . ':' . ( $g6_i + 1 );
		}
	}
}
check( 'R5-K2 no line with two phpcs:ignore comments', array(), $g6_double );
// R5-W5: ExceptionNotEscaped is not ignored – the WordPress.org upload check does not know our lists.
check( 'R5-W5 plugin check ignore list without ExceptionNotEscaped', false, (bool) preg_match( '/^\s*WordPress\.Security\.EscapeOutput\.ExceptionNotEscaped/m', (string) file_get_contents( $g6_root . '/tests/ci/plugin-check-ignore.txt' ) ) );
check( 'R5-W5 phpcs.xml.dist does not exclude ExceptionNotEscaped', false, false !== strpos( (string) file_get_contents( $g6_root . '/phpcs.xml.dist' ), 'ExceptionNotEscaped"' ) );
// R5-W5: the message of every exception thrown in src/ is a literal or escaped.
$g6_unescaped = array();
foreach ( $g6_files as $g6_file ) {
	$g6_tokens = token_get_all( (string) file_get_contents( $g6_file ) );
	$g6_n      = count( $g6_tokens );
	for ( $g6_i = 0; $g6_i < $g6_n; $g6_i++ ) {
		if ( ! is_array( $g6_tokens[ $g6_i ] ) || T_THROW !== $g6_tokens[ $g6_i ][0] ) {
			continue;
		}
		// throw new Class( args ): collect the top-level arguments.
		$g6_args  = array( '' );
		$g6_depth = 0;
		$g6_class = '';
		$g6_line  = $g6_tokens[ $g6_i ][2];
		for ( $g6_j = $g6_i + 1; $g6_j < $g6_n; $g6_j++ ) {
			$g6_t = $g6_tokens[ $g6_j ];
			$g6_s = is_array( $g6_t ) ? $g6_t[1] : $g6_t;
			if ( 0 === $g6_depth && ';' === $g6_s ) {
				break;
			}
			if ( '(' === $g6_s ) {
				++$g6_depth;
				if ( 1 === $g6_depth ) {
					continue;
				}
			} elseif ( ')' === $g6_s ) {
				--$g6_depth;
				if ( 0 === $g6_depth ) {
					break;
				}
			}
			if ( 0 === $g6_depth ) {
				$g6_class .= $g6_s;
			} elseif ( 1 === $g6_depth && ',' === $g6_s ) {
				$g6_args[] = '';
			} elseif ( ! is_array( $g6_t ) || ! in_array( $g6_t[0], array( T_WHITESPACE, T_COMMENT ), true ) ) {
				$g6_args[ count( $g6_args ) - 1 ] .= $g6_s;
			}
		}
		if ( false === strpos( $g6_class, 'new' ) ) {
			continue; // Rethrow of a caught exception.
		}
		$g6_msg = false !== strpos( $g6_class, 'IntegrationException' ) ? ( isset( $g6_args[1] ) ? $g6_args[1] : '' ) : $g6_args[0];
		$g6_msg = preg_replace( '/^\$\w+\?(?=esc_html)/', '', $g6_msg ); // $cond ? esc_html__() : esc_html__().
		if ( '' === $g6_msg || preg_match( "/^('[^']*'|esc_html(__)?\\(|function_exists\\('esc_html(__)?'\\)\\?esc_html)/", $g6_msg ) ) {
			continue;
		}
		$g6_unescaped[] = substr( $g6_file, strlen( $g6_root ) + 1 ) . ':' . $g6_line;
	}
}
check( 'R5-W5 exception messages are literals or escaped', array(), $g6_unescaped );

// R5-W4: every Upgrade Notice entry fits the 300 characters WordPress.org shows.
$g6_readme = (string) file_get_contents( $g6_root . '/readme.txt' );
$g6_long   = array();
if ( preg_match( '/== Upgrade Notice ==\s*(.*?)(?:\n== |\z)/s', $g6_readme, $g6_m ) ) {
	foreach ( preg_split( '/^= (.+?) =\s*$/m', $g6_m[1], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $g6_i => $g6_part ) {
		if ( 1 === $g6_i % 2 && 300 < mb_strlen( trim( $g6_part ) ) ) {
			$g6_long[] = mb_strlen( trim( $g6_part ) );
		}
	}
}
check( 'R5-W4 upgrade notices have at most 300 characters', array(), $g6_long );
// R5-W3: the release notes are read from the Changelog section only (the Upgrade Notice has the
// same "= x.y.z =" headings and would otherwise become the release text).
check( 'R5-W3 release notes awk reads only the Changelog section (R13-N11: CR stripped first)', true, (bool) preg_match( '/notes="\$\([^\n]*readme\.txt \| awk[^\n]*Changelog/', $g6_ci ) );
// R8 package G4b (pure logic).
check( 'R5-W6 "5.000" KWD is 5 dinars (as shown), not 5000', 5000, Money::to_minor( Money::parse_amount( Money::to_decimal( 5000, 'KWD' ), 'KWD' ), 'KWD' ) );
check( 'R5-W6 saving a shown 3-decimal amount again keeps it (no x1000)', '12.345', Money::parse_amount( '12.345', 'BHD' ) );
check( 'R5-W6 "1.000.000" KWD is still thousands grouping', '1000000', Money::parse_amount( '1.000.000', 'KWD' ) );
check( 'R5-W6/R13-K6 "1,000" EUR is ambiguous (neither 1000 nor 1,00 is guessed), "1,000.00" is one thousand', array( null, '1000.00' ), array( Money::parse_amount( '1,000', 'EUR' ), Money::parse_amount( '1,000.00', 'EUR' ) ) );
check( 'R5-W6 German "1.000,00 €" and "50,00" unchanged', array( '1000.00', '50.00', '0.500' ), array( Money::parse_amount( '1.000,00 €', 'EUR' ), Money::parse_amount( '50,00', 'EUR' ), Money::parse_amount( '0,500', 'EUR' ) ) );
check( 'R6-QA12 SEPA names are transliterated, not cut', array( 'Lukasz Zolc', 'Oyvind Aero', 'Ivan Petrov', 'Mueller GmbH', 'Jose Nunez' ), array( SepaXml::clean( 'Łukasz Żółć', 70 ), SepaXml::clean( 'Øyvind Ærø', 70 ), SepaXml::clean( 'Иван Петров', 70 ), SepaXml::clean( 'Müller GmbH', 70 ), SepaXml::clean( 'José Núñez', 70 ) ) );
// R8 G4a: VAT treatment of repayments/write-offs, history by service date, VAT ID format, PDFs.
check( 'R6-DD2 repayment and write-off are not taxable', array( array( 'mode' => 'none', 'rate' => '0' ), array( 'mode' => 'none', 'rate' => '0' ), array( 'mode' => 'standard', 'rate' => '19' ) ), array( Vat::for_kind( 'repayment', array( 'mode' => 'standard', 'rate' => '19' ) ), Vat::for_kind( 'writeoff', array( 'mode' => 'standard', 'rate' => '19' ) ), Vat::for_kind( 'refund', array( 'mode' => 'standard', 'rate' => '19' ) ) ) );
$g4a_rows = array( (object) array( 'id' => 1, 'amount_minor' => -10000 ), (object) array( 'id' => 2, 'amount_minor' => 11900 ) );
check( 'R6-DD1 gross repayment settles a refund with VAT correction', array( 1900, -1900, 0 ), Vat::totals( $g4a_rows, array( 1 => array( 'rate' => '19' ), 2 => array( 'rate' => '0' ) ) ) );
$g4a_hist = array( array( 'until' => '2027-01-01 00:00:00', 'tax_status' => 'small_business', 'country' => 'DE', 'vat_id' => '' ) );
$g4a_cur  = array( 'tax_status' => 'business', 'country' => 'DE', 'vat_id' => 'DE123456789' );
check( 'R6-DD5 December service keeps the tax status valid then', 'small_business', Vat::state_at( $g4a_hist, '2026-12-15 10:00:00', $g4a_cur )['tax_status'] );
check( 'R6-DD5 January service uses the new tax status', 'business', Vat::state_at( $g4a_hist, '2027-01-02 10:00:00', $g4a_cur )['tax_status'] );
check( 'R6-DD5 rate history by service date', array( '16', '19' ), array( Vat::state_at( array( array( 'until' => '2021-01-01 00:00:00', 'rate' => '16' ) ), '2020-08-01 00:00:00', array( 'rate' => '19' ) )['rate'], Vat::state_at( array( array( 'until' => '2021-01-01 00:00:00', 'rate' => '16' ) ), '2021-02-01 00:00:00', array( 'rate' => '19' ) )['rate'] ) );
check( 'R6-DD5 undeclared earlier status is skipped', 'business', Vat::state_at( array( array( 'until' => '2027-01-01 00:00:00', 'tax_status' => '' ) ), '2026-12-01 00:00:00', $g4a_cur )['tax_status'] );
check( 'R6-DD6 VAT ID format and country prefix', array( '', '', 'prefix', 'format', '', 'format' ), array( Vat::vat_id_problem( 'DE123456789', 'DE' ), Vat::vat_id_problem( 'EL123456789', 'GR' ), Vat::vat_id_problem( 'ATU12345678', 'DE' ), Vat::vat_id_problem( 'DE12345', 'DE' ), Vat::vat_id_problem( 'CHE123456789', 'CH' ), Vat::vat_id_problem( 'X', 'US' ) ) );
check( 'R7-AD17 small business limits', array( '', 'previous', 'current' ), array( Vat::small_business_exceeded( 2500000, 9000000, array( 2500000, 10000000 ) ), Vat::small_business_exceeded( 2500001, 0, array( 2500000, 10000000 ) ), Vat::small_business_exceeded( 0, 10000001, array( 2500000, 10000000 ) ) ) );
check( 'R5-W45 PDF transliterates instead of "?"', "(L\xF3dz M\xFCller Dvor\xE1k Ellada)", Pdf::literal( 'Łódź Müller Dvořák Ελλάδα' ) );
check( 'R5-W45 CP1252 characters stay', "(\xFC\x80)", Pdf::literal( 'ü€' ) );
$g4a_pdf = new Pdf( array( 'title' => 'Gutschrift Łukasz' ) );
$g4a_pdf->text( 50, 60, 'Łukasz Wiśniewski' );
$g4a_out = $g4a_pdf->output();
check( 'R5-W45 original spelling kept in the document properties', array( array( 'Łukasz Wiśniewski' ), true, false ), array( $g4a_pdf->transliterated(), false !== strpos( $g4a_out, '/Subject <FEFF' ), false !== strpos( $g4a_out, '?' ) && false !== strpos( $g4a_out, '(?' ) ) );
check( 'R6-QA14 wrap breaks words longer than the column', true, max( array_map( static function ( $l ) { return Pdf::width( $l, 9 ); }, Pdf::wrap( 'a3f1c2d4-5b6e-4f70-8a9b-0c1d2e3f4a5b Kurs', 100, 9 ) ) ) <= 100 );
/* R8-G3: rule precision and precedence (R7-AD11, R7-AD12, R7-AD7), amount cap (R5-O3). -------- */
$g3_rule = static function ( $id, $scope, $scope_id, $target, $value, $type, $rate, $prio = 0 ) {
	return array( 'id' => $id, 'scope' => $scope, 'scope_id' => $scope_id, 'target' => $target, 'target_value' => $value, 'rate_type' => $type, 'rate' => $rate, 'priority' => $prio, 'active' => 1 );
};
$g3_def = array( 'rate_type' => 'percent', 'rate' => '10' );
$g3_var = array( 'product_id' => 11, 'parent_id' => 10, 'sku' => 'PASS-E12-T3', 'category_ids' => array( 4 ), 'category_ancestor_ids' => array( 2 ), 'quantity' => 1, 'net_minor' => 10000 );
check( 'R7-AD11 variation rule beats the (newer) rule of its parent product', 1, Calculator::calculate( $g3_var, array( $g3_rule( 1, 'global', 0, 'product', '11', 'percent', '20' ), $g3_rule( 2, 'global', 0, 'product', '10', 'percent', '5' ) ), 1, 0, $g3_def )['rule_id'] );
check( 'R7-AD11 exact SKU beats a (newer) wildcard, longer prefix beats shorter', array( 1, 3 ), array( Calculator::calculate( $g3_var, array( $g3_rule( 1, 'global', 0, 'sku', 'PASS-E12-T3', 'percent', '20' ), $g3_rule( 2, 'global', 0, 'sku', 'PASS-*', 'percent', '5' ) ), 1, 0, $g3_def )['rule_id'], Calculator::calculate( $g3_var, array( $g3_rule( 3, 'global', 0, 'sku', 'PASS-E12-*', 'percent', '20' ), $g3_rule( 4, 'global', 0, 'sku', 'PASS-*', 'percent', '5' ) ), 1, 0, $g3_def )['rule_id'] ) );
check( 'R7-AD7 own category beats a (newer) rule of the parent category, the parent rule still applies alone', array( 1, 2 ), array( Calculator::calculate( $g3_var, array( $g3_rule( 1, 'global', 0, 'category', '4', 'percent', '20' ), $g3_rule( 2, 'global', 0, 'category', '2', 'percent', '5' ) ), 1, 0, $g3_def )['rule_id'], Calculator::calculate( $g3_var, array( $g3_rule( 2, 'global', 0, 'category', '2', 'percent', '5' ) ), 1, 0, $g3_def )['rule_id'] ) );
$g3_prec = array( $g3_rule( 1, 'affiliate', 7, 'all', '', 'percent', '3' ), $g3_rule( 2, 'global', 0, 'product', '11', 'percent', '20' ) );
check( 'R7-AD12 precedence "scope" (default): partner/all beats global/product; "target": the product rule wins', array( 1, 2 ), array( Calculator::calculate( $g3_var, $g3_prec, 7, 0, $g3_def )['rule_id'], Calculator::calculate( $g3_var, $g3_prec, 7, 0, $g3_def, true, 'target' )['rule_id'] ) );
$g3_excl = array( $g3_rule( 1, 'global', 0, 'category', '4', 'exclude', '0' ), $g3_rule( 2, 'affiliate', 7, 'category', '4', 'percent', '15' ) );
check( 'R7-AD12 a partner rule overrides a global exclusion only with precedence "target"', array( true, false, 1500 ), array( Calculator::calculate( $g3_var, $g3_excl, 7, 0, $g3_def )['excluded'], Calculator::calculate( $g3_var, $g3_excl, 7, 0, $g3_def, true, 'target' )['excluded'], Calculator::calculate( $g3_var, $g3_excl, 7, 0, $g3_def, true, 'target' )['amount_minor'] ) );
check( 'R7-AD12 with "target" an exclusion still wins at the same rank', true, Calculator::calculate( $g3_var, array( $g3_rule( 1, 'affiliate', 7, 'category', '4', 'percent', '15' ), $g3_rule( 2, 'affiliate', 7, 'category', '4', 'exclude', '0' ) ), 7, 0, $g3_def, true, 'target' )['excluded'] );
check( 'R5-O3 filter_amount without WordPress leaves the amount', 300, Calculator::filter_amount( 300, $g3_var, 1, null, 10000 ) );

/* R8-G9: QR code with text alternative (R5-O39). */
$g9_svg = Qr::svg( 'https://example.test/?partner=A&b=1', 4, 4, 'QR "partner"' );
check( 'R5-O39 QR SVG has role="img", aria-label and title (escaped)', array( true, true ), array( false !== strpos( $g9_svg, 'role="img" aria-label="QR &quot;partner&quot;"' ), false !== strpos( $g9_svg, '<title>QR &quot;partner&quot;</title>' ) ) );
check( 'R5-O39 QR label defaults to the encoded text', true, false !== strpos( Qr::svg( 'AB&C' ), 'aria-label="AB&amp;C"' ) );

/* R8 G7: CSV formula protection and import rates ------------------------------------------- */
$g7_csv   = Csv::build( array( 'a', 'b' ), array( array( 'x\\";=HYPERLINK("http://evil")', 'ok' ) ) );
$g7_lines = explode( "\n", trim( substr( $g7_csv, 3 ) ) );
$g7_cells = str_getcsv( $g7_lines[1], ';', '"', '' );
check( 'R6-QA10 backslash before a quote cannot end the cell (no formula cell)', array( 'x\\";=HYPERLINK("http://evil")', 'ok' ), $g7_cells );
$g7_rate = static function ( $r, $t = '', $c = '' ) {
	return \WPAffiliateCaptain\Migration\PartnerImport::parse_rate( $r, $t, $c );
};
check( 'R6-QA11 "15 Euro", "15 eur", "15 Dollar" are fixed amounts', array( array( 'fixed', '15' ), array( 'fixed', '15' ), array( 'fixed', '15' ) ), array( $g7_rate( '15 Euro' ), $g7_rate( '15 eur' ), $g7_rate( '15 Dollar' ) ) );
check( 'R6-QA11 "1.500 JPY" is 1500 yen (no decimals), "1.234,50 €" thousands', array( array( 'fixed', '1500' ), array( 'fixed', '1234.50' ) ), array( $g7_rate( '1.500 JPY', '', 'JPY' ), $g7_rate( '1.234,50 €', '', 'EUR' ) ) );
check( 'R6-QA11 amount in another currency than the shop and unknown words are refused', array( null, null ), array( $g7_rate( '15 USD', '', 'EUR' ), $g7_rate( '15 Punkte' ) ) );
check( 'R6-QA11 percentages unchanged', array( array( 'percent', '15' ), array( 'percent', '12.5' ) ), array( $g7_rate( '15' ), $g7_rate( '12,5 %' ) ) );

/* R13-K6: thousands separators only where they are unambiguous. ------------------------------ */
$k6 = array();
foreach ( array(
	array( '1.000', 'EUR' ), array( '12,345', 'EUR' ), array( '2,500', 'EUR' ), array( '1,000', '' ),
	array( '1.000,50', 'EUR' ), array( '1,000.50', 'EUR' ), array( '1 000,50', 'EUR' ), array( "1\u{00A0}000,50 €", 'EUR' ),
	array( '1.000.000', 'EUR' ), array( '1,000,000.25', 'USD' ), array( '25', 'EUR' ), array( '25,5', 'EUR' ), array( '-0', 'EUR' ),
	array( '12.50,00', 'EUR' ), array( '1.2.3', 'EUR' ), array( '1,00,000', 'EUR' ), array( '1000.000,00', 'EUR' ), array( '1.000,5.0', 'EUR' ),
	array( '0,500', 'EUR' ), array( '1000,345', 'EUR' ), array( '5.000', 'KWD' ), array( '1.500', 'JPY' ), array( '1.000', 'BTC' ), array( '-1.000,50', 'EUR' ),
) as $k6_in ) {
	$k6_v = Money::parse_minor( $k6_in[0], $k6_in[1], $k6_p );
	$k6[] = null === $k6_v ? $k6_p : $k6_v;
}
check(
	'R13-K6 parse_minor: lone 3-digit group ambiguous, both separators / several groups are thousands, misplaced separators invalid',
	array(
		'ambiguous', 'ambiguous', 'ambiguous', 'ambiguous',
		100050, 100050, 100050, 100050,
		100000000, 100000025, 2500, 2550, 0,
		'invalid', 'invalid', 'invalid', 'invalid', 'invalid',
		50, 'precision', 5000, 1500, 100000000, -100050,
	),
	$k6
);
check( 'R13-K6 parse_amount reports the problem too', array( null, 'ambiguous', null, 'invalid', '1000.50', '' ), array( Money::parse_amount( '12,345', 'EUR', $k6_a ), $k6_a, Money::parse_amount( '12.50,00', 'EUR', $k6_b ), $k6_b, Money::parse_amount( '1.000,50', 'EUR', $k6_c ), $k6_c ) );

/* R13-K7: every accepted currency has a known precision (BTC: 8 decimals). ------------------- */
check( 'R13-K7 BTC has 8 decimals: 0.0045 / 0.016 / 0.12345678 BTC in satoshi', array( 8, 450000, 1600000, 12345678 ), array( Money::decimals( 'btc' ), Money::to_minor( '0.00450000', 'BTC' ), Money::to_minor( '0.016', 'BTC' ), Money::to_minor( '0.12345678', 'BTC' ) ) );
check( 'R13-K7 10 % commission of 0.0045 BTC is 0.00045 BTC (not 0)', array( 45000, '0.00045000' ), array( Money::percent_of( 450000, '10' ), Money::to_decimal( Money::percent_of( 450000, '10' ), 'BTC' ) ) );
check( 'R13-K7 parse_minor "0,0045" BTC and too many decimals', array( 450000, 'precision' ), array( Money::parse_minor( '0,0045', 'BTC' ), null === Money::parse_minor( '0.000000001', 'BTC', $k7_p ) ? $k7_p : 'x' ) );
check( 'R13-K7 precision of non-ISO WooCommerce codes known (IRT 0, GGP 2), unknown code not', array( true, 0, true, 2, false ), array( Money::has_decimals( 'IRT' ), Money::decimals( 'IRT' ), Money::has_decimals( 'ggp' ), Money::decimals( 'GGP' ), Money::has_decimals( 'QQZ' ) ) );
$k7_iso = explode( ' ', \WPAffiliateCaptain\Sales\ContractApi::CURRENCIES );
$k7_odd = array();
foreach ( array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' ) as $k7_c ) {
	if ( 0 !== Money::decimals( $k7_c ) || ! in_array( $k7_c, $k7_iso, true ) ) {
		$k7_odd[] = $k7_c;
	}
}
foreach ( array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' ) as $k7_c ) {
	if ( 3 !== Money::decimals( $k7_c ) ) {
		$k7_odd[] = $k7_c;
	}
}
foreach ( array( 'XCG', 'ZWG', 'VED', 'SLE', 'EUR', 'USD', 'MRU', 'IRR' ) as $k7_c ) {
	if ( 2 !== Money::decimals( $k7_c ) || ! in_array( $k7_c, $k7_iso, true ) ) {
		$k7_odd[] = $k7_c;
	}
}
check( 'R13-K7 ISO 4217 minor units of the contract list (0, 3 and 2 decimals incl. XCG/ZWG/VED)', array(), $k7_odd );

/* R14-L1: e-invoice XML without WordPress (VAT categories, totals, business rule checks). */
use WPAffiliateCaptain\Payouts\EInvoice;
check( 'R14-L1 VAT categories of the treatments', array( array( 'S', '19' ), array( 'S', '7.5' ), array( 'Z', '0' ), array( 'AE', '0' ), array( 'E', '0' ), array( 'O', '' ) ), array( EInvoice::category( 'standard', '19.00' ), EInvoice::category( 'standard', '7.5' ), EInvoice::category( 'standard', '0' ), EInvoice::category( 'reverse_charge', '0' ), EInvoice::category( 'small_business', '0' ), EInvoice::category( 'private', '0' ) ) );
$l1_doc = array(
	'number'          => 'GS-2026-000009',
	'type'            => '389',
	'issue_date'      => '20261115',
	'currency'        => 'EUR',
	'buyer_reference' => 'GS-2026-000009',
	'seller'          => array( 'id' => '9', 'name' => 'Partner', 'lines' => array( 'Kai 5' ), 'postcode' => '24103', 'city' => 'Kiel', 'country' => 'DE', 'vat_id' => 'DE123456789', 'tax_number' => '', 'email' => 'p@example.de', 'phone' => '' ),
	'buyer'           => array( 'name' => 'Shop', 'lines' => array( 'Hafen 1' ), 'postcode' => '20457', 'city' => 'Hamburg', 'country' => 'DE', 'vat_id' => 'DE999999999', 'email' => 'b@example.de' ),
	'lines'           => array(
		array( 'name' => 'A', 'note' => '', 'net' => 3333, 'category' => 'S', 'rate' => '19' ),
		array( 'name' => 'B', 'note' => '', 'net' => 3333, 'category' => 'S', 'rate' => '19' ),
		array( 'name' => 'C', 'note' => '', 'net' => -1000, 'category' => 'AE', 'rate' => '0' ),
	),
	'exemptions'      => array( 'AE' => array( 'Reverse charge', 'VATEX-EU-AE' ) ),
	'prepaid'         => 500,
	'payment'         => array( 'code' => 'ZZZ', 'info' => 'SEPA' ),
	'terms'           => 'With the payout',
);
$l1_t = EInvoice::totals( $l1_doc );
check( 'R14-L1 totals: VAT per category and rate on the summed basis, due = total − paid amount', array( 5666, 1267, 6933, 6433 ), array( $l1_t['lines'], $l1_t['tax'], $l1_t['grand'], $l1_t['due'] ) );
check( 'R14-L1 XML passes the business rules; EN 16931 profile without seller phone', array( array(), EInvoice::EN16931 ), array( EInvoice::check( EInvoice::xml( $l1_doc ) ), EInvoice::profile( $l1_doc ) ) );
$l1_doc['seller']['phone'] = '+49 1';
check( 'R14-L1 XRechnung profile with all its data, still valid', array( array(), EInvoice::XRECHNUNG ), array( EInvoice::check( EInvoice::xml( $l1_doc ) ), EInvoice::profile( $l1_doc ) ) );
$l1_doc['payment'] = array( 'code' => '58', 'info' => 'SEPA' );
check( 'R14-L1 checker: SEPA credit transfer without IBAN (BR-61)', array( 'BR-61' ), array_keys( EInvoice::check( EInvoice::xml( $l1_doc ) ) ) );

// R16-1: the version statements agree. Header, WPAC_VERSION, "Stable tag" and the newest changelog
// entry name the same plugin version (an "= Unreleased =" entry above it is skipped), the documents name the constants of the main file, and no
// "since X" in the shipped code or the contract document is ahead of the plugin or contract version.
$r16_root = dirname( __DIR__ );
$r16_main = (string) file_get_contents( $r16_root . '/affiliate-captain.php' );
$r16_get  = static function ( $re, $text ) {
	return preg_match( $re, $text, $m ) ? $m[1] : '';
};
$r16_header   = $r16_get( '/^ \* Version:\s*(\S+)/m', $r16_main );
$r16_const    = $r16_get( "/^define\( 'WPAC_VERSION', '([^']+)' \);/m", $r16_main );
$r16_contract = $r16_get( "/^define\( 'WPAC_CONTRACT_VERSION', '([^']+)' \);/m", $r16_main );
$r16_schema   = $r16_get( "/^define\( 'WPAC_DB_VERSION', (\d+) \);/m", $r16_main );
$r16_readme   = str_replace( "\r", '', (string) file_get_contents( $r16_root . '/readme.txt' ) );
$r16_log      = (string) substr( $r16_readme, (int) strpos( $r16_readme, '== Changelog ==' ) );
$r16_notice   = (string) substr( $r16_readme, (int) strpos( $r16_readme, '== Upgrade Notice ==' ) );
check( 'R16-1 plugin version is a release version', 1, preg_match( '/^\d+\.\d+\.\d+$/', $r16_header ) );
check( 'R16-1 header, WPAC_VERSION, Stable tag, newest changelog entry and newest upgrade notice agree', array( $r16_header, $r16_header, $r16_header, $r16_header ), array( $r16_const, $r16_get( '/^Stable tag:\s*(\S+)/m', $r16_readme ), $r16_get( '/^= (?!Unreleased =)(\S+) =$/m', $r16_log ), $r16_get( '/^= (\S+) =$/m', $r16_notice ) ) );
$r16_docs_readme = (string) file_get_contents( $r16_root . '/README.md' );
check( 'R16-1 README names plugin version, schema and contract of the main file', array( $r16_header, $r16_schema, $r16_contract ), array( $r16_get( '/^> Status: \*\*([0-9.]+)\*\*/m', $r16_docs_readme ), $r16_get( '/^> Status: .*?Datenbankschema (\d+)/m', $r16_docs_readme ), $r16_get( '/^> Status: .*?Integrationsvertrag ([0-9.]+)/m', $r16_docs_readme ) ) );
$r16_contract_doc = (string) file_get_contents( $r16_root . '/docs/CONTRACT.md' );
check( 'R16-1 docs/CONTRACT.md names the contract version and lists it first under the changes', array( $r16_contract, $r16_contract ), array( $r16_get( '/^# .*WPAC_CONTRACT_VERSION = ([0-9.]+)/m', $r16_contract_doc ), $r16_get( '/^Änderungen: \*\*([0-9.]+)\*\*/mu', $r16_contract_doc ) ) );
check( 'R16-1 the newest changelog entry names the schema of the main file', 1, preg_match( '/^= ' . preg_quote( $r16_header, '/' ) . " =\n[^\n]*schema " . $r16_schema . '\b/m', $r16_log ) );
foreach ( array( 'tests/integration/bootstrap.php' ) as $r16_f ) {
	$r16_boot = (string) file_get_contents( $r16_root . '/' . $r16_f );
	check( 'R16-1 ' . $r16_f . ' uses the schema and contract of the main file', array( $r16_schema, $r16_contract ), array( $r16_get( "/^define\( 'WPAC_DB_VERSION', (\d+) \);/m", $r16_boot ), $r16_get( "/^define\( 'WPAC_CONTRACT_VERSION', '([^']+)' \);/m", $r16_boot ) ) );
}
// "since contract X" is a contract version, every other "since X.Y.Z" a plugin version.
$r16_ahead = array();
foreach ( $wpac_guard_files as $r16_f ) {
	if ( preg_match_all( '/\bsince\s+(contract\s+)?(\d+\.\d+\.\d+)/i', (string) file_get_contents( $r16_root . '/' . $r16_f ), $r16_m, PREG_SET_ORDER ) ) {
		foreach ( $r16_m as $r16_hit ) {
			if ( version_compare( $r16_hit[2], '' !== $r16_hit[1] ? $r16_contract : $r16_header, '>' ) ) {
				$r16_ahead[] = $r16_f . ': ' . $r16_hit[0];
			}
		}
	}
}
// Documents: "seit Plugin X" / "since X" is a plugin version; a bare "seit X" in the contract
// document is a contract version or (0.x) a plugin version.
foreach ( array( 'docs/CONTRACT.md', 'docs/HANDBOOK.md', 'README.md', 'readme.txt' ) as $r16_f ) {
	if ( preg_match_all( '/\b(?:seit|since)\s+(Plugin\s+|Vertrag\s+|contract\s+)?(\d+\.\d+\.\d+)/iu', (string) file_get_contents( $r16_root . '/' . $r16_f ), $r16_m, PREG_SET_ORDER ) ) {
		foreach ( $r16_m as $r16_hit ) {
			$r16_kind = strtolower( trim( $r16_hit[1] ) );
			$r16_ok   = 'plugin' === $r16_kind ? version_compare( $r16_hit[2], $r16_header, '<=' ) : ( '' !== $r16_kind ? version_compare( $r16_hit[2], $r16_contract, '<=' ) : ( version_compare( $r16_hit[2], $r16_header, '<=' ) || version_compare( $r16_hit[2], $r16_contract, '<=' ) ) );
			if ( ! $r16_ok ) {
				$r16_ahead[] = $r16_f . ': ' . $r16_hit[0];
			}
		}
	}
}
// A placeholder version ("since 0.15.x") says nothing an add-on could compare against.
foreach ( array_merge( $wpac_guard_files, array( 'docs/CONTRACT.md', 'docs/HANDBOOK.md', 'README.md', 'readme.txt' ) ) as $r16_f ) {
	if ( preg_match_all( '/\b\d+\.\d+\.x\b/', (string) file_get_contents( $r16_root . '/' . $r16_f ), $r16_m ) ) {
		$r16_ahead[] = $r16_f . ': ' . implode( ', ', array_unique( $r16_m[0] ) );
	}
}
check( 'R16-1 no "since X" is ahead of plugin ' . $r16_header . ' / contract ' . $r16_contract, array(), $r16_ahead );

// R16-10: the overview line of TODO.md names the counted check boxes (the file is not in the ZIP).
if ( is_readable( $r16_root . '/TODO.md' ) ) {
	$r16_todo = (string) file_get_contents( $r16_root . '/TODO.md' );
	check( 'R16-10 TODO.md overview matches the counted boxes', array( (string) preg_match_all( '/^\s*- \[x\]/m', $r16_todo ), (string) preg_match_all( '/^\s*- \[ \]/m', $r16_todo ) ), preg_match( '/^\*\*Übersicht[^\n]*?(\d+) erledigt, (\d+) offen/mu', $r16_todo, $r16_m ) ? array( $r16_m[1], $r16_m[2] ) : array() );
}

// PHP-1 (preparation): every statement of the PHP minimum names the same version, so raising it
// after decision E10 is one consistent change (header is the reference).
$php1_root = dirname( __DIR__ );
$php1_read = static function ( $f ) use ( $php1_root ) {
	return (string) file_get_contents( $php1_root . '/' . $f );
};
$php1_min  = preg_match( '/^\s*\*\s*Requires PHP:\s*(\d+\.\d+)/m', $php1_read( 'affiliate-captain.php' ), $php1_m ) ? $php1_m[1] : '';
$php1_id   = $php1_min ? str_replace( '.', '0', $php1_min ) . '00' : '';
$php1_ci   = $php1_read( '.github/workflows/ci.yml' );
check(
	'PHP-1 PHP minimum agrees in header, runtime check, readme, README, composer, phpcs, phpstan and the CI minimum-versions job',
	array( true, true, true, true, true, true, true, true, true ),
	array(
		'' !== $php1_min,
		false !== strpos( $php1_read( 'affiliate-captain.php' ), "version_compare( PHP_VERSION, '{$php1_min}', '<' )" ),
		1 === preg_match( '/^Requires PHP:\s*' . preg_quote( $php1_min, '/' ) . '\s*$/m', $php1_read( 'readme.txt' ) ),
		false !== strpos( $php1_read( 'readme.txt' ), "PHP {$php1_min}+" ),
		false !== strpos( $php1_read( 'README.md' ), "PHP {$php1_min}+" ),
		false !== strpos( $php1_read( 'composer.json' ), '"php": ">=' . $php1_min . '"' ),
		false !== strpos( $php1_read( 'phpcs.xml.dist' ), 'name="testVersion" value="' . $php1_min . '-"' ),
		false !== strpos( $php1_read( 'phpstan.neon.dist' ), 'phpVersion: ' . $php1_id ),
		1 === preg_match( '/Minimum versions \([^)]*PHP ' . preg_quote( $php1_min, '/' ) . '\)/', $php1_ci ) && false !== strpos( $php1_ci, 'php-version: "' . $php1_min . '"' ),
	)
);

// C16 (MySQL 9.7): no VALUES(col) in an ON DUPLICATE KEY UPDATE clause (deprecated since MySQL
// 8.0.20, a warning on 9.7; the MySQL row alias does not exist on MariaDB). Scans the PHP of src/,
// the main file, uninstall.php and the integration bootstrap; each ON DUPLICATE KEY UPDATE up to
// the end of its statement string.
$c16_root  = dirname( __DIR__ );
$c16_files = array( $c16_root . '/affiliate-captain.php', $c16_root . '/uninstall.php', $c16_root . '/tests/integration/bootstrap.php' );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $c16_root . '/src', FilesystemIterator::SKIP_DOTS ) ) as $c16_f ) {
	if ( 'php' === $c16_f->getExtension() ) {
		$c16_files[] = $c16_f->getPathname();
	}
}
$c16_bad   = array();
$c16_seen  = 0;
foreach ( $c16_files as $c16_f ) {
	$c16_src = (string) file_get_contents( $c16_f );
	if ( preg_match_all( '/ON\s+DUPLICATE\s+KEY\s+UPDATE([^;"\']*)/i', $c16_src, $c16_m ) ) {
		foreach ( $c16_m[1] as $c16_clause ) {
			++$c16_seen;
			if ( preg_match( '/\bVALUES\s*\(/i', $c16_clause ) ) {
				$c16_bad[] = substr( $c16_f, strlen( $c16_root ) + 1 ) . ': ' . trim( $c16_clause );
			}
		}
	}
}
check( 'C16 no VALUES(col) in ON DUPLICATE KEY UPDATE (MySQL 9.7 deprecation; scanned clauses > 4)', array( array(), true ), array( $c16_bad, $c16_seen > 4 ) );
// The scan itself finds the old form (guards against a pattern that never matches).
check( 'C16 scan detects the old form', 1, preg_match_all( '/ON\s+DUPLICATE\s+KEY\s+UPDATE([^;"\']*)/i', "x ON DUPLICATE KEY UPDATE visits = visits + VALUES(visits)'", $c16_t ) && preg_match( '/\bVALUES\s*\(/i', $c16_t[1][0] ) ? 1 : 0 );

// P5-01 / SET-AC-07: de_DE says "du" everywhere, de_DE_formal says "Sie" everywhere (decision S4).
// Capitalised Sie/Ihr in the middle of a sentence is the formal address; at a sentence start it can
// be "they/their" and is allowed. Quoted example words („Sie“, „du“) are allowed.
$p501_lang = dirname( __DIR__ ) . '/languages/';
$p501_bad  = array( 'de_DE' => array(), 'de_DE_formal' => array() );
foreach ( array( 'de_DE', 'de_DE_formal' ) as $p501_loc ) {
	foreach ( (array) json_decode( (string) file_get_contents( $p501_lang . $p501_loc . '.json' ), true ) as $p501_k => $p501_v ) {
		foreach ( (array) $p501_v as $p501_s ) {
			$p501_s = (string) preg_replace( '/„[^“]*“/u', '', (string) $p501_s );
			$p501_re = 'de_DE' === $p501_loc ? '/(?<![.!?:]\s)(?<!^)(?<!\n)\b(Sie|Ihnen|Ihr|Ihre|Ihren|Ihrem|Ihrer|Ihres)\b/u' : '/\b(du|dich|dir|dein|deine|deinen|deinem|deiner|deines)\b/u';
			if ( preg_match( $p501_re, $p501_s ) ) {
				$p501_bad[ $p501_loc ][] = $p501_k;
			}
		}
	}
}
check( 'P5-01 de_DE informal ("du"), de_DE_formal formal ("Sie"), same keys', array( array(), array(), true ), array( $p501_bad['de_DE'], $p501_bad['de_DE_formal'], array_keys( (array) json_decode( (string) file_get_contents( $p501_lang . 'de_DE.json' ), true ) ) === array_keys( (array) json_decode( (string) file_get_contents( $p501_lang . 'de_DE_formal.json' ), true ) ) ) );

// P5-15: glossary of the German translations. "(partner) program terms" is always
// "Partnerbedingungen", the audit log is always "Audit-Log" (not "das Protokoll", which reads like the
// technical log); "Their"/"Its partners" is not the formal "Ihre" in the du version.
$p515_bad = array();
foreach ( array( 'de_DE', 'de_DE_formal' ) as $p515_loc ) {
	foreach ( (array) json_decode( (string) file_get_contents( $p501_lang . $p515_loc . '.json' ), true ) as $p515_k => $p515_v ) {
		$p515_all = implode( "\n", array_map( 'strval', (array) $p515_v ) );
		$p515_k   = (string) $p515_k;
		if ( preg_match( '/Teilnahmebedingungen|Programmbedingungen|Partnerprogramm-Bedingungen|Bedingungen unseres Partnerprogramms/u', $p515_all ) ) {
			$p515_bad[] = $p515_loc . ': ' . $p515_k;
		}
		if ( preg_match( '/\bprogram terms\b/i', $p515_k ) && false === strpos( $p515_all, 'Partnerbedingungen' ) ) {
			$p515_bad[] = $p515_loc . ' (terms): ' . $p515_k;
		}
		if ( preg_match( '/\baudit log\b/i', $p515_k ) && false === strpos( $p515_all, 'Audit-Log' ) ) {
			$p515_bad[] = $p515_loc . ' (audit log): ' . $p515_k;
		}
		if ( ( 0 === strpos( $p515_k, 'Affiliate Captain found booking records kept' ) && false !== strpos( $p515_all, 'Ihre %2$d' ) ) || ( 0 === strpos( $p515_k, 'Delete this group? Its partners' ) && false !== strpos( $p515_all, 'Ihre Partner' ) ) ) {
			$p515_bad[] = $p515_loc . ' (their): ' . $p515_k;
		}
	}
}
check( 'P5-15 German glossary: Partnerbedingungen, Audit-Log, "Deren"/"Die Partner dieser Gruppe"', array(), $p515_bad );
// P6-07: every wpac_ hook the core fires (apply_filters/do_action with a literal name, or a class
// constant holding a wpac_ name) is documented in docs/CONTRACT.md – or listed here as internal,
// with the reason. A hook only described in a docblock is invisible to add-on developers.
$p607_internal = array(
	// 'wpac_example' => 'reason why it is not part of the contract',
);
$p607_root  = dirname( __DIR__ );
$p607_doc   = (string) file_get_contents( $p607_root . '/docs/CONTRACT.md' );
$p607_names = array();
$p607_it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $p607_root . '/src', FilesystemIterator::SKIP_DOTS ) );
foreach ( $p607_it as $p607_f ) {
	if ( 'php' !== $p607_f->getExtension() ) {
		continue;
	}
	$p607_src = (string) file_get_contents( $p607_f->getPathname() );
	if ( preg_match_all( '/\b(?:apply_filters|apply_filters_ref_array|do_action|do_action_ref_array)\(\s*[\'"](wpac_[a-z0-9_]+)[\'"]/', $p607_src, $p607_m ) ) {
		$p607_names = array_merge( $p607_names, $p607_m[1] );
	}
	// Hooks fired through a class constant: apply_filters( self::FILTER, … ) with const FILTER = 'wpac_…'.
	if ( preg_match_all( '/\b(?:apply_filters|do_action)\(\s*(?:self|static|[A-Z][A-Za-z]+)::([A-Z_]+)\b/', $p607_src, $p607_c ) ) {
		foreach ( $p607_c[1] as $p607_const ) {
			if ( preg_match( '/\bconst\s+' . $p607_const . '\s*=\s*[\'"](wpac_[a-z0-9_]+)[\'"]/', $p607_src, $p607_v ) ) {
				$p607_names[] = $p607_v[1];
			}
		}
	}
}
$p607_names   = array_values( array_unique( $p607_names ) );
$p607_missing = array();
foreach ( $p607_names as $p607_n ) {
	// A name ending in "_" is the fixed part of a dynamic hook ('wpac_portal_tab_' . $key): documented
	// as `wpac_portal_tab_{key}` or by its concrete names.
	$p607_re = '_' === substr( $p607_n, -1 ) ? '/`' . preg_quote( $p607_n, '/' ) . '[a-z{]/' : '/`' . preg_quote( $p607_n, '/' ) . '(?:`| \()/';
	if ( ! isset( $p607_internal[ $p607_n ] ) && ! preg_match( $p607_re, $p607_doc ) ) {
		$p607_missing[] = $p607_n;
	}
}
sort( $p607_missing );
check( 'P6-07 every wpac_ hook of the core is documented in docs/CONTRACT.md (' . count( $p607_names ) . ' hooks; scan finds > 150)', array( array(), true ), array( $p607_missing, count( $p607_names ) > 150 ) );

// P6-08: the consent fingerprint is documented with its real formula (box key, line break, wording).
check(
	'P6-08 consent doc_hash formula in code and docs: sha256( box . "\n" . wording )',
	array( 1, 1, 1 ),
	array(
		preg_match( '/hash\(\s*\'sha256\',\s*\$key\s*\.\s*"\\\\n"\s*\.\s*\$text\s*\)/', (string) file_get_contents( $p607_root . '/src/Affiliates/Agreements.php' ) ),
		preg_match( '/`doc_hash` = SHA-256 von Kästchen und Wortlaut, `hash\( \'sha256\', \$box \. "\\\\n" \. \$wortlaut \)`/u', $p607_doc ),
		preg_match( '/fingerprint is the SHA-256 of the box key, a line break and the wording/', (string) file_get_contents( $p607_root . '/docs/HANDBOOK.md' ) ),
	)
);

// P6-11 / P6-12: outdated statements in the documents stay corrected.
$p611_contract = $p607_doc;
$p611_handbook = (string) file_get_contents( $p607_root . '/docs/HANDBOOK.md' );
$p611_fc       = (string) file_get_contents( $p607_root . '/docs/FORM-CAPTAIN.md' );
$p611_fn       = (string) file_get_contents( $p607_root . '/src/functions.php' );
check(
	'P6-11/12 docs: non-SEPA since 0.22.0, add-on hint rows named, confirmation days from the setting, method bank in the docblock, wizard notice also after an update',
	array( false, true, false, true, false, false, true, 2, true ),
	array(
		false !== strpos( $p611_handbook, 'Bank transfer outside SEPA (since 0.21.0)' ),
		false !== strpos( $p611_handbook, 'Bank transfer outside SEPA (since 0.22.0)' ),
		false !== strpos( $p611_contract, 'Hinweise auf das Add-on im Kernplugin** (WordPress.org-Richtlinie 11): derzeit keine' ),
		false !== strpos( $p611_contract, 'Hinweise auf das Add-on im Kernplugin** (WordPress.org-Richtlinie 11): seit Plugin 0.20.0 nur die eingebauten Hinweiszeilen' ),
		false !== strpos( $p611_contract, 'höchstens zwei Tage' ),
		false !== strpos( $p611_fc, 'höchstens zwei Tage' ),
		false !== strpos( $p611_contract, '`application_confirm_days`' ) && false !== strpos( $p611_fc, '`application_confirm_days`' ),
		substr_count( $p611_fn, 'sepa|bank|manual' ) + substr_count( $p611_fn, 'method (sepa, bank' ),
		false !== strpos( $p611_handbook, 'After activation – and after an update while required items of the setup checklist are open – a notice' ),
	)
);

// P6-13: the real upgrade job compares the settings and what depends on them before and after.
$p613_src = (string) file_get_contents( $p607_root . '/tests/ci/upgrade-check.php' );
check(
	'P6-13 upgrade check compares Settings::all(), small business limits and minimum retention before/after',
	array( true, true, true, true ),
	array(
		false !== strpos( $p613_src, "settings of the previous version unchanged" ),
		false !== strpos( $p613_src, "'wpac_small_business_limits'" ) && false !== strpos( $p613_src, 'small business limits and warnings unchanged' ),
		false !== strpos( $p613_src, 'minimum_years' ) && false !== strpos( $p613_src, 'legal minimum retention of credit notes unchanged' ),
		false !== strpos( (string) file_get_contents( $p607_root . '/.github/workflows/ci.yml' ), 'php tests/ci/upgrade-check.php "$RUNNER_TEMP/wp" 127.0.0.1:8088 "$RUNNER_TEMP/before.json"' ),
	)
);

// AC-6 (contract 1.11.0): hooks see the refund of the source as refund_id, the booking key as refund_key.
$ac6_h = \WPAffiliateCaptain\Commissions\Ledger::hook_refund( array( 'source' => 'woocommerce', 'order_id' => '1', 'refund_id' => 'status-refund-1', 'source_refund_id' => '815' ) );
$ac6_p = \WPAffiliateCaptain\Commissions\Ledger::hook_refund( array( 'source' => 'x', 'order_id' => '1', 'refund_id' => 'r-1' ) );
$ac6_c = (string) file_get_contents( $p607_root . '/docs/CONTRACT.md' );
check(
	'AC-6 hook refund shape, WooCommerce hook registered, contract documents refund_key and source_refund_id',
	array( '815', 'status-refund-1', false, 'r-1', 'r-1', true, true, true ),
	array(
		$ac6_h['refund_id'],
		$ac6_h['refund_key'],
		array_key_exists( 'source_refund_id', $ac6_h ),
		$ac6_p['refund_id'],
		$ac6_p['refund_key'],
		false !== strpos( (string) file_get_contents( $p607_root . '/src/Integrations/WooCommerce.php' ), "add_action( 'woocommerce_order_fully_refunded', array( OrderSync::class, 'fully_refunded' ), 10, 2 );" ),
		false !== strpos( $ac6_c, "`\$refund['refund_key']`" ) && false !== strpos( $ac6_c, "'source_refund_id' =>" ),
		false !== strpos( $ac6_c, '**1.11.0** (nach Plugin 0.22.0, abwärtskompatibel)' ),
	)
);

/* SET-AC-32: ZUGFeRD / Factur-X – PDF/A-3b with the e-invoice embedded ------------------ */
$fx32_doc = static function ( $invoice = null ) {
	$pdf = new Pdf( array( 'title' => 'Gutschrift Łukasz', 'author' => 'Shop', 'created' => 1764000000 ) );
	$pdf->text( 50, 50, 'Größe (1) \\ 12,00 € Łódź', 12, true );
	$pdf->set_footer( 'Fußzeile' );
	$pdf->add_page();
	$pdf->text( 50, 50, 'Seite 2' );
	if ( $invoice ) {
		$pdf->embed_invoice( $invoice, 'factur-x.xml', 'EN 16931' );
	}
	return array( $pdf, $pdf->output() );
};
$fx32_xml          = '<?xml version="1.0" encoding="UTF-8"?><rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"><x>Müller &amp; Söhne</x></rsm:CrossIndustryInvoice>';
list( , $fx32_plain )        = $fx32_doc();
list( $fx32_pdf, $fx32_out ) = $fx32_doc( $fx32_xml );
// Ordinary documents are unchanged byte for byte (stored hashes of issued credit notes must still match).
check( 'SET-AC-32 ordinary PDF unchanged', 'a7ab61828d9fafe9398b299688f9447880cdb74af1b87c1bb35ffd2d1e5e503b', hash( 'sha256', $fx32_plain ) );
check( 'SET-AC-32 PDF/A is deterministic', hash( 'sha256', $fx32_out ), hash( 'sha256', $fx32_doc( $fx32_xml )[1] ) );
// Embedded file: decompress the stream after /Type /EmbeddedFile and compare.
preg_match( '#/Type /EmbeddedFile .*?/Length (\d+) >>\nstream\n#s', $fx32_out, $fx32_m, PREG_OFFSET_CAPTURE );
$fx32_embedded = $fx32_m ? gzuncompress( substr( $fx32_out, $fx32_m[0][1] + strlen( $fx32_m[0][0] ), (int) $fx32_m[1][0] ) ) : '';
preg_match( '#<\?xpacket begin=.*?<\?xpacket end="w"\?>#s', $fx32_out, $fx32_xmp );
$fx32_xmp = $fx32_xmp ? $fx32_xmp[0] : '';
preg_match_all( '#(\d+) 0 obj\n#', $fx32_out, $fx32_objs, PREG_OFFSET_CAPTURE );
preg_match( '#xref\n0 (\d+)\n0000000000 65535 f \n((?:\d{10} 00000 n \n)+)#', $fx32_out, $fx32_xref );
$fx32_offsets_ok = (bool) $fx32_xref;
foreach ( $fx32_xref ? explode( "\n", trim( $fx32_xref[2] ) ) : array() as $i => $row ) {
	$fx32_offsets_ok = $fx32_offsets_ok && 0 === strpos( substr( $fx32_out, (int) substr( $row, 0, 10 ) ), ( $i + 1 ) . ' 0 obj' );
}
check(
	'SET-AC-32 PDF/A-3b structure: header, catalog, output intent, associated file, XMP, trailer ID, xref',
	array( '%PDF-1.7', '', true, true, true, true, true, true, true, true, true, true, true, true ),
	array(
		substr( $fx32_out, 0, 8 ),
		$fx32_pdf->pdfa_skipped(),
		$fx32_xml === $fx32_embedded,
		1 === preg_match( '#/Type /Catalog /Pages 2 0 R /Metadata \d+ 0 R /OutputIntents \[<< /Type /OutputIntent /S /GTS_PDFA1 /OutputConditionIdentifier \(sRGB IEC61966-2\.1\) /Info \(sRGB IEC61966-2\.1\) /DestOutputProfile \d+ 0 R >>\] /Names << /EmbeddedFiles << /Names \[\(factur-x\.xml\) (\d+) 0 R\] >> >> /AF \[\1 0 R\]#', $fx32_out ),
		false !== strpos( $fx32_out, '/Type /Filespec /F (factur-x.xml) /UF (factur-x.xml) /EF << /F ' ) && false !== strpos( $fx32_out, '/AFRelationship /Alternative' ),
		false !== strpos( $fx32_out, '/Subtype /text#2Fxml' ) && false !== strpos( $fx32_out, '/Size ' . strlen( $fx32_xml ) . ' /CheckSum <' . md5( $fx32_xml ) . '>' ),
		false !== strpos( $fx32_xmp, '<pdfaid:part>3</pdfaid:part><pdfaid:conformance>B</pdfaid:conformance>' ) && false !== strpos( $fx32_xmp, '<fx:DocumentFileName>factur-x.xml</fx:DocumentFileName>' ) && false !== strpos( $fx32_xmp, '<fx:ConformanceLevel>EN 16931</fx:ConformanceLevel>' ),
		// Document information equals the XMP (title, author, subject with the original spelling, dates).
		false !== strpos( $fx32_xmp, '<rdf:li xml:lang="x-default">Gutschrift Łukasz</rdf:li>' ) && false !== strpos( $fx32_xmp, 'Original spelling: Größe (1) \\ 12,00 € Łódź' ) && false !== strpos( $fx32_xmp, '<xmp:CreateDate>2025-11-24T16:00:00+00:00</xmp:CreateDate>' ),
		false !== strpos( $fx32_out, "/CreationDate (D:20251124160000+00'00') /ModDate (D:20251124160000+00'00')" ),
		false === strpos( $fx32_xmp, 'Filter' ) && 1 === preg_match( '#/Type /Metadata /Subtype /XML /Length \d+ >>#', $fx32_out ),
		1 === preg_match( '#/Root 1 0 R /Info 5 0 R /ID \[<[0-9a-f]{32}> <[0-9a-f]{32}>\] >>#', $fx32_out ),
		// Every stream ends with an end-of-line before "endstream" that /Length does not count.
		0 === preg_match( '#[^\n]endstream#', $fx32_out ),
		$fx32_offsets_ok,
		(int) $fx32_xref[1] === count( $fx32_objs[0] ) + 1,
	)
);
// Fonts: embedded TrueType with the widths of the font program (Helvetica metrics of Liberation Sans).
$fx32_reg  = WPAffiliateCaptain\Payouts\PdfFont::load( false );
$fx32_bold = WPAffiliateCaptain\Payouts\PdfFont::load( true );
check(
	'SET-AC-32 embedded fonts (Captain Sans, Windows-1252 widths from hmtx)',
	array( 'CaptainSans-Regular', 224, 278, 667, 556, 556, 722, 32, 262176, true, true, true ),
	array(
		$fx32_reg['name'],
		count( $fx32_reg['widths'] ),
		$fx32_reg['widths'][32],
		$fx32_reg['widths'][65],
		$fx32_reg['widths'][0x80], // €
		$fx32_reg['widths'][0xE4], // ä
		$fx32_bold['widths'][65],
		$fx32_reg['flags'],
		$fx32_bold['flags'],
		1 === preg_match( '#/Type /Font /Subtype /TrueType /BaseFont /CaptainSans-Regular /FirstChar 32 /LastChar 255 /Widths \[278 #', $fx32_out ),
		false !== strpos( $fx32_out, '/FontFile2 ' ) && false !== strpos( $fx32_out, '/Length1 ' . strlen( $fx32_reg['data'] ) ),
		null === WPAffiliateCaptain\Payouts\PdfFont::parse( 'not a font' ),
	)
);
// The font files: renamed subset (OFL Reserved Font Names "Liberation"/"Arimo" not used as name), licence shipped.
$fx32_font = (string) file_get_contents( WPAffiliateCaptain\Payouts\PdfFont::file( false ) );
check(
	'SET-AC-32 font files and OFL text shipped, not excluded from the release',
	array( true, true, true, false ),
	array(
		false !== strpos( $fx32_font, mb_convert_encoding( 'CaptainSans-Regular', 'UTF-16BE', 'UTF-8' ) ),
		is_readable( dirname( __DIR__ ) . '/assets/fonts/OFL.txt' ) && false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/assets/fonts/OFL.txt' ), 'Reserved Font Name Liberation' ),
		is_readable( WPAffiliateCaptain\Payouts\PdfFont::file( true ) ),
		(bool) preg_match( '#^/?assets#m', (string) file_get_contents( dirname( __DIR__ ) . '/.distignore' ) ),
	)
);
// sRGB output intent profile: a valid ICC v2 display profile.
$fx32_icc = WPAffiliateCaptain\Payouts\PdfA::srgb_profile();
$fx32_tags = array();
for ( $i = 0, $n = unpack( 'N', substr( $fx32_icc, 128, 4 ) )[1]; $i < $n; $i++ ) {
	$rec                         = unpack( 'a4sig/Noff/Nlen', substr( $fx32_icc, 132 + 12 * $i, 12 ) );
	$fx32_tags[ $rec['sig'] ] = $rec['off'] + $rec['len'] <= strlen( $fx32_icc ) ? substr( $fx32_icc, $rec['off'], 4 ) : 'OUT';
}
check(
	'SET-AC-32 sRGB ICC profile',
	array( strlen( $fx32_icc ), 'acsp', 'mntrRGB XYZ ', 0x02100000, array( 'desc' => 'desc', 'cprt' => 'text', 'wtpt' => 'XYZ ', 'rXYZ' => 'XYZ ', 'gXYZ' => 'XYZ ', 'bXYZ' => 'XYZ ', 'rTRC' => 'curv', 'gTRC' => 'curv', 'bTRC' => 'curv' ) ),
	array( unpack( 'N', substr( $fx32_icc, 0, 4 ) )[1], substr( $fx32_icc, 36, 4 ), substr( $fx32_icc, 12, 12 ), unpack( 'N', substr( $fx32_icc, 8, 4 ) )[1], $fx32_tags )
);
// A CMYK picture (logo) cannot be PDF/A with the sRGB output intent: ordinary PDF, reason given.
$fx32_cmyk = new Pdf( array( 'title' => 'T', 'created' => 0 ) );
$fx32_jpeg = "\xFF\xD8" . "\xFF\xC0\x00\x11\x08\x00\x01\x00\x01\x04\x01\x11\x00\x02\x11\x00\x03\x11\x00\x04\x11\x00" . "\xFF\xDA";
$fx32_img  = Pdf::image_info( $fx32_jpeg );
$fx32_cmyk->image( $fx32_img, 50, 50, 10, 10 );
$fx32_cmyk->embed_invoice( $fx32_xml );
$fx32_cmyk_out = $fx32_cmyk->output();
check( 'SET-AC-32 CMYK image: no PDF/A, reason cmyk_image', array( 'DeviceCMYK', 'cmyk_image', '%PDF-1.4', false ), array( $fx32_img['cs'], $fx32_cmyk->pdfa_skipped(), substr( $fx32_cmyk_out, 0, 8 ), strpos( $fx32_cmyk_out, '/EmbeddedFile' ) ) );

// AU-05 / AU-10 / AU-11: documentation names what the code offers.
$au_doc  = static function ( $f ) {
	return (string) file_get_contents( dirname( __DIR__ ) . '/' . $f );
};
preg_match_all( '/^\tpublic function ([a-z_]+)\(/m', $au_doc( 'src/Cli/SettingsCommand.php' ), $au_m );
$au_hb   = $au_doc( 'docs/HANDBOOK.md' );
$au_cli  = array_values( array_filter( $au_m[1], static function ( $c ) use ( $au_hb ) { return false === strpos( $au_hb, '`wp wpac setting ' . $c ); } ) );
preg_match( "/const TOUCH_PARAMS = array\(([^)]*)\)/", $au_doc( 'src/Rest/RestApi.php' ), $au_tp );
preg_match_all( "/'([a-z_]+)'/", $au_tp[1], $au_tp );
$au_rest = $au_doc( 'docs/REST.md' );
$au_body = array_values( array_filter( array_diff( $au_tp[1], array( 'code', 'probe' ) ), static function ( $k ) use ( $au_rest ) { return false === strpos( $au_rest, ' ' . $k . '?' ); } ) );
preg_match( '/\*\*Wo der Kern `wpac_setting` mit Kontext aufruft\*\*.*?\n\n(.*?)\n\n/s', $au_doc( 'docs/CONTRACT.md' ), $au_ctx );
check(
	'AU-05/AU-10/AU-11 docs: every "wp wpac setting" command in the handbook, every /touch body field and paging in REST.md, method minimums in the wpac_setting context table',
	array( array(), array(), true, array( true, true, true ) ),
	array(
		$au_cli,
		$au_body,
		false !== strpos( $au_rest, '`per_page` (1–200, Standard 50)' ) && false !== strpos( $au_rest, '/me/commissions?page=&per_page=' ),
		array_map( static function ( $k ) use ( $au_ctx ) { return isset( $au_ctx[1] ) && false !== strpos( $au_ctx[1], '| `' . $k . '` |' ); }, array( 'min_payout_sepa_minor', 'min_payout_bank_minor', 'min_payout_manual_minor' ) ),
	)
);

// AU-14: every POT entry with a placeholder has a translator comment, and no comment hangs on a
// string without one (a comment on the wrong string). Runs against the committed POT.
$au14_pot = (string) file_get_contents( dirname( __DIR__ ) . '/languages/affiliate-captain.pot' );
$au14_ph  = '/%(?:\d+\$)?[-+ 0#]*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/';
$au14_no  = array();
$au14_odd = array();
foreach ( array_slice( preg_split( '/\n\s*\n/', $au14_pot ), 1 ) as $au14_e ) {
	$au14_tr = (bool) preg_match( '/^#\. translators:/mi', $au14_e );
	preg_match_all( '/^msgid(?:_plural)? "(.*)"$/m', $au14_e, $au14_m );
	$au14_id = implode( ' | ', $au14_m[1] );
	if ( '' === $au14_id ) {
		continue;
	}
	$au14_has = (bool) preg_match( $au14_ph, str_replace( '%%', '', $au14_id ) );
	if ( $au14_has && ! $au14_tr ) {
		$au14_no[] = $au14_id;
	} elseif ( $au14_tr && ! $au14_has ) {
		$au14_odd[] = $au14_id;
	}
}
check( 'AU-14 POT: placeholder strings without translator comment', array(), $au14_no );
check( 'AU-14 POT: translator comments on strings without a placeholder', array(), $au14_odd );

// AU-13: next to every .mo the PHP translation file of WordPress 6.5+ (OPcache), with the same
// messages (bin/i18n.py build writes both).
$au13_bad = array();
foreach ( (array) glob( dirname( __DIR__ ) . '/languages/*.mo' ) as $au13_mo ) {
	$au13_php = substr( $au13_mo, 0, -3 ) . '.l10n.php';
	$au13_n   = unpack( 'V', substr( (string) file_get_contents( $au13_mo ), 8, 4 ) )[1];
	$au13_arr = is_readable( $au13_php ) ? include $au13_php : null;
	if ( ! is_array( $au13_arr ) || ! isset( $au13_arr['messages'] ) || count( $au13_arr['messages'] ) !== $au13_n - 1 || empty( $au13_arr['plural-forms'] ) ) {
		$au13_bad[] = basename( $au13_php );
	}
}
check( 'AU-13 every .mo has a current .l10n.php', array(), $au13_bad );

echo "\n{$GLOBALS['wpac_count']} checks, {$GLOBALS['wpac_failures']} failures\n";
exit( $GLOBALS['wpac_failures'] ? 1 : 0 );
