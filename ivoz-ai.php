<?php
/**
 * Plugin Name:       iVoz AI
 * Plugin URI:        https://ivoz.ai/
 * Description:        Adds a browser voice-AI widget to your site, powered by an iVoz agent. Visitors click "Talk to AI", grant microphone access and speak with your agent — no phone call, no exposed API keys.
 * Version:           1.0.6
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            iVoz
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ivoz-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'IVOZ_VA_VERSION', '1.0.6' );
define( 'IVOZ_VA_FILE', __FILE__ );
define( 'IVOZ_VA_DIR', plugin_dir_path( __FILE__ ) );
define( 'IVOZ_VA_URL', plugin_dir_url( __FILE__ ) );
define( 'IVOZ_VA_OPTION', 'ivoz_voice_agent_settings' );

require_once IVOZ_VA_DIR . 'includes/class-ivoz-settings.php';
require_once IVOZ_VA_DIR . 'includes/class-ivoz-ratelimit.php';
require_once IVOZ_VA_DIR . 'includes/class-ivoz-api.php';
require_once IVOZ_VA_DIR . 'includes/class-ivoz-crawler.php';
require_once IVOZ_VA_DIR . 'includes/class-ivoz-knowledge-pdf.php';
require_once IVOZ_VA_DIR . 'includes/class-ivoz-plugin.php';
require_once IVOZ_VA_DIR . 'admin/class-ivoz-admin.php';
require_once IVOZ_VA_DIR . 'admin/class-ivoz-onboarding.php';
require_once IVOZ_VA_DIR . 'public/class-ivoz-widget.php';
require_once IVOZ_VA_DIR . 'public/class-ivoz-selfserve.php';

register_activation_hook( __FILE__, array( 'Ivoz_Settings', 'seed_defaults' ) );

add_action( 'plugins_loaded', function () {
	// No load_plugin_textdomain() call — discouraged since WP 4.6 for a
	// WordPress.org-hosted plugin (translations under this slug are loaded
	// automatically; a manual call here can only ever load a stale bundled
	// copy instead of the current one from translate.wordpress.org).
	Ivoz_Plugin::instance()->boot();
} );
