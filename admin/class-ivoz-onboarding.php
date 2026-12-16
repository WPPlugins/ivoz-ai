<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "iVoz → Create Agent" — the self-serve onboarding wizard (PRD §7.1).
 * Drives router/onboarding.py steps 1..6 via Ivoz_Api, builds the knowledge
 * PDF from WordPress content + FAQs + instructions (+ optional owner PDF
 * upload), then lets the owner preview the agent in the browser before
 * publishing. No external-URL scraping — see Ivoz_Crawler, which only reads
 * this site's own published pages.
 */
class Ivoz_Onboarding {

	const NONCE = 'ivoz_va_onboard';

	/** template slug => [ backend workflow_type, human label ] */
	const TEMPLATES = array(
		'sales_assistant'     => array( 'qualify_leads', 'Sales Assistant' ),
		'lead_qualification'  => array( 'qualify_leads', 'Lead Qualification Assistant' ),
		'appointment_booking' => array( 'book_appointments', 'Appointment Booking Assistant' ),
		'real_estate'         => array( 'qualify_leads', 'Real Estate Assistant' ),
		'home_services'       => array( 'missed_calls', 'Home Services Assistant' ),
		'legal_intake'        => array( 'faq', 'Legal Intake Assistant' ),
		'dental_clinic'       => array( 'book_appointments', 'Dental / Clinic Assistant' ),
		'general_enquiry'     => array( 'faq', 'General Enquiry Assistant' ),
		'blank'               => array( 'faq', 'Custom Assistant' ),
	);

	public function hooks() {
		add_action( 'wp_ajax_ivoz_onboard_pages', array( $this, 'ajax_pages' ) );
		add_action( 'wp_ajax_ivoz_onboard_run', array( $this, 'ajax_run' ) );
		add_action( 'wp_ajax_ivoz_onboard_poll', array( $this, 'ajax_poll' ) );
		add_action( 'wp_ajax_ivoz_onboard_agents', array( $this, 'ajax_agents' ) );
		add_action( 'wp_ajax_ivoz_onboard_select', array( $this, 'ajax_select' ) );
		add_action( 'wp_ajax_ivoz_onboard_unselect', array( $this, 'ajax_unselect' ) );
		add_action( 'wp_ajax_ivoz_onboard_voice_preview', array( $this, 'ajax_voice_preview' ) );
	}

