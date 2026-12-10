<?php
/**
 * Fetches a pending Google Site Verification meta tag from AROSIS and
 * outputs it into <head> once a site admin has approved it (1.1.10) — the
 * WordPress-plugin side of the auto-verify
 * flow that lets a new client's site become a verified Search Console
 * property without any manual Search Console UI work on their end. Mirrors
 * AROSVI_Schema_Injector: reads only from a cached option in wp_head, never
 * makes a live API call on page render.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Site_Verification {

	const OPTION_TOKEN_CACHE = 'arosis_site_verification_token';
	/** 1.1.10: a token from arosis waiting for a site admin's approval. Never printed. */
	const OPTION_PENDING     = 'arosis_site_verification_pending';

	public function __construct() {
		add_action( 'wp_head', array( $this, 'output_meta_tag' ) );
		add_action( 'admin_notices', array( $this, 'pending_notice' ) );
		add_action( 'admin_post_arosvi_sv_approve', array( $this, 'handle_approve' ) );
		add_action( 'admin_post_arosvi_sv_reject', array( $this, 'handle_reject' ) );
	}

	/**
	 * The pending token, if it is a valid one.
	 *
	 * @return array|null { token, metaName }
	 */
	public static function get_pending() {
		$p = get_option( self::OPTION_PENDING, null );
		return is_array( $p ) && isset( $p['token'], $p['metaName'] ) && self::is_valid( $p['metaName'], $p['token'] ) ? $p : null;
	}

	/**
	 * Admin notice (manage_options only): a new verification tag needs approval
	 * before it goes into <head>. Every value is escaped.
	 */
	public function pending_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$pending = self::get_pending();
		if ( ! $pending ) {
			return;
		}
		$action = admin_url( 'admin-post.php' );
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'arosis: approve a Google Search Console verification tag?', 'arosis-visibility' ) . '</strong></p>';
		echo '<p>' . esc_html__( 'arosis asks to add a Google site-verification tag to this site, so the Google account connected to arosis can verify this site in Google Search Console. Approve only if you (or your team) connected Google to arosis for this site. Nothing is added until you approve.', 'arosis-visibility' ) . '</p>';
		echo '<p><code>' . esc_html( $pending['metaName'] ) . ' = ' . esc_html( $pending['token'] ) . '</code></p><p>';
		echo '<form method="post" action="' . esc_url( $action ) . '" style="display:inline">';
		wp_nonce_field( 'arosvi_sv_approve' );
		echo '<input type="hidden" name="action" value="arosvi_sv_approve" /><button type="submit" class="button button-primary">' . esc_html__( 'Approve and add the tag', 'arosis-visibility' ) . '</button></form> ';
		echo '<form method="post" action="' . esc_url( $action ) . '" style="display:inline">';
		wp_nonce_field( 'arosvi_sv_reject' );
		echo '<input type="hidden" name="action" value="arosvi_sv_reject" /><button type="submit" class="button">' . esc_html__( "Don't add it", 'arosis-visibility' ) . '</button></form></p></div>';
	}

	/** Approve: the pending token becomes the live tag, and arosis is told it is in place. */
	public function handle_approve() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'arosis-visibility' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'arosvi_sv_approve' );
		$pending = self::get_pending();
		delete_option( self::OPTION_PENDING );
		if ( $pending ) {
			update_option(
				self::OPTION_TOKEN_CACHE,
				array(
					'token'    => $pending['token'],
					'metaName' => $pending['metaName'],
				),
				false
			);
			$api_key = AROSVI_Api_Client::get_api_key();
			if ( '' !== $api_key ) {
				$this->report_status( $api_key, 'verified', '' );
			}
		}
		self::back();
	}

	/** Reject: the pending token is dropped; the live tag (if any) is unchanged. */
	public function handle_reject() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'arosis-visibility' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'arosvi_sv_reject' );
		delete_option( self::OPTION_PENDING );
		self::back();
	}

	private static function back() {
		$to = wp_get_referer();
		wp_safe_redirect( $to ? $to : admin_url() );
		exit;
	}

	/**
	 * Only a Google site-verification tag with a token shaped like Google's
	 * (1.1.8). Anything else from the API, or in an older cache, is ignored, so
	 * arosis can never be used to verify the site for some other account or tool.
	 *
	 * @param mixed $meta_name Meta name.
	 * @param mixed $token     Token.
	 * @return bool
	 */
	public static function is_valid( $meta_name, $token ) {
		return 'google-site-verification' === $meta_name
			&& is_string( $token )
			&& 1 === preg_match( '/^[A-Za-z0-9_-]{20,100}$/', $token );
	}

	public function output_meta_tag() {
		$cache = get_option( self::OPTION_TOKEN_CACHE, null );
		if ( ! is_array( $cache ) || ! isset( $cache['token'], $cache['metaName'] ) || ! self::is_valid( $cache['metaName'], $cache['token'] ) ) {
			return;
		}

		printf(
			"\n<meta name=\"%s\" content=\"%s\" />\n",
			esc_attr( $cache['metaName'] ),
			esc_attr( $cache['token'] )
		);
	}

	/**
	 * Fetches the pending token (if any). The tag already live is confirmed to
	 * arosis again; a new or different token is held for a site admin's
	 * approval (1.1.10) and reported only when approved (handle_approve()), so
	 * arosis alone can never put a verification tag on the site. Called as
	 * part of AROSVI_Api_Client::sync().
	 */
	public function sync( $api_key ) {
		$response = wp_remote_get(
			AROSIS_API_BASE_URL . '/site-verification',
			AROSVI_Api_Client::http_args( array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Accept'        => 'application/json',
				),
				'timeout' => 15,
			) )
		);

		if ( is_wp_error( $response ) ) {
			$this->report_status( $api_key, 'error', $response->get_error_message() );
			return;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			$this->report_status(
				$api_key,
				'error',
				/* translators: %d: HTTP status code */
				sprintf( __( 'arosis site-verification API returned status %d.', 'arosis-visibility' ), $code )
			);
			return;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			$this->report_status( $api_key, 'error', __( 'arosis site-verification API returned an unreadable response.', 'arosis-visibility' ) );
			return;
		}

		if ( empty( $body['token'] ) ) {
			// Nothing pending — either not a candidate for auto-verify yet,
			// already verified, or verification failed on the backend.
			// Nothing to report; this isn't an error state for the plugin.
			// A token still waiting for approval is no longer wanted (1.1.10).
			delete_option( self::OPTION_PENDING );
			return;
		}

		$meta_name = isset( $body['metaName'] ) ? $body['metaName'] : 'google-site-verification';
		if ( ! self::is_valid( $meta_name, $body['token'] ) ) {
			delete_option( self::OPTION_TOKEN_CACHE );
			delete_option( self::OPTION_PENDING );
			$this->report_status( $api_key, 'error', __( 'arosis sent a site-verification tag this plugin does not accept.', 'arosis-visibility' ) );
			return;
		}

		$live = get_option( self::OPTION_TOKEN_CACHE, null );
		if ( is_array( $live ) && isset( $live['token'], $live['metaName'] ) && $live['token'] === $body['token'] && $live['metaName'] === $meta_name ) {
			$this->report_status( $api_key, 'verified', '' );
			return;
		}

		update_option(
			self::OPTION_PENDING,
			array(
				'token'    => $body['token'],
				'metaName' => $meta_name,
				'received' => time(),
			),
			false
		);
	}

	private function report_status( $api_key, $status, $message ) {
		wp_remote_post(
			AROSIS_API_BASE_URL . '/site-verification/sync-status',
			AROSVI_Api_Client::http_args( array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'timeout' => 10,
				'body'    => wp_json_encode(
					array(
						'status'  => $status,
						'message' => $message ? $message : null,
					)
				),
			) )
		);
	}
}
