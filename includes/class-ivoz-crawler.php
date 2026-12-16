<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gathers plain text for the agent's knowledge base from this site's own
 * published WordPress posts/pages (read straight from the DB, blocks
 * rendered). No external-URL fetching — that capability (and its SSRF
 * guards) was removed; this only ever reads content this site already
 * owns and serves itself.
 *
 * Returns [ ['heading' => title, 'body' => text], ... ] for Ivoz_Knowledge_PDF.
 */
class Ivoz_Crawler {

	const PER_ITEM_CHARS = 8000;

	/**
	 * @return array{ sections: array, skipped_pages: int } skipped_pages is
	 *         how many of $post_ids were dropped by the 50-page cap below
	 *         (0 if $post_ids fit) — surfaced to the wizard so "All pages"
	 *         on a large site doesn't silently import only part of the
	 *         site with no indication anything was left out.
	 */
	public static function collect( array $post_ids ) {
		$sections = array();

		$unique_ids    = array_unique( array_map( 'absint', $post_ids ) );
		$capped_ids    = array_slice( $unique_ids, 0, 50 );
		$skipped_pages = count( $unique_ids ) - count( $capped_ids );

		foreach ( $capped_ids as $pid ) {
			if ( ! $pid ) {
				continue;
			}
			$post = get_post( $pid );
			if ( ! $post || 'publish' !== $post->post_status ) {
				continue;
			}
			// Never pull password-protected content into the knowledge base —
			// post_status is still 'publish' for these (WordPress tracks the
			// password separately), so skipping only unpublished posts let a
			// page the owner deliberately gated behind a password get read out
			// to any anonymous chat/voice visitor who asked about it.
			if ( '' !== $post->post_password ) {
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 'the_content' is WordPress core's own filter (the same rendering theme content goes through), not a hook this plugin defines/owns
			$text = self::html_to_text( apply_filters( 'the_content', $post->post_content ) );
			if ( '' !== $text ) {
				$sections[] = array(
					'heading' => get_the_title( $post ) . ' — ' . get_permalink( $post ),
					'body'    => self::clip( $text ),
				);
			}
		}

		return array( 'sections' => $sections, 'skipped_pages' => $skipped_pages );
	}

	private static function clip( $text ) {
		if ( strlen( $text ) > self::PER_ITEM_CHARS ) {
			$text = substr( $text, 0, self::PER_ITEM_CHARS ) . ' …';
		}
		return $text;
	}

	private static function html_to_text( $html ) {
		$html = (string) $html;
		// keep only the <body> if present
		if ( preg_match( '#<body\b[^>]*>(.*?)</body>#is', $html, $m ) ) {
			$html = $m[1];
		}
		$html = preg_replace( '#<(script|style|nav|header|footer|form|noscript)\b[^>]*>.*?</\1>#is', ' ', $html );
		$html = preg_replace( '#<br\s*/?>#i', "\n", $html );
		$html = preg_replace( '#</(p|div|li|h[1-6]|tr)>#i', "\n", $html );
		$text = wp_strip_all_tags( $html, false );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( "/[ \t]+/", ' ', $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( $text );
	}
}
