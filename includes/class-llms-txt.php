<?php
/**
 * Serves /llms.txt dynamically via a rewrite rule, generated from the
 * cached Knowledge Base data. No physical file is ever written — same
 * reliability concern as robots.txt.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Llms_Txt {

	const QUERY_VAR = 'arosis_llms_txt';

	public function __construct() {
		add_action( 'init', array( self::class, 'register_rewrite_rule' ) );
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'template_redirect', array( $this, 'maybe_render' ) );
	}

	public static function register_rewrite_rule() {
		add_rewrite_rule( '^llms\.txt$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
	}

	public function register_query_var( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public function maybe_render() {
		if ( '1' !== get_query_var( self::QUERY_VAR ) ) {
			return;
		}

		$kb = AROSVI_Api_Client::clean_kb( AROSVI_Api_Client::get_cached_kb() );

		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $this->build_content( $kb ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	private function build_content( $kb ) {
		$site_name = get_bloginfo( 'name' );
		$home      = home_url( '/' );

		if ( ! $kb || empty( $kb['name'] ) ) {
			return "# {$site_name}\n\n{$home}\n";
		}

		$lines   = array();
		$lines[] = '# ' . $kb['name'];
		$lines[] = '';
		$lines[] = $home;
		$lines[] = '';

		if ( ! empty( $kb['comparisonPoints'] ) ) {
			$lines[] = '## About';
			$lines[] = $kb['comparisonPoints'];
			$lines[] = '';
		}

		if ( ! empty( $kb['services'] ) && is_array( $kb['services'] ) ) {
			$lines[] = '## Services';
			foreach ( $kb['services'] as $service ) {
				if ( empty( $service['name'] ) ) {
					continue;
				}
				$line = '- ' . $service['name'];
				if ( ! empty( $service['description'] ) ) {
					$line .= ': ' . $service['description'];
				}
				$lines[] = $line;
			}
			$lines[] = '';
		}

		if ( ! empty( $kb['nap'] ) && is_array( $kb['nap'] ) ) {
			$nap     = $kb['nap'];
			$lines[] = '## Contact';
			if ( ! empty( $nap['phone'] ) ) {
				$lines[] = 'Phone: ' . $nap['phone'];
			}
			if ( ! empty( $nap['email'] ) ) {
				$lines[] = 'Email: ' . $nap['email'];
			}
			if ( ! empty( $nap['address'] ) ) {
				$lines[] = 'Address: ' . $nap['address'];
			}
			$lines[] = '';
		}

		return implode( "\n", $lines );
	}
}
