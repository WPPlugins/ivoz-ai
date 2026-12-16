<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-side HTTP client for the iVoz REST API.
 *
 * All calls run in PHP (wp_remote_*), so the permanent credential/JWT never
 * reaches the browser. iVoz auth is email + password -> a 1-day JWT
 * (router/user.py:67); this client caches the token and re-logs-in on 401.
 *
 * Every public method returns either the decoded body (array) or a WP_Error.
 */
class Ivoz_Api {

	/** @var string */
	private $base;

	/** Raw body of the last HTTP response raw() saw — see last_typed_response(). */
	private $last_raw_body = '';

	public function __construct( $base_url = null ) {
		$base = $base_url ? $base_url : Ivoz_Settings::get( 'api_base_url' );
		$this->base = untrailingslashit( trim( (string) $base ) );
	}

	public function base_url() {
		return $this->base;
	}

	/**
	 * The last response body decoded WITHOUT forcing objects to arrays
	 * (json_decode(..., false)) — JSON objects become stdClass, real JSON
	 * arrays stay PHP arrays, unlike the assoc decode every other method
	 * here works with. That distinction is otherwise lost: a JSON object
	 * with sequential integer-string keys, e.g. {"0":"a","1":"b"}, decodes
	 * under assoc=true to the exact same PHP array as ["a","b"]. Used by
	 * origin_list() callers to catch that case. May be stale/unrelated if
	 * called anywhere other than right after the request it corresponds to.
	 *
	 * @return mixed
	 */
	public function last_typed_response() {
		return json_decode( $this->last_raw_body, false );
	}

	/* ---------------------------------------------------------------------- */
	/* Auth                                                                    */
	/* ---------------------------------------------------------------------- */

	/**
	 * Exchange stored email/password for a fresh JWT and cache it.
	 *
	 * @return true|WP_Error
	 */
	public function login() {
		$email    = (string) Ivoz_Settings::get( 'account_email', '' );
		$password = (string) Ivoz_Settings::get( 'account_password', '' );

		if ( '' === $email || '' === $password ) {
			return new WP_Error( 'ivoz_no_credentials', __( 'Enter your iVoz email and password first.', 'ivoz-ai' ) );
		}

		$res = $this->raw( 'POST', '/api/user/login/', array(
			'email'    => $email,
			'password' => $password,
		), false );

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$token = isset( $res['token'] ) ? (string) $res['token'] : '';
		if ( '' === $token ) {
			return new WP_Error( 'ivoz_login_failed', __( 'iVoz did not return a token — check your credentials and API URL.', 'ivoz-ai' ) );
		}

		Ivoz_Settings::update( array(
			'_token'          => $token,
			// JWT lives 1 day server-side; refresh a little early.
			'_token_expires'  => time() + ( 20 * HOUR_IN_SECONDS ),
			// Which host this token is actually valid for — see token().
			'_token_base_url' => $this->base,
		) );

		return true;
	}

	/**
	 * Create a brand-new iVoz account (unauthenticated).
	 * router/user.py:/api/user/register/ -> { token, user_id, name }.
	 *
	 * @param array $fields first_name,last_name,email,phone_number,password,company_name,address,city,state[,role]
	 * @return array|WP_Error
	 */
	public function register( array $fields ) {
		return $this->raw( 'POST', '/api/user/register/', $fields, false );
	}

	private function token() {
		$token     = (string) Ivoz_Settings::get( '_token', '' );
		$expires   = (int) Ivoz_Settings::get( '_token_expires', 0 );
		$token_for = (string) Ivoz_Settings::get( '_token_base_url', '' );
		// A cached token from a previous host (e.g. a failed account switch
		// that changed api_base_url) must never be sent to this one — force
		// a fresh login against $this->base rather than reuse it.
		if ( '' === $token || $expires < time() || $token_for !== $this->base ) {
			$ok = $this->login();
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$token = (string) Ivoz_Settings::get( '_token', '' );
		}
		return $token;
	}

