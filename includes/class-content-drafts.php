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
				$permalink = get_permalink( $post_id );
				$published[] = array(
					'draftId'         => $draft['id'],
					'wordpressPostId' => (string) $post_id,
					// get_permalink() returns false for an invalid post; send
					// the key only when we actually have a URL rather than
					// posting `false` and having the server treat it as one.
					'url'             => is_string( $permalink ) ? $permalink : '',
				);
			} else {
				error_log( sprintf( '[AROSIS] content draft %s failed to publish (wp_insert_post/wp_update_post error).', $draft['id'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		return $published;
	}

	private function upsert_page( $draft ) {
		$existing_id = $this->find_existing_post_id( $draft['id'] );

		// Content is AI-generated and must be reviewed by the site owner before
		// publishing. Auto-publishing risks incorrect information appearing on a
		// live business website, so drafts always land as WordPress drafts and
		// never go public without the owner explicitly clicking Publish.
		$postarr = array(
			'post_title'   => wp_strip_all_tags( $draft['title'] ),
			'post_content' => $draft['body'],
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
