<?php

namespace Pushengage\Integrations\WooCommerce\Whatsapp;

use Pushengage\Logger;
use Pushengage\Utils\NamedLock;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-phone and store-wide limits for customer WhatsApp messages.
 *
 * Checkout fields decide who receives cart-abandonment and order-status
 * messages, and anyone can type any phone number there. Without a cap, a
 * script could make the merchant's WhatsApp sender message one number again
 * and again (a new browser session is a new cart, and each cart allows up to
 * three reminders). These limits count messages per phone number across all
 * carts and orders, so a number receives at most a few messages a day no
 * matter how many carts or orders point at it.
 *
 * A per-phone limit does not stop a script that types a different number into
 * every new guest session, so cart reminders also have one store-wide daily
 * limit across all numbers. Order messages need a placed order and have none.
 *
 * Counts live in transients for a fixed 24-hour window that starts with the
 * first message to a number. Phone numbers are stored hashed.
 *
 * @since 4.3.2
 */
class WhatsappRateLimiter {

	/**
	 * Cart-abandonment reminders.
	 *
	 * @since 4.3.2
	 */
	const TYPE_CART_ABANDONED = 'cart_abandoned';

	/**
	 * Order-status messages (new order, processing, completed and so on).
	 *
	 * @since 4.3.2
	 */
	const TYPE_ORDER = 'order';

	/**
	 * Default number of messages per phone number per window, by type.
	 *
	 * A real customer gets at most 3 reminders for one cart, so 3 a day across
	 * carts is enough. Order updates are naturally rare; 10 a day leaves room
	 * for a customer with several orders.
	 *
	 * @since 4.3.2
	 *
	 * @var int[]
	 */
	const DEFAULT_LIMITS = array(
		self::TYPE_CART_ABANDONED => 3,
		self::TYPE_ORDER          => 10,
	);

	/**
	 * Default number of messages the whole store sends per window, by type.
	 * Types without an entry have no store-wide limit.
	 *
	 * @since 4.3.2
	 *
	 * @var int[]
	 */
	const DEFAULT_STORE_LIMITS = array(
		self::TYPE_CART_ABANDONED => 500,
	);

	/**
	 * Length of the counting window, in seconds.
	 *
	 * @since 4.3.2
	 */
	const WINDOW = DAY_IN_SECONDS;

	/**
	 * Transient key prefix.
	 *
	 * @since 4.3.2
	 */
	const TRANSIENT_PREFIX = 'pushengage_wa_rl_';

	/**
	 * Get the per-window limit for a message type.
	 *
	 * @since 4.3.2
	 *
	 * @param string $type One of the TYPE_* constants.
	 * @return int Maximum messages per phone number per window. 0 blocks all.
	 */
	public static function get_limit( $type ) {
		$limit = isset( self::DEFAULT_LIMITS[ $type ] ) ? self::DEFAULT_LIMITS[ $type ] : 0;

		/**
		 * Filters how many customer WhatsApp messages of one type a phone
		 * number can receive in 24 hours.
		 *
		 * @since 4.3.2
		 *
		 * @param int    $limit Messages per phone number per 24 hours.
		 * @param string $type  'cart_abandoned' or 'order'.
		 */
		return max( 0, (int) apply_filters( 'pushengage_whatsapp_daily_limit_per_phone', $limit, $type ) );
	}

	/**
	 * Get the store-wide limit for a message type.
	 *
	 * @since 4.3.2
	 *
	 * @param string $type One of the TYPE_* constants.
	 * @return int|null Maximum messages for the whole store per window, 0 to
	 *                  block all, or null when the type has no store-wide limit.
	 */
	public static function get_store_limit( $type ) {
		$limit = isset( self::DEFAULT_STORE_LIMITS[ $type ] ) ? self::DEFAULT_STORE_LIMITS[ $type ] : null;

		/**
		 * Filters how many customer WhatsApp messages of one type the whole
		 * store can send in 24 hours, across all phone numbers.
		 *
		 * @since 4.3.2
		 *
		 * @param int|null $limit Messages per 24 hours. Null means no limit.
		 * @param string   $type  'cart_abandoned' or 'order'.
		 */
		$limit = apply_filters( 'pushengage_whatsapp_daily_limit_store', $limit, $type );

		return null === $limit ? null : max( 0, (int) $limit );
	}

	/**
	 * Take one message slot for the phone number, if the limits allow it.
	 *
	 * The check and the count happen together under a per-number lock, so
	 * parallel requests (several guest orders at once) cannot all pass the
	 * check before any of them is counted. Call release() if the message is
	 * then not sent, so a failed send does not use up the allowance.
	 *
	 * @since 4.3.2
	 *
	 * @param string $phone Recipient phone number.
	 * @param string $type  One of the TYPE_* constants.
	 * @return bool True when a slot was taken and the message may be sent.
	 */
	public static function reserve( $phone, $type ) {
		$phone_key = self::get_key( $phone, $type );
		if ( ! self::take_slot( $phone_key, self::get_limit( $type ) ) ) {
			return false;
		}

		$store_limit = self::get_store_limit( $type );
		if ( null !== $store_limit && ! self::take_slot( self::get_store_key( $type ), $store_limit, true ) ) {
			self::give_back_slot( $phone_key );
			return false;
		}

		return true;
	}