	/* ---------------------------------------------------------------------- */
	/* Endpoints used by the plugin                                            */
	/* ---------------------------------------------------------------------- */

	/** GET /api/bots/list — the authenticated caller's own agents (router/bot.py
	 *  scopes it server-side by created_by). owned_active_agents() still
	 *  filters again client-side as defence-in-depth, not as the boundary. */
	public function list_agents() {
		return $this->request( 'GET', '/api/bots/list' );
	}

	/** POST /api/v1/agents/{id}/allowed-origins */
	public function set_allowed_origins( $agent_id, array $origins ) {
		return $this->request( 'POST', '/api/v1/agents/' . rawurlencode( $agent_id ) . '/allowed-origins', array(
			'origins' => array_values( $origins ),
		) );
	}

	/** GET /api/v1/agents/{id}/allowed-origins */
	public function get_allowed_origins( $agent_id ) {
		return $this->request( 'GET', '/api/v1/agents/' . rawurlencode( $agent_id ) . '/allowed-origins' );
	}

	/**
	 * GET /api/v1/agents/allowed-origins -> { agents: [ { agent_id, agent_name,
	 * is_active, allowed_origins }, … ] } — every agent on this account with
	 * its own origin list, in one call (account-wide, not just one agent).
	 */
	public function list_all_allowed_origins() {
		return $this->request( 'GET', '/api/v1/agents/allowed-origins' );
	}

	/**
	 * The agent's current allow-list, validated — for any read-modify-write of
	 * it. set_allowed_origins() REPLACES the whole list, so writing back a list
	 * built from a failed or malformed read would erase every other website.
	 * raw() turns a 2xx with a non-JSON body into array(), so a missing or
	 * non-list `allowed_origins` is treated as an error here, never as "empty".
	 *
	 * @return string[]|WP_Error
	 */
	public function read_allowed_origins( $agent_id ) {
		$cur = $this->get_allowed_origins( $agent_id );
		if ( is_wp_error( $cur ) ) {
			return $cur;
		}
		$typed = $this->last_typed_response();
		$list  = self::origin_list( $cur['allowed_origins'] ?? null, is_object( $typed ) ? ( $typed->allowed_origins ?? null ) : null );
		if ( null === $list ) {
			return new WP_Error( 'ivoz_bad_origins', __( 'The agent service returned an unexpected website list, so it was left unchanged. Please try again.', 'ivoz-ai' ) );
		}
		return $list;
	}

	/**
	 * A JSON list of strings as a PHP list, or null when it's anything else
	 * (missing, an object/map, or containing non-strings).
	 *
	 * @param mixed      $value A field decoded with json_decode(..., true).
	 * @param mixed|null $typed The SAME field decoded with json_decode(..., false)
	 *   (see last_typed_response()), or null when unavailable. Needed because
	 *   assoc decoding can't tell a JSON array apart from a JSON object whose
	 *   keys happen to be "0","1","2",… in order — both decode to the exact
	 *   same PHP array under $value, so {"0":"a","1":"b"} would otherwise pass
	 *   the checks below as if it were ["a","b"]. Under a non-assoc decode a
	 *   JSON object always becomes stdClass regardless of its key names, so
	 *   $typed closes that gap; pass null only when no raw response is at hand.
	 * @return string[]|null
	 */
	public static function origin_list( $value, $typed = null ) {
		if ( ! is_array( $value ) || array_values( $value ) !== $value ) {
			return null;
		}
		if ( null !== $typed && ! is_array( $typed ) ) {
			return null;
		}
		foreach ( $value as $v ) {
			if ( ! is_string( $v ) ) {
				return null;
			}
		}
		return $value;
	}

