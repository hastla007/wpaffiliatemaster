<?php
/**
 * Payout profiles: tax status, address, VAT ID and encrypted bank details (IBAN for SEPA
 * transfers, account number and bank code for bank transfers outside SEPA, or free-text payment
 * details for other methods that are paid manually).
 * Reading full details requires the wpac_view_tax_data capability.
 *
 * @package WPAffiliateCaptain
 */

namespace WPAffiliateCaptain\Payouts;

use WPAffiliateCaptain\Core\Audit;
use WPAffiliateCaptain\Core\Crypto;
use WPAffiliateCaptain\Core\Db;
use WPAffiliateCaptain\Core\Iban;

defined( 'ABSPATH' ) || exit;

final class ProfileRepository {

	/**
	 * Labels.
	 *
	 * @return array
	 */
	public static function tax_status_labels() {
		return array(
			'private'        => __( 'Private individual', 'affiliate-captain' ),
			'small_business' => __( 'Small business (no VAT, e.g. §19 UStG)', 'affiliate-captain' ),
			'business'       => __( 'Business (VAT registered)', 'affiliate-captain' ),
		);
	}

	/** Payout by SEPA transfer (IBAN). */
	const METHOD_SEPA = 'sepa';

	/** Payout by another method (PayPal, Wise, foreign bank …): free-text payment details, paid manually. */
	const METHOD_MANUAL = 'manual';

	/** Prefix of the encrypted payment details of the manual method (distinguishes them from an IBAN). */
	const MANUAL_PREFIX = 'manual:';

	/** Payout by bank transfer outside SEPA (account number, bank code, bank country; SET-AC-30, since plugin 0.22.0). */
	const METHOD_BANK = 'bank';

	/** Prefix of the encrypted account details of the non-SEPA bank transfer (JSON follows). */
	const BANK_PREFIX = 'bank:';

	/** Fields of the non-SEPA account (stored encrypted together; holder and BIC/SWIFT in their columns). */
	const BANK_FIELDS = array( 'account_number', 'bank_code', 'bank_name', 'bank_country' );

	/**
	 * Payout method labels.
	 *
	 * @return array
	 */
	public static function method_labels() {
		return array(
			self::METHOD_SEPA   => __( 'Bank transfer (SEPA, IBAN)', 'affiliate-captain' ),
			self::METHOD_BANK   => __( 'Bank transfer (non-SEPA: account number and bank code)', 'affiliate-captain' ),
			self::METHOD_MANUAL => __( 'Other payment method (e.g. PayPal), paid manually', 'affiliate-captain' ),
		);
	}

	/**
	 * Whether partners may choose another payment method (setting "payout_method_manual").
	 *
	 * @return bool
	 */
	public static function manual_enabled() {
		return self::method_enabled( self::METHOD_MANUAL );
	}

	/**
	 * Whether partners may newly choose a payout method: settings payout_method_sepa (default on),
	 * payout_method_bank (default off) and payout_method_manual (default on).
	 *
	 * @param string $method sepa|bank|manual.
	 * @return bool
	 */
	public static function method_enabled( $method ) {
		$keys = array(
			self::METHOD_SEPA   => array( 'payout_method_sepa', true ),
			self::METHOD_BANK   => array( 'payout_method_bank', false ),
			self::METHOD_MANUAL => array( 'payout_method_manual', true ),
		);
		if ( ! isset( $keys[ $method ] ) ) {
			return false;
		}
		$on = \WPAffiliateCaptain\Core\Settings::get( $keys[ $method ][0] );
		return null === $on ? $keys[ $method ][1] : (bool) $on;
	}

	/**
	 * Methods a partner can choose: the switched-on ones plus the method the partner already uses
	 * (kept until changing). With every method switched off, SEPA stays (never an empty choice).
	 *
	 * @param object|null $profile Profile.
	 * @return array
	 */
	public static function method_options( $profile ) {
		$current = self::current_method( $profile );
		$labels  = array();
		foreach ( self::method_labels() as $key => $label ) {
			if ( $key === $current || self::method_enabled( $key ) ) {
				$labels[ $key ] = $label;
			}
		}
		if ( ! $labels ) {
			$labels[ self::METHOD_SEPA ] = self::method_labels()[ self::METHOD_SEPA ];
		}
		return $labels;
	}

	/**
	 * Method of the stored payout destination, or '' when no details are stored yet.
	 *
	 * @param object|null $profile Profile.
	 * @return string
	 */
	private static function current_method( $profile ) {
		return $profile && '' !== (string) $profile->iban_encrypted ? self::method( $profile ) : '';
	}

	/**
	 * Whether an input changes where the money goes (stored IBAN, payment details or method):
	 * such a change needs a confirmation by the partner (password).
	 *
	 * @param object|null $profile Stored profile.
	 * @param array       $in      Input as passed to save().
	 * @return bool
	 */
	public static function changes_destination( $profile, array $in ) {
		if ( ! $profile || '' === (string) $profile->iban_encrypted ) {
			return false; // First details: nothing is redirected.
		}
		$old    = self::method( $profile );
		$method = isset( $in['payout_method'] ) && isset( self::method_labels()[ $in['payout_method'] ] ) ? (string) $in['payout_method'] : $old;
		if ( $method !== $old ) {
			return true;
		}
		if ( self::METHOD_MANUAL === $method ) {
			$details = trim( Db::cut( sanitize_textarea_field( isset( $in['payment_details'] ) ? (string) $in['payment_details'] : '' ), 500 ) );
			return '' !== $details && self::payment_details( $profile ) !== $details;
		}
		if ( self::METHOD_BANK === $method ) {
			// Account number, bank code, bank name or country: all decide where the money goes.
			$bank = self::bank_input( $profile, $in );
			if ( is_wp_error( $bank ) ) {
				return true; // Refused by save() anyway; never let it pass without the password.
			}
			// Outside SEPA the SWIFT/BIC names the receiving bank and the holder the account of many
			// banks (no IBAN check digits): both redirect the money like the account number (P4-08).
			return ( null !== $bank && self::bank_details( $profile ) !== $bank ) || self::bank_holder_changed( $profile, $in );
		}
		$iban = Iban::normalize( isset( $in['iban'] ) ? (string) $in['iban'] : '' );
		return '' !== $iban && self::iban( $profile ) !== $iban;
	}

