<?php
/**
 * Appends AI-crawler allow rules to WordPress's virtual robots.txt output.
 * Uses the built-in `robots_txt` filter rather than writing a physical file
 * — physical file writes are unreliable across hosting environments, and
 * most hosts serve WP's virtual robots.txt by default anyway.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Robots_Txt {

	const AI_CRAWLERS = array(
		'GPTBot',
		'OAI-SearchBot',
		'ChatGPT-User',
		'ClaudeBot',
		'Claude-SearchBot',
		'PerplexityBot',
		'Perplexity-User',
		'Google-Extended',
		'Applebot-Extended',
	);

	public function __construct() {
		add_filter( 'robots_txt', array( $this, 'append_ai_crawlers' ), 10, 2 );
	}

	public function append_ai_crawlers( $output, $public ) {
		if ( ! $public ) {
			return $output;
		}

		$lines = array( '', '# Added by AROSIS Visibility — allow AI answer-engine crawlers' );
		foreach ( self::AI_CRAWLERS as $agent ) {
			$lines[] = 'User-agent: ' . $agent;
			$lines[] = 'Allow: /';
			$lines[] = '';
		}

		return rtrim( $output ) . "\n" . implode( "\n", $lines );
	}
}