	/** Add $origin to the agent's allow-list without dropping the others.
	 *  Never writes unless the current list was read successfully. */
	public function ensure_allowed_origin( $agent_id, $origin ) {
		$list = $this->read_allowed_origins( $agent_id );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		if ( in_array( $origin, $list, true ) ) {
			return true;
		}
		$list[] = $origin;
		return $this->set_allowed_origins( $agent_id, $list );
	}

	/** POST /api/v1/interactions */
	public function create_interaction( $agent_id, array $context = array(), array $meta = array(), $external_id = null ) {
		$body = array(
			'agent_id' => $agent_id,
			'channel'  => 'web_voice',
			'source'   => 'wordpress',
			'context'  => $context ? $context : null,
			'metadata' => $meta ? $meta : null,
		);
		if ( $external_id ) {
			$body['external_id'] = $external_id;
		}
		return $this->request( 'POST', '/api/v1/interactions', $body );
	}

	/** POST /api/v1/interactions/{id}/web-session-token */
	public function mint_token( $interaction_id, $origin, $caller_name = 'Visitor' ) {
		return $this->request( 'POST', '/api/v1/interactions/' . rawurlencode( $interaction_id ) . '/web-session-token', array(
			'origin'      => $origin,
			'caller_name' => $caller_name,
		) );
	}

	/** GET /api/v1/interactions/{id} — normalized result (for a later Activity screen). */
	public function get_interaction( $interaction_id ) {
		return $this->request( 'GET', '/api/v1/interactions/' . rawurlencode( $interaction_id ) );
	}

	/* ---------------------------------------------------------------------- */
	/* Agent onboarding (router/onboarding.py steps 1..6)                      */
	/* ---------------------------------------------------------------------- */

	/** step 1 — POST /api/onboarding/step1/workflow -> { workflow_id } */
	public function onb_start( $workflow_type ) {
		return $this->request( 'POST', '/api/onboarding/step1/workflow', array( 'workflow_type' => $workflow_type ) );
	}

	/** step 2 — POST /api/onboarding/step2/upload (multipart) -> { bot_id, kb_id } */
	public function onb_upload_kb( $workflow_id, $pdf_bytes ) {
		return $this->multipart(
			'/api/onboarding/step2/upload',
			array( 'workflow_id' => (string) $workflow_id ),
			array( 'file' => array( 'knowledge.pdf', $pdf_bytes, 'application/pdf' ) )
		);
	}

	/** step 3 — POST /api/onboarding/step3/configure?workflow_id= */
	public function onb_configure( $workflow_id, array $cfg ) {
		return $this->request(
			'POST',
			'/api/onboarding/step3/configure?workflow_id=' . rawurlencode( $workflow_id ),
			$cfg
		);
	}

	/** step 4 — POST /api/onboarding/step4/generate?workflow_id= */
	public function onb_generate( $workflow_id ) {
		return $this->request(
			'POST',
			'/api/onboarding/step4/generate?workflow_id=' . rawurlencode( $workflow_id ),
			array()
		);
	}

	/** step 6 (read) — GET /api/onboarding/step6/review/{workflow_id} */
	public function onb_review( $workflow_id ) {
		return $this->request( 'GET', '/api/onboarding/step6/review/' . rawurlencode( $workflow_id ) );
	}

	/** step 6 (write) — POST /api/onboarding/step6/activate?workflow_id= */
	public function onb_activate( $workflow_id ) {
		return $this->request(
			'POST',
			'/api/onboarding/step6/activate?workflow_id=' . rawurlencode( $workflow_id ),
			array( 'action' => 'activate' )
		);
	}

	/**
	 * step 3 helper — POST /api/onboarding/voice-preview -> { audio_base64, mime_type }
	 * Synthesizes a short sample with Google Cloud TTS (Chirp3 HD) — the same
	 * voice engine and ids saved to the agent's supported_language config.
	 */
	public function onb_voice_preview( $text, $voice, $language_code, $speaking_rate = 1.0 ) {
		return $this->request( 'POST', '/api/onboarding/voice-preview', array(
			'text'          => $text,
			'voice'         => $voice,
			'language_code' => $language_code,
			'speaking_rate' => (float) $speaking_rate,
		) );
	}

