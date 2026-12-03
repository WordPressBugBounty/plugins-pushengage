<?php

namespace Pushengage\Integrations\WooCommerce\Whatsapp\CartAbandonment;

use Pushengage\Utils\Options;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WhatsApp opt-in checkbox for cart-abandonment reminders.
 *
 * How the flow works:
 *  1. When the cart-abandonment WhatsApp campaign is on, checkout shows a
 *     "Send me WhatsApp reminders about my cart" checkbox. The merchant
 *     chooses whether it starts ticked (the default) in the campaign settings.
 *  2. The cart-abandonment tracking script sends the checkbox state with the
 *     other checkout fields; it is kept in the WooCommerce session and saved
 *     with the abandoned cart (`whatsapp_optin` in `cart_contents`).
 *  3. The abandoned-cart cron sends reminders only for carts whose customer
 *     left the box ticked. Carts saved without a choice (for example before
 *     this version, or when the script did not run) get no reminder.
 *
 * Why: anyone can type any phone number at checkout, including guests, so
 * without an explicit choice the merchant's WhatsApp sender could be made to
 * message people who never asked for it. The opt-in does not prove the number
 * belongs to the person who ticked it; WhatsappRateLimiter caps how many
 * messages a number can receive regardless.
 *
 * Classic checkout gets a regular checkbox after the billing fields. Block
 * checkout gets a WooCommerce additional checkout field (WooCommerce 8.9+).
 *
 * @since 4.3.2
 */
class CheckoutOptin {

	/**
	 * Additional checkout field id (block checkout). Also the base of the
	 * classic checkbox name/id.
	 *
	 * @since 4.3.2
	 */
	const FIELD_ID = 'pushengage/whatsapp-optin';

	/**
	 * Classic checkout field name and id.
	 *
	 * @since 4.3.2
	 */
	const CLASSIC_FIELD_NAME = 'pushengage_whatsapp_optin';

	/**
	 * Request parameter the tracking script posts the checkbox state in.
	 *
	 * @since 4.3.2
	 */
	const REQUEST_KEY = 'whatsapp_optin';

	/**
	 * WooCommerce session key holding the customer's choice ('1' or '0').
	 *
	 * @since 4.3.2
	 */
	const SESSION_KEY = 'pushengage_whatsapp_optin';

	/**
	 * Key the choice is saved under in an abandoned cart's `cart_contents`.
	 *
	 * @since 4.3.2
	 */
	const CART_KEY = 'whatsapp_optin';

	/**
	 * The single instance of the class.
	 *
	 * @since 4.3.2
	 * @var CheckoutOptin|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @since 4.3.2
	 * @return CheckoutOptin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register the checkbox on both checkouts.
	 *
	 * Only constructed by CartAbandonmentTracker, which runs only while the
	 * cart-abandonment campaign is on, so stores without the campaign never
	 * see the checkbox.
	 *
	 * @since 4.3.2
	 */
	private function __construct() {
		// Classic checkout: right after the billing fields, where the phone number is.
		add_action( 'woocommerce_after_checkout_billing_form', array( $this, 'render_classic_checkbox' ) );

		// Block checkout: additional checkout fields must be registered on woocommerce_init.
		if ( did_action( 'woocommerce_init' ) ) {
			$this->register_block_field();
		} else {
			add_action( 'woocommerce_init', array( $this, 'register_block_field' ) );
		}
	}

	/**
	 * Whether the merchant wants the checkbox ticked when checkout loads.
	 * Defaults to true when the setting has never been saved.
	 *
	 * @since 4.3.2
	 *
	 * @return bool
	 */
	public static function is_checked_by_default() {
		$campaign = Options::get_whatsapp_automation_campaign( 'cart_abandoned' );
		if ( ! isset( $campaign['customerConfig']['optinCheckedByDefault'] ) ) {
			return true;
		}
		return (bool) $campaign['customerConfig']['optinCheckedByDefault'];
	}

	/**
	 * Customer-facing checkbox label.
	 *
	 * @since 4.3.2
	 *
	 * @return string
	 */
	public static function get_label() {
		/**
		 * Filters the label of the WhatsApp opt-in checkbox shown at checkout.
		 *
		 * @since 4.3.2
		 *
		 * @param string $label The checkbox label.
		 */
		return (string) apply_filters(
			'pushengage_whatsapp_cart_optin_label',
			__( 'Send me WhatsApp reminders about my cart', 'pushengage' )
		);
	}

