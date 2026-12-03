<?php
namespace Pushengage\Includes\Api;

use Pushengage\HttpClient;
use Pushengage\Logger;
use Pushengage\Utils\Helpers;
use Pushengage\Utils\Options;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Proxy controller forwarding allowlisted Adonis calls from the WP REST API.
 *
 * Every PushEngage API call made from the browser goes through here so the
 * API key never leaves the server:
 *   - the admin app (manage_options) may reach the connected site's own
 *     resources, see ADMIN_ALLOWLIST;
 *   - the post-editor metabox and pre-publish checklist (allowed roles) may
 *     reach the short list in ALLOWLIST.
 *
 * @since 4.2.5
 */
class ProxyController {

	const REST_NAMESPACE = 'pushengage/v1';
	const REST_ROUTE     = '/proxy/(?P<path>.+)';
	const MAX_BODY_BYTES       = 65536; // 64 KB
	const ADMIN_MAX_BODY_BYTES = 1048576; // 1 MB
	const HTTP_TIMEOUT   = 30;

	/**
	 * Allowlist of `METHOD path` patterns.
	 * `{siteId}` and `{ownerId}` are substituted at request time from server-side options.
	 * `{int}` becomes a numeric segment.
	 *
	 * Any addition here MUST be reviewed for security impact.
	 *
	 * @var string[]
	 */
	const ALLOWLIST = array(
		// Not `GET sites/{siteId}`: its setting_name parameter returns any
		// setting, so it would bypass EDITOR_SETTING_NAMES. Only the admin
		// Site Details page uses it, through ADMIN_ALLOWLIST.
		'GET sites/{siteId}/settings',
		'GET sites/{siteId}/app-setting',
		'GET sites/{siteId}/audience-groups',
		'GET sites/{siteId}/audience-groups/{int}',
		'GET sites/{siteId}/subscribers/count/active_subscriber_count',
		'GET sites/{siteId}/automation/rss-feeds',
		'POST sites/{siteId}/generative-ai/text-generation',
		'GET accounts/{ownerId}/fup-usage',
		'GET accounts/{ownerId}/notification-count/total',
		'GET accounts/{ownerId}/credit-usages/credits',
		'GET accounts/{ownerId}/credit-usage-histories/summary',
		'PATCH accounts/{ownerId}/credit-usage-histories/{int}/feedback',
	);

	/**
	 * Allowlist for users with manage_options (the PushEngage admin app).
	 * `*` matches any method. `{path}` matches one or more path segments.
	 * `{token}` matches one URL-safe segment.
	 *
	 * Admins already control the site's PushEngage connection, so they may
	 * reach anything scoped to the connected site or its owner account, plus
	 * the few account-level endpoints the admin app uses.
	 *
	 * Any addition here MUST be reviewed for security impact.
	 *
	 * @since 4.3.2
	 *
	 * @var string[]
	 */
	const ADMIN_ALLOWLIST = array(
		'* sites/{siteId}',
		'* sites/{siteId}/{path}',
		'* accounts/{ownerId}/{path}',
		'GET users/{int}/alerts',
		'DELETE users/{int}/alerts',
		'DELETE users/{int}/alerts/{int}',
		'GET auth',
		'POST auth/confirm-email',
		'POST auth/confirm-email/{token}',
		'POST auth/invite-user-email',
		'POST auth/send-otp',
		'POST auth/verify-otp',
		'GET templates',
		'GET templates/{int}',
		'POST templates/{int}/usage',
	);

	/**
	 * Site setting names the post-editor screens may read through
	 * `GET sites/{siteId}/settings`. Without a `name` filter that endpoint
	 * returns every setting, including ones with secrets (e.g. the Safari
	 * certificate password in safari_options), so non-admin callers must name
	 * settings from this list.
	 *
	 * @since 4.3.2
	 *
	 * @var string[]
	 */
	const EDITOR_SETTING_NAMES = array(
		'service_worker',
		'utm_settings',
		'default_notification',
		'default_custom_params',
		'default_notification_expiry',
		'timezone',
	);

