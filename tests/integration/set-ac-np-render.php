<?php
/**
 * Findings of the Affiliate Captain Pro check on a real site (30.11.2026, NP-1 … NP-7): no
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

echo "NP-1 … NP-7 findings of the Pro check (PayPal note, booking label, headings, export filters)\n";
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
// AU-08: the same label in REST /me/commissions (RestApi::commission_data( $c, false )), the
// filter runs once per row; the admin view keeps the internal reason.
$np_rest  = new ReflectionMethod( WPAffiliateCaptain\Rest\RestApi::class, 'commission_data' );
$np_rest->setAccessible( true );
$np_row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . t( 'commissions' ) . ' WHERE id = %d', (int) $np_id ) );
$np_calls = 0;
$np_count = static function ( $label ) use ( &$np_calls ) {
	++$np_calls;
	return $label;
};
add_filter( 'wpac_partner_entry_label', $np_count, 5 );
$np_api0 = $np_rest->invoke( null, $np_row, false );
add_filter( 'wpac_partner_entry_label', $np_lbl, 10, 2 );
$np_own  = r_render( array( Portal::class, 'render' ) );
$np_csv1 = $np_rows();
$np_calls = 0;
$np_api1  = $np_rest->invoke( null, $np_row, false );
$np_calls1 = $np_calls;
$np_adm   = $np_rest->invoke( null, $np_row, true );
remove_filter( 'wpac_partner_entry_label', $np_lbl, 10 );
remove_filter( 'wpac_partner_entry_label', $np_count, 5 );
check(
	'AU-08 REST /me/commissions: without filter the kind label, with filter the add-on label without HTML, never the internal reason; filter once per row; admin sees the reason',
	array( true, 'Team commission from your team', 1, 'intern: Team-Provision Bestellung 4711 von Partner 12' ),
	array(
		'Manual booking' === $np_api0['description'],
		$np_api1['description'],
		$np_calls1,
		$np_adm['description'],
	)
);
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

// NP-3/NP-4: headings of the partner area start at h2 (h1 is the page title of the theme) and
// never skip a level (h3 only after an h2, no h4).
$np_bad = array();
foreach ( array( 'overview', 'statistics', 'links', 'promotion', 'commissions', 'payouts', 'privacy' ) as $np_tab ) {
	$_GET = array( 'wpac_tab' => $np_tab );
	$np_r = r_render( array( Portal::class, 'render' ) );
	preg_match_all( '/<h([1-6])[\s>]/', $np_r[0], $np_lv );
	$np_prev = 1;
	foreach ( array_map( 'intval', $np_lv[1] ) as $np_l ) {
		if ( $np_l > $np_prev + 1 || $np_l < 2 ) {
			$np_bad[] = $np_tab . ':h' . $np_l;
		}
		$np_prev = $np_l;
	}
}
check( 'NP-3/NP-4 heading order in every partner area tab: starts at h2, no skipped level', array(), $np_bad );

// NP-6: export_rows with an empty filter array = no filter, no notice.
$np_notes = array();
set_error_handler( static function ( $no, $msg ) use ( &$np_notes ) {
	$np_notes[] = $msg;
	return true;
} );
list( , $np_all ) = Portal::export_rows( AffiliateRepository::find( $np_aff ), 'commissions', array() );
restore_error_handler();
check( 'NP-6 export_rows without filters: no notice, all bookings (same as empty filters)', array( array(), count( $np_csv0 ) ), array( $np_notes, count( $np_all ) ) );

$_GET                 = $np_keep_get;
$GLOBALS['test_user'] = $np_keep_user;
