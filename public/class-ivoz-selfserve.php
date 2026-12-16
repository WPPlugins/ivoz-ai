<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-page self-serve: lets an anonymous visitor pick one of the account's
 * agents and talk to it — all from the widget panel.
 *
 * Routes (namespace ivoz/v1, shared with Ivoz_Widget):
 *   GET  /boot     fresh nonce + widget config (uncached — survives page cache)
 *   GET  /agents   the account's active agents (id + name only)
 *
 * Agent creation from the public widget was removed — new agents are built
 * from the "iVoz → Create Agent" admin screen (Ivoz_Onboarding).
 */
class Ivoz_Selfserve {

	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		$ns = Ivoz_Widget::REST_NS;

		register_rest_route( $ns, '/boot', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( $this, 'boot' ),
		) );

		// No nonce gate — this lists the site's own connected-account agents
		// (public id + name only, no per-visitor data), same trust level as
		// /boot. A nonce here actively breaks the flow for anyone who is ALSO
		// logged into wp-admin in the same browser: WordPress's REST cookie
		// check only trusts a cookie-authenticated identity for a request
		// that carries an ALREADY-valid nonce, so the very first nonce this
		// widget gets (minted by hitting /boot, itself a REST call, before
		// any nonce exists yet) is created under an anonymous identity even
		// when the browser's cookie says "logged in" — verifying that
		// anonymous-minted nonce against the now-cookie-resolved identity on
		// the next request (this one) then fails with a 403 from WordPress
		// core itself (rest_cookie_invalid_nonce), before our own code even
		// runs. /boot sidesteps this by requiring no nonce at all; /agents
		// does the same since it has nothing to protect.
		register_rest_route( $ns, '/agents', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( $this, 'agents' ),
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Endpoints                                                           */
	/* ------------------------------------------------------------------ */

	/** Fresh nonce + full widget config. Never cached. */
	public function boot() {
		$resp = new WP_REST_Response( Ivoz_Widget::localize_data(), 200 );
		$resp->header( 'Cache-Control', 'no-store, max-age=0' );
		return $resp;
	}

	public function agents() {
		if ( ! Ivoz_Widget::account_connected() ) {
			return new WP_REST_Response( array( 'agents' => array() ), 200 );
		}
		return new WP_REST_Response( array( 'agents' => Ivoz_Widget::owned_active_agents() ), 200 );
	}
}
