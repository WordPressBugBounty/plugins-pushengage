<?php

namespace Pushengage\Includes;

use Pushengage\Integrations\Helpers as IntegrationHelpers;
use Pushengage\Utils\Options;
use Pushengage\Utils\RecommendedPlugins;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * State for the LedgerPort for WooCommerce promo card.
 *
 * @since 4.3.1
 */
class LedgerPortPromo {

	/**
	 * Option holding the time the promo was dismissed.
	 *
	 * @var string
	 */
	const OPTION_DISMISSED = 'pushengage_ledgerport_promo_dismissed';

	/**
	 * Transient held while an install runs, so a second request (another tab,
	 * or a retry after a proxy timeout) cannot start one over the first.
	 *
	 * @var string
	 */
	const INSTALL_LOCK = 'pushengage_ledgerport_installing';

	/**
	 * Seconds the install lock lives when a request dies before releasing it.
	 *
	 * @var int
	 */
	const INSTALL_LOCK_TTL = 120;

	/**
	 * The PHP and WordPress versions LedgerPort requires (its plugin header).
	 *
	 * @var string
	 */
	const MIN_PHP_VERSION = '8.0';
	const MIN_WP_VERSION  = '6.0';

	/**
	 * Whether this site meets LedgerPort's PHP and WordPress requirements.
	 *
	 * Below either one WordPress refuses to activate the plugin.
	 *
	 * @return bool
	 */
	public static function is_supported() {
		return version_compare( PHP_VERSION, self::MIN_PHP_VERSION, '>=' )
			&& version_compare( get_bloginfo( 'version' ), self::MIN_WP_VERSION, '>=' );
	}

	/**
	 * Whether the promo applies to this site: it is connected to PushEngage,
	 * runs WooCommerce, can run LedgerPort, and does not already run it.
	 *
	 * @return bool
	 */
	public static function is_eligible() {
		return Options::has_credentials() && self::meets_site_requirements();
	}

	/**
	 * Everything is_eligible() asks for except the PushEngage connection.
	 *
	 * The dashboard payload uses this on its own: a site can connect without
	 * a page reload, so the dashboard checks the connection from its session.
	 *
	 * @return bool
	 */
	private static function meets_site_requirements() {
		return IntegrationHelpers::is_woocommerce_active()
			&& self::is_supported()
			&& ! self::is_ledgerport_active();
	}

	/**
	 * Whether LedgerPort is active on this site or across the network.
	 *
	 * Uses core is_plugin_active(), which also covers network activation.
	 *
	 * @return bool
	 */
	public static function is_ledgerport_active() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( RecommendedPlugins::LEDGERPORT_URL );
	}

	/**
	 * The LedgerPort setup wizard URL from a RecommendedPlugins addon entry.
	 *
	 * @param array|null $addon The 'ledgerport' entry of get_addons().
	 * @return string Empty when the entry has no settings URL.
	 */
	public static function get_setup_url( $addon ) {
		return isset( $addon['settings'] ) ? (string) $addon['settings'] : '';
	}

	/**
	 * Whether the current user may install and activate LedgerPort.
	 *
	 * Mirrors the two capabilities RecommendedPlugins::install() demands.
	 *
	 * @return bool
	 */
	public static function can_install() {
		return current_user_can( 'install_plugins' ) && current_user_can( 'activate_plugins' );
	}

	/**
	 * Payload localized to the dashboard.
	 *
	 * @return array
	 */
	public static function get_payload() {
		$addon = RecommendedPlugins::get_addon( 'ledgerport' );

		return array(
			'show'       => self::meets_site_requirements() && empty( get_option( self::OPTION_DISMISSED ) ),
			'installed'  => ! empty( $addon['installed'] ),
			'canInstall' => self::can_install(),
			'setupUrl'   => self::get_setup_url( $addon ),
		);
	}
}
