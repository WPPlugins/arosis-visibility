<?php
/**
 * Sync consent: the plugin contacts arosis only after an admin explicitly
 * asks it to (WordPress.org Guideline 7).
 *
 * Activating the plugin does nothing remote and schedules nothing. Consent is
 * recorded when an admin:
 *   - completes "Connect to arosis" (AROSVI_Connect), or
 *   - clicks "Start syncing with arosis" on a dashboard-downloaded build that
 *     carries a baked API key (handled here), or
 *   - pastes and saves an API key in the developer field.
 * Only then is the daily sync scheduled. Disconnecting withdraws consent and
 * unschedules it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Consent {

	const OPTION_CONSENT        = 'arosis_sync_consent';
	const OPTION_PLUGIN_VERSION = 'arosis_plugin_version';

	public function __construct() {
		add_action( 'admin_post_arosis_start_sync', array( $this, 'start_sync' ) );
		add_action( 'admin_notices', array( $this, 'plugins_screen_notice' ) );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 5 );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
	}

	public static function has_consent() {
		return (bool) get_option( self::OPTION_CONSENT, false );
	}

	/** Records consent and schedules the daily sync. Makes no HTTP request. */
	public static function grant() {
		if ( ! self::has_consent() ) {
			update_option( self::OPTION_CONSENT, time(), false );
		}
		self::ensure_schedule();
	}

	public static function revoke() {
		delete_option( self::OPTION_CONSENT );
		wp_clear_scheduled_hook( AROSIS_VISIBILITY_CRON_HOOK );
	}

	/** Keeps the daily cron in place for consented sites (e.g. after reactivation). */
	public static function ensure_schedule() {
		if ( self::has_consent() && ! wp_next_scheduled( AROSIS_VISIBILITY_CRON_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', AROSIS_VISIBILITY_CRON_HOOK );
		}
	}

	public static function has_baked_key() {
		return defined( 'AROSIS_BAKED_API_KEY' ) && '' !== trim( (string) AROSIS_BAKED_API_KEY );
	}

	/** True when the admin still needs to click "Start syncing with arosis". */
	public static function awaiting_start() {
		return self::has_baked_key() && ! self::has_consent();
	}

	public static function start_sync_action_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=arosis_start_sync' ), 'arosis_start_sync' );
	}

	/**
	 * One-time migration from 1.1.x, where activation seeded the baked key and
	 * scheduled syncing without asking. A site that already holds a key and has
	 * synced at least once was connected and keeps working; any other site has
	 * its schedule removed and waits for an explicit click. No HTTP request.
	 */
	public static function maybe_upgrade() {
		if ( AROSIS_VISIBILITY_VERSION === get_option( self::OPTION_PLUGIN_VERSION ) ) {
			return;
		}

		if ( ! self::has_consent() ) {
			if ( '' !== AROSVI_Api_Client::get_api_key() && AROSVI_Api_Client::get_last_sync() ) {
				self::grant();
			} else {
				wp_clear_scheduled_hook( AROSIS_VISIBILITY_CRON_HOOK );
			}
		}

		update_option( self::OPTION_PLUGIN_VERSION, AROSIS_VISIBILITY_VERSION );
	}

	/** "Start syncing with arosis": the consent click for baked-key builds. */
	public function start_sync() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'arosis-visibility' ), 403 );
		}
		check_admin_referer( 'arosis_start_sync' );

		if ( self::has_baked_key() ) {
			self::grant();
			if ( '' === AROSVI_Api_Client::get_api_key() ) {
				// Saving the key fires the first sync (see AROSVI_Settings_Page::on_api_key_saved()).
				update_option( AROSVI_Api_Client::OPTION_API_KEY, trim( (string) AROSIS_BAKED_API_KEY ) );
			} else {
				arosis_visibility_run_sync();
			}
			$result = 'connected';
		} else {
			$result = 'exchange';
		}

		wp_safe_redirect( add_query_arg( 'arosis_connect', $result, AROSVI_Connect::settings_url() ) );
		exit;
	}

	/** Explains on Plugins (and our own page) that nothing syncs until the admin acts. */
	public function plugins_screen_notice() {
		if ( ! current_user_can( 'manage_options' ) || self::has_consent() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'settings_page_arosis-visibility' ), true ) ) {
			return;
		}

		if ( self::has_baked_key() ) {
			$message = __( 'This copy of the plugin was downloaded from your arosis dashboard and is ready to connect. Nothing is sent to arosis until you click "Start syncing with arosis" on the settings page.', 'arosis-visibility' );
			$label   = __( 'Start syncing with arosis', 'arosis-visibility' );
		} else {
			$message = __( 'Nothing is sent to arosis until you connect this site on the settings page.', 'arosis-visibility' );
			$label   = __( 'Connect to arosis', 'arosis-visibility' );
		}

		if ( 'plugins' !== $screen->id ) {
			printf(
				'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p></div>',
				esc_html__( 'arosis Visibility:', 'arosis-visibility' ),
				esc_html( $message )
			);
			return;
		}

		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'arosis Visibility:', 'arosis-visibility' ),
			esc_html( $message ),
			esc_url( AROSVI_Connect::settings_url() ),
			esc_html( $label )
		);
	}
}
