<?php
/**
 * Admin: partners (applications, profiles, codes, agreements, payout details).
 *
 * @package WPAffiliateCaptain
 */

namespace WPAffiliateCaptain\Admin\Pages;

use WPAffiliateCaptain\Admin\Admin;
use WPAffiliateCaptain\Affiliates\AffiliateRepository;
use WPAffiliateCaptain\Affiliates\Agreements;
use WPAffiliateCaptain\Affiliates\Groups;
use WPAffiliateCaptain\Codes\CodeRepository;
use WPAffiliateCaptain\Commissions\Ledger;
use WPAffiliateCaptain\Core\Audit;
use WPAffiliateCaptain\Core\Capabilities;
use WPAffiliateCaptain\Core\Csv;
use WPAffiliateCaptain\Core\Iban;
use WPAffiliateCaptain\Core\Money;
use WPAffiliateCaptain\Core\Settings;
use WPAffiliateCaptain\Payouts\ProfileRepository;
use WPAffiliateCaptain\Payouts\TaxHistory;
use WPAffiliateCaptain\Tracking\Tracker;

defined( 'ABSPATH' ) || exit;

final class AffiliatesPage {

	/**
	 * Handle actions.
	 *
	 * @param string $do Action.
	 */
	public static function handle( $do ) {
		$id = absint( Admin::post( 'id', 0 ) );
		switch ( $do ) {
			case 'affiliate_create':
				$input  = array(
					'name'     => sanitize_text_field( (string) Admin::post( 'name' ) ),
					'email'    => sanitize_text_field( (string) Admin::post( 'email' ) ),
					'website'  => esc_url_raw( (string) Admin::post( 'website' ) ),
					'channel'  => sanitize_text_field( (string) Admin::post( 'channel' ) ),
					'group_id' => absint( Admin::post( 'group_id', 0 ) ),
				);
				$result = AffiliateRepository::create( $input + array( 'status' => 'active' ) );
				if ( is_wp_error( $result ) ) {
					Admin::keep_form( 'affiliate_create', $input );
					Admin::back( $result->get_error_message(), 'error' );
				}
				// Welcome mail with the partner area link (and the set-password link for a new account).
				\WPAffiliateCaptain\Affiliates\Notifications::partner_created( (int) $result );
				Admin::back( __( 'Partner created and activated. The partner received a welcome e-mail with the link to the partner area.', 'affiliate-captain' ), 'success', Admin::url( 'wpac-affiliates', array( 'action' => 'edit', 'id' => $result ) ) );
				break;

			case 'user_link_resend':
				$result = AffiliateRepository::resend_user_link( $id );
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), 'error' );
				}
				Admin::back( __( 'The link to connect the existing customer account was sent to the partner again (valid for 7 days).', 'affiliate-captain' ) );
				break;

			case 'user_link_manual':
				$result = AffiliateRepository::link_user( $id, sanitize_text_field( (string) Admin::post( 'user' ) ) );
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), 'error' );
				}
				Admin::back( __( 'The WordPress user is now linked: the partner can log in to the partner area with it.', 'affiliate-captain' ) );
				break;

			case 'user_unlink':
				if ( ! AffiliateRepository::unlink_user( $id, 'manual' ) ) {
					Admin::back( __( 'This partner is not linked to a WordPress user.', 'affiliate-captain' ), 'error' );
				}
				Admin::back( __( 'The WordPress user was disconnected. The partner keeps all data; a new account can be linked.', 'affiliate-captain' ) );
				break;

			case 'terms_remind':
				$result = Agreements::start_reminders();
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), in_array( $result->get_error_code(), array( 'wpac_none', 'wpac_maintenance' ), true ) ? 'info' : 'error' );
				}
				/* translators: %d: number of partners */
				Admin::back( sprintf( _n( '%d partner without the current acceptance is asked by e-mail to accept the terms (sent in the background; nobody gets more than one reminder per week).', '%d partners without the current acceptance are asked by e-mail to accept the terms (sent in the background; nobody gets more than one reminder per week).', $result, 'affiliate-captain' ), $result ) );
				break;

			case 'broadcast_send':
				$result = \WPAffiliateCaptain\Affiliates\Notifications::start_broadcast( (string) Admin::post( 'broadcast_subject' ), sanitize_textarea_field( (string) Admin::post( 'broadcast_message' ) ), absint( Admin::post( 'broadcast_group', 0 ) ) );
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), 'error' );
				}
				/* translators: %d: number of partners */
				Admin::back( sprintf( _n( 'The e-mail is being sent to %d active partner in the background (partners who unsubscribed from announcements are skipped).', 'The e-mail is being sent to %d active partners in the background (partners who unsubscribed from announcements are skipped).', $result, 'affiliate-captain' ), $result ) );
				break;

			case 'affiliate_update':
				$cur   = AffiliateRepository::find( $id );
				$typed = array(
					'name'            => sanitize_text_field( (string) Admin::post( 'name' ) ),
					'email'           => sanitize_text_field( (string) Admin::post( 'email' ) ),
					'slug'            => sanitize_text_field( (string) Admin::post( 'slug' ) ),
					'website'         => sanitize_text_field( (string) Admin::post( 'website' ) ),
					'channel'         => sanitize_text_field( (string) Admin::post( 'channel' ) ),
					'group_id'        => absint( Admin::post( 'group_id', 0 ) ),
					'landing_page_id' => absint( Admin::post( 'landing_page_id', 0 ) ),
					'landing_message' => sanitize_textarea_field( (string) Admin::post( 'landing_message' ) ),
				);
				// Everything is checked before anything is saved (all or nothing, P5-09): e-mail,
				// recruiting partner and field lengths. On an error the input is kept and the
				// message is shown at its field.
				$errors = array();
				$email  = sanitize_email( $typed['email'] );
				$new_email = $cur && strtolower( $typed['email'] ) !== strtolower( (string) $cur->email );
				if ( $new_email && ! self::may_change_email( $cur ) ) {
					// The address decides which account can be linked and where security alerts go:
					// with account access or payout details it is as sensitive as the bank details (R14-S1).
					$errors['email'] = __( 'Changing the e-mail address of a partner with partner area access or payout details needs the payout permission. Nothing was saved.', 'affiliate-captain' );
				} elseif ( $new_email && ( '' === $email || ! is_email( $email ) ) ) {
					$errors['email'] = __( 'Please enter a valid e-mail address.', 'affiliate-captain' );
				} elseif ( $new_email ) {
					$other = AffiliateRepository::find_by_email( $email );
					if ( $other && (int) $other->id !== $id ) {
						$errors['email'] = __( 'This e-mail address is already used by another partner account.', 'affiliate-captain' );
					}
				}
				// Recruiting partner (sub-affiliate add-ons).
				$recruiter = null;
				if ( null !== Admin::post( 'referred_by', null ) ) {
					$raw                  = sanitize_text_field( (string) Admin::post( 'referred_by' ) );
					$typed['referred_by'] = $raw;
					$recruiter            = AffiliateRepository::resolve_input( $raw );
					$problem              = '' !== trim( $raw ) && ! $recruiter
						? new \WP_Error( 'wpac_invalid_recruiter', __( 'The recruiting partner does not exist.', 'affiliate-captain' ) )
						: AffiliateRepository::recruiter_problem( $id, $recruiter );
					if ( $problem ) {
						$errors['referred_by'] = $problem->get_error_message();
					}
				}
				if ( '' === trim( $typed['name'] ) ) {
					$errors['name'] = __( 'Please enter a name.', 'affiliate-captain' );
				}
				foreach ( array( 'name', 'website', 'channel', 'landing_message' ) as $field ) {
					$problem = AffiliateRepository::length_problem( array( $field => 'website' === $field ? esc_url_raw( $typed[ $field ] ) : $typed[ $field ] ) );
					if ( $problem ) {
						$errors[ $field ] = $problem->get_error_message();
					}
				}
				if ( $errors ) {
					self::back_with_profile_errors( $id, $typed, $errors );
				}
				$saved = AffiliateRepository::update(
					$id,
					array(
						'name'            => $typed['name'],
						'website'         => $typed['website'],
						'channel'         => $typed['channel'],
						'group_id'        => $typed['group_id'],
						'slug'            => $typed['slug'],
						'landing_page_id' => $typed['landing_page_id'],
						'landing_message' => $typed['landing_message'],
					)
				);
				if ( is_wp_error( $saved ) ) {
					self::back_with_profile_errors( $id, $typed, array( '' => $saved->get_error_message() ) );
				}
				if ( null !== $recruiter ) {
					$changed = AffiliateRepository::set_referred_by( $id, $recruiter ); // Audited (affiliate.referred_by).
					if ( is_wp_error( $changed ) ) {
						Admin::back( $changed->get_error_message(), 'error' );
					}
				}
				if ( $new_email ) {
					$changed = AffiliateRepository::set_email( $id, $email );
					if ( is_wp_error( $changed ) ) {
						Admin::back( $changed->get_error_message(), 'error' );
					}
				}
				if ( null !== Admin::post( 'wpac_locale', null ) && ! \WPAffiliateCaptain\Core\Locale::set_partner( $id, sanitize_text_field( (string) Admin::post( 'wpac_locale' ) ) ) ) {
					Admin::back( __( 'This language is not installed on this site. The other changes were saved.', 'affiliate-captain' ), 'error' );
				}
				// A taken (or too long) slug is stored with a suffix: say which one (P5-09).
				$adjusted = AffiliateRepository::adjusted_slug( $id, $typed['slug'] );
				if ( null !== $adjusted ) {
					/* translators: 1: entered vanity slug, 2: stored vanity slug */
					Admin::back( sprintf( __( 'Partner saved. The vanity slug "%1$s" is already taken (or too long), so "%2$s" was stored. Change it if you prefer another one.', 'affiliate-captain' ), sanitize_title( $typed['slug'] ), $adjusted ), 'warning' );
				}
				Admin::back( __( 'Partner saved.', 'affiliate-captain' ) );
				break;

			case 'affiliate_status':
				$result = AffiliateRepository::set_status( $id, sanitize_key( Admin::post( 'status' ) ), sanitize_text_field( Admin::post( 'reason' ) ) );
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), 'error' );
				}
				if ( 'terminated' === sanitize_key( Admin::post( 'status' ) ) && 'reject' === Settings::get( 'terminated_open' ) ) {
					list( $exported ) = \WPAffiliateCaptain\Payouts\PayoutService::query(
						array(
							'affiliate_id' => $id,
							'status'       => 'exported',
							'limit'        => 50,
						)
					);
					if ( $exported ) {
						// These may already be at the bank: the operator decides (cancel if not executed).
						Admin::back( __( 'Status updated. Payouts that were not exported yet were cancelled. These payouts were already exported – if the bank did not execute them, cancel them under Payouts:', 'affiliate-captain' ), 'warning', '', wp_list_pluck( $exported, 'number' ) );
					}
				}
				Admin::back( __( 'Status updated.', 'affiliate-captain' ) );
				break;

			case 'restriction':
				if ( 'lift' === sanitize_key( Admin::post( 'decision' ) ) ) {
					$r = \WPAffiliateCaptain\Privacy\Restriction::get( $id );
					if ( $r && \WPAffiliateCaptain\Privacy\Restriction::ERASURE === $r['kind'] ) {
						Admin::back( __( 'A restriction after an erasure request ends automatically with the retention period.', 'affiliate-captain' ), 'error' );
					}
					\WPAffiliateCaptain\Privacy\Restriction::remove( $id, \WPAffiliateCaptain\Privacy\Restriction::REQUEST );
					Admin::back( __( 'Restriction lifted.', 'affiliate-captain' ) );
				}
				$note = sanitize_text_field( Admin::post( 'note' ) );
				if ( '' === $note ) {
					Admin::back( __( 'Please enter a reason.', 'affiliate-captain' ), 'error' );
				}
				if ( ! \WPAffiliateCaptain\Privacy\Restriction::add( $id, \WPAffiliateCaptain\Privacy\Restriction::REQUEST, $note ) ) {
					Admin::back( __( 'The restriction could not be saved. Nothing was changed; please try again.', 'affiliate-captain' ), 'error' );
				}
				Admin::back( __( 'Processing is restricted: no new attributions, no report mails, no reactivation.', 'affiliate-captain' ) );
				break;

			case 'public_change':
				$resolved = AffiliateRepository::resolve_public_change( $id, 'approve' === sanitize_key( Admin::post( 'decision' ) ) );
				if ( is_wp_error( $resolved ) ) {
					Admin::back( $resolved->get_error_message(), 'error' );
				}
				Admin::back( __( 'Decision saved; the partner was informed.', 'affiliate-captain' ) );
				break;

			case 'code_request':
				self::handle_code_request();
				break;

			case 'code_create':
			case 'code_batch':
			case 'code_status':
			case 'code_coupon':
			case 'code_coupon_create':
			case 'code_export':
				self::handle_code( $do, $id );
				break;

			case 'vies_check':
			case 'dunning_send':
			case 'repayment':
			case 'balance_writeoff':
			case 'tax_approve':
			case 'tax_reject':
			case 'bank_approve':
			case 'bank_reject':
			case 'profile_update':
			case 'withholding_update':
				self::handle_payout_data( $do, $id );
				break;
		}
	}

	/**
	 * Approve or reject a partner's code request (CodeRequests, since 0.15.0).
	 */
	private static function handle_code_request() {
		$row_id = absint( Admin::post( 'request_id', 0 ) );
		if ( 'approve' === sanitize_key( Admin::post( 'decision' ) ) ) {
			$result = \WPAffiliateCaptain\Codes\CodeRequests::approve(
				$row_id,
				array(
					'make_main'     => (bool) Admin::post( 'make_main' ),
					'coupon'        => sanitize_key( Admin::post( 'coupon' ) ),
					'discount_type' => sanitize_key( Admin::post( 'discount_type' ) ),
					'amount'        => sanitize_text_field( (string) Admin::post( 'amount' ) ),
				)
			);
			if ( is_wp_error( $result ) ) {
				Admin::back( $result->get_error_message(), 'error' );
			}
			/* translators: %s: code */
			$message = sprintf( __( 'Code %s approved and active; the partner was informed.', 'affiliate-captain' ), $result['code'] );
			if ( Admin::post( 'make_main' ) ) {
				$message .= ' ' . __( 'It is the main code now; the earlier codes stay valid.', 'affiliate-captain' );
			}
			Admin::back( $message, $result['warnings'] ? 'warning' : 'success', '', $result['warnings'] );
		}
		$result = \WPAffiliateCaptain\Codes\CodeRequests::reject( $row_id, (string) Admin::post( 'reason' ) );
		if ( is_wp_error( $result ) ) {
			Admin::back( $result->get_error_message(), 'error' );
		}
		Admin::back( __( 'Code request rejected; the partner was informed.', 'affiliate-captain' ) );
	}

	/**
	 * Open code requests with the approve and reject forms (Partners page and partner detail).
	 *
	 * @param int $affiliate_id Only this partner (0 = all).
	 */
	private static function render_code_requests( $affiliate_id = 0 ) {
		$rows = $affiliate_id ? array_filter( array( \WPAffiliateCaptain\Codes\CodeRequests::open_for( $affiliate_id ) ) ) : \WPAffiliateCaptain\Codes\CodeRequests::open_all( 50 );
		if ( ! $rows ) {
			return;
		}
		$coupons = \WPAffiliateCaptain\Integrations\WooCommerce\CouponLink::can_create();
		echo '<div class="notice notice-warning inline wpac-code-requests" id="wpac-code-requests"><h2>' . esc_html__( 'Requested partner codes', 'affiliate-captain' ) . '</h2>';
		if ( ! $affiliate_id ) {
			$total = \WPAffiliateCaptain\Codes\CodeRequests::open_count();
			if ( $total > count( $rows ) ) {
				/* translators: 1: shown, 2: total */
				echo '<p class="description">' . esc_html( sprintf( __( 'The oldest %1$d of %2$d requests are shown.', 'affiliate-captain' ), count( $rows ), $total ) ) . '</p>';
			}
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Partner', 'affiliate-captain' ) . '</th><th scope="col">' . esc_html__( 'Requested code', 'affiliate-captain' ) . '</th><th scope="col">' . esc_html__( 'Current main code', 'affiliate-captain' ) . '</th><th scope="col">' . esc_html__( 'Approve', 'affiliate-captain' ) . '</th><th scope="col">' . esc_html__( 'Reject', 'affiliate-captain' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$aff  = AffiliateRepository::find( (int) $r->affiliate_id );
			$main = CodeRepository::main_row( (int) $r->affiliate_id );
			$rid  = (int) $r->id;
			echo '<tr><td><a href="' . esc_url( Admin::url( 'wpac-affiliates', array( 'action' => 'edit', 'id' => (int) $r->affiliate_id ) ) ) . '">' . esc_html( $aff ? $aff->name : '#' . (int) $r->affiliate_id ) . '</a>';
			if ( $aff && 'active' !== $aff->status ) {
				echo '<br><small>' . esc_html( $aff->status ) . '</small>';
			}
			echo '<br><small>' . esc_html( Admin::date( $r->created_at, true ) ) . '</small></td>';
			echo '<td><code>' . esc_html( $r->code ) . '</code></td><td>' . ( $main ? '<code>' . esc_html( $main->code ) . '</code>' . ( '' !== (string) $main->coupon_code ? '<br><small>' . esc_html( sprintf( /* translators: %s: coupon code */ __( 'coupon %s', 'affiliate-captain' ), $main->coupon_code ) ) . '</small>' : '' ) : '—' ) . '</td><td>';
			Admin::form_open( 'code_request' );
			echo '<input type="hidden" name="request_id" value="' . esc_attr( (string) $rid ) . '"><input type="hidden" name="decision" value="approve">';
			echo '<label><input type="checkbox" name="make_main" value="1"> ' . esc_html( $main ? sprintf( /* translators: %s: current main code */ __( 'Make main code (the current main code %s stays valid)', 'affiliate-captain' ), $main->code ) : __( 'Make main code', 'affiliate-captain' ) ) . '</label><br>';
			if ( $coupons ) {
				echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'WooCommerce coupon', 'affiliate-captain' ) . '</legend>';
				echo '<label><input type="radio" name="coupon" value="" checked> ' . esc_html__( 'No coupon change', 'affiliate-captain' ) . '</label><br>';
				if ( $main && '' !== (string) $main->coupon_code ) {
					/* translators: 1: coupon code, 2: new code */
					echo '<label><input type="radio" name="coupon" value="rename"> ' . esc_html( sprintf( __( 'Rename the coupon %1$s to %2$s and link it to the new code', 'affiliate-captain' ), $main->coupon_code, $r->code ) ) . '</label><br>';
				}
				echo '<label><input type="radio" name="coupon" value="create"> ' . esc_html__( 'Create a WooCommerce coupon with this code:', 'affiliate-captain' ) . '</label> ';
				echo '<label class="screen-reader-text" for="wpac-cr-type-' . esc_attr( (string) $rid ) . '">' . esc_html__( 'Discount type', 'affiliate-captain' ) . '</label><select name="discount_type" id="wpac-cr-type-' . esc_attr( (string) $rid ) . '"><option value="percent">' . esc_html__( 'Percentage discount', 'affiliate-captain' ) . '</option><option value="fixed_cart">' . esc_html__( 'Fixed cart discount', 'affiliate-captain' ) . '</option></select> ';
				echo '<label>' . esc_html__( 'Amount', 'affiliate-captain' ) . ' <input type="text" inputmode="decimal" name="amount" size="5"></label></fieldset>';
			}
			echo '<button class="button button-primary">' . esc_html__( 'Approve', 'affiliate-captain' ) . '</button></form></td><td>';
			Admin::form_open( 'code_request' );
			echo '<input type="hidden" name="request_id" value="' . esc_attr( (string) $rid ) . '"><input type="hidden" name="decision" value="reject">';
			echo '<label for="wpac-cr-reason-' . esc_attr( (string) $rid ) . '">' . esc_html__( 'Reason (sent to the partner)', 'affiliate-captain' ) . '</label><br><input type="text" name="reason" id="wpac-cr-reason-' . esc_attr( (string) $rid ) . '" required maxlength="500" class="regular-text"><br>';
			echo '<button class="button">' . esc_html__( 'Reject', 'affiliate-captain' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Handle the partner code actions (codes, batches, coupons, export).
	 *
	 * @param string $do Action.
	 * @param int    $id Affiliate ID.
	 */
	private static function handle_code( $do, $id ) {
		switch ( $do ) {
			case 'code_create':
				$wish   = sanitize_text_field( Admin::post( 'code' ) );
				$check  = CodeRepository::check_coupon( (string) Admin::post( 'coupon_code' ) );
				if ( is_wp_error( $check ) ) {
					Admin::back( $check->get_error_message(), 'error' );
				}
				$result = CodeRepository::create(
					$id,
					'' !== $wish ? $wish : CodeRepository::random_code(),
					array(
						'coupon_code' => Admin::post( 'coupon_code' ),
						'usage_limit' => absint( Admin::post( 'usage_limit', 0 ) ),
						'expires_at'  => sanitize_text_field( Admin::post( 'expires_at' ) ),
						'strict'      => true,
					)
				);
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), 'error' );
				}
				\WPAffiliateCaptain\Integrations\WooCommerce\CouponLink::remember( (int) $result, (string) Admin::post( 'coupon_code' ) );
				Admin::back( __( 'Code created.', 'affiliate-captain' ) );
				break;

			case 'code_batch':
				list( $batch, $ids ) = CodeRepository::create_batch(
					$id,
					absint( Admin::post( 'count', 10 ) ),
					sanitize_text_field( Admin::post( 'prefix' ) ),
					array(
						'usage_limit' => absint( Admin::post( 'usage_limit', 1 ) ),
						'expires_at'  => sanitize_text_field( Admin::post( 'expires_at' ) ),
					)
				);
				/* translators: 1: count, 2: batch */
				Admin::back( sprintf( _n( '%1$d code created (batch %2$s).', '%1$d codes created (batch %2$s).', count( $ids ), 'affiliate-captain' ), count( $ids ), $batch ) );
				break;

			case 'code_status':
				if ( ! CodeRepository::set_status( absint( Admin::post( 'code_id' ) ), sanitize_key( Admin::post( 'status' ) ) ) ) {
					// A requested code is decided with Approve/Reject only (checks and history, R15-S6).
					Admin::back( __( 'This code cannot be changed here. A requested code is approved or rejected in the list of code requests.', 'affiliate-captain' ), 'error' );
				}
				Admin::back( __( 'Code updated.', 'affiliate-captain' ) );
				break;

			case 'code_coupon':
				$check = CodeRepository::check_coupon( (string) Admin::post( 'coupon_code' ), absint( Admin::post( 'code_id' ) ) );
				if ( is_wp_error( $check ) ) {
					Admin::back( $check->get_error_message(), 'error' );
				}
				$before = CodeRepository::find( absint( Admin::post( 'code_id' ) ) );
				CodeRepository::set_coupon( absint( Admin::post( 'code_id' ) ), sanitize_text_field( Admin::post( 'coupon_code' ) ) );
				if ( $before && '' !== (string) $before->coupon_code && CodeRepository::normalize_coupon( (string) $before->coupon_code ) !== CodeRepository::normalize_coupon( sanitize_text_field( Admin::post( 'coupon_code' ) ) ) ) {
					// Unlinked or moved to another coupon: the old coupon forgets the row (R13-M2).
					\WPAffiliateCaptain\Integrations\WooCommerce\CouponLink::forget_code( (int) $before->id, (string) $before->coupon_code );
				}
				\WPAffiliateCaptain\Integrations\WooCommerce\CouponLink::remember( absint( Admin::post( 'code_id' ) ), sanitize_text_field( Admin::post( 'coupon_code' ) ) );
				Admin::back( __( 'Coupon link updated.', 'affiliate-captain' ) );
				break;

			case 'code_coupon_create':
				$input  = array(
					'code_id'        => absint( Admin::post( 'code_id', 0 ) ),
					'coupon_code'    => sanitize_text_field( (string) Admin::post( 'coupon_code' ) ),
					'discount_type'  => sanitize_key( Admin::post( 'discount_type' ) ),
					'amount'         => sanitize_text_field( (string) Admin::post( 'amount' ) ),
					'expires'        => sanitize_text_field( (string) Admin::post( 'expires' ) ),
					'usage_limit'    => absint( Admin::post( 'usage_limit', 0 ) ),
					'individual_use' => (bool) Admin::post( 'individual_use' ),
				);
				$result = \WPAffiliateCaptain\Integrations\WooCommerce\CouponLink::create_for_partner( $id, $input );
				if ( is_wp_error( $result ) ) {
					Admin::keep_form( 'coupon_create_' . $id, $input );
					Admin::back( $result->get_error_message(), 'error' );
				}
				/* translators: %s: coupon code */
				Admin::back( sprintf( __( 'Coupon "%s" created in WooCommerce and linked to the partner.', 'affiliate-captain' ), $result['coupon'] ) );
				break;

			case 'code_export':
				list( $rows ) = CodeRepository::query(
					array(
						'affiliate_id' => $id,
						'batch'        => sanitize_key( Admin::post( 'batch' ) ),
						'limit'        => 100000,
					)
				);
				$out = array();
				foreach ( $rows as $r ) {
					$out[] = array( $r->code, $r->coupon_code, $r->batch, $r->usage_count, $r->usage_limit, $r->expires_at, $r->status );
				}
				Audit::log( 'code.exported', 'affiliate', $id, array( 'count' => count( $out ) ) );
				Csv::download( 'partner-codes-' . $id . '.csv', array( 'code', 'coupon', 'batch', 'used', 'limit', 'expires_at', 'status' ), $out );
				break;
		}
	}

	/**
	 * Handle the payout data actions (VIES, dunning, repayment, write-off, tax data, payout details).
	 *
	 * @param string $do Action.
	 * @param int    $id Affiliate ID.
	 */
	private static function handle_payout_data( $do, $id ) {
		switch ( $do ) {
			case 'vies_check':
				if ( \WPAffiliateCaptain\Privacy\Restriction::is_restricted( $id ) ) {
					Admin::back( __( 'The processing of this partner\'s data is restricted (Art. 18 GDPR): the VAT ID is not sent to VIES.', 'affiliate-captain' ), 'error' );
				}
				$r = \WPAffiliateCaptain\Payouts\Vies::check( $id );
				if ( ! $r ) {
					$profile = ProfileRepository::get( $id );
					Admin::back( $profile && '' !== (string) $profile->vat_id ? __( 'The VAT ID could not be checked (the VIES check may be switched off in the settings).', 'affiliate-captain' ) : __( 'No VAT ID stored.', 'affiliate-captain' ), 'error' );
				}
				$vies = array(
					'valid'          => array( 'success', __( 'VIES confirms the VAT ID as valid.', 'affiliate-captain' ) ),
					'invalid'        => array( 'error', __( 'According to VIES, the VAT ID is NOT valid. Credit notes with VAT or reverse charge to this partner are blocked until the partner corrects it.', 'affiliate-captain' ) ),
					'unavailable'    => array( 'warning', __( 'VIES could not be reached (the service of the EU or of the member state is down). Nothing was changed; the check is repeated automatically.', 'affiliate-captain' ) ),
					'not_applicable' => array( 'info', __( 'Not an EU VAT ID – VIES cannot check it.', 'affiliate-captain' ) ),
				);
				$res  = isset( $vies[ $r['status'] ] ) ? $vies[ $r['status'] ] : array( 'warning', (string) $r['status'] );
				Admin::back( $res[1], $res[0] );
				break;

			case 'dunning_send':
				// The level shown on the button: a form submitted twice sends nothing the second time.
				$level = \WPAffiliateCaptain\Commissions\Dunning::remind( $id, sanitize_text_field( Admin::post( 'currency' ) ), absint( Admin::post( 'level', 0 ) ) );
				if ( is_wp_error( $level ) ) {
					Admin::back( $level->get_error_message(), 'error' );
				}
				/* translators: %d: level */
				Admin::back( sprintf( __( 'Payment request (level %d) sent.', 'affiliate-captain' ), $level ) );
				break;

			case 'repayment':
				$cur    = strtoupper( sanitize_text_field( Admin::post( 'currency' ) ) );
				$amount = Money::parse_minor( (string) Admin::post( 'amount' ), $cur, $problem );
				if ( null === $amount ) {
					Admin::back( Admin::amount_error( (string) $problem, $cur ), 'error' );
				}
				// One token per displayed form: a form submitted twice books only once.
				$result = \WPAffiliateCaptain\Commissions\Dunning::record_repayment( $id, $cur, $amount, sanitize_text_field( Admin::post( 'note' ) ), sanitize_key( Admin::post( 'repayment_token' ) ) );
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), 'error' );
				}
				Admin::back( __( 'Repayment booked.', 'affiliate-captain' ) );
				break;

			case 'balance_writeoff':
				$result = \WPAffiliateCaptain\Commissions\Ledger::write_off( $id, sanitize_text_field( Admin::post( 'currency' ) ), sanitize_text_field( Admin::post( 'reason' ) ) );
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), 'error' );
				}
				Admin::back( __( 'The negative balance was written off.', 'affiliate-captain' ) );
				break;

			case 'tax_approve':
			case 'tax_reject':
				if ( ! current_user_can( Capabilities::VIEW_TAX_DATA ) || ! current_user_can( Capabilities::MANAGE_PAYOUTS ) ) {
					Admin::back( __( 'You are not allowed to change payout details.', 'affiliate-captain' ), 'error' );
				}
				$result = 'tax_approve' === $do ? ProfileRepository::approve_tax_change( $id ) : ProfileRepository::reject_tax_change( $id );
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), 'error' );
				}
				Admin::back( 'tax_approve' === $do ? __( 'The new tax data apply from now on.', 'affiliate-captain' ) : __( 'The change of the tax data was rejected; the previous data stay.', 'affiliate-captain' ) );
				break;

			case 'bank_approve':
			case 'bank_reject':
				if ( ! current_user_can( Capabilities::VIEW_TAX_DATA ) || ! current_user_can( Capabilities::MANAGE_PAYOUTS ) ) {
					Admin::back( __( 'You are not allowed to change payout details.', 'affiliate-captain' ), 'error' );
				}
				$result = 'bank_approve' === $do ? ProfileRepository::approve_bank_change( $id ) : ProfileRepository::reject_bank_change( $id );
				if ( is_wp_error( $result ) ) {
					Admin::back( $result->get_error_message(), 'error' );
				}
				Admin::back( 'bank_approve' === $do ? __( 'The new bank details apply from now on.', 'affiliate-captain' ) : __( 'The change of the bank details was rejected; payouts still go to the previous account.', 'affiliate-captain' ) );
				break;

			case 'profile_update':
				if ( ! current_user_can( Capabilities::VIEW_TAX_DATA ) ) {
					Admin::back( __( 'You are not allowed to view tax and bank details.', 'affiliate-captain' ), 'error' );
				}
				$in = array();
				foreach ( array( 'tax_status', 'legal_name', 'address', 'country', 'vat_id', 'tax_number', 'account_holder', 'iban', 'bic', 'payout_method', 'payment_details', 'account_number', 'bank_code', 'bank_name', 'bank_country' ) as $f ) {
					$in[ $f ] = (string) Admin::post( $f );
				}
				$result = ProfileRepository::save( $id, $in );
				if ( is_wp_error( $result ) ) {
					// Keep what was typed (never the IBAN; payment details encrypted) so nothing has to be entered again.
					Admin::keep_form( 'profile_' . $id, ProfileRepository::form_keep( $in ) );
					Admin::back( $result->get_error_message(), 'error' );
				}
				Admin::back( __( 'Payout details saved.', 'affiliate-captain' ) );
				break;

			case 'withholding_update':
				// SET-AC-20: changes the amount transferred and the documents of new payouts.
				if ( ! current_user_can( Capabilities::VIEW_TAX_DATA ) ) {
					Admin::back( __( 'You are not allowed to view tax and bank details.', 'affiliate-captain' ), 'error' );
				}
				$percent = (string) Admin::post( 'withholding_percent' );
				$note    = (string) Admin::post( 'withholding_note' );
				$result  = \WPAffiliateCaptain\Payouts\Withholding::save( $id, $percent, $note );
				if ( is_wp_error( $result ) ) {
					Admin::keep_form(
						'withholding_' . $id,
						array(
							'withholding_percent' => sanitize_text_field( $percent ),
							'withholding_note'    => sanitize_textarea_field( $note ),
						)
					);
					Admin::back( $result->get_error_message(), 'error' );
				}
				Admin::back( __( 'Withholding saved. It applies to payouts created from now on.', 'affiliate-captain' ) );
				break;
		}
	}

	/**
	 * Back to the profile form after a rejected save: nothing was saved, the input is kept and
	 * each error is shown at its field (P5-09).
	 *
	 * @param int                  $id     Partner.
	 * @param array                $typed  Entered values.
	 * @param array<string,string> $errors Field => message ('' = not tied to a field).
	 */
	private static function back_with_profile_errors( $id, array $typed, array $errors ) {
		Admin::keep_form(
			'affiliate_update_' . (int) $id,
			array(
				'values' => $typed,
				'errors' => $errors,
			)
		);
		Admin::back( __( 'The partner was not saved. Please correct the marked fields; your input is kept.', 'affiliate-captain' ), 'error', '', array_values( $errors ) );
	}

	/**
	 * Whether the current user may change the partner's e-mail address: with partner area access
	 * or payout details only with the payout permission (R14-S1).
	 *
	 * @param object $aff Partner.
	 * @return bool
	 */
	public static function may_change_email( $aff ) {
		return current_user_can( Capabilities::MANAGE_PAYOUTS ) || ( ! (int) $aff->user_id && ! ProfileRepository::get( (int) $aff->id ) );
	}

	/**
	 * Router.
	 */
	public static function render() {
		$action = Admin::get( 'action' );
		if ( 'edit' === $action ) {
			self::render_edit( absint( Admin::get( 'id' ) ) );
			return;
		}
		if ( 'new' === $action ) {
			self::render_new();
			return;
		}
		self::render_list();
	}

	/**
	 * Bulk actions of the list table (load-{page} hook, before output).
	 */
	public static function process_bulk() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		$action = isset( $_REQUEST['action'] ) && '-1' !== $_REQUEST['action'] ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ( isset( $_REQUEST['action2'] ) ? sanitize_key( wp_unslash( $_REQUEST['action2'] ) ) : '' );
		if ( ! in_array( $action, array( 'approve', 'reject' ), true ) || empty( $_REQUEST['ids'] ) ) {
			return;
		}
		check_admin_referer( 'bulk-partners' );
		$ids = array_map( 'absint', (array) wp_unslash( $_REQUEST['ids'] ) );
		// phpcs:enable
		$done    = 0;
		$skipped = 0;
		foreach ( $ids as $id ) {
			$aff = AffiliateRepository::find( $id );
			if ( $aff && 'pending' === $aff->status && true === AffiliateRepository::set_status( $id, 'approve' === $action ? 'active' : 'rejected' ) ) {
				++$done;
			} else {
				++$skipped; // Not an application (any more).
			}
		}
		$message = 'approve' === $action
			/* translators: %d: number */
			? sprintf( _n( '%d application approved.', '%d applications approved.', $done, 'affiliate-captain' ), $done )
			/* translators: %d: number */
			: sprintf( _n( '%d application rejected.', '%d applications rejected.', $done, 'affiliate-captain' ), $done );
		if ( $skipped ) {
			/* translators: %d: number */
			$message .= ' ' . sprintf( _n( '%d selected partner was skipped because it is not a pending application.', '%d selected partners were skipped because they are not pending applications.', $skipped, 'affiliate-captain' ), $skipped );
		}
		Admin::back( $message, $skipped ? 'warning' : 'success', remove_query_arg( array( 'action', 'action2', 'ids', '_wpnonce', '_wp_http_referer' ) ) );
	}

	/**
	 * List.
	 */
	private static function render_list() {
		$table = new \WPAffiliateCaptain\Admin\Tables\AffiliatesTable();
		$table->prepare_items();
		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Partners', 'affiliate-captain' ) . '</h1> ';
		echo '<a href="' . esc_url( Admin::url( 'wpac-affiliates', array( 'action' => 'new' ) ) ) . '" class="page-title-action">' . esc_html__( 'Add partner', 'affiliate-captain' ) . '</a><hr class="wp-header-end">';
		Admin::notice();
		self::render_code_requests();
		self::terms_reminder_box();
		self::broadcast_box();
		$table->views();
		echo '<form method="get"><input type="hidden" name="page" value="wpac-affiliates">';
		if ( Admin::get( 'status' ) ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( Admin::get( 'status' ) ) . '">';
		}
		$table->search_box( __( 'Search partners', 'affiliate-captain' ), 'wpac-partner' );
		$table->display();
		echo '</form></div>';
	}

	/**
	 * New partner form.
	 */
	private static function render_new() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Add partner', 'affiliate-captain' ) . '</h1>';
		Admin::notice();
		$kept = wp_parse_args(
			Admin::kept_form( 'affiliate_create' ),
			array(
				'name'     => '',
				'email'    => '',
				'website'  => '',
				'channel'  => '',
				'group_id' => 0,
			)
		);
		Admin::form_open( 'affiliate_create' );
		$help = self::field_help();
		echo '<p class="wpac-required-note">' . esc_html__( 'Fields marked with * are required.', 'affiliate-captain' ) . '</p><table class="form-table">';
		self::row_input( 'name', __( 'Name / company', 'affiliate-captain' ), $kept['name'], 'required', '', $help['name'] );
		self::row_input( 'email', __( 'E-mail', 'affiliate-captain' ), $kept['email'], 'required type="email"', '', $help['email'] );
		self::row_input( 'website', __( 'Website', 'affiliate-captain' ), $kept['website'], 'type="url"', '', $help['website'] );
		self::row_input( 'channel', __( 'Channel', 'affiliate-captain' ), $kept['channel'], '', '', $help['channel'] );
		self::row_group( (int) $kept['group_id'] );
		echo '</table><p class="description">' . esc_html__( 'The partner is activated immediately, gets a partner code and a welcome e-mail with the link to the partner area. Without a WordPress account, one is created (the e-mail contains the link to set a password). If a customer account with this e-mail already exists, the partner gets a link to connect it – or you link a user on the partner page.', 'affiliate-captain' ) . '</p>';
		submit_button( __( 'Create partner', 'affiliate-captain' ) );
		echo '</form></div>';
	}

	/**
	 * Detail view.
	 *
	 * @param int $id Affiliate.
	 */
	private static function render_edit( $id ) {
		$a = AffiliateRepository::find( $id );
		if ( ! $a ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Partner not found.', 'affiliate-captain' ) . '</p></div>';
			return;
		}
		$labels   = AffiliateRepository::status_labels();
		$currency = (string) Settings::get( 'currency' );

		echo '<div class="wrap wpac-wrap"><h1>' . esc_html( $a->name ) . ' ' . Admin::badge( $a->status, $labels[ $a->status ] ) . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p><a href="' . esc_url( Admin::url( 'wpac-affiliates' ) ) . '">&larr; ' . esc_html__( 'All partners', 'affiliate-captain' ) . '</a></p>';
		Admin::notice();

		// KPIs.
		$totals = Ledger::totals( array( 'affiliate_id' => $id ) );
		$sum    = static function ( $s ) use ( $totals, $currency ) {
			return isset( $totals[ $s ][ $currency ] ) ? (int) $totals[ $s ][ $currency ] : 0;
		};
		echo '<div class="wpac-kpis">';
		foreach (
			array(
				__( 'Visits (30 days)', 'affiliate-captain' ) => number_format_i18n( Tracker::count_visits( $id, 30 ) ),
				__( 'Pending', 'affiliate-captain' )          => Money::format( $sum( 'pending' ) + $sum( 'review' ), $currency ),
				__( 'Approved', 'affiliate-captain' )         => Money::format( $sum( 'approved' ), $currency ),
				__( 'Paid', 'affiliate-captain' )             => Money::format( $sum( 'paid' ), $currency ),
			) as $label => $value
		) {
			echo '<div class="wpac-kpi"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong></div>';
		}
		echo '</div>';
		echo '<p><a class="button" href="' . esc_url( Admin::url( 'wpac-commissions', array( 'affiliate_id' => $id ) ) ) . '">' . esc_html__( 'Commissions of this partner', 'affiliate-captain' ) . '</a></p>';

		$parts = array();

		ob_start();
		self::render_status_box( $a, $id );
		$parts['overview'][] = ob_get_clean();
		ob_start();
		self::render_profile_box( $a, $id );
		$parts['profile'][] = ob_get_clean();
		ob_start();
		self::render_access_terms_boxes( $a, $id );
		$parts['overview'][] = ob_get_clean();
		if ( ! in_array( Admin::get( 'tab' ), array( 'profile', 'codes', 'payout', 'balance', 'history' ), true ) && \WPAffiliateCaptain\Reports\ReviewQuality::available() ) {
			ob_start();
			self::render_review_box( $id ); // AFF-SU-03: only with a review plugin, only on this tab (asks the plugin).
			$parts['overview'][] = ob_get_clean();
		}
		ob_start();
		self::render_codes_box( $id );
		$parts['codes'][] = ob_get_clean();
		ob_start();
		self::render_payout_box( $id );
		$parts['payout'][] = ob_get_clean();
		if ( current_user_can( Capabilities::VIEW_TAX_DATA ) ) {
			ob_start();
			self::render_withholding_box( $id );
			$parts['payout'][] = ob_get_clean();
		}
		ob_start();
		self::render_history_box( $id );
		$parts['history'][] = ob_get_clean();
		ob_start();
		self::render_balance( $id );
		$parts['balance'][] = ob_get_clean();
		self::render_tabs( $id, $parts );
		echo '</div>';
	}

	/**
	 * Detail view: review quality of the partner from a review plugin (AFF-SU-03, since plugin 0.17.0,
	 * provisional). Read only, never stored; nothing below the minimum sample.
	 *
	 * @param int $id Affiliate ID.
	 */
	private static function render_review_box( $id ) {
		$days = \WPAffiliateCaptain\Reports\ReviewQuality::days( Admin::get( 'review_days' ) );
		$res  = \WPAffiliateCaptain\Reports\ReviewQuality::get( array( array( 'affiliate_id' => $id ) ), $days );
		$r    = $res ? reset( $res ) : array( 'status' => 'no_provider' );
		if ( 'forbidden' === $r['status'] ) {
			return;
		}
		echo '<div class="postbox wpac-review-quality"><h2 class="hndle">' . esc_html__( 'Review quality', 'affiliate-captain' ) . '</h2><div class="inside"><p>';
		$links = array();
		foreach ( \WPAffiliateCaptain\Reports\ReviewQuality::DAYS as $d ) {
			/* translators: %d: number of days */
			$label   = sprintf( _n( '%d day', '%d days', $d, 'affiliate-captain' ), $d );
			$links[] = $d === $days ? '<strong>' . esc_html( $label ) . '</strong>' : '<a href="' . esc_url( Admin::url( 'wpac-affiliates', array( 'action' => 'edit', 'id' => $id, 'tab' => 'overview', 'review_days' => $d ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo esc_html__( 'Period:', 'affiliate-captain' ) . ' ' . implode( ' | ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		if ( 'ok' === $r['status'] ) {
			echo '<table class="widefat striped"><tbody>';
			foreach (
				array(
					__( 'Reviews', 'affiliate-captain' ) => number_format_i18n( $r['reviews'] ),
					__( 'Different orders', 'affiliate-captain' ) => number_format_i18n( $r['orders'] ),
					__( 'Average rating', 'affiliate-captain' ) => number_format_i18n( $r['average'], 1 ) . ' / 5',
					__( '4–5 stars', 'affiliate-captain' ) => number_format_i18n( $r['positive'] ) . ' %',
					__( '1–2 stars', 'affiliate-captain' ) => number_format_i18n( $r['negative'] ) . ' %',
				) as $label => $value
			) {
				echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
			}
			echo '</tbody></table>';
			/* translators: 1: start date, 2: end date */
			echo '<p class="description">' . esc_html( sprintf( __( 'Reviews from %1$s to %2$s.', 'affiliate-captain' ), Admin::date( $r['from'] ), Admin::date( $r['to'] ) ) ) . '</p>';
		} else {
			echo '<p>' . esc_html( \WPAffiliateCaptain\Reports\ReviewQuality::reason( $r ) ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'From the review plugin: only verified, published reviews of orders attributed to this partner. Read only, not stored, never shown to the partner; it never changes commissions, rules or payouts.', 'affiliate-captain' ) . '</p></div></div>';
	}

	/**
	 * Detail view: status box (restriction, public change request, application, status actions).
	 *
	 * @param object $a  Affiliate.
	 * @param int    $id Affiliate ID.
	 */
	private static function render_status_box( $a, $id ) {
		// Status actions.
		echo '<div class="postbox"><h2 class="hndle">' . esc_html__( 'Status', 'affiliate-captain' ) . '</h2><div class="inside">';
		$restriction = \WPAffiliateCaptain\Privacy\Restriction::get( $id );
		if ( $restriction ) {
			echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'Processing restricted (Art. 18 GDPR)', 'affiliate-captain' ) . '</strong> ' . esc_html( sprintf( /* translators: %s: date */ __( 'since %s', 'affiliate-captain' ), Admin::date( $restriction['since'], true ) ) ) . ' – ' . esc_html( \WPAffiliateCaptain\Privacy\Restriction::ERASURE === $restriction['kind'] ? __( 'after an erasure request; kept only for the statutory retention', 'affiliate-captain' ) : $restriction['note'] ) . '</p>';
			if ( \WPAffiliateCaptain\Privacy\Restriction::REQUEST === $restriction['kind'] ) {
				Admin::form_open( 'restriction', 'wpac-inline' );
				echo '<input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="decision" value="lift"><p><button class="button">' . esc_html__( 'Lift restriction', 'affiliate-captain' ) . '</button></p></form>';
			}
			echo '</div>';
		}
		$change = AffiliateRepository::pending_public_change( $id );
		if ( $change ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'The partner wants to change the public details:', 'affiliate-captain' ) . '</strong><br>';
			echo esc_html__( 'Name', 'affiliate-captain' ) . ': ' . esc_html( $a->name ) . ' → <strong>' . esc_html( $change['name'] ) . '</strong><br>';
			echo esc_html__( 'Website', 'affiliate-captain' ) . ': ' . esc_html( $a->website ? $a->website : '—' ) . ' → <strong>' . esc_html( $change['website'] ? $change['website'] : '—' ) . '</strong></p><p>';
			foreach ( array( 'approve' => __( 'Approve change', 'affiliate-captain' ), 'reject' => __( 'Reject change', 'affiliate-captain' ) ) as $decision => $label ) {
				Admin::form_open( 'public_change', 'wpac-inline' );
				echo '<input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="decision" value="' . esc_attr( $decision ) . '"><button class="button' . ( 'approve' === $decision ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form> ';
			}
			echo '</p></div>';
		}
		if ( $a->status_reason ) {
			echo '<p>' . esc_html__( 'Last reason', 'affiliate-captain' ) . ': ' . esc_html( $a->status_reason ) . '</p>';
		}
		if ( $a->application_note ) {
			echo '<p><strong>' . esc_html__( 'Application', 'affiliate-captain' ) . ':</strong><br>' . nl2br( esc_html( $a->application_note ) ) . '</p>';
		}
		$app_data = json_decode( (string) $a->application_data, true );
		if ( is_array( $app_data ) && $app_data ) {
			echo '<table class="widefat striped"><tbody>';
			foreach ( $app_data as $field ) {
				echo '<tr><th>' . esc_html( isset( $field['label'] ) ? $field['label'] : '' ) . '</th><td>' . nl2br( esc_html( isset( $field['value'] ) ? ( '1' === $field['value'] ? '✔' : $field['value'] ) : '' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		Admin::form_open( 'affiliate_status' );
		echo '<input type="hidden" name="id" value="' . (int) $id . '">';
		$transitions = array(
			'pending'    => array( 'active' => __( 'Approve', 'affiliate-captain' ), 'rejected' => __( 'Reject', 'affiliate-captain' ) ),
			'active'     => array( 'paused' => __( 'Pause', 'affiliate-captain' ), 'terminated' => __( 'Terminate', 'affiliate-captain' ) ),
			'paused'     => array( 'active' => __( 'Reactivate', 'affiliate-captain' ), 'terminated' => __( 'Terminate', 'affiliate-captain' ) ),
			'rejected'   => array( 'active' => __( 'Approve', 'affiliate-captain' ) ),
			'terminated' => array( 'active' => __( 'Reactivate', 'affiliate-captain' ) ),
		);
		echo '<p><label for="wpac-status-reason">' . esc_html__( 'Reason (required for reject/pause/terminate; shown to the partner)', 'affiliate-captain' ) . '</label><br><input type="text" id="wpac-status-reason" name="reason" class="regular-text"></p><p>';
		foreach ( $transitions[ $a->status ] as $to => $label ) {
			$confirm = in_array( $to, array( 'terminated', 'rejected', 'paused' ), true )
				/* translators: %s: action */
				? ' data-wpac-confirm="' . esc_attr( sprintf( __( 'Really "%s"? The partner will be notified by e-mail.', 'affiliate-captain' ), $label ) ) . '"'
				: '';
			echo '<button type="submit" name="status" value="' . esc_attr( $to ) . '" class="button ' . ( 'active' === $to ? 'button-primary' : '' ) . '"' . $confirm . '>' . esc_html( $label ) . '</button> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</p>';
		if ( isset( $transitions[ $a->status ]['terminated'] ) ) {
			echo '<p class="description">' . esc_html(
				'reject' === Settings::get( 'terminated_open' )
					? __( 'On termination, open commissions are rejected (see settings).', 'affiliate-captain' )
					: __( 'On termination, open commissions remain payable (see settings).', 'affiliate-captain' )
			) . '</p>';
		}
		echo '</form>';
		if ( ! $restriction ) {
			// Art. 18 GDPR: e.g. accuracy disputed or objection under review.
			Admin::form_open( 'restriction' );
			echo '<input type="hidden" name="id" value="' . (int) $id . '"><p><label for="wpac-restrict-note">' . esc_html__( 'Restrict processing on the partner\'s request (Art. 18 GDPR) – reason', 'affiliate-captain' ) . '</label><br><input type="text" id="wpac-restrict-note" name="note" class="regular-text"> <button class="button" data-wpac-confirm="' . esc_attr__( 'Restrict processing? Codes stop attributing sales and no report mails are sent until you lift it.', 'affiliate-captain' ) . '">' . esc_html__( 'Restrict processing', 'affiliate-captain' ) . '</button></p></form>';
		}
		echo '</div></div>';

	}

	/**
	 * Detail view: profile form.
	 *
	 * @param object $a  Affiliate.
	 * @param int    $id Affiliate ID.
	 */
	private static function render_profile_box( $a, $id ) {
		// Profile.
		echo '<div class="postbox"><h2 class="hndle">' . esc_html__( 'Profile', 'affiliate-captain' ) . '</h2><div class="inside">';
		// After a rejected save: the input and the error at each field (P5-09).
		$kept   = Admin::kept_form( 'affiliate_update_' . (int) $id );
		$typed  = isset( $kept['values'] ) ? (array) $kept['values'] : array();
		$errs   = isset( $kept['errors'] ) ? (array) $kept['errors'] : array();
		$val    = static function ( $key ) use ( $a, $typed ) {
			return array_key_exists( $key, $typed ) ? (string) $typed[ $key ] : (string) $a->$key;
		};
		$err    = static function ( $key ) use ( $errs ) {
			return isset( $errs[ $key ] ) ? (string) $errs[ $key ] : '';
		};
		$help   = self::field_help();
		$locked = ! self::may_change_email( $a );
		Admin::form_open( 'affiliate_update' );
		echo '<input type="hidden" name="id" value="' . (int) $id . '"><p class="wpac-required-note">' . esc_html__( 'Fields marked with * are required.', 'affiliate-captain' ) . '</p><table class="form-table">';
		self::row_input( 'name', __( 'Name / company', 'affiliate-captain' ), $val( 'name' ), 'maxlength="190" required', '', $help['name'], $err( 'name' ) );
		$email_ids = array_filter( array( 'wpac-email-desc', $locked ? 'wpac-email-locked' : '', '' !== $err( 'email' ) ? 'wpac-email-err' : '' ) );
		echo '<tr><th><label for="wpac-email">' . esc_html__( 'E-mail', 'affiliate-captain' ) . ' <span class="wpac-required" aria-hidden="true">*</span></label></th><td><input type="email" id="wpac-email" name="email" class="regular-text" required value="' . esc_attr( $val( 'email' ) ) . '" aria-describedby="' . esc_attr( implode( ' ', $email_ids ) ) . '"' . ( $locked ? ' readonly' : '' ) . ( '' !== $err( 'email' ) ? ' aria-invalid="true"' : '' ) . '>' . ( $a->user_id ? ' · <a href="' . esc_url( get_edit_user_link( (int) $a->user_id ) ) . '">' . esc_html__( 'WordPress user', 'affiliate-captain' ) . '</a>' : '' );
		if ( '' !== $err( 'email' ) ) {
			echo '<p class="wpac-field-error" id="wpac-email-err">' . esc_html( $err( 'email' ) ) . '</p>';
		}
		echo '<p class="description" id="wpac-email-desc">' . esc_html( $help['email'] ) . '</p>' . ( $locked ? '<p class="description" id="wpac-email-locked">' . esc_html__( 'Only users with the payout permission can change the e-mail address of a partner with partner area access or payout details.', 'affiliate-captain' ) . '</p>' : '' ) . '</td></tr>';
		if ( ! $a->user_id && in_array( $a->status, array( 'active', 'paused' ), true ) ) {
			echo '<tr><td colspan="2"><div class="notice notice-warning inline"><p>' . esc_html__( 'No WordPress user is linked: the partner cannot log in to the partner area yet. See "Partner area access" on the overview tab.', 'affiliate-captain' ) . '</p></div></td></tr>';
		}
		self::row_input( 'slug', __( 'Vanity slug', 'affiliate-captain' ), $val( 'slug' ), '', '', $help['slug'], $err( 'slug' ) );
		self::row_input( 'website', __( 'Website', 'affiliate-captain' ), $val( 'website' ), 'type="url" maxlength="255"', '', $help['website'], $err( 'website' ) );
		self::row_input( 'channel', __( 'Channel', 'affiliate-captain' ), $val( 'channel' ), 'maxlength="255"', '', $help['channel'], $err( 'channel' ) );
		if ( isset( $errs[''] ) ) {
			echo '<tr><td colspan="2"><p class="wpac-field-error">' . esc_html( (string) $errs[''] ) . '</p></td></tr>';
		}
		self::row_group( (int) ( isset( $typed['group_id'] ) ? $typed['group_id'] : $a->group_id ) );
		$recruiter = isset( $a->referred_by ) ? (int) $a->referred_by : 0;
		if ( isset( $typed['referred_by'] ) ) {
			$recruiter = (int) AffiliateRepository::resolve_input( (string) $typed['referred_by'] );
		}
		$recruits  = AffiliateRepository::query(
			array(
				'referred_by' => (int) $id,
				'limit'       => 1,
			)
		)[1];
		echo '<tr><th><label for="wpac-referred_by">' . esc_html__( 'Recruited by', 'affiliate-captain' ) . '</label></th><td>';
		$picker_attrs = array(
			'id'               => 'wpac-referred_by',
			'aria-describedby' => trim( 'wpac-referred_by-desc ' . ( '' !== $err( 'referred_by' ) ? 'wpac-referred_by-err' : '' ) ),
		);
		if ( '' !== $err( 'referred_by' ) ) {
			$picker_attrs['aria-invalid'] = 'true';
		}
		echo Admin::partner_picker( 'referred_by', $recruiter, '', $picker_attrs, array( (int) $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in partner_picker().
		if ( '' !== $err( 'referred_by' ) ) {
			echo '<p class="wpac-field-error" id="wpac-referred_by-err">' . esc_html( $err( 'referred_by' ) ) . '</p>';
		}
		if ( $recruiter ) {
			echo ' <a href="' . esc_url( Admin::url( 'wpac-affiliates', array( 'action' => 'edit', 'id' => $recruiter ) ) ) . '">' . esc_html__( 'Open recruiting partner', 'affiliate-captain' ) . '</a>';
		}
		/* translators: %d: number of partners */
		$recruited = _n( 'This partner recruited %d partner.', 'This partner recruited %d partners.', (int) $recruits, 'affiliate-captain' );
		echo '<p class="description" id="wpac-referred_by-desc">' . esc_html__( 'The partner whose referral link this partner registered through. Stored for add-ons (e.g. sub-affiliate programs); the free plugin pays no commission for it.', 'affiliate-captain' ) . ( $recruits ? ' ' . esc_html( sprintf( $recruited, (int) $recruits ) ) : '' ) . '</p></td></tr>';
		echo '<tr><th><label for="wpac-landing_page_id">' . esc_html__( 'Landing page', 'affiliate-captain' ) . '</label></th><td>';
		$pages = (string) wp_dropdown_pages(
			array(
				'name'              => 'landing_page_id',
				'id'                => 'wpac-landing_page_id',
				'selected'          => (int) $val( 'landing_page_id' ),
				'show_option_none'  => esc_html__( '— default —', 'affiliate-captain' ),
				'option_none_value' => '0',
				'echo'              => 0,
			)
		);
		echo preg_replace( '/<select\b/', '<select aria-describedby="wpac-landing_page_id-desc"', $pages, 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of wp_dropdown_pages() plus a fixed attribute.
		/* translators: %s: landing link of the partner */
		echo '<p class="description" id="wpac-landing_page_id-desc">' . esc_html( sprintf( __( 'Where the partner link %s leads. Default: the landing page of the program settings.', 'affiliate-captain' ), \WPAffiliateCaptain\Promotion\Landing::url( $a ) ) ) . '</p></td></tr>';
		self::row_locale( (int) $id );
		echo '<tr><th><label for="wpac-landing_message">' . esc_html__( 'Welcome message on landing page', 'affiliate-captain' ) . '</label></th><td><textarea id="wpac-landing_message" name="landing_message" rows="3" class="large-text" maxlength="' . (int) AffiliateRepository::LANDING_MESSAGE_MAX . '" aria-describedby="wpac-landing_message-desc' . ( '' !== $err( 'landing_message' ) ? ' wpac-landing_message-err' : '' ) . '"' . ( '' !== $err( 'landing_message' ) ? ' aria-invalid="true"' : '' ) . '>' . esc_textarea( $val( 'landing_message' ) ) . '</textarea>' . ( '' !== $err( 'landing_message' ) ? '<p class="wpac-field-error" id="wpac-landing_message-err">' . esc_html( $err( 'landing_message' ) ) . '</p>' : '' ) . '<p class="description" id="wpac-landing_message-desc">' . esc_html__( 'Shown via [wpac_partner_welcome]. Maintained by the operator only.', 'affiliate-captain' ) . '</p></td></tr>';
		echo '</table>';
		submit_button( __( 'Save', 'affiliate-captain' ), 'secondary' );
		echo '</form></div></div>';

	}

	/**
	 * Detail view: partner area access and terms acceptance.
	 *
	 * @param object $a  Affiliate.
	 * @param int    $id Affiliate ID.
	 */
	private static function render_access_terms_boxes( $a, $id ) {
		// Partner area access (no linked WordPress user).
		if ( ! current_user_can( Capabilities::MANAGE_PAYOUTS ) ) {
			if ( $a->user_id || in_array( $a->status, array( 'active', 'paused' ), true ) ) {
				// Linking and disconnecting accounts gives access to the payout details (R14-S1).
				echo '<div class="postbox"><h2 class="hndle">' . esc_html__( 'Partner area access', 'affiliate-captain' ) . '</h2><div class="inside"><p>' . esc_html( $a->user_id ? __( 'A WordPress user is linked.', 'affiliate-captain' ) : __( 'No WordPress user is linked.', 'affiliate-captain' ) ) . ' ' . esc_html__( 'Only users with the payout permission can link or disconnect accounts.', 'affiliate-captain' ) . '</p></div></div>';
			}
		} elseif ( ! $a->user_id && in_array( $a->status, array( 'active', 'paused' ), true ) ) {
			self::user_link_box( $a );
		} elseif ( $a->user_id ) {
			echo '<div class="postbox"><h2 class="hndle">' . esc_html__( 'Partner area access', 'affiliate-captain' ) . '</h2><div class="inside">';
			if ( ! get_userdata( (int) $a->user_id ) ) {
				/* translators: %d: user ID */
				echo '<p>' . esc_html( sprintf( __( 'The linked WordPress user #%d no longer exists. Disconnect it so a new account can be linked.', 'affiliate-captain' ), (int) $a->user_id ) ) . '</p>';
			}
			Admin::form_open( 'user_unlink', 'wpac-inline' );
			echo '<input type="hidden" name="id" value="' . (int) $a->id . '"><p><button class="button" data-wpac-confirm="' . esc_attr__( 'Disconnect the WordPress user from this partner? The account then no longer sees the partner area.', 'affiliate-captain' ) . '">' . esc_html__( 'Disconnect WordPress user', 'affiliate-captain' ) . '</button></p></form>';
			echo '</div></div>';
		}
		// Agreements.
		echo '<div class="postbox"><h2 class="hndle">' . esc_html__( 'Terms acceptance', 'affiliate-captain' ) . '</h2><div class="inside">';
		$terms = Agreements::current( (int) $a->group_id );
		if ( $terms['page_id'] && in_array( $a->status, array( 'active', 'paused' ), true ) ) {
			if ( Agreements::has_current( $id ) ) {
				/* translators: %s: version */
				echo '<p>✔ ' . esc_html( sprintf( __( 'The current terms (version %s) are accepted.', 'affiliate-captain' ), $terms['version'] ) ) . '</p>';
			} else {
				/* translators: %s: version */
				echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'The current terms (version %s) are not accepted yet. The partner is asked to accept them on the next login to the partner area; until then, payouts by credit note wait.', 'affiliate-captain' ), $terms['version'] ) ) . '</p></div>';
			}
		}
		$agreements = Agreements::for_affiliate( $id );
		if ( ! $agreements ) {
			echo '<p>' . esc_html__( 'No acceptance recorded.', 'affiliate-captain' ) . '</p>';
		} else {
			$results = array(
				'accepted' => __( 'Accepted', 'affiliate-captain' ),
				'declined' => __( 'Declined', 'affiliate-captain' ),
				'consent'  => __( 'Consent given', 'affiliate-captain' ),
			);
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Version', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Document hash', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Result', 'affiliate-captain' ) . '</th></tr></thead><tbody>';
			foreach ( $agreements as $ag ) {
				if ( Agreements::CONSENT === (string) $ag->result ) {
					// Consent of the application form: its wording instead of a version (SET-AC-18).
					printf( '<tr><td>%s</td><td colspan="2">%s</td><td>%s</td></tr>', esc_html( Admin::date( $ag->created_at, true ) ), esc_html( Agreements::consent_text( (string) $ag->doc_hash ) ), esc_html( $results['consent'] ) );
					continue;
				}
				printf( '<tr><td>%s</td><td>%s</td><td><code title="%s">%s…</code></td><td>%s</td></tr>', esc_html( Admin::date( $ag->created_at, true ) ), esc_html( $ag->version ), esc_attr( $ag->doc_hash ), esc_html( substr( $ag->doc_hash, 0, 12 ) ), esc_html( isset( $results[ $ag->result ] ) ? $results[ $ag->result ] : $ag->result ) );
			}
			echo '</tbody></table>';
		}
		echo '</div></div>';

	}

	/**
	 * Detail view: partner codes, coupons and code batches.
	 *
	 * @param int $id Affiliate ID.
	 */
	private static function render_codes_box( $id ) {
		// Codes.
		echo '<div class="postbox"><h2 class="hndle">' . esc_html__( 'Partner codes', 'affiliate-captain' ) . '</h2><div class="inside">';
		self::render_code_requests( $id );
		$codes = CodeRepository::for_affiliate( $id );
		$param = (string) Settings::get( 'referral_param' );
		if ( $codes ) {
			echo '<div class="wpac-table-scroll"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Code', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Coupon', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Used', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Status', 'affiliate-captain' ) . '</th><th></th></tr></thead><tbody>';
			$shown   = 0;
			$batches = array();
			foreach ( $codes as $c ) {
				if ( $c->batch ) {
					$batches[ $c->batch ] = isset( $batches[ $c->batch ] ) ? $batches[ $c->batch ] + 1 : 1;
					continue;
				}
				++$shown;
				echo '<tr><td><code>' . esc_html( $c->code ) . '</code><br><small>' . esc_html( add_query_arg( $param, $c->code, home_url( '/' ) ) ) . '</small></td><td>';
				Admin::form_open( 'code_coupon', 'wpac-inline' );
				echo '<input type="hidden" name="code_id" value="' . (int) $c->id . '"><input type="text" name="coupon_code" value="' . esc_attr( $c->coupon_code ) . '" size="10" aria-label="' . esc_attr__( 'Coupon code', 'affiliate-captain' ) . '"> <button class="button button-small">' . esc_html__( 'Link', 'affiliate-captain' ) . '</button></form>';
				if ( 'ok' !== \WPAffiliateCaptain\Integrations\WooCommerce\CouponLink::link_state( $c ) ) {
					echo '<br><small class="wpac-danger">' . esc_html__( 'Link broken: this WooCommerce coupon no longer exists (deleted or renamed). Orders with this coupon code are not credited. Link the coupon again or remove the link.', 'affiliate-captain' ) . '</small>';
				}
				echo '</td><td>' . (int) $c->usage_count . ( (int) $c->usage_limit ? ' / ' . (int) $c->usage_limit : '' ) . '</td><td>' . esc_html( 'active' === $c->status ? __( 'Active', 'affiliate-captain' ) : __( 'Blocked', 'affiliate-captain' ) ) . ( $c->expires_at ? '<br><small>' . esc_html( sprintf( /* translators: %s: date */ __( 'until %s', 'affiliate-captain' ), Admin::date( $c->expires_at ) ) ) . '</small>' : '' ) . '</td><td>';
				Admin::form_open( 'code_status', 'wpac-inline' );
				echo '<input type="hidden" name="code_id" value="' . (int) $c->id . '"><input type="hidden" name="status" value="' . ( 'active' === $c->status ? 'blocked' : 'active' ) . '"><button class="button button-small"' . ( 'active' === $c->status ? ' data-wpac-confirm="' . esc_attr__( 'Block this code? Links and coupons with it no longer credit the partner.', 'affiliate-captain' ) . '"' : '' ) . '>' . esc_html( 'active' === $c->status ? __( 'Block', 'affiliate-captain' ) : __( 'Unblock', 'affiliate-captain' ) ) . '</button></form></td></tr>';
			}
			echo '</tbody></table></div>';
			foreach ( $batches as $batch => $count ) {
				echo '<p>';
				/* translators: 1: batch, 2: count */
				echo esc_html( sprintf( __( 'Batch %1$s: %2$d codes', 'affiliate-captain' ), $batch, $count ) ) . ' ';
				Admin::form_open( 'code_export', 'wpac-inline' );
				echo '<input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="batch" value="' . esc_attr( $batch ) . '"><button class="button button-small">' . esc_html__( 'Export CSV', 'affiliate-captain' ) . '</button></form></p>';
			}
		}

		echo '<h4>' . esc_html__( 'Add code', 'affiliate-captain' ) . '</h4>';
		Admin::form_open( 'code_create' );
		echo '<input type="hidden" name="id" value="' . (int) $id . '">';
		echo '<p><label for="wpac-wish-code">' . esc_html__( 'Desired code (optional)', 'affiliate-captain' ) . '</label><br><input type="text" name="code" id="wpac-wish-code"> <label for="wpac-coupon-code" class="screen-reader-text">' . esc_html__( 'Coupon code (optional)', 'affiliate-captain' ) . '</label><input type="text" name="coupon_code" id="wpac-coupon-code" placeholder="' . esc_attr__( 'Coupon code (optional)', 'affiliate-captain' ) . '"></p>';
		echo '<p class="description">' . esc_html__( 'Empty = random code (recommended). Speaking codes like SAILING-NORTH are easy to guess and can be misused for own purchases.', 'affiliate-captain' ) . '</p>';
		echo '<p><label>' . esc_html__( 'Usage limit', 'affiliate-captain' ) . ' <input type="number" name="usage_limit" min="0" value="0" class="small-text"></label> <label>' . esc_html__( 'Valid until', 'affiliate-captain' ) . ' <input type="date" name="expires_at"></label> <button class="button">' . esc_html__( 'Add', 'affiliate-captain' ) . '</button></p></form>';

		if ( \WPAffiliateCaptain\Integrations\WooCommerce\CouponLink::can_create() ) {
			// Create a WooCommerce coupon and link it to a partner code in one step.
			$kept = Admin::kept_form( 'coupon_create_' . $id );
			$kv   = static function ( $k, $d = '' ) use ( $kept ) {
				return isset( $kept[ $k ] ) ? $kept[ $k ] : $d;
			};
			$main = CodeRepository::main_code( $id );
			$sel  = (int) $kv( 'code_id', 0 );
			echo '<h4>' . esc_html__( 'Create coupon for partner', 'affiliate-captain' ) . '</h4>';
			Admin::form_open( 'code_coupon_create' );
			echo '<input type="hidden" name="id" value="' . (int) $id . '">';
			echo '<p><label for="wpac-cc-code">' . esc_html__( 'Partner code', 'affiliate-captain' ) . '</label><br><select name="code_id" id="wpac-cc-code">';
			foreach ( $codes as $c ) {
				if ( $c->batch || ! \WPAffiliateCaptain\Integrations\WooCommerce\CouponLink::code_usable( $c ) ) {
					continue; // Blocked, expired or used-up codes are not offered (R12-K4).
				}
				$is_sel = $kept ? $sel === (int) $c->id : $main === $c->code;
				printf( '<option value="%d" %s>%s</option>', (int) $c->id, selected( $is_sel, true, false ), esc_html( $c->code . ( $c->coupon_code ? ' (' . sprintf( /* translators: %s: coupon code */ __( 'replaces coupon %s', 'affiliate-captain' ), $c->coupon_code ) . ')' : '' ) ) );
			}
			echo '<option value="0" ' . selected( $kept && 0 === $sel, true, false ) . '>' . esc_html__( 'New partner code (derived from the coupon code)', 'affiliate-captain' ) . '</option></select> ';
			echo '<label for="wpac-cc-coupon" class="screen-reader-text">' . esc_html__( 'Coupon code', 'affiliate-captain' ) . '</label><input type="text" name="coupon_code" id="wpac-cc-coupon" value="' . esc_attr( $kv( 'coupon_code' ) ) . '" placeholder="' . esc_attr__( 'Coupon code', 'affiliate-captain' ) . '"></p>';
			echo '<p class="description">' . esc_html__( 'Empty coupon code = the selected partner code. The coupon must not exist in WooCommerce yet.', 'affiliate-captain' ) . '</p>';
			echo '<p><label for="wpac-cc-type">' . esc_html__( 'Discount type', 'affiliate-captain' ) . '</label> <select name="discount_type" id="wpac-cc-type">';
			foreach ( array( 'percent' => __( 'Percentage discount', 'affiliate-captain' ), 'fixed_cart' => __( 'Fixed cart discount', 'affiliate-captain' ) ) as $k => $l ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $kv( 'discount_type', 'percent' ), $k, false ), esc_html( $l ) );
			}
			echo '</select> <label>' . esc_html__( 'Amount', 'affiliate-captain' ) . ' <input type="text" inputmode="decimal" name="amount" value="' . esc_attr( $kv( 'amount' ) ) . '" size="6" required></label></p>';
			echo '<p><label>' . esc_html__( 'Valid until', 'affiliate-captain' ) . ' <input type="date" name="expires" value="' . esc_attr( $kv( 'expires' ) ) . '"></label> <label>' . esc_html__( 'Usage limit', 'affiliate-captain' ) . ' <input type="number" name="usage_limit" min="0" value="' . (int) $kv( 'usage_limit', 0 ) . '" class="small-text"></label> <label><input type="checkbox" name="individual_use" value="1" ' . checked( (bool) $kv( 'individual_use', false ), true, false ) . '> ' . esc_html__( 'Individual use only', 'affiliate-captain' ) . '</label></p>';
			echo '<p><button class="button">' . esc_html__( 'Create coupon and link', 'affiliate-captain' ) . '</button></p></form>';
		}

		echo '<h4>' . esc_html__( 'Generate code batch', 'affiliate-captain' ) . '</h4>';
		Admin::form_open( 'code_batch' );
		echo '<input type="hidden" name="id" value="' . (int) $id . '">';
		echo '<p><label>' . esc_html_x( 'Number', 'count', 'affiliate-captain' ) . ' <input type="number" name="count" min="1" max="1000" value="10" class="small-text"></label> <label>' . esc_html__( 'Prefix', 'affiliate-captain' ) . ' <input type="text" name="prefix" size="8"></label> <label>' . esc_html__( 'Uses per code', 'affiliate-captain' ) . ' <input type="number" name="usage_limit" min="0" value="1" class="small-text"></label> <label>' . esc_html__( 'Valid until', 'affiliate-captain' ) . ' <input type="date" name="expires_at"></label> <button class="button">' . esc_html__( 'Generate', 'affiliate-captain' ) . '</button></p></form>';
		echo '</div></div>';

	}

	/**
	 * Detail view: payout details (tax data, VIES, payout method).
	 *
	 * @param int $id Affiliate ID.
	 */
	private static function render_payout_box( $id ) {
		// Payout details.
		echo '<div class="postbox"><h2 class="hndle">' . esc_html__( 'Payout details', 'affiliate-captain' ) . '</h2><div class="inside">';
		$p = ProfileRepository::get( $id );
		if ( ! current_user_can( Capabilities::VIEW_TAX_DATA ) ) {
			echo '<p>' . esc_html( ProfileRepository::is_complete( $p ) ? __( 'Complete.', 'affiliate-captain' ) : __( 'Incomplete.', 'affiliate-captain' ) ) . ' ' . esc_html__( 'You are not allowed to view tax and bank details.', 'affiliate-captain' ) . '</p>';
		} else {
			$kept = Admin::kept_form( 'profile_' . $id );
			$v    = static function ( $k ) use ( $p, $kept ) {
				if ( isset( $kept[ $k ] ) ) {
					return (string) $kept[ $k ];
				}
				return $p ? (string) $p->$k : '';
			};
			Admin::form_open( 'profile_update' );
			echo '<input type="hidden" name="id" value="' . (int) $id . '"><table class="form-table">';
			echo '<tr><th><label for="wpac-tax_status">' . esc_html__( 'Tax status', 'affiliate-captain' ) . '</label></th><td><select id="wpac-tax_status" name="tax_status"><option value="">—</option>';
			foreach ( ProfileRepository::tax_status_labels() as $k => $l ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $v( 'tax_status' ), $k, false ), esc_html( $l ) );
			}
			echo '</select></td></tr>';
			self::row_input( 'legal_name', __( 'Legal name', 'affiliate-captain' ), $v( 'legal_name' ) );
			echo '<tr><th><label for="wpac-address">' . esc_html__( 'Address', 'affiliate-captain' ) . '</label></th><td><textarea id="wpac-address" name="address" rows="3" class="regular-text">' . esc_textarea( $v( 'address' ) ) . '</textarea></td></tr>';
			// Country from a list (stored as the ISO code, P5-11); an unknown stored code stays selectable.
			$country   = strtoupper( $v( 'country' ) );
			$countries = \WPAffiliateCaptain\Core\Settings::countries();
			if ( '' !== $country && ! isset( $countries[ $country ] ) ) {
				$countries[ $country ] = $country;
			}
			echo '<tr><th><label for="wpac-country">' . esc_html__( 'Country', 'affiliate-captain' ) . '</label></th><td><select id="wpac-country" name="country"><option value="">—</option>';
			foreach ( $countries as $code => $name ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $code ), selected( $country, $code, false ), esc_html( $name ) );
			}
			echo '</select></td></tr>';
			self::row_input( 'vat_id', __( 'VAT ID', 'affiliate-captain' ), $v( 'vat_id' ), 'dir="ltr"' );
			$pending = TaxHistory::pending( $id );
			// Only a result for the stored VAT ID (or the one waiting for approval) is meaningful.
			$vies     = \WPAffiliateCaptain\Payouts\Vies::result_for( $id, array( $p ? (string) $p->vat_id : '', $pending ? (string) $pending['new']['vat_id'] : '' ) );
			$vies_for = $vies ? (string) $vies['vat_id'] : '';
			if ( ! $vies && \WPAffiliateCaptain\Payouts\Vies::result( $id ) && $p && '' !== (string) $p->vat_id ) {
				echo '<tr><th scope="row">VIES</th><td>' . esc_html__( 'Not checked yet for this VAT ID.', 'affiliate-captain' ) . '</td></tr>';
			}
			if ( $vies ) {
				$vies_labels = array(
					'valid'          => __( 'valid', 'affiliate-captain' ),
					'invalid'        => __( 'NOT valid', 'affiliate-captain' ),
					'unavailable'    => __( 'VIES not reachable – checked again automatically', 'affiliate-captain' ),
					'not_applicable' => __( 'not an EU VAT ID (no VIES check)', 'affiliate-captain' ),
				);
				/* translators: 1: status, 2: date, 3: consultation number */
				$vies_hint = '';
				if ( 'invalid' === $vies['status'] && ! \WPAffiliateCaptain\Payouts\Vies::enabled() ) {
					$vies_hint = __( 'The VIES check is switched off, so this old result no longer blocks payouts.', 'affiliate-captain' );
				} elseif ( 'invalid' === $vies['status'] ) {
					$vies_hint = __( 'Credit notes with VAT or reverse charge to this partner are blocked until the VAT ID is corrected.', 'affiliate-captain' );
				}
				if ( ! empty( $vies['requester_error'] ) ) {
					$vies_hint .= ( '' !== $vies_hint ? ' ' : '' ) . __( 'VIES refused your own VAT ID (Settings → Payouts): no consultation number until it is corrected.', 'affiliate-captain' );
				}
				/* translators: 1: VAT ID, 2: status, 3: date, 4: consultation number */
				echo '<tr><th scope="row">VIES</th><td>' . esc_html( sprintf( __( '%1$s: %2$s (checked %3$s%4$s)', 'affiliate-captain' ), $vies_for, $vies_labels[ $vies['status'] ], Admin::date( $vies['checked_at'], true ), $vies['consultation'] ? ', ' . sprintf( /* translators: %s: number */ __( 'consultation number %s', 'affiliate-captain' ), $vies['consultation'] ) : '' ) ) . ( $vies['name'] ? '<br>' . esc_html( $vies['name'] ) : '' ) . ( '' !== $vies_hint ? '<br><span class="description">' . esc_html( $vies_hint ) . '</span>' : '' ) . '</td></tr>';
			}
			self::row_input( 'tax_number', __( 'Tax number', 'affiliate-captain' ), $v( 'tax_number' ) );
			// After a rejected save: the method and details that were entered, not the stored ones.
			$methods = ProfileRepository::method_labels();
			$method  = isset( $kept['payout_method'] ) && isset( $methods[ $kept['payout_method'] ] ) ? (string) $kept['payout_method'] : ProfileRepository::method( $p );
			$typed   = ProfileRepository::form_details( $kept );
			echo '<tr><th><label for="wpac-payout-method">' . esc_html__( 'Payout method', 'affiliate-captain' ) . '</label></th><td><select name="payout_method" id="wpac-payout-method" aria-describedby="wpac-payout-method-desc">';
			// Switched-off methods only while the partner uses them (SET-AC-30).
			$options = ProfileRepository::method_options( $p );
			foreach ( $options as $k => $l ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $method, $k, false ), esc_html( $l ) );
			}
			echo '</select><p class="description" id="wpac-payout-method-desc">' . esc_html__( 'Other methods are left out of the SEPA file: the transfer list contains the payment details; pay manually and mark the payout as paid.', 'affiliate-captain' ) . '</p></td></tr>';
			// Fields of the chosen method only (admin.js; all visible without JavaScript) – R5-O48.
			$bank_dep = 'data-wpac-depends="payout_method=' . ProfileRepository::METHOD_SEPA . '|' . ProfileRepository::METHOD_BANK . '"';
			self::row_input( 'account_holder', __( 'Account holder', 'affiliate-captain' ), $v( 'account_holder' ), '', $bank_dep );
			$masked = $p && ProfileRepository::METHOD_SEPA === ProfileRepository::method( $p ) ? Iban::mask( $p->iban_last4, $p->iban_country ) : '';
			self::row_input( 'iban', __( 'IBAN', 'affiliate-captain' ), '', 'autocomplete="off" dir="ltr" placeholder="' . esc_attr( $masked ? $masked . ' – ' . __( 'leave empty to keep', 'affiliate-captain' ) : '' ) . '"', 'data-wpac-depends="payout_method=' . ProfileRepository::METHOD_SEPA . '"' );
			if ( isset( $options[ ProfileRepository::METHOD_BANK ] ) ) {
				// Bank transfer outside SEPA: the stored account number only masked (like the IBAN).
				$bank   = ProfileRepository::bank_details( $p );
				$bv     = static function ( $key ) use ( $bank, $kept ) {
					return isset( $kept[ $key ] ) ? (string) $kept[ $key ] : ( $bank ? (string) $bank[ $key ] : '' );
				};
				$b_dep  = 'data-wpac-depends="payout_method=' . ProfileRepository::METHOD_BANK . '"';
				$b_mask = $bank ? ProfileRepository::bank_mask( (string) $p->iban_last4, $bank['bank_country'] ) : '';
				$b_cty  = $bv( 'bank_country' );
				$ctys   = \WPAffiliateCaptain\Core\Settings::countries();
				if ( '' !== $b_cty && ! isset( $ctys[ $b_cty ] ) ) {
					$ctys[ $b_cty ] = $b_cty;
				}
				echo '<tr ' . $b_dep . '><th><label for="wpac-bank_country">' . esc_html__( 'Country of the bank', 'affiliate-captain' ) . '</label></th><td><select name="bank_country" id="wpac-bank_country"><option value="">—</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute string.
				foreach ( $ctys as $code => $name ) {
					printf( '<option value="%s" %s>%s</option>', esc_attr( $code ), selected( $b_cty, $code, false ), esc_html( $name ) );
				}
				echo '</select></td></tr>';
				self::row_input( 'account_number', __( 'Account number', 'affiliate-captain' ), '', 'autocomplete="off" dir="ltr" placeholder="' . esc_attr( $b_mask ? $b_mask . ' – ' . __( 'leave empty to keep', 'affiliate-captain' ) : '' ) . '"', $b_dep );
				self::row_input( 'bank_code', __( 'Bank code / sort code / routing number', 'affiliate-captain' ), $bv( 'bank_code' ), 'autocomplete="off" dir="ltr"', $b_dep );
				self::row_input( 'bank_name', __( 'Bank name', 'affiliate-captain' ), $bv( 'bank_name' ), 'maxlength="100"', $b_dep );
			}
			self::row_input( 'bic', isset( $options[ ProfileRepository::METHOD_BANK ] ) ? __( 'BIC / SWIFT', 'affiliate-captain' ) : __( 'BIC', 'affiliate-captain' ), $v( 'bic' ), 'dir="ltr"', $bank_dep );
			$details = ProfileRepository::payment_details( $p );
			echo '<tr data-wpac-depends="payout_method=' . esc_attr( ProfileRepository::METHOD_MANUAL ) . '"><th><label for="wpac-payment-details">' . esc_html__( 'Payment details (other method)', 'affiliate-captain' ) . '</label></th><td><textarea name="payment_details" id="wpac-payment-details" rows="3" class="regular-text" autocomplete="off" placeholder="' . esc_attr( null !== $details ? __( 'Stored – leave empty to keep', 'affiliate-captain' ) : __( 'e.g. PayPal: name@example.com', 'affiliate-captain' ) ) . '">' . esc_textarea( $typed ) . '</textarea>';
			if ( null !== $details ) {
				/* translators: %s: stored payment details */
				echo '<p class="description">' . esc_html( sprintf( __( 'Stored: %s', 'affiliate-captain' ), $details ) ) . '</p>';
			}
			echo '</td></tr>';
			echo '</table>';
			if ( current_user_can( Capabilities::MANAGE_PAYOUTS ) ) {
				submit_button( __( 'Save payout details', 'affiliate-captain' ), 'secondary' );
			} else {
				echo '<p class="description">' . esc_html__( 'Only users who manage payouts can change payout details.', 'affiliate-captain' ) . '</p>';
			}
			echo '</form>';
			if ( $pending ) {
				// A change of the tax data by the partner that changes the VAT: approve or reject.
				$tax_labels = ProfileRepository::tax_status_labels();
				$fmt        = static function ( array $f ) use ( $tax_labels ) {
					return implode( ', ', array_filter( array( isset( $tax_labels[ $f['tax_status'] ] ) ? $tax_labels[ $f['tax_status'] ] : '—', $f['country'], $f['vat_id'] ? __( 'VAT ID', 'affiliate-captain' ) . ' ' . $f['vat_id'] : '', $f['tax_number'] ? __( 'Tax number', 'affiliate-captain' ) . ' ' . $f['tax_number'] : '' ) ) );
				};
				/* translators: 1: date, 2: old data, 3: new data */
				echo '<div class="notice notice-warning inline"><p><strong>' . esc_html( sprintf( __( 'The partner changed the tax data on %1$s: %2$s → %3$s.', 'affiliate-captain' ), Admin::date( $pending['requested_at'], true ), $fmt( (array) $pending['old'] + TaxHistory::fields( null ) ), $fmt( (array) $pending['new'] + TaxHistory::fields( null ) ) ) ) . '</strong><br>' . esc_html__( 'The change affects the VAT on credit notes. Until you approve it, the previous data apply; once approved it applies to commissions from now on.', 'affiliate-captain' ) . '</p>';
				if ( current_user_can( Capabilities::MANAGE_PAYOUTS ) ) {
					Admin::form_open( 'tax_approve', 'wpac-inline' );
					echo '<input type="hidden" name="id" value="' . (int) $id . '"><button class="button button-primary">' . esc_html__( 'Approve tax data', 'affiliate-captain' ) . '</button></form> ';
					Admin::form_open( 'tax_reject', 'wpac-inline' );
					echo '<input type="hidden" name="id" value="' . (int) $id . '"><button class="button">' . esc_html__( 'Reject', 'affiliate-captain' ) . '</button></form>';
				}
				echo '</div>';
			}
			$bank_pending = ProfileRepository::pending_bank_change( $id );
			if ( $bank_pending ) {
				/* translators: 1: date, 2: masked new account or payment details */
				echo '<div class="notice notice-warning inline"><p><strong>' . esc_html( sprintf( __( 'New bank details entered in the partner area on %1$s wait for approval: %2$s.', 'affiliate-captain' ), Admin::date( (string) $bank_pending['requested_at'], true ), ProfileRepository::pending_bank_label( $bank_pending ) ) ) . '</strong><br>' . esc_html__( 'The e-mail address or the linked user account of this partner changed shortly before. Until you approve the change, payouts go to the previous account. Make sure the change comes from the partner (e.g. by phone).', 'affiliate-captain' ) . '</p>';
				if ( current_user_can( Capabilities::MANAGE_PAYOUTS ) ) {
					Admin::form_open( 'bank_approve', 'wpac-inline' );
					echo '<input type="hidden" name="id" value="' . (int) $id . '"><button class="button button-primary">' . esc_html__( 'Approve bank details', 'affiliate-captain' ) . '</button></form> ';
					Admin::form_open( 'bank_reject', 'wpac-inline' );
					echo '<input type="hidden" name="id" value="' . (int) $id . '"><button class="button">' . esc_html__( 'Reject', 'affiliate-captain' ) . '</button></form>';
				}
				echo '</div>';
			}
			if ( $p && '' !== (string) $p->vat_id && current_user_can( Capabilities::MANAGE_PAYOUTS ) ) {
				Admin::form_open( 'vies_check', 'wpac-inline' );
				echo '<input type="hidden" name="id" value="' . (int) $id . '"><button class="button">' . esc_html__( 'Check VAT ID with VIES now', 'affiliate-captain' ) . '</button></form>';
			}
		}
		echo '</div></div>';

	}

	/**
	 * Detail view: withholding of the partner (SET-AC-20, owner decision E8 (a)).
	 *
	 * @param int $id Affiliate ID.
	 */
	private static function render_withholding_box( $id ) {
		$field = \WPAffiliateCaptain\Payouts\Withholding::field();
		$value = \WPAffiliateCaptain\Payouts\Withholding::get( $id );
		$kept  = Admin::kept_form( 'withholding_' . $id );
		$pct   = isset( $kept['withholding_percent'] ) ? (string) $kept['withholding_percent'] : \WPAffiliateCaptain\Core\Locale::number( $value['percent'] );
		$note  = isset( $kept['withholding_note'] ) ? (string) $kept['withholding_note'] : $value['note'];
		$legal = ! empty( $field['legal'] ) ? ' <span class="wpac-legal-mark">' . esc_html__( 'Check legally', 'affiliate-captain' ) . '</span>' : '';
		$edit  = current_user_can( Capabilities::MANAGE_PAYOUTS );
		echo '<div class="postbox wpac-withholding"><h2 class="hndle">' . esc_html__( 'Withholding', 'affiliate-captain' ) . '</h2><div class="inside">';
		Admin::form_open( 'withholding_update' );
		echo '<input type="hidden" name="id" value="' . (int) $id . '"><table class="form-table">';
		echo '<tr><th><label for="wpac-withholding_percent">' . esc_html( (string) $field['label'] ) . '</label></th><td><input type="text" inputmode="decimal" id="wpac-withholding_percent" name="withholding_percent" value="' . esc_attr( $pct ) . '" class="small-text" dir="ltr" aria-describedby="wpac-desc-withholding"' . ( $edit ? '' : ' readonly' ) . '> %';
		echo '<p class="description" id="wpac-desc-withholding">' . esc_html( (string) $field['help'] ) . $legal . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $legal is escaped above.
		echo '<tr><th><label for="wpac-withholding_note">' . esc_html__( 'Note on the documents', 'affiliate-captain' ) . '</label></th><td><textarea id="wpac-withholding_note" name="withholding_note" rows="3" class="large-text" maxlength="' . (int) \WPAffiliateCaptain\Payouts\Withholding::NOTE_MAX . '" aria-describedby="wpac-desc-withholding-note"' . ( $edit ? '' : ' readonly' ) . '>' . esc_textarea( $note ) . '</textarea>';
		echo '<p class="description" id="wpac-desc-withholding-note">' . esc_html__( 'Required when a withholding is set, e.g. the legal basis and that the amount is paid to the tax office.', 'affiliate-captain' ) . '</p></td></tr>';
		echo '</table>';
		if ( $edit ) {
			submit_button( __( 'Save withholding', 'affiliate-captain' ), 'secondary' );
		} else {
			echo '<p class="description">' . esc_html__( 'Only users who manage payouts can change payout details.', 'affiliate-captain' ) . '</p>';
		}
		echo '</form></div></div>';
	}

	/**
	 * Detail view: audit history (20 newest entries).
	 *
	 * @param int $id Affiliate ID.
	 */
	private static function render_history_box( $id ) {
		// Audit.
		echo '<div class="postbox"><h2 class="hndle">' . esc_html__( 'History', 'affiliate-captain' ) . '</h2><div class="inside"><ul class="wpac-history">';
		$history = Audit::query( array( 'object_type' => 'affiliate', 'object_id' => $id, 'limit' => 21 ) );
		if ( ! $history ) {
			echo '<li>' . esc_html__( 'No entries yet.', 'affiliate-captain' ) . '</li>';
		}
		foreach ( array_slice( $history, 0, 20 ) as $log ) {
			$user    = $log->actor_id ? get_userdata( (int) $log->actor_id ) : null;
			$details = AuditPage::details_text( (string) $log->details );
			echo '<li><strong>' . esc_html( AuditPage::action_label( $log->action ) ) . '</strong> · ' . esc_html( Admin::date( $log->created_at, true ) ) . ' · ' . esc_html( $user ? $user->display_name : __( 'System', 'affiliate-captain' ) ) . ( '' !== $details ? '<br><span class="description">' . esc_html( $details ) . '</span>' : '' ) . '</li>';
		}
		echo '</ul>';
		if ( count( $history ) > 20 ) {
			// The 20 newest entries; the full history is in the audit log (R5-O51).
			echo '<p><a href="' . esc_url( Admin::url( 'wpac-audit', array( 'object_type' => 'affiliate', 'object_id' => $id ) ) ) . '">' . esc_html__( 'Show the full history in the audit log', 'affiliate-captain' ) . '</a></p>';
		}
		echo '</div></div>';

	}

	/**
	 * Partner without a linked WordPress user: resend the account link or link a user manually.
	 *
	 * @param object $a Affiliate.
	 */
	private static function user_link_box( $a ) {
		$id = (int) $a->id;
		echo '<div class="postbox"><h2 class="hndle">' . esc_html__( 'Partner area access', 'affiliate-captain' ) . '</h2><div class="inside">';
		$existing = get_user_by( 'email', $a->email );
		if ( $existing && user_can( $existing, 'edit_posts' ) ) {
			echo '<p>' . esc_html__( 'The partner\'s e-mail address belongs to an account with backend rights (e.g. an administrator or editor). Such accounts are never linked to a partner. Use a different e-mail address for the partner or link a customer account below.', 'affiliate-captain' ) . '</p>';
		} elseif ( $existing ) {
			echo '<p>' . esc_html(
				AffiliateRepository::user_link_pending( $id )
					? __( 'A customer account with the partner\'s e-mail address exists. The partner received a link to connect it (valid for 7 days) and has not used it yet.', 'affiliate-captain' )
					: __( 'A customer account with the partner\'s e-mail address exists, but the link to connect it has expired or was never sent.', 'affiliate-captain' )
			) . '</p>';
			Admin::form_open( 'user_link_resend', 'wpac-inline' );
			echo '<input type="hidden" name="id" value="' . (int) $id . '"><p><button class="button">' . esc_html__( 'Resend account link', 'affiliate-captain' ) . '</button></p></form>';
		} else {
			echo '<p>' . esc_html__( 'There is no WordPress account with the partner\'s e-mail address.', 'affiliate-captain' ) . '</p>';
		}
		Admin::form_open( 'user_link_manual' );
		echo '<input type="hidden" name="id" value="' . (int) $id . '"><p><label for="wpac-link-user">' . esc_html__( 'Link WordPress user manually (user ID or e-mail address)', 'affiliate-captain' ) . '</label><br><input type="text" id="wpac-link-user" name="user" class="regular-text" required> <button class="button" data-wpac-confirm="' . esc_attr__( 'Link this WordPress user to the partner? Whoever can log in to the account then sees the partner area including payouts.', 'affiliate-captain' ) . '">' . esc_html__( 'Link user', 'affiliate-captain' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Only accounts without backend rights (customers, subscribers) that are not linked to another partner. Make sure the account belongs to the partner.', 'affiliate-captain' ) . '</p></form>';
		echo '</div></div>';
	}

	/**
	 * Broadcast mail to all active partners (or one group), sent in batches.
	 */
	private static function broadcast_box() {
		if ( ! \WPAffiliateCaptain\Core\Features::enabled( 'broadcast' ) ) {
			return; // Broadcast mail switched off (SET-AC-26).
		}
		$state = \WPAffiliateCaptain\Affiliates\Notifications::broadcast_state();
		echo '<details class="wpac-broadcast"><summary>' . esc_html__( 'Write to all active partners', 'affiliate-captain' ) . '</summary>';
		if ( $state ) {
			echo '<p class="description">' . esc_html(
				empty( $state['done'] )
					/* translators: 1: sent, 2: total */
					? sprintf( __( 'Broadcast mail is being sent: %1$d of %2$d.', 'affiliate-captain' ), (int) $state['sent'] + (int) $state['skipped'], (int) $state['total'] )
					/* translators: 1: date, 2: sent, 3: skipped */
					: sprintf( __( 'Last broadcast mail on %1$s: %2$d sent, %3$d skipped (unsubscribed or restricted).', 'affiliate-captain' ), wp_date( get_option( 'date_format' ), (int) $state['started'] ), (int) $state['sent'], (int) $state['skipped'] )
			) . '</p>';
		}
		Admin::form_open( 'broadcast_send' );
		echo '<p><label for="wpac_broadcast_subject">' . esc_html__( 'Subject', 'affiliate-captain' ) . '</label><br><input type="text" class="regular-text" id="wpac_broadcast_subject" name="broadcast_subject" required maxlength="190"></p>';
		echo '<p><label for="wpac_broadcast_message">' . esc_html__( 'Text (plain text; an unsubscribe link is added)', 'affiliate-captain' ) . '</label><br><textarea class="large-text" rows="6" id="wpac_broadcast_message" name="broadcast_message" required></textarea></p>';
		echo '<p><label for="wpac_broadcast_group">' . esc_html__( 'Recipients', 'affiliate-captain' ) . '</label><br><select id="wpac_broadcast_group" name="broadcast_group"><option value="0">' . esc_html__( 'All active partners', 'affiliate-captain' ) . '</option>';
		foreach ( \WPAffiliateCaptain\Affiliates\Groups::options() as $gid => $gname ) {
			echo '<option value="' . (int) $gid . '">' . esc_html( $gname ) . '</option>';
		}
		echo '</select></p><p><button class="button" data-wpac-confirm="' . esc_attr__( 'Send this e-mail to the selected partners now?', 'affiliate-captain' ) . '">' . esc_html__( 'Send', 'affiliate-captain' ) . '</button></p></form></details>';
	}

	/**
	 * Partners without the current terms acceptance: count and the reminder button.
	 */
	private static function terms_reminder_box() {
		$terms = Agreements::current( 0 );
		list( $missing ) = Agreements::missing_current();
		$state = Agreements::reminder_state();
		if ( ! $missing ) {
			return;
		}
		echo '<div class="notice notice-info inline"><p>';
		/* translators: %d: number of partners */
		echo esc_html( sprintf( _n( '%d active partner has not accepted the current partner terms yet; credit notes cannot be issued to them.', '%d active partners have not accepted the current partner terms yet; credit notes cannot be issued to them.', count( $missing ), 'affiliate-captain' ), count( $missing ) ) ) . ' ';
		if ( $terms['page_id'] ) {
			echo esc_html__( 'They are asked to accept them when they log in to the partner area.', 'affiliate-captain' );
		}
		echo '</p>';
		if ( $state && empty( $state['done'] ) ) {
			/* translators: 1: sent, 2: total */
			echo '<p>' . esc_html( sprintf( __( 'Reminders are being sent: %1$d of %2$d.', 'affiliate-captain' ), (int) $state['sent'], (int) $state['total'] ) ) . ( ! empty( $state['paused'] ) ? ' ' . esc_html__( 'Paused while maintenance mode is on.', 'affiliate-captain' ) : '' ) . '</p>';
		} else {
			if ( $state && ! empty( $state['done'] ) ) {
				/* translators: 1: date, 2: number */
				echo '<p class="description">' . esc_html( sprintf( _n( 'Last reminder on %1$s: %2$d e-mail sent.', 'Last reminder on %1$s: %2$d e-mails sent.', (int) $state['sent'], 'affiliate-captain' ), wp_date( get_option( 'date_format' ), (int) $state['started'] ), (int) $state['sent'] ) ) . '</p>';
			}
			$recipients = count( Agreements::reminder_recipients( $missing ) );
			if ( $recipients ) {
				Admin::form_open( 'terms_remind' );
				/* translators: %d: number of partners */
				echo '<p><button class="button" data-wpac-confirm="' . esc_attr( sprintf( _n( 'Send an e-mail to %d active partner without the current acceptance?', 'Send an e-mail to %d active partners without the current acceptance?', $recipients, 'affiliate-captain' ), $recipients ) ) . '">' . esc_html__( 'Ask partners to accept the current terms', 'affiliate-captain' ) . '</button>';
				if ( $recipients < count( $missing ) ) {
					/* translators: %d: number of partners */
					echo ' <span class="description">' . esc_html( sprintf( _n( '%d partner is left out (reminded in the last 7 days, restricted or without a valid e-mail address).', '%d partners are left out (reminded in the last 7 days, restricted or without a valid e-mail address).', count( $missing ) - $recipients, 'affiliate-captain' ), count( $missing ) - $recipients ) ) . '</span>';
				}
				echo '</p></form>';
			}
		}
		echo '</div>';
	}

	/**
	 * Account statement (balance ledger) with integrity check.
	 *
	 * @param int $id Affiliate.
	 */
	private static function render_balance( $id ) {
		$currencies = \WPAffiliateCaptain\Commissions\Balance::currencies( $id );
		if ( ! $currencies ) {
			echo '<p>' . esc_html__( 'No bookings yet. The account starts with the first approved commission.', 'affiliate-captain' ) . '</p>';
			return;
		}
		$labels = \WPAffiliateCaptain\Commissions\Balance::type_labels();
		foreach ( $currencies as $cur ) {
			$problems = \WPAffiliateCaptain\Commissions\Balance::verify( $id, $cur );
			$bal = \WPAffiliateCaptain\Commissions\Balance::get( $id, $cur );
			/* translators: 1: currency, 2: balance */
			echo '<h3>' . esc_html( sprintf( __( 'Account %1$s – balance %2$s', 'affiliate-captain' ), $cur, Money::format( $bal, $cur ) ) ) . '</h3>';
			// Minimum payout of the partner's program or payment method, only when it differs from the
			// general value (wpac_setting, SET-AC-19a).
			$own_info = \WPAffiliateCaptain\Core\Fx::min_payout_info( $cur, array( 'affiliate_id' => $id ) );
			$own_min  = $own_info['minor'];
			if ( null !== $own_min && \WPAffiliateCaptain\Core\Fx::min_payout( $cur ) !== $own_min ) {
				$own_text = \WPAffiliateCaptain\Admin\Pages\PayoutsPage::min_text( $cur, $id );
				// AU-06: a minimum of the payment method is not one of the partner program (min_text() names its source).
				if ( 'method' === $own_info['source'] ) {
					/* translators: %s: amount with its source, e.g. "€100.00 (minimum of the payment method)" */
					$own_line = sprintf( __( 'Minimum payout for this partner: %s', 'affiliate-captain' ), $own_text );
				} else {
					/* translators: %s: amount */
					$own_line = sprintf( __( 'Minimum payout for this partner (partner program): %s', 'affiliate-captain' ), $own_text );
				}
				echo '<p class="description wpac-partner-min-payout">' . esc_html( $own_line ) . '</p>';
			}
			// The balance is net; refunds of commissions paid out with VAT also take that VAT back.
			$gross = \WPAffiliateCaptain\Commissions\Dunning::open( $id, $cur );
			if ( $gross !== $bal ) {
				/* translators: %s: amount */
				echo '<p class="description">' . esc_html( sprintf( __( 'Including VAT (and VAT corrections of earlier credit notes): %s', 'affiliate-captain' ), Money::format( $gross, $cur ) ) ) . '</p>';
			}
			$bal = $gross;
			if ( $bal < 0 && current_user_can( \WPAffiliateCaptain\Core\Capabilities::MANAGE_PAYOUTS ) ) {
				// Negative balance (clawbacks without new earnings): settle it.
				Admin::form_open( 'balance_writeoff' );
				echo '<input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="currency" value="' . esc_attr( $cur ) . '">';
				echo '<p><label for="wpac-writeoff-' . esc_attr( $cur ) . '">' . esc_html__( 'Reason for the write-off', 'affiliate-captain' ) . '</label><br><input type="text" required class="regular-text" id="wpac-writeoff-' . esc_attr( $cur ) . '" name="reason"> ';
				/* translators: %s: amount */
				echo '<button class="button" data-wpac-confirm="' . esc_attr( sprintf( __( 'Write off %s? The amount is no longer offset against future commissions.', 'affiliate-captain' ), html_entity_decode( Money::format( -$bal, $cur ), ENT_QUOTES, 'UTF-8' ) ) ) . '">' . esc_html__( 'Write off negative balance', 'affiliate-captain' ) . '</button></p></form>';
				echo '<p class="description">' . esc_html__( 'Otherwise the negative balance is offset against the next commissions.', 'affiliate-captain' ) . '</p>';
				$partner = AffiliateRepository::find( $id );
				if ( $partner && 'terminated' === $partner->status ) {
					// Ended partnership: nothing left to offset – claim it back.
					$history = \WPAffiliateCaptain\Commissions\Dunning::history( $id, $cur );
					echo '<h4>' . esc_html__( 'Claim back', 'affiliate-captain' ) . '</h4><ul>';
					$dunning_due = '';
					foreach ( $history as $h ) {
						$dunning_due = \WPAffiliateCaptain\Commissions\Dunning::deadline_end( (array) $h );
						echo '<li>' . esc_html(
							'' !== $dunning_due
								/* translators: 1: level, 2: date, 3: end of the payment deadline */
								? sprintf( __( 'Level %1$d sent on %2$s, payment deadline until %3$s', 'affiliate-captain' ), (int) $h['level'], Admin::date( $h['at'], true ), Admin::date( $dunning_due ) )
								/* translators: 1: level, 2: date */
								: sprintf( __( 'Level %1$d sent on %2$s', 'affiliate-captain' ), (int) $h['level'], Admin::date( $h['at'], true ) )
						) . '</li>';
					}
					echo '</ul>';
					$dunning_next = \WPAffiliateCaptain\Commissions\Dunning::next_stage( $history );
					if ( '' !== $dunning_due && $dunning_next && $dunning_due > \WPAffiliateCaptain\Core\Db::now() ) {
						/* translators: %s: end of the payment deadline */
						echo '<p class="description wpac-dunning-wait">' . esc_html( sprintf( __( 'The payment deadline of the last stage runs until %s. Send the next stage only after it has passed.', 'affiliate-captain' ), Admin::date( $dunning_due ) ) ) . '</p>';
					}
					$dunning_blocked = \WPAffiliateCaptain\Commissions\Dunning::blocked_reason( $partner );
					if ( '' !== $dunning_blocked && $dunning_next ) {
						echo '<p class="description">' . esc_html( $dunning_blocked ) . '</p>';
					} elseif ( $dunning_next ) {
						Admin::form_open( 'dunning_send', 'wpac-inline' );
						/* translators: 1: amount, 2: e-mail address */
						$dunning_confirm = sprintf( __( 'Send a payment request for %1$s to %2$s now?', 'affiliate-captain' ), html_entity_decode( Money::format( -$bal, $cur ), ENT_QUOTES, 'UTF-8' ), $partner->email );
						/* translators: %d: level */
						echo '<input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="currency" value="' . esc_attr( $cur ) . '"><input type="hidden" name="level" value="' . (int) $dunning_next['level'] . '"><button class="button" data-wpac-confirm="' . esc_attr( $dunning_confirm ) . '">' . esc_html( sprintf( __( 'Send payment request (level %d)', 'affiliate-captain' ), (int) $dunning_next['level'] ) ) . '</button></form> ';
					} elseif ( \WPAffiliateCaptain\Commissions\Dunning::ended_without_final( $history ) ) {
						echo '<p class="description wpac-dunning-no-final">' . esc_html__( 'No further stage: the number of stages was lowered after these were sent, so no final reminder was sent. Write the balance off or hand it over for collection.', 'affiliate-captain' ) . '</p>';
					} else {
						echo '<p class="description">' . esc_html__( 'All reminders were sent. Write the balance off or hand it over for collection.', 'affiliate-captain' ) . '</p>';
					}
					Admin::form_open( 'repayment', 'wpac-inline' );
					echo '<input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="currency" value="' . esc_attr( $cur ) . '"><input type="hidden" name="repayment_token" value="' . esc_attr( strtolower( wp_generate_password( 20, false ) ) ) . '"><label>' . esc_html__( 'Payment received', 'affiliate-captain' ) . ' <input type="text" name="amount" size="8" inputmode="decimal"></label> <input type="text" name="note" aria-label="' . esc_attr__( 'Bank reference', 'affiliate-captain' ) . '" placeholder="' . esc_attr__( 'Bank reference', 'affiliate-captain' ) . '"> <button class="button">' . esc_html__( 'Book repayment', 'affiliate-captain' ) . '</button></form>';
				}
			}
			if ( $problems ) {
				echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'Integrity check failed:', 'affiliate-captain' ) . '</strong></p><ul>';
				foreach ( $problems as $p ) {
					echo '<li>' . esc_html( $p ) . '</li>';
				}
				echo '</ul></div>';
			} else {
				echo '<p class="description">✔ ' . esc_html__( 'Integrity check passed: booking chain intact, balance matches the approved, unpaid commissions.', 'affiliate-captain' ) . '</p>';
			}
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Booking', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Reference', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Amount', 'affiliate-captain' ) . '</th><th>' . esc_html__( 'Balance', 'affiliate-captain' ) . '</th></tr></thead><tbody>';
			foreach ( \WPAffiliateCaptain\Commissions\Balance::entries( $id, $cur ) as $e ) {
				$ref = $e->commission_id ? '<a href="' . esc_url( Admin::url( 'wpac-commissions', array( 'action' => 'view', 'id' => $e->commission_id ) ) ) . '">#' . (int) $e->commission_id . '</a> ' : '';
				$ref .= $e->payout_id ? '<a href="' . esc_url( Admin::url( 'wpac-payouts', array( 'action' => 'receipt', 'id' => $e->payout_id ) ) ) . '">' . esc_html( $e->reference ) . '</a>' : esc_html( $e->reference );
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td class="%s">%s</td><td>%s</td></tr>',
					esc_html( Admin::date( $e->created_at, true ) ),
					esc_html( isset( $labels[ $e->type ] ) ? $labels[ $e->type ] : $e->type ),
					$ref, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					(int) $e->amount_minor < 0 ? 'wpac-negative' : '',
					esc_html( Money::format( (int) $e->amount_minor, $cur ) ),
					esc_html( Money::format( (int) $e->balance_minor, $cur ) )
				);
			}
			echo '</tbody></table>';
		}
	}

	/**
	 * Tab navigation + content of the partner detail page.
	 *
	 * @param int   $id    Affiliate.
	 * @param array $parts Rendered sections per tab.
	 */
	private static function render_tabs( $id, array $parts ) {
		$tabs = array(
			'overview' => __( 'Overview', 'affiliate-captain' ),
			'profile'  => __( 'Profile', 'affiliate-captain' ),
			'codes'    => __( 'Partner codes', 'affiliate-captain' ),
			'payout'   => __( 'Payout details', 'affiliate-captain' ),
			'balance'  => __( 'Account statement', 'affiliate-captain' ),
			'history'  => __( 'History', 'affiliate-captain' ),
		);
		$tab = Admin::get( 'tab' );
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'overview';
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Partner sections', 'affiliate-captain' ) . '">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a class="nav-tab %s" href="%s"%s>%s</a>', $key === $tab ? 'nav-tab-active' : '', esc_url( Admin::url( 'wpac-affiliates', array( 'action' => 'edit', 'id' => $id, 'tab' => $key ) ) ), $key === $tab ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav><div class="wpac-tabs-content">';
		echo implode( '', isset( $parts[ $tab ] ) ? $parts[ $tab ] : array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sections are escaped while rendering.
		echo '</div>';
	}

	/**
	 * Language of e-mails and credit notes of a partner (SET-AC-17).
	 *
	 * @param int $id Partner.
	 */
	private static function row_locale( $id ) {
		$current = \WPAffiliateCaptain\Core\Locale::partner( $id );
		$site    = \WPAffiliateCaptain\Core\Locale::site();
		echo '<tr><th><label for="wpac-locale">' . esc_html__( 'Language of e-mails and credit notes', 'affiliate-captain' ) . '</label></th><td><select id="wpac-locale" name="wpac_locale" aria-describedby="wpac-locale-desc">';
		foreach ( \WPAffiliateCaptain\Core\Locale::installed() as $locale => $name ) {
			/* translators: %s: language name */
			$label = $locale === $site ? sprintf( __( 'Site language: %s', 'affiliate-captain' ), $name ) : $name;
			printf( '<option value="%s"%s>%s</option>', esc_attr( $locale === $site ? '' : $locale ), selected( $locale === $site ? '' : $locale, $current, false ), esc_html( $label ) );
		}
		echo '</select><p class="description" id="wpac-locale-desc">' . esc_html__( 'Credit notes, cancellations and e-mails to this partner are written in this language. Site language: credit notes in the site language, e-mails in the language of the partner\'s user account. Applies to documents issued from now on.', 'affiliate-captain' ) . ' <span class="wpac-legal-mark">' . esc_html__( 'Check legally', 'affiliate-captain' ) . '</span></p></td></tr>';
	}

	/**
	 * Help texts of the partner fields (form "Add partner" and profile, P5-12).
	 *
	 * @return array<string,string>
	 */
	private static function field_help() {
		return array(
			'name'    => __( 'Public name of the partner: shown in the "recommended by" box, in creatives and in e-mails.', 'affiliate-captain' ),
			'email'   => __( 'Notifications go to this address. It also decides which WordPress account can be linked to the partner.', 'affiliate-captain' ),
			'website' => __( 'Optional. Shown together with the public name.', 'affiliate-captain' ),
			'channel' => __( 'How the partner promotes you, e.g. blog, podcast or newsletter (optional).', 'affiliate-captain' ),
			'slug'    => __( 'Short name in the partner link (e.g. /partner/{slug}/; letters, digits, hyphens). Links with the previous name stop working after a change. A name that is already taken gets a number added.', 'affiliate-captain' ),
		);
	}

	/**
	 * Input row. A field with "required" in $extra gets a visible * (explained by the note above
	 * the form); a help text and an error are linked with aria-describedby (P5-12).
	 *
	 * @param string $name  Name.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $extra Extra attributes (escaped).
	 * @param string $row   Extra attributes of the row (escaped).
	 * @param string $help  Help text below the field ('' = none).
	 * @param string $error Error of a rejected save ('' = none).
	 */
	private static function row_input( $name, $label, $value, $extra = '', $row = '', $help = '', $error = '' ) {
		$type     = false !== strpos( $extra, 'type=' ) ? '' : 'type="text"';
		$required = (bool) preg_match( '/(^|\s)required(\s|=|$)/', $extra );
		$ids      = array_filter( array( '' !== $help ? 'wpac-' . $name . '-desc' : '', '' !== $error ? 'wpac-' . $name . '-err' : '' ) );
		$aria     = ( $ids ? ' aria-describedby="' . esc_attr( implode( ' ', $ids ) ) . '"' : '' ) . ( '' !== $error ? ' aria-invalid="true"' : '' );
		printf(
			'<tr%6$s><th><label for="wpac-%1$s">%2$s%7$s</label></th><td><input %5$s id="wpac-%1$s" name="%1$s" value="%3$s" class="regular-text" %4$s%8$s>%9$s%10$s</td></tr>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $value ),
			$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$type, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'' !== $row ? ' ' . $row : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute strings of the callers.
			$required ? ' <span class="wpac-required" aria-hidden="true">*</span>' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.
			$aria, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			'' !== $error ? '<p class="wpac-field-error" id="wpac-' . esc_attr( $name ) . '-err">' . esc_html( $error ) . '</p>' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here.
			'' !== $help ? '<p class="description" id="wpac-' . esc_attr( $name ) . '-desc">' . esc_html( $help ) . '</p>' : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here.
		);
	}

	/**
	 * Group select row.
	 *
	 * @param int $current Current group.
	 */
	private static function row_group( $current ) {
		echo '<tr><th><label for="wpac-group">' . esc_html__( 'Partner group', 'affiliate-captain' ) . '</label></th><td><select id="wpac-group" name="group_id"><option value="0">—</option>';
		foreach ( Groups::options() as $gid => $name ) {
			printf( '<option value="%d" %s>%s</option>', (int) $gid, selected( $current, $gid, false ), esc_html( $name ) );
		}
		echo '</select></td></tr>';
	}
}
