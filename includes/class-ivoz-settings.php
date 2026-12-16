<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper around the single option array `ivoz_voice_agent_settings`.
 * Keeps defaults in one place and hides the private credential/token keys.
 */
class Ivoz_Settings {

	const PRIVATE_KEYS = array( 'account_password', '_token', '_token_expires', '_token_base_url' );

	public static function defaults() {
		return array(
			'api_base_url'       => 'https://api.ivoz.ai',
			// Optional. Where the *browser* reaches the realtime gateway, when
			// that differs from api_base_url (e.g. WordPress in Docker calling a
			// backend on the host). Empty = derive from api_base_url.
			'realtime_base_url'  => '',
			'account_email'      => '',
			'account_password'   => '',
			'_token'             => '',
			'_token_expires'     => 0,
			// The api_base_url the cached _token was actually minted against.
			// Ivoz_Api::token() treats _token as invalid if this ever differs
			// from the current api_base_url, regardless of which settings-save
			// path changed the host — a stored JWT for one host must never be
			// sent as Authorization to a different one.
			'_token_base_url'    => '',
			'agent_id'           => '',
			'language'           => 'English',
			'interaction_mode'   => 'voice',     // voice | chat | both (let the visitor pick)
			'cta_text'           => __( 'Talk to AI', 'ivoz-ai' ),
			'position'           => 'bottom-right',
			'accent_color'       => '#4f46e5',
			'display'            => 'all',        // all | front | ids
			'page_ids'           => '',           // CSV of post IDs when display = ids
			'consent_text'       => __( 'This voice assistant records the conversation to answer your questions and may be reviewed to improve service.', 'ivoz-ai' ),
			'fallback_cta_label' => __( 'Contact us', 'ivoz-ai' ),
			'fallback_cta_url'   => '',
			// Off by default, site-owner opt-in only — see
			// Ivoz_Widget::show_branding()'s docblock for why this can never
			// be plan-gated again.
			'show_branding'      => false,
		);
	}

	public static function all() {
		$stored = get_option( IVOZ_VA_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::defaults(), $stored );
	}

	public static function get( $key, $fallback = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Merge $patch into the stored option. Unknown keys are dropped.
	 */
	public static function update( array $patch ) {
		$current = self::all();
		$allowed = array_keys( self::defaults() );
		foreach ( $patch as $k => $v ) {
			if ( in_array( $k, $allowed, true ) ) {
				$current[ $k ] = $v;
			}
		}
		update_option( IVOZ_VA_OPTION, $current );
		return $current;
	}

	public static function seed_defaults() {
		if ( ! get_option( IVOZ_VA_OPTION ) ) {
			update_option( IVOZ_VA_OPTION, self::defaults() );
		}
	}

	/**
	 * Settings safe to hand to the browser / render as form values.
	 */
	public static function public_view() {
		$all = self::all();
		foreach ( self::PRIVATE_KEYS as $k ) {
			unset( $all[ $k ] );
		}
		$all['has_password'] = '' !== (string) self::get( 'account_password', '' );
		$all['connected']    = '' !== (string) self::get( '_token', '' );
		return $all;
	}

	/**
	 * Suffix for every account-scoped transient (owned_active_agents(),
	 * billing plan). Tied to which account is actually connected (email +
	 * api host + token), not left as one bare global key — a bare key meant
	 * that disconnecting one iVoz account and connecting a different one on
	 * the same site could still serve the *previous* account's cached agent
	 * list / plan for up to the cache's TTL, since nothing about the key
	 * changed when the account did. Changing account_email, api_base_url or
	 * the token changes this suffix, so a cache from before an account
	 * switch is never read after it.
	 */
	public static function account_cache_suffix() {
		return substr( md5( self::get( 'account_email', '' ) . '|' . self::get( 'api_base_url', '' ) . '|' . self::get( '_token', '' ) ), 0, 12 );
	}

	/**
	 * Clears every account-scoped transient outright, for the moment a
	 * connect/disconnect/re-login actually happens rather than waiting for
	 * account_cache_suffix() to naturally roll over — belt-and-braces so a
	 * stale value is never visible even for the length of one cache TTL.
	 */
	public static function clear_account_caches() {
		$suffix = self::account_cache_suffix();
		delete_transient( 'ivoz_va_agents_' . $suffix );
		delete_transient( 'ivoz_va_plan_' . $suffix );
	}

	/**
	 * scheme://host of the site — must match the server's _normalize_origin().
	 */
	public static function site_origin() {
		$parts  = wp_parse_url( home_url() );
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( ! empty( $parts['port'] ) ) {
			$host .= ':' . $parts['port'];
		}
		return $host ? $scheme . '://' . $host : '';
	}
}
