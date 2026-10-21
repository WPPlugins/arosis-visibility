<?php
/**
 * Creates/updates WordPress pages from AROSIS-approved answer-first content
 * drafts. Idempotent: the AROSIS draft id is stored in postmeta so re-sync
 * updates the existing page instead of duplicating it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Content_Drafts {

	const POSTMETA_DRAFT_ID = '_arosis_content_draft_id';

	// GMT timestamp (post_modified_gmt) of the post as AROSIS last wrote it.
	// On re-sync we compare the post's current post_modified_gmt against this:
	// if they differ, the site owner edited the page locally after our last
	// sync, so we must not overwrite their edits.
	const POSTMETA_SYNCED_MODIFIED = '_arosis_synced_modified_gmt';

	/**
	 * Creates or updates a WordPress page per draft. Returns the list of
	 * { draftId, wordpressPostId, url } triples to report back to AROSIS.
	 *
	 * `url` is the live permalink and is REQUIRED for indexing to happen:
	 * the sync-status endpoint only emits the Brave, Bing/IndexNow and Search
	 * Console events when an item carries one. It was omitted here, so every
	 * page this plugin published was silently never submitted anywhere.
	 *
	 * @param array $drafts Each: { id, title, metaDescription, body }.
	 * @return array
	 */
	public function publish_approved_drafts( $drafts ) {
		$published = array();

		foreach ( $drafts as $draft ) {
			if ( empty( $draft['id'] ) || empty( $draft['title'] ) || empty( $draft['body'] ) ) {
				error_log( sprintf( '[AROSIS] content draft %s skipped: missing id, title, or body.', is_array( $draft ) && ! empty( $draft['id'] ) ? $draft['id'] : 'unknown' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				continue;
			}

			$post_id = $this->upsert_page( $draft );
			if ( $post_id ) {
				$published[] = self::report_entry( $post_id, $draft['id'] );
			} else {
				error_log( sprintf( '[AROSIS] content draft %s failed to publish (wp_insert_post/wp_update_post error).', $draft['id'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		return $published;
	}

	/**
	 * What arosis is told about one managed page. `postStatus` lets arosis
	 * tell a WordPress draft ("Draft on your site") from a live page; arosis
	 * also fetches the URL itself before calling a page published and before
	 * asking any search engine to index it.
	 *
	 * @param int    $post_id  WordPress page id.
	 * @param string $draft_id arosis draft id.
	 * @return array
	 */
	public static function report_entry( $post_id, $draft_id ) {
		$permalink = get_permalink( $post_id );
		return array(
			'draftId'         => (string) $draft_id,
			'wordpressPostId' => (string) $post_id,
			// get_permalink() returns false for an invalid post; send an
			// empty string rather than `false`.
			'url'             => is_string( $permalink ) ? $permalink : '',
			'postStatus'      => (string) get_post_status( $post_id ),
		);
	}

	/**
	 * Every page this plugin created, with its current status, so the daily
	 * sync corrects anything a missed status hook left behind.
	 *
	 * @return array
	 */
	public static function managed_entries() {
		$query = new WP_Query(
			array(
				'post_type'      => 'page',
				'post_status'    => 'any',
				'meta_key'       => self::POSTMETA_DRAFT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$entries = array();
		foreach ( $query->posts as $post_id ) {
			$draft_id = get_post_meta( $post_id, self::POSTMETA_DRAFT_ID, true );
			if ( '' !== $draft_id ) {
				$entries[] = self::report_entry( (int) $post_id, $draft_id );
			}
		}
		return $entries;
	}

	public static function register_hooks() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition_post_status' ), 10, 3 );
	}

	/**
	 * When the owner publishes (or unpublishes) an arosis page in WordPress,
	 * tell arosis right away instead of waiting for the daily sync.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       The post.
	 */
	public static function on_transition_post_status( $new_status, $old_status, $post ) {
		if ( $new_status === $old_status || ( 'publish' !== $new_status && 'publish' !== $old_status ) ) {
			return;
		}
		if ( ! $post || 'page' !== $post->post_type ) {
			return;
		}
		$draft_id = get_post_meta( $post->ID, self::POSTMETA_DRAFT_ID, true );
		if ( '' === $draft_id || ! AROSVI_Consent::has_consent() ) {
			return;
		}
		$api_key = AROSVI_Api_Client::get_api_key();
		if ( '' === $api_key ) {
			return;
		}
		AROSVI_Api_Client::report_content_drafts_status( $api_key, array( self::report_entry( $post->ID, $draft_id ) ) );
	}

	/**
	 * The page HTML for a draft. arosis converts the markdown body to HTML
	 * server-side and sends it as `content_html`; WordPress does not render
	 * markdown, so writing `body` raw showed literal "##" and "**" on the page.
	 * Always passed through wp_kses_post(). An older arosis server that sends
	 * only `body` still works: it is sanitized and used as-is.
	 *
	 * @param array $draft Draft from the arosis API.
	 * @return string
	 */
	public static function content_for( $draft ) {
		if ( isset( $draft['content_html'] ) && is_string( $draft['content_html'] ) && '' !== trim( $draft['content_html'] ) ) {
			return wp_kses_post( $draft['content_html'] );
		}
		return wp_kses_post( isset( $draft['body'] ) && is_string( $draft['body'] ) ? $draft['body'] : '' );
	}

	private function upsert_page( $draft ) {
		$existing_id = $this->find_existing_post_id( $draft['id'] );

		// Content is AI-generated and must be reviewed by the site owner before
		// publishing. Auto-publishing risks incorrect information appearing on a
		// live business website, so drafts always land as WordPress drafts and
		// never go public without the owner explicitly clicking Publish.
		$postarr = array(
			'post_title'   => wp_strip_all_tags( $draft['title'] ),
			'post_content' => self::content_for( $draft ),
			'post_status'  => 'draft',
			'post_type'    => 'page',
		);

		if ( $existing_id ) {
			// Guard against clobbering local edits: if the owner edited this page
			// after our last sync, its post_modified_gmt won't match the value we
			// recorded when we last wrote it. In that case, skip the overwrite and
			// leave their version untouched.
			if ( $this->was_locally_edited( $existing_id ) ) {
				error_log( sprintf( '[AROSIS] Skipped: post %d was locally edited (draft %s).', $existing_id, $draft['id'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				return $existing_id;
			}

			$postarr['ID'] = $existing_id;
			$post_id       = wp_update_post( $postarr, true );
		} else {
			$post_id = wp_insert_post( $postarr, true );
		}

		if ( is_wp_error( $post_id ) ) {
			error_log( sprintf( '[AROSIS] wp_insert_post/wp_update_post error for draft %s: %s', $draft['id'], $post_id->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return null;
		}
		if ( ! $post_id ) {
			error_log( sprintf( '[AROSIS] wp_insert_post/wp_update_post returned no post ID for draft %s.', $draft['id'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return null;
		}

		update_post_meta( $post_id, self::POSTMETA_DRAFT_ID, $draft['id'] );

		if ( ! empty( $draft['metaDescription'] ) ) {
			update_post_meta( $post_id, '_arosis_meta_description', $draft['metaDescription'] );
		}

		// 1.1.6: per-page FAQPage + Service JSON-LD built by arosis (absent from
		// older servers and v1 drafts). Validated before it is stored.
		if ( class_exists( 'AROSVI_Page_Schema' ) ) {
			AROSVI_Page_Schema::store( $post_id, isset( $draft['json_ld'] ) ? $draft['json_ld'] : null );
		}

		// Record the post's modified time as we leave it, so a later local edit
		// is detectable on the next sync (see was_locally_edited()).
		$this->record_synced_modified( $post_id );

		return $post_id;
	}

	/**
	 * True if the post's current post_modified_gmt differs from the value AROSIS
	 * recorded on its last write — i.e. the site owner (or another process)
	 * changed the page after we last synced it. If we never recorded a value
	 * (legacy post), treat it as locally-owned and don't overwrite.
	 */
	private function was_locally_edited( $post_id ) {
		$recorded = get_post_meta( $post_id, self::POSTMETA_SYNCED_MODIFIED, true );
		if ( '' === $recorded ) {
			return true;
		}
		$current = get_post_field( 'post_modified_gmt', $post_id );
		return (string) $current !== (string) $recorded;
	}

	private function record_synced_modified( $post_id ) {
		$modified = get_post_field( 'post_modified_gmt', $post_id );
		update_post_meta( $post_id, self::POSTMETA_SYNCED_MODIFIED, $modified );
	}

	private function find_existing_post_id( $draft_id ) {
		$query = new WP_Query(
			array(
				'post_type'      => 'page',
				'post_status'    => 'any',
				// Single lookup by our own draft-id meta, once per synced draft
				// during a daily sync — not on page loads.
				'meta_key'       => self::POSTMETA_DRAFT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $draft_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		return ! empty( $query->posts ) ? (int) $query->posts[0] : null;
	}
}