	/**
	 * Whether an input changes the SWIFT/BIC or the account holder of a stored non-SEPA account
	 * (normalized as save() stores them; P4-08).
	 *
	 * @param object|null $profile Stored profile.
	 * @param array       $in      Input as passed to save().
	 * @return bool
	 */
	private static function bank_holder_changed( $profile, array $in ) {
		if ( ! $profile || self::METHOD_BANK !== self::method( $profile ) ) {
			return false;
		}
		$holder = sanitize_text_field( isset( $in['account_holder'] ) ? (string) $in['account_holder'] : '' );
		$bic    = strtoupper( substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', isset( $in['bic'] ) ? (string) $in['bic'] : '' ), 0, 11 ) );
		return (string) $profile->account_holder !== $holder || strtoupper( (string) $profile->bic ) !== $bic;
	}

	/**
	 * Payment details with most characters hidden, to show the partner what is stored
	 * ("PayPal: an•••@example.com", long numbers only with their last 4 digits).
	 *
	 * @param string $details Details.
	 * @return string
	 */
	public static function mask_details( $details ) {
		$out = array();
		foreach ( preg_split( '/(\s+)/u', (string) $details, -1, PREG_SPLIT_DELIM_CAPTURE ) as $token ) {
			if ( preg_match( '/^([^@\s]{1,2})[^@\s]*(@\S+)$/u', $token, $m ) ) {
				$token = $m[1] . '•••' . $m[2];
			} elseif ( preg_match_all( '/\d/', $token ) >= 6 ) {
				$token = '•••' . substr( $token, -4 );
			}
			$out[] = $token;
		}
		return implode( '', $out );
	}

	/**
	 * PayPal address in free-text payment details ("PayPal: name@example.com"): the first e-mail
	 * address; '' when there is none.
	 *
	 * @param string|null $details Payment details.
	 * @return string
	 */
	public static function paypal_email( $details ) {
		if ( null === $details || ! preg_match( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', (string) $details, $m ) ) {
			return '';
		}
		return strtolower( $m[0] );
	}

	/**
	 * Input of a rejected admin form to show again: never the IBAN, the payment details only
	 * encrypted (the form store is a plain transient), the chosen method kept.
	 *
	 * @param array $in Input as passed to save().
	 * @return array
	 */
	public static function form_keep( array $in ) {
		$details = trim( isset( $in['payment_details'] ) ? (string) $in['payment_details'] : '' );
		unset( $in['iban'], $in['payment_details'], $in['account_number'] ); // Account number: like the IBAN, never kept.
		$kept = array_map( 'sanitize_textarea_field', $in );
		if ( '' !== $details ) {
			$kept['payment_details_encrypted'] = Crypto::encrypt( $details );
		}
		return $kept;
	}

	/**
	 * Payment details typed into a rejected form (see form_keep()), '' when none.
	 *
	 * @param array $kept Kept form.
	 * @return string
	 */
	public static function form_details( array $kept ) {
		return isset( $kept['payment_details_encrypted'] ) ? (string) Crypto::decrypt( (string) $kept['payment_details_encrypted'] ) : '';
	}

	/**
	 * Length in characters.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text, 'UTF-8' ) : strlen( (string) $text );
	}

	/**
	 * Label of a profile field (messages).
	 *
	 * @param string $field Field.
	 * @return string
	 */
	private static function field_label( $field ) {
		$labels = array(
			'legal_name'     => __( 'Name / company', 'affiliate-captain' ),
			'account_holder' => __( 'Account holder', 'affiliate-captain' ),
			'vat_id'         => __( 'VAT ID', 'affiliate-captain' ),
			'bank_name'      => __( 'Bank name', 'affiliate-captain' ),
		);
		return isset( $labels[ $field ] ) ? $labels[ $field ] : $field;
	}

	/**
	 * Payout method of a profile. The manual method stores its encrypted payment details in the
	 * same column as the IBAN, without IBAN country/last digits (an IBAN always has both). The
	 * non-SEPA bank transfer stores its encrypted account (JSON) there too, without IBAN country
	 * but with the last four characters of the account number (no schema change; SET-AC-30).
	 *
	 * @param object|null $profile Profile.
	 * @return string sepa|bank|manual
	 */
	public static function method( $profile ) {
		if ( $profile && '' !== (string) $profile->iban_encrypted && '' === (string) $profile->iban_country ) {
			return '' !== (string) $profile->iban_last4 ? self::METHOD_BANK : self::METHOD_MANUAL;
		}
		return self::METHOD_SEPA;
	}

	/**
	 * Decrypted account of the non-SEPA bank transfer (null for other methods or when not
	 * decryptable): account_number, bank_code, bank_name, bank_country.
	 *
	 * @param object|null $profile Profile.
	 * @return array|null
	 */
	public static function bank_details( $profile ) {
		if ( self::METHOD_BANK !== self::method( $profile ) ) {
			return null;
		}
		$plain = Crypto::decrypt( (string) $profile->iban_encrypted );
		if ( null === $plain || 0 !== strpos( $plain, self::BANK_PREFIX ) ) {
			return null;
		}
		$data = json_decode( (string) substr( $plain, strlen( self::BANK_PREFIX ) ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$out = array();
		foreach ( self::BANK_FIELDS as $f ) {
			$out[ $f ] = isset( $data[ $f ] ) ? (string) $data[ $f ] : '';
		}
		return $out;
	}

	/**
	 * Masked non-SEPA account for display, e.g. "US •••• 6789".
	 *
	 * @param string $last4   Last four characters of the account number.
	 * @param string $country Bank country.
	 * @return string
	 */
	public static function bank_mask( $last4, $country = '' ) {
		return '' === (string) $last4 ? '' : trim( $country . ' •••• ' . $last4 );
	}

	/**
	 * Label of the bank code in a country (routing number, sort code, BSB, IFSC …).
	 *
	 * @param string $country Bank country.
	 * @return string
	 */
	public static function bank_code_label( $country ) {
		switch ( strtoupper( (string) $country ) ) {
			case 'US':
				return __( 'Routing number (ABA)', 'affiliate-captain' );
			case 'GB':
				return __( 'Sort code', 'affiliate-captain' );
			case 'CA':
				return __( 'Institution and transit number', 'affiliate-captain' );
			case 'AU':
				return __( 'BSB number', 'affiliate-captain' );
			case 'IN':
				return __( 'IFSC', 'affiliate-captain' );
		}
		return __( 'Bank code', 'affiliate-captain' );
	}

	/**
	 * Format rules of non-SEPA accounts per bank country: deliberately lenient (they catch typos,
	 * not every bank's own scheme). Keys: account (min, max digits), code (min, max digits, or
	 * "ifsc"; null = no bank code needed), code_required, aba (checksum of US routing numbers).
	 * Countries without a rule: account number 4–34 letters or digits, bank code optional.
	 *
	 * @return array
	 */
	public static function bank_rules() {
		$rules = array(
			'US' => array(
				'account'       => array( 4, 17 ),
				'code'          => array( 9, 9 ),
				'code_required' => true,
				'aba'           => true,
			),
			'GB' => array(
				'account'       => array( 6, 10 ),
				'code'          => array( 6, 6 ),
				'code_required' => true,
			),
			'CA' => array(
				'account'       => array( 5, 12 ),
				'code'          => array( 8, 9 ),
				'code_required' => true,
			),
			'AU' => array(
				'account'       => array( 5, 10 ),
				'code'          => array( 6, 6 ),
				'code_required' => true,
			),
			'NZ' => array(
				'account'       => array( 15, 16 ),
				'code'          => null,
				'code_required' => false,
			),
			'IN' => array(
				'account'       => array( 9, 18 ),
				'code'          => 'ifsc',
				'code_required' => true,
			),
		);
		/**
		 * Format rules of bank accounts outside SEPA per bank country (ISO code => rule, see
		 * ProfileRepository::bank_rules()). Add or relax countries here.
		 *
		 * @since plugin 0.22.0
		 * @param array $rules Rules.
		 */
		$filtered = apply_filters( 'wpac_bank_account_rules', $rules );
		return is_array( $filtered ) ? $filtered : $rules;
	}

	/**
	 * Account number or bank code without spaces, dashes, dots and slashes, upper case.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function bank_clean( $value ) {
		return strtoupper( (string) preg_replace( '/[\s\-.\/]+/u', '', (string) $value ) );
	}

	/**
	 * Non-SEPA account from form input (account_number, bank_code, bank_name, bank_country),
	 * normalized and checked. An empty account number keeps the stored one (like the IBAN); bank
	 * code, name and country are taken as entered. Without any of these fields the stored account
	 * stays (null when there is none).
	 *
	 * @param object|null $existing Stored profile.
	 * @param array       $in       Input as passed to save().
	 * @return array|null|\WP_Error
	 */
	public static function bank_input( $existing, array $in ) {
		$stored = self::bank_details( $existing );
		$raw    = array();
		foreach ( self::BANK_FIELDS as $f ) {
			$raw[ $f ] = isset( $in[ $f ] ) ? trim( (string) $in[ $f ] ) : '';
		}
		if ( '' === implode( '', $raw ) ) {
			return $stored;
		}
		$bank    = array(
			'account_number' => '' !== $raw['account_number'] ? self::bank_clean( $raw['account_number'] ) : ( $stored ? $stored['account_number'] : '' ),
			'bank_code'      => self::bank_clean( $raw['bank_code'] ),
			'bank_name'      => sanitize_text_field( $raw['bank_name'] ),
			'bank_country'   => strtoupper( substr( (string) preg_replace( '/[^A-Za-z]/', '', $raw['bank_country'] ), 0, 2 ) ),
		);
		$problem = self::bank_problem( $bank );
		return null === $problem ? $bank : $problem;
	}

	/**
	 * First problem of a non-SEPA account, or null.
	 *
	 * @param array $bank Normalized account (bank_input()).
	 * @return \WP_Error|null
	 */
	public static function bank_problem( array $bank ) {
		$country = (string) $bank['bank_country'];
		if ( ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return new \WP_Error( 'wpac_bank_country', __( 'Please choose the country of the bank.', 'affiliate-captain' ) );
		}
		if ( '' === $bank['account_number'] ) {
			return new \WP_Error( 'wpac_account_number', __( 'Please enter the account number for payouts by bank transfer.', 'affiliate-captain' ) );
		}
		if ( self::length( $bank['bank_name'] ) > 100 ) {
			return new \WP_Error(
				'wpac_too_long_bank_name',
				/* translators: 1: field, 2: number of characters */
				sprintf( __( '%1$s is too long (at most %2$d characters).', 'affiliate-captain' ), self::field_label( 'bank_name' ), 100 )
			);
		}
		$rules = self::bank_rules();
		$rule  = isset( $rules[ $country ] ) && is_array( $rules[ $country ] ) ? $rules[ $country ] : null;
		$label = self::bank_code_label( $country );
		if ( $rule && isset( $rule['account'] ) && is_array( $rule['account'] ) ) {
			list( $min, $max ) = array_map( 'intval', $rule['account'] );
			if ( ! preg_match( '/^\d{' . $min . ',' . $max . '}$/', $bank['account_number'] ) ) {
				return new \WP_Error(
					'wpac_account_number',
					$min === $max
						/* translators: 1: country code, 2: number of digits */
						? sprintf( __( 'The account number does not look right for a bank in %1$s: it has %2$d digits.', 'affiliate-captain' ), $country, $min )
						/* translators: 1: country code, 2: minimum, 3: maximum number of digits */
						: sprintf( __( 'The account number does not look right for a bank in %1$s: it has %2$d to %3$d digits.', 'affiliate-captain' ), $country, $min, $max )
				);
			}
		} elseif ( ! preg_match( '/^[A-Z0-9]{4,34}$/', $bank['account_number'] ) ) {
			return new \WP_Error( 'wpac_account_number', __( 'The account number does not look right: it has 4 to 34 letters or digits.', 'affiliate-captain' ) );
		}
		$code = (string) $bank['bank_code'];
		if ( '' === $code ) {
			if ( $rule && ! empty( $rule['code_required'] ) ) {
				/* translators: %s: name of the bank code in the country, e.g. Sort code */
				return new \WP_Error( 'wpac_bank_code', sprintf( __( 'Please enter the bank code of the account (%s).', 'affiliate-captain' ), $label ) );
			}
			return null;
		}
		$spec = $rule && array_key_exists( 'code', $rule ) ? $rule['code'] : false;
		if ( 'ifsc' === $spec ) {
			$ok   = (bool) preg_match( '/^[A-Z]{4}0[A-Z0-9]{6}$/', $code );
			$hint = __( '4 letters, a zero and 6 letters or digits', 'affiliate-captain' );
		} elseif ( is_array( $spec ) ) {
			list( $min, $max ) = array_map( 'intval', $spec );
			$ok                = (bool) preg_match( '/^\d{' . $min . ',' . $max . '}$/', $code ) && ( empty( $rule['aba'] ) || self::aba_ok( $code ) );
			/* translators: %d: number of digits */
			$exact = _n( '%d digit', '%d digits', $min, 'affiliate-captain' );
			/* translators: 1: minimum, 2: maximum number of digits */
			$range = __( '%1$d to %2$d digits', 'affiliate-captain' );
			$hint  = $min === $max ? sprintf( $exact, $min ) : sprintf( $range, $min, $max );
		} else {
			$ok   = (bool) preg_match( '/^[A-Z0-9]{1,20}$/', $code );
			$hint = __( 'up to 20 letters or digits', 'affiliate-captain' );
		}
		if ( ! $ok ) {
			/* translators: 1: name of the bank code in the country, e.g. Sort code, 2: expected format, e.g. 6 digits */
			return new \WP_Error( 'wpac_bank_code', sprintf( __( 'The bank code (%1$s) does not look right: expected %2$s. Please check it.', 'affiliate-captain' ), $label, $hint ) );
		}
		return null;
	}

	/**
	 * Checksum of a US routing number (ABA: 3-7-1 weights, sum divisible by 10).
	 *
	 * @param string $code Nine digits.
	 * @return bool
	 */
	private static function aba_ok( $code ) {
		if ( ! preg_match( '/^\d{9}$/', (string) $code ) ) {
			return false;
		}
		$w   = array( 3, 7, 1, 3, 7, 1, 3, 7, 1 );
		$sum = 0;
		for ( $i = 0; $i < 9; $i++ ) {
			$sum += (int) $code[ $i ] * $w[ $i ];
		}
		return 0 === $sum % 10;
	}

	/**
	 * Whether a BIC/SWIFT code has a valid format (8 or 11 characters).
	 *
	 * @param string $bic Upper-case BIC.
	 * @return bool
	 */
	public static function bic_ok( $bic ) {
		return (bool) preg_match( '/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', (string) $bic );
	}

	/**
	 * Decrypted payment details of the manual method (null for SEPA or when not decryptable).
	 *
	 * @param object|null $profile Profile.
	 * @return string|null
	 */
	public static function payment_details( $profile ) {
		if ( self::METHOD_MANUAL !== self::method( $profile ) ) {
			return null;
		}
		$plain = Crypto::decrypt( (string) $profile->iban_encrypted );
		if ( null === $plain || 0 !== strpos( $plain, self::MANUAL_PREFIX ) ) {
			return null;
		}
		return (string) substr( $plain, strlen( self::MANUAL_PREFIX ) );
	}

	/**
	 * Profile row (IBAN stays encrypted).
	 *
	 * @param int $affiliate_id Affiliate.
	 * @return object|null
	 */
	public static function get( $affiliate_id ) {
		global $wpdb;
		if ( null !== self::$preloaded && array_key_exists( (int) $affiliate_id, self::$preloaded ) ) {
			return self::$preloaded[ (int) $affiliate_id ];
		}
		$t = Db::table( 'payout_profiles' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE affiliate_id = %d", $affiliate_id ) );
	}

	/**
	 * Profiles loaded for one read-only pass (preload()): affiliate ID => row or null.
	 *
	 * @var array|null
	 */
	private static $preloaded = null;

	/**
	 * Load the profiles of several partners for one read-only pass (AU-12, e.g. the payout run
	 * preview): get() answers them from memory until release(). Never around code that saves
	 * profiles.
	 *
	 * @param int[] $affiliate_ids Partners.
	 * @return array|null Previous state, for release().
	 */
	public static function preload( array $affiliate_ids ) {
		$previous = self::$preloaded;
		$rows     = self::get_many( $affiliate_ids );
		$loaded   = null === $previous ? array() : $previous;
		foreach ( array_map( 'intval', $affiliate_ids ) as $id ) {
			$loaded[ $id ] = isset( $rows[ $id ] ) ? $rows[ $id ] : null;
		}
		self::$preloaded = $loaded;
		return $previous;
	}

	/**
	 * End a pass started with preload().
	 *
	 * @param array|null $previous Return value of preload().
	 */
	public static function release( $previous ) {
		self::$preloaded = is_array( $previous ) ? $previous : null;
	}

	/**
	 * Profile rows of several partners in one query (AU-12: payout runs instead of one get() per
	 * partner).
	 *
	 * @param int[] $affiliate_ids Partners.
	 * @return array affiliate ID => profile row (partners without a profile are missing)
	 */
	public static function get_many( array $affiliate_ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $affiliate_ids ) ) ) );
		$out = array();
		$t   = Db::table( 'payout_profiles' );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE affiliate_id IN ({$in})", $chunk ) ) as $row ) {
				$out[ (int) $row->affiliate_id ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Decrypted IBAN (for SEPA export only).
	 *
	 * @param object $profile Profile.
	 * @return string|null
	 */
	public static function iban( $profile ) {
		if ( ! $profile || self::METHOD_SEPA !== self::method( $profile ) ) {
			return null;
		}
		return Crypto::decrypt( (string) $profile->iban_encrypted );
	}

	/**
	 * Whether a profile is complete for payouts.
	 *
	 * @param object|null $profile Profile.
	 * @return bool
	 */
	public static function is_complete( $profile ) {
		return true === self::missing( $profile );
	}

	/**
	 * First missing mandatory field of a profile (credit notes need name and address of
	 * both parties; businesses and small businesses a VAT ID or tax number), or true.
	 *
	 * @param object|null $profile Profile.
	 * @return true|string Field key.
	 */
	public static function missing( $profile ) {
		if ( ! $profile ) {
			return 'tax_status';
		}
		$manual = self::METHOD_MANUAL === self::method( $profile );
		// The account holder belongs to the bank transfer; other methods carry it in their details.
		foreach ( $manual ? array( 'tax_status', 'legal_name', 'address', 'country' ) : array( 'tax_status', 'legal_name', 'address', 'country', 'account_holder' ) as $f ) {
			if ( '' === trim( (string) $profile->$f ) ) {
				return $f;
			}
		}
		// Stored, but no longer readable (WordPress salts changed without WPAC_ENCRYPTION_KEY): a
		// payout would only fail at the export, so the details count as missing.
		if ( '' === (string) $profile->iban_encrypted || null === \WPAffiliateCaptain\Core\Crypto::decrypt( (string) $profile->iban_encrypted ) ) {
			return 'iban';
		}
		if ( 'business' === $profile->tax_status && '' === (string) $profile->vat_id && ( self::needs_vat_id( (string) $profile->country ) || '' === trim( (string) ( isset( $profile->tax_number ) ? $profile->tax_number : '' ) ) ) ) {
			// A domestic business may be identified by its tax number (§14 Abs. 4 Nr. 2 UStG);
			// reverse charge needs the VAT ID of the partner.
			return 'vat_id';
		}
		if ( 'small_business' === $profile->tax_status && '' === (string) $profile->vat_id && '' === trim( (string) ( isset( $profile->tax_number ) ? $profile->tax_number : '' ) ) ) {
			return 'tax_number';
		}
		return true;
	}

	/**
	 * Whether a business in this country needs a VAT ID (reverse charge: partner abroad).
	 *
	 * @param string $country Partner country.
	 * @return bool
	 */
	public static function needs_vat_id( $country ) {
		$operator = strtoupper( (string) \WPAffiliateCaptain\Core\Settings::get( 'operator_country' ) );
		$country  = strtoupper( (string) $country );
		return '' !== $country && '' !== $operator && $country !== $operator;
	}

	/**
	 * Save (validate) profile input.
	 *
	 * Changes of the tax data (tax status, country, VAT ID) are logged with the old values and
	 * reported to the admin. When the partner makes them ($context "partner") and they would
	 * change the VAT on credit notes, they wait for an admin's approval (approve_tax_change());
	 * until then the previous data apply.
	 *
	 * @param int    $affiliate_id Affiliate.
	 * @param array  $in           Raw (unslashed) input. Empty IBAN keeps the stored one.
	 * @param string $context      admin|partner.
	 * @return true|\WP_Error
	 */
	public static function save( $affiliate_id, array $in, $context = 'admin' ) {
		global $wpdb;
		$labels = self::tax_status_labels();
		$tax    = isset( $in['tax_status'] ) && isset( $labels[ $in['tax_status'] ] ) ? $in['tax_status'] : '';
		$data   = array(
			'affiliate_id'   => (int) $affiliate_id,
			'tax_status'     => $tax,
			'legal_name'     => sanitize_text_field( isset( $in['legal_name'] ) ? $in['legal_name'] : '' ),
			'address'        => sanitize_textarea_field( isset( $in['address'] ) ? $in['address'] : '' ),
			'country'        => strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', isset( $in['country'] ) ? (string) $in['country'] : '' ), 0, 2 ) ),
			'vat_id'         => strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', isset( $in['vat_id'] ) ? (string) $in['vat_id'] : '' ) ),
			'tax_number'     => substr( preg_replace( '/[^A-Za-z0-9\/ .\-]/', '', isset( $in['tax_number'] ) ? (string) $in['tax_number'] : '' ), 0, 40 ),
			'account_holder' => sanitize_text_field( isset( $in['account_holder'] ) ? $in['account_holder'] : '' ),
			'bic'            => strtoupper( substr( preg_replace( '/[^A-Za-z0-9]/', '', isset( $in['bic'] ) ? (string) $in['bic'] : '' ), 0, 11 ) ),
			'updated_at'     => Db::now(),
		);
		// The columns are limited: a longer value would not be stored (and the old one kept unnoticed).
		foreach ( array(
			'legal_name'     => 190,
			'account_holder' => 190,
			'vat_id'         => 40,
		) as $field => $max ) {
			if ( self::length( $data[ $field ] ) > $max ) {
				return new \WP_Error(
					'wpac_too_long_' . $field,
					/* translators: 1: field, 2: number of characters */
					sprintf( __( '%1$s is too long (at most %2$d characters).', 'affiliate-captain' ), self::field_label( $field ), $max )
				);
			}
		}
		if ( 'business' === $tax && '' === $data['vat_id'] && self::needs_vat_id( $data['country'] ) ) {
			return new \WP_Error( 'wpac_vat', __( 'Please enter your VAT ID (required for reverse charge across borders).', 'affiliate-captain' ) );
		}
		if ( 'business' === $tax && '' === $data['vat_id'] && '' === trim( $data['tax_number'] ) ) {
			return new \WP_Error( 'wpac_vat', __( 'Please enter your VAT ID or tax number (required on credit notes).', 'affiliate-captain' ) );
		}
		if ( '' !== $data['vat_id'] ) {
			$problem = Vat::vat_id_problem( $data['vat_id'], $data['country'] );
			if ( 'prefix' === $problem ) {
				return new \WP_Error( 'wpac_vat_format', __( 'The VAT ID does not start with the code of your country. Please check the VAT ID and the country.', 'affiliate-captain' ) );
			}
			if ( '' !== $problem ) {
				return new \WP_Error( 'wpac_vat_format', __( 'The VAT ID does not have a valid format. Please check it.', 'affiliate-captain' ) );
			}
		}
		if ( 'small_business' === $tax && '' === $data['vat_id'] && '' === trim( $data['tax_number'] ) ) {
			return new \WP_Error( 'wpac_tax_number', __( 'Please enter your tax number or VAT ID (required on credit notes).', 'affiliate-captain' ) );
		}
		$existing = self::get( $affiliate_id );
		$methods  = self::method_labels();
		// Without a choice in the input the stored method stays (older forms, integrations).
		$method      = isset( $in['payout_method'] ) && isset( $methods[ $in['payout_method'] ] ) ? (string) $in['payout_method'] : self::method( $existing );
		$old_method  = self::method( $existing );
		$details_new = false;
		$bank_new    = false;
		$bank        = null;
		$iban        = Iban::normalize( isset( $in['iban'] ) ? (string) $in['iban'] : '' );
		$current     = self::current_method( $existing );
		if ( self::METHOD_MANUAL === $method && self::METHOD_MANUAL !== $old_method && ! self::manual_enabled() ) {
			return new \WP_Error( 'wpac_method_disabled', __( 'Payouts by another payment method are not offered. Please enter your IBAN for a bank transfer.', 'affiliate-captain' ) );
		}
		// A switched-off method can only be kept, not newly chosen (SET-AC-30). SEPA counts as chosen
		// only with an IBAN: saving the tax data alone stays possible.
		if ( $method !== $current && ! self::method_enabled( $method ) && ( self::METHOD_SEPA !== $method || '' !== $iban ) ) {
			return new \WP_Error(
				'wpac_method_off',
				self::METHOD_SEPA === $method
					? __( 'Payouts by SEPA transfer are not offered. Please choose another payout method.', 'affiliate-captain' )
					: __( 'Payouts by bank transfer outside SEPA are not offered. Please choose another payout method.', 'affiliate-captain' )
			);
		}
		if ( self::METHOD_BANK === $method ) {
			// Bank transfer outside SEPA: account number, bank code, bank name and bank country are
			// stored encrypted like the IBAN (one JSON value); holder and BIC/SWIFT in their columns.
			$iban = '';
			$bank = self::bank_input( $existing, $in );
			if ( is_wp_error( $bank ) ) {
				return $bank;
			}
			if ( 'partner' === $context && '' === $data['account_holder'] ) {
				return new \WP_Error( 'wpac_account_holder', __( 'Please enter the account holder for payouts by bank transfer.', 'affiliate-captain' ) );
			}
			if ( null === $bank ) {
				return new \WP_Error( 'wpac_account_number', __( 'Please enter the account number for payouts by bank transfer.', 'affiliate-captain' ) );
			}
			if ( '' !== $data['bic'] && ! self::bic_ok( $data['bic'] ) ) {
				return new \WP_Error( 'wpac_bic', __( 'The BIC/SWIFT code is not valid (8 or 11 letters and digits).', 'affiliate-captain' ) );
			}
			if ( self::bank_details( $existing ) !== $bank ) {
				$bank_new               = true;
				$data['iban_encrypted'] = Crypto::encrypt( self::BANK_PREFIX . wp_json_encode( $bank ) );
				$data['iban_country']   = '';
				$data['iban_last4']     = substr( $bank['account_number'], -4 );
			}
		} elseif ( self::METHOD_MANUAL === $method ) {
			// Free-text payment details (e.g. "PayPal: name@example.com"), stored encrypted like the IBAN.
			$details = trim( Db::cut( sanitize_textarea_field( isset( $in['payment_details'] ) ? (string) $in['payment_details'] : '' ), 500 ) );
			$iban    = '';
			if ( '' === $details && self::METHOD_MANUAL !== $old_method ) {
				return new \WP_Error( 'wpac_payment_details', __( 'Please enter your payment details (e.g. your PayPal address).', 'affiliate-captain' ) );
			}
			if ( '' !== $details ) {
				$details_new            = self::payment_details( $existing ) !== $details;
				$data['iban_encrypted'] = Crypto::encrypt( self::MANUAL_PREFIX . $details );
				$data['iban_country']   = '';
				$data['iban_last4']     = '';
			}
			$data['bic'] = '';
		} else {
			// The portal form marks the fields of the chosen method as required only with JavaScript
			// (both sections are sent without it, R13-M5): the partner's bank transfer needs an
			// account holder and an IBAN (unless one is stored).
			if ( 'partner' === $context && '' === $data['account_holder'] ) {
				return new \WP_Error( 'wpac_account_holder', __( 'Please enter the account holder for payouts by bank transfer.', 'affiliate-captain' ) );
			}
			if ( '' === $iban && ( self::METHOD_SEPA !== $old_method || ( 'partner' === $context && ( ! $existing || '' === (string) $existing->iban_encrypted ) ) ) ) {
				return new \WP_Error( 'wpac_iban_required', __( 'Please enter your IBAN for payouts by bank transfer.', 'affiliate-captain' ) );
			}
			if ( '' !== $iban ) {
				if ( ! Iban::is_valid( $iban ) ) {
					return new \WP_Error( 'wpac_iban', __( 'The IBAN is not valid.', 'affiliate-captain' ) );
				}
				$data['iban_encrypted'] = Crypto::encrypt( $iban );
				$data['iban_country']   = substr( $iban, 0, 2 );
				$data['iban_last4']     = substr( $iban, -4 );
			}
		}
		if ( ! isset( $data['iban_encrypted'] ) && $existing && Crypto::needs_reencrypt( (string) $existing->iban_encrypted ) ) {
			// Stored with the key derived from the salts before WPAC_ENCRYPTION_KEY was set: re-encrypt
			// (IBAN or manual payment details alike).
			$data['iban_encrypted'] = Crypto::encrypt( (string) Crypto::decrypt( (string) $existing->iban_encrypted ) );
		}
		// A new payout destination entered in the partner area shortly after the account access
		// changed (e-mail address, linked user) waits for approval: whoever took over the access
		// must not redirect the next payout (R14-S1). The stored destination stays meanwhile.
		$held = false;
		if ( $existing && self::changes_destination( $existing, $in ) ) {
			if ( 'partner' === $context && \WPAffiliateCaptain\Affiliates\AffiliateRepository::access_changed_recently( (int) $affiliate_id ) ) {
				$new_destination = array();
				foreach ( self::DESTINATION_FIELDS as $f ) {
					$new_destination[ $f ] = isset( $data[ $f ] ) ? (string) $data[ $f ] : (string) $existing->$f;
					$data[ $f ]            = (string) $existing->$f;
				}
				update_option(
					self::BANK_PENDING . (int) $affiliate_id,
					array(
						'data'         => $new_destination,
						'method'       => $method,
						'requested_at' => Db::now(),
					),
					false
				);
				$held = true;
			} else {
				delete_option( self::BANK_PENDING . (int) $affiliate_id ); // Replaced by the details saved now.
			}
		}
		// Tax data: compare with the stored data (old values go to the audit log and the history).
		$tax_old = TaxHistory::fields( $existing );
		$tax_new = TaxHistory::fields( $data );
		$pending = false;
		if ( $tax_old !== $tax_new ) {
			if ( 'partner' === $context && TaxHistory::needs_approval( $tax_old, $tax_new ) ) {
				// Takes effect only after an admin approved it; the stored tax data stay meanwhile.
				TaxHistory::set_pending( (int) $affiliate_id, $tax_new, $tax_old );
				foreach ( TaxHistory::FIELDS as $f ) {
					$data[ $f ] = $tax_old[ $f ];
				}
				$pending = true;
			} else {
				TaxHistory::record_profile( (int) $affiliate_id, $tax_old );
				TaxHistory::clear_pending( (int) $affiliate_id );
			}
		} elseif ( 'partner' === $context ) {
			TaxHistory::clear_pending( (int) $affiliate_id ); // Back to the stored data: nothing waits any more.
		}
		if ( $existing ) {
			$stored = $wpdb->update( Db::table( 'payout_profiles' ), $data, array( 'affiliate_id' => (int) $affiliate_id ) );
		} else {
			$stored = $wpdb->insert( Db::table( 'payout_profiles' ), $data + array( 'iban_encrypted' => '' ) );
		}
		if ( false === $stored || ( ! $existing && ! $stored ) ) {
			// Nothing was saved: no success message and no "bank details changed" mail.
			Audit::log( 'payout_profile.save_failed', 'affiliate', (int) $affiliate_id, array( 'error' => Db::cut( (string) $wpdb->last_error, 190 ) ) );
			return new \WP_Error( 'wpac_profile_db', __( 'Your payout details could not be saved. Please try again; your previous details are unchanged.', 'affiliate-captain' ) );
		}
		if ( isset( $data['iban_encrypted'] ) ) {
			// New bank details: the cached migration check (unreadable/old-key details) is due again
			// on the next view of the integrations page.
			$migration = get_option( \WPAffiliateCaptain\Core\Monitor::MIGRATION_STATUS );
			if ( is_array( $migration ) && ( ! empty( $migration['broken'] ) || ! empty( $migration['legacy'] ) ) ) {
				$migration['checked_at'] = 0;
				update_option( \WPAffiliateCaptain\Core\Monitor::MIGRATION_STATUS, $migration, false );
			}
		}
		if ( $tax_old !== $tax_new ) {
			Audit::log(
				$pending ? 'payout_profile.tax_change_requested' : 'payout_profile.tax_changed',
				'affiliate',
				(int) $affiliate_id,
				array(
					'old' => $tax_old,
					'new' => $tax_new,
				)
			);
			\WPAffiliateCaptain\Affiliates\Notifications::tax_data_changed( (int) $affiliate_id, $tax_old, $tax_new, $pending );
		}
		if ( '' !== $data['vat_id'] && ( ! $existing || (string) $existing->vat_id !== $data['vat_id'] ) ) {
			Vies::schedule( (int) $affiliate_id ); // Check the new VAT ID against VIES in the background.
		}
		if ( ! $held && ( '' !== $iban || self::METHOD_SEPA !== $method ) ) {
			// Accounts outside SEPA count for the fraud rule "shared_iban" too (P4-09).
			$others = '' !== $iban ? self::partners_with_iban( (int) $affiliate_id, $iban ) : ( self::METHOD_BANK === $method && is_array( $bank ) ? self::partners_with_account( (int) $affiliate_id, $bank ) : array() );
			self::note_shared_iban( (int) $affiliate_id, $others );
		}
		if ( $pending && '' !== $tax_new['vat_id'] ) {
			Vies::schedule( (int) $affiliate_id ); // Checks the requested VAT ID: the result helps the admin decide.
		}
		$had_details = $existing && '' !== (string) $existing->iban_encrypted;
		$holder_new  = self::METHOD_BANK === $method && self::bank_holder_changed( $existing, $in ); // SWIFT/BIC or holder outside SEPA (P4-08).
		$changed     = ! $held && $had_details && ( ( '' !== $iban && Crypto::decrypt( (string) $existing->iban_encrypted ) !== $iban ) || $details_new || $bank_new || $holder_new || $method !== $old_method );
		if ( $held ) {
			Audit::log( 'payout_profile.bank_change_requested', 'affiliate', (int) $affiliate_id, array( 'payout_method' => $method ) );
			self::notify_bank_change_held( (int) $affiliate_id );
		}
		if ( $changed ) {
			// Security notice to the partner: where the money goes was changed.
			\WPAffiliateCaptain\Affiliates\Notifications::bank_details_changed( (int) $affiliate_id );
		}
		Audit::log(
			'payout_profile.updated',
			'affiliate',
			(int) $affiliate_id,
			array(
				'tax_status'      => $tax,
				'payout_method'   => $method,
				'iban_changed'    => ! $held && '' !== $iban,
				'details_changed' => ! $held && $details_new,
				'account_changed' => ! $held && ( $bank_new || $holder_new ),
				'bank_held'       => $held,
			)
		);
		return true;
	}

	/** Columns that decide where a payout goes (held together while a change waits, R14-S1). */
	const DESTINATION_FIELDS = array( 'iban_encrypted', 'iban_country', 'iban_last4', 'bic', 'account_holder' );

	/** Option prefix (+ partner ID): payout destination waiting for approval. */
	const BANK_PENDING = 'wpac_bank_pending_';

	/**
	 * Payout destination waiting for approval, or null: data (encrypted like the profile), method,
	 * requested_at.
	 *
	 * @param int $affiliate_id Partner.
	 * @return array|null
	 */
	public static function pending_bank_change( $affiliate_id ) {
		$p = get_option( self::BANK_PENDING . (int) $affiliate_id );
		return is_array( $p ) && isset( $p['data'] ) && is_array( $p['data'] ) ? $p : null;
	}

	/**
	 * The waiting destination for display: "DE•• •••• 3000" or the masked payment details.
	 *
	 * @param array $pending As returned by pending_bank_change().
	 * @return string
	 */
	public static function pending_bank_label( array $pending ) {
		$profile = (object) $pending['data'];
		if ( self::METHOD_BANK === self::method( $profile ) ) {
			$bank = self::bank_details( $profile );
			return self::bank_mask( (string) $profile->iban_last4, $bank ? $bank['bank_country'] : '' );
		}
		if ( self::METHOD_MANUAL === self::method( $profile ) ) {
			$details = self::payment_details( $profile );
			return null === $details ? '—' : self::mask_details( $details );
		}
		return Iban::mask( (string) $profile->iban_last4, (string) $profile->iban_country );
	}

	/**
	 * Approve the waiting payout destination: it applies from now on.
	 *
	 * @param int $affiliate_id Partner.
	 * @return true|\WP_Error
	 */
	public static function approve_bank_change( $affiliate_id ) {
		global $wpdb;
		$pending  = self::pending_bank_change( (int) $affiliate_id );
		$existing = self::get( (int) $affiliate_id );
		if ( ! $pending || ! $existing ) {
			return new \WP_Error( 'wpac_none', __( 'There is no pending change of the bank details.', 'affiliate-captain' ) );
		}
		$data = array_intersect_key( $pending['data'], array_flip( self::DESTINATION_FIELDS ) );
		$ok   = $wpdb->update( Db::table( 'payout_profiles' ), $data + array( 'updated_at' => Db::now() ), array( 'affiliate_id' => (int) $affiliate_id ) );
		if ( false === $ok ) {
			return new \WP_Error( 'wpac_db', __( 'The payout details could not be saved. Please try again.', 'affiliate-captain' ) );
		}
		delete_option( self::BANK_PENDING . (int) $affiliate_id );
		Audit::log( 'payout_profile.bank_change_approved', 'affiliate', (int) $affiliate_id, array( 'payout_method' => (string) $pending['method'] ) );
		$profile = self::get( (int) $affiliate_id );
		$iban    = self::METHOD_SEPA === self::method( $profile ) ? (string) self::iban( $profile ) : '';
		$bank    = self::bank_details( $profile );
		self::note_shared_iban( (int) $affiliate_id, '' !== $iban ? self::partners_with_iban( (int) $affiliate_id, $iban ) : ( $bank ? self::partners_with_account( (int) $affiliate_id, $bank ) : array() ) );
		\WPAffiliateCaptain\Affiliates\Notifications::bank_details_changed( (int) $affiliate_id );
		return true;
	}

	/**
	 * Reject the waiting payout destination (the stored details stay).
	 *
	 * @param int $affiliate_id Partner.
	 * @return true|\WP_Error
	 */
	public static function reject_bank_change( $affiliate_id ) {
		if ( ! self::pending_bank_change( (int) $affiliate_id ) ) {
			return new \WP_Error( 'wpac_none', __( 'There is no pending change of the bank details.', 'affiliate-captain' ) );
		}
		delete_option( self::BANK_PENDING . (int) $affiliate_id );
		Audit::log( 'payout_profile.bank_change_rejected', 'affiliate', (int) $affiliate_id );
		$aff = \WPAffiliateCaptain\Affiliates\AffiliateRepository::find( (int) $affiliate_id );
		if ( $aff ) {
			$switched = \WPAffiliateCaptain\Core\Locale::switch_for_affiliate( $aff );
			try {
				\WPAffiliateCaptain\Affiliates\Notifications::send(
					'bank_change_rejected',
					\WPAffiliateCaptain\Affiliates\AffiliateRepository::alert_recipients( $aff ),
					/* translators: %s: site name */
					sprintf( __( '[%s] Your change of the bank details was not accepted', 'affiliate-captain' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
					/* translators: %s: name */
					sprintf( __( "Hello %s,\n\nwe did not accept the recent change of your bank details; payouts still go to the previous account. Please contact us if you want to change them.", 'affiliate-captain' ), $aff->name ),
					array( 'affiliate_id' => (int) $affiliate_id )
				);
			} finally {
				\WPAffiliateCaptain\Core\Locale::restore( $switched );
			}
		}
		return true;
	}

	/**
	 * Tell the partner (current and recent previous address) and the admin that a new payout
	 * destination waits for approval.
	 *
	 * @param int $affiliate_id Partner.
	 */
	private static function notify_bank_change_held( $affiliate_id ) {
		$aff = \WPAffiliateCaptain\Affiliates\AffiliateRepository::find( (int) $affiliate_id );
		if ( ! $aff ) {
			return;
		}
		$site     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$switched = \WPAffiliateCaptain\Core\Locale::switch_for_affiliate( $aff );
		try {
			\WPAffiliateCaptain\Affiliates\Notifications::send(
				'bank_change_held',
				\WPAffiliateCaptain\Affiliates\AffiliateRepository::alert_recipients( $aff ),
				/* translators: %s: site name */
				sprintf( __( '[%s] Your new bank details wait for our approval', 'affiliate-captain' ), $site ),
				/* translators: %s: name */
				sprintf( __( "Hello %s,\n\nnew bank details for your commission payouts were entered in the partner area. Because the access to your partner account changed recently, we check them first; until then payouts go to the previous account. If you did not make this change, please contact us immediately.", 'affiliate-captain' ), $aff->name ),
				array( 'affiliate_id' => (int) $affiliate_id )
			);
		} finally {
			\WPAffiliateCaptain\Core\Locale::restore( $switched );
		}
		$switched = \WPAffiliateCaptain\Affiliates\Notifications::switch_for_admin();
		try {
			\WPAffiliateCaptain\Affiliates\Notifications::send(
				'bank_change_held_admin',
				\WPAffiliateCaptain\Affiliates\Notifications::admin_email(),
				/* translators: %s: site name */
				sprintf( __( '[%s] New bank details wait for approval', 'affiliate-captain' ), $site ),
				/* translators: 1: partner, 2: URL */
				sprintf( __( "%1\$s entered new bank details shortly after the e-mail address or the linked user account of the partner changed. They apply only after someone with the payout permission approved them; please make sure the change comes from the partner.\n\n%2\$s", 'affiliate-captain' ), $aff->name, admin_url( 'admin.php?page=wpac-affiliates&action=edit&id=' . (int) $affiliate_id ) ),
				array(
					'admin'        => true,
					'affiliate_id' => (int) $affiliate_id,
				)
			);
		} finally {
			\WPAffiliateCaptain\Core\Locale::restore( $switched );
		}
	}

	/** Option: partner ID => IDs of other partners with the same IBAN. */
	const SHARED_IBAN_OPTION = 'wpac_shared_iban';

	/**
	 * Other partners whose payout profile has the same IBAN (only rows with the same country and
	 * last four digits are decrypted).
	 *
	 * @param int    $affiliate_id Partner.
	 * @param string $iban         Normalized IBAN.
	 * @return int[]
	 */
	public static function partners_with_iban( $affiliate_id, $iban ) {
		global $wpdb;
		$iban = Iban::normalize( $iban );
		if ( '' === $iban ) {
			return array();
		}
		$t = Db::table( 'payout_profiles' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT affiliate_id, iban_encrypted FROM {$t} WHERE iban_country = %s AND iban_last4 = %s AND affiliate_id <> %d LIMIT 200", substr( $iban, 0, 2 ), substr( $iban, -4 ), $affiliate_id ) );
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( Crypto::decrypt( (string) $row->iban_encrypted ) === $iban ) {
				$out[] = (int) $row->affiliate_id;
			}
		}
		return $out;
	}

	/**
	 * Other partners whose payout profile has the same account outside SEPA: same bank country,
	 * account number and bank code (only rows of the bank transfer with the same last four
	 * characters are decrypted; P4-09).
	 *
	 * @param int   $affiliate_id Partner.
	 * @param array $bank         Account (bank_details() / bank_input()).
	 * @return int[]
	 */
	public static function partners_with_account( $affiliate_id, array $bank ) {
		global $wpdb;
		$number = isset( $bank['account_number'] ) ? self::bank_clean( (string) $bank['account_number'] ) : '';
		if ( '' === $number ) {
			return array();
		}
		$country = strtoupper( isset( $bank['bank_country'] ) ? (string) $bank['bank_country'] : '' );
		$code    = self::bank_clean( isset( $bank['bank_code'] ) ? (string) $bank['bank_code'] : '' );
		$t       = Db::table( 'payout_profiles' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT affiliate_id, iban_encrypted, iban_country, iban_last4 FROM {$t} WHERE iban_country = '' AND iban_last4 = %s AND affiliate_id <> %d LIMIT 200", substr( $number, -4 ), $affiliate_id ) );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$other = self::bank_details( $row );
			if ( $other && self::bank_clean( $other['account_number'] ) === $number && strtoupper( $other['bank_country'] ) === $country && self::bank_clean( $other['bank_code'] ) === $code ) {
				$out[] = (int) $row->affiliate_id;
			}
		}
		return $out;
	}

	/**
	 * Remember (and audit) partners that share an IBAN with another partner; such partners'
	 * orders go to review (fraud rule "shared_iban").
	 *
	 * @param int   $affiliate_id Partner.
	 * @param int[] $others       Other partners with the same IBAN.
	 */
	private static function note_shared_iban( $affiliate_id, array $others ) {
		$map = get_option( self::SHARED_IBAN_OPTION, array() );
		$map = is_array( $map ) ? $map : array();
		$old = isset( $map[ $affiliate_id ] ) ? array_map( 'intval', (array) $map[ $affiliate_id ] ) : array();
		// Drop this partner from the lists of partners it no longer shares an IBAN with.
		foreach ( array_diff( $old, $others ) as $o ) {
			if ( isset( $map[ $o ] ) ) {
				$map[ $o ] = array_values( array_diff( array_map( 'intval', (array) $map[ $o ] ), array( $affiliate_id ) ) );
				if ( ! $map[ $o ] ) {
					unset( $map[ $o ] );
				}
			}
		}
		unset( $map[ $affiliate_id ] );
		if ( $others ) {
			$map[ $affiliate_id ] = array_values( $others );
			foreach ( $others as $o ) {
				$map[ $o ] = array_values( array_unique( array_merge( isset( $map[ $o ] ) ? array_map( 'intval', (array) $map[ $o ] ) : array(), array( $affiliate_id ) ) ) );
			}
			if ( array_diff( $others, $old ) ) {
				Audit::log( 'payout_profile.iban_shared', 'affiliate', $affiliate_id, array( 'partners' => array_values( $others ) ) );
			}
		}
		update_option( self::SHARED_IBAN_OPTION, $map, false );
	}

	/**
	 * Other partners with the same IBAN as this partner.
	 *
	 * @param int $affiliate_id Partner.
	 * @return int[]
	 */
	public static function shared_iban( $affiliate_id ) {
		$map = get_option( self::SHARED_IBAN_OPTION, array() );
		return is_array( $map ) && isset( $map[ (int) $affiliate_id ] ) ? array_map( 'intval', (array) $map[ (int) $affiliate_id ] ) : array();
	}

	/**
	 * Approve a pending change of the tax data: it applies from now on (earlier commissions
	 * keep the previous treatment).
	 *
	 * @param int $affiliate_id Partner.
	 * @return true|\WP_Error
	 */
	public static function approve_tax_change( $affiliate_id ) {
		global $wpdb;
		$pending  = TaxHistory::pending( (int) $affiliate_id );
		$existing = self::get( (int) $affiliate_id );
		if ( ! $pending || ! $existing ) {
			return new \WP_Error( 'wpac_none', __( 'There is no pending change of the tax data.', 'affiliate-captain' ) );
		}
		$old = TaxHistory::fields( $existing );
		$new = array_merge( $old, array_intersect_key( (array) $pending['new'], $old ) );
		TaxHistory::record_profile( (int) $affiliate_id, $old );
		$ok = $wpdb->update( Db::table( 'payout_profiles' ), $new + array( 'updated_at' => Db::now() ), array( 'affiliate_id' => (int) $affiliate_id ) );
		if ( false === $ok ) {
			return new \WP_Error( 'wpac_db', __( 'The payout details could not be saved. Please try again.', 'affiliate-captain' ) );
		}
		TaxHistory::clear_pending( (int) $affiliate_id );
		Audit::log(
			'payout_profile.tax_change_approved',
			'affiliate',
			(int) $affiliate_id,
			array(
				'old' => $old,
				'new' => $new,
			)
		);
		if ( '' !== $new['vat_id'] && $new['vat_id'] !== $old['vat_id'] ) {
			Vies::schedule( (int) $affiliate_id );
		}
		return true;
	}

	/**
	 * Reject a pending change of the tax data (the stored data stay).
	 *
	 * @param int $affiliate_id Partner.
	 * @return true|\WP_Error
	 */
	public static function reject_tax_change( $affiliate_id ) {
		$pending = TaxHistory::pending( (int) $affiliate_id );
		if ( ! $pending ) {
			return new \WP_Error( 'wpac_none', __( 'There is no pending change of the tax data.', 'affiliate-captain' ) );
		}
		TaxHistory::clear_pending( (int) $affiliate_id );
		Audit::log( 'payout_profile.tax_change_rejected', 'affiliate', (int) $affiliate_id, array( 'new' => $pending['new'] ) );
		return true;
	}

	/**
	 * Snapshot stored with a payout (no IBAN, only masked).
	 *
	 * @param object|null $profile Profile.
	 * @return array
	 */
	public static function snapshot( $profile ) {
		if ( ! $profile ) {
			return array();
		}
		return array(
			'tax_status'     => $profile->tax_status,
			'legal_name'     => $profile->legal_name,
			'address'        => $profile->address,
			'country'        => $profile->country,
			'vat_id'         => $profile->vat_id,
			'tax_number'     => isset( $profile->tax_number ) ? $profile->tax_number : '',
			'account_holder' => $profile->account_holder,
			'iban_masked'    => self::METHOD_SEPA === self::method( $profile ) ? Iban::mask( $profile->iban_last4, $profile->iban_country ) : '',
			'bic'            => $profile->bic,
			// Never the payment details themselves (they stay encrypted in the profile).
			'payout_method'  => self::method( $profile ),
		) + self::bank_snapshot( $profile );
	}

	/**
	 * Snapshot part of a non-SEPA account (masked account, bank country and name; never the full
	 * account number or bank code), empty for other methods.
	 *
	 * @param object $profile Profile.
	 * @return array
	 */
	private static function bank_snapshot( $profile ) {
		if ( self::METHOD_BANK !== self::method( $profile ) ) {
			return array();
		}
		$bank = self::bank_details( $profile );
		return array(
			'account_masked' => self::bank_mask( (string) $profile->iban_last4, $bank ? $bank['bank_country'] : '' ),
			'bank_country'   => $bank ? $bank['bank_country'] : '',
			'bank_name'      => $bank ? $bank['bank_name'] : '',
		);
	}

	/**
	 * Delete bank details (privacy eraser) together with the history of the tax data.
	 *
	 * @param int $affiliate_id Affiliate.
	 */
	public static function delete( $affiliate_id ) {
		global $wpdb;
		$wpdb->delete( Db::table( 'payout_profiles' ), array( 'affiliate_id' => (int) $affiliate_id ) );
		delete_option( self::BANK_PENDING . (int) $affiliate_id ); // Bank details waiting for approval go too.
		self::note_shared_iban( (int) $affiliate_id, array() );
		// The history only decides the VAT of new payouts of earlier services (PayoutService); without
		// payout details no payout is possible any more, and correction credit notes use the
		// payout's own items and snapshot, not the history (R13-N2): it goes with the profile.
		TaxHistory::delete( (int) $affiliate_id );
		Withholding::delete( (int) $affiliate_id ); // SET-AC-20: no payouts without payout details.
	}
}
