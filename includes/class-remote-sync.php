<?php
/**
 * Lets AROSIS trigger an immediate sync (the same logic the daily cron
 * runs) instead of the site waiting up to 24h for its next scheduled tick.
 * Used right after a client completes Google OAuth, so Site Verification
 * auto-verify (see class-site-verification.php) starts within
 * seconds/minutes rather than up to a day later. Auth is the same shared
 * Bearer API key already used for outbound calls to AROSIS — no new secret
 * to distribute. This is purely an accelerator: if a site is unreachable or
 * running an older plugin version without this route, the daily cron still
 * covers it, nothing depends solely on this endpoint firing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Remote_Sync {

	const NAMESPACE = 'arosis/v1';
	const ROUTE     = '/sync';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	public function register_route() {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_sync' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);
	}

	/**
	 * Validates the Authorization: Bearer <key> header against the API key
	 * already stored by AROSVI_Api_Client (the same key the client pasted into
	 * the plugin settings page and that AROSIS uses to authenticate its own
	 * outbound calls) — so trust flows both directions off one shared secret.
	 */
	public function check_auth( $request ) {
		$auth_header = $request->get_header( 'authorization' );
		if ( ! $auth_header || 0 !== strpos( $auth_header, 'Bearer ' ) ) {
			return false;
		}

		$provided = trim( substr( $auth_header, 7 ) );
		$expected = AROSVI_Api_Client::get_api_key();

		if ( '' === $expected || ! AROSVI_Consent::has_consent() ) {
			return false;
		}

		// A site linked via "Connect to arosis" holds a per-site token that
		// arosis only stores hashed, so arosis presents "sha256:<hash>". This
		// route only triggers a pull from arosis, so the hash is enough.
		if ( 0 === strpos( $provided, 'sha256:' ) ) {
			return hash_equals( hash( 'sha256', $expected ), substr( $provided, 7 ) );
		}

		return hash_equals( $expected, $provided );
	}

	public function handle_sync( $request ) {
		if ( ! function_exists( 'arosis_visibility_run_sync' ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'Sync function not available.' ), 500 );
		}

		arosis_visibility_run_sync();

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
