<?php
/**
 * SET-AC-19a: minimum payout per payment method. Owner decision (30.11.2026): the higher of the
 * minimum payout (program) and the minimum of the payment method applies; the payment method at
 * the time of the payout run counts. Included from run.php (helpers check(), t() from there).
 *
 * @package WPAffiliateCaptain
 */

// phpcs:disable
use WPAffiliateCaptain\Affiliates\AffiliateRepository;
use WPAffiliateCaptain\Commissions\Ledger;
use WPAffiliateCaptain\Core\Fx;
use WPAffiliateCaptain\Core\Settings;
use WPAffiliateCaptain\Core\SettingsTransfer;
use WPAffiliateCaptain\Payouts\PayoutRequests;
use WPAffiliateCaptain\Payouts\PayoutService;
use WPAffiliateCaptain\Payouts\ProfileRepository;

echo "SET-AC-19a minimum payout per payment method\n";
global $wpdb;
$pm_keep = get_option( 'wpac_settings' );
$pm_set  = static function ( array $values ) {
	update_option( 'wpac_settings', array_merge( get_option( 'wpac_settings' ), $values ) );
	Settings::flush_cache();
};
$pm_set( array( 'payout_requests' => 1, 'currency' => 'EUR', 'exchange_rates' => 'USD=0.92', 'min_payout_currency' => '', 'min_payout_minor' => 5000, 'max_payout_minor' => 0, 'min_payout_sepa_minor' => 0, 'min_payout_bank_minor' => 0, 'min_payout_manual_minor' => 0, 'payout_method_manual' => 1, 'self_billing' => 0, 'vies_check' => 0, 'maintenance_mode' => 0 ) );

$pm_partner = static function ( $slug, array $profile = array() ) use ( $wpdb ) {
	$id = AffiliateRepository::create( array( 'name' => 'PM ' . $slug, 'email' => 'pm-' . $slug . '@example.de', 'status' => 'active' ) );
	ProfileRepository::save( $id, $profile + array( 'tax_status' => 'private', 'legal_name' => 'PM ' . $slug, 'address' => "Kai 5\n24103 Kiel", 'country' => 'DE', 'account_holder' => 'PM ' . $slug, 'iban' => 'DE89370400440532013000' ) );
	$wpdb->query( 'UPDATE ' . t( 'payout_profiles' ) . " SET updated_at = '2020-01-01 00:00:00' WHERE affiliate_id = " . (int) $id );
	return (int) $id;
};
$pm_earn = static function ( $aff, $order, $net ) {
	$r = wpac_record_sale( array( 'source' => 'test', 'order_id' => (string) $order, 'currency' => 'EUR', 'partner_code' => WPAffiliateCaptain\Codes\CodeRepository::main_code( $aff ), 'items' => array( array( 'item_id' => '1', 'product_id' => 10, 'name' => 'Kurs', 'net_minor' => $net ) ), 'customer' => array( 'user_id' => 0, 'email' => 'kunde-' . $order . '@example.de' ) ) );
	foreach ( (array) $r['commission_ids'] as $cid ) {
		Ledger::transition( (int) $cid, 'approved' );
	}
};
// Partners of a payout preview (the run): affiliate_id => [ min, reason code ].
$pm_run = static function () {
	$out = array();
	foreach ( PayoutService::preview( gmdate( 'Y-m-d' ), 'EUR' ) as $row ) {
		if ( $row['affiliate'] ) {
			$out[ (int) $row['affiliate']->id ] = $row['eligible'] ? '' : (string) $row['code'];
		}
	}
	return $out;
};

/* 1. Nothing set: the minimum payout alone (no profile needed). ------------------------------ */
$pm_sepa = $pm_partner( 'sepa' );
$pm_man  = $pm_partner( 'manual', array( 'payout_method' => 'manual', 'payment_details' => 'PayPal: pm@example.com' ) );
$pm_earn( $pm_sepa, 'pm-1', 70000 ); // 10 % = 70.00 €.
$pm_earn( $pm_man, 'pm-2', 70000 );
check( 'SET-AC-19a defaults: no own minimum per method → minimum payout (50 €) for both', array( 5000, 5000, 'program' ), array( Fx::min_payout( 'EUR', $pm_sepa ), Fx::min_payout( 'EUR', $pm_man ), Fx::min_payout_info( 'EUR', array( 'affiliate_id' => $pm_man ) )['source'] ) );

