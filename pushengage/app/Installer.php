<?php
namespace Pushengage;

use Pushengage\Upgrade;
use Pushengage\Utils\Options;
use Pushengage\Includes\WPMetricsTracker;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Installer {
	/**
	 * Trigger immediately after installing plugin
	 *
	 * @since 4.0.0
	 *
	 * @return void
	 */
	public static function plugin_install() {
		$pushengage_settings = Options::get_site_settings();

		// get_site_settings() always stores the `misc` defaults before
		// returning, so a fresh install never reads as empty here. Treat
		// "nothing but misc" as fresh, or these defaults are never saved.
		$is_fresh_install = empty( array_diff( array_keys( $pushengage_settings ), array( 'misc' ) ) );

		if ( $is_fresh_install ) {
			$defaults = array(
				'api_key'                => '',
				'site_key'               => '',
				'site_id'                => '',
				'owner_id'               => '',
				'version'                => PUSHENGAGE_VERSION,
				'auto_push'              => true,
				'notification_icon_type' => 'featured_image',
				'featured_large_image'   => false,
				'multi_action_button'    => false,
				'category_segmentation'  => '',
				'allowed_post_types'     => wp_json_encode( Options::get_default_auto_push_post_types() ),
			);

			// Through update_site_settings() so its cached copy is cleared.
			Options::update_site_settings( array_merge( $defaults, $pushengage_settings ) );
		}

		Upgrade::plugin_upgrade();

		// Track WP metrics `activated_at` timestamp.
		$metrics_tracker = WPMetricsTracker::get_instance();
		$metrics_tracker->send_metrics(
			array(
				'status'       => 'active',
				'activated_at' => gmdate(
					'Y-m-d\TH:i:s\Z',
					time()
				),
			)
		);

		set_transient( 'pushengage_activation_redirect', true, 30 );
	}
}
