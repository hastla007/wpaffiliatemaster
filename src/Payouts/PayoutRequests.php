<?php
/**
 * Payout requests by partners (in addition to payout runs).
 *
 * @package WPAffiliateCaptain
 */

namespace WPAffiliateCaptain\Payouts;

use WPAffiliateCaptain\Affiliates\AffiliateRepository;
use WPAffiliateCaptain\Core\Audit;
use WPAffiliateCaptain\Core\Db;
use WPAffiliateCaptain\Core\Money;
use WPAffiliateCaptain\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class PayoutRequests {

	/**
	 * Amount a payout would pay now (gross incl. VAT, with the same hold-backs as a payout:
	 * corrections still in review hold back their commission), in one currency.
	 *
	 * @param int    $affiliate_id Affiliate.
	 * @param string $currency     Currency ('' = program currency).
	 * @return int
	 */
	public static function available( $affiliate_id, $currency = '' ) {
		$currency = '' !== (string) $currency ? (string) $currency : (string) Settings::get( 'currency' );
		return (int) PayoutService::payable( (int) $affiliate_id, $currency )['payout_gross']; // Within the maximum payout (SET-AC-19).
	}

	/**
	 * Payable amounts per currency (only currencies with a positive balance), the program
	 * currency first.
	 *
	 * @param int $affiliate_id Affiliate.
	 * @return array currency => [ net, vat, gross, count ]
	 */
	public static function available_all( $affiliate_id ) {
		global $wpdb;
		$t          = Db::table( 'commissions' );
		$program    = strtoupper( (string) Settings::get( 'currency' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$currencies = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT currency FROM {$t} WHERE affiliate_id = %d AND status = 'approved' AND payout_id = 0", $affiliate_id ) );
		usort(
			$currencies,
			static function ( $a, $b ) use ( $program ) {
				if ( $program === $a || $program === $b ) {
					return $program === $a ? -1 : 1;
				}
				return strcmp( $a, $b );
			}
		);
		$out = array();
		foreach ( $currencies as $currency ) {
			$amounts = PayoutService::payable( (int) $affiliate_id, (string) $currency );
			if ( $amounts['net'] > 0 && $amounts['gross'] > 0 ) {
				$out[ strtoupper( (string) $currency ) ] = $amounts;
			}
		}
		return $out;
	}

	/**
	 * Currency a request is made in: the program currency when its balance reaches the minimum,
	 * otherwise the first other currency that does ('' = none reaches it). Under a maximum payout
	 * a currency with a payout that is not paid yet is skipped (P2-10: one payout per partner and
	 * currency at a time, so the limit cannot be bypassed by a request right after a payout).
	 *
	 * @param int $affiliate_id Affiliate.
	 * @return string
	 */
	public static function request_currency( $affiliate_id ) {
		foreach ( self::available_all( (int) $affiliate_id ) as $currency => $amounts ) {
			$min = \WPAffiliateCaptain\Core\Fx::min_payout( $currency, (int) $affiliate_id );
			if ( null !== $min && $amounts['payout_gross'] >= max( 1, (int) $min ) && ! PayoutService::waits_for_open_payout( (int) $affiliate_id, (string) $currency ) ) {
				return (string) $currency;
			}
		}
		return '';
	}

	/**
	 * Open request of a partner.
	 *
	 * @param int $affiliate_id Affiliate.
	 * @return object|null
	 */
	public static function open_for( $affiliate_id ) {
		global $wpdb;
		$t = Db::table( 'payout_requests' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE affiliate_id = %d AND status = 'requested' ORDER BY id DESC LIMIT 1", $affiliate_id ) );
	}

	/**
	 * Whether the partner may request now; returns an error message otherwise.
	 *
	 * @param object $aff Affiliate.
	 * @return true|string
	 */
	public static function can_request( $aff ) {
		if ( ! Settings::get( 'payout_requests' ) ) {
			return __( 'Payout requests are not enabled.', 'affiliate-captain' );
		}
		if ( 'active' !== $aff->status && 'paused' !== $aff->status ) {
			return __( 'Your partner account is not active.', 'affiliate-captain' );
		}
		if ( self::open_for( (int) $aff->id ) ) {
			return __( 'You already have an open payout request.', 'affiliate-captain' );
		}
		$profile = ProfileRepository::get( (int) $aff->id );
		if ( ! ProfileRepository::is_complete( $profile ) ) {
			return __( 'Please complete your payout details first.', 'affiliate-captain' );
		}
		// Do not offer a request that the payout would refuse anyway (operator data, terms, VIES).
		$code = '';
		if ( '' !== PayoutService::operator_missing() ) {
			$code = 'operator';
		} else {
			PayoutService::blocked_reason( (int) $aff->id, $profile, $code );
		}
		$partner_reasons = array(
			'maintenance'     => __( 'Payout requests are paused for maintenance. Please try again later.', 'affiliate-captain' ),
			'terms'           => __( 'Please accept the current partner terms first (see the notice above).', 'affiliate-captain' ),
			'vies'            => __( 'Your VAT ID could not be confirmed in the EU VIES database. Please check it under "Payout details".', 'affiliate-captain' ),
			'operator'        => __( 'Payouts are currently not possible for organisational reasons on our side. We are working on it – your balance is safe.', 'affiliate-captain' ),
			'operator_vat_id' => __( 'Payouts are currently not possible for organisational reasons on our side. We are working on it – your balance is safe.', 'affiliate-captain' ),
			'terms_page'      => __( 'Payouts are currently not possible for organisational reasons on our side. We are working on it – your balance is safe.', 'affiliate-captain' ),
			'vat_rate'        => __( 'Payouts are currently not possible for organisational reasons on our side. We are working on it – your balance is safe.', 'affiliate-captain' ),
		);
		if ( '' !== $code ) {
			return isset( $partner_reasons[ $code ] ) ? $partner_reasons[ $code ] : __( 'Please complete your payout details first.', 'affiliate-captain' );
		}
		// Like the payout: the net balance (without VAT) must reach the minimum, in any currency.
		if ( '' === self::request_currency( (int) $aff->id ) ) {
			foreach ( self::available_all( (int) $aff->id ) as $currency => $amounts ) {
				$min = \WPAffiliateCaptain\Core\Fx::min_payout( $currency, (int) $aff->id );
				if ( null !== $min && $amounts['gross'] >= max( 1, (int) $min ) && PayoutService::waits_for_open_payout( (int) $aff->id, (string) $currency ) ) {
					// P2-10: the last payout in this currency is not paid yet.
					return __( 'Your last payout is still being processed. You can request the next payout once it has been paid.', 'affiliate-captain' );
				}
				$max = \WPAffiliateCaptain\Core\Fx::max_payout( $currency, (int) $aff->id );
				if ( null !== $min && null !== $max && $max > 0 && $min > $max && $amounts['gross'] >= max( 1, (int) $min ) ) {
					// P2-11: the minimum of this currency is above the maximum payout (a setting on our side).
					return __( 'Payouts in this currency are currently not possible for organisational reasons on our side. We are working on it – your balance is safe.', 'affiliate-captain' );
				}
				if ( null !== $min && $amounts['gross'] >= max( 1, (int) $min ) ) {
					// Enough balance, but its oldest commission alone exceeds the maximum payout (SET-AC-19).
					return __( 'Your oldest open commission is larger than the maximum payout amount. Please contact us.', 'affiliate-captain' );
				}
			}
			$min = max( 0, (int) \WPAffiliateCaptain\Core\Fx::min_payout( (string) Settings::get( 'currency' ), (int) $aff->id ) ); // With the minimum of the payment method (SET-AC-19a).
			/* translators: %s: minimum */
			return sprintf( __( 'Your approved balance is below the minimum payout of %s.', 'affiliate-captain' ), Money::format( $min, Settings::get( 'currency' ) ) );
		}
		return true;
	}

	/**
	 * Create a request.
	 *
	 * @param object $aff Affiliate.
	 * @return int|\WP_Error
	 */
	public static function request( $aff ) {
		global $wpdb;
		$ok = self::can_request( $aff );
		if ( true !== $ok ) {
			return new \WP_Error( 'wpac_request', $ok );
		}
		try {
			$id = Db::transaction(
				static function () use ( $wpdb, $aff ) {
					// Serialize requests of the same partner (double click, two tabs): lock the partner row,
					// then check again for an open request before inserting.
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name only.
					$wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::table( 'affiliates' ) . ' WHERE id = %d FOR UPDATE', (int) $aff->id ) );
					if ( self::open_for( (int) $aff->id ) ) {
						return 0;
					}
					$currency = self::request_currency( (int) $aff->id );
					if ( '' === $currency ) {
						return 0;
					}
					$ok = $wpdb->insert(
						Db::table( 'payout_requests' ),
						array(
							'affiliate_id' => (int) $aff->id,
							'currency'     => $currency,
							'amount_minor' => self::available( (int) $aff->id, $currency ),
							'status'       => 'requested',
							'created_at'   => Db::now(),
						)
					);
					if ( ! $ok || ! (int) $wpdb->insert_id ) {
						throw new \WPAffiliateCaptain\Core\IntegrationException( 'db_payout_request', esc_html( $wpdb->last_error ) );
					}
					return (int) $wpdb->insert_id;
				}
			);
		} catch ( \Throwable $e ) {
			\WPAffiliateCaptain\Core\Log::exception( 'Payout request could not be saved', $e, array( 'affiliate' => (int) $aff->id ) );
			return new \WP_Error( 'wpac_request', __( 'The payout request could not be saved. Please try again.', 'affiliate-captain' ) );
		}
		if ( ! $id ) {
			return new \WP_Error( 'wpac_request', __( 'You already have an open payout request.', 'affiliate-captain' ) );
		}
		$req    = self::find( $id );
		$amount = (int) $req->amount_minor;
		Audit::log( 'payout_request.created', 'affiliate', (int) $aff->id, array( 'amount' => $amount, 'currency' => (string) $req->currency ) );
		$switched = \WPAffiliateCaptain\Affiliates\Notifications::switch_for_admin();
		try {
			\WPAffiliateCaptain\Affiliates\Notifications::send(
				'payout_request',
				\WPAffiliateCaptain\Affiliates\Notifications::admin_email(),
				/* translators: %s: partner */
				sprintf( __( 'Payout request from %s', 'affiliate-captain' ), $aff->name ),
				/* translators: 1: partner, 2: amount, 3: URL */
				sprintf( __( "%1\$s requested a payout of %2\$s.\n\n%3\$s", 'affiliate-captain' ), $aff->name, Money::format( $amount, (string) $req->currency ), admin_url( 'admin.php?page=wpac-payouts' ) ),
				array(
					'admin'        => true,
					'affiliate_id' => (int) $aff->id,
				)
			);
		} finally {
			\WPAffiliateCaptain\Core\Locale::restore( $switched );
		}
		return $id;
	}

	/**
	 * Process: create the payout now (period end = today).
	 *
	 * @param int $id Request.
	 * @return int|\WP_Error Payout ID.
	 */
	public static function process( $id ) {
		global $wpdb;
		$r = self::find( $id );
		if ( ! $r || 'requested' !== $r->status ) {
			return new \WP_Error( 'wpac_state', __( 'This request was already handled.', 'affiliate-captain' ) );
		}
		$blocked = PayoutService::blocked_reason( (int) $r->affiliate_id );
		if ( '' !== $blocked ) {
			return new \WP_Error( 'wpac_profile', $blocked );
		}
		try {
			// R13-N9: "Execute" and "Reject" clicked at the same time. The request row stays locked
			// until the payout is committed and the request settled with it: a parallel reject()
			// waits and then finds it processed – and a request rejected first is not paid.
			$payout_id = Db::transaction(
				static function () use ( $wpdb, $id, $r ) {
					$t = Db::table( 'payout_requests' );
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$t} WHERE id = %d FOR UPDATE", (int) $id ) );
					Db::check( 'Locking the payout request' );
					if ( 'requested' !== (string) $status ) {
						throw new \WPAffiliateCaptain\Core\IntegrationException( 'request_handled', 'The request was handled meanwhile.' );
					}
					$payout_id = PayoutService::create_for_affiliate( (int) $r->affiliate_id, wp_date( 'Y-m-d' ), $r->currency ); // Today in the site's time zone (cut-off, R12-M6).
					if ( $payout_id ) {
						self::fulfil( (int) $r->affiliate_id, (int) $payout_id, (string) $r->currency ); // Under the lock (again after the COMMIT: no-op).
					}
					return $payout_id;
				}
			);
		} catch ( \Throwable $e ) {
			if ( $e instanceof \WPAffiliateCaptain\Core\IntegrationException && 'request_handled' === $e->error_code ) {
				return new \WP_Error( 'wpac_state', __( 'This request was already handled.', 'affiliate-captain' ) );
			}
			if ( $e instanceof \WPAffiliateCaptain\Core\IntegrationException && in_array( $e->error_code, array( 'operator_data', 'not_eligible' ), true ) ) {
				// A missing precondition (e.g. your address or VAT ID): the message says what to fix.
				return new \WP_Error( 'wpac_payout', $e->getMessage() );
			}
			Audit::log( 'payout.failed', 'affiliate', (int) $r->affiliate_id, array( 'error' => $e->getMessage() ) );
			return new \WP_Error( 'wpac_payout', __( 'The payout could not be saved because of a technical error (details in the audit log). Nothing was booked; the request stays open.', 'affiliate-captain' ) );
		}
		if ( ! $payout_id ) {
			return new \WP_Error( 'wpac_balance', __( 'The approved balance is no longer above the minimum.', 'affiliate-captain' ) );
		}
		// create_for_affiliate() settles the open request (fulfil()).
		return $payout_id;
	}

	/**
	 * The partner's latest request if it was rejected (and no newer one exists), within 60 days.
	 *
	 * @param int $affiliate_id Partner.
	 * @return object|null
	 */
	public static function last_rejected( $affiliate_id ) {
		global $wpdb;
		$t = Db::table( 'payout_requests' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE affiliate_id = %d ORDER BY id DESC LIMIT 1", $affiliate_id ) );
		// The period starts with the rejection, not with the request (P2-06).
		$at = $r && ! empty( $r->processed_at ) && '0000-00-00 00:00:00' !== (string) $r->processed_at ? (string) $r->processed_at : ( $r ? (string) $r->created_at : '' );
		return $r && 'rejected' === $r->status && '' !== (string) $r->note && strtotime( $at . ' UTC' ) > time() - (int) \WPAffiliateCaptain\Core\Settings::get( 'payout_request_note_days' ) * DAY_IN_SECONDS ? $r : null;
	}

	/**
	 * Mark the open request of a partner as processed by a payout (also from regular runs).
	 *
	 * @param int $affiliate_id Partner.
	 * @param int    $payout_id    Payout.
	 * @param string $currency     Payout currency (a request is only settled in its own currency).
	 */
	public static function fulfil( $affiliate_id, $payout_id, $currency = '' ) {
		global $wpdb;
		$open = self::open_for( (int) $affiliate_id );
		if ( ! $open ) {
			return;
		}
		if ( '' !== $currency && isset( $open->currency ) && strtoupper( (string) $open->currency ) !== strtoupper( (string) $currency ) ) {
			return; // A payout in another currency does not pay this request.
		}
		$wpdb->update(
			Db::table( 'payout_requests' ),
			array(
				'status'       => 'processed',
				'payout_id'    => (int) $payout_id,
				'processed_at' => Db::now(),
				'processed_by' => get_current_user_id(),
			),
			array(
				'id'     => (int) $open->id,
				'status' => 'requested',
			)
		);
		Audit::log( 'payout_request.processed', 'payout', (int) $payout_id, array( 'request' => (int) $open->id ) );
	}

	/**
	 * Reject with reason (partner is notified).
	 *
	 * @param int    $id     Request.
	 * @param string $reason Reason.
	 * @return true|\WP_Error
	 */
	public static function reject( $id, $reason ) {
		global $wpdb;
		$r = self::find( $id );
		if ( ! $r || 'requested' !== $r->status ) {
			return new \WP_Error( 'wpac_state', __( 'This request was already handled.', 'affiliate-captain' ) );
		}
		if ( '' === trim( (string) $reason ) ) {
			return new \WP_Error( 'wpac_reason_required', __( 'Please enter a reason.', 'affiliate-captain' ) );
		}
		$updated = $wpdb->update(
			Db::table( 'payout_requests' ),
			array(
				'status'       => 'rejected',
				'note'         => Db::cut( sanitize_text_field( $reason ), 255 ),
				'processed_at' => Db::now(),
				'processed_by' => get_current_user_id(),
			),
			array(
				'id'     => (int) $id,
				'status' => 'requested', // Only an open request (it may have been processed meanwhile).
			)
		);
		if ( false === $updated ) {
			return new \WP_Error( 'wpac_db_error', __( 'The rejection could not be saved (database error). Nothing was changed; please try again.', 'affiliate-captain' ) );
		}
		if ( 1 !== (int) $updated ) {
			return new \WP_Error( 'wpac_state', __( 'This request was already handled or could not be updated. Please reload.', 'affiliate-captain' ) );
		}
		Audit::log( 'payout_request.rejected', 'affiliate', (int) $r->affiliate_id, array( 'reason' => $reason ) );
		$aff = AffiliateRepository::find( (int) $r->affiliate_id );
		if ( $aff ) {
			$wpac_locale = \WPAffiliateCaptain\Core\Locale::switch_for_affiliate( $aff );
			try {
				\WPAffiliateCaptain\Affiliates\Notifications::send(
					'payout_request_rejected',
					$aff->email,
					/* translators: %s: site name */
					sprintf( __( '[%s] Your payout request', 'affiliate-captain' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
					/* translators: 1: name, 2: reason */
					sprintf( __( "Hello %1\$s,\n\nyour payout request could not be processed.\n\n%2\$s", 'affiliate-captain' ), $aff->name, $reason ),
					array( 'affiliate_id' => (int) $aff->id )
				);
			} finally {
				\WPAffiliateCaptain\Core\Locale::restore( $wpac_locale );
			}
		}
		return true;
	}

	/**
	 * Find.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function find( $id ) {
		global $wpdb;
		$t = Db::table( 'payout_requests' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) );
	}

	/**
	 * Requests by status.
	 *
	 * @param string $status Status ('' = all).
	 * @param int    $affiliate_id Optional partner.
	 * @param int    $limit        Max rows (0 = all).
	 * @param int    $offset       Rows to skip (pages).
	 * @return array
	 */
	public static function query( $status = 'requested', $affiliate_id = 0, $limit = 200, $offset = 0 ) {
		global $wpdb;
		list( $where, $params ) = self::where( $status, $affiliate_id );
		$t   = Db::table( 'payout_requests' );
		$sql = "SELECT * FROM {$t} WHERE {$where} ORDER BY id DESC";
		if ( (int) $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = (int) $limit;
			$params[] = max( 0, (int) $offset );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $params ? $wpdb->get_results( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_results( $sql );
	}

	/**
	 * Number of requests by status (no limit).
	 *
	 * @param string $status       Status ('' = all).
	 * @param int    $affiliate_id Optional partner.
	 * @return int
	 */
	public static function count( $status = 'requested', $affiliate_id = 0 ) {
		global $wpdb;
		list( $where, $params ) = self::where( $status, $affiliate_id );
		$sql = 'SELECT COUNT(*) FROM ' . Db::table( 'payout_requests' ) . " WHERE {$where}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_var( $sql ) );
	}

	/**
	 * WHERE clause of query()/count().
	 *
	 * @param string $status       Status.
	 * @param int    $affiliate_id Partner.
	 * @return array [ where, params ]
	 */
	private static function where( $status, $affiliate_id ) {
		$where  = '1=1';
		$params = array();
		if ( $status ) {
			$where   .= ' AND status = %s';
			$params[] = $status;
		}
		if ( $affiliate_id ) {
			$where   .= ' AND affiliate_id = %d';
			$params[] = (int) $affiliate_id;
		}
		return array( $where, $params );
	}
}
