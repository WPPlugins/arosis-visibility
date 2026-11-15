<?php
/**
 * Merges the Knowledge Base schema into an SEO plugin's own JSON-LD graph
 * (1.1.9), instead of printing nothing when one is active.
 *
 * - Yoast SEO: `wpseo_schema_graph`; Rank Math: `rank_math/json_ld`;
 *   All in One SEO: `aioseo_schema_output`. Each filter receives the plugin's
 *   graph and its return value is what the plugin prints, so the page keeps
 *   ONE graph.
 * - Schema Pro prints its schemas as separate script tags with no filter over
 *   a shared graph, so it stays paused ("paused:schemapro") and the dashboard
 *   says so.
 * - Never two business nodes: when the graph already has an Organization /
 *   LocalBusiness (any subtype), ours is merged INTO it: missing properties are
 *   filled from the Knowledge Base, its name, url, logo and @id are kept, and an
 *   Organization with a known address becomes a LocalBusiness. Only when the
 *   graph has no business node is ours added, with a stable @id.
 * - Services point at that node by @id; a Service whose name is already in the
 *   graph is not added again.
 * - FAQPage: none when the graph already has one (e.g. a Yoast or Rank Math
 *   FAQ block). Otherwise the Knowledge Base FAQ (only on a page that shows
 *   [arosis_faq]) or, failing that, the page's own arosis FAQ.
 * - The per-page arosis nodes (AROSVI_Page_Schema) go into the same graph.
 *
 * merge() is pure (no WordPress calls) so it is tested from the command line:
 * scripts/wp-plugin-schema-merge-test.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Schema_Merge {

	/** SEO plugins we can merge into, by the symbol each defines on the front end. */
	const MERGEABLE = array(
		'yoast'    => array( 'WPSEO_VERSION', 'Yoast SEO' ),
		'rankmath' => array( 'RankMath', 'Rank Math SEO' ),
		'aioseo'   => array( 'AIOSEO_VERSION', 'All in One SEO' ),
	);

	/** Active SEO plugins we cannot merge into (schema stays paused). */
	const PAUSED = array(
		'schemapro' => array( 'BSF_AIOSRS_PRO_VER', 'Schema Pro' ),
	);

	/** schema.org business types (Organization, LocalBusiness and subtypes). Mirrors src/lib/schema-org-types.ts. */
	const BUSINESS_TYPES = 'LocalBusiness AnimalShelter ArchiveOrganization ChildCare Dentist DryCleaningOrLaundry EmploymentAgency InternetCafe Library ProfessionalService RadioStation RealEstateAgent RecyclingCenter SelfStorage ShoppingCenter TelevisionStation TouristInformationCenter TravelAgency AutomotiveBusiness AutoBodyShop AutoDealer AutoPartsStore AutoRental AutoRepair AutoWash GasStation MotorcycleDealer MotorcycleRepair EmergencyService FireStation Hospital PoliceStation EntertainmentBusiness AdultEntertainment AmusementPark ArtGallery Casino ComedyClub MovieTheater NightClub FinancialService AccountingService AutomatedTeller BankOrCreditUnion InsuranceAgency FoodEstablishment Bakery BarOrPub Brewery CafeOrCoffeeShop Distillery FastFoodRestaurant IceCreamShop Restaurant Winery GovernmentOffice PostOffice HealthAndBeautyBusiness BeautySalon DaySpa HairSalon HealthClub NailSalon TattooParlor HomeAndConstructionBusiness Electrician GeneralContractor HVACBusiness HousePainter Locksmith MovingCompany Plumber RoofingContractor LegalService Attorney Notary LodgingBusiness BedAndBreakfast Campground Hostel Hotel Motel Resort VacationRental MedicalBusiness CommunityHealth Dermatology DietNutrition Emergency Geriatric Gynecologic MedicalClinic CovidTestingFacility Midwifery Nursing Obstetric Oncologic Optician Optometric Otolaryngologic Pediatric Pharmacy Physician IndividualPhysician PhysiciansOffice Physiotherapy PlasticSurgery Podiatric PrimaryCare Psychiatric PublicHealth SportsActivityLocation BowlingAlley ExerciseGym GolfCourse PublicSwimmingPool SkiResort SportsClub StadiumOrArena TennisComplex Store BikeStore BookStore ClothingStore ComputerStore ConvenienceStore DepartmentStore ElectronicsStore Florist FurnitureStore GardenStore GroceryStore HardwareStore HobbyShop HomeGoodsStore JewelryStore LiquorStore MensClothingStore MobilePhoneStore MovieRentalStore MusicStore OfficeEquipmentStore OutletStore PawnShop PetStore ShoeStore SportingGoodsStore TireShop ToyStore WholesaleStore Organization Airline Consortium Cooperative Corporation FundingScheme GovernmentOrganization LibrarySystem NGO NewsMediaOrganization OnlineBusiness OnlineStore PerformingGroup PoliticalParty Project ResearchOrganization SearchRescueOrganization SportsOrganization WorkersUnion EducationalOrganization CollegeOrUniversity ElementarySchool HighSchool MiddleSchool Preschool School MedicalOrganization DiagnosticLab VeterinaryCare';

	/** Business properties copied from the Knowledge Base when the node lacks them. */
	const FILL = array( 'legalName', 'telephone', 'email', 'address', 'openingHours', 'areaServed' );

	/**
	 * Which SEO plugin is active: array( key, label, mergeable ) or null.
	 *
	 * @return array|null
	 */
	public static function detect() {
		foreach ( self::MERGEABLE as $key => $def ) {
			if ( defined( $def[0] ) || class_exists( $def[0] ) ) {
				return array( $key, $def[1], true );
			}
		}
		foreach ( self::PAUSED as $key => $def ) {
			if ( defined( $def[0] ) || class_exists( $def[0] ) ) {
				return array( $key, $def[1], false );
			}
		}
		return null;
	}

	/**
	 * Types of a node, without the schema.org prefix.
	 *
	 * @param mixed $node JSON-LD node.
	 * @return string[]
	 */
	public static function types( $node ) {
		if ( ! is_array( $node ) || ! isset( $node['@type'] ) ) {
			return array();
		}
		$raw = is_array( $node['@type'] ) ? $node['@type'] : array( $node['@type'] );
		$out = array();
		foreach ( $raw as $t ) {
			if ( is_string( $t ) ) {
				$out[] = preg_replace( '#^(https?://schema\.org/|schema:)#i', '', trim( $t ) );
			}
		}
		return $out;
	}

	/**
	 * A business node: Organization / LocalBusiness or a subtype, and not a
	 * Person. Rank Math's "Person" site publishes a Person+Organization node;
	 * filling it with the business's address would describe the person, and
	 * its @id (#person) would differ from page to page.
	 */
	public static function is_business( $node ) {
		if ( in_array( 'Person', self::types( $node ), true ) ) {
			return false;
		}
		$business = array_flip( explode( ' ', self::BUSINESS_TYPES ) );
		foreach ( self::types( $node ) as $t ) {
			if ( isset( $business[ $t ] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function has_type( $node, $type ) {
		return in_array( $type, self::types( $node ), true );
	}

	/**
	 * Our nodes merged into their graph. Keys of the input are kept (Rank Math
	 * keys its entities by name); added nodes get "arosis-*" keys. A list in
	 * gives a list back.
	 *
	 * @param array      $graph   The SEO plugin's graph nodes.
	 * @param array      $ours    array( 'business' => node, 'services' => node[], 'faq' => node|null ).
	 * @param array|null $page    Per-page arosis document (AROSVI_Page_Schema::sanitize output) or null.
	 * @param array      $context array( 'default_id' => string, 'url' => string ).
	 * @return array
	 */
	public static function merge( $graph, $ours, $page, $context ) {
		$was_list = array_values( $graph ) === $graph;
		$out      = $graph;

		// One business node: theirs, enriched; ours only if they have none.
		$biz_key = null;
		foreach ( $out as $k => $node ) {
			if ( self::is_business( $node ) ) {
				$biz_key = $k;
				break;
			}
		}
		$business = $ours['business'];
		if ( null !== $biz_key ) {
			$node = $out[ $biz_key ];
			foreach ( self::FILL as $prop ) {
				if ( ! isset( $node[ $prop ] ) && isset( $business[ $prop ] ) ) {
					$node[ $prop ] = $business[ $prop ];
				}
			}
			// An Organization with a known address is a LocalBusiness (its subtype), as in standalone mode.
			if ( isset( $business['address'] ) && self::types( $node ) === array( 'Organization' ) ) {
				$node['@type'] = 'LocalBusiness';
			}
			if ( empty( $node['@id'] ) ) {
				$node['@id'] = $context['default_id'];
			}
			$out[ $biz_key ] = $node;
			$biz_id          = $node['@id'];
		} else {
			$business['@id']          = $context['default_id'];
			$out['arosis-business']   = $business;
			$biz_id                   = $context['default_id'];
		}

		// Services: provider → the business node; never a name twice.
		$service_names = array();
		foreach ( $out as $node ) {
			if ( self::has_type( $node, 'Service' ) && ! empty( $node['name'] ) ) {
				$service_names[ AROSVI_Page_Schema::service_key( (string) $node['name'] ) ] = true;
			}
		}
		$i = 0;
		foreach ( $ours['services'] as $service ) {
			$key = AROSVI_Page_Schema::service_key( (string) $service['name'] );
			if ( isset( $service_names[ $key ] ) ) {
				continue;
			}
			$service_names[ $key ] = true;
			$service['provider']   = array( '@id' => $biz_id );
			$out[ 'arosis-service-' . $i++ ] = $service;
		}

		// FAQPage: at most one in the whole graph.
		$has_faq = false;
		$website = null;
		foreach ( $out as $node ) {
			$has_faq = $has_faq || self::has_type( $node, 'FAQPage' );
			if ( null === $website && self::has_type( $node, 'WebSite' ) && ! empty( $node['@id'] ) ) {
				$website = $node['@id'];
			}
		}
		if ( ! $has_faq && ! empty( $ours['faq'] ) ) {
			$faq = $ours['faq'];
			if ( $website ) {
				$faq['isPartOf'] = array( '@id' => $website );
			}
			$out['arosis-faq'] = $faq;
			$has_faq           = true;
		}

		// Per-page arosis nodes (pages created from approved drafts).
		if ( $page ) {
			$doc = AROSVI_Page_Schema::build_document(
				$page,
				array(
					'global_active'   => true,
					'has_faq_block'   => $has_faq,
					'org_id'          => $biz_id,
					'org_name'        => isset( $business['name'] ) ? (string) $business['name'] : '',
					'url'             => $context['url'],
					'global_services' => array_keys( $service_names ),
				)
			);
			if ( $doc ) {
				foreach ( $doc['@graph'] as $j => $node ) {
					if ( self::has_type( $node, 'Service' ) && isset( $service_names[ AROSVI_Page_Schema::service_key( (string) $node['name'] ) ] ) ) {
						continue;
					}
					$out[ 'arosis-page-' . $j ] = $node;
				}
			}
		}

		return $was_list ? array_values( $out ) : $out;
	}
}
