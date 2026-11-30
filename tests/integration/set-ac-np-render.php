<?php
/**
 * Findings of the Affiliate Captain Pro check on a real site (30.11.2026, NP-1 … NP-3): no
 * built-in PayPal note while that add-on feature is held back; partners see an add-on's own
 * label for its bookings (filter wpac_partner_entry_label, contract 1.12.0); headings of the
 * partner area tabs are h2. Included from run.php after the render files (r_render(), check()).
 *
 * @package WPAffiliateCaptain
 */

// phpcs:disable
use WPAffiliateCaptain\Affiliates\AffiliateRepository;
use WPAffiliateCaptain\Commissions\Ledger;
use WPAffiliateCaptain\Portal\Portal;

echo "NP-1 … NP-3 findings of the Pro check (PayPal note, booking label, headings)\n";
global $wpdb;
$np_keep_user = isset( $GLOBALS['test_user'] ) ? $GLOBALS['test_user'] : 0;
$np_keep_get  = $_GET;
$np_uid       = 914733;
$np_aff       = AffiliateRepository::create( array( 'name' => 'NP Partner', 'email' => 'np@example.de', 'status' => 'active' ) );
$wpdb->update( t( 'affiliates' ), array( 'user_id' => $np_uid ), array( 'id' => (int) $np_aff ) );
AffiliateRepository::clear_cache( (int) $np_aff );
$GLOBALS['test_users'][ $np_uid ] = (object) array( 'ID' => $np_uid, 'user_email' => 'np@example.de', 'display_name' => 'NP', 'user_login' => 'np', 'roles' => array( 'customer' ) );
$GLOBALS['test_user']             = $np_uid;

// NP-1: no built-in PayPal note.
check( 'NP-1 no built-in note for PayPal payouts', false, in_array( 'payout_method_paypal', wp_list_pluck( WPAffiliateCaptain\Admin\AddonHints::notes(), 'id' ), true ) );

// NP-2: a manual booking (e.g. a team commission of an add-on) with an internal reason.
$np_id   = Ledger::manual_adjustment( $np_aff, 'EUR', 200, 'intern: Team-Provision Bestellung 4711 von Partner 12' );
$np_rows = static function () use ( $np_aff ) {
	list( , $rows ) = Portal::export_rows( AffiliateRepository::find( $np_aff ), 'commissions', array( 'status' => '', 'from' => '', 'to' => '' ) );
	return wp_list_pluck( $rows, 3 );
};
$_GET    = array( 'wpac_tab' => 'commissions' );
$np_def  = r_render( array( Portal::class, 'render' ) );
$np_csv0 = $np_rows();
$np_lbl  = static function ( $label, $c ) use ( $np_id ) {
	return (int) $c->id === (int) $np_id ? '<b>Team commission</b> from your team' : $label;
};
add_filter( 'wpac_partner_entry_label', $np_lbl, 10, 2 );
$np_own  = r_render( array( Portal::class, 'render' ) );
$np_csv1 = $np_rows();
remove_filter( 'wpac_partner_entry_label', $np_lbl, 10 );
check(
	'NP-2 booking label: without filter the kind label, never the internal reason; with filter the add-on label (HTML removed) in table and CSV',
	array( true, false, false, true, true, false, true ),
	array(
		false !== strpos( $np_def[0], 'Correction (' ),
		false !== strpos( $np_def[0], 'Team-Provision Bestellung 4711' ),
		in_array( 'intern: Team-Provision Bestellung 4711 von Partner 12', $np_csv0, true ),
		false !== strpos( $np_own[0], 'Team commission from your team' ),
		in_array( 'Team commission from your team', $np_csv1, true ),
		false !== strpos( $np_own[0], '<b>Team commission' ),
		! is_wp_error( $np_id ),
	)
);

// NP-3: headings of the partner area are h2 (h1 is the page title of the theme).
$np_h3 = array();
foreach ( array( 'overview', 'statistics', 'links', 'promotion', 'commissions', 'payouts', 'privacy' ) as $np_tab ) {
	$_GET = array( 'wpac_tab' => $np_tab );
	$np_r = r_render( array( Portal::class, 'render' ) );
	if ( false !== strpos( $np_r[0], '<h3' ) ) {
		$np_h3[] = $np_tab;
	}
}
check( 'NP-3 no h3 in any partner area tab (headings are h2)', array(), $np_h3 );

$_GET                 = $np_keep_get;
$GLOBALS['test_user'] = $np_keep_user;
