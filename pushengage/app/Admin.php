<?php
namespace Pushengage;

use Pushengage\Utils\ArrayHelper;
use Pushengage\Utils\Helpers;
use Pushengage\Utils\NonceChecker;
use Pushengage\Utils\Options;
use Pushengage\Integrations\WooCommerce\Woo;
use Pushengage\Includes\PluginFeedback;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin {
	/**
	 * Constructor function to register hooks
	 *
	 * @since 4.0.0
	 */
	public function __construct() {
		if ( is_admin() && current_user_can( 'manage_options' ) ) {
			add_action( 'admin_init', array( $this, 'pushengage_plugin_redirect' ), 9999 );
			add_action( 'admin_enqueue_scripts', array( $this, 'pushengage_hide_admin_notices' ) );
			add_action( 'admin_notices', array( $this, 'pushengage_display_admin_notices' ) );
			add_action( 'admin_notices', array( $this, 'maybe_display_woo_integration_admin_notice' ) );
			add_action( 'admin_notices', array( $this, 'maybe_display_api_key_invalid_notice' ) );
			add_action( 'admin_post_pushengage_reconnect', array( $this, 'reconnect' ) );

			add_action( 'admin_enqueue_scripts', array( $this, 'add_admin_menu_css' ) );

			// WooCommerce integration hooks.
			Woo::init_hooks();

			// Plugin feedback hooks.
			PluginFeedback::get_instance();
		}
	}

	/**
	 * Redirect to onboarding screen after activation
	 *
	 * @since 4.0.0
	 */
	public function pushengage_plugin_redirect() {
		if ( ! get_transient( 'pushengage_activation_redirect' ) ) {
			return;
		}

		delete_transient( 'pushengage_activation_redirect' );

		// Only do this for single site installs.
		if ( is_network_admin() || isset( $_GET['activate-multi'] ) ) {
			return;
		}

		$url      = 'admin.php?page=pushengage';
		$settings = Options::get_site_settings();
		if ( ! isset( $settings['api_key'] ) || empty( $settings['api_key'] ) ) {
			$url .= '#/onboarding';
		}

		wp_safe_redirect( admin_url( $url ) );
		exit;
	}

	/**
	 * Remove all admin notices in pushengage plugin page
	 *
	 * @since 4.0.0
	 *
	 * @return void
	 */
	public function pushengage_hide_admin_notices() {
		$screen = get_current_screen();
		if ( 'toplevel_page_pushengage' === $screen->base ) {
			echo '<style>.update-nag, .updated, .error, .notice, .is-dismissible { display: none !important; }</style>';
		}
	}

	/**
	 * Add Admin Menu CSS
	 *
	 * @since 4.1.5
	 *
	 * @return void
	 */
	public function add_admin_menu_css() {
		wp_enqueue_style( 'pushengage-admin-menu', PUSHENGAGE_PLUGIN_URL . 'assets/css/admin-menu.css', array(), PUSHENGAGE_VERSION );
	}

	/**
	 * Display admin notices if site not connected
	 *
	 * @since 4.0.0
	 *
	 * @return void
	 */
	public function pushengage_display_admin_notices() {
		$screen = get_current_screen();
		// Added filter for site connection notice allowed screens.
		$allowed_screens = apply_filters(
			'pushengage_connection_notice_allowed_screens',
			array(
				'dashboard',
				'plugins',
			)
		);
		// Do not display admin notice on PushEngage Plugin page as we hide
		// the admin notice inside PushEngage Plugin
		if ( 'toplevel_page_pushengage' === $screen->base || ! in_array( $screen->id, $allowed_screens, true ) ) {
			return;
		}

		$settings = Options::get_site_settings();
		$api_key  = ArrayHelper::get( $settings, 'api_key', null );

		if ( ! $api_key ) {
			Pushengage::output_view( 'site-not-connected.php' );
		}

		// The service worker check calls the PushEngage API, which can't
		// succeed while the stored key is rejected.
		if ( Options::has_credentials() && ! Options::get_api_key_invalid_since() ) {
			// 1 means show error and 0 means ignore sw error
			$service_worker_error = 0;
			if ( isset( $settings['service_worker_error'] ) ) {
				$service_worker_error = $settings['service_worker_error'];
			}

			$this->maybe_display_sw_error_notice( $settings['site_id'], $service_worker_error );
		}
	}

	/**
	 * Display a dismissible notice when PushEngage rejects the stored API key.
	 *
	 * Shown on every admin screen except the plugin's own pages, which show the
	 * reconnect modal instead. A dismissal lasts until the key breaks again.
	 *
	 * @since 4.3.0
	 *
	 * @return void
	 */
	public function maybe_display_api_key_invalid_notice() {
		// Dismiss and Reconnect both need manage_options.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'toplevel_page_pushengage' === $screen->base ) {
			return;
		}

		$since = Options::get_api_key_invalid_since();
		if ( ! $since ) {
			return;
		}

		$dismissed = (int) get_user_option( 'pushengage_api_key_invalid_dismissed' );
		if ( $dismissed >= $since ) {
			return;
		}

		Pushengage::output_view(
			'api-key-invalid-notice.php',
			array(
				'nonce'         => NonceChecker::create_nonce(),
				'reconnect_url' => wp_nonce_url( admin_url( 'admin-post.php?action=pushengage_reconnect' ), 'pushengage_reconnect' ),
			)
		);
	}

	/**
	 * Reconnect from the invalid API key notice: clear the rejected
	 * credentials, as the dashboard's Reconnect does, and open the connect
	 * flow.
	 *
	 * @since 4.3.0
	 *
	 * @return void
	 */
	public function reconnect() {
		check_admin_referer( 'pushengage_reconnect' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'pushengage' ), 403 );
		}

		// Only a key PushEngage still rejects is cleared: a stale notice link
		// can't disconnect a site that has since been reconnected, and a key
		// reactivated since the notice appeared is re-checked first.
		$settings    = Options::get_site_settings();
		$checked_key = isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';
		if ( Options::get_api_key_invalid_since() ) {
			HttpClient::verify_stored_api_key();
		}

		// The check can take seconds. Clear only if the key checked is still
		// the stored one, so a connection another admin saved meanwhile stays.
		$fresh_key = Options::get_fresh_api_key();
		if ( '' === $checked_key || ! hash_equals( $checked_key, $fresh_key ) || ! Options::get_api_key_invalid_since() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=pushengage' ) );
			exit;
		}

		Ajax::clear_site_connection();

		wp_safe_redirect( admin_url( 'admin.php?page=pushengage#/onboarding' ) );
		exit;
	}

	/**
	 * Display WooCommerce integration admin notice
	 *
	 * @since 4.0.11
	 *
	 * @return void
	 */
	public function maybe_display_woo_integration_admin_notice() {
		$screen = get_current_screen();

		$allowed_screens = apply_filters(
			'pushengage_woo_integration_notice_allowed_screens',
			array(
				'woocommerce_page_wc-settings',
			)
		);

		if ( ! in_array( $screen->id, $allowed_screens, true ) ||
			! Options::has_credentials() ||
			! Helpers::is_plugin_active( 'woocommerce/woocommerce.php' ) ||
			Helpers::is_woocommerce_integrated() ) {
			return;
		}

		Pushengage::output_view( 'woocommerce-not-connected.php' );
	}

	/**
	 * Display service worker issue notice if not accessible publicly
	 *
	 * @since 4.0.5
	 *
	 * @param string $site_subdomain
	 *
	 * @return void
	 */
	public function maybe_display_sw_error_notice( $site_id, $service_worker_error ) {
		if ( ! Helpers::is_ssl() || empty( $service_worker_error ) ) {
			return;
		}

		$sw_url = '';

		$settings = HttpClient::get_site_settings( array( 'service_worker' ) );
		if ( ! empty( $settings['service_worker']['worker'] ) ) {
			$sw_path = $settings['service_worker']['worker'];

			// check if sw path is relative or absolute
			if ( false !== strpos( $sw_path, 'http' ) ) {
				$sw_url = $sw_path;
			} else {
				$origin_url = explode( wp_make_link_relative( PUSHENGAGE_PLUGIN_URL ), PUSHENGAGE_PLUGIN_URL );
				$sw_url = ! empty( $origin_url[0] ) ? $origin_url[0] . $sw_path : site_url( $sw_path, 'https' );
			}
		}

		if ( empty( $sw_url ) ) {
			return;
		}

		$data = array(
			'sw_url'  => $sw_url,
			'site_id' => $site_id,
		);

		Pushengage::output_view( 'service-worker-error.php', $data );
	}
}
