<?php
/**
 * Outputs JSON-LD (Organization, LocalBusiness, Service, FAQPage) into
 * wp_head from the cached Knowledge Base data. Reads only from the cache —
 * never makes a live API call on page load, to avoid slowing down every
 * page render.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Schema_Injector {

	// Option storing the site owner's manual on/off toggle for schema injection.
	// '1' (default) = on, '0' = off. Lets a developer disable injection when they
	// know they have conflicting schema from a source we don't auto-detect.
	const OPTION_ENABLED = 'arosis_schema_enabled';

	// SEO plugins that already emit Organization/LocalBusiness JSON-LD. When one
	// is active we skip our own business-entity schema to avoid duplicate,
	// conflicting entities on the page. Detected via a class/constant that loads
	// on the front end (is_plugin_active() is admin-only). Label is user-facing.
	const CONFLICTING_PLUGINS = array(
		'WPSEO_VERSION'         => 'Yoast SEO',      // constant
		'RankMath'              => 'Rank Math SEO',  // class
		'AIOSEO_VERSION'        => 'All in One SEO', // constant
		'BSF_AIOSRS_PRO_VER'    => 'Schema Pro',     // constant
	);

	public function __construct() {
		add_action( 'wp_head', array( $this, 'output_schema' ) );
	}

	/**
	 * Whether the site owner has manually disabled schema injection. Defaults on.
	 */
	public static function is_manually_enabled() {
		return '0' !== (string) get_option( self::OPTION_ENABLED, '1' );
	}

	/**
	 * Detects an active SEO plugin that already manages business schema. Returns
	 * its user-facing label, or null if none detected.
	 */
	public static function detect_conflicting_plugin() {
		foreach ( self::CONFLICTING_PLUGINS as $symbol => $label ) {
			if ( defined( $symbol ) || class_exists( $symbol ) ) {
				return $label;
			}
		}
		return null;
	}

	/**
	 * Resolves the current injection state for both the wp_head output and the
	 * settings-page status row. Returns [ 'active' => bool, 'reason' => string,
	 * 'plugin' => string|null ].
	 */
	public static function get_status() {
		if ( ! self::is_manually_enabled() ) {
			return array( 'active' => false, 'reason' => 'disabled', 'plugin' => null );
		}
		$conflict = self::detect_conflicting_plugin();
		if ( $conflict ) {
			return array( 'active' => false, 'reason' => 'conflict', 'plugin' => $conflict );
		}
		return array( 'active' => true, 'reason' => 'active', 'plugin' => null );
	}

	public function output_schema() {
		// Skip injection when manually disabled or when a known SEO plugin is
		// already outputting business schema — two LocalBusiness/Organization
		// entities on one page cause Rich Results warnings and confuse AI crawlers.
		if ( ! self::get_status()['active'] ) {
			return;
		}

		// Plain text again at output: a cache written by 1.1.7 or earlier was stored raw.
		$kb = AROSVI_Api_Client::clean_kb( AROSVI_Api_Client::get_cached_kb() );
		if ( ! $kb || empty( $kb['name'] ) ) {
			return;
		}

		$graph = array();
		$graph[] = $this->build_organization( $kb );

		foreach ( $this->build_services( $kb ) as $service ) {
			$graph[] = $service;
		}

		$faq_schema = $this->maybe_build_faq( $kb );
		if ( $faq_schema ) {
			$graph[] = $faq_schema;
		}

		$document = array(
			'@context' => 'https://schema.org',
			'@graph'   => $graph,
		);

		echo "\n<!-- AROSIS Visibility: Knowledge Base schema -->\n";
		echo '<script type="application/ld+json">' . self::encode( $document ) . "</script>\n";
	}

	/**
	 * JSON for inside <script>: "<", ">" and "&" are \u-escaped, so no value
	 * can close the script element.
	 *
	 * @param array $document JSON-LD document.
	 * @return string
	 */
	public static function encode( $document ) {
		return (string) wp_json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
	}

	private function build_organization( $kb ) {
		$nap = isset( $kb['nap'] ) && is_array( $kb['nap'] ) ? $kb['nap'] : array();

		// LocalBusiness requires an address; without one the business is
		// described as an Organization, which needs none and has no
		// openingHours property. Mirrors src/lib/website/build-schema.ts.
		$is_local = ! empty( $nap['address'] );

		$entity = array(
			'@type' => $is_local ? 'LocalBusiness' : 'Organization',
			'@id'   => home_url( '/#organization' ),
			'name'  => $kb['name'],
			'url'   => home_url( '/' ),
		);

		if ( ! empty( $nap['legalName'] ) ) {
			$entity['legalName'] = $nap['legalName'];
		}
		if ( ! empty( $nap['phone'] ) ) {
			$entity['telephone'] = $nap['phone'];
		}
		if ( ! empty( $nap['email'] ) ) {
			$entity['email'] = $nap['email'];
		}
		if ( ! empty( $nap['address'] ) ) {
			$entity['address'] = self::postal_address( $nap );
		}
		if ( $is_local && ! empty( $kb['hours'] ) ) {
			$entity['openingHours'] = $kb['hours'];
		}
		if ( ! empty( $kb['serviceAreas'] ) && is_array( $kb['serviceAreas'] ) ) {
			$entity['areaServed'] = array_values( $kb['serviceAreas'] );
		}

		return $entity;
	}

	/**
	 * PostalAddress in discrete parts when arosis sends them (nap.postalAddress,
	 * built from the Knowledge Base's structured address), otherwise the
	 * single-line address as streetAddress.
	 */
	private static function postal_address( $nap ) {
		$address = array(
			'@type'         => 'PostalAddress',
			'streetAddress' => $nap['address'],
		);
		if ( isset( $nap['postalAddress'] ) && is_array( $nap['postalAddress'] ) && ! empty( $nap['postalAddress']['streetAddress'] ) ) {
			$address = array( '@type' => 'PostalAddress' );
			foreach ( array( 'streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry' ) as $key ) {
				if ( isset( $nap['postalAddress'][ $key ] ) && is_string( $nap['postalAddress'][ $key ] ) && '' !== trim( $nap['postalAddress'][ $key ] ) ) {
					$address[ $key ] = sanitize_text_field( $nap['postalAddress'][ $key ] );
				}
			}
		}
		return $address;
	}

	private function build_services( $kb ) {
		if ( empty( $kb['services'] ) || ! is_array( $kb['services'] ) ) {
			return array();
		}

		$services = array();
		foreach ( $kb['services'] as $service ) {
			if ( empty( $service['name'] ) ) {
				continue;
			}

			$entry = array(
				'@type'    => 'Service',
				'name'     => $service['name'],
				'provider' => array( '@id' => home_url( '/#organization' ) ),
			);

			if ( ! empty( $service['description'] ) ) {
				$entry['description'] = $service['description'];
			}
			$price = isset( $service['price'] ) ? self::parse_price( $service['price'] ) : null;
			if ( $price ) {
				$entry['offers'] = array_merge( array( '@type' => 'Offer' ), $price );
			}

			$services[] = $entry;
		}

		return $services;
	}

	/**
	 * A schema.org Offer price must be a plain number with a priceCurrency.
	 * Knowledge-base prices are free text ("$150", "from $99", "Call for a
	 * quote"); only a single unambiguous amount with a known currency becomes
	 * a price, anything else is omitted. Mirrors parsePrice() in
	 * src/lib/website/build-schema.ts — keep the two in sync.
	 *
	 * @param mixed $raw Price text from the knowledge base.
	 * @return array|null array( 'price' => '150', 'priceCurrency' => 'USD' ) or null.
	 */
	public static function parse_price( $raw ) {
		if ( ! is_string( $raw ) && ! is_numeric( $raw ) ) {
			return null;
		}
		$text = trim( (string) $raw );
		if ( '' === $text ) {
			return null;
		}

		// Checked in order: the prefixed dollars (CA$, A$) before the bare "$".
		$markers = array(
			'CAD' => '/^(?:CA\$|C\$)|\bCAD\b/i',
			'AUD' => '/^(?:AU\$|A\$)|\bAUD\b/i',
			'USD' => '/^(?:US\$|\$)|\$$|\bUSD\b/i',
			'EUR' => '/€|\bEUR\b/iu',
			'JPY' => '/¥|円|\bJPY\b/iu',
			'VND' => '/₫|\d\s*đ$|\bVND\b/iu',
		);
		$currency = null;
		foreach ( $markers as $code => $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				$currency = $code;
				break;
			}
		}
		if ( null === $currency ) {
			return null;
		}

		$amount = preg_replace( '/US\$|CA\$|C\$|AU\$|A\$|\$|€|¥|円|₫|đ$|\b(?:USD|CAD|AUD|EUR|JPY|VND)\b/iu', '', $text );
		$amount = trim( str_replace( ',', '', $amount ) );

		// Yen and dong have no minor unit, so "500.000₫" is a thousands separator.
		$pattern = in_array( $currency, array( 'JPY', 'VND' ), true ) ? '/^\d+$/' : '/^\d+(?:\.\d+)?$/';
		if ( ! preg_match( $pattern, $amount ) ) {
			return null;
		}

		return array(
			'price'         => $amount,
			'priceCurrency' => $currency,
		);
	}

	/**
	 * FAQPage schema is only emitted when the [arosis_faq] shortcode is
	 * actually present (and therefore visibly rendered) in the content of
	 * the current singular post/page — outputting structured data for
	 * content that isn't visible to human visitors would be cloaking, which
	 * AROSIS's own GEO policy explicitly prohibits.
	 */
	private function maybe_build_faq( $kb ) {
		if ( empty( $kb['faq'] ) || ! is_array( $kb['faq'] ) ) {
			return null;
		}

		if ( ! is_singular() ) {
			return null;
		}

		global $post;
		if ( ! $post || ! has_shortcode( $post->post_content, 'arosis_faq' ) ) {
			return null;
		}

		$entities = array();
		foreach ( $kb['faq'] as $item ) {
			if ( empty( $item['question'] ) || empty( $item['answer'] ) ) {
				continue;
			}

			$entities[] = array(
				'@type'          => 'Question',
				'name'           => $item['question'],
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $item['answer'],
				),
			);
		}

		if ( empty( $entities ) ) {
			return null;
		}

		return array(
			'@type'      => 'FAQPage',
			'mainEntity' => $entities,
		);
	}
}
