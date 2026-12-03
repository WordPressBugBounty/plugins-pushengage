<?php

namespace Pushengage\Includes;

use Pushengage\Utils\Options;
use Pushengage\Utils\StringUtils;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Attributes Meta Sync
 *
 * Registers the frontend enqueue hook for syncing mapped user_meta to
 * PushEngage attributes via the Web SDK.
 *
 * @since 4.1.6
 */
class AttributesMetaSync {
	/**
	 * Constructor.
	 *
	 * @since 4.1.6
	 */
	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_attributes_meta_sync_script' ) );
	}

	/**
	 * Enqueue Attributes → user_meta sync script on the frontend.
	 *
	 *
	 * @since 4.1.6
	 * @return void
	 */
	public function enqueue_attributes_meta_sync_script() {
		// Register the attributes meta sync script with SDK dependency.
		wp_register_script(
			'pushengage-attributes-meta-sync',
			PUSHENGAGE_PLUGIN_URL . 'assets/js/attributes-meta-sync.js',
			array( 'pushengage-sdk-init' ),
			PUSHENGAGE_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// Enqueue only on frontend for logged-in users when site is connected.
		if ( is_admin() ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			return;
		}

		if ( ! \Pushengage\Utils\Options::has_credentials() ) {
			return;
		}

		// Localize resolved attributes and identifiers for the JS script.
		$payload = $this->prepare_localized_payload();

		// If no payload, don't enqueue the script.
		if ( empty( $payload ) ) {
			return;
		}

		wp_localize_script( 'pushengage-attributes-meta-sync', 'pushengageAttributesMetaSync', $payload );

		wp_enqueue_script( 'pushengage-attributes-meta-sync' );
	}

	/**
	 * Whether a user meta key may be mapped to a subscriber attribute and
	 * sent to PushEngage.
	 *
	 * Refuses keys that hold credentials or access data, whatever an admin
	 * maps: underscore-prefixed (private) keys, WordPress session tokens,
	 * capabilities and user level, and keys that look like passwords, tokens,
	 * secrets, sessions or API keys.
	 *
	 * A private per-site user option is stored with the table prefix in
	 * front (update_user_option( $id, '_stripe_customer_id' ) saves
	 * `wp__stripe_customer_id`, or `wp_2__stripe_customer_id` on site 2 of a
	 * network), so it no longer starts with an underscore. Those are refused
	 * too, as are this plugin's own subscriber id records.
	 *
	 * @since 4.3.2
	 *
	 * @param string $meta_key The user meta key.
	 * @return bool
	 */
	public static function is_syncable_meta_key( $meta_key ) {
		global $wpdb;

		$meta_key = (string) $meta_key;
		$blocked  = '' === $meta_key
			|| 0 === strpos( $meta_key, '_' )
			|| (bool) preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+_)?_/', $meta_key )
			|| 0 === strpos( $meta_key, SubscriberSync::INDEX_META_PREFIX )
			|| 'pushengage_subscriber_ids' === $meta_key
			|| in_array( $meta_key, array( 'session_tokens', 'default_password_nag', 'community-events-location', $wpdb->prefix . 'capabilities', $wpdb->prefix . 'user_level' ), true )
			|| (bool) preg_match( '/(capabilities|user_level|session|password|passwd|passphrase|token|secret|credential|private_?key|access_?key|api[-_]?key|nonce|jwt|(^|[-_])(pass|pwd|otp|totp|seed)([-_]|$)|(^|[-_])o?auth2?([-_]|$))/i', $meta_key );

		/**
		 * Filters whether a user meta key may be synced as a subscriber attribute.
		 *
		 * @since 4.3.2
		 *
		 * @param bool   $syncable Whether the key may be synced.
		 * @param string $meta_key The user meta key.
		 */
		return (bool) apply_filters( 'pushengage_syncable_user_meta_key', ! $blocked, $meta_key );
	}

	/**
	 * Get Attribute → WP user_meta mapping from site settings.
	 *
	 * @since 4.1.6
	 *
	 * @return array Mapping in the format attribute_key => user_meta_key.
	 */
	private function get_attribute_user_meta_mapping() {
		$settings = Options::get_site_settings();
		$mapping  = array();

		if ( isset( $settings['attribute_user_meta_mapping'] )
			&& is_array( $settings['attribute_user_meta_mapping'] )
		) {
			foreach ( $settings['attribute_user_meta_mapping'] as $attr_key => $meta_key ) {
				$attr_key = trim( sanitize_text_field( (string) $attr_key ) );
				$meta_key = trim( sanitize_text_field( (string) $meta_key ) );

				// Mappings saved before 4.3.2 may name a protected key.
				if ( '' !== $attr_key && self::is_syncable_meta_key( $meta_key ) ) {
					$mapping[ $attr_key ] = $meta_key;
				}
			}
		}

		return $mapping;
	}

	/**
	 * Build raw attributes from current user's meta using mapping.
	 *
	 * Casts values to strings, trims whitespace and skips empty values.
	 *
	 * @since 4.1.6
	 *
	 * @return array
	 */
	private function build_raw_attributes() {
		$attributes = array();
		$user_id    = get_current_user_id();

		if ( empty( $user_id ) ) {
			return $attributes;
		}

		$mapping = $this->get_attribute_user_meta_mapping();
		if ( empty( $mapping ) ) {
			return $attributes;
		}

		foreach ( $mapping as $attribute_key => $meta_key ) {
			$value = get_user_meta( $user_id, $meta_key, true );

			if ( is_array( $value ) ) {
				$value = implode( ',', array_filter( array_map( 'strval', $value ) ) );
			} elseif ( is_object( $value ) ) {
				$value = '';
			} elseif ( null === $value ) {
				$value = '';
			} elseif ( is_bool( $value ) ) {
				$value = $value ? '1' : '0';
			} else {
				$value = (string) $value;
			}

			$value = $this->sanitize_attribute_value( $value );
			if ( '' === $value ) {
				continue;
			}

			// Enforce maximum value length (256 chars).
			$value = StringUtils::substr( $value, 0, 256 );

			$attributes[ $attribute_key ] = $value;
		}

		return $attributes;
	}

	/**
	 * Sanitize a meta value for attribute transmission.
	 *
	 * Casts to string, strips tags, normalizes whitespace and removes
	 * control characters. Returns an empty string if nothing remains.
	 *
	 * @since 4.1.6
	 *
	 * @param string $value Raw value.
	 * @return string Sanitized value.
	 */
	private function sanitize_attribute_value( $value ) {
		$value = (string) $value;
		$value = wp_strip_all_tags( $value, true );
		$value = sanitize_text_field( $value );
		$value = trim( preg_replace( '/\s+/u', ' ', $value ) );

		return $value;
	}

	/**
	 * Prepare localized payload for the frontend script.
	 *
	 * @since 4.1.6
	 *
	 * @return array
	 */
	private function prepare_localized_payload() {
		$attributes = $this->build_raw_attributes();
		$user_id    = get_current_user_id();

		if ( empty( $attributes ) || 0 === $user_id ) {
			return array();
		}

		return array(
			'attributes' => $attributes,
			'userId'     => $user_id,
		);
	}
}
