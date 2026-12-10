<?php
/**
 * "Connect to arosis": links this site to an arosis account without copying
 * an API key.
 *
 *   1. An admin clicks Connect. We store a random state for that user and send
 *      them to arosis, naming this site and our own settings page as the
 *      return address.
 *   2. They sign in to arosis and confirm. arosis sends them back here with a
 *      single-use code.
 *   3. We check the state, then swap the code (server to server) for a token
 *      that works for this site only, and store it where the API key lives.
 *
 * Nothing is sent to arosis until an admin clicks Connect.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Connect {

	const STATE_TRANSIENT_PREFIX = 'arosis_connect_state_';
	const STATE_TTL              = 900; // 15 minutes.

	public function __construct() {
		add_action( 'admin_post_arosis_connect', array( $this, 'start' ) );
		add_action( 'admin_post_arosis_disconnect', array( $this, 'disconnect' ) );
		add_action( 'admin_init', array( $this, 'maybe_finish' ) );
	}

	/** arosis app origin, derived from the API base (…/api/v1/wp). */
	public static function app_url() {
		return preg_replace( '#/api/v1/wp/?$#', '', AROSIS_API_BASE_URL );
	}

	public static function settings_url() {
		return admin_url( 'options-general.php?page=arosis-visibility' );
	}

	public static function connect_action_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=arosis_connect' ), 'arosis_connect' );
	}

	public static function disconnect_action_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=arosis_disconnect' ), 'arosis_disconnect' );
	}

	public function start() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'arosis-visibility' ), 403 );
		}
		check_admin_referer( 'arosis_connect' );

		$state = wp_generate_password( 32, false, false );
		set_transient( self::STATE_TRANSIENT_PREFIX . get_current_user_id(), $state, self::STATE_TTL );

		$url = add_query_arg(
			array(
				'site'   => rawurlencode( home_url() ),
				'return' => rawurlencode( self::settings_url() ),
				'state'  => rawurlencode( $state ),
			),
			self::app_url() . '/connect/wordpress'
		);

		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- deliberate hop to the arosis app.
		exit;
	}

	/** Handles the return from arosis on our settings page. */
	public function maybe_finish() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the state parameter below is the CSRF check for this OAuth-style return.
		if ( ! isset( $_GET['page'] ) || 'arosis-visibility' !== $_GET['page'] ) {
			return;
		}
		if ( ! isset( $_GET['arosis_code'] ) && ! isset( $_GET['arosis_error'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$key      = self::STATE_TRANSIENT_PREFIX . get_current_user_id();
		$expected = get_transient( $key );
		$state    = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		delete_transient( $key );

		if ( isset( $_GET['arosis_error'] ) ) {
			$this->finish_with( 'cancelled' );
		}
		if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
			$this->finish_with( 'state' );
		}

		$code = sanitize_text_field( wp_unslash( $_GET['arosis_code'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$response = wp_remote_post(
			AROSIS_API_BASE_URL . '/connect/exchange',
			AROSVI_Api_Client::http_args( array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'timeout' => 15,
				'body'    => wp_json_encode(
					array(
						'code'     => $code,
						'site_url' => home_url(),
					)
				),
			) )
		);

		$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['token'] ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			$this->finish_with( 'exchange' );
		}

		// Stored where a pasted/baked key lives, so every existing call path
		// authenticates with it unchanged. The admin clicked Connect, so this
		// is consent; saving the key then fires the first sync.
		AROSVI_Consent::grant();
		update_option( AROSVI_Api_Client::OPTION_API_KEY, sanitize_text_field( $body['token'] ) );
		$this->finish_with( 'connected' );
	}

	public function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'arosis-visibility' ), 403 );
		}
		check_admin_referer( 'arosis_disconnect' );
		AROSVI_Consent::revoke();
		delete_option( AROSVI_Api_Client::OPTION_API_KEY );
		delete_option( AROSVI_Api_Client::OPTION_LAST_SYNC );
		$this->finish_with( 'disconnected' );
	}

	private function finish_with( $result ) {
		wp_safe_redirect( add_query_arg( 'arosis_connect', $result, self::settings_url() ) );
		exit;
	}

	/** Admin notice text for the ?arosis_connect= result, or '' for none. */
	public static function result_message() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$result = isset( $_GET['arosis_connect'] ) ? sanitize_key( wp_unslash( $_GET['arosis_connect'] ) ) : '';
		switch ( $result ) {
			case 'connected':
				return array( 'success', __( 'Connected to arosis. Your business details are syncing now.', 'arosis-visibility' ) );
			case 'disconnected':
				return array( 'info', __( 'Disconnected. The plugin keeps serving the last details it synced. To stop arosis accepting this site entirely, also disconnect it in your arosis dashboard.', 'arosis-visibility' ) );
			case 'cancelled':
				return array( 'warning', __( 'Connection cancelled.', 'arosis-visibility' ) );
			case 'state':
				return array( 'error', __( 'That connect link expired or came from a different browser session. Click Connect to arosis again.', 'arosis-visibility' ) );
			case 'exchange':
				return array( 'error', __( 'arosis could not complete the connection. Click Connect to arosis again; if it keeps failing, email success@arosis.ai.', 'arosis-visibility' ) );
		}
		return array();
	}
}