/* 2. Higher value wins: SEPA 100 € (above 50 €), other method 30 € (below 50 €). ------------- */
$pm_set( array( 'min_payout_sepa_minor' => 10000, 'min_payout_manual_minor' => 3000 ) );
check(
	'SET-AC-19a higher value applies: SEPA 100 € (method), other method 50 € (program), USD converted (100 € / 0.92), program context without partner unchanged',
	array( 10000, 'method', 5000, 'program', 10870, 5000 ),
	array( Fx::min_payout( 'EUR', $pm_sepa ), Fx::min_payout_info( 'EUR', array( 'affiliate_id' => $pm_sepa ) )['source'], Fx::min_payout( 'EUR', $pm_man ), Fx::min_payout_info( 'EUR', array( 'affiliate_id' => $pm_man ) )['source'], Fx::min_payout( 'USD', $pm_sepa ), Fx::min_payout( 'EUR' ) )
);
$pm_r = $pm_run();
check( 'SET-AC-19a payout run: SEPA partner with 70 € below its 100 € → not paid (below_minimum); other method with 70 € → paid', array( 'below_minimum', '' ), array( $pm_r[ $pm_sepa ] ?? null, $pm_r[ $pm_man ] ?? null ) );
check(
	'SET-AC-19a payout request and partner area use the same minimum (SEPA: 100 €)',
	array( true, true ),
	array( is_string( $pm_cr = PayoutRequests::can_request( AffiliateRepository::find( $pm_sepa ) ) ) && 1 === preg_match( '/100[.,]00/', (string) $pm_cr ), true === PayoutRequests::can_request( AffiliateRepository::find( $pm_man ) ) )
);

/* AU-06: a minimum of the payment method is not called "(partner program)" on the partner page. */
$pm_balance = new ReflectionMethod( WPAffiliateCaptain\Admin\Pages\AffiliatesPage::class, 'render_balance' );
$pm_balance->setAccessible( true );
ob_start();
$pm_balance->invoke( null, $pm_sepa );
$pm_html = (string) ob_get_clean();
check(
	'AU-06 partner page: SEPA minimum 100 € shown as minimum of the payment method, without "(partner program)"',
	array( true, true, false ),
	array( false !== strpos( $pm_html, 'Minimum payout for this partner: ' ), false !== strpos( $pm_html, '(minimum of the payment method)' ), false !== strpos( $pm_html, '(partner program)' ) )
);

/* AU-12: the payout run loads the profiles once, not once (or more) per partner. ------------- */
$pm_many = array();
foreach ( array( 'n1', 'n2', 'n3', 'n4' ) as $pm_i => $pm_slug ) {
	$pm_many[] = $pm_partner( $pm_slug );
	$pm_earn( end( $pm_many ), 'pm-n' . $pm_i, 120000 ); // 120 € above the SEPA minimum of 100 €.
}
// Profile reads while $run runs: [ reads of several partners (IN), single-partner reads (affiliate_id = …) ].
$pm_count = static function ( callable $run ) use ( $wpdb ) {
	$n                  = array( 0, 0 );
	$wpdb->before_query = static function ( $sql ) use ( &$n ) {
		if ( false !== stripos( (string) $sql, 'payout_profiles' ) ) {
			$n[0] += preg_match( '/affiliate_id\s+IN\s*\(/i', (string) $sql );
			$n[1] += preg_match( '/affiliate_id\s*=\s*\d/', (string) $sql );
		}
	};
	$run();
	$wpdb->before_query = null;
	return $n;
};
$pm_rows = array();
$pm_q    = $pm_count(
	static function () use ( &$pm_rows ) {
		$pm_rows = PayoutService::preview( gmdate( 'Y-m-d' ), 'EUR' );
	}
);
$pm_mins = array();
foreach ( $pm_rows as $pm_row ) {
	$pm_mins[ (int) $pm_row['affiliate']->id ] = $pm_row['min_minor'];
}
check( 'AU-12 preview(): one profile query for all partners (with SEPA minimum set); min_minor per row (SEPA 100 €, other method 50 €)', array( array( 1, 0 ), 10000, 5000 ), array( $pm_q, $pm_mins[ $pm_many[0] ] ?? null, $pm_mins[ $pm_man ] ?? null ) );
delete_transient( WPAffiliateCaptain\Admin\Admin::BLOCKED_CACHE );
$pm_blocked = array();
$pm_q       = $pm_count(
	static function () use ( &$pm_blocked ) {
		$pm_blocked = WPAffiliateCaptain\Admin\Admin::blocked_payouts();
	}
);
// Single reads only for the reasons put into words (at most 10 entries), none per partner of the run.
check( 'AU-12 blocked_payouts(): the run\'s one profile query, single reads at most for the 10 reasons shown', array( true, true ), array( 1 === $pm_q[0], $pm_q[1] <= min( 10, count( $pm_blocked ) ) ) );

/* 3. The method at the time of the run counts: SEPA partner switches to another method. ------ */
ProfileRepository::save( $pm_sepa, array( 'payout_method' => 'manual', 'payment_details' => 'Wise: pm-sepa@example.com' ) + array( 'tax_status' => 'private', 'legal_name' => 'PM sepa', 'address' => "Kai 5\n24103 Kiel", 'country' => 'DE' ) );
check( 'SET-AC-19a method changed before the run: the new method counts (50 €), the partner is paid', array( 5000, '' ), array( Fx::min_payout( 'EUR', $pm_sepa ), $pm_run()[ $pm_sepa ] ?? null ) );