	/**
	 * Whether this WooCommerce can show the checkbox on block checkout.
	 * Additional checkout fields arrived in WooCommerce 8.9.
	 *
	 * @since 4.3.2
	 *
	 * @return bool
	 */
	public static function is_block_checkout_supported() {
		return function_exists( 'woocommerce_register_additional_checkout_field' );
	}

	/**
	 * Whether the store's checkout page uses the block checkout but this
	 * WooCommerce cannot show the checkbox there. No customer can opt in on
	 * such a store, so no cart reminder is sent until WooCommerce is updated
	 * (or the checkout page goes back to the classic shortcode). The campaign
	 * settings warn the merchant about it.
	 *
	 * @since 4.3.2
	 *
	 * @return bool
	 */
	public static function is_missing_on_block_checkout() {
		if ( self::is_block_checkout_supported() || ! function_exists( 'wc_get_page_id' ) || ! function_exists( 'has_block' ) ) {
			return false;
		}

		$checkout_page_id = (int) wc_get_page_id( 'checkout' );
		return $checkout_page_id > 0 && has_block( 'woocommerce/checkout', $checkout_page_id );
	}

	/**
	 * Register the block checkout field.
	 *
	 * Additional checkout fields have no "default" option, so the merchant's
	 * default is applied through WooCommerce's
	 * `woocommerce_get_default_value_for_{field}` filter. It only applies while
	 * the customer has no saved value, so a returning customer keeps their
	 * earlier choice.
	 *
	 * @since 4.3.2
	 *
	 * @return void
	 */
	public function register_block_field() {
		if ( ! self::is_block_checkout_supported() ) {
			// See is_missing_on_block_checkout() for what the merchant is told.
			return;
		}

		woocommerce_register_additional_checkout_field(
			array(
				'id'                         => self::FIELD_ID,
				'label'                      => self::get_label(),
				'optionalLabel'              => self::get_label(),
				'location'                   => 'contact',
				'type'                       => 'checkbox',
				'show_in_order_confirmation' => false,
			)
		);

		add_filter(
			'woocommerce_get_default_value_for_' . self::FIELD_ID,
			function ( $value ) {
				// Return the stored form ('1'/'0'): the checkbox field type
				// converts it with `'1' === $value`, so a boolean would read
				// as unticked.
				if ( null !== $value ) {
					return $value;
				}
				return self::is_checked_by_default() ? '1' : '0';
			}
		);
	}

	/**
	 * Render the classic checkout checkbox.
	 *
	 * Starts from the customer's choice in this session when there is one,
	 * otherwise from the merchant's default.
	 *
	 * @since 4.3.2
	 *
	 * @return void
	 */
	public function render_classic_checkbox() {
		$saved   = self::get_session_choice();
		$checked = null === $saved ? self::is_checked_by_default() : $saved;

		woocommerce_form_field(
			self::CLASSIC_FIELD_NAME,
			array(
				'type'     => 'checkbox',
				'class'    => array( 'form-row-wide', 'pushengage-whatsapp-optin' ),
				'label'    => esc_html( self::get_label() ),
				'required' => false,
			),
			$checked ? 1 : 0
		);
	}

	/**
	 * Store the checkbox state the tracking script sent, if it sent one.
	 *
	 * @since 4.3.2
	 *
	 * @param array $request The request data, usually $_POST.
	 * @return void
	 */
	public static function save_choice_from_request( $request ) {
		if ( ! isset( $request[ self::REQUEST_KEY ] ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$choice = '1' === sanitize_text_field( wp_unslash( (string) $request[ self::REQUEST_KEY ] ) ) ? '1' : '0';
		WC()->session->set( self::SESSION_KEY, $choice );
	}

	/**
	 * The customer's choice in this session.
	 *
	 * @since 4.3.2
	 *
	 * @return bool|null True or false once the customer's checkbox state has
	 *                   been received, null when it never was.
	 */
	public static function get_session_choice() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}

		$choice = WC()->session->get( self::SESSION_KEY );
		if ( null === $choice || '' === $choice ) {
			return null;
		}

		return '1' === (string) $choice;
	}
}
