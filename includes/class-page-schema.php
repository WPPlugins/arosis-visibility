<?php
/**
 * Per-page structured data (1.1.6): FAQPage + Service JSON-LD for pages this
 * plugin created from an approved arosis draft, plus the page's meta
 * description.
 *
 * - The JSON-LD is built by arosis and stored in postmeta at sync time; it is
 *   printed only on a published page that carries _arosis_content_draft_id.
 * - It never describes the business itself: Service.provider points at the
 *   global node by @id (home_url('/#organization')) printed by
 *   AROSVI_Schema_Injector. When that block is off (disabled or another SEO
 *   plugin), provider becomes a bare name reference instead of a dangling @id.
 * - When the page also renders the Knowledge Base FAQ block ([arosis_faq]) and
 *   the global block is on, that block already outputs a FAQPage, so ours is
 *   dropped (one FAQPage per page).
 * - No duplicate Service: when the global block is on it already prints one
 *   Service per Knowledge Base service, so a per-page Service with the same
 *   name (case/whitespace-insensitive) is dropped. When the global block is
 *   off (disabled or another SEO plugin), every per-page Service is printed.
 *   This plugin is the only place that decides: arosis always sends the
 *   page's Service entries, and the global service names come from the
 *   cached KB payload, which is stored whether or not the block is on.
 * - Meta description is printed only when no SEO plugin manages it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Page_Schema {

	const POSTMETA_JSON_LD = '_arosis_json_ld';
	const POSTMETA_META    = '_arosis_meta_description';

	public function __construct() {
		add_action( 'wp_head', array( $this, 'output' ), 20 );
	}

	/**
	 * Validates and stores the server-built JSON-LD for a page. Anything that is
	 * not a schema.org @graph of FAQPage/Service nodes is dropped.
	 *
	 * @param int   $post_id Page id.
	 * @param mixed $json_ld Decoded JSON-LD from the API, or null.
	 */
	public static function store( $post_id, $json_ld ) {
		$clean = self::sanitize( $json_ld );
		if ( null === $clean ) {
			delete_post_meta( $post_id, self::POSTMETA_JSON_LD );
			return;
		}
		update_post_meta( $post_id, self::POSTMETA_JSON_LD, wp_json_encode( $clean ) );
	}

	/**
	 * Keeps only FAQPage and Service nodes with the fields we emit.
	 *
	 * @param mixed $json_ld Decoded JSON-LD.
	 * @return array|null
	 */
	public static function sanitize( $json_ld ) {
		if ( ! is_array( $json_ld ) || ! isset( $json_ld['@context'], $json_ld['@graph'] ) || 'https://schema.org' !== $json_ld['@context'] || ! is_array( $json_ld['@graph'] ) ) {
			return null;
		}
		$graph = array();
		$faq   = 0;
		foreach ( $json_ld['@graph'] as $node ) {
			if ( ! is_array( $node ) || empty( $node['@type'] ) ) {
				continue;
			}
			if ( 'FAQPage' === $node['@type'] && 0 === $faq && ! empty( $node['mainEntity'] ) && is_array( $node['mainEntity'] ) ) {
				$questions = array();
				foreach ( $node['mainEntity'] as $q ) {
					if ( is_array( $q ) && ! empty( $q['name'] ) && ! empty( $q['acceptedAnswer']['text'] ) ) {
						$questions[] = array(
							'@type'          => 'Question',
							'name'           => wp_strip_all_tags( (string) $q['name'] ),
							'acceptedAnswer' => array(
								'@type' => 'Answer',
								'text'  => wp_strip_all_tags( (string) $q['acceptedAnswer']['text'] ),
							),
						);
					}
				}
				if ( $questions ) {
					$out = array( '@type' => 'FAQPage', 'mainEntity' => $questions );
					if ( ! empty( $node['name'] ) ) {
						$out['name'] = wp_strip_all_tags( (string) $node['name'] );
					}
					if ( ! empty( $node['dateModified'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $node['dateModified'] ) ) {
						$out['dateModified'] = (string) $node['dateModified'];
					}
					$graph[] = $out;
					$faq++;
				}
			} elseif ( 'Service' === $node['@type'] && ! empty( $node['name'] ) ) {
				$out = array(
					'@type' => 'Service',
					'name'  => wp_strip_all_tags( (string) $node['name'] ),
				);
				if ( ! empty( $node['description'] ) ) {
					$out['description'] = wp_strip_all_tags( (string) $node['description'] );
				}
				if ( ! empty( $node['areaServed'] ) && is_array( $node['areaServed'] ) ) {
					$areas = array();
					foreach ( $node['areaServed'] as $a ) {
						if ( is_array( $a ) && ! empty( $a['name'] ) ) {
							$areas[] = array( '@type' => 'Place', 'name' => wp_strip_all_tags( (string) $a['name'] ) );
						}
					}
					if ( $areas ) {
						$out['areaServed'] = $areas;
					}
				}
				$graph[] = $out;
			}
		}
		return $graph ? array( '@context' => 'https://schema.org', '@graph' => $graph ) : null;
	}

	/**
	 * The document to print for one page. Pure apart from its inputs.
	 *
	 * @param array $stored  Sanitized JSON-LD (from postmeta).
	 * @param array $context { global_active: bool, has_faq_block: bool, org_id: string, org_name: string, url: string, global_services?: string[] }.
	 * @return array|null
	 */
	public static function build_document( $stored, $context ) {
		if ( ! is_array( $stored ) || empty( $stored['@graph'] ) ) {
			return null;
		}
		$global = array();
		if ( $context['global_active'] && ! empty( $context['global_services'] ) && is_array( $context['global_services'] ) ) {
			foreach ( $context['global_services'] as $name ) {
				$global[ self::service_key( (string) $name ) ] = true;
			}
		}
		$graph = array();
		foreach ( $stored['@graph'] as $node ) {
			if ( 'FAQPage' === $node['@type'] ) {
				if ( $context['global_active'] && $context['has_faq_block'] ) {
					continue;
				}
				$node['@id'] = $context['url'] . '#faq';
				$node['url'] = $context['url'];
			} elseif ( 'Service' === $node['@type'] ) {
				if ( isset( $global[ self::service_key( (string) $node['name'] ) ] ) ) {
					continue;
				}
				$node['@id']      = $context['url'] . '#service-' . sanitize_title( $node['name'] );
				$node['url']      = $context['url'];
				$node['provider'] = $context['global_active']
					? array( '@id' => $context['org_id'] )
					: array( 'name' => $context['org_name'] );
			}
			$graph[] = $node;
		}
		return $graph ? array( '@context' => 'https://schema.org', '@graph' => $graph ) : null;
	}

	/**
	 * Service-name key: lowercase, whitespace collapsed.
	 *
	 * @param string $name Service name.
	 * @return string
	 */
	public static function service_key( $name ) {
		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		return trim( (string) preg_replace( '/\s+/u', ' ', $lower ) );
	}

	/**
	 * The stored per-page document for the page being viewed (a published page
	 * created from an approved arosis draft), or null.
	 *
	 * @return array|null
	 */
	public static function stored_for_current_page() {
		if ( ! is_singular( 'page' ) ) {
			return null;
		}
		$post = get_queried_object();
		if ( ! $post || 'publish' !== get_post_status( $post ) || '' === get_post_meta( $post->ID, AROSVI_Content_Drafts::POSTMETA_DRAFT_ID, true ) ) {
			return null;
		}
		$raw    = get_post_meta( $post->ID, self::POSTMETA_JSON_LD, true );
		$stored = '' !== $raw ? json_decode( $raw, true ) : null;
		return is_array( $stored ) ? $stored : null;
	}

	public function output() {
		if ( ! is_singular( 'page' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post || 'publish' !== get_post_status( $post ) || '' === get_post_meta( $post->ID, AROSVI_Content_Drafts::POSTMETA_DRAFT_ID, true ) ) {
			return;
		}
		// No live plan → the KB cache is cleared (1.1.1) and per-page output stops too.
		$kb = AROSVI_Api_Client::get_cached_kb();
		if ( ! $kb || empty( $kb['name'] ) ) {
			return;
		}
		$status = AROSVI_Schema_Injector::get_status();

		$meta = get_post_meta( $post->ID, self::POSTMETA_META, true );
		if ( '' !== $meta && null === AROSVI_Schema_Injector::detect_conflicting_plugin() ) {
			echo '<meta name="description" content="' . esc_attr( wp_strip_all_tags( $meta ) ) . '" />' . "\n";
		}

		// Merged mode: these nodes are already in the SEO plugin's graph.
		if ( 0 === strpos( $status['mode'], 'merged:' ) ) {
			return;
		}

		$raw    = get_post_meta( $post->ID, self::POSTMETA_JSON_LD, true );
		$stored = '' !== $raw ? json_decode( $raw, true ) : null;
		$doc    = self::build_document(
			$stored,
			array(
				'global_active'   => (bool) $status['active'],
				'has_faq_block'   => has_shortcode( $post->post_content, 'arosis_faq' ),
				'org_id'          => home_url( '/#organization' ),
				'org_name'        => (string) $kb['name'],
				'url'             => (string) get_permalink( $post ),
				'global_services' => self::kb_service_names( $kb ),
			)
		);
		if ( ! $doc ) {
			return;
		}
		echo "\n<!-- AROSIS Visibility: page schema -->\n";
		echo '<script type="application/ld+json">' . wp_json_encode( $doc, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . "</script>\n";
	}

	/**
	 * Names of the services the global block prints (AROSVI_Schema_Injector::build_services).
	 *
	 * @param array $kb Cached Knowledge Base.
	 * @return string[]
	 */
	private static function kb_service_names( $kb ) {
		$names = array();
		if ( ! empty( $kb['services'] ) && is_array( $kb['services'] ) ) {
			foreach ( $kb['services'] as $service ) {
				if ( is_array( $service ) && ! empty( $service['name'] ) ) {
					$names[] = (string) $service['name'];
				}
			}
		}
		return $names;
	}
}