	/** Voice step: synthesize a short sample with the live agent's TTS engine. */
	public function ajax_voice_preview() {
		$this->guard(); // verifies the request nonce + capability
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() above already calls check_ajax_referer(); each field below is sanitized (sanitize_text_field()) or numerically cast ((float), on speaking_rate) right where it's read
		$text     = sanitize_text_field( wp_unslash( $_POST['text'] ?? '' ) );
		$voice    = sanitize_text_field( wp_unslash( $_POST['voice'] ?? '' ) );
		$language = sanitize_text_field( wp_unslash( $_POST['language_code'] ?? '' ) );
		$rate     = isset( $_POST['speaking_rate'] ) ? (float) sanitize_text_field( wp_unslash( $_POST['speaking_rate'] ) ) : 1.0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $text || '' === $voice || '' === $language ) {
			wp_send_json_error( array( 'message' => __( 'Missing text, voice or language.', 'ivoz-ai' ) ) );
		}
		$res = Ivoz_Plugin::api()->onb_voice_preview( mb_substr( $text, 0, 300 ), $voice, $language, $rate );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array(
			'audio_base64' => (string) ( $res['audio_base64'] ?? '' ),
			'mime_type'    => (string) ( $res['mime_type'] ?? 'audio/mpeg' ),
		) );
	}

	/** Agents on the connected account (for the "talk / use" list). */
	public function ajax_agents() {
		$this->guard();
		$res = Ivoz_Plugin::api()->list_agents();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$email  = (string) Ivoz_Settings::get( 'account_email', '' );
		$active = (string) Ivoz_Settings::get( 'agent_id', '' );
		$agents = array();
		foreach ( (array) $res as $bot ) {
			if ( ! is_array( $bot ) || empty( $bot['id'] ) ) {
				continue;
			}
			if ( $email && ! empty( $bot['created_by'] ) && strcasecmp( $bot['created_by'], $email ) !== 0 ) {
				continue;
			}
			if ( ! Ivoz_Api::is_this_site_agent( $bot ) ) {
				continue; // created in the dashboard, Shopify or another site
			}
			$agents[] = array(
				'id'        => (string) $bot['id'],
				'name'      => (string) ( $bot['bot_name'] ?? $bot['id'] ),
				'is_active' => ! empty( $bot['is_active'] ),
				'selected'  => ( (string) $bot['id'] === $active ),
			);
		}
		wp_send_json_success( array( 'agents' => $agents ) );
	}

	/** Make an agent the site's published agent. */
	public function ajax_select() {
		$this->guard(); // verifies the request nonce + capability
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above already calls check_ajax_referer()
		$agent_id = sanitize_text_field( wp_unslash( $_POST['agent_id'] ?? '' ) );
		if ( '' === $agent_id ) {
			wp_send_json_error( array( 'message' => __( 'No agent given.', 'ivoz-ai' ) ) );
		}
		$o = Ivoz_Plugin::api()->ensure_allowed_origin( $agent_id, Ivoz_Settings::site_origin() );
		// Only switch the site's published agent once this origin is
		// confirmed allowed to use it — same reasoning as finish_build():
		// switching first and registering after can replace a working
		// agent with one this site can't talk to yet, and the front-end
		// widget won't render for EITHER agent until registration succeeds
		// (see Ivoz_Widget::should_show()), so a failed registration here
		// would otherwise turn a working widget into no widget at all.
		if ( ! is_wp_error( $o ) ) {
			Ivoz_Settings::update( array( 'agent_id' => $agent_id ) );
		}
		wp_send_json_success( array(
			'agent_id'      => $agent_id,
			'origin_ok'     => ! is_wp_error( $o ),
			'origin_detail' => is_wp_error( $o ) ? $o->get_error_message() : '',
		) );
	}

	/**
	 * Clear the site's saved widget agent. The agent itself is kept on the
	 * account and stays in "Your agents", so it can be picked again later.
	 */
	public function ajax_unselect() {
		$this->guard(); // verifies the request nonce + capability
		Ivoz_Settings::update( array( 'agent_id' => '' ) );
		wp_send_json_success( array( 'agent_id' => '' ) );
	}

	/** Data for the `IvozOnboard` JS global (called from Ivoz_Admin::assets). */
	public static function localize( $done_url, $billing_url = '' ) {
		$out = array();
		foreach ( self::TEMPLATES as $slug => $t ) {
			$out[] = array( 'slug' => $slug, 'label' => $t[1] );
		}
		return array(
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'nonce'       => wp_create_nonce( self::NONCE ),
			'settingsUrl' => $done_url,
			'billingUrl'  => $billing_url,
			'templates'   => $out,
			// Example "custom instructions" script the Knowledge step can show / download.
			'templateUrl' => IVOZ_VA_URL . 'admin/assets/instruction-template.txt',
			'languages'   => array(
				array( 'en', __( 'English', 'ivoz-ai' ) ),
			),
			'tones'       => array( 'friendly', 'calm', 'professional' ),
			'defaults'    => array(
				'business_name' => get_bloginfo( 'name' ),
				'email'         => get_bloginfo( 'admin_email' ),
				'website'       => home_url(),
			),
			// Which LLM tier a new agent gets — GET /api/billing/plan, cached briefly
			// so opening the wizard doesn't hit the backend on every page load.
			'plan'        => self::cached_plan(),
		);
	}

	/** { code, name, browser_voice_enabled, ... } for the account (router/billing.py's
	 *  _plan_out), or the free default if billing isn't reachable yet (e.g. not
	 *  connected). Cached 60s. */
	private static function cached_plan() {
		$cache_key = 'ivoz_va_plan_' . Ivoz_Settings::account_cache_suffix();
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$plan = array( 'code' => 'free', 'name' => 'Free', 'browser_voice_enabled' => false );
		if ( Ivoz_Settings::get( '_token' ) ) {
			$res = Ivoz_Plugin::api()->billing_plan();
			if ( ! is_wp_error( $res ) && is_array( $res ) ) {
				$plan = array_merge( $plan, $res );
			}
		}
		set_transient( $cache_key, $plan, 60 );
		return $plan;
	}

	/**
	 * Data for the preview widget's `IvozWidget` global on the Create Agent tab.
	 * Shares the front-end widget payload; the preview keeps the plain
	 * "Start conversation" flow (no self-serve chooser — the tab already has the
	 * full wizard) and its own consent copy.
	 */
	public static function preview_widget_localize() {
		return array_merge( Ivoz_Widget::localize_data(), array(
			'ctaText'     => __( 'Preview agent', 'ivoz-ai' ),
			'consentText' => __( 'Preview — you are talking to the agent you just created.', 'ivoz-ai' ),
			'selfServe'   => false,
			'mode'        => 'both', // preview both voice and chat regardless of the saved setting
			'fallback'    => array( 'label' => '', 'url' => '' ),
		) );
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	private function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'ivoz-ai' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
	}

	/**
	 * Active (published) pages for the Knowledge step. Restricting this to
	 * the classic front-page/nav-menu APIs (an earlier version of this
	 * method) turned out to under-count on most real sites — page builders
	 * (Elementor, etc.) and block themes commonly build navigation without
	 * ever registering a classic nav menu location, so genuinely live pages
	 * (About, Pricing, Contact...) were being excluded along with the actual
	 * junk. The only thing worth guarding against is duplicate-titled
	 * theme demo pages (e.g. several unused "Home" variants some themes
	 * ship so they're selectable in the Customizer) — so just dedupe by
	 * title instead of trying to guess which pages are "real."
	 */
	public function ajax_pages() {
		$this->guard();

		$posts = get_posts( array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'numberposts'    => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );

		$seen  = array();
		$posts = array_values( array_filter( $posts, function ( $p ) use ( &$seen ) {
			$key = strtolower( trim( $p->post_title ) );
			if ( isset( $seen[ $key ] ) ) {
				return false;
			}
			$seen[ $key ] = true;
			return true;
		} ) );

		$items = array();
		foreach ( $posts as $p ) {
			$items[] = array(
				'id'    => $p->ID,
				'title' => get_the_title( $p ) ?: '(no title)',
				'type'  => $p->post_type,
			);
		}
		wp_send_json_success( array( 'items' => $items ) );
	}

	/** Admin wizard: build the agent (thin wrapper over start_build).
	 *
	 * The state_key includes a per-attempt id, not just the user id —
	 * otherwise a second "Create Agent" run by the same admin (before the
	 * first one's poll finished — a double-click, or starting a new build
	 * to fix a mistake while an earlier one is still processing) silently
	 * overwrote the transient holding the *first* build's workflow_id,
	 * orphaning it: nothing could ever poll/activate it again. The client
	 * gets build_id back and must send it on every subsequent poll.
	 *
	 * A client-supplied build_id (from a previous failed call — see below)
	 * is honoured so start_build() resumes that same attempt; otherwise a
	 * fresh one is generated.
	 */
	public function ajax_run() {
		$this->guard(); // verifies the request nonce + capability
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above already calls check_ajax_referer()
		$build_id = sanitize_text_field( wp_unslash( $_POST['build_id'] ?? '' ) );
		if ( '' === $build_id || ! preg_match( '/^[A-Za-z0-9]{1,32}$/', $build_id ) ) {
			$build_id = wp_generate_password( 12, false, false );
		}
		$state_key = 'ivoz_va_onb_' . get_current_user_id() . '_' . $build_id;
		$res       = $this->start_build(
			$this->read_build_input(),
			$this->normalize_upload( 'kb_pdf' ),
			$state_key,
			true   // allow WordPress content
		);
		if ( is_wp_error( $res ) ) {
			// start_build() persists state as soon as the remote agent
			// exists — if that happened before this call failed (owner PDF,
			// configure or generate erroring), tag the error with build_id
			// so the wizard's Retry resumes this same build instead of
			// calling start_build() from scratch and creating a duplicate.
			$state = get_transient( $state_key );
			if ( is_array( $state ) && ! empty( $state['bot_id'] ) ) {
				$res->add_data( array_merge( (array) $res->get_error_data(), array( 'build_id' => $build_id ) ) );
			}
		} elseif ( is_array( $res ) ) {
			$res['build_id'] = $build_id;
		}
		$this->send( $res, 'run' );
	}

	/**
	 * The wizard's fields from the current (nonce-verified) POST request,
	 * each unslashed and sanitized as it is read. start_build() validates
	 * them again against its allow-lists.
	 */
	private function read_build_input() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- only called from ajax_run(), after guard() has called check_ajax_referer()
		$text = array( 'template', 'business_name', 'phone', 'industry', 'accent', 'voice', 'tone', 'transfer_number' );
		$area = array( 'description', 'instructions', 'greeting' );
		$in   = array();
		foreach ( $text as $k ) {
			$in[ $k ] = isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
		}
		foreach ( $area as $k ) {
			$in[ $k ] = isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $k ] ) ) : '';
		}
		$in['email']      = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$in['website']    = isset( $_POST['website'] ) && is_string( $_POST['website'] ) ? esc_url_raw( sanitize_text_field( wp_unslash( $_POST['website'] ) ) ) : '';
		$in['post_ids']   = isset( $_POST['post_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['post_ids'] ) ) : array();
		$in['objectives'] = isset( $_POST['objectives'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['objectives'] ) ) : array();
		$in['required']   = isset( $_POST['required'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['required'] ) ) : array();

		// FAQ arrives as a JSON string; decode it, then sanitize every question/answer.
		$faq = array();
		if ( isset( $_POST['faq'] ) && is_string( $_POST['faq'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded here and every value is sanitized in the loop below
			$decoded = json_decode( wp_unslash( $_POST['faq'] ), true );
			foreach ( is_array( $decoded ) ? $decoded : array() as $qa ) {
				if ( is_array( $qa ) ) {
					$faq[] = array(
						'q' => sanitize_text_field( (string) ( $qa['q'] ?? '' ) ),
						'a' => sanitize_textarea_field( (string) ( $qa['a'] ?? '' ) ),
					);
				}
			}
		}
		$in['faq'] = $faq;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $in;
	}

	/** Admin wizard: poll + publish (thin wrapper over finish_build). */
	public function ajax_poll() {
		$this->guard(); // verifies the request nonce + capability
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above already calls check_ajax_referer()
		$build_id = sanitize_text_field( (string) ( wp_unslash( $_POST['build_id'] ?? '' ) ) );
		if ( '' === $build_id ) {
			$this->send( new WP_Error( 'ivoz_onb_no_build_id', __( 'Missing build id — start again.', 'ivoz-ai' ), array( 'status' => 400, 'step' => 'poll' ) ), 'poll' );
			return;
		}
		$res = $this->finish_build( 'ivoz_va_onb_' . get_current_user_id() . '_' . $build_id, true );
		$this->send( $res, 'poll' );
	}

	/* ------------------------------------------------------------------ */
	/* Shared onboarding core — reused by the public self-serve widget     */
	/* ------------------------------------------------------------------ */

	const LOCK_OPTION = 'ivoz_va_onb_lock';
	const LOCK_TTL    = 300;

	/**
	 * Build the knowledge PDF and run backend onboarding steps 1 → 4.
	 *
	 * Touches no superglobals — the caller passes already-unslashed input and a
	 * normalized upload array (or null). Every field is re-sanitized here.
	 *
	 * @param array       $in          Raw-ish input map.
	 * @param array|null  $pdf_upload  [ name, tmp_name ] for an owner PDF, or null.
	 * @param string      $state_key   Transient key for the workflow handle.
	 * @param bool        $allow_posts Honour $in['post_ids'] (WP content). Default false.
	 * @return array|WP_Error  [ workflow_id, bot_id, kb_id ] or WP_Error.
	 */
	public function start_build( array $in, $pdf_upload, $state_key, $allow_posts = false ) {
		if ( function_exists( 'set_time_limit' ) ) {
			// Building the knowledge PDF can genuinely take a while (reading
			// WordPress content, an uploaded PDF, then several backend AI
			// calls) — this only extends the limit for this one slow
			// admin-triggered action, and no-ops silently (@-suppressed) on
			// hosts where set_time_limit() is disabled, same as before.
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			@set_time_limit( 120 );
		}

		$tpl_slug = isset( $in['template'] ) && isset( self::TEMPLATES[ $in['template'] ] ) ? $in['template'] : 'blank';
		list( $workflow_type, $tpl_label ) = self::TEMPLATES[ $tpl_slug ];

		$business_name = sanitize_text_field( $in['business_name'] ?? '' );
		$phone         = sanitize_text_field( $in['phone'] ?? '' );
		$email         = sanitize_email( $in['email'] ?? '' );
		$website       = esc_url_raw( $in['website'] ?? '' );
		$industry      = sanitize_text_field( $in['industry'] ?? '' );
		$description   = sanitize_textarea_field( $in['description'] ?? '' );
		$instructions  = sanitize_textarea_field( $in['instructions'] ?? '' );
		$greeting      = sanitize_textarea_field( $in['greeting'] ?? '' );
		$language      = 'en';
		$accent        = in_array( ( $in['accent'] ?? '' ), array( 'us', 'gb', 'au', 'in' ), true ) ? $in['accent'] : 'us';
		$voice         = sanitize_text_field( $in['voice'] ?? '' );
		$tone          = in_array( ( $in['tone'] ?? '' ), array( 'friendly', 'calm', 'professional' ), true ) ? $in['tone'] : 'friendly';
		$transfer      = sanitize_text_field( $in['transfer_number'] ?? '' );

		if ( '' === $business_name || '' === $phone || '' === $email || '' === $industry || '' === $description ) {
			return new WP_Error( 'ivoz_onb_validate', __( 'Business name, phone number, email, industry and short description are required.', 'ivoz-ai' ), array( 'status' => 400, 'step' => 'validate' ) );
		}

		$objectives = array_map( 'sanitize_key', (array) ( $in['objectives'] ?? array() ) );
		$obj        = function ( $k ) use ( $objectives ) {
			return in_array( $k, $objectives, true );
		};

		// Contact fields the caller marked mandatory (subset of the collected ones).
		$required = array_values( array_intersect(
			array_map( 'sanitize_key', (array) ( $in['required'] ?? array() ) ),
			array( 'name', 'phone', 'email', 'address' )
		) );
		$is_required = function ( $k ) use ( $required ) {
			return in_array( $k, $required, true );
		};

		$api = Ivoz_Plugin::api();

		// An earlier ajax_run() attempt for this exact build already created
		// the remote agent (start_build() persists state as soon as it does,
		// below) but failed after that — at owner-PDF-upload, configure or
		// generate. Resume on that same workflow/agent instead of calling
		// onb_start()/onb_upload_kb() again, which would leave the first
		// agent orphaned as a duplicate on the backend.
		$existing = get_transient( $state_key );
		$resuming = is_array( $existing ) && ! empty( $existing['workflow_id'] ) && ! empty( $existing['bot_id'] );
		$skipped_pages = 0;

		if ( $resuming ) {
			$workflow_id = (string) $existing['workflow_id'];
			$bot_id      = (string) $existing['bot_id'];
			$kb_id       = (string) ( $existing['kb_id'] ?? '' );
		} else {
			$post_ids = $allow_posts ? array_map( 'absint', (array) ( $in['post_ids'] ?? array() ) ) : array();

			$faq = $in['faq'] ?? array();
			if ( is_string( $faq ) ) {
				$faq = json_decode( $faq, true );
			}
			$faq = is_array( $faq ) ? $faq : array();

			/* ---- knowledge sections ---- */
			$sections   = array();
			$sections[] = array(
				'heading' => 'About ' . $business_name,
				'body'    => "You are a {$tpl_label} for {$business_name}" . ( $industry ? " in the {$industry} sector" : '' ) . ".\n"
					. ( $website ? "Website: {$website}\n" : '' )
					. ( $description ? "\n{$description}\n" : '' ),
			);
			if ( $post_ids ) {
				$crawled       = Ivoz_Crawler::collect( $post_ids );
				$sections      = array_merge( $sections, $crawled['sections'] );
				$skipped_pages = $crawled['skipped_pages'];
			}
			$faq_body = '';
			foreach ( $faq as $qa ) {
				$q = sanitize_text_field( is_array( $qa ) ? ( $qa['q'] ?? '' ) : '' );
				$a = sanitize_textarea_field( is_array( $qa ) ? ( $qa['a'] ?? '' ) : '' );
				if ( '' !== $q ) {
					$faq_body .= "Q: {$q}\nA: {$a}\n\n";
				}
			}
			if ( '' !== $faq_body ) {
				$sections[] = array( 'heading' => 'Frequently asked questions', 'body' => $faq_body );
			}
			if ( '' !== $instructions ) {
				$sections[] = array( 'heading' => 'Agent instructions', 'body' => $instructions );
			}

			// Which contact details to collect, and which are mandatory.
			$collect_labels = array(
				'name'    => 'Full name',
				'phone'   => 'Phone number',
				'email'   => 'Email address',
				'address' => 'Postal address',
			);
			$collect_lines = array();
			foreach ( $collect_labels as $f => $label ) {
				if ( ! $obj( $f ) ) {
					continue;
				}
				$collect_lines[] = '- ' . $label . ( $is_required( $f )
					? ' — REQUIRED. Do not end the conversation until you have collected this.'
					: ' — ask for this, but it is optional.' );
			}
			if ( $collect_lines ) {
				$sections[] = array(
					'heading' => 'Contact details to collect from the visitor',
					'body'    => "During the conversation, collect the following:\n" . implode( "\n", $collect_lines ),
				);
			}

			// Action checkboxes (qualify / appointment / transfer) are
			// sent as flags to step3/configure below; the backend writes their
			// instructions into the system prompt with priority over the template's
			// own flow (router/onboarding.py generate_action_instructions).

			$pdf = Ivoz_Knowledge_PDF::build( $sections );

			/* ---- backend: steps 1 → 2, serialized on the account-wide lock ---- */
			if ( ! self::acquire_lock() ) {
				return new WP_Error( 'ivoz_onb_busy', __( 'Another agent is being set up right now. Please try again in a minute.', 'ivoz-ai' ), array( 'status' => 409, 'step' => 'lock' ) );
			}

			$r = $api->onb_start( $workflow_type );
			if ( is_wp_error( $r ) ) {
				self::release_lock();
				return $this->wrap( 'start', $r );
			}
			$workflow_id = (string) ( $r['workflow_id'] ?? '' );
			if ( '' === $workflow_id ) {
				self::release_lock();
				return new WP_Error( 'ivoz_onb_start', __( 'The agent service did not start a workflow.', 'ivoz-ai' ), array( 'status' => 502, 'step' => 'start' ) );
			}

			$r = $api->onb_upload_kb( $workflow_id, $pdf );
			if ( is_wp_error( $r ) ) {
				self::release_lock();
				return $this->wrap( 'knowledge', $r );
			}
			// The workflow is now "processing" — a concurrent step1 gets a fresh row.
			self::release_lock();

			$bot_id = (string) ( $r['bot_id'] ?? '' );
			$kb_id  = (string) ( $r['kb_id'] ?? '' );
			if ( '' === $bot_id ) {
				return new WP_Error( 'ivoz_onb_knowledge', __( 'The agent service did not create an agent.', 'ivoz-ai' ), array( 'status' => 502, 'step' => 'knowledge' ) );
			}

			// Persist recovery state now — the remote agent exists on the
			// backend even if a step below (owner PDF, configure, generate)
			// fails, so ajax_run() can tag that failure with this build_id
			// and a Retry resumes here instead of calling onb_start() again.
			set_transient( $state_key, array(
				'workflow_id' => $workflow_id,
				'bot_id'      => $bot_id,
				'kb_id'       => $kb_id,
			), 30 * MINUTE_IN_SECONDS );
		}

		// Owner-uploaded PDF, if any — ADDED to the same knowledge base as the
		// generated PDF (append=true keeps bot.kb_id), so the agent can search
		// both. Without append the backend created a new KB and pointed the
		// agent at it, silently dropping the pages/FAQs/instructions above.
		// A failure here doesn't stop the build (the agent already exists) —
		// it's reported back so the wizard can warn the owner.
		//
		// On resume, only run this once: if an earlier attempt already tried
		// it (however that turned out), redoing it here would append the
		// owner's PDF into the knowledge base a second time.
		$kb_upload_error = $resuming ? (string) ( $existing['kb_upload_error'] ?? '' ) : '';
		if ( ! ( $resuming && ! empty( $existing['pdf_attempted'] ) )
			&& is_array( $pdf_upload ) && ! empty( $pdf_upload['name'] ) ) {
			$name = sanitize_file_name( $pdf_upload['name'] ?: 'upload.pdf' );
			if ( empty( $pdf_upload['tmp_name'] ) || ! is_uploaded_file( $pdf_upload['tmp_name'] ) ) {
				$kb_upload_error = __( 'Your PDF did not reach WordPress — it may be larger than the server upload limit.', 'ivoz-ai' );
			} elseif ( ! preg_match( '/\.pdf$/i', $name ) ) {
				$kb_upload_error = __( 'Only PDF files can be added to the knowledge base.', 'ivoz-ai' );
			} else {
				$bytes = file_get_contents( $pdf_upload['tmp_name'] );
				$up    = $bytes ? $api->bot_upload_kb( $bot_id, $name, $bytes, 'application/pdf', true ) : new WP_Error( 'ivoz_empty_pdf', __( 'The uploaded PDF is empty.', 'ivoz-ai' ) );
				if ( is_wp_error( $up ) ) {
					$kb_upload_error = $up->get_error_message();
				}
			}
			set_transient( $state_key, array(
				'workflow_id'     => $workflow_id,
				'bot_id'          => $bot_id,
				'kb_id'           => $kb_id,
				'pdf_attempted'   => true,
				'kb_upload_error' => $kb_upload_error,
			), 30 * MINUTE_IN_SECONDS );
		}

		$r = $api->onb_configure( $workflow_id, array(
			'business_name'         => $business_name,
			'business_phone_number' => $phone,
			'assistant_tone'        => $tone,
			'business_email_id'     => $email,
			'language'              => $language,
			'accent'                => $accent,
			'voice'                 => $voice ?: null,
			'transfer_number'       => $transfer ?: null,
			// No "human callback" option in the wizard — always off, so the
			// agent never offers one (overrides the template's callback steps).
			'callback_enabled'      => false,
			'qualify_enabled'       => (bool) $obj( 'qualify' ),
			'appointment_enabled'   => (bool) $obj( 'appointment' ),
			'transfer_enabled'      => (bool) $obj( 'transfer_to_agent' ),
			'collect_name'          => (bool) $obj( 'name' ),
			'collect_phone'         => (bool) $obj( 'phone' ),
			'collect_email'         => (bool) $obj( 'email' ),
			'collect_address'       => (bool) $obj( 'address' ),
			// The wizard's own Greeting box — overrides the backend's
			// auto-generated per-template opening line (Bots.introduction)
			// when the owner wrote one.
			'introduction'          => $greeting ?: null,
			// The owner's instructions go into the system prompt itself, with
			// priority over the template's rules (the knowledge PDF copy
			// above is only consulted on a knowledge-base search).
			'custom_instructions'   => $instructions ?: null,
		) );
		if ( is_wp_error( $r ) ) {
			return $this->wrap( 'configure', $r );
		}

		$r = $api->onb_generate( $workflow_id );
		if ( is_wp_error( $r ) ) {
			return $this->wrap( 'generate', $r );
		}

		return array(
			'workflow_id'   => $workflow_id,
			'bot_id'        => $bot_id,
			'kb_id'         => $kb_id,
			// > 0 means "All pages" (or a large manual selection) silently
			// only imported the first 50 — surfaced so the wizard can tell
			// the owner their knowledge base is incomplete instead of them
			// finding out later when the agent doesn't know about a page.
			'skipped_pages' => $skipped_pages,
			// Non-empty = the owner's PDF was NOT added to the knowledge base.
			'kb_upload_error' => $kb_upload_error,
		);
	}

	/**
	 * Poll the review endpoint; when ready, activate and register the origin.
	 *
	 * @param string $state_key  Transient key from start_build().
	 * @param bool   $publish    True → also make this the site's published agent
	 *                           (admin wizard). False → leave the site default
	 *                           untouched (front-page self-serve).
	 * @return array|WP_Error
	 */
	public function finish_build( $state_key, $publish ) {
		$state = get_transient( $state_key );
		if ( ! is_array( $state ) || empty( $state['workflow_id'] ) ) {
			return new WP_Error( 'ivoz_onb_expired', __( 'Onboarding session expired — start again.', 'ivoz-ai' ), array( 'status' => 410, 'step' => 'poll' ) );
		}

		$api = Ivoz_Plugin::api();
		$rev = $api->onb_review( $state['workflow_id'] );
		if ( is_wp_error( $rev ) ) {
			return $this->wrap( 'poll', $rev );
		}

		$status = $rev['workflow']['status'] ?? 'processing';
		if ( ! in_array( $status, array( 'ready', 'active', 'completed' ), true ) ) {
			return array( 'done' => false, 'status' => $status );
		}

		if ( 'active' !== $status ) {
			$act = $api->onb_activate( $state['workflow_id'] );
			if ( is_wp_error( $act ) ) {
				return $this->wrap( 'activate', $act );
			}
		}

		$origin   = $api->ensure_allowed_origin( $state['bot_id'], Ivoz_Settings::site_origin() );
		$bot_name = $rev['workflow']['business_name'] ?? $state['bot_id'];

		// Only swap the site's published agent once this origin is actually
		// allowed to use it. Publishing first and registering after could
		// replace a previously-working agent with one this site can't yet
		// talk to — the front-end widget gates on origin_allowed() (see
		// Ivoz_Widget::should_show()), so that would silently kill the
		// widget until the owner retries, instead of leaving the old agent
		// live in the meantime.
		if ( $publish && ! is_wp_error( $origin ) ) {
			Ivoz_Settings::update( array( 'agent_id' => $state['bot_id'] ) );
		}

		if ( is_wp_error( $origin ) ) {
			// Keep the build state so the wizard's "Retry website registration"
			// can call this again (the workflow is already active, so a retry
			// skips straight to publish + origin). Deleting it here left a
			// published agent this site could never be registered for from
			// the wizard.
			set_transient( $state_key, $state, 30 * MINUTE_IN_SECONDS );
		} else {
			delete_transient( $state_key );
		}
		// The new agent is now active — let the session endpoint see it.
		delete_transient( 'ivoz_va_agents_' . Ivoz_Settings::account_cache_suffix() );

		// 402 here means check_website_limit() (billing_util.py) rejected this
		// domain — the account is already at its plan's website limit. Surface
		// that distinctly from other origin failures (network, auth, …) so the
		// wizard can point at Billing instead of just logging an error line.
		$origin_data   = is_wp_error( $origin ) ? $origin->get_error_data() : null;
		$origin_status = ( is_array( $origin_data ) && isset( $origin_data['status'] ) ) ? (int) $origin_data['status'] : 0;

		return array(
			'done'          => true,
			'agent_id'      => $state['bot_id'],
			'bot_name'      => $bot_name,
			'origin_ok'     => ! is_wp_error( $origin ),
			'origin_detail' => is_wp_error( $origin ) ? $origin->get_error_message() : '',
			'origin_status' => $origin_status,
		);
	}

	/* ---- helpers ---------------------------------------------------------- */

	/** Re-tag an Ivoz_Api WP_Error with the onboarding step + a safe status. */
	private function wrap( $step, WP_Error $e ) {
		$data   = $e->get_error_data();
		$status = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 502;
		if ( $status < 400 || $status >= 600 ) {
			$status = 502;
		}
		return new WP_Error( 'ivoz_onb_' . $step, $e->get_error_message(), array( 'status' => $status, 'step' => $step ) );
	}

	/** Emit a shared-core result as a wp_ajax JSON envelope (admin path). */
	private function send( $res, $default_step ) {
		if ( is_wp_error( $res ) ) {
			$d = $res->get_error_data();
			wp_send_json_error( array(
				'step'   => ( is_array( $d ) && isset( $d['step'] ) ) ? $d['step'] : $default_step,
				'detail' => $res->get_error_message(),
				// 402 = a plan limit (e.g. check_active_agent_limit in billing_util.py)
				// — the JS uses this to show "Upgrade" instead of a useless Retry.
				'status' => ( is_array( $d ) && isset( $d['status'] ) ) ? (int) $d['status'] : 0,
				// Set by ajax_run() when the remote agent already existed —
				// lets the wizard retry by resuming this build (see runCreate()).
				'build_id' => ( is_array( $d ) && isset( $d['build_id'] ) ) ? (string) $d['build_id'] : '',
			) );
		}
		wp_send_json_success( $res );
	}

	/**
	 * Normalize one $_FILES entry to [ name, tmp_name ] (or null). Only ever
	 * called from ajax_run(), which already calls guard() (nonce + capability)
	 * before reaching here — PHPCS can't trace nonce verification through
	 * that indirection. tmp_name is a PHP-generated temp path, never
	 * user-controlled content; the real security boundary on it is the
	 * is_uploaded_file() check the caller does before ever reading the file
	 * (see start_build()), not sanitizing this string.
	 */
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see docblock above: nonce is guard()'d by the only caller, and tmp_name is a PHP-generated path, not user content
	private function normalize_upload( $field ) {
		if ( empty( $_FILES[ $field ] ) || ! is_array( $_FILES[ $field ] ) || empty( $_FILES[ $field ]['name'] ) ) {
			return null; // nothing chosen
		}
		// A file WAS chosen but PHP rejected it (e.g. over upload_max_filesize):
		// keep the name with an empty tmp_name so start_build() can report it
		// instead of silently building without the owner's PDF.
		if ( empty( $_FILES[ $field ]['tmp_name'] ) || ( isset( $_FILES[ $field ]['error'] ) && UPLOAD_ERR_OK !== (int) $_FILES[ $field ]['error'] ) ) {
			return array( 'name' => sanitize_file_name( (string) $_FILES[ $field ]['name'] ), 'tmp_name' => '' );
		}
		$tmp = (string) $_FILES[ $field ]['tmp_name'];
		return array(
			'name'     => isset( $_FILES[ $field ]['name'] ) ? sanitize_file_name( (string) $_FILES[ $field ]['name'] ) : 'upload.pdf',
			// Only a genuine PHP upload temp file is accepted.
			'tmp_name' => is_uploaded_file( $tmp ) ? $tmp : '',
		);
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	/**
	 * Best-effort account-wide lock around backend steps 1–2. The iVoz backend
	 * reuses a single draft WorkflowConfig per account, so two creators racing
	 * would corrupt each other's agent. add_option() inserts atomically and
	 * fails if the row exists; a lock older than LOCK_TTL is treated as stale.
	 */
	public static function acquire_lock() {
		$now = time();

		if ( wp_using_ext_object_cache() ) {
			if ( wp_cache_add( self::LOCK_OPTION, $now, 'ivoz_va', self::LOCK_TTL ) ) {
				return true;
			}
			$held = (int) wp_cache_get( self::LOCK_OPTION, 'ivoz_va' );
			if ( $held && ( $now - $held ) < self::LOCK_TTL ) {
				return false;
			}
			wp_cache_set( self::LOCK_OPTION, $now, 'ivoz_va', self::LOCK_TTL );
			return true;
		}

		if ( add_option( self::LOCK_OPTION, $now, '', 'no' ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK_OPTION, 0 );
		if ( $held && ( $now - $held ) < self::LOCK_TTL ) {
			return false;
		}
		update_option( self::LOCK_OPTION, $now, 'no' );
		return true;
	}

	public static function release_lock() {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( self::LOCK_OPTION, 'ivoz_va' );
		}
		delete_option( self::LOCK_OPTION );
	}
}
