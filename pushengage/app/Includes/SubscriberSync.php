<?php

namespace Pushengage\Includes;

use Pushengage\Integrations\Helpers as IntegrationHelpers;
use Pushengage\Logger;
use Pushengage\Utils\Helpers;
use Pushengage\Utils\NamedLock;
use Pushengage\Utils\ArrayHelper;
use Pushengage\Utils\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Subscriber Sync Class
 *
 * @since 4.0.10
 */
class SubscriberSync {
	/**
	 * Prefix of the user-meta rows that index subscriber ids.
	 *
	 * The ids of a user are stored together in one serialized
	 * `pushengage_subscriber_ids` row, which cannot be searched by id without
	 * reading every row. Each id therefore also gets its own row, with a hash
	 * of the id in the meta key, so "which users hold this id" is answered
	 * from the meta_key index.
	 *
	 * @since 4.3.2
	 */
	const INDEX_META_PREFIX = 'pushengage_sid_';

	/**
	 * Option set once every existing `pushengage_subscriber_ids` row has its
	 * index rows. Until then lookups fall back to scanning the serialized rows.
	 *
	 * @since 4.3.2
	 */
	const INDEX_READY_OPTION = 'pushengage_sid_index_ready';

	/**
	 * Option holding the last usermeta row the backfill has indexed.
	 *
	 * @since 4.3.2
	 */
	const INDEX_CURSOR_OPTION = 'pushengage_sid_index_cursor';

	/**
	 * Cron hook that indexes the ids saved by earlier versions.
	 *
	 * @since 4.3.2
	 */
	const INDEX_BACKFILL_HOOK = 'pushengage_backfill_subscriber_index';

	/**
	 * Default number of different subscriber ids a user can claim in 24 hours.
	 *
	 * A claim moves the id away from any other user, and the server cannot
	 * check that the id belongs to the caller's browser. A person signs in on
	 * a few browsers a day at most, so a low limit costs real users nothing
	 * and bounds how many ids one account could take from others.
	 *
	 * @since 4.3.2
	 */
	const CLAIM_DAILY_LIMIT = 5;

	/**
	 * Prefix of the per-user transient that records the day's claims.
	 *
	 * @since 4.3.2
	 */
	const CLAIM_TRANSIENT_PREFIX = 'pushengage_sid_claims_';

	/**
	 * allow_claim() results: the first claim of an id in the current window,
	 * and a later claim of the same id.
	 *
	 * @since 4.3.2
	 */
	const CLAIM_NEW    = 'new';
	const CLAIM_REPEAT = 'repeat';

	/**
	 * Count a claim of a subscriber id against the user's daily limit.
	 *
	 * Claiming the same id again in the window is not counted twice. The
	 * check and the count run under a per-user database lock, so parallel
	 * requests cannot all read the same count and each pass the limit.
	 *
	 * @since 4.3.2
	 *
	 * @param int    $user_id       The claiming user.
	 * @param string $subscriber_id The subscriber id.
	 * @return string|false CLAIM_NEW for the first claim of this id in the
	 *                      window, CLAIM_REPEAT for a later one, false when
	 *                      the user has reached the limit.
	 */
	private static function allow_claim( $user_id, $subscriber_id ) {
		/**
		 * Filters how many different subscriber ids one user can claim in
		 * 24 hours.
		 *
		 * @since 4.3.2
		 *
		 * @param int $limit   Claims per user per 24 hours.
		 * @param int $user_id The claiming user.
		 */
		$limit = max( 0, (int) apply_filters( 'pushengage_subscriber_claim_daily_limit', self::CLAIM_DAILY_LIMIT, $user_id ) );

		$key = self::CLAIM_TRANSIENT_PREFIX . (int) $user_id;

		$lock = NamedLock::acquire( $key );
		if ( false === $lock ) {
			// Another request of this user held the lock too long. Refuse
			// rather than risk going over the limit; the script retries.
			return false;
		}

		$claim = self::count_claim( $key, $limit, $subscriber_id );
		NamedLock::release( $lock );

		return $claim;
	}

