<?php
/**
 * AFF-CN-01/02 (contract 1.14.0): wpac_referral_param(), wpac_referral_link(), and the sale that
 * wpac_hold_until gets when the hold period restarts (Ledger::restart_hold()).
 *
 * @package WPAffiliateCaptain
 */

// phpcs:disable
use WPAffiliateCaptain\Commissions\Ledger;
use WPAffiliateCaptain\Core\Settings;

echo "AFF-CN: referral parameter and hold restart sale\n";

$cn_old = get_option( 'wpac_settings' );
update_option( 'wpac_settings', array_merge( (array) $cn_old, array( 'referral_param' => 'partner' ) ) );
Settings::flush_cache();
$cn_default = array( wpac_referral_param(), wpac_referral_link( 'ANNA 1' ), wpac_referral_link( 'X', 'https://example.org/kurs/?a=1' ), wpac_referral_link( '  ' ) );
update_option( 'wpac_settings', array_merge( (array) $cn_old, array( 'referral_param' => 'ref' ) ) );
Settings::flush_cache();
$cn_changed = array( wpac_referral_param(), wpac_referral_link( 'X', 'https://example.org/kurs/' ) );
update_option( 'wpac_settings', $cn_old );
Settings::flush_cache();
check(
	'AFF-CN-02 wpac_referral_param() and wpac_referral_link(): setting value, code encoded, other query args kept, empty code gives ""',
	array( array( 'partner', add_query_arg( 'partner', rawurlencode( 'ANNA 1' ), home_url( '/' ) ), 'https://example.org/kurs/?a=1&partner=X', '' ), array( 'ref', 'https://example.org/kurs/?ref=X' ) ),
	array( $cn_default, $cn_changed )
);

$cn_seen = array();
$cn_cb   = static function ( $hold, $sale ) use ( &$cn_seen ) {
	$cn_seen[] = $sale;
	return $hold;
};
add_filter( 'wpac_hold_until', $cn_cb, 10, 2 );
$cn_from = strtotime( '2030-05-01 08:00:00 UTC' );
Ledger::restart_hold( 'cnsrc', 'cn-1', $cn_from );
Ledger::restart_hold( 'cnsrc', 'cn-2', $cn_from, array( 'paid_at' => '2030-04-01 10:00:00', 'items' => array( array( 'item_id' => 'a', 'product_id' => 7 ) ), 'source' => 'other', 'hold_start' => 'paid' ) );
remove_filter( 'wpac_hold_until', $cn_cb, 10 );
check(
	'AFF-CN-01 restart_hold(): without sale items empty and paid_at = start; with sale its items and paid_at; source/order and hold_start/completed_at always set by the core',
	array(
		array( array(), '2030-05-01 08:00:00', 'completed', '2030-05-01 08:00:00', 'cnsrc', 'cn-1' ),
		array( 'a', '2030-04-01 10:00:00', 'completed', '2030-05-01 08:00:00', 'cnsrc', 'cn-2' ),
	),
	array(
		array( $cn_seen[0]['items'], $cn_seen[0]['paid_at'], $cn_seen[0]['hold_start'], $cn_seen[0]['completed_at'], $cn_seen[0]['source'], $cn_seen[0]['order_id'] ),
		array( $cn_seen[1]['items'][0]['item_id'], $cn_seen[1]['paid_at'], $cn_seen[1]['hold_start'], $cn_seen[1]['completed_at'], $cn_seen[1]['source'], $cn_seen[1]['order_id'] ),
	)
);
$cn_days = (int) Settings::get( 'hold_days' );
check(
	'AFF-CN-01 hold_until(): hold days count from completed_at when set, otherwise from paid_at',
	array( strtotime( '2030-05-01 08:00:00 UTC' ) + $cn_days * DAY_IN_SECONDS, strtotime( '2030-04-01 10:00:00 UTC' ) + $cn_days * DAY_IN_SECONDS ),
	array( Ledger::hold_until( array( 'paid_at' => '2030-04-01 10:00:00', 'completed_at' => '2030-05-01 08:00:00', 'hold_until' => '' ) ), Ledger::hold_until( array( 'paid_at' => '2030-04-01 10:00:00', 'hold_until' => '' ) ) )
);
