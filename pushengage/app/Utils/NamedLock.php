<?php
namespace Pushengage\Utils;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Database named locks (MySQL GET_LOCK), for a check and a write that must
 * not run in two requests at once.
 *
 * @since 4.3.2
 */
class NamedLock {
	/**
	 * Seconds to wait for a lock another request holds.
	 *
	 * @since 4.3.2
	 */
	const WAIT_SECONDS = 5;

	/**
	 * Take a lock.
	 *
	 * @since 4.3.2
	 *
	 * @param string $key What the lock protects, e.g. a transient key.
	 * @return string|null|false Lock name when taken, null when the database
	 *                           has no named locks (the caller goes ahead
	 *                           unlocked), false when the wait timed out.
	 */
	public static function acquire( $key ) {
		global $wpdb;

		// Named locks are shared by every site on the database server, so the
		// name carries the table prefix. It is hashed to stay within MySQL's
		// 64-character limit for lock names.
		$name = 'pushengage_' . md5( $wpdb->prefix . $key );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, self::WAIT_SECONDS ) );

		if ( null === $result ) {
			return null;
		}
		return '1' === (string) $result ? $name : false;
	}

	/**
	 * Release a lock taken by acquire().
	 *
	 * @since 4.3.2
	 *
	 * @param string|null|false $name What acquire() returned.
	 * @return void
	 */
	public static function release( $name ) {
		global $wpdb;

		if ( $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		}
	}
}
