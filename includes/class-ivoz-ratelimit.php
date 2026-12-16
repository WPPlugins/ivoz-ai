<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Best-effort per-IP rate limiter. Not proxy / X-Forwarded-For aware — a
 * determined caller can rotate IPs. Used as one layer among several
 * (short-lived origin-scoped tokens, backend origin allow-list, site-wide caps).
 *
 * Counting is atomic: every hit is a single `UPDATE … SET option_value =
 * option_value + 1` on a counter row, so concurrent requests can never lose
 * increments the way a get_transient() + set_transient() pair could.
 *
 * Windows are fixed. A counter row's name carries the Unix time its window
 * ends (10 digits, zero-padded, right after the prefix), so expired rows are
 * exactly the names between PREFIX and PREFIX . <now>, found with a plain
 * range comparison (no LIKE) and swept now and then.
 */
class Ivoz_Ratelimit {

	const PREFIX = 'ivoz_va_rlc_';

	/**
	 * Record one hit for this IP in $bucket and report whether it is still
	 * within the limit. Counting and checking happen in one step, so there is
	 * no gap between "check" and "record" for parallel requests to slip through.
	 *
	 * @param string $bucket Counter name.
	 * @param int    $max    Hits allowed per window.
	 * @param int    $window Window length in seconds.
	 * @return bool True when this hit is allowed, false when over the limit.
	 */
	public static function consume( $bucket, $max, $window ) {
		return self::increment( self::ip_key( $bucket ), $window ) <= (int) $max;
	}

	/** Counter id for this IP + bucket (the IP is hashed, never stored). */
	private static function ip_key( $bucket ) {
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$bucket = preg_replace( '/[^a-z0-9_]/i', '', (string) $bucket );
		return $bucket . '_' . md5( $ip );
	}

	/**
	 * Atomically add one to the counter for the current window and return
	 * the new value.
	 *
	 * Direct queries are needed here: the Options API has no atomic
	 * increment (and add_option() overwrites the value on a duplicate key),
	 * and caching a counter would defeat its purpose.
	 */
	private static function increment( $id, $window ) {
		global $wpdb;

		$window  = max( 1, (int) $window );
		$expires = ( intdiv( time(), $window ) + 1 ) * $window;
		$name    = self::PREFIX . sprintf( '%010d', $expires ) . '_' . $id;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$bumped = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s",
				$name
			)
		);

		if ( ! $bumped ) {
			// First hit in this window: create the row at 1. If a parallel
			// request created it first, the INSERT fails on the unique
			// option_name key and we increment that row instead — no hit is
			// ever lost or overwritten.
			$suppress = $wpdb->suppress_errors( true );
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')",
					$name
				)
			);
			$wpdb->suppress_errors( $suppress );
			if ( ! $inserted ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s",
						$name
					)
				);
			}
		}

		// Read back. Another request may have incremented in between; that can
		// only over-count, never under-count, which is the safe side.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$name
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( 1 === wp_rand( 1, 50 ) ) {
			self::sweep();
		}
		return $count;
	}

	/** Delete counter rows whose window has ended. */
	public static function sweep() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk delete by name pattern; no Options API equivalent
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name >= %s AND option_name < %s",
				self::PREFIX,
				self::PREFIX . sprintf( '%010d', time() )
			)
		);
	}
}