	/**
	 * The parts of the upstream `user` block a non-admin caller may see.
	 *
	 * PushEngage attaches the account record to many responses: owner email,
	 * billing state, payment ids. The post editor only needs the entitlements
	 * that gate its controls, so everything not listed here is dropped.
	 * `true` keeps a value as is; an array keeps only the listed keys of it.
	 * `sites` is handled separately, see filter_user_for_editor().
	 *
	 * Add a field here when the post editor starts reading it. Never add
	 * contact, billing or payment fields.
	 *
	 * @since 4.3.2
	 *
	 * @var array
	 */
	const EDITOR_USER_FIELDS = array(
		'user_level'  => true,
		'is_verified' => true,
		// Read and write flags only.
		'permissions' => true,
		'owner'       => array(
			// Plan entitlements: feature flags and limits.
			'permissions'         => true,
			'paymentSubscription' => array(
				'segment_limit'  => true,
				'expiry'         => true,
				'extra_features' => true,
				'plan'           => array(
					'plan_type' => true,
					'version'   => true,
				),
			),
		),
		'site'        => array(
			'site_id'        => true,
			'site_name'      => true,
			'site_subdomain' => true,
			'site_image'     => true,
			'site_url'       => true,
			'userSite'       => array(
				'permissions' => true,
			),
		),
	);

	/**
	 * Endpoints that need no PushEngage authentication. Admins may reach them
	 * whether or not the site is connected (e.g. metrics sent right after a
	 * disconnect), and they are forwarded without the API key.
	 *
	 * @since 4.3.2
	 *
	 * @var string[]
	 */
	const PUBLIC_ALLOWLIST = array(
		'GET misc/timezones',
		'GET misc/countries',
		'POST misc/wp-metrics',
	);

	/**
	 * GET routes whose last segment is text typed by the user (a campaign
	 * name), matched as `prefix/` + one segment. Names such as
	 * `Wait... there's more` or `Sale 11/27` contain `..` or an encoded `/`,
	 * which the strict path rules refuse, so that one segment is checked by
	 * is_safe_free_text_segment() instead.
	 *
	 * Any addition here MUST be reviewed for security impact.
	 *
	 * @since 4.3.2
	 *
	 * @var string
	 */
	const FREE_TEXT_SEGMENT_ROUTES = '#^(sites/\d+/automation/triggers/available/campaignName/)([^/]+)$#D';

