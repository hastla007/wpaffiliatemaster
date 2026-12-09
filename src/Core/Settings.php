<?php
/**
 * Plugin settings.
 *
 * @package WPAffiliateCaptain
 */

namespace WPAffiliateCaptain\Core;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'wpac_settings';

	/**
	 * Fraud thresholds a new installation starts with (the defaults keep the rules off so existing
	 * shops are not changed by an update). Order value: 2,000 in the program currency.
	 *
	 * @param string $currency Program currency.
	 * @return array
	 */
	public static function recommended_fraud( $currency = 'EUR' ) {
		return array(
			'fraud_max_orders_day'    => 50,
			'fraud_max_order_minor'   => Money::to_minor( '2000', (string) $currency ),
			'fraud_min_click_seconds' => 5,
			'fraud_max_refund_rate'   => 30,
		);
	}

	/** @var array|null */
	private static $cache = null;

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		// One source for keys and defaults: the register (SET-AC-01).
		return SettingsSchema::defaults();
	}

	/**
	 * All settings.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			$saved       = is_array( $saved ) ? self::migrate( $saved ) : $saved;
			self::$cache = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
			// Monitoring tokens of older versions were stored in plain text: hash on first read.
			// (wp_salt() is pluggable: not yet defined while plugins load – then on a later request.)
			if ( '' !== (string) self::$cache['monitor_token'] && 0 !== strpos( (string) self::$cache['monitor_token'], self::MONITOR_HASH ) && function_exists( 'wp_salt' ) ) {
				self::$cache['monitor_token'] = self::monitor_token_hash( (string) self::$cache['monitor_token'] );
				if ( is_array( $saved ) ) {
					$saved['monitor_token'] = self::$cache['monitor_token'];
					update_option( self::OPTION, $saved, true );
				}
			}
			if ( ! is_array( $saved ) || ! array_key_exists( 'small_business_limit_previous', $saved ) ) {
				// Settings of a version up to and including 0.21.0 (SET-AC-04 b): the small business check keeps
				// working as before – German operators with euro amounts 25,000 / 100,000 €, others none.
				$legacy = self::legacy_small_business( (string) self::$cache['operator_country'], (string) self::$cache['currency'] );
				if ( is_array( $saved ) && 'DE' === strtoupper( (string) self::$cache['operator_country'] ) && 'EUR' !== strtoupper( (string) self::$cache['currency'] ) ) {
					// Up to 0.21.0 German operators were checked against fixed euro limits whatever the
					// program currency (P1-15): the limits stay euro amounts and keep checking credit
					// notes in euro. Whether these values fit is a legal question (check with your adviser).
					$legacy = array( '25000', '100000' );
					if ( function_exists( 'add_option' ) && '' === (string) get_option( self::SMALL_BUSINESS_CURRENCY, '' ) ) {
						add_option( self::SMALL_BUSINESS_CURRENCY, 'EUR', '', false );
					}
				}
				self::$cache['small_business_limit_previous'] = $legacy[0];
				self::$cache['small_business_limit_current']  = $legacy[1];
			}
		}
		return self::$cache;
	}

	/** Option: value of the former setting payout_period, kept when it was converted (SET-AC-19/31). */
	const LEGACY_PAYOUT_PERIOD = 'wpac_legacy_payout_period';

	/**
	 * Convert stored settings of older versions (once, on the first read after an update).
	 *
	 * payout_period (monthly/quarterly/manual, default monthly) never had an effect: no code ever
	 * read it, and since every save stored the default "monthly" a chosen value cannot be told
	 * apart from the default. It becomes payout_reminder "off", so an update starts no new e-mails;
	 * the former value is kept in its own option (shown as a hint next to the reminder setting).
	 *
	 * @param array $saved Stored settings.
	 * @return array
	 */
	private static function migrate( array $saved ) {
		if ( ! array_key_exists( 'payout_period', $saved ) ) {
			return $saved;
		}
		$period = is_scalar( $saved['payout_period'] ) ? (string) $saved['payout_period'] : '';
		unset( $saved['payout_period'] );
		if ( ! isset( $saved['payout_reminder'] ) ) {
			$saved['payout_reminder'] = 'off';
		}
		if ( in_array( $period, array( 'monthly', 'quarterly', 'manual' ), true ) && false === get_option( self::LEGACY_PAYOUT_PERIOD ) ) {
			add_option( self::LEGACY_PAYOUT_PERIOD, $period, '', false );
		}
		update_option( self::OPTION, $saved, true );
		return $saved;
	}

	/**
	 * Map the former key payout_period of an imported file (SET-AC-31): it never had an effect, so
	 * it means "no reminder" – unless the file names payout_reminder itself.
	 *
	 * @param array $settings Settings of the file (key => value).
	 * @return array
	 */
	public static function map_legacy_import( array $settings ) {
		if ( array_key_exists( 'payout_period', $settings ) ) {
			if ( ! array_key_exists( 'payout_reminder', $settings ) ) {
				$settings['payout_reminder'] = 'off';
			}
			unset( $settings['payout_period'] );
		}
		return $settings;
	}

	/**
	 * Small business limits of installations up to and including 0.21.0, when the check was fixed in the code:
	 * § 19 UStG for German operators in euro, no check otherwise.
	 *
	 * @param string $country  Operator country.
	 * @param string $currency Program currency.
	 * @return string[] [ previous year, current year ] as decimal amounts ('' = no check).
	 */
	public static function legacy_small_business( $country, $currency ) {
		return 'DE' === strtoupper( (string) $country ) && 'EUR' === strtoupper( (string) $currency ) ? array( '25000', '100000' ) : array( '', '' );
	}

	/**
	 * Option: currency of the small business limits when it is not the program currency (P1-15:
	 * euro limits taken over from a version up to 0.21.0 for a German operator with another
	 * program currency). Removed when both limits are cleared.
	 */
	const SMALL_BUSINESS_CURRENCY = 'wpac_small_business_currency';

	/**
	 * Currency of the small business limits: the program currency, unless the limits were taken
	 * over as euro amounts from an older version (P1-15).
	 *
	 * @param string $program Program currency ('' = the stored one).
	 * @return string
	 */
	public static function small_business_currency( $program = '' ) {
		$bound = function_exists( 'get_option' ) ? strtoupper( (string) get_option( self::SMALL_BUSINESS_CURRENCY, '' ) ) : '';
		if ( preg_match( '/^[A-Z]{3}$/', $bound ) ) {
			return $bound;
		}
		return strtoupper( '' !== (string) $program ? (string) $program : (string) self::get( 'currency' ) );
	}

	/** Prefix of a hashed monitoring token (older versions keyed it with the WordPress salt). */
	const MONITOR_HASH = 'h1:';

	/**
	 * Prefix of a token hashed with the plugin's own key. It still starts with MONITOR_HASH, so
	 * older versions (after a downgrade) treat it as hashed and never hash it a second time.
	 */
	const MONITOR_HASH_KEYED = 'h1:k';

	/**
	 * Own, permanent key for the monitoring token: a rotation of the WordPress salts must not
	 * make /health silently unusable.
	 *
	 * @return string
	 */
	private static function monitor_key() {
		$key = get_option( 'wpac_monitor_key' );
		if ( ! is_string( $key ) || strlen( $key ) < 32 ) {
			$key = bin2hex( random_bytes( 32 ) );
			add_option( 'wpac_monitor_key', $key, '', false );
			$stored = get_option( 'wpac_monitor_key' );
			$key    = is_string( $stored ) && strlen( $stored ) >= 32 ? $stored : $key;
		}
		return $key;
	}

	/**
	 * Stored form of a monitoring token: only a keyed hash, never the token itself.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function monitor_token_hash( $token ) {
		return self::MONITOR_HASH_KEYED . hash_hmac( 'sha256', (string) $token, self::monitor_key() . 'wpac_monitor' );
	}

	/**
	 * Whether a token sent by a monitor matches the stored one. A token hashed by an older version
	 * (with the WordPress salt) is converted to the own key on its first successful use.
	 *
	 * @param string $sent Token from the request.
	 * @return bool
	 */
	public static function monitor_token_matches( $sent ) {
		$stored = (string) self::get( 'monitor_token' );
		if ( '' === $stored || '' === (string) $sent ) {
			return false;
		}
		if ( 0 !== strpos( $stored, self::MONITOR_HASH ) ) {
			return hash_equals( $stored, (string) $sent ); // Not hashed yet (see all()).
		}
		if ( 0 === strpos( $stored, self::MONITOR_HASH_KEYED ) ) {
			return hash_equals( $stored, self::monitor_token_hash( (string) $sent ) );
		}
		$salted = self::MONITOR_HASH . hash_hmac( 'sha256', (string) $sent, wp_salt( 'auth' ) . 'wpac_monitor' );
		if ( ! hash_equals( $stored, $salted ) ) {
			return false;
		}
		self::update( array( 'monitor_token' => self::monitor_token_hash( (string) $sent ) ) );
		return true;
	}

	/**
	 * One setting (or runtime state, see RUNTIME).
	 *
	 * With a context (the partner or partner group the value is needed for) the value passes the
	 * filter wpac_setting, so an add-on can return a different value per program (variant A of
	 * docs/MULTI-PROGRAM.md). Without a context, or without a callback on the filter, the stored
	 * value is returned unchanged.
	 *
	 * @param string $key     Key.
	 * @param array  $context Optional: affiliate_id, group_id, program (completed by context()).
	 * @return mixed
	 */
	public static function get( $key, array $context = array() ) {
		if ( isset( self::RUNTIME[ $key ] ) ) {
			return self::state( $key );
		}
		$all   = self::all();
		$value = array_key_exists( $key, $all ) ? $all[ $key ] : null;
		if ( ! $context || ( function_exists( 'has_filter' ) && false === has_filter( 'wpac_setting' ) ) ) {
			return $value;
		}
		/**
		 * A setting for one partner, partner group or program (e.g. default_rate, default_rate_type,
		 * hold_days, cookie_days, min_payout_minor, touch_model, terms_page_id, terms_version).
		 * Only applied where the core knows the partner or group; return $value unchanged for
		 * keys and programs you do not handle. Since contract 1.5.0.
		 *
		 * @param mixed  $value   Stored value (type as in the settings).
		 * @param string $key     Setting key.
		 * @param array  $context { affiliate_id (0 = unknown), group_id (0 = none), program (key, '' = default program) }.
		 */
		return apply_filters( 'wpac_setting', $value, (string) $key, self::context( $context ) );
	}

	/**
	 * A setting for a partner (Settings::get() with the partner as context; 0 = no context).
	 *
	 * @param string $key          Key.
	 * @param int    $affiliate_id Partner.
	 * @return mixed
	 */
	public static function for_affiliate( $key, $affiliate_id ) {
		return (int) $affiliate_id > 0 ? self::get( $key, array( 'affiliate_id' => (int) $affiliate_id ) ) : self::get( $key );
	}

	/**
	 * Complete a context of wpac_setting: the group and program of the partner, the program of the
	 * group.
	 *
	 * @param array $context affiliate_id, group_id, program (each optional).
	 * @return array { affiliate_id, group_id, program }
	 */
	public static function context( array $context ) {
		$aff   = isset( $context['affiliate_id'] ) ? max( 0, (int) $context['affiliate_id'] ) : 0;
		$group = isset( $context['group_id'] ) ? max( 0, (int) $context['group_id'] ) : \WPAffiliateCaptain\Affiliates\Programs::group_of( $aff );
		if ( isset( $context['program'] ) && null !== \WPAffiliateCaptain\Affiliates\Programs::clean( $context['program'] ) ) {
			$program = (string) \WPAffiliateCaptain\Affiliates\Programs::clean( $context['program'] );
		} else {
			$program = $aff ? \WPAffiliateCaptain\Affiliates\Programs::of_affiliate( $aff ) : \WPAffiliateCaptain\Affiliates\Programs::for_group( $group );
		}
		return array(
			'affiliate_id' => $aff,
			'group_id'     => $group,
			'program'      => $program,
		);
	}

	/**
	 * Runtime state the scheduled tasks write (own options, never part of the settings array:
	 * writing the whole settings array back from a cron run would undo settings an admin saved
	 * meanwhile). Key => option name.
	 */
	const RUNTIME = array(
		'tier_month_closed' => 'wpac_tier_month_closed',
		'tier_month_first'  => 'wpac_tier_month_first', // First month that was ever closed (earlier months never get bonuses).
	);

	/**
	 * Read runtime state ('' when not set; values of older versions are still read from the settings).
	 *
	 * @param string $key Key of RUNTIME.
	 * @return string
	 */
	public static function state( $key ) {
		if ( ! isset( self::RUNTIME[ $key ] ) ) {
			return '';
		}
		$value = get_option( self::RUNTIME[ $key ], null );
		if ( null === $value ) {
			$saved = get_option( self::OPTION, array() );
			$value = is_array( $saved ) && isset( $saved[ $key ] ) ? $saved[ $key ] : '';
		}
		return (string) $value;
	}

	/**
	 * Write runtime state (only its own option).
	 *
	 * @param string $key   Key of RUNTIME.
	 * @param string $value Value.
	 */
	public static function set_state( $key, $value ) {
		if ( isset( self::RUNTIME[ $key ] ) ) {
			update_option( self::RUNTIME[ $key ], (string) $value, false );
		}
	}

	/**
	 * Longest cookie lifetime (days) that data protection authorities usually consider
	 * proportionate for a consent-based cookie, about 13 months (R14-L8). Longer values are
	 * allowed but warned about.
	 */
	const COOKIE_DAYS_ADVISED = 395;

	/**
	 * Upper limits of whole-number settings (days, years, counts). Beyond them date arithmetic
	 * overflows (e.g. a hold period of millions of days becomes "0000-00-00" = no hold at all).
	 * @deprecated 0.20.0 Read the limits from SettingsSchema::int_max() (the register); kept for add-ons, a test keeps both equal.
	 */
	const INT_MAX = array(
		'audit_retention_days'       => 36500,
		'application_retention_days' => 36500,
		'pending_application_days'   => 36500,
		'visit_retention_days'       => 36500,
		'fraud_max_orders_day'       => 1000000,
		'fraud_min_click_seconds'    => 86400,
		'statement_retention_years'  => 100,
		'lifetime_days'              => 36500,
		'cookie_days'                => 3650,
		'rate_limit_per_minute'      => 1000000,
		'hold_days'                  => 3650,
	);

	/**
	 * Persist settings (already sanitized). Runtime state goes to its own options.
	 *
	 * @param array $values Values.
	 * @return bool Whether the settings are stored as given (read back: update_option() also
	 *              returns false for an unchanged value, and silently fails on a database error).
	 */
	public static function update( array $values ) {
		foreach ( self::RUNTIME as $key => $option ) {
			if ( array_key_exists( $key, $values ) ) {
				self::set_state( $key, (string) $values[ $key ] );
				unset( $values[ $key ] );
			} elseif ( null === get_option( $option, null ) && '' !== self::state( $key ) ) {
				self::set_state( $key, self::state( $key ) ); // Value of an older version: keep it.
			}
		}
		$merged = array_diff_key( array_merge( self::all(), $values ), self::RUNTIME );
		if ( array_key_exists( 'vat_rate', $values ) ) {
			// The VAT of a credit note follows the rate valid at the time of the service: keep the old rate.
			\WPAffiliateCaptain\Payouts\TaxHistory::record_rate( (string) self::get( 'vat_rate' ), (string) $values['vat_rate'] );
		}
		// SET-AC-15: a new start number moves the counter of the current year up (never down) before
		// the setting is stored; if that fails, nothing is stored.
		$raised = array();
		foreach ( Sequence::RANGES as $range ) {
			$k = $range . '_start';
			if ( ! array_key_exists( $k, $values ) || (int) $values[ $k ] === (int) self::get( $k ) ) {
				continue;
			}
			$year   = (int) wp_date( 'Y' );
			$before = Sequence::raise( $range, $year, (int) $values[ $k ] );
			if ( false === $before ) {
				return false;
			}
			$raised[ $range ] = array(
				'year'    => $year,
				'highest' => $before,
				'start'   => (int) $values[ $k ],
				'skipped' => max( 0, (int) $values[ $k ] - 1 - $before ),
			);
		}
		if ( array_key_exists( 'small_business_limit_previous', $values ) && array_key_exists( 'small_business_limit_current', $values ) && '' === trim( (string) $values['small_business_limit_previous'] ) && '' === trim( (string) $values['small_business_limit_current'] ) ) {
			delete_option( self::SMALL_BUSINESS_CURRENCY ); // No limits: nothing bound to a currency any more (P1-15).
		}
		if ( array_key_exists( 'log_level', $values ) ) {
			Log::level_saved( (string) $values['log_level'], (string) self::get( 'log_level' ) ); // "Verbose" ends after 7 days (SET-AC-28).
		}
		if ( array_key_exists( 'feature_tiers', $values ) ) {
			// Months during which monthly tiers were off are skipped later (SET-AC-26).
			\WPAffiliateCaptain\Commissions\TierService::feature_saved( (int) $values['feature_tiers'], (int) ( null === self::get( 'feature_tiers' ) ? 1 : self::get( 'feature_tiers' ) ) );
		}
		update_option( self::OPTION, $merged, true ); // Read on every request → autoload.
		self::$cache = null;
		// A failed write leaves the cached (old) value in place, so reading back detects it.
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) ) {
			return false;
		}
		foreach ( $values as $key => $value ) {
			if ( ! array_key_exists( $key, $stored ) || (string) ( is_scalar( $stored[ $key ] ) ? $stored[ $key ] : wp_json_encode( $stored[ $key ] ) ) !== (string) ( is_scalar( $value ) ? $value : wp_json_encode( $value ) ) ) {
				Log::error( 'Settings could not be saved', array( 'key' => (string) $key ) );
				return false;
			}
		}
		foreach ( $raised as $range => $info ) {
			// Documents the numbers skipped by a raised start number (explains the gap).
			Audit::log( 'sequence.start_raised', 'sequence', 0, array_merge( array( 'range' => $range ), $info ) );
		}
		return true;
	}

	/**
	 * Whether a name cannot be the referral parameter (R14-T6): a public query variable of
	 * WordPress (also those of post types and taxonomies), a WooCommerce parameter, a campaign
	 * parameter or click ID, or a parameter of the plugin.
	 *
	 * @param string $param Parameter name (lower case).
	 * @return bool
	 */
	public static function reserved_param( $param ) {
		$param    = (string) $param;
		$reserved = array(
			// WP::$public_query_vars (core, without registered post types/taxonomies).
			'm', 'p', 'posts', 'w', 'cat', 'withcomments', 'withoutcomments', 's', 'search', 'exact', 'sentence', 'calendar', 'page', 'paged', 'more', 'tb', 'pb', 'author', 'order', 'orderby', 'year', 'monthnum', 'day', 'hour', 'minute', 'second', 'name', 'category_name', 'tag', 'feed', 'author_name', 'pagename', 'page_id', 'error', 'attachment', 'attachment_id', 'subpost', 'subpost_id', 'preview', 'robots', 'favicon', 'taxonomy', 'term', 'cpage', 'post_type', 'embed', 'sitemap', 'sitemap-subtype', 'sitemap-stylesheet', 'rest_route', 'static', 'lang', 'p_id', 'preview_id', 'preview_nonce', 'customize_changeset_uuid', 'action', 'redirect_to', 'loggedout', 'replytocom',
			// WooCommerce.
			'add-to-cart', 'quantity', 'variation_id', 'product', 'product_cat', 'product_tag', 'product_shipping_class', 'wc-ajax', 'wc-api', 'remove_item', 'removed_item', 'undo_item', 'key', 'order', 'order-pay', 'order-received', 'pay_for_order', 'coupon_code', 'min_price', 'max_price', 'rating_filter', 'filter', 'query_type', 'wc_order_attribution',
			// Campaign parameters and click IDs.
			'utm_campaign', 'utm_source', 'utm_medium', 'utm_content', 'utm_term', 'utm_id',
			// The plugin.
			\WPAffiliateCaptain\Tracking\Tracker::sub_param(), \WPAffiliateCaptain\Promotion\Landing::QUERY_VAR,
		);
		$reserved = array_merge( $reserved, \WPAffiliateCaptain\Promotion\Landing::CLICK_IDS );
		if ( isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) && isset( $GLOBALS['wp']->public_query_vars ) ) {
			$reserved = array_merge( $reserved, (array) $GLOBALS['wp']->public_query_vars );
		}
		if ( function_exists( 'get_post_types' ) ) {
			foreach ( get_post_types( array(), 'objects' ) as $type ) {
				if ( ! empty( $type->query_var ) && is_string( $type->query_var ) ) {
					$reserved[] = $type->query_var;
				}
			}
		}
		if ( function_exists( 'get_taxonomies' ) ) {
			foreach ( get_taxonomies( array(), 'objects' ) as $tax ) {
				if ( ! empty( $tax->query_var ) && is_string( $tax->query_var ) ) {
					$reserved[] = $tax->query_var;
				}
			}
		}
		/**
		 * Names that cannot be used as the referral parameter.
		 *
		 * @since 0.14.0
		 * @param string[] $reserved Names.
		 */
		$reserved = (array) apply_filters( 'wpac_reserved_referral_params', $reserved );
		return in_array( $param, $reserved, true ) || 0 === strpos( $param, 'wpac_' ) || 0 === strpos( $param, 'utm_' ) || 0 === strpos( $param, 'filter_' ) || 0 === strpos( $param, 'query_type_' );
	}

	/**
	 * Whether a typed confirmation word allows switching on "delete all data on uninstall":
	 * LÖSCHEN, LOESCHEN or DELETE, in any letter case.
	 *
	 * @param mixed $word Typed word.
	 * @return bool
	 */
	public static function uninstall_word_ok( $word ) {
		$word = trim( (string) $word );
		$word = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $word, 'UTF-8' ) : strtoupper( $word );
		return in_array( $word, array( 'LÖSCHEN', 'LOESCHEN', 'DELETE' ), true );
	}

	/**
	 * At least one payout method stays on (SET-AC-30): with all three switched off, SEPA stays on
	 * and the field reports it.
	 *
	 * @param array $out    Sanitized settings (changed in place).
	 * @param array $errors Field errors (changed in place).
	 */
	public static function keep_one_payout_method( array &$out, array &$errors ) {
		if ( empty( $out['payout_method_sepa'] ) && empty( $out['payout_method_bank'] ) && empty( $out['payout_method_manual'] ) ) {
			$out['payout_method_sepa']    = 1;
			$errors['payout_method_sepa'] = __( 'At least one payout method must stay on; SEPA bank transfer was kept on.', 'affiliate-captain' );
		}
	}

	/**
	 * Sanitize and validate raw input from the settings form.
	 *
	 * Invalid input is never replaced silently: the field keeps its stored value and an error
	 * message is returned in $errors (form field name => message), so the settings page can
	 * show it next to the field together with what was entered.
	 *
	 * @param array      $in      Raw input (unslashed).
	 * @param array|null $errors  Out: rejected fields (form field name => message).
	 * @param array|null $notices Out: accepted but adjusted fields (form field name => message).
	 * @return array
	 */
	public static function sanitize( array $in, &$errors = null, &$notices = null ) {
		$d       = self::defaults();
		$out     = array();
		$errors  = array();
		$notices = array();
		$old     = static function ( $key ) use ( $d ) {
			$value = self::get( $key );
			return null !== $value ? $value : $d[ $key ];
		};

		$out['referral_param'] = $d['referral_param'];
		if ( isset( $in['referral_param'] ) ) {
			$param = strtolower( trim( (string) $in['referral_param'] ) );
			if ( '' === $param ) {
				$errors['referral_param'] = __( 'Please enter a parameter name.', 'affiliate-captain' );
				$out['referral_param']    = $old( 'referral_param' );
			} elseif ( ! preg_match( '/^[a-z0-9_\-]+$/', $param ) ) {
				$errors['referral_param'] = __( 'Only lowercase letters, digits, "-" and "_" are allowed.', 'affiliate-captain' );
				$out['referral_param']    = $old( 'referral_param' );
			} elseif ( $param !== $old( 'referral_param' ) && self::reserved_param( $param ) ) {
				// R14-T6: "p", "s", "page", "add-to-cart", "sub" … would break pages or every partner link.
				$errors['referral_param'] = __( 'This name is already used by WordPress, WooCommerce, campaign tracking or the plugin itself. Please choose another one, e.g. "ref" or "partner".', 'affiliate-captain' );
				$out['referral_param']    = $old( 'referral_param' );
			} else {
				$out['referral_param'] = $param;
			}
		}

		foreach ( SettingsSchema::keys_of( 'choice' ) as $choice ) {
			if ( 'einvoice_mail' !== $choice ) { // E-invoice: checked with the billing fields below.
				$out[ $choice ] = self::choice( $in, $choice, SettingsSchema::field( $choice )['options'], $d, $errors, $old );
			}
		}

		$out['lifetime_rate'] = '';
		if ( isset( $in['lifetime_rate'] ) && '' !== trim( (string) $in['lifetime_rate'] ) ) {
			$lifetime_rate = self::parse_percent( $in['lifetime_rate'] );
			if ( null === $lifetime_rate || (float) $lifetime_rate < 0 || (float) $lifetime_rate > 100 ) {
				$errors['lifetime_rate'] = __( 'Please enter a percentage between 0 and 100 (e.g. 10 or 12,5), or leave the field empty.', 'affiliate-captain' );
				$out['lifetime_rate']    = (string) $old( 'lifetime_rate' );
			} else {
				$out['lifetime_rate'] = $lifetime_rate;
			}
		}

		foreach ( SettingsSchema::keys_of( 'bool' ) as $flag ) {
			$out[ $flag ] = empty( $in[ $flag ] ) ? 0 : 1;
		}
		// At least one payout method stays on (SET-AC-30); checked here when all three switches are
		// given (import, WP-CLI), by the settings page for its payouts tab.
		if ( array_key_exists( 'payout_method_sepa', $in ) && array_key_exists( 'payout_method_bank', $in ) && array_key_exists( 'payout_method_manual', $in ) ) {
			self::keep_one_payout_method( $out, $errors );
		}
		// Switching on "delete all data" needs the typed word (suite standard; switching off does not).
		if ( 1 === $out['delete_on_uninstall'] && ! (int) $old( 'delete_on_uninstall' ) && ! self::uninstall_word_ok( isset( $in['delete_on_uninstall_confirm'] ) ? $in['delete_on_uninstall_confirm'] : '' ) ) {
			$out['delete_on_uninstall']    = 0;
			$errors['delete_on_uninstall'] = __( 'To switch this on, type DELETE (or LÖSCHEN) into the confirmation field.', 'affiliate-captain' );
		}

		$int_max = SettingsSchema::int_max();
		$int_min = SettingsSchema::int_min();
		foreach ( SettingsSchema::keys_of( array( 'int', 'page' ) ) as $int ) {
			if ( 'landing_page_id' === $int ) {
				continue; // Below with the promotion fields.
			}
			if ( ! isset( $in[ $int ] ) ) {
				$out[ $int ] = $d[ $int ];
				continue;
			}
			$raw = trim( (string) $in[ $int ] );
			$max = isset( $int_max[ $int ] ) ? $int_max[ $int ] : 2147483647;
			$min = isset( $int_min[ $int ] ) ? $int_min[ $int ] : 0;
			if ( $min > 0 && ( '' === $raw || ( preg_match( '/^\d+$/', $raw ) && (int) $raw < $min ) ) ) {
				// A lower limit is never applied silently (P1-07).
				/* translators: 1: smallest allowed number, 2: largest allowed number */
				$errors[ $int ] = sprintf( __( 'Please enter a whole number between %1$d and %2$d.', 'affiliate-captain' ), $min, $max );
				$out[ $int ]    = (int) $old( $int );
			} elseif ( '' === $raw ) {
				$out[ $int ] = 0;
			} elseif ( preg_match( '/^\d+$/', $raw ) && ( strlen( ltrim( $raw, '0' ) ) < 11 && (int) $raw <= $max ) ) {
				$out[ $int ] = (int) $raw;
			} elseif ( preg_match( '/^\d+$/', $raw ) ) {
				// Huge values would overflow dates (hold period "0000-00-00" = released at once).
				/* translators: %d: largest allowed number */
				$errors[ $int ] = sprintf( __( 'Please enter a whole number between 0 and %d.', 'affiliate-captain' ), $max );
				$out[ $int ]    = (int) $old( $int );
			} else {
				$errors[ $int ] = __( 'Please enter a whole number (0 or more).', 'affiliate-captain' );
				$out[ $int ]    = (int) $old( $int );
			}
		}
		foreach ( SettingsSchema::keys_of( 'page' ) as $page ) {
			// A chosen page must exist and be a page (P1-12): an ID from another site or a deleted
			// page is never stored. Unchanged values are not checked again.
			if ( 'landing_page_id' !== $page && ! isset( $errors[ $page ] ) && $out[ $page ] && (int) $out[ $page ] !== (int) $old( $page ) ) {
				$problem = self::page_problem( (int) $out[ $page ] );
				if ( '' !== $problem ) {
					$errors[ $page ] = $problem;
					$out[ $page ]    = (int) $old( $page );
				}
			}
		}
		if ( 100 < $out['fraud_max_refund_rate'] && ! isset( $errors['fraud_max_refund_rate'] ) ) {
			$errors['fraud_max_refund_rate'] = __( 'Please enter a percentage between 0 and 100.', 'affiliate-captain' );
			$out['fraud_max_refund_rate']    = (int) $old( 'fraud_max_refund_rate' );
		}

		if ( isset( $in['cookie_days'] ) && ! isset( $errors['cookie_days'] ) && $out['cookie_days'] > self::COOKIE_DAYS_ADVISED ) {
			// R14-L8: allowed (non-EU shops, documented reasons), but not silently.
			/* translators: 1: configured cookie lifetime in days, 2: advised maximum in days */
			$notices['cookie_days'] = sprintf( __( 'Saved, but please check: a cookie lifetime of %1$d days is longer than data protection authorities usually consider proportionate for a consent-based cookie (up to %2$d days).', 'affiliate-captain' ), $out['cookie_days'], self::COOKIE_DAYS_ADVISED );
		}

		self::sanitize_operator_country( $in, $out, $errors, $notices, $old );

		// Fields of other tabs are not posted: fall back to the stored value (needed for amount conversions).
		$out['currency'] = self::get( 'currency' ) ? (string) self::get( 'currency' ) : $d['currency'];
		if ( isset( $in['currency'] ) ) {
			$currency = strtoupper( trim( (string) $in['currency'] ) );
			// Only codes the contract accepts: sales in another currency would all be refused.
			// The stored currency stays valid (e.g. IRT while WooCommerce is inactive, R13-N10).
			if ( preg_match( '/^[A-Z]{3}$/', $currency ) && ( $currency === $out['currency'] || in_array( $currency, \WPAffiliateCaptain\Sales\ContractApi::currencies(), true ) ) ) {
				$out['currency'] = $currency;
			} else {
				$errors['currency'] = __( 'Please enter a three-letter currency code (ISO 4217, e.g. EUR).', 'affiliate-captain' );
			}
		}

		$out['exchange_rates'] = '';
		if ( isset( $in['exchange_rates'] ) ) {
			$invalid = array();
			foreach ( preg_split( '/[\r\n;]+/', (string) $in['exchange_rates'] ) as $line ) {
				if ( '' !== trim( $line ) && ! Fx::parse( $line ) ) {
					$invalid[] = trim( $line );
				}
			}
			if ( $invalid ) {
				/* translators: %s: lines */
				$errors['exchange_rates'] = sprintf( __( 'Not understood: %s. Use one line per currency, e.g. USD=0.92.', 'affiliate-captain' ), implode( ', ', array_slice( $invalid, 0, 5 ) ) );
				$out['exchange_rates']    = (string) $old( 'exchange_rates' );
			} else {
				$lines = array();
				foreach ( Fx::parse( (string) $in['exchange_rates'] ) as $cur => $rate ) {
					$lines[] = $cur . '=' . $rate;
				}
				$out['exchange_rates'] = implode( "\n", $lines );
			}
		}
		$entered_rates = Fx::parse( $out['exchange_rates'] );

		// A new program currency: amounts stored in minor units of the old currency are converted
		// (with an exchange rate between the two currencies if one is known, otherwise the shown
		// value is kept, e.g. 50.00 EUR → 50 JPY – reported so it can be checked).
		$old_currency = self::get( 'currency' ) ? strtoupper( (string) self::get( 'currency' ) ) : $d['currency'];
		$fx_change    = $old_currency !== $out['currency'];
		$old_rates    = Fx::parse( (string) $old( 'exchange_rates' ) );
		$new_rates    = Fx::parse( $out['exchange_rates'] );
		if ( $fx_change ) {
			$rebased = self::rebase_rates( $old_rates, $old_currency, $out['currency'] );
			if ( null !== $rebased && Fx::parse( $out['exchange_rates'] ) === $old_rates && ! isset( $errors['exchange_rates'] ) ) {
				$lines = array();
				foreach ( $rebased as $cur => $rate ) {
					$lines[] = $cur . '=' . $rate;
				}
				$out['exchange_rates']     = implode( "\n", $lines );
				$new_rates                 = $rebased;
				/* translators: %s: currency code */
				$notices['exchange_rates'] = sprintf( __( 'Converted to the new program currency %s.', 'affiliate-captain' ), $out['currency'] );
			}
			$converted = array();
			$scaled    = array();
			foreach ( array( 'min_payout_minor' => 'min_payout', 'min_payout_sepa_minor' => 'min_payout_sepa', 'min_payout_bank_minor' => 'min_payout_bank', 'min_payout_manual_minor' => 'min_payout_manual', 'max_payout_minor' => 'max_payout', 'fraud_max_order_minor' => 'fraud_max_order' ) as $key => $field ) {
				if ( isset( $in[ $field ] ) ) {
					continue; // Entered together with the currency: parsed in the new currency.
				}
				list( $out[ $key ], $how ) = self::convert_minor( (int) $old( $key ), $old_currency, $out['currency'], $old_rates, $new_rates );
				if ( 'rate' === $how ) {
					$converted[] = $key;
				} elseif ( 'scaled' === $how && (int) $old( $key ) ) {
					$scaled[] = $key;
				}
			}
			$notices['currency'] = $scaled
				/* translators: 1: old currency, 2: new currency */
				? sprintf( __( 'No exchange rate between %1$s and %2$s is known, so amounts keep their value (e.g. 50.00 %1$s becomes 50 %2$s). Please check the minimum payout, the review limit for large orders, fixed commission rules, bonus tiers and the exchange rates.', 'affiliate-captain' ), $old_currency, $out['currency'] )
				/* translators: 1: old currency, 2: new currency */
				: sprintf( __( 'Amounts were converted from %1$s to %2$s. Please check fixed commission rules, bonus tiers and the exchange rates; bookings already made keep their currency.', 'affiliate-captain' ), $old_currency, $out['currency'] );
			$sb_limits = array();
			foreach ( array( 'small_business_limit_previous', 'small_business_limit_current' ) as $sb_key ) {
				$sb_value = trim( (string) ( isset( $in[ $sb_key ] ) ? $in[ $sb_key ] : $old( $sb_key ) ) );
				if ( '' !== $sb_value ) {
					$sb_limits[] = $sb_value;
				}
			}
			if ( $sb_limits ) {
				// The small business limits are amounts too, never converted (P1-15).
				$sb_currency          = self::small_business_currency( $old_currency );
				$notices['currency'] .= ' ' . ( $sb_currency !== $old_currency
					/* translators: 1: limits, 2: currency of the limits */
					? sprintf( __( 'The small business limits (%1$s) stay amounts in %2$s and are only checked against credit notes in %2$s.', 'affiliate-captain' ), implode( ' / ', $sb_limits ), $sb_currency )
					/* translators: 1: limits, 2: new currency */
					: sprintf( __( 'The small business limits (%1$s) are not converted: they now count in %2$s, please check them.', 'affiliate-captain' ), implode( ' / ', $sb_limits ), $out['currency'] ) );
			}
		}

		self::sanitize_fx_extras( $in, $out, $errors, $notices, $old, $entered_rates );

		$out['default_rate'] = $d['default_rate'];
		if ( isset( $in['default_rate'] ) ) {
			if ( 'fixed' === $out['default_rate_type'] ) {
				// Fixed default rate is entered as a decimal amount, stored as minor units. The form
				// showed it in the stored currency: after a currency change it is converted.
				$shown_in = $fx_change && 'fixed' === (string) $old( 'default_rate_type' ) ? $old_currency : $out['currency'];
				$rate     = self::parse_amount( $in['default_rate'], $shown_in, $problem );
				$ok       = null !== $rate && (float) $rate >= 0;
				if ( $ok ) {
					$minor               = Money::to_minor( $rate, $shown_in );
					$out['default_rate'] = (string) ( $shown_in !== $out['currency'] ? self::convert_minor( $minor, $shown_in, $out['currency'], $old_rates, $new_rates )[0] : $minor );
				} else {
					$errors['default_rate'] = 'ambiguous' === $problem ? self::ambiguous_amount() : __( 'Please enter an amount (e.g. 25 or 25,50).', 'affiliate-captain' );
				}
			} else {
				$rate = self::parse_percent( $in['default_rate'] );
				$ok   = null !== $rate && (float) $rate >= 0 && (float) $rate <= 100;
				if ( $ok ) {
					$out['default_rate'] = $rate;
				} else {
					$errors['default_rate'] = __( 'Please enter a percentage between 0 and 100 (e.g. 10 or 12,5).', 'affiliate-captain' );
				}
			}
			if ( ! $ok ) {
				// Rate and type belong together: keep both as stored – and say so for the type too
				// (the form shows both entered values again with the messages).
				if ( $out['default_rate_type'] !== (string) $old( 'default_rate_type' ) ) {
					$errors['default_rate_type'] = __( 'Not changed, because the default rate entered with it is not valid.', 'affiliate-captain' );
				}
				$out['default_rate']      = (string) $old( 'default_rate' );
				$out['default_rate_type'] = (string) $old( 'default_rate_type' );
			}
		}

		self::sanitize_tracking_fields( $in, $out, $errors, $old, $d );

		self::sanitize_amount_fields( $in, $out, $errors, $old, $d );

		self::sanitize_promotion_mail_fields( $in, $out, $errors, $old, $d );
		self::sanitize_billing_fields( $in, $out, $errors, $old, $d );
		self::sanitize_brand_fields( $in, $out, $errors, $old, $d );
		self::sanitize_consent_fields( $in, $out, $errors, $old );

		return $out;
	}

	/**
	 * Sanitize: date of the exchange rates and the minimum payout per currency (SET-AC-29).
	 *
	 * The date is set to today when the rates were changed (a rebase after a currency change is no
	 * new rate and keeps it). A date given together with changed rates (import, WP-CLI) is kept,
	 * so an export brings its own date along; without rates there is no date.
	 *
	 * @param array    $in            Raw input.
	 * @param array    $out           Sanitized settings so far (extended).
	 * @param array    $errors        Rejected fields (extended).
	 * @param array    $notices       Adjusted fields (extended).
	 * @param callable $old           Stored value of a key.
	 * @param array    $entered_rates Rates as entered (before a rebase).
	 */
	private static function sanitize_fx_extras( array $in, array &$out, array &$errors, array &$notices, callable $old, array $entered_rates ) {
		$stored_date                = (string) $old( 'exchange_rates_date' );
		$out['exchange_rates_date'] = $stored_date;
		if ( isset( $in['exchange_rates'] ) ) {
			$given = isset( $in['exchange_rates_date'] ) && is_scalar( $in['exchange_rates_date'] ) ? trim( (string) $in['exchange_rates_date'] ) : '';
			$today = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
			$valid = (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $given, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && $given <= $today;
			if ( '' !== $given && ! $valid ) {
				$errors['exchange_rates_date'] = __( 'Please enter the date of the exchange rates as YYYY-MM-DD (not in the future).', 'affiliate-captain' );
			}
			if ( ! Fx::parse( $out['exchange_rates'] ) ) {
				$out['exchange_rates_date'] = '';
			} elseif ( $entered_rates !== Fx::parse( (string) $old( 'exchange_rates' ) ) ) {
				$out['exchange_rates_date'] = $valid && $given !== $stored_date ? $given : $today;
			} elseif ( $valid ) {
				$out['exchange_rates_date'] = $given;
			}
		}

		$out['min_payout_currency'] = (string) $old( 'min_payout_currency' );
		if ( ! isset( $in['min_payout_currency'] ) ) {
			return;
		}
		$lines   = array();
		$invalid = array();
		$dropped = false;
		foreach ( preg_split( '/[\r\n;]+/', (string) $in['min_payout_currency'] ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$problem = '';
			$amount  = preg_match( '/^\s*([A-Za-z]{3})\s*[=:]\s*(\S.*?)\s*$/', $line, $m ) ? self::parse_amount( $m[2], strtoupper( $m[1] ), $problem ) : null;
			if ( null === $amount || '-' === $amount[0] ) {
				$invalid[] = trim( $line );
				continue;
			}
			$cur = strtoupper( $m[1] );
			if ( $cur === strtoupper( (string) $out['currency'] ) ) {
				$dropped = true; // The program currency uses the minimum payout on the Payouts tab.
				continue;
			}
			$lines[ $cur ] = $cur . '=' . Money::to_decimal( Money::to_minor( $amount, $cur ), $cur );
		}
		if ( $invalid ) {
			/* translators: %s: lines */
			$errors['min_payout_currency'] = sprintf( __( 'Minimum payout not understood: %s. Enter a three-letter currency code and an amount in that currency (e.g. 50 or 50,00), or leave the field empty.', 'affiliate-captain' ), implode( ', ', array_slice( $invalid, 0, 5 ) ) );
			return;
		}
		$out['min_payout_currency'] = implode( "\n", $lines );
		if ( $dropped ) {
			/* translators: %s: currency code */
			$notices['min_payout_currency'] = sprintf( __( 'The minimum payout in the program currency %s is set on the Payouts tab; the entry in the table was not saved.', 'affiliate-captain' ), $out['currency'] );
		}
	}

	/**
	 * Sanitize: logo and footer of documents, logo of HTML mails (SET-AC-16). An image is checked
	 * when it is chosen (an unchanged choice is kept even if the file changed meanwhile: documents
	 * only print a logo whose file still matches the frozen hash).
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 * @param array    $d      Defaults.
	 */
	private static function sanitize_brand_fields( array $in, array &$out, array &$errors, callable $old, array $d ) {
		$out['document_footer'] = '';
		if ( isset( $in['document_footer'] ) ) {
			$raw   = str_replace( array( "\r\n", "\r" ), "\n", (string) $in['document_footer'] );
			$lines = array_filter( array_map( 'trim', explode( "\n", $raw ) ), 'strlen' );
			$long  = array_filter(
				$lines,
				static function ( $line ) {
					return ( function_exists( 'mb_strlen' ) ? mb_strlen( $line ) : strlen( $line ) ) > \WPAffiliateCaptain\Payouts\DocumentBrand::FOOTER_LINE_CHARS;
				}
			);
			if ( count( $lines ) > \WPAffiliateCaptain\Payouts\DocumentBrand::FOOTER_LINES || $long ) {
				/* translators: 1: number of lines, 2: number of characters */
				$errors['document_footer'] = sprintf( __( 'Please enter at most %1$d lines of at most %2$d characters each.', 'affiliate-captain' ), \WPAffiliateCaptain\Payouts\DocumentBrand::FOOTER_LINES, \WPAffiliateCaptain\Payouts\DocumentBrand::FOOTER_LINE_CHARS );
				$out['document_footer']    = (string) $old( 'document_footer' );
			} else {
				$out['document_footer'] = \WPAffiliateCaptain\Payouts\DocumentBrand::clean_footer( $raw );
			}
		}
		foreach ( SettingsSchema::keys_of( 'image' ) as $key ) {
			$out[ $key ] = $d[ $key ];
			if ( ! isset( $in[ $key ] ) ) {
				continue;
			}
			$raw = trim( (string) $in[ $key ] );
			if ( '' === $raw || preg_match( '/^0+$/', $raw ) ) {
				$out[ $key ] = 0;
				continue;
			}
			if ( ! preg_match( '/^\d{1,10}$/', $raw ) ) {
				$errors[ $key ] = __( 'Please choose an image from the media library.', 'affiliate-captain' );
				$out[ $key ]    = (int) $old( $key );
				continue;
			}
			$id = (int) $raw;
			if ( $id === (int) $old( $key ) ) {
				$out[ $key ] = $id;
				continue;
			}
			if ( 'mail_logo_id' === $key ) {
				$ok = \WPAffiliateCaptain\Payouts\DocumentBrand::check_mail_logo( $id, $error );
			} else {
				$max = isset( $in['document_logo_max_kb'] ) && ! isset( $errors['document_logo_max_kb'] ) ? (int) $out['document_logo_max_kb'] : (int) $old( 'document_logo_max_kb' );
				$ok  = null !== \WPAffiliateCaptain\Payouts\DocumentBrand::load( $id, $max, $error );
			}
			if ( $ok ) {
				$out[ $key ] = $id;
			} else {
				$errors[ $key ] = $error;
				$out[ $key ]    = (int) $old( $key );
			}
		}
	}

	/**
	 * Sanitize: operator country and the statement retention minimum it sets.
	 *
	 * @param array    $in      Raw input.
	 * @param array    $out     Sanitized settings so far (extended).
	 * @param array    $errors  Rejected fields (extended).
	 * @param array    $notices Adjusted fields (extended).
	 * @param callable $old     Stored value of a key.
	 */
	private static function sanitize_operator_country( array $in, array &$out, array &$errors, array &$notices, callable $old ) {
		// Not posted (another tab): the stored country, which also sets the retention minimum below.
		$out['operator_country'] = (string) $old( 'operator_country' );
		if ( isset( $in['operator_country'] ) ) {
			$country = strtoupper( trim( (string) $in['operator_country'] ) );
			if ( isset( self::countries()[ $country ] ) ) {
				$out['operator_country'] = $country;
			} else {
				$errors['operator_country'] = __( 'Please choose your country from the list.', 'affiliate-captain' );
				$out['operator_country']    = (string) $old( 'operator_country' );
			}
		}
		// Own legal minimum (SET-AC-04 a): allowed below the value of the country profile, but not silently.
		$known = CountryProfiles::retention_minimum( $out['operator_country'] );
		if ( isset( $in['statement_retention_minimum'] ) && ! isset( $errors['statement_retention_minimum'] ) && $out['statement_retention_minimum'] > 0 && $out['statement_retention_minimum'] < $known ) {
			/* translators: 1: entered years, 2: years of the country profile */
			$notices['statement_retention_minimum'] = sprintf( __( 'Saved, but please check: %1$d years is less than the %2$d years known for your country. Only use a shorter minimum when your adviser confirmed it.', 'affiliate-captain' ), $out['statement_retention_minimum'], $known );
		}
		// Credit notes: at least the legal minimum of the operator's country (DE 8, AT 7, CH 10, else 10 years); 0 = forever.
		if ( $out['statement_retention_years'] > 0 ) {
			$minimum = \WPAffiliateCaptain\Privacy\Retention::minimum_years( $out['operator_country'], (int) $out['statement_retention_minimum'] );
			if ( $out['statement_retention_years'] < $minimum ) {
				if ( isset( $in['statement_retention_years'] ) ) {
					/* translators: %d: years */
					$notices['statement_retention_years'] = sprintf( __( 'Raised to the legal minimum of %d years for your country.', 'affiliate-captain' ), $minimum );
				}
				$out['statement_retention_years'] = $minimum;
			}
		}
	}

	/**
	 * Sanitize: visit sample rate, cookie domain and trusted proxies.
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 * @param array    $d      Defaults.
	 */
	private static function sanitize_tracking_fields( array $in, array &$out, array &$errors, callable $old, array $d ) {
		$out['visit_log_percent'] = $d['visit_log_percent'];
		if ( isset( $in['visit_log_percent'] ) ) {
			$raw = trim( (string) $in['visit_log_percent'] );
			if ( preg_match( '/^\d+$/', $raw ) && (int) $raw <= 100 ) {
				$out['visit_log_percent'] = (int) $raw;
			} else {
				$errors['visit_log_percent'] = __( 'Please enter a percentage between 0 and 100.', 'affiliate-captain' );
				$out['visit_log_percent']    = (int) $old( 'visit_log_percent' );
			}
		}

		// Cookie domain for landing pages and shop on different subdomains: must be this site's host
		// or a parent domain of it (a browser rejects anything else).
		$out['cookie_domain'] = '';
		if ( isset( $in['cookie_domain'] ) && '' !== trim( (string) $in['cookie_domain'] ) ) {
			$domain = ltrim( strtolower( trim( (string) $in['cookie_domain'] ) ), '.' );
			$host   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $domain ) && ( $host === $domain || substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain ) ) {
				$out['cookie_domain'] = '.' . $domain;
			} else {
				/* translators: %s: host name */
				$errors['cookie_domain'] = sprintf( __( 'Please enter this site\'s domain or a parent domain of %s (e.g. .example.com), or leave the field empty.', 'affiliate-captain' ), $host );
				$out['cookie_domain']    = (string) $old( 'cookie_domain' );
			}
		}

		$out['trusted_proxies'] = '';
		if ( isset( $in['trusted_proxies'] ) ) {
			$proxies = array();
			$invalid = array();
			foreach ( preg_split( '/[\s,]+/', (string) $in['trusted_proxies'], -1, PREG_SPLIT_NO_EMPTY ) as $entry ) {
				$parts = explode( '/', $entry, 2 );
				$max   = filter_var( $parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? 128 : 32;
				if ( filter_var( $parts[0], FILTER_VALIDATE_IP ) && ( ! isset( $parts[1] ) || ( ctype_digit( $parts[1] ) && (int) $parts[1] <= $max ) ) ) {
					$proxies[] = $entry;
				} else {
					$invalid[] = $entry;
				}
			}
			if ( $invalid ) {
				/* translators: %s: entries */
				$errors['trusted_proxies'] = sprintf( __( 'Not an IP address or range: %s', 'affiliate-captain' ), implode( ', ', array_slice( $invalid, 0, 5 ) ) );
				$out['trusted_proxies']    = (string) $old( 'trusted_proxies' );
			} else {
				$out['trusted_proxies'] = implode( "\n", $proxies );
			}
		}
	}

	/**
	 * Sanitize: review limit for large orders, blocked domains and minimum payout (amounts in
	 * the program currency already sanitized in $out).
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 * @param array    $d      Defaults.
	 */
	private static function sanitize_amount_fields( array $in, array &$out, array &$errors, callable $old, array $d ) {
		$out['fraud_max_order_minor'] = isset( $out['fraud_max_order_minor'] ) ? $out['fraud_max_order_minor'] : 0; // Converted above after a currency change.
		if ( isset( $in['fraud_max_order'] ) && '' !== trim( (string) $in['fraud_max_order'] ) ) {
			$max_order = self::parse_amount( $in['fraud_max_order'], $out['currency'], $problem );
			if ( null === $max_order || (float) $max_order < 0 ) {
				/* translators: 1: example amount (1000), 2: the same amount in the site's number format (e.g. 1,000.00) */
				$errors['fraud_max_order']    = 'ambiguous' === $problem ? self::ambiguous_amount() : sprintf( __( 'Please enter an amount (e.g. %1$s or %2$s; 0 = rule off).', 'affiliate-captain' ), '1000', number_format_i18n( 1000, 2 ) );
				$out['fraud_max_order_minor'] = (int) $old( 'fraud_max_order_minor' );
			} else {
				$out['fraud_max_order_minor'] = Money::to_minor( $max_order, $out['currency'] );
			}
		}
		$out['fraud_blocked_domains'] = isset( $in['fraud_blocked_domains'] ) ? implode( "\n", array_filter( array_map( 'sanitize_text_field', preg_split( '/[\s,]+/', strtolower( (string) $in['fraud_blocked_domains'] ) ) ) ) ) : '';

		$out['min_payout_minor'] = isset( $out['min_payout_minor'] ) ? $out['min_payout_minor'] : $d['min_payout_minor'];
		if ( isset( $in['min_payout'] ) ) {
			$problem = '';
			$min     = '' === trim( (string) $in['min_payout'] ) ? null : self::parse_amount( $in['min_payout'], $out['currency'], $problem );
			if ( null === $min || (float) $min < 0 ) {
				$errors['min_payout']    = 'ambiguous' === $problem ? self::ambiguous_amount() : __( 'Please enter an amount (e.g. 50 or 50,00; 0 = no minimum).', 'affiliate-captain' );
				$out['min_payout_minor'] = (int) $old( 'min_payout_minor' );
			} else {
				$out['min_payout_minor'] = Money::to_minor( $min, $out['currency'] );
			}
		}

		// Maximum payout (SET-AC-19): 0 = no limit; otherwise at least the minimum payout.
		$out['max_payout_minor'] = isset( $out['max_payout_minor'] ) ? $out['max_payout_minor'] : $d['max_payout_minor'];
		if ( isset( $in['max_payout'] ) ) {
			$problem = '';
			$max     = '' === trim( (string) $in['max_payout'] ) ? '0' : self::parse_amount( $in['max_payout'], $out['currency'], $problem );
			if ( null === $max || (float) $max < 0 ) {
				$errors['max_payout']    = 'ambiguous' === $problem ? self::ambiguous_amount() : __( 'Please enter an amount (e.g. 1000 or 1000,00; 0 = no limit).', 'affiliate-captain' );
				$out['max_payout_minor'] = (int) $old( 'max_payout_minor' );
			} else {
				$out['max_payout_minor'] = Money::to_minor( $max, $out['currency'] );
			}
		}
		if ( $out['max_payout_minor'] > 0 && $out['max_payout_minor'] < $out['min_payout_minor'] && ! isset( $errors['max_payout'] ) ) {
			// Nobody could ever be paid: never stored (the field keeps its value).
			/* translators: %s: minimum payout */
			$errors['max_payout']    = sprintf( __( 'The maximum payout must be at least the minimum payout (%s), or 0 for no limit.', 'affiliate-captain' ), Money::format( (int) $out['min_payout_minor'], $out['currency'] ) );
			$out['max_payout_minor'] = (int) $old( 'max_payout_minor' );
		}
		if ( $out['max_payout_minor'] > 0 && $out['max_payout_minor'] < $out['min_payout_minor'] && ! isset( $errors['min_payout'] ) ) {
			// The minimum was raised above the stored maximum: the minimum keeps its value too.
			$errors['min_payout']    = __( 'The minimum payout cannot be higher than the maximum payout.', 'affiliate-captain' );
			$out['min_payout_minor'] = (int) $old( 'min_payout_minor' );
		}
		self::check_currency_minimums( $in, $out, $errors, $old );
		self::sanitize_method_minimums( $in, $out, $errors, $old, $d );
	}

	/**
	 * Minimum payout per payment method (SET-AC-19a): 0 = only the minimum payout; never above
	 * the maximum payout (partners paid that way could never be paid).
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 * @param array    $d      Defaults.
	 */
	private static function sanitize_method_minimums( array $in, array &$out, array &$errors, callable $old, array $d ) {
		$fields  = array( 'min_payout_sepa', 'min_payout_bank', 'min_payout_manual' );
		$changed = array();
		foreach ( $fields as $field ) {
			$key         = $field . '_minor';
			$out[ $key ] = isset( $out[ $key ] ) ? (int) $out[ $key ] : (int) $old( $key );
			if ( isset( $in[ $field ] ) ) {
				$problem = '';
				$value   = '' === trim( (string) $in[ $field ] ) ? '0' : self::parse_amount( $in[ $field ], $out['currency'], $problem );
				if ( null === $value || (float) $value < 0 ) {
					$errors[ $field ] = 'ambiguous' === $problem ? self::ambiguous_amount() : __( 'Please enter an amount (e.g. 50 or 50,00; 0 = only the minimum payout).', 'affiliate-captain' );
					$out[ $key ]      = (int) $old( $key );
					$changed[ $field ] = false;
					continue;
				}
				$out[ $key ] = Money::to_minor( $value, $out['currency'] );
			}
			$changed[ $field ] = isset( $in[ $field ] ) && $out[ $key ] !== (int) $old( $key );
		}
		// AU-02: like the minimum payout and the minimums per currency, the changed side is
		// rejected: changed method minimums are checked first (against the new maximum), then an
		// unchanged method minimum rejects a lowered maximum payout instead of itself.
		arsort( $changed );
		foreach ( array_keys( $changed ) as $field ) {
			$key = $field . '_minor';
			if ( (int) $out['max_payout_minor'] <= 0 || $out[ $key ] <= (int) $out['max_payout_minor'] ) {
				continue;
			}
			$max_changed = isset( $in['max_payout'] ) && (int) $out['max_payout_minor'] !== (int) $old( 'max_payout_minor' );
			if ( ! $changed[ $field ] && $max_changed && ! isset( $errors['max_payout'] ) ) {
				$labels = \WPAffiliateCaptain\Payouts\ProfileRepository::method_labels();
				$method = substr( $field, strlen( 'min_payout_' ) );
				/* translators: 1: payment method, 2: minimum payout of that payment method */
				$errors['max_payout']    = sprintf( __( 'The maximum payout must not be lower than the minimum for the payment method "%1$s" (%2$s): partners paid this way could never be paid. Lower that minimum first.', 'affiliate-captain' ), isset( $labels[ $method ] ) ? $labels[ $method ] : $method, Money::format( (int) $out[ $key ], $out['currency'] ) );
				$out['max_payout_minor'] = (int) $old( 'max_payout_minor' );
				continue;
			}
			if ( isset( $errors[ $field ] ) ) {
				continue;
			}
			/* translators: %s: maximum payout */
			$errors[ $field ] = sprintf( __( 'The minimum for this payment method must not be higher than the maximum payout (%s): partners paid this way could never be paid.', 'affiliate-captain' ), Money::format( (int) $out['max_payout_minor'], $out['currency'] ) );
			$out[ $key ]      = (int) $old( $key );
		}
	}

	/**
	 * Minimum payouts per currency (min_payout_currency) must not be above the maximum payout
	 * converted to that currency (P2-11): partners in that currency could never be paid. A changed
	 * table is rejected (field error, the stored table stays); otherwise a changed maximum is.
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 */
	private static function check_currency_minimums( array $in, array &$out, array &$errors, callable $old ) {
		$too_high = static function () use ( &$out ) {
			$max = (int) $out['max_payout_minor'];
			if ( $max <= 0 || ! isset( $out['min_payout_currency'] ) ) {
				return array();
			}
			$rates = Fx::parse( isset( $out['exchange_rates'] ) ? (string) $out['exchange_rates'] : '' );
			$bad   = array();
			foreach ( Fx::parse_minimums( (string) $out['min_payout_currency'] ) as $cur => $minor ) {
				$limit = Fx::from_program( $max, (string) $cur, (string) $out['currency'], $rates );
				if ( null !== $limit && (int) $minor > max( 1, (int) $limit ) ) {
					$bad[ $cur ] = max( 1, (int) $limit );
				}
			}
			return $bad;
		};
		$bad = $too_high();
		if ( ! $bad ) {
			return;
		}
		$cur   = (string) key( $bad );
		$limit = (int) current( $bad );
		/* translators: 1: currency code, 2: maximum payout converted to that currency */
		$message = sprintf( __( 'The minimum payout in %1$s is higher than the maximum payout converted to %1$s (%2$s). Partners paid in this currency could never be paid – lower the minimum or raise the maximum payout.', 'affiliate-captain' ), $cur, Money::format( $limit, $cur ) );
		if ( isset( $in['min_payout_currency'] ) && (string) $out['min_payout_currency'] !== (string) $old( 'min_payout_currency' ) && ! isset( $errors['min_payout_currency'] ) ) {
			$errors['min_payout_currency'] = $message;
			$out['min_payout_currency']    = (string) $old( 'min_payout_currency' );
			$bad                           = $too_high();
		}
		if ( $bad && isset( $in['max_payout'] ) && (int) $out['max_payout_minor'] !== (int) $old( 'max_payout_minor' ) && ! isset( $errors['max_payout'] ) ) {
			$errors['max_payout']    = $message;
			$out['max_payout_minor'] = (int) $old( 'max_payout_minor' );
		}
	}

	/**
	 * Sanitize: landing pages, disclosure, guidelines, terms version, e-mail addresses and the
	 * monitor token.
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 * @param array    $d      Defaults.
	 */
	private static function sanitize_promotion_mail_fields( array $in, array &$out, array &$errors, callable $old, array $d ) {
		$out['landing_prefix'] = $d['landing_prefix'];
		if ( isset( $in['landing_prefix'] ) ) {
			$landing = sanitize_title( (string) $in['landing_prefix'] );
			if ( '' === $landing ) {
				$errors['landing_prefix'] = __( 'Please enter a path (letters, digits and "-").', 'affiliate-captain' );
				$out['landing_prefix']    = (string) $old( 'landing_prefix' );
			} else {
				$out['landing_prefix'] = $landing;
			}
		}
		$out['landing_page_id'] = isset( $in['landing_page_id'] ) ? absint( $in['landing_page_id'] ) : 0;
		if ( $out['landing_page_id'] && $out['landing_page_id'] !== (int) $old( 'landing_page_id' ) ) {
			$problem = self::page_problem( $out['landing_page_id'] );
			if ( '' !== $problem ) {
				$errors['landing_page_id'] = $problem;
				$out['landing_page_id']    = (int) $old( 'landing_page_id' );
			}
		}
		$out['default_disclosure'] = $d['default_disclosure'];
		if ( isset( $in['default_disclosure'] ) ) {
			if ( '' === trim( (string) $in['default_disclosure'] ) ) {
				$errors['default_disclosure'] = __( 'Please enter a disclosure note (e.g. "Advertisement"); partners need it for their posts.', 'affiliate-captain' );
				$out['default_disclosure']    = (string) $old( 'default_disclosure' );
			} else {
				$out['default_disclosure'] = sanitize_text_field( (string) $in['default_disclosure'] );
			}
		}
		$out['promotion_guidelines'] = isset( $in['promotion_guidelines'] ) ? wp_kses_post( (string) $in['promotion_guidelines'] ) : '';
		foreach ( SettingsSchema::keys_of( 'i18n' ) as $i18n ) {
			self::sanitize_i18n( $in, $out, $errors, $old, $i18n );
		}

		$out['terms_version'] = $d['terms_version'];
		if ( isset( $in['terms_version'] ) ) {
			$version = trim( sanitize_text_field( (string) $in['terms_version'] ) );
			if ( '' === $version ) {
				$errors['terms_version'] = __( 'Please enter a version (e.g. 1.0).', 'affiliate-captain' );
				$out['terms_version']    = (string) $old( 'terms_version' );
			} else {
				$out['terms_version'] = Db::cut( $version, 20 );
			}
		}
		$out['admin_email'] = '';
		if ( isset( $in['admin_email'] ) && '' !== trim( (string) $in['admin_email'] ) ) {
			$email = sanitize_email( (string) $in['admin_email'] );
			if ( ! is_email( $email ) ) {
				$errors['admin_email'] = __( 'Please enter a valid e-mail address or leave the field empty.', 'affiliate-captain' );
				$out['admin_email']    = (string) $old( 'admin_email' );
			} else {
				$out['admin_email'] = $email;
			}
		}
		$out['mail_from_name']  = isset( $in['mail_from_name'] ) ? Db::cut( trim( str_replace( array( '<', '>', '"' ), '', sanitize_text_field( (string) $in['mail_from_name'] ) ) ), 100 ) : '';
		$out['mail_from_email'] = '';
		if ( isset( $in['mail_from_email'] ) && '' !== trim( (string) $in['mail_from_email'] ) ) {
			$email = sanitize_email( (string) $in['mail_from_email'] );
			if ( ! is_email( $email ) ) {
				$errors['mail_from_email'] = __( 'Please enter a valid e-mail address or leave the field empty.', 'affiliate-captain' );
				$out['mail_from_email']    = (string) $old( 'mail_from_email' );
			} else {
				$out['mail_from_email'] = $email;
			}
		}
		// Only a hash of the monitor token is stored; the form field stays empty and an empty field
		// keeps the current token ("Remove token" clears it).
		$out['monitor_token'] = (string) $old( 'monitor_token' );
		if ( ! empty( $in['monitor_token_clear'] ) ) {
			$out['monitor_token'] = '';
		} elseif ( isset( $in['monitor_token'] ) && '' !== trim( (string) $in['monitor_token'] ) ) {
			$token = trim( (string) $in['monitor_token'] );
			if ( ! preg_match( '/^[A-Za-z0-9]{20,64}$/', $token ) ) {
				$errors['monitor_token'] = __( 'The token needs 20 to 64 letters and digits (no spaces or special characters). The previous token stays valid.', 'affiliate-captain' );
			} else {
				$out['monitor_token'] = self::monitor_token_hash( $token );
			}
		}
	}

	/**
	 * Why a page ID cannot be chosen ('' = it can): the page must exist and be a page that is
	 * published, private or a draft (the wizard creates the terms as a draft); trashed pages and
	 * other post types are refused (P1-12).
	 *
	 * @param int $id Page ID.
	 * @return string
	 */
	public static function page_problem( $id ) {
		$post = function_exists( 'get_post' ) ? get_post( (int) $id ) : null;
		if ( ! is_object( $post ) ) {
			return __( 'This page does not exist on this site. Please choose another page.', 'affiliate-captain' );
		}
		$type   = isset( $post->post_type ) ? (string) $post->post_type : 'page';
		$status = function_exists( 'get_post_status' ) ? (string) get_post_status( $post ) : ( isset( $post->post_status ) ? (string) $post->post_status : '' );
		if ( 'page' !== $type || ! in_array( $status, array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
			return __( 'Please choose a published page (or a draft that you publish later), not a trashed page or another kind of content.', 'affiliate-captain' );
		}
		return '';
	}

	/** HTML allowed in the texts of the application checkboxes: links only. */
	const CONSENT_HTML = array(
		'a' => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
	);

	/**
	 * Sanitize: wording of the checkboxes of the application form (SET-AC-18).
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 */
	private static function sanitize_consent_fields( array $in, array &$out, array &$errors, callable $old ) {
		$out['consent_terms_label'] = '';
		if ( isset( $in['consent_terms_label'] ) && '' !== trim( (string) $in['consent_terms_label'] ) ) {
			$label = Db::cut( trim( sanitize_text_field( (string) $in['consent_terms_label'] ) ), 500 );
			if ( false === strpos( $label, '{terms}' ) ) {
				$errors['consent_terms_label'] = __( 'Please keep the placeholder {terms} for the link to the terms, or leave the field empty for the built-in text.', 'affiliate-captain' );
				$out['consent_terms_label']    = (string) $old( 'consent_terms_label' );
			} else {
				$out['consent_terms_label'] = $label;
			}
		}
		foreach ( array( 'consent_extra_1', 'consent_extra_2', 'consent_extra_3' ) as $key ) {
			$text        = isset( $in[ $key ] ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_kses( (string) $in[ $key ], self::CONSENT_HTML ) ) ) : '';
			$out[ $key ] = Db::cut( $text, 1000 );
		}
	}

	/** Maximum length of a per-language text in characters (they are autoloaded with the settings, P6-09). */
	const I18N_MAX = 20000;

	/** Maximum length of a per-language document note (as the note of the site language). */
	const NOTE_MAX = 1000;

	/**
	 * Sanitize a per-language text (SET-AC-17): form input (locale => text) or the stored JSON
	 * (import, WP-CLI). Only installed languages other than the site language; empty texts are
	 * dropped (the text of the site language is used for them; for document notes the built-in text
	 * of that language). Texts longer than I18N_MAX (notes: NOTE_MAX) characters are rejected at the
	 * field. Stored as JSON ('' = none).
	 * A field that was not sent keeps its stored texts, and on the form stored texts of a language
	 * that is no longer installed stay unless they are sent empty (P1-16).
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 * @param string   $key    Setting key.
	 */
	private static function sanitize_i18n( array $in, array &$out, array &$errors, callable $old, $key ) {
		$out[ $key ] = (string) $old( $key );
		if ( ! isset( $in[ $key ] ) ) {
			return;
		}
		$raw  = $in[ $key ];
		$form = is_array( $raw ); // The form sends one field per language; a file or WP-CLI the whole JSON.
		if ( is_string( $raw ) ) {
			$raw = '' === trim( $raw ) ? array() : json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			$errors[ $key ] = __( 'Not understood: expected one text per language.', 'affiliate-captain' );
			$out[ $key ]    = (string) $old( $key );
			return;
		}
		$base      = (string) SettingsSchema::field( $key )['base'];
		$installed = Locale::installed();
		$site      = Locale::site();
		$stored    = json_decode( (string) $old( $key ), true );
		$stored    = is_array( $stored ) ? $stored : array();
		$texts     = array();
		$unknown   = array();
		$too_long  = array();
		$limit     = 0 === strpos( $base, 'note_' ) ? self::NOTE_MAX : self::I18N_MAX;
		foreach ( $form ? $stored : array() as $locale => $text ) {
			// Texts of languages that are not installed (any more) are kept: no field sends them.
			if ( ! isset( $installed[ $locale ] ) && (string) $locale !== $site && ! array_key_exists( $locale, $raw ) && is_scalar( $text ) && '' !== trim( (string) $text ) ) {
				$texts[ (string) $locale ] = (string) $text;
			}
		}
		foreach ( $raw as $locale => $text ) {
			$locale = (string) $locale;
			$text   = is_scalar( $text ) ? trim( (string) $text ) : '';
			if ( '' === $text || $locale === $site ) {
				continue;
			}
			if ( ! isset( $installed[ $locale ] ) && ! isset( $stored[ $locale ] ) ) {
				$unknown[] = $locale;
				continue;
			}
			if ( 'promotion_guidelines' === $base ) {
				$text = wp_kses_post( $text );
			} elseif ( 0 === strpos( $base, 'note_' ) ) {
				$text = trim( sanitize_textarea_field( $text ) ); // Like the note of the site language.
			} else {
				$text = sanitize_text_field( $text );
			}
			if ( function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) > $limit : strlen( $text ) > $limit ) {
				$too_long[] = $locale;
				continue;
			}
			$texts[ $locale ] = $text;
		}
		if ( $unknown ) {
			/* translators: %s: language codes */
			$errors[ $key ] = sprintf( __( 'These languages are not installed on this site: %s.', 'affiliate-captain' ), implode( ', ', array_slice( array_map( 'sanitize_text_field', $unknown ), 0, 5 ) ) );
			$out[ $key ]    = (string) $old( $key );
			return;
		}
		if ( $too_long ) {
			// The texts are part of the autoloaded settings (read on every request, P6-09).
			/* translators: 1: maximum number of characters, 2: language codes */
			$errors[ $key ] = sprintf( __( 'Please shorten the text to at most %1$s characters (%2$s).', 'affiliate-captain' ), number_format_i18n( $limit ), implode( ', ', $too_long ) );
			$out[ $key ]    = (string) $old( $key );
			return;
		}
		ksort( $texts );
		$out[ $key ] = $texts ? (string) wp_json_encode( $texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
	}

	/**
	 * Texts of a per-language setting (locale => text).
	 *
	 * @param string $key Setting key of type i18n (e.g. default_disclosure_i18n).
	 * @return array
	 */
	public static function texts( $key ) {
		$map = json_decode( (string) self::get( $key ), true );
		return is_array( $map ) ? $map : array();
	}

	/**
	 * A text setting in a language (SET-AC-17): the text stored for that language, otherwise the
	 * text of the site language (default_disclosure, promotion_guidelines). The filter
	 * wpac_localized_setting can change it.
	 *
	 * @param string      $key      Base key (default_disclosure, promotion_guidelines, note_*).
	 * @param string|null $locale   Locale (null = the language texts are written in right now).
	 * @param bool        $fallback Use the text of the site language for a language without its own
	 *                              text; false: '' then (document notes: the built-in text of that
	 *                              language applies, P3-11).
	 * @return string
	 */
	public static function localized( $key, $locale = null, $fallback = true ) {
		$locale = null === $locale ? Locale::current() : (string) $locale;
		$value  = $fallback || Locale::site() === $locale ? (string) self::get( $key ) : '';
		$texts  = SettingsSchema::field( $key . '_i18n' ) ? self::texts( $key . '_i18n' ) : array();
		if ( isset( $texts[ $locale ] ) && '' !== trim( (string) $texts[ $locale ] ) ) {
			$value = (string) $texts[ $locale ];
		}
		/**
		 * A text setting in a language (SET-AC-17).
		 *
		 * @param string $value  Text (of that language, else of the site language).
		 * @param string $key    Setting key.
		 * @param string $locale Locale.
		 */
		return function_exists( 'apply_filters' ) ? (string) apply_filters( 'wpac_localized_setting', $value, (string) $key, $locale ) : $value;
	}

	/**
	 * Sanitize: company details for credit notes, VAT rate, number prefixes and the SEPA account.
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 * @param array    $d      Defaults.
	 */
	private static function sanitize_billing_fields( array $in, array &$out, array &$errors, callable $old, array $d ) {
		$out['debtor_name'] = isset( $in['debtor_name'] ) ? sanitize_text_field( (string) $in['debtor_name'] ) : '';
		$out['vat_rate']    = $d['vat_rate'];
		if ( isset( $in['vat_rate'] ) && '' === trim( (string) $in['vat_rate'] ) ) {
			// Not set yet (new installation outside Germany, neutral country profile, P3-03): credit
			// notes with domestic VAT are held back until a rate is entered.
			$out['vat_rate'] = '';
		} elseif ( isset( $in['vat_rate'] ) ) {
			$vat = self::parse_percent( $in['vat_rate'] );
			if ( null === $vat || (float) $vat < 0 || (float) $vat >= 100 ) {
				$errors['vat_rate'] = __( 'Please enter a percentage between 0 and 99 (e.g. 19 or 7,7).', 'affiliate-captain' );
				$out['vat_rate']    = (string) $old( 'vat_rate' );
			} else {
				$out['vat_rate'] = $vat;
			}
		}
		$out['operator_address']    = isset( $in['operator_address'] ) ? sanitize_textarea_field( (string) $in['operator_address'] ) : '';
		$out['operator_vat_id']     = isset( $in['operator_vat_id'] ) ? strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $in['operator_vat_id'] ) ) : '';
		$out['operator_tax_number'] = isset( $in['operator_tax_number'] ) ? sanitize_text_field( (string) $in['operator_tax_number'] ) : '';
		$out['einvoice_mail']       = self::choice( $in, 'einvoice_mail', SettingsSchema::field( 'einvoice_mail' )['options'], $d, $errors, $old );
		$out['einvoice_buyer_reference'] = isset( $in['einvoice_buyer_reference'] ) ? substr( trim( sanitize_text_field( (string) $in['einvoice_buyer_reference'] ) ), 0, 100 ) : '';
		self::sanitize_country_fields( $in, $out, $errors, $old );
		foreach ( array( 'credit_prefix', 'storno_prefix', 'correction_prefix' ) as $k ) {
			$out[ $k ] = $d[ $k ];
			if ( ! isset( $in[ $k ] ) ) {
				continue;
			}
			$prefix = strtoupper( trim( (string) $in[ $k ] ) );
			if ( ! preg_match( '/^[A-Z0-9]{1,8}$/', $prefix ) ) {
				$errors[ $k ] = __( 'Please enter 1 to 8 letters or digits (e.g. GS).', 'affiliate-captain' );
				$out[ $k ]    = (string) $old( $k );
			} else {
				$out[ $k ] = $prefix;
			}
		}
		// Credit notes, cancellations and correction credit notes each have their own sequence:
		// the same prefix would give two documents with the same number (§ 14 UStG, R12-K7).
		$prefix_keys = array( 'credit_prefix', 'storno_prefix', 'correction_prefix' );
		$counts      = array_count_values( array_map( 'strval', array_intersect_key( $out, array_flip( $prefix_keys ) ) ) );
		if ( max( $counts ) > 1 ) {
			foreach ( $prefix_keys as $k ) {
				if ( $counts[ (string) $out[ $k ] ] > 1 && ! isset( $errors[ $k ] ) ) {
					$errors[ $k ] = __( 'The prefixes of credit notes, cancellations and correction credit notes must be different from each other – otherwise two documents get the same number.', 'affiliate-captain' );
				}
			}
			foreach ( $prefix_keys as $k ) {
				$out[ $k ] = (string) $old( $k ); // Keep the stored prefixes.
			}
		}
		// SET-AC-15: a changed start number must lie above the highest number issued this year
		// (it can only be raised; issued numbers are never used twice). Unchanged: nothing to check.
		foreach ( Sequence::RANGES as $range ) {
			$k = $range . '_start';
			if ( ! isset( $in[ $k ] ) || isset( $errors[ $k ] ) || (int) $out[ $k ] === (int) $old( $k ) ) {
				continue;
			}
			$year    = (int) wp_date( 'Y' );
			$highest = Sequence::current( $range, $year );
			if ( (int) $out[ $k ] <= $highest ) {
				$errors[ $k ] = sprintf(
					/* translators: 1: highest number issued so far (e.g. GS-2026-000437), 2: smallest allowed start number */
					__( 'The start number can only be raised: the numbers up to %1$s are already issued or skipped, so please enter at least %2$d.', 'affiliate-captain' ),
					Sequence::format( (string) $old( $range . '_prefix' ), $year, $highest, (int) $old( $range . '_digits' ) ),
					$highest + 1
				);
				$out[ $k ]    = (int) $old( $k );
			}
		}
		$out['remittance_prefix'] = isset( $in['remittance_prefix'] ) ? sanitize_text_field( (string) $in['remittance_prefix'] ) : $d['remittance_prefix'];
		$out['debtor_bic']        = '';
		if ( isset( $in['debtor_bic'] ) && '' !== trim( (string) $in['debtor_bic'] ) ) {
			$bic = strtoupper( preg_replace( '/\s+/', '', (string) $in['debtor_bic'] ) );
			if ( ! preg_match( '/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic ) ) {
				$errors['debtor_bic'] = __( 'This BIC is not valid (8 or 11 characters, e.g. COBADEFFXXX). Leave the field empty if you do not know it.', 'affiliate-captain' );
				$out['debtor_bic']    = (string) $old( 'debtor_bic' );
			} else {
				$out['debtor_bic'] = $bic;
			}
		}
		$iban               = isset( $in['debtor_iban'] ) ? Iban::normalize( (string) $in['debtor_iban'] ) : '';
		$out['debtor_iban'] = $iban;
		if ( '' !== $iban && ! Iban::is_valid( $iban ) ) {
			$errors['debtor_iban'] = '' !== (string) self::get( 'debtor_iban' )
				? __( 'This IBAN is not valid (check digits). The previous IBAN is still used.', 'affiliate-captain' )
				: __( 'This IBAN is not valid (check digits).', 'affiliate-captain' );
			$out['debtor_iban']    = (string) self::get( 'debtor_iban' );
		}
	}

	/**
	 * Sanitize: small business limits and document notes (SET-AC-04 b, c). Not posted (another tab):
	 * the stored value.
	 *
	 * @param array    $in     Raw input.
	 * @param array    $out    Sanitized settings so far (extended).
	 * @param array    $errors Rejected fields (extended).
	 * @param callable $old    Stored value of a key.
	 */
	private static function sanitize_country_fields( array $in, array &$out, array &$errors, callable $old ) {
		foreach ( array( 'small_business_limit_previous', 'small_business_limit_current' ) as $k ) {
			$out[ $k ] = (string) $old( $k );
			if ( ! isset( $in[ $k ] ) ) {
				continue;
			}
			if ( '' === trim( (string) $in[ $k ] ) ) {
				$out[ $k ] = ''; // Empty = no check.
				continue;
			}
			$problem = '';
			$amount  = self::parse_amount( $in[ $k ], self::small_business_currency( $out['currency'] ), $problem );
			if ( null === $amount || (float) $amount <= 0 ) {
				$errors[ $k ] = 'ambiguous' === $problem ? self::ambiguous_amount() : __( 'Please enter an amount (e.g. 25000) or leave the field empty (no check).', 'affiliate-captain' );
			} else {
				$out[ $k ] = $amount;
			}
		}
		foreach ( array( 'note_self_billing', 'note_reverse_charge', 'note_small_business', 'note_private_person' ) as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) ? Db::cut( trim( sanitize_textarea_field( (string) $in[ $k ] ) ), 1000 ) : (string) $old( $k );
		}
	}

	/**
	 * Convert an amount in minor units to another currency (program currency change): with the
	 * rate of the old currency in the new rates (1 OLD = x NEW), or of the new currency in the old
	 * rates (1 NEW = x OLD); without a rate the shown value is kept (50.00 EUR → 50 JPY).
	 *
	 * @param int    $minor     Amount in minor units of $from.
	 * @param string $from      Old currency.
	 * @param string $to        New currency.
	 * @param array  $old_rates Rates relative to $from (Fx::parse()).
	 * @param array  $new_rates Rates relative to $to.
	 * @return array [ minor units of $to, 'same'|'rate'|'scaled' ]
	 */
	public static function convert_minor( $minor, $from, $to, array $old_rates, array $new_rates ) {
		$from = strtoupper( (string) $from );
		$to   = strtoupper( (string) $to );
		if ( $from === $to ) {
			return array( (int) $minor, 'same' );
		}
		if ( isset( $new_rates[ $from ] ) ) {
			return array( (int) Fx::to_program( (int) $minor, $from, $to, $new_rates ), 'rate' );
		}
		if ( isset( $old_rates[ $to ] ) ) {
			return array( (int) Fx::from_program( (int) $minor, $to, $from, $old_rates ), 'rate' );
		}
		return array( Money::to_minor( Money::to_decimal( (int) $minor, $from ), $to ), 'scaled' );
	}

	/**
	 * Exchange rates relative to a new program currency, from rates relative to the old one
	 * (possible when they contain the new currency): 1 X = r_X / r_NEW NEW, 1 OLD = 1 / r_NEW NEW.
	 *
	 * @param array  $rates Rates relative to $old (currency => decimal string).
	 * @param string $old   Old program currency.
	 * @param string $new   New program currency.
	 * @return array|null Null when the new currency has no rate.
	 */
	public static function rebase_rates( array $rates, $old, $new ) {
		$old = strtoupper( (string) $old );
		$new = strtoupper( (string) $new );
		if ( empty( $rates[ $new ] ) || (float) $rates[ $new ] <= 0 ) {
			return null;
		}
		$base = (float) $rates[ $new ];
		$fmt  = static function ( $value ) {
			// 12 significant digits (R12-N2: no rounding to 6 decimals, small rates keep their value).
			$dec  = $value > 0 ? (int) max( 0, min( 18, 11 - (int) floor( log10( $value ) ) ) ) : 6;
			$text = rtrim( rtrim( sprintf( '%.' . $dec . 'F', $value ), '0' ), '.' );
			return '0' === $text || '' === $text ? '0.000001' : $text;
		};
		$out = array( $old => $fmt( 1 / $base ) );
		foreach ( $rates as $cur => $rate ) {
			if ( $cur !== $new && $cur !== $old ) {
				$out[ $cur ] = $fmt( (float) $rate / $base );
			}
		}
		return $out;
	}

	/**
	 * Parse a percentage as typed by people: "15", "15 %", "15,5", "15.5%".
	 *
	 * @param mixed $raw Input.
	 * @return string|null Normalized decimal or null.
	 */
	public static function parse_percent( $raw ) {
		$value = trim( str_replace( array( '%', "\u{00A0}", "\u{202F}" ), array( '', ' ', ' ' ), (string) $raw ) );
		return Money::normalize_decimal( $value );
	}

	/**
	 * Parse an amount as typed by people: "25", "25 €", "€ 25,50", "1.000,00 EUR", "1,000.00",
	 * "1.000.000". See Money::parse_amount(): unambiguous thousands groups are recognized, a lone
	 * group ("1.000") is refused as ambiguous, and for currencies with three decimals (KWD …)
	 * "5.000" means 5 – the way the value is shown in the form.
	 *
	 * @param mixed       $raw      Input.
	 * @param string      $currency Currency of the amount ('' = unknown).
	 * @param string|null $problem  Set to '' (fine), 'invalid' or 'ambiguous'.
	 * @return string|null Normalized decimal or null.
	 */
	public static function parse_amount( $raw, $currency = '', &$problem = null ) {
		return Money::parse_amount( (string) $raw, (string) $currency, $problem );
	}

	/**
	 * Error for an amount with a lone thousands group ("1.000", "12,345"), see parse_amount().
	 *
	 * @return string
	 */
	private static function ambiguous_amount() {
		/* translators: 1: example without grouping (1000), 2: the same amount with grouping and decimals in the site's number format (e.g. 1,000.00) */
		return sprintf( __( 'The amount is ambiguous (thousands separator or decimal places?). Please write it as %1$s or %2$s.', 'affiliate-captain' ), '1000', number_format_i18n( 1000, 2 ) );
	}

	/**
	 * Countries the operator can choose (ISO 3166-1 alpha-2 => name): all countries (SET-AC-04 d).
	 * Names come from WooCommerce, else from PHP intl, else from the plugin's own (translated) list,
	 * else in English; sorted by the reader's language ("Österreich" before "Polen", not after
	 * "Zypern").
	 *
	 * @return array
	 */
	public static function countries() {
		$own   = array_merge( CountryProfiles::ISO_COUNTRIES, self::country_names() );
		$names = array();
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && is_object( WC()->countries ) ) {
			$names = (array) WC()->countries->get_countries();
		}
		$locale = function_exists( 'get_user_locale' ) ? get_user_locale() : 'en_US';
		$out    = array();
		foreach ( $own as $code => $fallback ) {
			$name = isset( $names[ $code ] ) ? html_entity_decode( (string) $names[ $code ], ENT_QUOTES, 'UTF-8' ) : '';
			if ( '' === $name && class_exists( '\Locale' ) ) {
				$name = (string) \Locale::getDisplayRegion( 'und-' . $code, $locale );
			}
			$out[ $code ] = '' !== $name && $name !== $code ? $name : $fallback;
		}
		return self::sort_names( $out, $locale );
	}

	/**
	 * Sort names for display in a language: with intl's Collator, else by the name without
	 * accents (byte order would put every "Ö…" after "Z…").
	 *
	 * @param array  $names  Key => name.
	 * @param string $locale Locale.
	 * @return array
	 */
	public static function sort_names( array $names, $locale = 'en_US' ) {
		if ( class_exists( '\Collator' ) ) {
			$collator = new \Collator( (string) $locale );
			if ( $collator->asort( $names ) ) {
				return $names;
			}
		}
		$keys = array();
		foreach ( $names as $key => $name ) {
			$plain        = function_exists( 'remove_accents' ) ? remove_accents( (string) $name ) : strtr(
				(string) $name,
				array(
					'Ä' => 'A',
					'Ö' => 'O',
					'Ü' => 'U',
					'ä' => 'a',
					'ö' => 'o',
					'ü' => 'u',
					'ß' => 'ss',
					'É' => 'E',
					'é' => 'e',
					'È' => 'E',
					'è' => 'e',
					'Í' => 'I',
					'í' => 'i',
					'Č' => 'C',
					'č' => 'c',
					'Š' => 'S',
					'š' => 's',
					'Ž' => 'Z',
					'ž' => 'z',
					'Å' => 'A',
					'å' => 'a',
					'Ø' => 'O',
					'ø' => 'o',
					'Ñ' => 'N',
					'ñ' => 'n',
					'Ç' => 'C',
					'ç' => 'c',
				)
			);
			$keys[ $key ] = strtolower( $plain );
		}
		uksort(
			$names,
			static function ( $a, $b ) use ( $keys ) {
				return strnatcmp( $keys[ $a ], $keys[ $b ] );
			}
		);
		return $names;
	}

	/**
	 * Own country names (used without WooCommerce and PHP intl).
	 *
	 * @return array
	 */
	private static function country_names() {
		return array(
			'AT' => __( 'Austria', 'affiliate-captain' ),
			'BE' => __( 'Belgium', 'affiliate-captain' ),
			'BG' => __( 'Bulgaria', 'affiliate-captain' ),
			'HR' => __( 'Croatia', 'affiliate-captain' ),
			'CY' => __( 'Cyprus', 'affiliate-captain' ),
			'CZ' => __( 'Czechia', 'affiliate-captain' ),
			'DK' => __( 'Denmark', 'affiliate-captain' ),
			'EE' => __( 'Estonia', 'affiliate-captain' ),
			'FI' => __( 'Finland', 'affiliate-captain' ),
			'FR' => __( 'France', 'affiliate-captain' ),
			'DE' => __( 'Germany', 'affiliate-captain' ),
			'GR' => __( 'Greece', 'affiliate-captain' ),
			'HU' => __( 'Hungary', 'affiliate-captain' ),
			'IE' => __( 'Ireland', 'affiliate-captain' ),
			'IT' => __( 'Italy', 'affiliate-captain' ),
			'LV' => __( 'Latvia', 'affiliate-captain' ),
			'LT' => __( 'Lithuania', 'affiliate-captain' ),
			'LU' => __( 'Luxembourg', 'affiliate-captain' ),
			'MT' => __( 'Malta', 'affiliate-captain' ),
			'NL' => __( 'Netherlands', 'affiliate-captain' ),
			'PL' => __( 'Poland', 'affiliate-captain' ),
			'PT' => __( 'Portugal', 'affiliate-captain' ),
			'RO' => __( 'Romania', 'affiliate-captain' ),
			'SK' => __( 'Slovakia', 'affiliate-captain' ),
			'SI' => __( 'Slovenia', 'affiliate-captain' ),
			'ES' => __( 'Spain', 'affiliate-captain' ),
			'SE' => __( 'Sweden', 'affiliate-captain' ),
			'CH' => __( 'Switzerland', 'affiliate-captain' ),
			'LI' => __( 'Liechtenstein', 'affiliate-captain' ),
			'NO' => __( 'Norway', 'affiliate-captain' ),
			'IS' => __( 'Iceland', 'affiliate-captain' ),
			'GB' => __( 'United Kingdom', 'affiliate-captain' ),
			'US' => __( 'United States', 'affiliate-captain' ),
			'CA' => __( 'Canada', 'affiliate-captain' ),
			'AU' => __( 'Australia', 'affiliate-captain' ),
			'NZ' => __( 'New Zealand', 'affiliate-captain' ),
		);
	}

	/**
	 * Settings of a new installation: the defaults with the shop's currency and country from
	 * WooCommerce (outside Germany without a VAT rate), the disclosure note in the site language
	 * and the recommended fraud thresholds. The matching country profile is proposed on the
	 * settings page, never applied silently (S8).
	 *
	 * @return array
	 */
	public static function initial() {
		$values = self::defaults();
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$currency = strtoupper( (string) get_woocommerce_currency() );
			if ( preg_match( '/^[A-Z]{3}$/', $currency ) ) {
				$values['currency'] = $currency;
			}
		}
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && is_object( WC()->countries ) && method_exists( WC()->countries, 'get_base_country' ) ) {
			$country = strtoupper( (string) WC()->countries->get_base_country() );
			if ( isset( CountryProfiles::ISO_COUNTRIES[ $country ] ) ) {
				$values['operator_country'] = $country;
			}
		}
		if ( 'DE' !== $values['operator_country'] ) {
			// P3-03: no German VAT rate outside Germany. The country profile is proposed on the
			// settings page (SET-AC-03); until a rate is set, credit notes with VAT are held back.
			$values['vat_rate'] = '';
		}
		list( $values['small_business_limit_previous'], $values['small_business_limit_current'] ) = self::legacy_small_business( (string) $values['operator_country'], (string) $values['currency'] );
		$values['default_disclosure'] = __( 'Advertisement', 'affiliate-captain' );
		return array_merge( $values, self::recommended_fraud( (string) $values['currency'] ) );
	}

	/**
	 * Pick an allowed choice.
	 *
	 * @param array  $in      Input.
	 * @param string $key     Key.
	 * @param array  $allowed Allowed.
	 * @param array  $d       Defaults.
	 * @return string
	 */
	private static function choice( array $in, $key, array $allowed, array $d, &$errors = null, $old = null ) {
		if ( ! isset( $in[ $key ] ) ) {
			return $d[ $key ];
		}
		if ( in_array( $in[ $key ], $allowed, true ) ) {
			return $in[ $key ];
		}
		// A sent but unknown value is never replaced silently (P1-03): the stored value stays.
		if ( is_array( $errors ) ) {
			/* translators: %s: allowed values */
			$errors[ $key ] = sprintf( __( 'Not a valid choice. Allowed: %s', 'affiliate-captain' ), implode( ', ', $allowed ) );
		}
		$keep = is_callable( $old ) ? $old( $key ) : $d[ $key ];
		return in_array( $keep, $allowed, true ) ? $keep : $d[ $key ];
	}

	/**
	 * Reset the in-memory cache (tests, site switch on multisite).
	 */
	public static function flush_cache() {
		self::$cache = null;
	}
}
