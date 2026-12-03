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
	 * @param array  $data         Request details (api_key, action, method, body).
	 * @param string $content_type Content type, JSON by default.
	 * @param int    $status       Set to the HTTP status code, 0 when there is no response.
	 *
	 * @return array
	 */
	private static function remote_request( $data, $content_type = '', &$status = 0 ) {
		$status      = 0;
		$request_url = PUSHENGAGE_API_URL . $data['action'];
		$headers     = array();
		if ( ! empty( $data['api_key'] ) ) {
			$headers['x-pe-api-key'] = $data['api_key'];
		}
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
			// Never follow redirects: the request carries a credential, and a
			// redirect would re-send it to whatever host the Location names.
			'redirection' => 0,
			'headers'    => $headers,
			'user-agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . 'Plugin/' . PUSHENGAGE_VERSION . '; ' . get_bloginfo( 'url' ),
		);

		try {
			if ( 'GET' !== $data['method'] ) {
				$request_args['body'] = wp_json_encode( $data['body'], JSON_UNESCAPED_UNICODE );
			}

			$res    = wp_remote_request( esc_url_raw( $request_url ), $request_args );
			$status = (int) wp_remote_retrieve_response_code( $res );
			if ( is_wp_error( $res ) ) {
				Logger::get_instance()->error( 'Request to ' . $request_url . ' failed', $res );
			} elseif ( $status >= 400 ) {
				Logger::get_instance()->error(
					'Request to ' . $request_url . ' returned HTTP ' . $status,
					array( 'body' => substr( wp_remote_retrieve_body( $res ), 0, 1000 ) )
				);
			}
			$body    = wp_remote_retrieve_body( $res );
			$decoded = Helpers::json_decode( $body );
			if ( ! is_wp_error( $res ) && ! empty( $data['api_key'] ) ) {
				self::record_api_key_status( $data['api_key'], $status, $decoded );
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
			if ( self::is_invalid_api_key_response( $status, $body ) ) {
				Options::set_api_key_invalid( $api_key );
				$verdict = true;
			}
		}

		self::$last_api_key_verdict = $verdict;
		return $verdict;
	}

	/**
	 * Whether a response says the API key itself was rejected. Other 401s can
	 * come from an endpoint-specific auth rule and say nothing about the key.
	 *
	 * @since 4.3.2
	 *
	 * @param int   $status HTTP status code.
	 * @param mixed $body   Decoded response body.
	 * @return bool
	 */
	private static function is_invalid_api_key_response( $status, $body ) {
		return 401 === (int) $status
			&& is_array( $body )
			&& isset( $body['error']['name'] )
			&& 'InvalidApiKey' === $body['error']['name'];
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

	/**
	 * Exchange a WordPress connect auth code for the site's connection
	 * details. Runs server-side so the API key it returns never reaches the
	 * browser.
	 *
	 * @since 4.3.2
	 *
	 * @param string $auth_code Auth code from the PushEngage dashboard redirect.
	 *
	 * @return array|\WP_Error Connection details (siteId, ownerId, siteKey,
	 *                         siteSubdomain, apiKey). On failure a WP_Error:
	 *                         `auth_code_rejected` when PushEngage refused
	 *                         the code, `api_key_limit_reached` when the site
	 *                         has no room for another API key,
	 *                         `pushengage_rate_limited` on a 429,
	 *                         `pushengage_unreachable` when no usable
	 *                         answer came back (network error, firewall or
	 *                         CDN block page, server error).
	 */
	public static function verify_wp_auth_code( $auth_code ) {
		if ( empty( $auth_code ) ) {
			return new \WP_Error( 'auth_code_rejected' );
		}

		$request_data = array(
			'api_key' => null,
			'action'  => 'auth/wp/verify-auth-code',
			'method'  => 'POST',
			'body'    => array( 'auth_code' => $auth_code ),
		);

		$status = 0;
		$res    = self::remote_request( $request_data, '', $status );
		if ( $status >= 200 && $status < 300 && ! empty( $res['data'] ) && is_array( $res['data'] ) ) {
			return $res['data'];
		}

		// A 4xx with PushEngage's own JSON error is an answer from PushEngage.
		// A block page (HTML, so not decoded) or anything else is not.
		if ( $status >= 400 && $status < 500 && is_array( $res ) && ! empty( $res['error'] ) ) {
			// Not every refusal is about the code: the reason is in the
			// `type` of the error details.
			$details = isset( $res['error']['details'] ) && is_array( $res['error']['details'] ) ? $res['error']['details'] : array();
			foreach ( $details as $detail ) {
				if ( is_array( $detail ) && isset( $detail['type'] ) && 'api_key_limit_reached' === $detail['type'] ) {
					return new \WP_Error( 'api_key_limit_reached' );
				}
			}
			if ( 429 === $status ) {
				return new \WP_Error( 'pushengage_rate_limited' );
			}
			return new \WP_Error( 'auth_code_rejected' );
		}

		return new \WP_Error( 'pushengage_unreachable', '', array( 'status' => $status ) );
	}

	/**
	 * Revoke the API key this site is connected with. Best effort: finds the
	 * key PushEngage marks as current for the caller and deletes it. A key that
	 * is already gone counts as revoked: an InvalidApiKey 401 means it no
	 * longer authenticates, a 404 on delete means the row no longer exists.
	 * Any other 401 leaves the key's state unknown, so it does not count.
	 *
	 * @since 4.3.2
	 *
	 * @param string $api_key The key to revoke (also used to authenticate).
	 * @param int    $site_id The connected site id.
	 *
	 * @return bool True when the key is revoked or already gone.
	 */
	public static function revoke_current_api_key( $api_key, $site_id ) {
		if ( empty( $api_key ) || empty( $site_id ) ) {
			return false;
		}

		$status = 0;
		$list   = self::remote_request(
			array(
				'api_key' => $api_key,
				'action'  => self::SITES_ACTION_PREFIX . intval( $site_id ) . '/api-keys',
				'method'  => 'GET',
			),
			'',
			$status
		);

		if ( self::is_invalid_api_key_response( $status, $list ) ) {
			return true;
		}

		$rows = isset( $list['data'] ) && is_array( $list['data'] ) ? $list['data'] : array();
		$row_id = 0;
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['is_current'] ) && true === $row['is_current'] && ! empty( $row['row_id'] ) ) {
				$row_id = intval( $row['row_id'] );
				break;
			}
		}

		if ( ! $row_id ) {
			return false;
		}

		$res = self::remote_request(
			array(
				'api_key' => $api_key,
				'action'  => self::SITES_ACTION_PREFIX . intval( $site_id ) . '/api-keys/' . $row_id,
				'method'  => 'DELETE',
				'body'    => array(),
			),
			'',
			$status
		);

		if ( 404 === $status || self::is_invalid_api_key_response( $status, $res ) ) {
			return true;
		}

		// Any other status (a 5xx, or no response at all) means the key may
		// still be active, even when the body has no `error` member. A 2xx
		// counts even with an empty body (204).
		return $status >= 200 && $status < 300 && ! ( is_array( $res ) && isset( $res['error'] ) );
	}
}