	/* ---------------------------------------------------------------------- */
	/* Billing (router/billing.py) — Free/Starter/Growth/Pro plan catalog and  */
	/* status. Purchases go through Autopay below; /verify confirms them.      */
	/* ---------------------------------------------------------------------- */

	/** GET /api/billing/plans -> [ { code, name, currency, monthly_price, annual_price, ... } ] — public catalog. */
	public function billing_plans() {
		return $this->request( 'GET', '/api/billing/plans' );
	}

	/** GET /api/billing/plan -> current plan fields + billing_interval, period_end, voice_seconds_used. */
	public function billing_plan() {
		return $this->request( 'GET', '/api/billing/plan' );
	}

	/**
	 * POST /api/billing/checkout -> { order_id, amount, currency, key_id, plan_code, billing_interval }
	 * Used to open Razorpay Checkout.js client-side — no card data touches this site or iVoz's API.
	 */
	public function billing_checkout( $plan_code, $billing_interval ) {
		return $this->request( 'POST', '/api/billing/checkout', array(
			'plan_code'        => (string) $plan_code,
			'billing_interval' => (string) $billing_interval,
		) );
	}

	/**
	 * POST /api/billing/verify -> { status, plan_code, period_end }
	 * Called after Razorpay Checkout.js reports success, with the fields it hands back.
	 */
	public function billing_verify( $order_id, $payment_id, $signature ) {
		return $this->request( 'POST', '/api/billing/verify', array(
			'razorpay_order_id'   => (string) $order_id,
			'razorpay_payment_id' => (string) $payment_id,
			'razorpay_signature'  => (string) $signature,
		) );
	}

	/* ---------------------------------------------------------------------- */
	/* Autopay (router/autopay.py) — card autopay for this site's plan.        */
	/* Upgrades are paid now (new price minus a credit for unused time) and    */
	/* start a new period; downgrades and cancel apply at period end.          */
	/* ---------------------------------------------------------------------- */

	/** GET /api/billing/autopay -> { autopay, status, next_charge, pending_plan_code, cancel_at_period_end, ... } */
	public function autopay_status() {
		return $this->request( 'GET', '/api/billing/autopay' );
	}

	/** POST /api/billing/autopay/quote -> { action: pay_now|at_period_end|none, amount_minor, credit_minor, price_minor, ... } */
	public function autopay_quote( $plan_code, $billing_interval ) {
		return $this->request( 'POST', '/api/billing/autopay/quote', array(
			'plan_code'        => (string) $plan_code,
			'billing_interval' => (string) $billing_interval,
		) );
	}

	/** POST /api/billing/autopay/start -> Checkout options { order_id, customer_id, recurring, key_id, amount, currency } */
	public function autopay_start( $plan_code, $billing_interval ) {
		return $this->request( 'POST', '/api/billing/autopay/start', array(
			'plan_code'        => (string) $plan_code,
			'billing_interval' => (string) $billing_interval,
			'method'           => 'card',
		) );
	}

	/** POST /api/billing/autopay/change -> { scheduled: true } for a downgrade, or Checkout options for an upgrade */
	public function autopay_change( $plan_code, $billing_interval ) {
		return $this->request( 'POST', '/api/billing/autopay/change', array(
			'plan_code'        => (string) $plan_code,
			'billing_interval' => (string) $billing_interval,
		) );
	}

	/** POST /api/billing/autopay/cancel — stop at period end. */
	public function autopay_cancel() {
		return $this->request( 'POST', '/api/billing/autopay/cancel', array() );
	}

	/** POST /api/billing/autopay/resume — undo a cancel before the period ends. */
	public function autopay_resume() {
		return $this->request( 'POST', '/api/billing/autopay/resume', array() );
	}

