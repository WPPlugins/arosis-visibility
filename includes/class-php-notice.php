<?php
/**
 * PHP2Shell (CVE-2026-109618 / 109619) notice, 1.1.8. Shown to administrators
 * when PHP_VERSION is older than the fixed release for its branch, or is 8.1
 * or older (no official fix). Hosts and Linux distributions often backport
 * fixes without changing the version number, so the wording is "may be
 * affected", never "is vulnerable". Dismissible per user; it comes back only
 * if the PHP version changes and is still below the fix.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Php_Notice {

	const USERMETA = 'arosvi_php_notice_dismissed';
	const ACTION   = 'arosvi_dismiss_php_notice';

	// First fixed release per branch.
	const FIXED = array(
		'8.2' => '8.2.35',
		'8.3' => '8.3.36',
		'8.4' => '8.4.27',
		'8.5' => '8.5.12',
	);

	public function __construct() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'dismiss' ) );
	}

	/**
	 * Whether a PHP version may be affected. Pure, for tests.
	 *
	 * @param string $version e.g. PHP_VERSION.
	 * @return bool
	 */
	public static function may_be_affected( $version ) {
		if ( ! preg_match( '/^(\d+)\.(\d+)\.(\d+)/', (string) $version, $m ) ) {
			return false;
		}
		$branch = $m[1] . '.' . $m[2];
		$plain  = $m[1] . '.' . $m[2] . '.' . $m[3];
		if ( version_compare( $branch, '8.1', '<=' ) ) {
			return true;
		}
		if ( isset( self::FIXED[ $branch ] ) ) {
			return version_compare( $plain, self::FIXED[ $branch ], '<' );
		}
		return false;
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) || ! self::may_be_affected( PHP_VERSION ) ) {
			return;
		}
		if ( PHP_VERSION === get_user_meta( get_current_user_id(), self::USERMETA, true ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'arosis Visibility:', 'arosis-visibility' ),
			esc_html(
				sprintf(
					/* translators: %s: PHP version */
					__( 'This site runs PHP %s, which may be affected by a critical PHP security issue (PHP2Shell). Ask your host to update PHP. If your host already applied the fix, you can dismiss this.', 'arosis-visibility' ),
					PHP_VERSION
				)
			),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'arosis-visibility' )
		);
	}

	public function dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'arosis-visibility' ), 403 );
		}
		check_admin_referer( self::ACTION );
		update_user_meta( get_current_user_id(), self::USERMETA, PHP_VERSION );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