/* 4. Saving: amounts parsed like the minimum payout; never above the maximum payout. --------- */
$pm_e  = array();
$pm_ok = Settings::sanitize( array_merge( Settings::all(), array( 'min_payout_bank' => '120,50', 'min_payout_sepa' => '', 'min_payout_manual' => 'abc' ) ), $pm_e );
check(
	'SET-AC-19a save: "120,50" → 12050, empty → 0, invalid → field error and stored value kept',
	array( 12050, 0, 3000, true ),
	array( $pm_ok['min_payout_bank_minor'], $pm_ok['min_payout_sepa_minor'], $pm_ok['min_payout_manual_minor'], isset( $pm_e['min_payout_manual'] ) )
);
$pm_e  = array();
$pm_hi = Settings::sanitize( array_merge( Settings::all(), array( 'max_payout' => '80', 'min_payout_bank' => '90' ) ), $pm_e );
check( 'SET-AC-19a save: a method minimum above the maximum payout (80 €) is rejected', array( true, 0 ), array( isset( $pm_e['min_payout_bank'] ), $pm_hi['min_payout_bank_minor'] ) );
$pm_c = SettingsTransfer::check( array( 'min_payout_bank_minor' => 9000, 'max_payout_minor' => 8000 ), Settings::all() );
check( 'SET-AC-19a import/WP-CLI: the field error is reported under the stored key', true, isset( $pm_c['errors']['min_payout_bank_minor'] ) );

// AU-02: an unchanged method minimum (90 €) rejects a lowered maximum payout (80 €), not itself.
$pm_set( array( 'min_payout_sepa_minor' => 9000 ) );
$pm_e  = array();
$pm_lo = Settings::sanitize( array_merge( Settings::all(), array( 'max_payout' => '80' ) ), $pm_e );
check( 'AU-02 save: lowered maximum payout (80 €) below the stored SEPA minimum (90 €) → error at the maximum, both keep their values', array( true, false, 0, 9000 ), array( isset( $pm_e['max_payout'] ), isset( $pm_e['min_payout_sepa'] ), $pm_lo['max_payout_minor'], $pm_lo['min_payout_sepa_minor'] ) );
$pm_e  = array();
$pm_lo = Settings::sanitize( array_merge( Settings::all(), array( 'max_payout' => '80', 'min_payout_sepa' => '90,00' ) ), $pm_e );
check( 'AU-02 save: the form sends the unchanged SEPA minimum along → still the maximum is rejected', array( true, false, 0, 9000 ), array( isset( $pm_e['max_payout'] ), isset( $pm_e['min_payout_sepa'] ), $pm_lo['max_payout_minor'], $pm_lo['min_payout_sepa_minor'] ) );
$pm_e  = array();
$pm_lo = Settings::sanitize( array_merge( Settings::all(), array( 'max_payout' => '80', 'min_payout_sepa' => '95' ) ), $pm_e );
check( 'AU-02 save: SEPA minimum changed too (95 €) → the changed minimum is rejected, the maximum is stored', array( false, true, 8000, 9000 ), array( isset( $pm_e['max_payout'] ), isset( $pm_e['min_payout_sepa'] ), $pm_lo['max_payout_minor'], $pm_lo['min_payout_sepa_minor'] ) );
$pm_c = SettingsTransfer::check( array( 'max_payout_minor' => 8000 ), Settings::all() );
check( 'AU-02 import/WP-CLI: lowered maximum below the stored SEPA minimum → error under max_payout_minor', array( true, false ), array( isset( $pm_c['errors']['max_payout_minor'] ), isset( $pm_c['errors']['min_payout_sepa_minor'] ) ) );
$pm_set( array( 'min_payout_sepa_minor' => 10000 ) );

// AU-17: the errors of the payout API for add-ons are translatable (no bare string literals).
check( 'AU-17 no untranslated WP_Error messages in the payout service', 0, preg_match_all( "/WP_Error\\(\\s*'[a-z_]+',\\s*['\"]/", (string) file_get_contents( WPAC_DIR . 'src/Payouts/PayoutService.php' ) ) );

/* 5. Program currency change converts the method minimums like the minimum payout. ----------- */
$pm_e  = array();
$pm_cc = Settings::sanitize( array_merge( Settings::all(), array( 'currency' => 'USD' ) ), $pm_e );
check( 'SET-AC-19a currency change EUR → USD: SEPA minimum 100 € converted with the rate (108.70 $)', 10870, (int) $pm_cc['min_payout_sepa_minor'] );

update_option( 'wpac_settings', $pm_keep );
Settings::flush_cache();
