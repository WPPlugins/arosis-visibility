<?php
/**
 * Serves the IndexNow key verification file at /{key}.txt, dynamically via
 * a rewrite rule — no physical file is ever written, same reliability
 * concern as robots.txt/llms.txt. Uses a single AROSIS-wide key (not
 * per-client), since IndexNow only needs *a* key hosted at the domain that
 * matches what AROSIS submits with — it doesn't need to be unique per site.
 * The key itself must match INDEXNOW_KEY in the AROSIS backend's env.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_IndexNow_Key {

	const QUERY_VAR = 'arosis_indexnow_key';

	// Must match the AROSIS backend's INDEXNOW_KEY env var exactly.
	const KEY = '38d88c201ed8e1fea5f44cf5377c77248674fa34cdc749d908a2d65fb9077209';

	public function __construct() {
		add_action( 'init', array( self::class, 'register_rewrite_rule' ) );
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'template_redirect', array( $this, 'maybe_render' ) );
	}

	public static function register_rewrite_rule() {
		add_rewrite_rule( '^' . preg_quote( self::KEY, '/' ) . '\.txt$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
	}

	public function register_query_var( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public function maybe_render() {
		if ( '1' !== get_query_var( self::QUERY_VAR ) ) {
			return;
		}

		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( self::KEY );
		exit;
	}
}