	/**
	 * Count one message against a counter, if its limit allows it.
	 *
	 * @since 4.3.2
	 *
	 * @param string $key            Counter key.
	 * @param int    $limit          Messages per window.
	 * @param bool   $log_when_full  Log once per window when the limit is hit.
	 * @return bool True when the message was counted.
	 */
	private static function take_slot( $key, $limit, $log_when_full = false ) {
		if ( $limit <= 0 ) {
			return false;
		}

		$lock = NamedLock::acquire( $key );
		if ( false === $lock ) {
			// Another request held this counter's lock too long. Skip rather
			// than risk going over the limit.
			return false;
		}

		$state   = self::get_state( $key );
		$allowed = $state['count'] < $limit;
		if ( $allowed ) {
			++$state['count'];
			self::save_state( $key, $state );
		} elseif ( $log_when_full && empty( $state['logged'] ) ) {
			$state['logged'] = 1;
			self::save_state( $key, $state );
			Logger::get_instance()->warning(
				'Store-wide daily limit of ' . $limit . ' WhatsApp messages reached. More messages of this kind are skipped until the 24-hour window ends. The pushengage_whatsapp_daily_limit_store filter changes the limit.',
				array( 'counter' => $key )
			);
		}

		NamedLock::release( $lock );
		return $allowed;
	}

	/**
	 * Give back a slot taken by reserve() when the message was not sent.
	 *
	 * @since 4.3.2
	 *
	 * @param string $phone Recipient phone number.
	 * @param string $type  One of the TYPE_* constants.
	 * @return void
	 */
	public static function release( $phone, $type ) {
		self::give_back_slot( self::get_key( $phone, $type ) );

		if ( null !== self::get_store_limit( $type ) ) {
			self::give_back_slot( self::get_store_key( $type ) );
		}
	}

	/**
	 * Take one message off a counter.
	 *
	 * @since 4.3.2
	 *
	 * @param string $key Counter key.
	 * @return void
	 */
	private static function give_back_slot( $key ) {
		$lock = NamedLock::acquire( $key );
		if ( false === $lock ) {
			// Another request holds the counter. Writing it unlocked could
			// overwrite that request's reservation; keeping the failed send's
			// slot only costs one message for the window.
			return;
		}

		$state = self::get_state( $key );
		if ( $state['count'] > 0 ) {
			--$state['count'];
			self::save_state( $key, $state );
		}
		NamedLock::release( $lock );
	}

	/**
	 * Save a window, keeping its original end; the transient expires with it.
	 *
	 * @since 4.3.2
	 *
	 * @param string                     $key   Counter key.
	 * @param array{count:int,start:int} $state Window to save.
	 * @return void
	 */
	private static function save_state( $key, $state ) {
		$ttl = max( 1, ( $state['start'] + self::WINDOW ) - time() );
		set_transient( $key, $state, $ttl );
	}

	/**
	 * Read the current window of a counter, starting a new one when there is
	 * none or it has ended.
	 *
	 * @since 4.3.2
	 *
	 * @param string $key Counter key.
	 * @return array{count:int,start:int,logged:int}
	 */
	private static function get_state( $key ) {
		$state = get_transient( $key );

		if ( ! is_array( $state ) || ! isset( $state['count'], $state['start'] ) || ( (int) $state['start'] + self::WINDOW ) <= time() ) {
			return array(
				'count'  => 0,
				'start'  => time(),
				'logged' => 0,
			);
		}

		return array(
			'count'  => (int) $state['count'],
			'start'  => (int) $state['start'],
			'logged' => empty( $state['logged'] ) ? 0 : 1,
		);
	}

	/**
	 * Transient key of the store-wide counter for a type.
	 *
	 * @since 4.3.2
	 *
	 * @param string $type One of the TYPE_* constants.
	 * @return string
	 */
	private static function get_store_key( $type ) {
		return self::TRANSIENT_PREFIX . 'store_' . sanitize_key( $type );
	}

	/**
	 * Reduce the ways one WhatsApp account can be written to a single form.
	 *
	 * Mexico and Argentina accept a mobile number with or without an extra
	 * digit after the country code, and Brazil with or without a leading 9
	 * in the local number. Both forms must share one counter, or a number
	 * could receive twice its limit. Only the counter key uses this form; the
	 * message still goes to the number as given.
	 *
	 * @since 4.3.2
	 *
	 * @param string $digits Phone number, digits only.
	 * @return string
	 */
	private static function canonical_digits( $digits ) {
		if ( 13 !== strlen( $digits ) ) {
			return $digits;
		}

		// Mexico: 52 1 + 10 digits. Argentina: 54 9 + 10 digits.
		if ( 0 === strpos( $digits, '521' ) || 0 === strpos( $digits, '549' ) ) {
			return substr( $digits, 0, 2 ) . substr( $digits, 3 );
		}

		// Brazil: 55 + 2-digit area code + 9 + 8 digits.
		if ( 0 === strpos( $digits, '55' ) && '9' === $digits[4] ) {
			return substr( $digits, 0, 4 ) . substr( $digits, 5 );
		}

		return $digits;
	}

	/**
	 * Transient key for a phone number and type. Digits only, so formatting
	 * differences ("+1 555-0100" vs "15550100") count as the same number.
	 *
	 * @since 4.3.2
	 *
	 * @param string $phone Recipient phone number.
	 * @param string $type  One of the TYPE_* constants.
	 * @return string
	 */
	private static function get_key( $phone, $type ) {
		$digits = self::canonical_digits( preg_replace( '/\D/', '', (string) $phone ) );
		return self::TRANSIENT_PREFIX . sanitize_key( $type ) . '_' . md5( $digits );
	}
}
