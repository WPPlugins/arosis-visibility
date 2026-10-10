<?php
/**
 * Visible shortcodes that render Knowledge Base data as plain, semantic
 * HTML for human visitors — this is what makes the corresponding JSON-LD
 * (particularly FAQPage) non-cloaking: the same content is visible on the
 * page, not just present in a script tag.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Content_Blocks {

	public function __construct() {
		add_shortcode( 'arosis_faq', array( $this, 'render_faq' ) );
		add_shortcode( 'arosis_quick_facts', array( $this, 'render_quick_facts' ) );
	}

	public function render_faq() {
		$kb = AROSVI_Api_Client::get_cached_kb();
		if ( ! $kb || empty( $kb['faq'] ) || ! is_array( $kb['faq'] ) ) {
			return '';
		}

		$items = '';
		foreach ( $kb['faq'] as $item ) {
			if ( empty( $item['question'] ) || empty( $item['answer'] ) ) {
				continue;
			}
			$items .= sprintf(
				'<div class="arosvi-faq-item"><dt>%s</dt><dd>%s</dd></div>',
				esc_html( $item['question'] ),
				wp_kses_post( $item['answer'] )
			);
		}

		if ( '' === $items ) {
			return '';
		}

		return '<dl class="arosvi-faq">' . $items . '</dl>';
	}

	public function render_quick_facts() {
		$kb = AROSVI_Api_Client::get_cached_kb();
		if ( ! $kb ) {
			return '';
		}

		$nap  = isset( $kb['nap'] ) && is_array( $kb['nap'] ) ? $kb['nap'] : array();
		$rows = array();

		if ( ! empty( $kb['name'] ) ) {
			$rows['Name'] = $kb['name'];
		}
		if ( ! empty( $nap['phone'] ) ) {
			$rows['Phone'] = $nap['phone'];
		}
		if ( ! empty( $nap['address'] ) ) {
			$rows['Address'] = $nap['address'];
		}
		if ( ! empty( $nap['email'] ) ) {
			$rows['Email'] = $nap['email'];
		}
		if ( ! empty( $kb['hours'] ) ) {
			$rows['Hours'] = $kb['hours'];
		}
		if ( ! empty( $kb['certifications'] ) && is_array( $kb['certifications'] ) ) {
			$rows['Certifications'] = implode( ', ', $kb['certifications'] );
		}
		if ( ! empty( $kb['serviceAreas'] ) && is_array( $kb['serviceAreas'] ) ) {
			$rows['Service Areas'] = implode( ', ', $kb['serviceAreas'] );
		}

		if ( empty( $rows ) ) {
			return '';
		}

		$items = '';
		foreach ( $rows as $label => $value ) {
			$items .= sprintf(
				'<div class="arosvi-quick-fact"><dt>%s</dt><dd>%s</dd></div>',
				esc_html( $label ),
				esc_html( $value )
			);
		}

		return '<dl class="arosvi-quick-facts">' . $items . '</dl>';
	}
}
