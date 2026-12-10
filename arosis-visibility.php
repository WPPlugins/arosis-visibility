<?php
/**
 * Plugin Name: Arosis Visibility
 * Plugin URI: https://arosis.ai/setup-guide/wordpress
 * Description: Keeps your business information accurate and visible to AI search tools. Automatically syncs with your Arosis dashboard — no technical knowledge required.
 * Version: 1.1.10
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Arosis
 * Author URI: https://arosis.ai
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: arosis-visibility
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'AROSIS_VISIBILITY_VERSION', '1.1.10' );
define( 'AROSIS_VISIBILITY_FILE', __FILE__ );
define( 'AROSIS_VISIBILITY_DIR', plugin_dir_path( __FILE__ ) );
define( 'AROSIS_VISIBILITY_URL', plugin_dir_url( __FILE__ ) );
define( 'AROSIS_VISIBILITY_MIN_PHP', '7.4' );
define( 'AROSIS_VISIBILITY_MIN_WP', '5.8' );

/**
 * Below the minimum PHP or WordPress version the plugin loads nothing and
 * shows an admin notice, rather than failing.
 */
function arosis_visibility_requirements_met() {
	global $wp_version;
	return version_compare( PHP_VERSION, AROSIS_VISIBILITY_MIN_PHP, '>=' )
		&& version_compare( $wp_version, AROSIS_VISIBILITY_MIN_WP, '>=' );
}

function arosis_visibility_requirements_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html(
			sprintf(
				/* translators: 1: required PHP version, 2: required WordPress version */
				__( 'arosis Visibility needs PHP %1$s and WordPress %2$s or newer, so it is not running. Please update PHP or WordPress.', 'arosis-visibility' ),
				AROSIS_VISIBILITY_MIN_PHP,
				AROSIS_VISIBILITY_MIN_WP
			)
		)
	);
}

if ( ! arosis_visibility_requirements_met() ) {
	add_action( 'admin_notices', 'arosis_visibility_requirements_notice' );
	return;
}

// Values baked in per-client at download time, if this zip came from the
// dashboard. Defines AROSIS_BAKED_API_BASE_URL / AROSIS_BAKED_API_KEY, or
// nothing at all for an unbaked build-from-source.
require_once AROSIS_VISIBILITY_DIR . 'includes/generated-config.php';

// Base URL for the arosis API. Resolution order:
//   1. An explicit AROSIS_API_BASE_URL define in wp-config.php always wins.
//   2. Otherwise, when AROSIS_DEV_MODE is set, use the local dev server.
//   3. Otherwise, the URL baked into this zip when the client downloaded it.
//   4. Otherwise, the production default below.
//
// There is deliberately no settings-page field for this (removed in 1.1.0):
// an endpoint editable from wp-admin is a WordPress.org review flag, and only
// a developer ever needs to change it — wp-config.php covers that.
//
// AROSIS_DEV_MODE sits above the baked URL on purpose: it is opt-in, only ever
// set by hand in wp-config.php on a developer's own machine, and a developer
// who set it means it. It can never be reached by accident on a customer site
// — and the generator refuses to bake a localhost URL in the first place, so
// the two localhost paths into a customer install are both closed.
define( 'AROSIS_API_BASE_URL_DEFAULT', 'https://arosis.ai/api/v1/wp' );

if ( ! defined( 'AROSIS_API_BASE_URL' ) ) {
	if ( defined( 'AROSIS_DEV_MODE' ) && AROSIS_DEV_MODE ) {
		define( 'AROSIS_API_BASE_URL', 'http://localhost:3000/api/v1/wp' );
	} elseif ( defined( 'AROSIS_BAKED_API_BASE_URL' ) && 0 === strpos( (string) AROSIS_BAKED_API_BASE_URL, 'https://' ) ) {
		// 1.1.8: a baked URL must be https; anything else falls to the default.
		define( 'AROSIS_API_BASE_URL', untrailingslashit( AROSIS_BAKED_API_BASE_URL ) );
	} else {
		define( 'AROSIS_API_BASE_URL', AROSIS_API_BASE_URL_DEFAULT );
	}
}

define( 'AROSIS_VISIBILITY_CRON_HOOK', 'arosis_visibility_daily_sync' );

require_once AROSIS_VISIBILITY_DIR . 'includes/class-api-client.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-settings-page.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-connect.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-consent.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-schema-merge.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-schema-injector.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-site-verification.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-remote-sync.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-content-blocks.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-content-drafts.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-page-schema.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-robots-txt.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-llms-txt.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-indexnow-key.php';
require_once AROSIS_VISIBILITY_DIR . 'includes/class-php-notice.php';

/**
 * Boots all plugin components. Each class wires its own hooks in its
 * constructor, so this just needs to instantiate them once.
 */
function arosis_visibility_init() {
	new AROSVI_Api_Client();
	new AROSVI_Settings_Page();
	new AROSVI_Connect();
	new AROSVI_Consent();
	new AROSVI_Schema_Injector();
	new AROSVI_Site_Verification();
	new AROSVI_Remote_Sync();
	new AROSVI_Content_Blocks();
	AROSVI_Content_Drafts::register_hooks();
	new AROSVI_Page_Schema();
	new AROSVI_Robots_Txt();
	new AROSVI_Llms_Txt();
	new AROSVI_IndexNow_Key();
	new AROSVI_Php_Notice();
}
add_action( 'plugins_loaded', 'arosis_visibility_init' );

/**
 * Runs the scheduled daily sync: fetch fresh Knowledge Base data and report
 * the result back to arosis. Scheduled only after an admin consents (see
 * AROSVI_Consent), and also run by the "Sync Now" button.
 */
function arosis_visibility_run_sync() {
	$client = new AROSVI_Api_Client();
	$client->sync();
}
add_action( AROSIS_VISIBILITY_CRON_HOOK, 'arosis_visibility_run_sync' );

/**
 * Activation contacts no server and schedules nothing: syncing starts only
 * after an admin clicks "Connect to arosis" or "Start syncing with arosis".
 * It only registers the /llms.txt and IndexNow key rewrite rules so the flush
 * includes them.
 */
function arosis_visibility_activate() {
	AROSVI_Llms_Txt::register_rewrite_rule();
	AROSVI_IndexNow_Key::register_rewrite_rule();
	flush_rewrite_rules();
}
register_activation_hook( AROSIS_VISIBILITY_FILE, 'arosis_visibility_activate' );

function arosis_visibility_deactivate() {
	wp_clear_scheduled_hook( AROSIS_VISIBILITY_CRON_HOOK );
	flush_rewrite_rules();
}
register_deactivation_hook( AROSIS_VISIBILITY_FILE, 'arosis_visibility_deactivate' );
