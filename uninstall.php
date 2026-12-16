<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 * Removes only local WordPress state. iVoz cloud data (agent, interactions) is
 * never touched — the site owner manages that in the iVoz dashboard.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'ivoz_voice_agent_settings' );

// Per-IP rate-limit counters created by the session endpoint (and the
// transients older versions used). There is no
// WordPress API to delete transients by name pattern (only by exact key),
// and there can be an unbounded number of these — one per IP that has ever
// hit the rate limiter, with no way to enumerate them in advance — so a
// direct query is the only way to sweep them all on uninstall. Caching
// doesn't apply to a DELETE, and there's nothing left to cache once the
// plugin (and this option row) is gone.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '\_transient\_ivoz\_va\_rl\_%'
	    OR option_name LIKE '\_transient\_timeout\_ivoz\_va\_rl\_%'
	    OR option_name LIKE 'ivoz\_va\_rlc\_%'"
);