	/**
	 * Content-Type the proxy answers a CSV export with.
	 *
	 * @since 4.3.2
	 *
	 * @var string
	 */
	const CSV_CONTENT_TYPE = 'text/csv; charset=utf-8';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_csv' ), 10, 3 );
	}

	/**
	 * Whether an upstream response is a CSV export to hand back as is.
	 *
	 * List exports (`?format=csv`) answer with a CSV file instead of JSON.
	 * Only a successful GET that upstream itself labels text/csv counts, so
	 * HTML error pages and other non-JSON bodies still get rejected.
	 *
	 * @since 4.3.2
	 *
	 * @param string $method       Request method.
	 * @param int    $status       Upstream status code.
	 * @param string $content_type Upstream Content-Type header.
	 * @return bool
	 */
	private function is_csv_export( $method, $status, $content_type ) {
		return 'GET' === $method
			&& $status >= 200 && $status < 300
			&& (bool) preg_match( '#^text/csv\s*(;|$)#i', trim( $content_type ) );
	}

	/**
	 * Send a proxied CSV export as raw text.
	 *
	 * The REST server JSON-encodes every response body, which would turn the
	 * file into one quoted string. Headers are already sent by this point.
	 *
	 * @since 4.3.2
	 *
	 * @param bool             $served  Whether the request has already been served.
	 * @param WP_REST_Response $result  Response about to be sent.
	 * @param WP_REST_Request  $request Request being served.
	 * @return bool
	 */
	public function serve_csv( $served, $result, $request ) {
		if ( $served || ! $result instanceof WP_REST_Response || ! $request instanceof WP_REST_Request ) {
			return $served;
		}
		if ( '/' . self::REST_NAMESPACE . self::REST_ROUTE !== $result->get_matched_route() ) {
			return $served;
		}
		$headers = $result->get_headers();
		$data    = $result->get_data();
		if ( ! isset( $headers['Content-Type'] ) || self::CSV_CONTENT_TYPE !== $headers['Content-Type'] || ! is_string( $data ) ) {
			return $served;
		}

		if ( 'HEAD' !== $request->get_method() ) {
			// A CSV file, sent as text/csv with nosniff: not HTML output.
			echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		return true;
	}

	/**
	 * Whether a free-text path segment is safe to forward.
	 *
	 * The segment may hold dots and an encoded `/` as plain text, but must
	 * not turn into path syntax if something upstream decodes it: no literal
	 * slash or backslash, no encoded dot, backslash or NUL, and no `.` or
	 * `..` segment once fully decoded.
	 *
	 * @since 4.3.2
	 *
	 * @param string $segment The segment as WordPress handed it over (decoded once).
	 * @return bool
	 */
	private function is_safe_free_text_segment( $segment ) {
		if ( preg_match( '#[/\\\\]|%(2e|5c|00)#i', $segment ) ) {
			return false;
		}

		// Decode until stable so double-encoded forms are checked too.
		$decoded = $this->fully_decode( $segment );

		// Decoding may reveal a `/`, but not a backslash or NUL.
		if ( false !== strpos( $decoded, '\\' ) || false !== strpos( $decoded, "\0" ) ) {
			return false;
		}

		return ! preg_match( '#(^|/)\.\.?(/|$)#', $decoded );
	}

	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ),
				'callback'            => array( $this, 'forward' ),
				'permission_callback' => array( $this, 'can_proxy' ),
				'args'                => array(
					'path' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * Permission gate: admins, or the same rule as the post-editor metabox.
	 * `X-WP-Nonce` is verified by core REST infrastructure.
	 *
	 * @return bool|WP_Error
	 */
	public function can_proxy() {
		return ( current_user_can( 'manage_options' ) || Helpers::user_can_access_post_editor_metabox() )
			? true
			: new WP_Error(
				'pushengage_proxy_forbidden',
				__( "You don't have permission to access this PushEngage resource.", 'pushengage' ),
				array( 'status' => 403 )
			);
	}

	/**
	 * Main forwarding handler.
	 */
	public function forward( WP_REST_Request $request ) {
		$method = strtoupper( $request->get_method() );
		$path   = (string) $request->get_param( 'path' );

		// Path normalization & rejection of obviously bad input.
		$path = trim( $path );
		if ( '' === $path ) {
			return new WP_REST_Response( array( 'error' => 'empty_path' ), 400 );
		}
		// A few endpoints end in a segment of user-typed text (see
		// FREE_TEXT_SEGMENT_ROUTES). That segment gets its own check below;
		// the strict rules apply to everything before it.
		$strict_path = $path;
		$free_text   = null;
		if ( 'GET' === $method && preg_match( self::FREE_TEXT_SEGMENT_ROUTES, $path, $route_parts ) ) {
			$strict_path = $route_parts[1];
			$free_text   = $route_parts[2];

			// The admin app encodes this segment twice. With plain permalinks
			// PHP decodes `?rest_route=` once. With pretty permalinks WordPress
			// re-encodes the rewrite match before parsing it, so the segment
			// arrives still encoded twice (`?rest_route=` wins when both are
			// present). Decode it here in that case, so both modes check and
			// forward the same once-encoded segment.
			$route_query = $request->get_query_params();
			if ( ! isset( $route_query['rest_route'] ) ) {
				$free_text = rawurldecode( $free_text );
				$path      = $strict_path . $free_text;
			}
		}

		// With plain permalinks the path arrives URL-decoded, so `%2e%2e` is
		// `..` and is caught here; with pretty permalinks it arrives as sent
		// and the encoded form is caught below. A `.` segment is refused too:
		// it is never needed and may be normalized upstream.
		if ( false !== strpos( $strict_path, '..' ) || false !== strpos( $strict_path, '//' ) || '/' === $strict_path[0] || preg_match( '#(^|/)\.(/|$)#', $strict_path ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_path' ), 400 );
		}
		if ( preg_match( '/[^\x21-\x7E]/', $path ) ) {
			return new WP_REST_Response( array( 'error' => 'non_ascii_path' ), 400 );
		}
		// Encoded dots, slashes, backslashes and NUL could be decoded upstream
		// into a different path than the one the allowlist matched.
		// Checked on the fully decoded path as well, so `%252e%252e` and
		// deeper encodings are refused too.
		if ( preg_match( '/%(2e|2f|5c|00)/i', $strict_path ) || preg_match( '#\.\.|//|\\\\|\x00#', $this->fully_decode( $strict_path ) ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_path' ), 400 );
		}
		if ( null !== $free_text && ! $this->is_safe_free_text_segment( $free_text ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_path' ), 400 );
		}

		$is_admin  = current_user_can( 'manage_options' );
		$is_public = $is_admin && $this->matches( self::PUBLIC_ALLOWLIST, $method, $path, 0, 0 );

		$settings = (array) Options::get_site_settings();

		// Allowlist match (uses server-side site_id/owner_id from $settings).
		if ( ! $is_public && ! $this->is_allowed( $method, $path, $settings, $is_admin ) ) {
			Logger::get_instance()->warning( sprintf( 'Proxy blocked: %s %s', $method, $path ) );
			return new WP_REST_Response( array( 'error' => 'forbidden_endpoint' ), 403 );
		}

		if ( ! $is_admin && ! $this->editor_settings_query_allowed( $method, $path, $settings, $request->get_query_params() ) ) {
			Logger::get_instance()->warning( sprintf( 'Proxy blocked settings read: %s %s', $method, $path ) );
			return new WP_REST_Response( array( 'error' => 'forbidden_setting' ), 403 );
		}

		// Body cap.
		$body     = $request->get_body();
		$max_body = $is_admin ? self::ADMIN_MAX_BODY_BYTES : self::MAX_BODY_BYTES;
		if ( is_string( $body ) && strlen( $body ) > $max_body ) {
			return new WP_REST_Response( array( 'error' => 'payload_too_large' ), 413 );
		}

		// Build upstream URL.
		$base_url     = rtrim( PUSHENGAGE_API_URL, '/' ) . '/';
		$query_params = $request->get_query_params();
		// `path` is part of the route placeholder; remove it from query if WordPress copied it.
		unset( $query_params['path'] );
		// With plain permalinks WordPress routes on ?rest_route=; it is not an API parameter.
		unset( $query_params['rest_route'] );
		// Strip credential-looking query params (defense in depth: refuse to
		// forward anything a client could use to smuggle auth into Adonis).
		foreach ( array_keys( $query_params ) as $param_name ) {
			if ( preg_match( '/^(api_?key|access_?token|auth|authorization|secret|password|token)$/i', $param_name ) ) {
				unset( $query_params[ $param_name ] );
				continue;
			}
			if ( preg_match( '/_(key|token|secret|password)$/i', $param_name ) ) {
				unset( $query_params[ $param_name ] );
			}
		}
		// Non-admins reading settings get only the `name` list that
		// editor_settings_query_allowed() checked, so no other parameter can
		// change which settings come back.
		if ( ! $is_admin && $this->is_settings_read( $method, $path, $settings ) ) {
			$query_params = array( 'name' => $query_params['name'] );
		}

		$upstream_url = $base_url . $path;
		if ( ! empty( $query_params ) ) {
			// WordPress has already decoded these values, and add_query_arg()
			// would append them raw: `&` would split a value into a second
			// parameter (also getting a credential name past the strip
			// above), `#` would cut the query short and `+` would arrive as a
			// space. http_build_query() encodes names and values.
			$query_string = http_build_query( $query_params, '', '&', PHP_QUERY_RFC3986 );
			if ( '' !== $query_string ) {
				$upstream_url .= '?' . $query_string;
			}
		}

		$headers = array(
			'x-pe-client'         => 'WordPress',
			'x-pe-client-version' => get_bloginfo( 'version' ),
			'x-pe-sdk-version'    => PUSHENGAGE_VERSION,
			'Content-Type'        => 'application/json',
		);

		// Server-side API key — never trust the browser for this. Public
		// endpoints get no key.
		if ( ! $is_public ) {
			$api_key = isset( $settings['api_key'] ) ? $settings['api_key'] : '';
			if ( empty( $api_key ) ) {
				return new WP_REST_Response( array( 'error' => 'site_not_connected' ), 503 );
			}
			$headers['x-pe-api-key'] = $api_key;
		}

		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => self::HTTP_TIMEOUT,
			// Never follow redirects: the request carries a credential, and a
			// redirect would re-send it to whatever host the Location names.
			'redirection' => 0,
		);
		// Only attach body for verbs that carry one.
		if ( in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) && is_string( $body ) && '' !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $upstream_url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_REST_Response(
				array(
					'error'   => 'upstream_unreachable',
					'message' => $response->get_error_message(),
				),
				504
			);
		}

		$status       = (int) wp_remote_retrieve_response_code( $response );

		// Redirects are not followed (see 'redirection' above); report one as
		// an upstream error instead of passing it to the browser.
		if ( $status >= 300 && $status < 400 ) {
			return new WP_REST_Response(
				array(
					'error' => array(
						'name'    => 'upstream_redirect',
						'message' => __( 'Upstream returned a redirect.', 'pushengage' ),
						'status'  => $status,
					),
				),
				502
			);
		}

		$content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$body_text    = (string) wp_remote_retrieve_body( $response );

		// CSV exports pass through untouched; serve_csv() writes the body. This
		// runs before the JSON check because a short CSV can parse as JSON.
		if ( $this->is_csv_export( $method, $status, $content_type ) ) {
			$csv_response = new WP_REST_Response( $body_text, $status );
			$csv_response->header( 'Content-Type', self::CSV_CONTENT_TYPE );
			$csv_response->header( 'Content-Disposition', 'attachment; filename="pushengage-export.csv"' );
			return $csv_response;
		}

		$data = null;
		if ( '' !== $body_text ) {
			$decoded = json_decode( $body_text, true );
			if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
				// Upstream returned non-JSON (HTML error page, plain text, etc.).
				// Don't leak the raw upstream body to the client. Shape matches
				// TServerAPIErrorResponse so APIError.ts can surface name/status.
				return new WP_REST_Response(
					array(
						'error' => array(
							'name'    => 'upstream_non_json',
							'message' => __( 'Upstream returned a non-JSON response.', 'pushengage' ),
							'status'  => $status,
						),
					),
					$status >= 400 ? $status : 502
				);
			}
			$data = $decoded;
		}

		// Public endpoints are sent without the key and succeed with any, so
		// their responses say nothing about it and must not clear a real flag.
		if ( ! $is_public ) {
			HttpClient::record_api_key_status( $api_key, $status, $data );
		}

		// Only admins may see the account record PushEngage attaches.
		if ( ! $is_admin && is_array( $data ) && array_key_exists( 'user', $data ) ) {
			$data['user'] = $this->filter_user_for_editor( $data['user'], $settings );
		} elseif ( is_array( $data ) ) {
			// Nothing to rewrite: answer with the body decoded as objects.
			// The associative copy above cannot tell `{}` from `[]`, and an
			// empty object sent back as a list breaks code that sets keys on
			// it and saves it again.
			$data = json_decode( $body_text );
		}

		$rest_response = new WP_REST_Response( $data, $status ? $status : 502 );
		if ( '' !== $content_type && 0 === stripos( $content_type, 'application/json' ) ) {
			$rest_response->header( 'Content-Type', $content_type );
		}
		return $rest_response;
	}

	/**
	 * URL-decode a value until it stops changing.
	 *
	 * @since 4.3.2
	 *
	 * @param string $value Value that may be encoded more than once.
	 * @return string
	 */
	private function fully_decode( $value ) {
		do {
			$previous = $value;
			$value    = rawurldecode( $value );
		} while ( $value !== $previous );

		return $value;
	}

	/**
	 * Reduce the upstream `user` block to EDITOR_USER_FIELDS.
	 *
	 * @since 4.3.2
	 *
	 * @param mixed $user     The `user` value from the upstream response.
	 * @param array $settings Site settings blob.
	 * @return array|null Null when upstream sent no usable user.
	 */
	private function filter_user_for_editor( $user, $settings ) {
		if ( ! is_array( $user ) ) {
			return null;
		}

		$filtered = $this->pick_fields( $user, self::EDITOR_USER_FIELDS );

		// The account's site list, cut down to the connected site.
		$site_id           = isset( $settings['site_id'] ) ? (int) $settings['site_id'] : 0;
		$filtered['sites'] = array();
		if ( isset( $user['sites'] ) && is_array( $user['sites'] ) ) {
			foreach ( $user['sites'] as $site ) {
				if ( is_array( $site ) && isset( $site['site_id'] ) && (int) $site['site_id'] === $site_id ) {
					$filtered['sites'][] = $this->pick_fields(
						$site,
						array(
							'site_id'   => true,
							'site_name' => true,
						)
					);
				}
			}
		}

		return $filtered;
	}

	/**
	 * Keep only the keys of $value named in $fields.
	 *
	 * @since 4.3.2
	 *
	 * @param array $value  Decoded JSON object.
	 * @param array $fields Key => true to keep the value, or a nested array
	 *                      of the same shape to keep part of it.
	 * @return array
	 */
	private function pick_fields( $value, $fields ) {
		$picked = array();
		foreach ( $fields as $key => $rule ) {
			if ( ! array_key_exists( $key, $value ) ) {
				continue;
			}
			if ( true === $rule ) {
				$picked[ $key ] = $value[ $key ];
			} elseif ( is_array( $value[ $key ] ) ) {
				$picked[ $key ] = $this->pick_fields( $value[ $key ], $rule );
			}
		}
		return $picked;
	}

	/**
	 * For non-admin callers, a site settings read must name settings from
	 * EDITOR_SETTING_NAMES. Other requests pass: ALLOWLIST has no write to
	 * site settings, so is_allowed() has already refused those.
	 *
	 * @since 4.3.2
	 *
	 * @param string $method       HTTP method (already upper-cased).
	 * @param string $path         Normalized request path.
	 * @param array  $settings     Site settings blob.
	 * @param array  $query_params Request query parameters.
	 * @return bool
	 */
	private function editor_settings_query_allowed( $method, $path, $settings, $query_params ) {
		if ( ! $this->is_settings_read( $method, $path, $settings ) ) {
			return true;
		}

		$names = isset( $query_params['name'] ) && is_string( $query_params['name'] )
			? array_filter( array_map( 'trim', explode( ',', $query_params['name'] ) ) )
			: array();

		return ! empty( $names ) && ! array_diff( $names, self::EDITOR_SETTING_NAMES );
	}

	/**
	 * Whether the request is `GET sites/{siteId}/settings`.
	 *
	 * @since 4.3.2
	 *
	 * @param string $method   HTTP method (already upper-cased).
	 * @param string $path     Normalized request path.
	 * @param array  $settings Site settings blob.
	 * @return bool
	 */
	private function is_settings_read( $method, $path, $settings ) {
		$site_id = isset( $settings['site_id'] ) ? (int) $settings['site_id'] : 0;
		return 'GET' === $method && rtrim( $path, '/' ) === 'sites/' . $site_id . '/settings';
	}

	/**
	 * Materialize allowlist entries with server-side site/owner ids and match.
	 *
	 * @param string $method   HTTP method (already upper-cased).
	 * @param string $path     Normalized request path (no leading slash).
	 * @param array  $settings Site settings blob (from Options::get_site_settings()).
	 * @param bool   $is_admin Whether the current user has manage_options.
	 * @return bool
	 */
	private function is_allowed( $method, $path, $settings, $is_admin = false ) {
		$site_id  = isset( $settings['site_id'] ) ? (int) $settings['site_id'] : 0;
		$owner_id = isset( $settings['owner_id'] ) ? (int) $settings['owner_id'] : 0;
		if ( ! $site_id || ! $owner_id ) {
			return false;
		}

		if ( $this->is_api_key_write( $method, $path, $site_id ) ) {
			return false;
		}

		$entries = $is_admin ? array_merge( self::ALLOWLIST, self::ADMIN_ALLOWLIST ) : self::ALLOWLIST;

		return $this->matches( $entries, $method, $path, $site_id, $owner_id );
	}

	/**
	 * Whether the request would create or change an API key. The admin app
	 * only lists and revokes keys (GET, DELETE); creating one is done in the
	 * PushEngage dashboard. Refusing the rest keeps a script running in
	 * wp-admin from minting a key that outlives the session, even though
	 * `* sites/{siteId}/{path}` would otherwise allow it.
	 *
	 * Matched case-insensitively, on the `api-keys` prefix and on the fully
	 * decoded path, so variants such as `API-KEYS`, `api-keys;x` or
	 * `%61pi-keys` (which a CDN or the API may decode) are refused too.
	 *
	 * @since 4.3.2
	 *
	 * @param string $method  HTTP method (already upper-cased).
	 * @param string $path    Normalized request path (no leading slash).
	 * @param int    $site_id Connected site id.
	 * @return bool
	 */
	private function is_api_key_write( $method, $path, $site_id ) {
		if ( 'GET' === $method || 'DELETE' === $method ) {
			return false;
		}

		// Decode until stable so double-encoded forms are caught too.
		$path = $this->fully_decode( $path );

		return (bool) preg_match( '#^sites/' . (int) $site_id . '/api-keys(?![a-z0-9_])#iD', $path );
	}

	/**
	 * Whether `METHOD path` matches one of the allowlist entries.
	 *
	 * @param string[] $entries  Allowlist entries (`METHOD path-pattern`).
	 * @param string   $method   HTTP method (already upper-cased).
	 * @param string   $path     Normalized request path (no leading slash).
	 * @param int      $site_id  Connected site id substituted for {siteId}.
	 * @param int      $owner_id Connected owner id substituted for {ownerId}.
	 * @return bool
	 */
	private function matches( $entries, $method, $path, $site_id, $owner_id ) {
		// The admin app calls some endpoints with a trailing slash.
		$path = rtrim( $path, '/' );

		foreach ( $entries as $entry ) {
			list( $entry_method, $entry_path ) = explode( ' ', $entry, 2 );
			if ( '*' !== $entry_method && $entry_method !== $method ) {
				continue;
			}

			$pattern = str_replace(
				array( '{siteId}', '{ownerId}' ),
				array( (string) $site_id, (string) $owner_id ),
				$entry_path
			);

			// D: `$` matches only at the very end, not before a trailing newline.
			// forward() already rejects whitespace; this keeps the match strict
			// if that check ever changes.
			$regex = '#^' . str_replace(
				array( '\\{int\\}', '\\{token\\}', '\\{path\\}' ),
				array( '\\d+', '[A-Za-z0-9._~-]+', '[A-Za-z0-9._~:@!$&\'()*+,;=%-]+(?:/[A-Za-z0-9._~:@!$&\'()*+,;=%-]+)*' ),
				preg_quote( $pattern, '#' )
			) . '$#D';

			if ( preg_match( $regex, $path ) ) {
				return true;
			}
		}
		return false;
	}
}