	/** POST /api/bots/upload-kb?bot_id= (multipart) — attach an owner-uploaded file. */
	public function bot_upload_kb( $bot_id, $filename, $bytes, $mime = 'application/pdf', $append = false ) {
		return $this->multipart(
			'/api/bots/upload-kb?bot_id=' . rawurlencode( $bot_id ) . ( $append ? '&append=true' : '' ),
			array(),
			array( 'file' => array( $filename, $bytes, $mime ) )
		);
	}

	/* ---------------------------------------------------------------------- */
	/* Transport                                                               */
	/* ---------------------------------------------------------------------- */

	/**
	 * Identifies this site to the API (install_scope.py on the server): a plan
	 * bought here covers only this site, and agents created here belong to it
	 * and are only listed here.
	 *
	 * @return array
	 */
	private static function install_headers() {
		$origin = Ivoz_Settings::site_origin();
		if ( '' === $origin ) {
			return array();
		}
		return array(
			'X-Ivoz-Source'  => 'wordpress',
			'X-Ivoz-Install' => $origin,
		);
	}

	/**
	 * Whether an agent from GET /api/bots/list was created from THIS site.
	 * The server already filters by the install headers below; this is
	 * defence-in-depth. Agents from an older backend (no `source` field) pass.
	 *
	 * @param array $bot One /api/bots/list entry.
	 * @return bool
	 */
	public static function is_this_site_agent( $bot ) {
		if ( ! is_array( $bot ) || ! array_key_exists( 'source', $bot ) ) {
			return true;
		}
		return 'wordpress' === (string) $bot['source']
			&& strtolower( (string) ( $bot['install_id'] ?? '' ) ) === Ivoz_Settings::site_origin();
	}