	/**
	 * Read, check and update a user's claims for the current window. Call
	 * with the user's claim lock held.
	 *
	 * @since 4.3.2
	 *
	 * @param string $key           Transient key of the user's claims.
	 * @param int    $limit         Claims per 24 hours.
	 * @param string $subscriber_id The subscriber id being claimed.
	 * @return string|false CLAIM_NEW, CLAIM_REPEAT, or false when the limit
	 *                      is reached.
	 */
	private static function count_claim( $key, $limit, $subscriber_id ) {
		$claims = get_transient( $key );
		if ( ! is_array( $claims ) || ! isset( $claims['start'], $claims['ids'] ) || ! is_array( $claims['ids'] ) || ( (int) $claims['start'] + DAY_IN_SECONDS ) <= time() ) {
			$claims = array(
				'start' => time(),
				'ids'   => array(),
			);
		}

		$hash = md5( (string) $subscriber_id );
		if ( in_array( $hash, $claims['ids'], true ) ) {
			return self::CLAIM_REPEAT;
		}

		if ( count( $claims['ids'] ) >= $limit ) {
			return false;
		}

		$claims['ids'][] = $hash;
		set_transient( $key, $claims, max( 1, ( (int) $claims['start'] + DAY_IN_SECONDS ) - time() ) );
		return self::CLAIM_NEW;
	}

