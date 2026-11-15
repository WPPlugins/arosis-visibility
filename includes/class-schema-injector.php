<?php
/**
 * Knowledge Base JSON-LD (Organization / LocalBusiness, Service, FAQPage) from
 * the cached Knowledge Base data. Reads only from the cache, never a live API
 * call on page load.
 *
 * Modes (get_status()['mode'], reported to arosis on every sync):
 *   standalone        no SEO plugin: our own <script> in wp_head (unchanged);
 *   merged:<plugin>   Yoast / Rank Math / AIOSEO: merged into that plugin's
 *                     graph through its filter (AROSVI_Schema_Merge), one graph;
 *   paused:schemapro  Schema Pro: no shared graph to merge into, nothing printed;
 *   disabled          turned off in the plugin settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Schema_Injector {

	// Option storing the site owner's manual on/off toggle for schema injection.
	// '1' (default) = on, '0' = off. Lets a developer disable injection when they
	// know they have conflicting schema from a source we don't auto-detect.
	const OPTION_ENABLED = 'arosis_schema_enabled';

	public function __construct() {
		add_action( 'wp_head', array( $this, 'output_schema' ) );
		// Merge filters: each only acts when that plugin is the detected one.
		add_filter( 'wpseo_schema_graph', array( $this, 'merge_yoast' ), 99, 2 );
		add_filter( 'rank_math/json_ld', array( $this, 'merge_rankmath' ), 99999, 2 );
		add_filter( 'aioseo_schema_output', array( $this, 'merge_aioseo' ), 99 );
	}

	/**
	 * Whether the site owner has manually disabled schema injection. Defaults on.
	 */
	public static function is_manually_enabled() {
		return '0' !== (string) get_option( self::OPTION_ENABLED, '1' );
	}

	/**
	 * The active SEO plugin's user-facing label (any we know of), or null.
	 */
	public static function detect_conflicting_plugin() {
		$found = AROSVI_Schema_Merge::detect();
		return $found ? $found[1] : null;
	}

	/**
	 * The current mode, for wp_head, the merge filters, the settings page and
	 * the sync report: [ 'active' => bool, 'reason' => 'active'|'merged'|
	 * 'paused'|'disabled', 'plugin' => label|null, 'mode' => string ].
	 * `active` = our schema is on the page (standalone or merged).
	 */
	public static function get_status() {
		if ( ! self::is_manually_enabled() ) {
			return array( 'active' => false, 'reason' => 'disabled', 'plugin' => null, 'mode' => 'disabled' );
		}
		$found = AROSVI_Schema_Merge::detect();
		if ( ! $found ) {
			return array( 'active' => true, 'reason' => 'active', 'plugin' => null, 'mode' => 'standalone' );
		}
		list( $key, $label, $mergeable ) = $found;
		return $mergeable
			? array( 'active' => true, 'reason' => 'merged', 'plugin' => $label, 'mode' => 'merged:' . $key )
			: array( 'active' => false, 'reason' => 'paused', 'plugin' => $label, 'mode' => 'paused:' . $key );
	}

	/** Our nodes for the current page, or null when there is nothing to add. */
	public static function kb_nodes() {
		// Plain text again at output: a cache written by 1.1.7 or earlier was stored raw.
		$kb = AROSVI_Api_Client::clean_kb( AROSVI_Api_Client::get_cached_kb() );
		if ( ! $kb || empty( $kb['name'] ) ) {
			return null;
		}
		return array(
			'business' => self::build_organization( $kb ),
			'services' => self::build_services( $kb ),
			'faq'      => self::maybe_build_faq( $kb ),
		);
	}

	/**
	 * Merges into the detected plugin's graph; any other plugin's call, or no
	 * Knowledge Base, returns the graph untouched.
	 *
	 * @param array  $graph  Graph nodes.
	 * @param string $plugin Key of the plugin whose filter is calling.
	 * @return array
	 */
	private static function merge_for( $graph, $plugin ) {
		if ( ! is_array( $graph ) || 'merged:' . $plugin !== self::get_status()['mode'] ) {
			return $graph;
		}
		$ours = self::kb_nodes();
		if ( ! $ours ) {
			return $graph;
		}
		$page = AROSVI_Page_Schema::stored_for_current_page();
		return AROSVI_Schema_Merge::merge(
			$graph,
			$ours,
			$page,
			array(
				'default_id' => home_url( '/#organization' ),
				'url'        => $page ? (string) get_permalink( get_queried_object() ) : '',
			)
		);
	}

	/** Yoast SEO: `wpseo_schema_graph` (the list of graph nodes). */
	public function merge_yoast( $graph, $context = null ) {
		return self::merge_for( $graph, 'yoast' );
	}

	/** Rank Math: `rank_math/json_ld` (entities keyed by name). */
	public function merge_rankmath( $data, $jsonld = null ) {
		return self::merge_for( $data, 'rankmath' );
	}

	/** All in One SEO: `aioseo_schema_output` (the list of graph nodes). */
	public function merge_aioseo( $graphs ) {
		return self::merge_for( $graphs, 'aioseo' );
	}

	public function output_schema() {
		// Standalone only: merged mode prints through the SEO plugin's own
		// graph (one graph per page), paused and disabled print nothing.
		if ( 'standalone' !== self::get_status()['mode'] ) {
			return;
		}
		$ours = self::kb_nodes();
		if ( ! $ours ) {
			return;
		}

		$graph = array_merge( array( $ours['business'] ), $ours['services'] );
		if ( $ours['faq'] ) {
			$graph[] = $ours['faq'];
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

	public static function build_organization( $kb ) {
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

	public static function build_services( $kb ) {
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
	public static function maybe_build_faq( $kb ) {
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
