<?php
/**
 * Talks to the AROSIS API: fetches Knowledge Base data and reports sync
 * status back. This is the only class that makes outbound HTTP requests.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Api_Client {

	const OPTION_API_KEY      = 'arosis_api_key';
	const OPTION_KB_CACHE     = 'arosis_kb_cache';
	const OPTION_CONTENT_CACHE = 'arosis_content_cache';
	const OPTION_LAST_SYNC    = 'arosis_last_sync';
	const OPTION_LAST_CONTENT_SYNC = 'arosis_last_content_sync';
	const OPTION_INACTIVE          = 'arosis_account_inactive';
	const OPTION_KB_UNPUBLISHED    = 'arosis_kb_unpublished';

	/** 1.1.10: responses larger than this are cut off (and then fail to parse), never stored. */
	const MAX_RESPONSE_BYTES = 1048576;
	/** 1.1.10: at most this many approved drafts become WordPress draft pages per sync. */
	const MAX_DRAFTS_PER_SYNC = 20;
	/** 1.1.10: the only top-level Knowledge Base keys kept in the cache; anything else is dropped. */
	const KB_KEYS = array( 'status', 'name', 'nap', 'hours', 'services', 'faq', 'comparisonPoints', 'certifications', 'serviceAreas' );

	/**
	 * Request arguments for every call to arosis (1.1.10): redirects are never
	 * followed (so the API key is never sent to another URL) and responses are
	 * capped at MAX_RESPONSE_BYTES.
	 *
	 * @param array $args wp_remote_* arguments.
	 * @return array
	 */
	public static function http_args( array $args ) {
		$args['redirection']         = 0;
		$args['limit_response_size'] = self::MAX_RESPONSE_BYTES;
		return $args;
	}

	/**
	 * Only the listed top-level keys of a decoded response (1.1.10).
	 *
	 * @param array $body Decoded JSON object.
	 * @param array $keys Keys to keep.
	 * @return array
	 */
	public static function only_keys( array $body, array $keys ) {
		return array_intersect_key( $body, array_flip( $keys ) );
	}

	/**
	 * The error to show for a non-200 answer. A redirect is never followed (1.1.10).
	 *
	 * @param int   $code HTTP status.
	 * @param mixed $body Decoded body.
	 * @return string
	 */
	public static function status_message( $code, $body ) {
		if ( $code >= 300 && $code < 400 ) {
			return __( 'arosis API answered with a redirect, which this plugin does not follow.', 'arosis-visibility' );
		}
		if ( is_array( $body ) && ! empty( $body['error'] ) && is_string( $body['error'] ) ) {
			return $body['error'];
		}
		/* translators: %d: HTTP status code */
		return sprintf( __( 'arosis API returned status %d.', 'arosis-visibility' ), $code );
	}

	public function __construct() {
		add_action( 'wp_ajax_arosvi_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_arosvi_sync_now', array( $this, 'ajax_sync_now' ) );
	}

	public static function get_api_key() {
		return trim( (string) get_option( self::OPTION_API_KEY, '' ) );
	}

	public static function get_cached_kb() {
		$cache = get_option( self::OPTION_KB_CACHE, null );
		return is_array( $cache ) ? $cache : null;
	}

	public static function get_last_sync() {
		$last = get_option( self::OPTION_LAST_SYNC, null );
		return is_array( $last ) ? $last : null;
	}

	public static function get_last_content_sync() {
		$last = get_option( self::OPTION_LAST_CONTENT_SYNC, null );
		return is_array( $last ) ? $last : null;
	}

	/**
	 * Set when arosis reports the account has no active plan. While set, the
	 * plugin publishes nothing (the caches are cleared) and shows a notice.
	 *
	 * @return array|null array( 'message' => string, 'reactivate_url' => string, 'time' => int ) or null.
	 */
	public static function get_inactive() {
		$inactive = get_option( self::OPTION_INACTIVE, null );
		return is_array( $inactive ) ? $inactive : null;
	}

	/**
	 * True for arosis's "no active plan" response: HTTP 403 with
	 * {"status":"inactive"}. Any other failure keeps the cache.
	 */
	/** Plan is fine, but arosis has no published Knowledge Base for this site yet (KB endpoint 404). */
	public static function is_kb_unpublished() {
		return (bool) get_option( self::OPTION_KB_UNPUBLISHED, false );
	}

	/**
	 * Records what the last answer from arosis said about the account, so the
	 * settings header matches it: 'inactive' (403, no plan), 'kb_unpublished'
	 * (404, plan OK) or 'ok' (200). Each answer clears the other state, so a
	 * flag set before a plan change can't outlive it.
	 */
	public static function set_account_state( $state ) {
		if ( 'inactive' !== $state ) {
			delete_option( self::OPTION_INACTIVE );
		}
		if ( 'kb_unpublished' === $state ) {
			update_option( self::OPTION_KB_UNPUBLISHED, time(), false );
		} else {
			delete_option( self::OPTION_KB_UNPUBLISHED );
		}
	}

	/**
	 * True for arosis's fleet pause: HTTP 503 with {"status":"paused"}. The
	 * plugin keeps serving its cached output and writes nothing (1.1.8).
	 */
	public static function is_paused_response( $code, $body ) {
		return 503 === (int) $code && is_array( $body ) && isset( $body['status'] ) && 'paused' === $body['status'];
	}

	/**
	 * Only an https://arosis.ai link may appear in the no-plan notice.
	 *
	 * @param mixed $url URL from the API.
	 * @return string
	 */
	public static function safe_reactivate_url( $url ) {
		$fallback = 'https://arosis.ai/dashboard/billing';
		if ( ! is_string( $url ) || '' === $url ) {
			return $fallback;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || 'https' !== $parts['scheme'] || 'arosis.ai' !== strtolower( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['port'] ) ) {
			return $fallback;
		}
		return esc_url_raw( $url );
	}

	/**
	 * Every string in a Knowledge Base payload as plain text
	 * (sanitize_text_field). Arrays are walked; numbers, booleans and null kept.
	 *
	 * @param mixed $value Decoded JSON.
	 * @return mixed
	 */
	public static function clean_kb( $value ) {
		if ( is_string( $value ) ) {
			return sanitize_text_field( $value );
		}
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'clean_kb' ), $value );
		}
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
			return $value;
		}
		return null;
	}

	public static function is_inactive_response( $code, $body ) {
		return 403 === (int) $code && is_array( $body ) && isset( $body['status'] ) && 'inactive' === $body['status'];
	}

	/**
	 * The account has no active plan: stop publishing. Removes the cached
	 * Knowledge Base, content drafts and site-verification tag, so the schema,
	 * llms.txt business block, FAQ shortcode and verification meta tag all
	 * disappear on the next page load, instead of serving a stale copy.
	 * Pages already published from drafts are the site owner's and stay.
	 */
	public static function mark_inactive( $body ) {
		self::set_account_state( 'inactive' );
		delete_option( self::OPTION_KB_CACHE );
		delete_option( self::OPTION_CONTENT_CACHE );
		if ( class_exists( 'AROSVI_Site_Verification' ) ) {
			delete_option( AROSVI_Site_Verification::OPTION_TOKEN_CACHE );
		}
		$url = self::safe_reactivate_url( is_array( $body ) && isset( $body['reactivateUrl'] ) ? $body['reactivateUrl'] : '' );
		update_option(
			self::OPTION_INACTIVE,
			array(
				'message'        => __( 'Your arosis account has no active plan, so this plugin has stopped publishing your business details.', 'arosis-visibility' ),
				'reactivate_url' => $url,
				'time'           => time(),
			),
			false
		);
	}

	public static function get_cached_content_drafts() {
		$cache = get_option( self::OPTION_CONTENT_CACHE, null );
		return is_array( $cache ) ? $cache : array();
	}

	/**
	 * Fetches the Knowledge Base from AROSIS, caches it on success, and
	 * reports the outcome back via the sync-status endpoint either way.
	 * Never clears the existing cache on an ordinary failure — a stale cache
	 * is better than no schema at all. The one exception is arosis saying the
	 * account has no active plan (see mark_inactive()): then the plugin stops
	 * publishing entirely.
	 */
	public function sync() {
		// No request to arosis before an admin has consented (see AROSVI_Consent).
		if ( ! AROSVI_Consent::has_consent() ) {
			return;
		}

		$api_key = self::get_api_key();

		if ( '' === $api_key ) {
			$this->record_result( 'error', __( 'No API key configured.', 'arosis-visibility' ) );
			return;
		}

		$response = wp_remote_get(
			AROSIS_API_BASE_URL . '/knowledge-base',
			AROSVI_Api_Client::http_args( array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Accept'        => 'application/json',
				),
				'timeout' => 15,
			) )
		);

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			$this->record_result( 'error', $message );
			$this->report_sync_status( 'error', $message );
			return;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		// Fleet pause: keep every cached output, write nothing, report nothing.
		if ( self::is_paused_response( $code, $body ) ) {
			$this->record_result( 'paused', __( 'arosis has paused updates. Your site keeps its current output.', 'arosis-visibility' ) );
			return;
		}

		if ( self::is_inactive_response( $code, $body ) ) {
			self::mark_inactive( $body );
			$inactive = self::get_inactive();
			$this->record_result( 'inactive', $inactive['message'] );
			return;
		}

		if ( 404 === $code ) {
			// Plan is active; there's just nothing published yet.
			self::set_account_state( 'kb_unpublished' );
		}

		if ( 200 !== $code ) {
			$message = self::status_message( $code, $body );
			$this->record_result( 'error', $message );
			$this->report_sync_status( 'error', $message );
			return;
		}

		if ( ! is_array( $body ) ) {
			$message = __( 'arosis API returned an unreadable response.', 'arosis-visibility' );
			$this->record_result( 'error', $message );
			$this->report_sync_status( 'error', $message );
			return;
		}

		self::set_account_state( 'ok' );
		update_option( self::OPTION_KB_CACHE, self::clean_kb( self::only_keys( $body, self::KB_KEYS ) ), false );
		$this->record_result( 'verified', '' );
		$this->report_sync_status( 'verified', '' );

		$this->sync_content_drafts( $api_key );

		// Failures here don't affect the Knowledge Base sync result above,
		// same reasoning as sync_content_drafts() — a missing/failed site
		// verification check on a given day shouldn't be treated as a full
		// sync failure, since the class itself already reports its own
		// success/error back to AROSIS.
		if ( class_exists( 'AROSVI_Site_Verification' ) ) {
			( new AROSVI_Site_Verification() )->sync( $api_key );
		}
	}

	/**
	 * Fetches approved content drafts and hands them to AROSVI_Content_Drafts to
	 * be created/updated as WordPress pages, then reports the outcome back.
	 * Failures here don't affect the Knowledge Base sync result above — a
	 * missing draft feed shouldn't be treated as a full sync failure. But
	 * every outcome (including "nothing to do") is recorded to its own
	 * OPTION_LAST_CONTENT_SYNC option and logged, so a silent failure here
	 * can't hide behind the KB sync's already-recorded "verified" status.
	 */
	private function sync_content_drafts( $api_key ) {
		$response = wp_remote_get(
			AROSIS_API_BASE_URL . '/content-drafts',
			AROSVI_Api_Client::http_args( array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Accept'        => 'application/json',
				),
				'timeout' => 15,
			) )
		);

		if ( is_wp_error( $response ) ) {
			$this->record_content_result( 'error', $response->get_error_message() );
			return;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			$message = $code >= 300 && $code < 400
				? self::status_message( $code, null )
				:
				/* translators: %d: HTTP status code */
				sprintf( __( 'arosis content-drafts API returned status %d.', 'arosis-visibility' ), $code );
			$this->record_content_result( 'error', $message );
			return;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['drafts'] ) || ! is_array( $body['drafts'] ) ) {
			$this->record_content_result( 'error', __( 'arosis content-drafts API returned an unreadable response.', 'arosis-visibility' ) );
			return;
		}

		// 1.1.10: at most MAX_DRAFTS_PER_SYNC drafts per sync; the rest come on later syncs.
		$drafts = array_slice( array_values( $body['drafts'] ), 0, self::MAX_DRAFTS_PER_SYNC );
		update_option( self::OPTION_CONTENT_CACHE, $drafts, false );

		if ( empty( $drafts ) ) {
			$this->record_content_result( 'verified', __( 'No approved drafts to publish.', 'arosis-visibility' ) );
			$this->report_managed_pages( $api_key );
			return;
		}

		if ( ! class_exists( 'AROSVI_Content_Drafts' ) ) {
			$this->record_content_result( 'error', 'AROSVI_Content_Drafts class not loaded.' );
			return;
		}

		$published = ( new AROSVI_Content_Drafts() )->publish_approved_drafts( $drafts );
		$failed_count = count( $drafts ) - count( $published );

		if ( $failed_count > 0 ) {
			$this->record_content_result(
				'error',
				sprintf(
					/* translators: 1: number of drafts that failed to publish, 2: total number of approved drafts */
					__( '%1$d of %2$d draft(s) failed to publish as WordPress pages.', 'arosis-visibility' ),
					$failed_count,
					count( $drafts )
				)
			);
		} else {
			$this->record_content_result(
				'verified',
				sprintf(
					/* translators: %d: number of drafts saved as WordPress draft pages */
					__( 'Saved %d draft(s) as WordPress draft pages. Review and publish them under Pages.', 'arosis-visibility' ),
					count( $published )
				)
			);
		}

		// Report every managed page (the ones just written included) with its
		// current WordPress status. arosis marks a page published only when it
		// is live.
		$this->report_managed_pages( $api_key );
	}

	private function record_content_result( $status, $message ) {
		if ( 'error' === $status ) {
			error_log( sprintf( '[AROSIS] content-drafts sync error: %s', $message ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		update_option(
			self::OPTION_LAST_CONTENT_SYNC,
			array(
				'status'  => $status,
				'message' => $message,
				'time'    => time(),
			),
			false
		);
	}

	private function report_managed_pages( $api_key ) {
		if ( ! class_exists( 'AROSVI_Content_Drafts' ) ) {
			return;
		}
		$entries = AROSVI_Content_Drafts::managed_entries();
		if ( ! empty( $entries ) ) {
			self::report_content_drafts_status( $api_key, $entries );
		}
	}

	public static function report_content_drafts_status( $api_key, $published ) {
		wp_remote_post(
			AROSIS_API_BASE_URL . '/content-drafts/sync-status',
			AROSVI_Api_Client::http_args( array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'timeout' => 10,
				'body'    => wp_json_encode( array( 'published' => $published ) ),
			) )
		);
	}

	/**
	 * Verifies the API key works without touching the cache — used by the
	 * "Test Connection" button so a bad key doesn't clobber good cached data.
	 */
	public function test_connection( $api_key ) {
		$response = wp_remote_get(
			AROSIS_API_BASE_URL . '/knowledge-base',
			AROSVI_Api_Client::http_args( array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Accept'        => 'application/json',
				),
				'timeout' => 15,
			) )
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'message' => $response->get_error_message(),
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 401 === $code ) {
			return array(
				'ok'      => false,
				'message' => __( 'Invalid API key.', 'arosis-visibility' ),
			);
		}

		if ( self::is_inactive_response( $code, $body ) ) {
			self::mark_inactive( $body );
			return array(
				'ok'      => false,
				'message' => __( 'Connected, but your arosis account has no active plan, so nothing will be published. Start or reactivate a plan in your arosis dashboard.', 'arosis-visibility' ),
			);
		}

		if ( 404 === $code ) {
			self::set_account_state( 'kb_unpublished' );
			return array(
				'ok'      => true,
				'message' => __( 'API key is valid, but no published Knowledge Base record exists yet. Publish one in the arosis dashboard first.', 'arosis-visibility' ),
			);
		}

		if ( 200 !== $code ) {
			$message = self::status_message( $code, $body );
			return array( 'ok' => false, 'message' => $message );
		}

		self::set_account_state( 'ok' );
		return array(
			'ok'      => true,
			'message' => __( 'Connection successful.', 'arosis-visibility' ),
		);
	}

	private function report_sync_status( $status, $message ) {
		$api_key = self::get_api_key();
		if ( '' === $api_key ) {
			return;
		}

		wp_remote_post(
			AROSIS_API_BASE_URL . '/sync-status',
			AROSVI_Api_Client::http_args( array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'timeout' => 10,
				'body'    => wp_json_encode(
					array(
						'status'         => $status,
						'message'        => $message ? $message : null,
						// 1.1.9: how the schema reaches the page (standalone / merged:<plugin> / paused:<plugin> / disabled).
						'schema_mode'    => AROSVI_Schema_Injector::get_status()['mode'],
						'plugin_version' => AROSIS_VISIBILITY_VERSION,
					)
				),
			) )
		);
	}

	private function record_result( $status, $message ) {
		update_option(
			self::OPTION_LAST_SYNC,
			array(
				'status'  => $status,
				'message' => $message,
				'time'    => time(),
			),
			false
		);
	}

	public function ajax_test_connection() {
		check_ajax_referer( 'arosvi_admin_action', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'arosis-visibility' ) ), 403 );
		}

		$api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		if ( '' === $api_key ) {
			wp_send_json_error( array( 'message' => __( 'Enter an API key first.', 'arosis-visibility' ) ) );
		}

		$result = $this->test_connection( $api_key );

		if ( $result['ok'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}

		wp_send_json_error( array( 'message' => $result['message'] ) );
	}

	public function ajax_sync_now() {
		check_ajax_referer( 'arosvi_admin_action', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'arosis-visibility' ) ), 403 );
		}

		if ( ! AROSVI_Consent::has_consent() ) {
			wp_send_json_error( array( 'message' => __( 'Connect this site to arosis first.', 'arosis-visibility' ) ) );
		}

		$this->sync();
		$last         = self::get_last_sync();
		$last_content = self::get_last_content_sync();

		if ( ! $last || 'verified' !== $last['status'] ) {
			wp_send_json_error(
				array(
					'message' => $last && ! empty( $last['message'] )
						? $last['message']
						: __( 'Sync failed.', 'arosis-visibility' ),
				)
			);
		}

		// Knowledge Base sync succeeded. If the content-drafts sync ran and
		// failed, that must also surface here — a KB-only "success" hid the
		// original bug this fixes.
		if ( $last_content && 'error' === $last_content['status'] ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: content-drafts sync error message */
						__( 'Knowledge Base synced, but content drafts failed to publish: %s', 'arosis-visibility' ),
						$last_content['message']
					),
				)
			);
		}

		$message = __( 'Sync complete.', 'arosis-visibility' );
		if ( $last_content && ! empty( $last_content['message'] ) ) {
			$message .= ' ' . $last_content['message'];
		}

		wp_send_json_success( array( 'message' => $message ) );
	}
}
