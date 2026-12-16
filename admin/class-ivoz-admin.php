<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings → iVoz AI — one page, four tabs:
 *   Connect      — API URL + account, login/token
 *   Create Agent — the onboarding wizard (Ivoz_Onboarding renders the body)
 *   Widget       — pick the agent + configure the public widget
 *   Billing      — Free/Starter/Growth/Pro plan status + card autopay via Razorpay (router/billing.py, router/autopay.py)
 */
class Ivoz_Admin {

	const PAGE  = 'ivoz-ai';
	const NONCE = 'ivoz_va_admin';

	const TABS = array(
		'connect' => 'Connect',
		'create'  => 'Create Agent',
		'widget'  => 'Widget',
		'billing' => 'Billing',
	);

	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'handle_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_ivoz_connect', array( $this, 'ajax_connect' ) );
		add_action( 'wp_ajax_ivoz_register', array( $this, 'ajax_register' ) );
		add_action( 'wp_ajax_ivoz_remove_website', array( $this, 'ajax_remove_website' ) );
		add_action( 'wp_ajax_ivoz_billing_plans', array( $this, 'ajax_billing_plans' ) );
		add_action( 'wp_ajax_ivoz_billing_plan', array( $this, 'ajax_billing_plan' ) );
		add_action( 'wp_ajax_ivoz_billing_checkout', array( $this, 'ajax_billing_checkout' ) );
		add_action( 'wp_ajax_ivoz_billing_verify', array( $this, 'ajax_billing_verify' ) );
		add_action( 'wp_ajax_ivoz_autopay_status', array( $this, 'ajax_autopay_status' ) );
		add_action( 'wp_ajax_ivoz_autopay_quote', array( $this, 'ajax_autopay_quote' ) );
		add_action( 'wp_ajax_ivoz_autopay_start', array( $this, 'ajax_autopay_start' ) );
		add_action( 'wp_ajax_ivoz_autopay_change', array( $this, 'ajax_autopay_change' ) );
		add_action( 'wp_ajax_ivoz_autopay_cancel', array( $this, 'ajax_autopay_cancel' ) );
		add_action( 'wp_ajax_ivoz_autopay_resume', array( $this, 'ajax_autopay_resume' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( IVOZ_VA_FILE ), array( $this, 'action_links' ) );
	}

	/** Add "Settings" + "Preview" to the Plugins-list row for this plugin. */
	public function action_links( $links ) {
		$mine = array(
			'settings' => '<a href="' . esc_url( $this->tab_url( 'widget' ) ) . '">' . esc_html__( 'Settings', 'ivoz-ai' ) . '</a>',
		);
		$preview = self::preview_url();
		if ( $preview ) {
			$mine['preview'] = '<a href="' . esc_url( $preview ) . '" target="_blank" rel="noopener">' . esc_html__( 'Preview', 'ivoz-ai' ) . '</a>';
		}
		return array_merge( $mine, (array) $links );
	}

	/**
	 * A front-end URL where the widget should be visible, based on the
	 * "Show on" setting. Null if the widget cannot show yet.
	 */
	public static function preview_url() {
		if ( '' === (string) Ivoz_Settings::get( '_token', '' )
			&& '' === (string) Ivoz_Settings::get( 'agent_id', '' ) ) {
			return null;
		}
		$mode = (string) Ivoz_Settings::get( 'display', 'all' );
		if ( 'ids' === $mode ) {
			$ids = array_filter( array_map( 'absint', explode( ',', (string) Ivoz_Settings::get( 'page_ids', '' ) ) ) );
			foreach ( $ids as $id ) {
				$url = get_permalink( $id );
				if ( $url ) {
					return $url;
				}
			}
			return null;
		}
		return home_url( '/' ); // 'all' and 'front' both show on the home page
	}

	public function menu() {
		add_options_page(
			__( 'iVoz AI', 'ivoz-ai' ),
			__( 'iVoz AI', 'ivoz-ai' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	private function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation (which tab to render), not a state-changing action; sanitized via sanitize_key() below
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';
		if ( ! isset( self::TABS[ $tab ] ) ) {
			$tab = Ivoz_Settings::get( '_token' ) ? 'widget' : 'connect';
		}
		return $tab;
	}

	public function tab_url( $tab ) {
		return admin_url( 'options-general.php?page=' . self::PAGE . '&tab=' . $tab );
	}

	public function assets( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}

		wp_enqueue_style( 'ivoz-va-admin', IVOZ_VA_URL . 'admin/assets/admin.css', array(), IVOZ_VA_VERSION );
		wp_enqueue_script( 'ivoz-va-admin', IVOZ_VA_URL . 'admin/assets/admin.js', array( 'jquery' ), IVOZ_VA_VERSION, true );
		wp_localize_script( 'ivoz-va-admin', 'IvozAdmin', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'i18n'    => array(
				'connecting' => __( 'Connecting…', 'ivoz-ai' ),
				'connected'  => __( 'Connected.', 'ivoz-ai' ),
				'loadFailed' => __( 'Could not load agents.', 'ivoz-ai' ),
			),
		) );

		if ( 'create' === $this->current_tab() ) {
			wp_enqueue_style( 'ivoz-va-onboard', IVOZ_VA_URL . 'admin/assets/onboarding.css', array(), IVOZ_VA_VERSION );
			wp_enqueue_script( 'ivoz-va-onboard', IVOZ_VA_URL . 'admin/assets/onboarding.js', array(), IVOZ_VA_VERSION, true );
			wp_localize_script( 'ivoz-va-onboard', 'IvozOnboard', Ivoz_Onboarding::localize( $this->tab_url( 'widget' ), $this->tab_url( 'billing' ) ) );

			wp_enqueue_style( 'ivoz-va-widget', IVOZ_VA_URL . 'public/assets/ivoz-widget.css', array(), IVOZ_VA_VERSION );
			wp_enqueue_script( 'ivoz-va-widget', IVOZ_VA_URL . 'public/assets/ivoz-widget.js', array(), IVOZ_VA_VERSION, true );
			wp_localize_script( 'ivoz-va-widget', 'IvozWidget', Ivoz_Onboarding::preview_widget_localize() );
		}

		if ( 'billing' === $this->current_tab() ) {
			// Razorpay's own Checkout.js — required to open the payment modal
			// client-side. $ver is deliberately null: this is a third-party
			// CDN script we don't control or version, not a local asset — WP
			// would otherwise append a `?ver=` query string that doesn't
			// correspond to anything real on Razorpay's end.
			// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
			wp_enqueue_script( 'razorpay-checkout', 'https://checkout.razorpay.com/v1/checkout.js', array(), null, true );
			wp_enqueue_script( 'ivoz-va-billing', IVOZ_VA_URL . 'admin/assets/billing.js', array( 'jquery', 'razorpay-checkout' ), IVOZ_VA_VERSION, true );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Save                                                                */
	/* ------------------------------------------------------------------ */

	public function handle_save() {
		if ( ! isset( $_POST['ivoz_va_save'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'ivoz-ai' ) );
		}
		check_admin_referer( self::NONCE );

		// Each field is unslashed and sanitized as it is read (nonce verified above).
		$in = array(
			'ivoz_tab'               => isset( $_POST['ivoz_tab'] ) ? sanitize_key( wp_unslash( $_POST['ivoz_tab'] ) ) : '',
			'api_base_url'           => isset( $_POST['api_base_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['api_base_url'] ) ) ) ) : '',
			'realtime_base_url'      => isset( $_POST['realtime_base_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['realtime_base_url'] ) ) ) ) : '',
			'account_email'          => isset( $_POST['account_email'] ) ? sanitize_email( wp_unslash( $_POST['account_email'] ) ) : '',
			'account_password'       => self::password_field( 'account_password' ),
			'language'               => isset( $_POST['language'] ) ? sanitize_text_field( wp_unslash( $_POST['language'] ) ) : 'English',
			'interaction_mode'       => isset( $_POST['interaction_mode'] ) ? sanitize_key( wp_unslash( $_POST['interaction_mode'] ) ) : '',
			'cta_text'               => isset( $_POST['cta_text'] ) ? sanitize_text_field( wp_unslash( $_POST['cta_text'] ) ) : '',
			'position'               => isset( $_POST['position'] ) ? sanitize_key( wp_unslash( $_POST['position'] ) ) : '',
			'accent_color'           => isset( $_POST['accent_color'] ) ? (string) sanitize_hex_color( wp_unslash( $_POST['accent_color'] ) ) : '',
			'display'                => isset( $_POST['display'] ) ? sanitize_key( wp_unslash( $_POST['display'] ) ) : '',
			'page_ids'               => isset( $_POST['page_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['page_ids'] ) ) : '',
			'consent_text'           => isset( $_POST['consent_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['consent_text'] ) ) : '',
			'fallback_cta_label'     => isset( $_POST['fallback_cta_label'] ) ? sanitize_text_field( wp_unslash( $_POST['fallback_cta_label'] ) ) : '',
			'fallback_cta_url'       => isset( $_POST['fallback_cta_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['fallback_cta_url'] ) ) ) ) : '',
			'show_branding'          => ! empty( $_POST['show_branding'] ),
			'other_origins'          => isset( $_POST['other_origins'] ) ? sanitize_textarea_field( wp_unslash( $_POST['other_origins'] ) ) : '',
			'other_origins_snapshot' => isset( $_POST['other_origins_snapshot'] ) ? sanitize_textarea_field( wp_unslash( $_POST['other_origins_snapshot'] ) ) : '',
		);
		$tab  = isset( self::TABS[ $in['ivoz_tab'] ?? '' ] ) ? $in['ivoz_tab'] : 'connect';
		$prev = Ivoz_Settings::all();
		$patch  = array();
		$notice = 'saved';

		if ( 'connect' === $tab ) {
			$patch['api_base_url']      = esc_url_raw( trim( (string) ( $in['api_base_url'] ?? '' ) ) );
			$patch['realtime_base_url'] = esc_url_raw( trim( (string) ( $in['realtime_base_url'] ?? '' ) ) );
			$patch['account_email']     = sanitize_email( (string) ( $in['account_email'] ?? '' ) );
			$pw = (string) ( $in['account_password'] ?? '' );
			if ( '' !== $pw ) {
				$patch['account_password'] = $pw;
			}
			if ( $patch['api_base_url'] !== $prev['api_base_url'] || $patch['account_email'] !== $prev['account_email'] ) {
				$patch['_token']         = '';
				$patch['_token_expires'] = 0;
				Ivoz_Settings::clear_account_caches();
			}
		}

		if ( 'widget' === $tab ) {
			$patch['language']           = sanitize_text_field( (string) ( $in['language'] ?? 'English' ) );
			$patch['interaction_mode']   = in_array( ( $in['interaction_mode'] ?? '' ), array( 'voice', 'chat', 'both' ), true ) ? $in['interaction_mode'] : 'voice';
			$patch['cta_text']           = sanitize_text_field( (string) ( $in['cta_text'] ?? '' ) );
			$patch['position']           = in_array( ( $in['position'] ?? '' ), array( 'bottom-right', 'bottom-left' ), true ) ? $in['position'] : 'bottom-right';
			$patch['accent_color']       = sanitize_hex_color( (string) ( $in['accent_color'] ?? '' ) ) ?: '#4f46e5';
			$patch['display']            = in_array( ( $in['display'] ?? '' ), array( 'all', 'front', 'ids' ), true ) ? $in['display'] : 'all';
			$patch['page_ids']           = preg_replace( '/[^0-9,]/', '', (string) ( $in['page_ids'] ?? '' ) );
			$patch['consent_text']       = sanitize_textarea_field( (string) ( $in['consent_text'] ?? '' ) );
			$patch['fallback_cta_label'] = sanitize_text_field( (string) ( $in['fallback_cta_label'] ?? '' ) );
			$patch['fallback_cta_url']   = esc_url_raw( trim( (string) ( $in['fallback_cta_url'] ?? '' ) ) );
			// Unchecked checkboxes aren't submitted at all, so absence means
			// off — matches the WordPress.org-required default (see
			// Ivoz_Widget::show_branding()'s docblock).
			$patch['show_branding']      = ! empty( $in['show_branding'] );

			// Other websites allowed to use this site's agent, in addition to
			// this site (always included automatically — it's not listed
			// here). Agent selection itself happens on the Create Agent tab
			// now (Ivoz_Onboarding::ajax_select()) — this form only ever
			// reconciles the origin list for whichever agent is already
			// published, never switches it.
			//
			// The textarea was prefilled from a live GET of allowed_origins at
			// PAGE LOAD (see widget_origin_context()) — a snapshot, not a live
			// view. Diff the submission against that snapshot (below) instead
			// of trusting it as the agent's whole origin list: between page
			// load and this Save, the real list can have changed underneath
			// it (a visitor's self-serve session calling ensure_allowed_origin()
			// for a new site, another admin saving concurrently, …), and a
			// blind full-replace from a stale snapshot would silently destroy
			// that change the moment this form is submitted.
			$agent_id = (string) $prev['agent_id'];
			if ( '' !== $agent_id && Ivoz_Settings::get( '_token' ) ) {
				$other_origins = array_filter( array_map( 'trim', explode( "\n", (string) ( $in['other_origins'] ?? '' ) ) ) );
				$other_origins = array_values( array_unique( array_map( 'esc_url_raw', $other_origins ) ) );
				$origins_snapshot = array_filter( array_map( 'trim', explode( "\n", (string) ( $in['other_origins_snapshot'] ?? '' ) ) ) );
				$origins_snapshot = array_values( array_unique( array_map( 'esc_url_raw', $origins_snapshot ) ) );

				$added   = array_values( array_diff( $other_origins, $origins_snapshot ) );
				$removed = array_values( array_diff( $origins_snapshot, $other_origins ) );

				// Validated read: a failed OR malformed response (e.g. a 2xx with
				// an unexpected body) is an error, never an empty list.
				$live = Ivoz_Plugin::api()->read_allowed_origins( $agent_id );
				if ( is_wp_error( $live ) ) {
					// Couldn't get a live baseline — do NOT fall back to the
					// stale page-load snapshot and write anyway. That used to
					// silently reproduce the exact destructive-overwrite bug
					// this diff/merge was built to fix: if the write happened
					// to succeed despite the read failing (a real
					// possibility — transient/read-specific errors, a flaky
					// GET but a fine POST, …), any origin added concurrently
					// by something this snapshot never saw (a visitor's
					// self-serve session, another admin) would silently be
					// dropped from the list this write replaces it with.
					// Skip the write entirely and say so, rather than guess.
					$notice = 'origin_failed:' . rawurlencode( $live->get_error_message() );
				} else {
					$live_origins   = $live;
					$target_origins = array_values( array_unique( array_merge(
						array( Ivoz_Settings::site_origin() ),
						array_diff( array_merge( $live_origins, $added ), $removed )
					) ) );
					$res = Ivoz_Plugin::api()->set_allowed_origins( $agent_id, $target_origins );
					// Whatever the outcome, this site's cached origin_allowed()
					// result (Ivoz_Widget, used to decide whether the
					// front-end widget renders at all) is now stale — clear
					// it so the front end reflects this save immediately
					// instead of up to 5 min later.
					delete_transient( 'ivoz_va_origin_ok_' . md5( $agent_id . '|' . Ivoz_Settings::site_origin() ) );
					if ( is_wp_error( $res ) ) {
						// 402 from check_website_limit() (billing_util.py) — the plan's
						// website count is maxed out. Tag it separately from other
						// failures (auth, network, …) so the notice can point at Billing
						// instead of reading like a generic connection error.
						$err_data = $res->get_error_data();
						$status   = ( is_array( $err_data ) && isset( $err_data['status'] ) ) ? (int) $err_data['status'] : 0;
						$notice   = ( 402 === $status ? 'plan_limit:' : 'origin_failed:' ) . rawurlencode( $res->get_error_message() );
					}
				}
			}

			Ivoz_Settings::update( $patch );
			$patch = array(); // already saved
		}

		if ( $patch ) {
			Ivoz_Settings::update( $patch );
		}

		wp_safe_redirect( add_query_arg(
			array( 'page' => self::PAGE, 'tab' => $tab, 'ivoz_notice' => $notice ),
			admin_url( 'options-general.php' )
		) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* AJAX (Connect tab)                                                  */
	/* ------------------------------------------------------------------ */

	public function ajax_connect() {
		$this->guard_ajax(); // verifies the request nonce + capability

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard_ajax() above already calls check_ajax_referer()
		$in    = array(
			'api_base_url'      => isset( $_POST['api_base_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['api_base_url'] ) ) ) ) : '',
			'realtime_base_url' => isset( $_POST['realtime_base_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['realtime_base_url'] ) ) ) ) : '',
			'account_email'     => isset( $_POST['account_email'] ) ? sanitize_email( wp_unslash( $_POST['account_email'] ) ) : '',
			'account_password'  => self::password_field( 'account_password' ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$patch = array(
			'api_base_url'      => esc_url_raw( trim( (string) ( $in['api_base_url'] ?? '' ) ) ),
			'realtime_base_url' => esc_url_raw( trim( (string) ( $in['realtime_base_url'] ?? '' ) ) ),
			'account_email'     => sanitize_email( (string) ( $in['account_email'] ?? '' ) ),
			// Always invalidate whatever token was cached — this is an
			// explicit "connect" action, so a failed login here must never
			// leave the *previous* account's still-valid token in place to
			// keep being used silently for every API call after (the save()
			// form handler already does this when account_email changes;
			// this AJAX path — the one the Connect tab's button actually
			// calls — did not, so a failed account switch left the site
			// acting as the old account while the UI showed an error).
			'_token'            => '',
			'_token_expires'    => 0,
		);
		$pw = (string) ( $in['account_password'] ?? '' );
		if ( '' !== $pw ) {
			$patch['account_password'] = $pw;
		}
		Ivoz_Settings::update( $patch );
		Ivoz_Settings::clear_account_caches();

		$ok = Ivoz_Plugin::api()->login();
		if ( is_wp_error( $ok ) ) {
			wp_send_json_error( array( 'message' => $ok->get_error_message() ) );
		}
		// The token just minted by login() changes account_cache_suffix(), so
		// clear again under the new suffix too — otherwise the newly
		// connected account's very first page load could still read a cache
		// entry left behind by a previous connect attempt that happened to
		// land on the same suffix.
		Ivoz_Settings::clear_account_caches();
		wp_send_json_success( array( 'message' => __( 'Connected to iVoz.', 'ivoz-ai' ) ) );
	}

	/**
	 * Create a new iVoz account from the Connect tab, then connect this site to
	 * it (store credentials + token) so the user never leaves WordPress.
	 */
	public function ajax_register() {
		$this->guard_ajax(); // verifies the request nonce + capability

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard_ajax() above already calls check_ajax_referer()
		$in       = array(
			'api_base_url' => isset( $_POST['api_base_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['api_base_url'] ) ) ) ) : '',
			'first_name'   => isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '',
			'last_name'    => isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '',
			'email'        => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
			'phone_number' => isset( $_POST['phone_number'] ) ? sanitize_text_field( wp_unslash( $_POST['phone_number'] ) ) : '',
			'password'     => self::password_field( 'password' ),
			'company_name' => isset( $_POST['company_name'] ) ? sanitize_text_field( wp_unslash( $_POST['company_name'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$api_base = esc_url_raw( trim( (string) ( $in['api_base_url'] ?? '' ) ) );

		// Only the identity/login fields + company name are asked for in the UI
		// (the backend requires a unique company_name). address/city/state are
		// part of the schema but not collected — send them empty.
		$payload = array(
			'role'         => 'client',
			'first_name'   => sanitize_text_field( (string) ( $in['first_name'] ?? '' ) ),
			'last_name'    => sanitize_text_field( (string) ( $in['last_name'] ?? '' ) ),
			'email'        => sanitize_email( (string) ( $in['email'] ?? '' ) ),
			'phone_number' => sanitize_text_field( (string) ( $in['phone_number'] ?? '' ) ),
			'password'     => (string) ( $in['password'] ?? '' ),
			'company_name' => sanitize_text_field( (string) ( $in['company_name'] ?? '' ) ),
			'address'      => '',
			'city'         => '',
			'state'        => '',
		);

		foreach ( array( 'first_name', 'last_name', 'email', 'phone_number', 'password', 'company_name' ) as $k ) {
			if ( '' === trim( (string) $payload[ $k ] ) ) {
				wp_send_json_error( array( 'message' => __( 'Please fill in every field.', 'ivoz-ai' ) ) );
			}
		}
		if ( ! is_email( $payload['email'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid email address.', 'ivoz-ai' ) ) );
		}

		// Persist API URL + credentials first so the client can log in / refresh.
		Ivoz_Settings::update( array(
			'api_base_url'     => $api_base ?: Ivoz_Settings::get( 'api_base_url' ),
			'account_email'    => $payload['email'],
			'account_password' => $payload['password'],
			'_token'           => '',
			'_token_expires'   => 0,
		) );

		$api = Ivoz_Plugin::api();
		$res = $api->register( $payload );

		if ( is_wp_error( $res ) ) {
			// The account may still exist (welcome-email failure, or the email was
			// already registered). Fall back to a plain login before giving up.
			$ok = $api->login();
			if ( ! is_wp_error( $ok ) ) {
				wp_send_json_success( array( 'message' => __( 'Account connected.', 'ivoz-ai' ) ) );
			}

			$raw = $res->get_error_message();
			if ( false !== stripos( $raw, 'company_name' ) ) {
				$msg = __( 'That company name is already taken — please use a different one.', 'ivoz-ai' );
			} elseif ( false !== stripos( $raw, 'already registered' ) || false !== stripos( $raw, 'duplicate' ) && false !== stripos( $raw, 'email' ) ) {
				$msg = __( 'An account with that email already exists — enter your email and password above and click Connect instead.', 'ivoz-ai' );
			} else {
				$msg = $raw;
			}
			wp_send_json_error( array( 'message' => $msg ) );
		}

		$tok = isset( $res['token'] ) ? (string) $res['token'] : '';
		if ( '' !== $tok ) {
			Ivoz_Settings::update( array(
				'_token'         => $tok,
				'_token_expires' => time() + ( 20 * HOUR_IN_SECONDS ),
			) );
		} else {
			$ok = $api->login();
			if ( is_wp_error( $ok ) ) {
				wp_send_json_error( array( 'message' => $ok->get_error_message() ) );
			}
		}

		Ivoz_Settings::clear_account_caches();
		wp_send_json_success( array( 'message' => __( 'Account created and connected.', 'ivoz-ai' ) ) );
	}

	/**
	 * "Remove" on the Widget tab's "All connected websites" table — detaches
	 * one website from every agent on the account currently using it (not
	 * just the one selected here), freeing that slot against the plan's
	 * website limit. Loops via list_all_allowed_origins() rather than
	 * needing a new backend endpoint: for each agent that has this origin,
	 * calls set_allowed_origins() with it filtered out.
	 */
	public function ajax_remove_website() {
		$this->guard_ajax(); // verifies the request nonce + capability

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard_ajax() above already calls check_ajax_referer()
		$origin = isset( $_POST['origin'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['origin'] ) ) ) ) : '';
		if ( '' === $origin ) {
			wp_send_json_error( array( 'message' => __( 'No website given.', 'ivoz-ai' ) ) );
		}

		// Ivoz_Plugin::api() builds a fresh client per call — kept to one $api
		// instance here so last_typed_response() below reflects the
		// list_all_allowed_origins() response it's meant to cross-check,
		// not an empty client that never made a request.
		$api = Ivoz_Plugin::api();
		$all = $api->list_all_allowed_origins();
		if ( is_wp_error( $all ) ) {
			wp_send_json_error( array( 'message' => $all->get_error_message() ) );
		}
		// Non-assoc decode of the same response, used only to let origin_list()
		// tell a real allowed_origins JSON array apart from an object with
		// sequential integer-string keys (see origin_list()'s docblock) —
		// correlated to $all['agents'] positionally, since both come from
		// decoding the exact same raw body and so preserve the same order.
		$typed        = $api->last_typed_response();
		$typed_agents = ( is_object( $typed ) && is_array( $typed->agents ?? null ) ) ? array_values( $typed->agents ) : array();

		$errors = array();
		foreach ( array_values( (array) ( $all['agents'] ?? array() ) ) as $i => $agent ) {
			$typed_agent   = ( isset( $typed_agents[ $i ] ) && is_object( $typed_agents[ $i ] ) ) ? $typed_agents[ $i ] : null;
			$typed_origins = $typed_agent ? ( $typed_agent->allowed_origins ?? null ) : null;
			$origins       = is_array( $agent ) ? Ivoz_Api::origin_list( $agent['allowed_origins'] ?? null, $typed_origins ) : null;
			// Malformed entry: skip it rather than write back a guessed list.
			if ( null === $origins || empty( $agent['agent_id'] ) || ! in_array( $origin, $origins, true ) ) {
				continue;
			}
			$remaining = array_values( array_diff( $origins, array( $origin ) ) );
			$res = $api->set_allowed_origins( $agent['agent_id'], $remaining );
			if ( is_wp_error( $res ) ) {
				$errors[] = ( $agent['agent_name'] ?: $agent['agent_id'] ) . ': ' . $res->get_error_message();
			}
		}

		// This site's own cached origin_allowed() result (Ivoz_Widget — gates
		// whether the front-end widget renders at all) may now be stale,
		// whichever site's origin this was.
		$agent_id = (string) Ivoz_Settings::get( 'agent_id', '' );
		if ( $agent_id ) {
			delete_transient( 'ivoz_va_origin_ok_' . md5( $agent_id . '|' . Ivoz_Settings::site_origin() ) );
		}

		if ( $errors ) {
			wp_send_json_error( array( 'message' => implode( '; ', $errors ) ) );
		}
		wp_send_json_success( array( 'origin' => $origin ) );
	}

	/* ------------------------------------------------------------------ */
	/* AJAX (Billing tab)                                                  */
	/* ------------------------------------------------------------------ */

	/** Public plan catalog — Free/Starter/Growth/Pro, for the pricing table. */
	public function ajax_billing_plans() {
		$this->guard_ajax();
		$res = Ivoz_Plugin::api()->billing_plans();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( $res );
	}

	public function ajax_billing_plan() {
		$this->guard_ajax();
		$res = Ivoz_Plugin::api()->billing_plan();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( $res );
	}

	/** Create a Razorpay Order for one period of the chosen plan — returns what Checkout.js needs. */
	public function ajax_billing_checkout() {
		$this->guard_ajax(); // verifies the request nonce + capability
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard_ajax() above already calls check_ajax_referer()
		$plan_code = isset( $_POST['plan_code'] ) ? sanitize_key( wp_unslash( $_POST['plan_code'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above
		$interval  = isset( $_POST['billing_interval'] ) ? sanitize_key( wp_unslash( $_POST['billing_interval'] ) ) : '';
		$interval  = in_array( $interval, array( 'monthly', 'annual' ), true ) ? $interval : 'monthly';

		$res = Ivoz_Plugin::api()->billing_checkout( $plan_code, $interval );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( $res );
	}

	/** Verify a completed Razorpay payment and activate the purchased plan period. */
	public function ajax_billing_verify() {
		$this->guard_ajax(); // verifies the request nonce + capability
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard_ajax() above already calls check_ajax_referer()
		$order_id   = isset( $_POST['razorpay_order_id'] ) ? self::razorpay_token( sanitize_text_field( wp_unslash( $_POST['razorpay_order_id'] ) ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above
		$payment_id = isset( $_POST['razorpay_payment_id'] ) ? self::razorpay_token( sanitize_text_field( wp_unslash( $_POST['razorpay_payment_id'] ) ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above
		$signature  = isset( $_POST['razorpay_signature'] ) ? self::razorpay_token( sanitize_text_field( wp_unslash( $_POST['razorpay_signature'] ) ) ) : '';
		if ( '' === $order_id || '' === $payment_id || '' === $signature ) {
			wp_send_json_error( array( 'message' => __( 'Payment details are missing or invalid.', 'ivoz-ai' ) ), 400 );
		}
		$res = Ivoz_Plugin::api()->billing_verify( $order_id, $payment_id, $signature );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		delete_transient( 'ivoz_va_plan_' . Ivoz_Settings::account_cache_suffix() );
		wp_send_json_success( $res );
	}

	/* ------------------------------------------------------------------ */
	/* AJAX (Billing tab: autopay)                                          */
	/* ------------------------------------------------------------------ */

	/** plan_code + billing_interval from the request, sanitized. */
	private function autopay_choice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers run guard_ajax() first
		$plan_code = isset( $_POST['plan_code'] ) ? sanitize_key( wp_unslash( $_POST['plan_code'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above
		$interval  = isset( $_POST['billing_interval'] ) ? sanitize_key( wp_unslash( $_POST['billing_interval'] ) ) : '';
		$interval  = in_array( $interval, array( 'monthly', 'annual' ), true ) ? $interval : 'monthly';
		return array( $plan_code, $interval );
	}

	private function autopay_send( $res, $plan_changed = false ) {
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		if ( $plan_changed ) {
			delete_transient( 'ivoz_va_plan_' . Ivoz_Settings::account_cache_suffix() );
		}
		wp_send_json_success( $res );
	}

	public function ajax_autopay_status() {
		$this->guard_ajax();
		$this->autopay_send( Ivoz_Plugin::api()->autopay_status() );
	}

	public function ajax_autopay_quote() {
		$this->guard_ajax();
		list( $plan_code, $interval ) = $this->autopay_choice();
		$this->autopay_send( Ivoz_Plugin::api()->autopay_quote( $plan_code, $interval ) );
	}

	public function ajax_autopay_start() {
		$this->guard_ajax();
		list( $plan_code, $interval ) = $this->autopay_choice();
		$this->autopay_send( Ivoz_Plugin::api()->autopay_start( $plan_code, $interval ) );
	}

	public function ajax_autopay_change() {
		$this->guard_ajax();
		list( $plan_code, $interval ) = $this->autopay_choice();
		$this->autopay_send( Ivoz_Plugin::api()->autopay_change( $plan_code, $interval ), true );
	}

	public function ajax_autopay_cancel() {
		$this->guard_ajax();
		$this->autopay_send( Ivoz_Plugin::api()->autopay_cancel() );
	}

	public function ajax_autopay_resume() {
		$this->guard_ajax();
		$this->autopay_send( Ivoz_Plugin::api()->autopay_resume() );
	}

	/**
	 * Razorpay ids (order_…, pay_…) and the hex HMAC signature only ever contain
	 * letters, digits and underscores — anything else is rejected outright.
	 */
	private static function razorpay_token( $value ) {
		$value = (string) $value;
		return preg_match( '/^[A-Za-z0-9_]{1,128}$/', $value ) ? $value : '';
	}

	/**
	 * A password field from the current (nonce-verified) POST request.
	 *
	 * Passwords are deliberately not passed through sanitize_text_field(): it
	 * strips tags, percent-encoded octets and whitespace, which would silently
	 * change a valid password (WordPress core does not sanitize passwords
	 * either). The value is never output, stored in HTML or used in SQL — it
	 * is only sent to the iVoz API over HTTPS. Control characters are removed
	 * and the length is capped.
	 */
	private static function password_field( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller has already verified the nonce
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- password: see docblock above; control characters stripped below
		$pw = (string) wp_unslash( $_POST[ $key ] );
		return substr( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $pw ), 0, 256 );
	}

	private function guard_ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'ivoz-ai' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
	}

	/* ------------------------------------------------------------------ */

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s   = Ivoz_Settings::public_view();
		$tab = $this->current_tab();
		if ( 'widget' === $tab ) {
			$s = array_merge( $s, $this->widget_origin_context( $s ) );
		}
		$admin = $this;
		include IVOZ_VA_DIR . 'admin/views/settings-page.php';
	}

	/**
	 * Other-websites field context for the Widget tab: every origin already
	 * allowed for the current agent_id *except* this site's own (that one is
	 * automatic, not listed). This is a snapshot as of THIS page load, not a
	 * live view — handle_save() re-fetches the current list and diffs the
	 * submission against `other_origins_text` (echoed back into a hidden
	 * `other_origins_snapshot` field) rather than trusting this snapshot as
	 * the agent's whole origin list at Save time. Plus the plan's website
	 * limit + current usage, for the helper text under the field.
	 */
	private function widget_origin_context( array $s ) {
		$ctx = array(
			'other_origins_text' => '',
			'origins_error'      => '',
			'websites_limit'     => null,
			'websites_used'      => null,
			'over_website_limit' => false,
			'all_agents_origins' => array(),
			'all_agents_error'   => '',
		);
		if ( ! $s['connected'] ) {
			return $ctx;
		}

		// Account-wide: every agent this account owns + its own origins, for
		// the "All connected websites" table — independent of which agent is
		// selected as this site's default below.
		$all_res = Ivoz_Plugin::api()->list_all_allowed_origins();
		if ( is_wp_error( $all_res ) ) {
			$ctx['all_agents_error'] = $all_res->get_error_message();
		} else {
			$ctx['all_agents_origins'] = (array) ( $all_res['agents'] ?? array() );
		}

		// websites_used/over_website_limit come from GET /api/billing/plan
		// (router/billing.py), which counts *unique* origins across every
		// one of the account's agents — the same accounting
		// check_website_limit() enforces server-side (a website registered
		// against several agents still counts once). Deliberately not
		// derived from any one agent's own allowed_origins here, since that
		// alone can't see origins registered on other agents.
		$plan = Ivoz_Plugin::api()->billing_plan();
		if ( ! is_wp_error( $plan ) && is_array( $plan ) ) {
			$ctx['websites_limit'] = isset( $plan['websites_limit'] ) ? (int) $plan['websites_limit'] : null;
			$ctx['websites_used']  = isset( $plan['websites_used'] ) ? (int) $plan['websites_used'] : null;
			$ctx['over_website_limit'] = ! empty( $plan['over_website_limit'] );
		}

		if ( '' === (string) $s['agent_id'] ) {
			return $ctx;
		}

		$res = Ivoz_Plugin::api()->get_allowed_origins( $s['agent_id'] );
		if ( is_wp_error( $res ) ) {
			$ctx['origins_error'] = $res->get_error_message();
		} else {
			$this_origin = Ivoz_Settings::site_origin();
			$all         = (array) ( $res['allowed_origins'] ?? array() );
			$others      = array_values( array_diff( $all, array( $this_origin ) ) );
			$ctx['other_origins_text'] = implode( "\n", $others );
		}

		return $ctx;
	}
}
