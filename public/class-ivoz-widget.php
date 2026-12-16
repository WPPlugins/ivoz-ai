<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end widget:
 *   - registers POST /wp-json/ivoz/v1/session (server-side token mint)
 *   - enqueues the widget only on pages the owner enabled
 *   - prints the widget root in the footer
 */
class Ivoz_Widget {

	const REST_NS = 'ivoz/v1';
	const RL_MAX = 20;                 // sessions per window per IP
	const RL_WINDOW = 600;             // seconds

	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_footer', array( $this, 'root' ) );
	}

	/* ------------------------------------------------------------------ */
	/* REST                                                                */
	/* ------------------------------------------------------------------ */

	public function register_routes() {
		register_rest_route( self::REST_NS, '/session', array(
			'methods'             => 'POST',
			'permission_callback' => array( $this, 'permission' ),
			'callback'            => array( $this, 'create_session' ),
		) );
	}

	/**
	 * Public endpoint — guarded by the REST nonce localized to the widget
	 * script plus a per-IP rate limit. The value it returns (a 2-minute,
	 * origin-scoped token) is the real security boundary.
	 */
	public function permission( WP_REST_Request $req ) {
		$nonce = $req->get_header( 'x_wp_nonce' );
		if ( ! $nonce ) {
			$nonce = $req->get_param( '_wpnonce' );
		}
		if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error( 'ivoz_bad_nonce', __( 'Invalid session request.', 'ivoz-ai' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public function create_session( WP_REST_Request $req ) {
		// Checked first, before anything else — ensure_allowed_origin() below
		// is a real backend write (POST allowed-origins) triggered by any
		// guest picking a different agent, not just by minting a session; it
		// used to run before this check, so it was never actually rate-limited
		// at all and a guest could hammer it at unlimited rate.
		// Every attempt is counted, success or not, and the count + check is
		// one atomic step (see Ivoz_Ratelimit::consume()), so parallel
		// requests can't slip past the limit.
		if ( ! $this->rate_consume() ) {
			return new WP_REST_Response( array( 'error' => 'rate_limited' ), 429 );
		}

		$agent_id = (string) Ivoz_Settings::get( 'agent_id', '' );

		// Agent override — used by the admin preview and by the front-page
		// agent picker. Honoured (for this session only,
		// never persisted) when the caller can manage the site OR the id is one
		// of the account's own active agents. The backend still enforces
		// ownership, so this is defence-in-depth + a clean fallback.
		$override = sanitize_text_field( (string) $req->get_param( 'agent_id' ) );
		if ( '' !== $override && $override !== $agent_id
			&& ( current_user_can( 'manage_options' ) || self::is_own_active_agent( $override ) ) ) {
			$agent_id   = $override;
			$origin_res = Ivoz_Plugin::api()->ensure_allowed_origin( $agent_id, Ivoz_Settings::site_origin() );
			if ( is_wp_error( $origin_res ) ) {
				// e.g. 402 from check_website_limit() (billing_util.py) — the
				// account is at its plan's website limit. Fail here instead of
				// silently continuing into a token mint that would otherwise
				// either 403 (if the agent already has other origins) or, worse,
				// succeed unexpectedly (an agent with zero origins registered
				// is open to any origin server-side).
				return $this->api_error( $origin_res );
			}
		}

		if ( '' === $agent_id ) {
			return new WP_REST_Response( array( 'error' => 'not_configured' ), 503 );
		}

		$api = Ivoz_Plugin::api();

		$context = array(
			'source_url' => esc_url_raw( (string) $req->get_param( 'source_url' ) ),
			'page_title' => sanitize_text_field( (string) $req->get_param( 'page_title' ) ),
			'referrer'   => esc_url_raw( (string) $req->get_param( 'referrer' ) ),
		);
		$meta = array(
			'plugin_version' => IVOZ_VA_VERSION,
			'site_id'        => home_url(),
		);

		$interaction = $api->create_interaction( $agent_id, array_filter( $context ), $meta );
		if ( is_wp_error( $interaction ) ) {
			return $this->api_error( $interaction );
		}
		$iid = (string) ( $interaction['interaction_id'] ?? '' );
		if ( '' === $iid ) {
			return new WP_REST_Response( array( 'error' => 'no_interaction' ), 502 );
		}

		$tok = $api->mint_token( $iid, Ivoz_Settings::site_origin(), 'Visitor' );
		if ( is_wp_error( $tok ) ) {
			return $this->api_error( $tok );
		}

		$ws = $this->build_ws_url( (string) ( $tok['realtime_url'] ?? '' ) );
		if ( '' === $ws ) {
			return new WP_REST_Response( array( 'error' => 'bad_realtime_url' ), 502 );
		}

		return new WP_REST_Response( array(
			'realtime_url'   => $ws,
			'chat_url'       => $this->build_chat_ws_url( $agent_id ),
			'agent_id'       => $agent_id,
			'interaction_id' => $iid,
			'session_id'     => (string) ( $tok['session_id'] ?? '' ),
			'expires_in'     => (int) ( $tok['expires_in'] ?? 120 ),
		), 200 );
	}

	/** scheme://host[:port] the browser should use for the realtime gateways. */
	private function ws_scheme_host() {
		$override = trim( (string) Ivoz_Settings::get( 'realtime_base_url', '' ) );
		$api      = wp_parse_url( $override !== '' ? $override : Ivoz_Plugin::api()->base_url() );
		$host     = isset( $api['host'] ) ? $api['host'] : '';
		if ( '' === $host ) {
			return '';
		}
		if ( ! empty( $api['port'] ) ) {
			$host .= ':' . $api['port'];
		}
		$scheme = ( isset( $api['scheme'] ) && in_array( $api['scheme'], array( 'https', 'wss' ), true ) ) ? 'wss' : 'ws';
		return $scheme . '://' . $host;
	}

	/**
	 * Rebuild the voice gateway URL against the configured API host so the ws
	 * scheme/host follow the REST base (http -> ws, https -> wss). The query
	 * string (demo_id, token, caller_name) comes straight from iVoz.
	 */
	private function build_ws_url( $realtime_url ) {
		if ( '' === $realtime_url ) {
			return '';
		}
		$q = wp_parse_url( $realtime_url, PHP_URL_QUERY );
		if ( ! $q ) {
			return '';
		}
		$base = $this->ws_scheme_host();
		if ( '' === $base ) {
			return '';
		}
		$lang = rawurlencode( (string) Ivoz_Settings::get( 'language', 'English' ) );
		return $base . '/ws/web/?' . $q . '&language=' . $lang;
	}

	/**
	 * Text-chat gateway URL (router/agent_ws_chat.py, /demo/chat/ws/). It
	 * takes only demo_id and reads the query text from JSON frames, so no
	 * token here — same exposure as the voice /ws/web/ endpoint today.
	 *
	 * NOTE: router/website_agent_ws.py's /demo/ws/ (the old path this used
	 * to point at) was repurposed for OpenAI Realtime voice (gpt-realtime-mini)
	 * and is no longer a text endpoint — do not point this back at it.
	 * /demo/chat/ws/ is also plan-gated server-side to Free-plan accounts
	 * (see billing_util.check_free_plan_access_for_bot); a paid-plan agent
	 * will get a WS close 4402 here and should use voice instead.
	 */
	private function build_chat_ws_url( $agent_id ) {
		$base = $this->ws_scheme_host();
		if ( '' === $base || '' === (string) $agent_id ) {
			return '';
		}
		return $base . '/demo/chat/ws/?demo_id=' . rawurlencode( (string) $agent_id );
	}

	private function api_error( WP_Error $e ) {
		$data   = $e->get_error_data();
		$status = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 502;
		if ( $status < 400 || $status >= 600 ) {
			$status = 502;
		}
		return new WP_REST_Response( array(
			'error'  => 'ivoz_api',
			'detail' => $e->get_error_message(),
		), $status );
	}

	/* ------------------------------------------------------------------ */
	/* Rate limit (best-effort, per IP — shared with Ivoz_Selfserve)        */
	/* ------------------------------------------------------------------ */

	/** Count this attempt; false when the caller is over the limit. */
	private function rate_consume() {
		return Ivoz_Ratelimit::consume( 'session', self::RL_MAX, self::RL_WINDOW );
	}

	/* ------------------------------------------------------------------ */
	/* Agent lookup (shared)                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * The account's own *active* agents as [ ['id'=>, 'name'=>], … ], cached
	 * 60s. Only id + name are stored — never the raw /api/bots/list body, which
	 * is unauthenticated and carries every tenant's system prompt.
	 */
	public static function owned_active_agents() {
		$cache_key = 'ivoz_va_agents_' . Ivoz_Settings::account_cache_suffix();
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// GET /api/bots/list is now scoped server-side to the authenticated
		// caller's own bots (see router/bot.py) — this loop is defence-in-depth
		// on top of that, not the only boundary. It must fail CLOSED: an empty
		// $email or an empty $bot['created_by'] used to skip the ownership
		// check entirely and treat every returned bot as "owned", which — back
		// when /list was also unauthenticated and global — let a visitor
		// select and register this site's origin against any account's agent.
		$res   = Ivoz_Plugin::api()->list_agents();
		$email = (string) Ivoz_Settings::get( 'account_email', '' );
		$out   = array();
		if ( '' !== $email && ! is_wp_error( $res ) ) {
			foreach ( (array) $res as $bot ) {
				if ( ! is_array( $bot ) || empty( $bot['id'] ) || empty( $bot['is_active'] ) ) {
					continue;
				}
				if ( empty( $bot['created_by'] ) || strcasecmp( $bot['created_by'], $email ) !== 0 ) {
					continue;
				}
				if ( ! Ivoz_Api::is_this_site_agent( $bot ) ) {
					continue; // created in the dashboard, Shopify or another site
				}
				$out[] = array(
					'id'   => (string) $bot['id'],
					'name' => (string) ( $bot['bot_name'] ?? $bot['id'] ),
				);
			}
			set_transient( $cache_key, $out, 60 );
		}
		return $out;
	}

	public static function is_own_active_agent( $id ) {
		$id = (string) $id;
		foreach ( self::owned_active_agents() as $a ) {
			if ( $a['id'] === $id ) {
				return true;
			}
		}
		return false;
	}

	/** True once the site has completed the Connect step. */
	public static function account_connected() {
		return '' !== (string) Ivoz_Settings::get( 'account_email', '' )
			&& '' !== (string) Ivoz_Settings::get( '_token', '' );
	}

	/**
	 * Whether this site's origin can actually mint sessions for $agent_id —
	 * i.e. whether Widget-tab Save's ensure_allowed_origin() call actually
	 * succeeded, not just whether an agent_id is saved locally. Widget-tab
	 * Save can fail with a 402 (check_website_limit() in billing_util.py, the
	 * account is at its plan's website limit — see class-ivoz-admin.php's
	 * 'plan_limit' notice); without this check the widget still rendered on a
	 * site that was never actually registered, only to fail once a visitor
	 * tried to talk. An agent with no origins registered at all is open to
	 * any origin server-side (see web-session-token in router/onboarding.py),
	 * so that case still shows. Cached 5 min so this doesn't add an API call
	 * to every page view; cleared immediately on Widget-tab Save (see
	 * class-ivoz-admin.php) so a fix (upgrade, free a slot, retry) shows up
	 * right away instead of waiting out the cache.
	 */
	public static function origin_allowed( $agent_id ) {
		$agent_id = (string) $agent_id;
		if ( '' === $agent_id ) {
			return true;
		}
		$key    = 'ivoz_va_origin_ok_' . md5( $agent_id . '|' . Ivoz_Settings::site_origin() );
		$cached = get_transient( $key );
		if ( 'yes' === $cached || 'no' === $cached ) {
			return 'yes' === $cached;
		}

		$res = Ivoz_Plugin::api()->get_allowed_origins( $agent_id );
		// Fail open on a lookup error (network hiccup, etc.) — don't hide the
		// widget over a transient API error; the backend still enforces this
		// for real at session-mint time regardless of what this shows.
		$ok = true;
		if ( ! is_wp_error( $res ) && is_array( $res ) ) {
			$allowed = (array) ( $res['allowed_origins'] ?? array() );
			if ( $allowed ) {
				$ok = in_array( Ivoz_Settings::site_origin(), $allowed, true );
			}
		}
		set_transient( $key, $ok ? 'yes' : 'no', 5 * MINUTE_IN_SECONDS );
		return $ok;
	}

	/**
	 * Whether the "Powered by iVoz" badge should show in the widget.
	 *
	 * WordPress.org's guidelines require any "Powered by X" credit link to
	 * default OFF and be a genuine site-owner opt-in — never something only
	 * a paid upgrade can turn off. This used to be tied to the connected
	 * account's plan (shown by default for Free/Starter, hidden only once
	 * the plan allowed removal), which doesn't satisfy that: a site owner
	 * on the free tier had no way to hide it themselves regardless of their
	 * own preference. It's now a plain per-site setting the owner controls
	 * on the Widget tab, defaulting to OFF, with no plan-based override —
	 * the connected account's plan no longer has any say in whether this
	 * shows.
	 */
	public static function show_branding() {
		return (bool) Ivoz_Settings::get( 'show_branding', false );
	}

	/**
	 * The full `IvozWidget` JS payload. Single source of truth for both the
	 * front-end enqueue and the admin-preview localizer; also returned by
	 * GET /wp-json/ivoz/v1/boot with a fresh nonce (cache-proof).
	 */
	public static function localize_data() {
		return array(
			'endpoint'        => rest_url( self::REST_NS . '/session' ),
			'restBase'        => rest_url( self::REST_NS . '/' ),
			'nonce'           => wp_create_nonce( 'wp_rest' ),
			'workletUrl'      => IVOZ_VA_URL . 'public/assets/ivoz-worklet.js',
			'ctaText'         => (string) Ivoz_Settings::get( 'cta_text' ),
			'position'        => (string) Ivoz_Settings::get( 'position' ),
			'accent'          => (string) Ivoz_Settings::get( 'accent_color' ),
			'consentText'     => (string) Ivoz_Settings::get( 'consent_text' ),
			'fallback'        => array(
				'label' => (string) Ivoz_Settings::get( 'fallback_cta_label' ),
				'url'   => (string) Ivoz_Settings::get( 'fallback_cta_url' ),
			),
			'selfServe'       => true,
			'mode'            => (string) Ivoz_Settings::get( 'interaction_mode', 'voice' ),
			'language'        => (string) Ivoz_Settings::get( 'language', 'English' ),
			'showBranding'    => self::show_branding(),
			'i18n'            => self::i18n_strings(),
			// Only meaningful when this runs during a normal page render (the
			// initial wp_localize_script call) — see the JS-side note in
			// _ensureBoot() for why a REST-context call (GET /boot) can't
			// answer this reliably and must never overwrite it.
			'isLoggedIn'      => is_user_logged_in(),
		);
	}

	private static function i18n_strings() {
		return array(
			'start'       => __( 'Start conversation', 'ivoz-ai' ),
			'requesting'  => __( 'Requesting microphone…', 'ivoz-ai' ),
			'connecting'  => __( 'Connecting…', 'ivoz-ai' ),
			'listening'   => __( 'Listening…', 'ivoz-ai' ),
			'speaking'    => __( 'Assistant is speaking…', 'ivoz-ai' ),
			'completed'   => __( 'Conversation ended.', 'ivoz-ai' ),
			'micDenied'   => __( 'Microphone access is needed to talk. You can still reach us below.', 'ivoz-ai' ),
			'error'       => __( 'The voice assistant is unavailable right now.', 'ivoz-ai' ),
			'mute'        => __( 'Mute', 'ivoz-ai' ),
			'unmute'      => __( 'Unmute', 'ivoz-ai' ),
			'end'         => __( 'End', 'ivoz-ai' ),
			'close'       => __( 'Close', 'ivoz-ai' ),
			'micHint'     => __( 'Your browser will ask to use the microphone.', 'ivoz-ai' ),
			// Self-serve agent picker
			'chooseAgent'  => __( 'Choose an agent to talk to', 'ivoz-ai' ),
			'noAgents'     => __( 'No agents available yet.', 'ivoz-ai' ),
			'loading'      => __( 'Loading…', 'ivoz-ai' ),
			'retry'        => __( 'Refresh', 'ivoz-ai' ),
			// Voice / chat mode
			'startChat'    => __( 'Start chat', 'ivoz-ai' ),
			'pickVoice'    => __( '🎤  Voice', 'ivoz-ai' ),
			'pickChat'     => __( '💬  Chat', 'ivoz-ai' ),
			'pickMode'     => __( 'How would you like to talk?', 'ivoz-ai' ),
			'chatReady'    => __( 'Connected — type your question.', 'ivoz-ai' ),
			'typeMessage'  => __( 'Type your message…', 'ivoz-ai' ),
			'send'         => __( 'Send', 'ivoz-ai' ),
			'thinking'     => __( 'Assistant is typing…', 'ivoz-ai' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Front-end assets                                                    */
	/* ------------------------------------------------------------------ */

	private function should_show() {
		if ( is_admin() || is_feed() || is_embed() ) {
			return false;
		}
		// Render when there is a published agent OR the account is connected —
		// the agent picker still works when no site-default agent is set.
		$agent_id = (string) Ivoz_Settings::get( 'agent_id', '' );
		if ( '' === $agent_id && ! self::account_connected() ) {
			return false;
		}
		// A site-default agent is only usable here if this origin actually made
		// it into the agent's allowed_origins (Widget-tab Save can fail on the
		// plan's website limit — see origin_allowed()'s docblock). Showing the
		// widget on a site that was never registered just leads to a visitor
		// clicking in and hitting a dead end.
		if ( '' !== $agent_id && ! self::origin_allowed( $agent_id ) ) {
			return false;
		}
		$mode = (string) Ivoz_Settings::get( 'display', 'all' );
		if ( 'front' === $mode ) {
			return is_front_page();
		}
		if ( 'ids' === $mode ) {
			$ids = array_filter( array_map( 'absint', explode( ',', (string) Ivoz_Settings::get( 'page_ids', '' ) ) ) );
			return in_array( (int) get_queried_object_id(), $ids, true );
		}
		return true; // all
	}

	public function enqueue() {
		if ( ! $this->should_show() ) {
			return;
		}

		wp_enqueue_style( 'ivoz-va-widget', IVOZ_VA_URL . 'public/assets/ivoz-widget.css', array(), IVOZ_VA_VERSION );
		wp_enqueue_script( 'ivoz-va-widget', IVOZ_VA_URL . 'public/assets/ivoz-widget.js', array(), IVOZ_VA_VERSION, true );

		wp_localize_script( 'ivoz-va-widget', 'IvozWidget', self::localize_data() );
	}

	public function root() {
		if ( ! $this->should_show() ) {
			return;
		}
		echo '<div id="ivoz-voice-widget-root" aria-live="polite"></div>';
	}
}
