<?php
namespace Pushengage\Includes\Api;

use Pushengage\HttpClient;
use Pushengage\Utils\Helpers;
use Pushengage\Utils\Options;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HttpAPI {

	/**
	 * The PushEngage private API base URL with trailing slash
	 *
	 * @since 4.0.10
	 * @var string
	 */
	private static $private_api_base_url = PUSHENGAGE_API_URL;

	/**
	 * The PushEngage REST API base URL with trailing slash
	 * @since 4.0.10
	 * @var string
	 */
	private static $rest_api_base_url = PUSHENGAGE_REST_API_URL;


	/**
	 * Returns the API key for the site
	 *
	 * @since 4.0.10
	 *
	 * @return string
	 */
	private static function get_api_key() {
		$settings = Options::get_site_settings();
		return isset( $settings['api_key'] ) ? $settings['api_key'] : '';
	}

	/**
	 * Build a human-readable error message from an upstream error envelope.
	 *
	 * Upstream's validation errors include a `details` array — e.g.
	 * `[{"message":"\"status\" must be one of [sent, scheduled]","path":["status"]}]`
	 * — that explains which field is wrong. Without it, callers only see the
	 * top-level `Invalid request data.` and can't tell what to fix. Append
	 * each detail message to the top-level message so it surfaces to the
	 * caller (and ultimately the MCP response).
	 *
	 * @since 4.2.2
	 * @param array $error Upstream `error` envelope (with `message`, optional `details`).
	 * @return string
	 */
	private static function format_upstream_error_message( $error ) {
		$message = isset( $error['message'] ) ? (string) $error['message'] : __( 'Upstream API error.', 'pushengage' );

		if ( empty( $error['details'] ) || ! is_array( $error['details'] ) ) {
			return $message;
		}

		$extras = array();
		foreach ( $error['details'] as $detail ) {
			if ( is_array( $detail ) && isset( $detail['message'] ) ) {
				$extras[] = (string) $detail['message'];
			}
		}

		if ( empty( $extras ) ) {
			return $message;
		}

		return $message . ' (' . implode( '; ', $extras ) . ')';
	}

	/**
	 * Ensure a decoded error body carries a `status` before it becomes WP_Error data.
	 *
	 * The private API envelope already includes `status`; the public REST API
	 * body does not. Consumers such as the Abilities layer map that key to the
	 * HTTP status they return, so fill it from the transport response code when
	 * the body has none. Only error codes (>= 400) are copied: an error
	 * envelope delivered on a 2xx transport is upstream rejecting the request,
	 * so it is reported as 400 rather than inheriting the misleading 200.
	 * Additive only: existing keys are never changed.
	 *
	 * @since 4.2.11
	 * @param array $data Decoded response body.
	 * @param array $res  Raw `wp_remote_request()` response.
	 * @return array
	 */
	private static function with_http_status( $data, $res ) {
		if ( ! isset( $data['status'] ) ) {
			$code           = (int) wp_remote_retrieve_response_code( $res );
			$data['status'] = $code >= 400 ? $code : 400;
		}

		return $data;
	}

	/**
	 * WP_Error for a request attempted before the site is connected.
	 *
	 * Reported as 503 to match `ProxyController` (`site_not_connected`) and to
	 * stay distinct from the 403 the REST layer uses for a WordPress capability
	 * failure: the admin has permission, the plugin just has no credentials.
	 *
	 * @since 4.2.11
	 * @return WP_Error
	 */
	private static function no_credentials_error() {
		return new WP_Error(
			'no-credentials',
			__( 'Site not connected. Please make sure to connect your site first.', 'pushengage' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * WP_Error for an upstream body that could not be decoded as JSON.
	 *
	 * Typically an HTML error page from a proxy or CDN in front of the API.
	 * Reported as 502 so it is distinguishable from a plugin crash.
	 *
	 * @since 4.2.11
	 * @return WP_Error
	 */
	private static function invalid_response_error() {
		return new WP_Error(
			'invalid-response',
			__( 'Invalid response from server', 'pushengage' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Return the user agent string
	 *
	 * @return string
	 */
	private static function get_user_agent() {
		return 'WordPress/' . get_bloginfo( 'version' ) . '; ' . 'Plugin/' . PUSHENGAGE_VERSION . '; ' . get_bloginfo( 'url' );
	}

	/**
	 * Sends http request to the PushEngage private API
	 *
	 * @since 4.0.10
	 * @param string $path The path to the API endpoint
	 * @param array $options {
	 *  Optional. Array of request options
	 *
	 *  @type string $method        The HTTP method to use. Default is 'GET'
	 *  @type array $body           The request body
	 *  @type string $content_type  The content type of the request body.
	 *                              Default is 'application/json'
	 * }
	 *
	 * @return array|WP_Error The response data or WP_Error on failure
	 */
	public static function send_private_api_request( $path, $options = array() ) {
		// Return error if site ID and API keys are missing

		if ( ! Options::has_credentials() ) {
			return self::no_credentials_error();
		}

		// Ensure there is exactly one slash between the base URL and the path
		$url = rtrim( self::$private_api_base_url, '/' ) . '/' . ltrim( $path, '/' );

		$headers['x-pe-api-key']        = self::get_api_key();
		$headers['x-pe-client']         = 'WordPress';
		$headers['x-pe-client-version'] = get_bloginfo( 'version' );
		$headers['x-pe-sdk-version']    = PUSHENGAGE_VERSION;

		$args = array(
			'method'     => ! empty( $options['method'] ) ? $options['method'] : 'GET',
			'timeout'    => 10,
			// Never follow redirects: the request carries a credential, and a
			// redirect would re-send it to whatever host the Location names.
			'redirection' => 0,
			'headers'    => $headers,
			'user-agent' => self::get_user_agent(),
		);

		// If the request method is not GET, set the request body and set the
		// content type header
		try {
			if ( 'GET' !== $args['method'] ) {
				if ( ! empty( $options['content_type'] ) ) {
					$args['headers']['Content-Type'] = $options['content_type'];
					$args['body'] = $options['body'];
				} else {
					$args['headers']['Content-Type'] = 'application/json';
					$args['body'] = wp_json_encode( $options['body'], JSON_UNESCAPED_UNICODE );
				}
			}

			$res  = wp_remote_request( esc_url_raw( $url ), $args );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$body = wp_remote_retrieve_body( $res );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$data = Helpers::json_decode( $body );
			// Only this client: the REST API uses another auth service, and
			// unauthenticated misc/* calls succeed with any key.
			HttpClient::record_api_key_status( $headers['x-pe-api-key'], wp_remote_retrieve_response_code( $res ), $data );
			if ( empty( $data ) ) {
				return self::invalid_response_error();
			}

			if ( ! empty( $data['error'] ) ) {
				return new WP_Error( 'api-error', self::format_upstream_error_message( $data['error'] ), self::with_http_status( $data, $res ) );
			}

			return $data;
		} catch ( \Exception $e ) {
			return new WP_Error( 'api-error', $e->getMessage() );
		}
	}

	/**
	 * Sends http request to the PushEngage Public REST API
	 *
	 * @since 4.0.10
	 * @param string $path The path to the API endpoint
	 * @param array $options {
	 *  Optional. Array of request options
	 *
	 *  @type string $method        The HTTP method to use. Default is 'GET'
	 *  @type array $body           The request body
	 *  @type string $content_type  The content type of the request body.
	 *                              Default is 'application/x-www-form-urlencoded'
	 * }
	 *
	 * @return array|WP_Error The response data or WP_Error on failure
	 */
	public static function send_rest_api_request( $path, $options = array() ) {
		if ( ! Options::has_credentials() ) {
			return self::no_credentials_error();
		}

		// Ensure there is exactly one slash between the base URL and the path
		$url = rtrim( self::$rest_api_base_url, '/' ) . '/' . ltrim( $path, '/' );

		$headers['api-key']             = self::get_api_key();
		$headers['x-pe-client']         = 'WordPress';
		$headers['x-pe-client-version'] = get_bloginfo( 'version' );
		$headers['x-pe-sdk-version']    = PUSHENGAGE_VERSION;

		$args = array(
			'method'     => ! empty( $options['method'] ) ? $options['method'] : 'GET',
			'timeout'    => 10,
			// Never follow redirects: the request carries a credential, and a
			// redirect would re-send it to whatever host the Location names.
			'redirection' => 0,
			'headers'    => $headers,
			'user-agent' => self::get_user_agent(),
		);

		// If the request method is not GET, set the request body and set the
		// content type header
		try {
			if ( 'GET' !== $args['method'] ) {
				if ( ! empty( $options['content_type'] ) ) {
					$args['headers']['Content-Type'] = $options['content_type'];
					$args['body'] = $options['body'];
				} else {
					$args['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
					$args['body'] = http_build_query( $options['body'] );
				}
			}

			$res  = wp_remote_request( esc_url_raw( $url ), $args );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$body = wp_remote_retrieve_body( $res );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$data = Helpers::json_decode( $body );
			if ( empty( $data ) ) {
				return self::invalid_response_error();
			}

			// convert the response to WP_Error if the request was not successful
			if ( false === $data['success'] ) {
				return new WP_Error( 'api-error', $data['message'], self::with_http_status( $data, $res ) );
			}

			// convert the success response data from rest api to standard
			// response format used by private api
			$data = array(
				'data' => $data,
			);
			return $data;
		} catch ( \Exception $e ) {
			return new WP_Error( 'api-error', $e->getMessage() );
		}
	}

	/**
	 * Send unauthenticated request to the PushEngage private API.
	 *
	 * @param string $path The path to the API endpoint
	 * @param array $options {
	 *  Optional. Array of request options
	 *
	 *  @type string $method        The HTTP method to use. Default is 'GET'
	 *  @type array $body           The request body
	 *  @type string $content_type  The content type of the request body.
	 *                              Default is 'application/json'
	 * }
	 * @since 4.1.4
	 * @return array|WP_Error The response data or WP_Error on failure
	 */
	public static function send_unauthenticated_api_request( $path, $options = array() ) {
		$url = rtrim( self::$private_api_base_url, '/' ) . '/' . ltrim( $path, '/' );
		$headers = array(
			'x-pe-client'         => 'WordPress',
			'x-pe-client-version' => get_bloginfo( 'version' ),
			'x-pe-sdk-version'    => PUSHENGAGE_VERSION,
		);
		// if api_key is not empty, add it to the headers.
		if ( ! empty( self::get_api_key() ) ) {
			$headers['x-pe-api-key'] = self::get_api_key();
		}

		$args = array(
			'method'     => ! empty( $options['method'] ) ? $options['method'] : 'GET',
			'timeout'    => 10,
			// Never follow redirects: the request carries a credential, and a
			// redirect would re-send it to whatever host the Location names.
			'redirection' => 0,
			'headers'    => $headers,
			'user-agent' => self::get_user_agent(),
		);

		try {

			if ( 'GET' !== $args['method'] ) {
				if ( ! empty( $options['content_type'] ) ) {
					$args['headers']['Content-Type'] = $options['content_type'];
					$args['body'] = $options['body'];
				} else {
					$args['headers']['Content-Type'] = 'application/json';
					$args['body'] = wp_json_encode( $options['body'], JSON_UNESCAPED_UNICODE );
				}
			}

			$res = wp_remote_request( esc_url_raw( $url ), $args );

			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$body = wp_remote_retrieve_body( $res );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$data = Helpers::json_decode( $body );
			if ( empty( $data ) ) {
				return self::invalid_response_error();
			}

			if ( ! empty( $data['error'] ) ) {
				return new WP_Error( 'api-error', self::format_upstream_error_message( $data['error'] ), self::with_http_status( $data, $res ) );
			}

			return $data;
		} catch ( \Exception $e ) {
			return new WP_Error( 'api-error', $e->getMessage() );
		}
	}
}
