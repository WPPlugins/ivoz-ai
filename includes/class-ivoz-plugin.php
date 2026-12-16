<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the admin screen and the public widget. Kept deliberately small.
 */
final class Ivoz_Plugin {

	private static $instance = null;
	private $booted = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		( new Ivoz_Admin() )->hooks();
		( new Ivoz_Onboarding() )->hooks();
		( new Ivoz_Widget() )->hooks();
		( new Ivoz_Selfserve() )->hooks();
	}

	/** Shared API client factory. */
	public static function api() {
		return new Ivoz_Api();
	}
}