	/**
	 * Register the index backfill. Runs for every request, because cron
	 * requests are logged out and never construct this class.
	 *
	 * @since 4.3.2
	 *
	 * @return void
	 */
	public static function register_index_backfill() {
		add_action( self::INDEX_BACKFILL_HOOK, array( __CLASS__, 'backfill_index' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule_index_backfill' ) );
	}

	/**
	 * Schedule the backfill until it has finished. A run that died part-way
	 * is picked up again here and continues from the saved cursor.
	 *
	 * @since 4.3.2
	 *
	 * @return void
	 */
	public static function maybe_schedule_index_backfill() {
		if ( get_option( self::INDEX_READY_OPTION ) ) {
			return;
		}

		if ( ! wp_next_scheduled( self::INDEX_BACKFILL_HOOK ) ) {
			wp_schedule_single_event( time(), self::INDEX_BACKFILL_HOOK );
		}
	}

	/**
	 * Write index rows for the subscriber ids saved by earlier versions.
	 *
	 * Works through the `pushengage_subscriber_ids` rows in batches, for about
	 * 20 seconds per run, and schedules itself again until none are left.
	 *
	 * @since 4.3.2
	 *
	 * @return void
	 */
	public static function backfill_index() {
		global $wpdb;

		if ( get_option( self::INDEX_READY_OPTION ) ) {
			return;
		}

		$started = time();
		$cursor  = (int) get_option( self::INDEX_CURSOR_OPTION, 0 );

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT umeta_id, user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND umeta_id > %d ORDER BY umeta_id ASC LIMIT %d",
					'pushengage_subscriber_ids',
					$cursor,
					200
				)
			);

			if ( empty( $rows ) ) {
				update_option( self::INDEX_READY_OPTION, 1, true );
				delete_option( self::INDEX_CURSOR_OPTION );
				return;
			}

			foreach ( $rows as $row ) {
				$ids = maybe_unserialize( $row->meta_value );
				foreach ( (array) $ids as $subscriber_id ) {
					if ( is_string( $subscriber_id ) && '' !== $subscriber_id ) {
						update_user_meta( (int) $row->user_id, self::get_index_key( $subscriber_id ), 1 );
					}
				}
				$cursor = (int) $row->umeta_id;
			}

			update_option( self::INDEX_CURSOR_OPTION, $cursor, false );

			if ( ( time() - $started ) >= 20 ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::INDEX_BACKFILL_HOOK );
				return;
			}
		}
	}

	/**
	 * Meta key of the index row for a subscriber id.
	 *
	 * @since 4.3.2
	 *
	 * @param string $subscriber_id The subscriber id.
	 * @return string
	 */
	private static function get_index_key( $subscriber_id ) {
		return self::INDEX_META_PREFIX . md5( (string) $subscriber_id );
	}

	/**
	 * Class constructor.
	 *
	 * @since 4.0.10
	 */
	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_user_sync_script' ) );
		add_action( 'wp_ajax_pe_subscriber_sync', array( $this, 'sync_subscriber_data' ) );
	}

	/**
	 * Enqueue WP User Sync script.
	 *
	 * @since 4.0.10
	 * @return void
	 */
	public function enqueue_user_sync_script() {
		wp_register_script(
			'pushengage-subscriber-sync',
			PUSHENGAGE_PLUGIN_URL . 'assets/js/subscriber-sync.js',
			array( 'pushengage-sdk-init' ),
			PUSHENGAGE_VERSION,
			array(
				'in_footer' => true,
				'strategy' => 'defer',
			)
		);

		$user_id = get_current_user_id();
		$subscriber_ids = get_user_meta( $user_id, 'pushengage_subscriber_ids', true );
		if ( empty( $subscriber_ids ) ) {
			$subscriber_ids = array();
		}

		$site_settings = Options::get_site_settings();
		$enabled_leads_segment = ArrayHelper::get( $site_settings, 'enabled_leads_segment', false );

		$localized_data = array(
			'ajaxUrl'               => admin_url( 'admin-ajax.php' ),
			'siteTimezone'          => Helpers::get_wp_timezone_string(),
			'nonce'                 => wp_create_nonce( 'pushengage_subscriber_sync_nonce' ),
			'subscriber_ids'        => $subscriber_ids,
			'enabled_leads_segment' => $enabled_leads_segment,
			// Per-user marker the script stores with the subscriber id once
			// this user has claimed it, so a browser re-claims its
			// subscription when a different user logs in, even when the id
			// is already saved for them.
			'claim_key'             => substr( wp_hash( 'pushengage_subscriber_claim_' . $user_id ), 0, 16 ),
		);

		wp_localize_script(
			'pushengage-subscriber-sync',
			'pushengageSubscriberSync',
			$localized_data
		);

		wp_enqueue_script( 'pushengage-subscriber-sync' );
	}

	/**
	 * Ajax handler for synching subscriber data
	 *
	 * @since 4.0.10
	 *
	 * @return void
	 */
	public function sync_subscriber_data() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'pushengage_subscriber_sync_nonce' ) ) {
			wp_send_json_error( __( 'Nonce verification failed.', 'pushengage' ), 403 );
			return;
		}

		$user_id = get_current_user_id();
		if ( empty( $user_id ) ) {
			wp_send_json_error( __( 'User not logged in.', 'pushengage' ), 403 );
			return;
		}

		// PushEngage subscriber ids are short opaque strings (UUIDs/hashes).
		// Cap to 64 chars so a hostile or buggy client cannot bloat the
		// pushengage_subscriber_ids user-meta row to arbitrary size.
		$max_subscriber_id_len = 64;
		$new_subscriber_id     = isset( $_POST['add_id'] )
			? substr( sanitize_text_field( wp_unslash( $_POST['add_id'] ) ), 0, $max_subscriber_id_len )
			: '';
		$remove_subscriber_id  = isset( $_POST['remove_id'] )
			? substr( sanitize_text_field( wp_unslash( $_POST['remove_id'] ) ), 0, $max_subscriber_id_len )
			: '';

		$subscriber_ids = get_user_meta( $user_id, 'pushengage_subscriber_ids', true );
		if ( empty( $subscriber_ids ) ) {
			$subscriber_ids = array();
		}
		$subscriber_ids  = (array) $subscriber_ids;
		$ids_before_sync = $subscriber_ids;

		// Over the daily claim limit the id is not attached or detached. The
		// removal below still runs. The reply says the claim was skipped, so
		// the script does not record it as done and sends it again later.
		$claim         = empty( $new_subscriber_id ) ? '' : self::allow_claim( $user_id, $new_subscriber_id );
		$claim_skipped = false === $claim;
		if ( $claim_skipped ) {
			Logger::get_instance()->warning( 'Subscriber id claim skipped: user #' . $user_id . ' reached the daily claim limit' );
			$new_subscriber_id = '';
		}

		if ( ! empty( $remove_subscriber_id ) && in_array( $remove_subscriber_id, $subscriber_ids, true ) ) {
			$subscriber_ids = array_diff( $subscriber_ids, array( $remove_subscriber_id ) );
		}

		if ( ! empty( $new_subscriber_id ) && ! in_array( $new_subscriber_id, $subscriber_ids, true ) ) {
			$subscriber_ids[] = $new_subscriber_id;
		}

		// A browser subscription belongs to whoever is logged in now. Detach it
		// from any other user, so a shared browser stops receiving the previous
		// user's order notifications.
		// A repeat of a claim made in this window was detached the first
		// time. Until the index backfill finishes the lookup is a scan of
		// every saved list, so it is not run again for a repeat.
		if ( ! empty( $new_subscriber_id ) && ( self::CLAIM_NEW === $claim || get_option( self::INDEX_READY_OPTION ) ) ) {
			self::detach_subscriber_from_other_users( $new_subscriber_id, $user_id );
		}

		// Keep only the latest 5 ids
		if ( count( $subscriber_ids ) > 5 ) {
			$subscriber_ids = array_slice( $subscriber_ids, -5 );
		}

		if ( empty( $subscriber_ids ) ) {
			delete_user_meta( $user_id, 'pushengage_subscriber_ids' );
		} else {
			update_user_meta( $user_id, 'pushengage_subscriber_ids', $subscriber_ids );
		}

		// Keep the per-id index rows in step with the saved list.
		foreach ( array_diff( $ids_before_sync, $subscriber_ids ) as $dropped_id ) {
			delete_user_meta( $user_id, self::get_index_key( $dropped_id ) );
		}
		foreach ( $subscriber_ids as $kept_id ) {
			update_user_meta( $user_id, self::get_index_key( $kept_id ), 1 );
		}

		wp_send_json_success(
			array(
				'subscriber_ids' => $subscriber_ids,
				'claim_skipped'  => $claim_skipped,
			)
		);
	}

	/**
	 * Remove a subscriber id from every user except the given one.
	 *
	 * @since 4.3.2
	 *
	 * @param string $subscriber_id The subscriber id.
	 * @param int    $keep_user_id  The user that keeps it.
	 * @return void
	 */
	private static function detach_subscriber_from_other_users( $subscriber_id, $keep_user_id ) {
		global $wpdb;

		$index_key = self::get_index_key( $subscriber_id );

		if ( get_option( self::INDEX_READY_OPTION ) ) {
			// Every saved id has an index row, so the meta_key index answers this.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$user_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND user_id != %d",
					$index_key,
					$keep_user_id
				)
			);
		} else {
			// The backfill of ids saved by earlier versions has not finished,
			// so the index may miss a user. Scan the serialized rows instead,
			// where each value is quoted. The LIKE compare escapes the value
			// and adds the wildcards itself.
			$user_ids = get_users(
				array(
					'fields'       => 'ID',
					'number'       => -1,
					'exclude'      => array( $keep_user_id ),
					'meta_key'     => 'pushengage_subscriber_ids', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'   => '"' . $subscriber_id . '"', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_compare' => 'LIKE',
				)
			);
		}

		foreach ( array_unique( array_map( 'intval', $user_ids ) ) as $other_user_id ) {
			// Also clears an index row left behind for an id the user no
			// longer holds.
			delete_user_meta( $other_user_id, $index_key );

			$ids = get_user_meta( $other_user_id, 'pushengage_subscriber_ids', true );
			if ( ! is_array( $ids ) || ! in_array( $subscriber_id, $ids, true ) ) {
				continue;
			}

			$ids = array_values( array_diff( $ids, array( $subscriber_id ) ) );
			if ( empty( $ids ) ) {
				delete_user_meta( $other_user_id, 'pushengage_subscriber_ids' );
			} else {
				update_user_meta( $other_user_id, 'pushengage_subscriber_ids', $ids );
			}

			// A record of every move, so an unexpected one can be traced.
			Logger::get_instance()->info( 'Push subscription moved from user #' . $other_user_id . ' to user #' . $keep_user_id . ' (id ending ' . substr( $subscriber_id, -6 ) . ')' );
		}
	}
}
