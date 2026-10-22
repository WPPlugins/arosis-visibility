<?php
/**
 * Fetches a pending Google Site Verification meta tag from AROSIS and
 * outputs it into <head> — the WordPress-plugin side of the auto-verify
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

	public function __construct() {
		add_action( 'wp_head', array( $this, 'output_meta_tag' ) );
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
	 * Fetches the pending token (if any), caches it so output_meta_tag() can
	 * render it starting on the very next page load, and reports back to
	 * AROSIS that the tag is now live so the backend can kick off Google-side
	 * confirmation. Called as part of AROSVI_Api_Client::sync().
	 */
	public function sync( $api_key ) {
		$response = wp_remote_get(
			AROSIS_API_BASE_URL . '/site-verification',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Accept'        => 'application/json',
				),
				'timeout' => 15,
			)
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
			return;
		}

		$meta_name = isset( $body['metaName'] ) ? $body['metaName'] : 'google-site-verification';
		if ( ! self::is_valid( $meta_name, $body['token'] ) ) {
			delete_option( self::OPTION_TOKEN_CACHE );
			$this->report_status( $api_key, 'error', __( 'arosis sent a site-verification tag this plugin does not accept.', 'arosis-visibility' ) );
			return;
		}

		update_option(
			self::OPTION_TOKEN_CACHE,
			array(
				'token'    => $body['token'],
				'metaName' => $meta_name,
			),
			false
		);

		$this->report_status( $api_key, 'verified', '' );
	}

	private function report_status( $api_key, $status, $message ) {
		wp_remote_post(
			AROSIS_API_BASE_URL . '/site-verification/sync-status',
			array(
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
			)
		);
	}
}
