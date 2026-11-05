<?php
namespace Pushengage;

use Pushengage\Utils\Helpers;
use Pushengage\Utils\Options;
use Pushengage\Logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HttpClient {

	const SITES_ACTION_PREFIX = 'sites/';

	/**
	 * Verdict of the last response passed to record_api_key_status(): true
	 * when it rejected the key, false when it accepted it, null otherwise.
	 *
	 * @since 4.3.0
	 * @var bool|null
	 */
	private static $last_api_key_verdict = null;

	/**
	 * Send Api request to external services like pushengage api
	 * to fetch, store, update or delete data.
	 *
	 * @since 4.0.0
	 *
	 * @return array
	 */
	private static function remote_request( $data, $content_type = '' ) {
		$request_url                    = PUSHENGAGE_API_URL . $data['action'];
		$headers['x-pe-api-key']        = $data['api_key'];
		$headers['x-pe-client']         = 'WordPress';
		$headers['x-pe-client-version'] = get_bloginfo( 'version' );
		$headers['x-pe-sdk-version']    = PUSHENGAGE_VERSION;

		if ( ! empty( $content_type ) ) {
			$headers['Content-Type'] = $content_type;
		} else {
			$headers['Content-Type'] = 'application/json';
		}

		$request_args = array(
			'method'     => $data['method'],
			'timeout'    => 10,
			'headers'    => $headers,
			'user-agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . 'Plugin/' . PUSHENGAGE_VERSION . '; ' . get_bloginfo( 'url' ),
		);

		try {
			if ( 'GET' !== $data['method'] ) {
				$request_args['body'] = wp_json_encode( $data['body'], JSON_UNESCAPED_UNICODE );
			}

			$res = wp_remote_request( esc_url_raw( $request_url ), $request_args );
			if ( is_wp_error( $res ) ) {
				Logger::get_instance()->error( 'Request to ' . $request_url . ' failed', $res );
			} elseif ( wp_remote_retrieve_response_code( $res ) >= 400 ) {
				Logger::get_instance()->error(
					'Request to ' . $request_url . ' returned HTTP ' . wp_remote_retrieve_response_code( $res ),
					array( 'body' => substr( wp_remote_retrieve_body( $res ), 0, 1000 ) )
				);
			}
			$body    = wp_remote_retrieve_body( $res );
			$decoded = Helpers::json_decode( $body );
			if ( ! is_wp_error( $res ) ) {
				self::record_api_key_status( $data['api_key'], wp_remote_retrieve_response_code( $res ), $decoded );
			}
			return $decoded;
		} catch ( \Exception $e ) {
			$logger = Logger::get_instance();
			$logger->error( 'Failed to send request to endpoint ' . $request_url, $e );
			return array( 'error' => array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * Flag or clear the stored API key from a PushEngage API response.
	 *
	 * Only an InvalidApiKey 401 flags the key: other 401s can come from an
	 * endpoint-specific auth rule and don't mean the key itself is dead. Any
	 * 2xx with a JSON body and no error clears the flag, so a key restored on
	 * the PushEngage side recovers on the next successful request. Options::set_api_key_invalid() ignores
	 * keys other than the stored one.
	 *
	 * Only pass responses from endpoints that authenticate the key: a 2xx from
	 * a public endpoint (misc/*) proves nothing and would clear a real flag.
	 *
	 * @since 4.3.0
	 *
	 * @param string     $api_key The key the request was sent with.
	 * @param int|string $status  HTTP status code.
	 * @param mixed      $body    Decoded response body.
	 * @return bool|null True when the response rejected the key, false when it
	 *                   accepted it, null when it shows neither.
	 */
	public static function record_api_key_status( $api_key, $status, $body ) {
		$status  = (int) $status;
		$verdict = null;
		if ( $status >= 200 && $status < 300 ) {
			// A non-JSON page (WAF, captive portal) or an error envelope on a
			// 2xx doesn't show the key was accepted.
			if ( is_array( $body ) && empty( $body['error'] ) ) {
				Options::set_api_key_invalid( $api_key, false );
				$verdict = false;
			}
		} else {
			$error_name = is_array( $body ) && isset( $body['error']['name'] ) ? $body['error']['name'] : '';
			if ( 401 === $status && 'InvalidApiKey' === $error_name ) {
				Options::set_api_key_invalid( $api_key );
				$verdict = true;
			}
		}

		self::$last_api_key_verdict = $verdict;
		return $verdict;
	}

	/**
	 * Ask PushEngage whether the stored API key still works, recording the
	 * result through record_api_key_status().
	 *
	 * @since 4.3.0
	 *
	 * @return bool|null True when the key is rejected, false when PushEngage
	 *                   accepted it, null when the check got no answer (timeout,
	 *                   blocked request, unexpected response) and nothing is known.
	 */
	public static function verify_stored_api_key() {
		$settings = Options::get_site_settings();
		if ( empty( $settings['api_key'] ) ) {
			return null;
		}

		// Decided by this response alone: a flag left from an earlier rejection
		// says nothing when this check times out or is blocked.
		self::$last_api_key_verdict = null;
		self::get_site_info( $settings['api_key'] );
		return self::$last_api_key_verdict;
	}

	/**
	 * Send remote request from pushengage plugin
	 *
	 * @since 4.0.0
	 *
	 * @param array  $remote_data
	 * @param string $content_type
	 *
	 * @return array
	 */
	public static function request( $remote_data, $content_type = '' ) {
		return self::remote_request( $remote_data, $content_type );
	}

	/**
	 * Get Site Info by site id
	 *
	 * @since 4.0.0
	 *
	 * @param string $api_key
	 *
	 * @return array
	 */
	public static function get_site_info( $api_key ) {
		if ( ! $api_key ) {
			return array();
		}

		$request_data = array(
			'api_key' => $api_key,
			'action'  => 'auth',
			'method'  => 'GET',
		);

		$res = self::request( $request_data );
		if ( ! isset( $res['data'] ) ) {
			Logger::get_instance()->error(
				'Site info (auth) request returned no data from ' . PUSHENGAGE_API_URL . 'auth',
				array( 'response' => substr( (string) wp_json_encode( $res ), 0, 1000 ) )
			);
		}
		return isset( $res['data'] ) ? $res['data'] : array();
	}

	/**
	 * Get site settings
	 *
	 * @since 4.0.5
	 *
	 * @param array $names The array containing the names of the settings
	 *
	 * @return array
	 */
	public static function get_site_settings( $names ) {
		$settings = Options::get_site_settings();
		$request_data = array(
			'api_key' => $settings['api_key'],
			'action'  => self::SITES_ACTION_PREFIX . $settings['site_id'] . '/settings?name=' . implode( ',', $names ),
			'method'  => 'GET',
		);

		$res = self::request( $request_data );
		return isset( $res['data'] ) ? $res['data'] : array();
	}

	/**
	 * Get the user-configured default notification expiry (in seconds)
	 * from the PushEngage server, cached locally in a transient to avoid an
	 * extra API round-trip on every auto-push send.
	 *
	 * Successful positive values are cached for one hour; the empty/failure
	 * case (returned as 0) is cached for only five minutes so dashboard
	 * recovery is fast after a transient API failure or after the user first
	 * configures a value.
	 *
	 * Callers should treat 0 as "do not send an expiry field" (the upstream
	 * server will fall back to its own default).
	 *
	 * @since 4.2.5
	 *
	 * @return int Expiry in seconds, or 0 when unset/unavailable.
	 */
	public static function get_default_notification_expiry() {
		$cache_key = 'pushengage_default_notification_expiry';
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$settings = self::get_site_settings( array( 'default_notification_expiry' ) );
		$value    = isset( $settings['default_notification_expiry']['value'] )
			? (int) $settings['default_notification_expiry']['value']
			: 0;
		if ( $value < 0 ) {
			$value = 0;
		}

		$ttl = ( $value > 0 ) ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS;
		set_transient( $cache_key, $value, $ttl );
		return $value;
	}

	/**
	 * Get utm params settings
	 *
	 * @since 4.0.0
	 *
	 * @param string $api_key
	 * @param string $site_id
	 *
	 * @return array
	 */
	public static function get_utm_params( $api_key, $site_id ) {
		$request_data = array(
			'api_key' => $api_key,
			'action'  => self::SITES_ACTION_PREFIX . $site_id . '/settings?name=utm_settings',
			'method'  => 'GET',
		);

		$res = self::request( $request_data );
		return isset( $res['data'] ) ? $res['data'] : array();
	}

	/**
	 * Get optin settings
	 *
	 * @since 4.0.4.1
	 *
	 * @param string $api_key
	 * @param string $site_id
	 *
	 * @return array
	 */
	public static function get_optin_settings( $api_key, $site_id ) {
		$request_data = array(
			'api_key' => $api_key,
			'action'  => self::SITES_ACTION_PREFIX . $site_id . '/settings?name=optin_settings',
			'method'  => 'GET',
		);

		$res = self::request( $request_data );
		return isset( $res['data'] ) ? $res['data'] : array();
	}

	/**
	 * Send push campaign
	 *
	 * @since 4.0.0
	 *
	 * @param string $api_key
	 * @param string $site_id
	 * @param object $data
	 * @param Array $metadata
	 *
	 * @return mixed The response from the api server as an array
	 */
	public static function send_push_notification( $api_key, $site_id, $data, $metadata = array() ) {
		$action_url = self::SITES_ACTION_PREFIX . $site_id .
			'/notifications?action=sent&' . http_build_query( $metadata, '', '&', PHP_QUERY_RFC3986 );

		$request_data = array(
			'api_key' => $api_key,
			'action'  => $action_url,
			'method'  => 'POST',
			'body'    => $data,
		);

		return self::request( $request_data );
	}

	/**
	 * update settings
	 *
	 * @since 4.0.0
	 *
	 * @param string $api_key
	 * @param string $site_id
	 * @param object $data
	 *
	 * @return array
	 */
	public static function update_site_settings( $api_key, $site_id, $data ) {
		$request_data = array(
			'api_key' => $api_key,
			'action'  => self::SITES_ACTION_PREFIX . $site_id . '/settings',
			'method'  => 'PUT',
			'body'    => $data,
		);

		$res = self::request( $request_data );
		return isset( $res['data'] ) ? $res['data'] : array();
	}

	/**
	 * Get active subscribers count of currently connected site
	 *
	 * @since 4.0.5
	 *
	 * @return array
	 */
	public static function get_active_subscribers() {
		$settings = Options::get_site_settings();
		$request_data = array(
			'api_key' => $settings['api_key'],
			'action'  => self::SITES_ACTION_PREFIX . $settings['site_id'] . '/subscribers/count/active_subscriber_count',
			'method'  => 'GET',
		);

		$res = self::request( $request_data );
		return isset( $res['data'] ) ? $res['data'] : array();
	}

	/**
	 * Get count of total notifications by site
	 *
	 * @since 4.0.5
	 *
	 *
	 * @return array
	 */
	public static function get_total_sent_notifications_count() {
		$settings = Options::get_site_settings();
		$request_data = array(
			'api_key' => $settings['api_key'],
			'action'  => self::SITES_ACTION_PREFIX . $settings['site_id'] . '/notifications?status=sent&page=1&limit=1',
			'method'  => 'GET',
		);

		$res = self::request( $request_data );
		return isset( $res['data'] ) ? $res['data'] : array();
	}
}