	/**
	 * Authenticated request with one automatic retry after re-login on 401.
	 *
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null ) {
		$token = $this->token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$res = $this->raw( $method, $path, $body, true, $token );

		if ( is_wp_error( $res ) && 'ivoz_http_401' === $res->get_error_code() ) {
			$ok = $this->login();
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$res = $this->raw( $method, $path, $body, true, (string) Ivoz_Settings::get( '_token', '' ) );
		}

		return $res;
	}

	/**
	 * One HTTP round-trip. Returns decoded body on 2xx, else WP_Error
	 * (code `ivoz_http_<status>`, message = server `detail` when present).
	 *
	 * @return array|WP_Error
	 */
	private function raw( $method, $path, $body, $auth, $token = '' ) {
		if ( '' === $this->base ) {
			return new WP_Error( 'ivoz_no_base', __( 'Set the iVoz API URL in settings.', 'ivoz-ai' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array_merge( array( 'Accept' => 'application/json' ), self::install_headers() ),
		);
		if ( $auth && $token ) {
			$args['headers']['Authorization'] = 'Bearer ' . $token;
		}
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$resp = wp_remote_request( $this->base . $path, $args );

		if ( is_wp_error( $resp ) ) {
			return new WP_Error( 'ivoz_transport', $resp->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $resp );
		$raw  = wp_remote_retrieve_body( $resp );
		$this->last_raw_body = $raw;
		$data = json_decode( $raw, true );

		if ( $code >= 200 && $code < 300 ) {
			// A 2xx status alone isn't proof the API actually handled this
			// request — something in front of it (a proxy, CDN, WAF challenge
			// page, an auth gateway redirecting to an HTML login page, a
			// misconfigured API URL hitting an unrelated site) can return 200
			// with a non-JSON body. Coercing that to array(), same as a
			// legitimately empty success body, previously made a write like
			// set_allowed_origins() look confirmed when it never reached the
			// API at all — treat it as a failure instead. An empty body is
			// still fine: some endpoints legitimately reply 2xx with nothing.
			if ( '' !== trim( $raw ) && null === $data && JSON_ERROR_NONE !== json_last_error() ) {
				return new WP_Error( 'ivoz_bad_response', __( 'The agent service returned an unexpected response. Please try again.', 'ivoz-ai' ), array( 'status' => $code ) );
			}
			return is_array( $data ) ? $data : array();
		}

		$detail = '';
		if ( is_array( $data ) && isset( $data['detail'] ) ) {
			$detail = is_scalar( $data['detail'] ) ? (string) $data['detail'] : wp_json_encode( $data['detail'] );
		}
		/* translators: %d: HTTP status code */
		$msg = $detail ? $detail : sprintf( __( 'iVoz API error (HTTP %d).', 'ivoz-ai' ), $code );

		return new WP_Error( 'ivoz_http_' . $code, $msg, array( 'status' => $code ) );
	}

	/**
	 * multipart/form-data POST (WordPress' HTTP API has no native file upload).
	 *
	 * @param string $path
	 * @param array  $fields  name => scalar
	 * @param array  $files   name => [ filename, bytes, mime ]
	 * @return array|WP_Error
	 */
	private function multipart( $path, array $fields, array $files ) {
		$token = $this->token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$boundary = '----IvozBoundary' . wp_generate_password( 20, false );
		$eol      = "\r\n";
		$payload  = '';
		foreach ( $fields as $name => $val ) {
			$payload .= '--' . $boundary . $eol;
			$payload .= 'Content-Disposition: form-data; name="' . $name . '"' . $eol . $eol;
			$payload .= (string) $val . $eol;
		}
		foreach ( $files as $name => $f ) {
			list( $filename, $bytes, $mime ) = $f;
			$payload .= '--' . $boundary . $eol;
			$payload .= 'Content-Disposition: form-data; name="' . $name . '"; filename="' . $filename . '"' . $eol;
			$payload .= 'Content-Type: ' . $mime . $eol . $eol;
			$payload .= $bytes . $eol;
		}
		$payload .= '--' . $boundary . '--' . $eol;

		$do = function ( $tok ) use ( $path, $boundary, $payload ) {
			$resp = wp_remote_post( $this->base . $path, array(
				'timeout' => 60,
				'headers' => array_merge( array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $tok,
					'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
				), self::install_headers() ),
				'body'    => $payload,
			) );
			if ( is_wp_error( $resp ) ) {
				return new WP_Error( 'ivoz_transport', $resp->get_error_message() );
			}
			$code    = (int) wp_remote_retrieve_response_code( $resp );
			$raw_body = wp_remote_retrieve_body( $resp );
			$data    = json_decode( $raw_body, true );
			if ( $code >= 200 && $code < 300 ) {
				// See raw()'s matching check: a 2xx with a body that isn't
				// valid JSON (proxy/CDN/gateway error page, wrong URL, …)
				// isn't a confirmed success — don't coerce it to array().
				if ( '' !== trim( $raw_body ) && null === $data && JSON_ERROR_NONE !== json_last_error() ) {
					return new WP_Error( 'ivoz_bad_response', __( 'The agent service returned an unexpected response. Please try again.', 'ivoz-ai' ), array( 'status' => $code ) );
				}
				return is_array( $data ) ? $data : array();
			}
			$detail = ( is_array( $data ) && isset( $data['detail'] ) && is_scalar( $data['detail'] ) ) ? (string) $data['detail'] : '';
			/* translators: %d: HTTP status code */
			return new WP_Error( 'ivoz_http_' . $code, $detail ? $detail : sprintf( __( 'iVoz API error (HTTP %d).', 'ivoz-ai' ), $code ), array( 'status' => $code ) );
		};

		$res = $do( $token );
		if ( is_wp_error( $res ) && 'ivoz_http_401' === $res->get_error_code() ) {
			$ok = $this->login();
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$res = $do( (string) Ivoz_Settings::get( '_token', '' ) );
		}
		return $res;
	}
}
