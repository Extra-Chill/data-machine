<?php
// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Generic.CodeAnalysis.UnusedFunctionParameter.Found,WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.Security.NonceVerification.Missing -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
/**
 * Venue Taxonomy Registration and Management
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachineEvents\Core\NominatimClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Comprehensive venue taxonomy with canonical meta fields and admin UI
 */
class Venue_Taxonomy {

	/** Term meta key holding the venue tier slug. */
	public const TIER_META_KEY = '_venue_tier';

	/**
	 * Venue-data key listing location fields the import source did not supply.
	 *
	 * Values under these fields came from the AI step, not the source feed,
	 * so they are not evidence for matching a venue by street or for
	 * splitting a same-name venue on a geographic conflict. Never stored.
	 */
	public const UNVERIFIED_FIELDS_KEY = 'unverified_fields';

	/**
	 * Default closed vocabulary for venue tiers, slug => label.
	 *
	 * Generic room classifications only — site-specific tier definitions are
	 * a consumer config change made through the
	 * `data_machine_events_venue_tier_vocabulary` filter, never a code
	 * change here. See #786.
	 *
	 * @var array<string,string>
	 */
	private const DEFAULT_TIER_VOCABULARY = array(
		'bar_gig'        => 'Bar / restaurant gig — music incidental to the business',
		'listening_room' => 'Small, music-first, seated/attentive',
		'club'           => 'Standing music venue, ticketed shows',
		'concert_hall'   => 'Large ticketed room',
		'amphitheater'   => 'Outdoor large-format',
	);

	/**
	 * Directional tokens mapped to their canonical abbreviation (#803).
	 *
	 * Abbreviations map to themselves so the canonical form is idempotent.
	 *
	 * @var array<string,string>
	 */
	private const DIRECTIONAL_ALIASES = array(
		'north'     => 'n',
		'south'     => 's',
		'east'      => 'e',
		'west'      => 'w',
		'northeast' => 'ne',
		'northwest' => 'nw',
		'southeast' => 'se',
		'southwest' => 'sw',
		'n'         => 'n',
		's'         => 's',
		'e'         => 'e',
		'w'         => 'w',
		'ne'        => 'ne',
		'nw'        => 'nw',
		'se'        => 'se',
		'sw'        => 'sw',
	);

	/**
	 * Canonical street-type abbreviations (post-street-type-word-map).
	 *
	 * @var string[]
	 */
	private const STREET_TYPE_TOKENS = array(
		'st',
		'ave',
		'blvd',
		'dr',
		'rd',
		'ln',
		'ct',
		'hwy',
		'pkwy',
		'pl',
		'cir',
		'way',
		'walk',
		'trl',
		'ter',
		'sq',
		'loop',
		'row',
		'aly',
		'plz',
		'ctr',
		'park',
		'path',
		'run',
		'xing',
		'rte',
		'tpke',
	);

	/**
	 * Minimum normalized-name length before fuzzy typo matching applies (#921).
	 *
	 * Short names carry too little signal: a single edit against a four
	 * character name ("The Jinx" → "The Jenx") cannot be trusted as the
	 * same venue.
	 *
	 * @var int
	 */
	private const FUZZY_NAME_MIN_LENGTH = 5;

	/**
	 * Most words a derived event-room qualifier may carry (#4292).
	 *
	 * @var int
	 */
	private const ROOM_QUALIFIER_MAX_WORDS = 3;

	/**
	 * Normalized names up to this length tolerate one edit; longer names
	 * tolerate two (#921).
	 *
	 * @var int
	 */
	private const FUZZY_NAME_ONE_EDIT_MAX_LENGTH = 12;

	/**
	 * Coordinates within this distance count as strong location evidence
	 * when ranking same-name venue candidates (#4030).
	 *
	 * @var int
	 */
	private const EVIDENCE_PROXIMITY_METERS = 150;

	/**
	 * Per-request memo size cap for pure address normalizers (#4029).
	 *
	 * Normalization is deterministic, so results are memoized by input
	 * string; the cap keeps long-running CLI/queue processes bounded.
	 *
	 * @var int
	 */
	private const ADDRESS_MEMO_LIMIT = 10000;

	/**
	 * Bounded ordinal word map for address matching (#803).
	 *
	 * @var array<string,string>
	 */
	private const ORDINAL_ALIASES = array(
		'first'   => '1st',
		'second'  => '2nd',
		'third'   => '3rd',
		'fourth'  => '4th',
		'fifth'   => '5th',
		'sixth'   => '6th',
		'seventh' => '7th',
		'eighth'  => '8th',
		'ninth'   => '9th',
		'tenth'   => '10th',
	);

	public static array $meta_fields = array(
		'address'            => '_venue_address',
		'city'               => '_venue_city',
		'state'              => '_venue_state',
		'zip'                => '_venue_zip',
		'country'            => '_venue_country',
		'phone'              => '_venue_phone',
		'website'            => '_venue_website',
		'instagram'          => '_venue_instagram',
		'ticketing_url'      => '_venue_ticketing_url',
		'capacity'           => '_venue_capacity',
		'tier'               => self::TIER_META_KEY,
		'logo_attachment_id' => '_venue_logo_attachment_id',
		'coordinates'        => '_venue_coordinates',
		'timezone'           => '_venue_timezone',
	);

	/** @var array<string,string> */
	private static array $field_labels = array(
		'address'            => 'Address',
		'city'               => 'City',
		'state'              => 'State',
		'zip'                => 'Postal Code',
		'country'            => 'Country',
		'phone'              => 'Phone',
		'website'            => 'Official Website',
		'ticketing_url'      => 'Ticketing URL',
		'capacity'           => 'Capacity',
		'tier'               => 'Tier',
		'logo_attachment_id' => 'Logo Attachment ID',
		'coordinates'        => 'Coordinates',
		'timezone'           => 'Timezone',
	);

	/**
	 * US state / DC / territory postal abbreviations.
	 *
	 * Used by extract_address_from_name() as the conservative guard that
	 * decides whether a trailing comma-separated segment is really a state
	 * (and therefore the tail is an address blob) rather than two
	 * incidental capital letters that happen to appear at the end of a
	 * legitimate venue name.
	 *
	 * @var string[]
	 */
	private static $us_state_abbreviations = array(
		'AL',
		'AK',
		'AZ',
		'AR',
		'CA',
		'CO',
		'CT',
		'DE',
		'FL',
		'GA',
		'HI',
		'ID',
		'IL',
		'IN',
		'IA',
		'KS',
		'KY',
		'LA',
		'ME',
		'MD',
		'MA',
		'MI',
		'MN',
		'MS',
		'MO',
		'MT',
		'NE',
		'NV',
		'NH',
		'NJ',
		'NM',
		'NY',
		'NC',
		'ND',
		'OH',
		'OK',
		'OR',
		'PA',
		'RI',
		'SC',
		'SD',
		'TN',
		'TX',
		'UT',
		'VT',
		'VA',
		'WA',
		'WV',
		'WI',
		'WY',
		'DC',
		'PR',
		'VI',
		'GU',
		'AS',
		'MP',
	);

	/**
	 * US state / DC / territory names keyed by postal abbreviation.
	 *
	 * Import sources provide both full region names and postal abbreviations.
	 * This bounded map keeps those generic representations equivalent during
	 * venue identity comparison.
	 *
	 * @var array<string, string>
	 */
	private static $us_state_names = array(
		'AL' => 'Alabama',
		'AK' => 'Alaska',
		'AZ' => 'Arizona',
		'AR' => 'Arkansas',
		'CA' => 'California',
		'CO' => 'Colorado',
		'CT' => 'Connecticut',
		'DE' => 'Delaware',
		'FL' => 'Florida',
		'GA' => 'Georgia',
		'HI' => 'Hawaii',
		'ID' => 'Idaho',
		'IL' => 'Illinois',
		'IN' => 'Indiana',
		'IA' => 'Iowa',
		'KS' => 'Kansas',
		'KY' => 'Kentucky',
		'LA' => 'Louisiana',
		'ME' => 'Maine',
		'MD' => 'Maryland',
		'MA' => 'Massachusetts',
		'MI' => 'Michigan',
		'MN' => 'Minnesota',
		'MS' => 'Mississippi',
		'MO' => 'Missouri',
		'MT' => 'Montana',
		'NE' => 'Nebraska',
		'NV' => 'Nevada',
		'NH' => 'New Hampshire',
		'NJ' => 'New Jersey',
		'NM' => 'New Mexico',
		'NY' => 'New York',
		'NC' => 'North Carolina',
		'ND' => 'North Dakota',
		'OH' => 'Ohio',
		'OK' => 'Oklahoma',
		'OR' => 'Oregon',
		'PA' => 'Pennsylvania',
		'RI' => 'Rhode Island',
		'SC' => 'South Carolina',
		'SD' => 'South Dakota',
		'TN' => 'Tennessee',
		'TX' => 'Texas',
		'UT' => 'Utah',
		'VT' => 'Vermont',
		'VA' => 'Virginia',
		'WA' => 'Washington',
		'WV' => 'West Virginia',
		'WI' => 'Wisconsin',
		'WY' => 'Wyoming',
		'DC' => 'District of Columbia',
		'PR' => 'Puerto Rico',
		'VI' => 'U.S. Virgin Islands',
		'GU' => 'Guam',
		'AS' => 'American Samoa',
		'MP' => 'Northern Mariana Islands',
	);

	public static function register() {
		self::register_venue_taxonomy();
		add_filter( 'datamachine_term_merge_blockers', array( self::class, 'block_generic_merge' ), 10, 2 );

		self::init_admin_hooks();
	}

	/** Venues require the events-specific merge workflow. */
	public static function block_generic_merge( array $blockers, \WP_Term $source ): array {
		if ( 'venue' === $source->taxonomy ) {
			$blockers[] = array(
				'code'    => 'venue_merge_required',
				'message' => __( 'Use wp data-machine-events check merge-duplicate-venues for duplicate venues, or merge-venue-as-room for rooms.', 'data-machine-events' ),
			);
		}
		return $blockers;
	}

	private static function register_venue_taxonomy() {
		if ( taxonomy_exists( 'venue' ) ) {
			register_taxonomy_for_object_type( 'venue', Event_Post_Type::POST_TYPE );
		} else {
			register_taxonomy(
				'venue',
				array( 'post', Event_Post_Type::POST_TYPE ),
				array(
					'hierarchical'      => false,
					'labels'            => array(
						'name'          => _x( 'Venues', 'taxonomy general name', 'data-machine-events' ),
						'singular_name' => _x( 'Venue', 'taxonomy singular name', 'data-machine-events' ),
						'search_items'  => __( 'Search Venues', 'data-machine-events' ),
						'all_items'     => __( 'All Venues', 'data-machine-events' ),
						'edit_item'     => __( 'Edit Venue', 'data-machine-events' ),
						'update_item'   => __( 'Update Venue', 'data-machine-events' ),
						'add_new_item'  => __( 'Add New Venue', 'data-machine-events' ),
						'new_item_name' => __( 'New Venue Name', 'data-machine-events' ),
						'menu_name'     => __( 'Venues', 'data-machine-events' ),
					),
					'show_ui'           => true,
					'show_admin_column' => true,
					'query_var'         => true,
					'rewrite'           => array( 'slug' => 'venue' ),
					'show_in_rest'      => true,
				)
			);
		}

		register_taxonomy_for_object_type( 'venue', Event_Post_Type::POST_TYPE );

		register_term_meta(
			'venue',
			self::TIER_META_KEY,
			array(
				'type'              => 'string',
				'single'            => true,
				'description'       => 'Closed-vocabulary venue tier slug. Empty string = unclassified.',
				'sanitize_callback' => array( __CLASS__, 'sanitize_venue_tier_meta_value' ),
				'show_in_rest'      => false,
			)
		);

		self::register_public_location_meta();
	}

	/**
	 * Expose venue city and state on the core `wp/v2/venue` REST route.
	 *
	 * Both are public on every venue page. Exposing them read-only lets a
	 * client that searches venues by name (`wp/v2/venue?search=`) tell
	 * same-named venues in different cities apart. The keys stay protected
	 * (leading underscore), so the core meta REST handler refuses writes
	 * through this route; venue data is still written only through
	 * find_or_create_venue() and the venue admin screens.
	 */
	private static function register_public_location_meta(): void {
		foreach ( array( 'city', 'state' ) as $field ) {
			register_term_meta(
				'venue',
				self::$meta_fields[ $field ],
				array(
					'type'         => 'string',
					'single'       => true,
					'description'  => 'Venue ' . $field . ' (read-only in REST).',
					'show_in_rest' => true,
				)
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * Venue tier vocabulary (#786)
	 * ------------------------------------------------------------------ */

	/**
	 * The default venue tier vocabulary, slug => label.
	 *
	 * @return array<string,string>
	 */
	public static function default_venue_tier_vocabulary(): array {
		return self::DEFAULT_TIER_VOCABULARY;
	}

	/**
	 * Resolve the active venue tier vocabulary.
	 *
	 * Mirrors the closed-vocabulary shape of Event_Type_Taxonomy::get_vocabulary()
	 * but tiers are term meta values, not taxonomy terms: there is no seeding
	 * and no AI assignment surface. An empty or malformed filtered vocabulary
	 * falls back to the defaults.
	 *
	 * @return array<string,string> Slug => label, deduped by slug.
	 */
	public static function get_venue_tier_vocabulary(): array {
		/**
		 * Filters the closed vocabulary backing the `_venue_tier` term meta.
		 *
		 * Accepted entry shapes:
		 *  - `'bar_gig' => 'Bar / restaurant gig'` (slug keyed to label)
		 *  - `array( 'slug' => 'bar_gig', 'label' => 'Bar / restaurant gig' )`
		 *    (optional string key provides the slug when `slug` is absent)
		 *
		 * @since 0.61.0
		 *
		 * @param mixed $vocabulary Default generic vocabulary, slug => label.
		 */
		$vocabulary = apply_filters( 'data_machine_events_venue_tier_vocabulary', self::default_venue_tier_vocabulary() );

		$normalized = self::normalize_venue_tier_vocabulary( is_array( $vocabulary ) ? $vocabulary : array() );

		return empty( $normalized ) ? self::normalize_venue_tier_vocabulary( self::DEFAULT_TIER_VOCABULARY ) : $normalized;
	}

	/**
	 * Coerce arbitrary vocabulary declarations into the canonical slug => label map.
	 *
	 * @param array $vocabulary Raw vocabulary declaration.
	 * @return array<string,string>
	 */
	private static function normalize_venue_tier_vocabulary( array $vocabulary ): array {
		$normalized = array();

		foreach ( $vocabulary as $key => $entry ) {
			if ( is_string( $entry ) ) {
				// Shape: 'slug' => 'Label'. A bare string with no string key
				// carries no slug and is malformed.
				if ( ! is_string( $key ) ) {
					continue;
				}
				$slug  = $key;
				$label = $entry;
			} elseif ( is_array( $entry ) ) {
				$slug  = (string) ( $entry['slug'] ?? ( is_string( $key ) ? $key : '' ) );
				$label = (string) ( $entry['label'] ?? '' );
			} else {
				continue;
			}

			$slug  = sanitize_key( $slug );
			$label = trim( $label );

			if ( '' === $slug || '' === $label || isset( $normalized[ $slug ] ) ) {
				continue;
			}

			$normalized[ $slug ] = $label;
		}

		return $normalized;
	}

	/**
	 * Resolve an arbitrary value to its canonical vocabulary slug.
	 *
	 * Matches on slug or label, case-insensitively. Unknown values resolve to
	 * an empty string (unclassified) rather than being passed through.
	 *
	 * @param mixed $value Candidate value.
	 * @return string Canonical slug, or '' when unresolved.
	 */
	public static function resolve_venue_tier( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$needle = strtolower( trim( (string) $value ) );
		if ( '' === $needle ) {
			return '';
		}

		foreach ( self::get_venue_tier_vocabulary() as $slug => $label ) {
			if ( $needle === strtolower( $slug ) || $needle === strtolower( $label ) ) {
				return $slug;
			}
		}

		return '';
	}

	/**
	 * Whether a value belongs to the active tier vocabulary.
	 *
	 * @param mixed $value Candidate value.
	 */
	public static function is_valid_venue_tier( $value ): bool {
		return '' !== self::resolve_venue_tier( $value );
	}

	/**
	 * Sanitize callback for the `_venue_tier` term meta registration.
	 *
	 * Values outside the resolved vocabulary are rejected to '' (unclassified
	 * is valid); known slugs or labels are normalized to the canonical slug.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_venue_tier_meta_value( $value ): string {
		return self::resolve_venue_tier( $value );
	}

	/**
	 * The resolved label for a tier slug, or '' when unknown.
	 *
	 * @param string $tier Tier slug.
	 */
	public static function get_venue_tier_label( string $tier ): string {
		return self::get_venue_tier_vocabulary()[ sanitize_key( $tier ) ] ?? '';
	}

	/**
	 * Venue term IDs whose `_venue_tier` meta matches a vocabulary slug.
	 *
	 * Query-side primitive for the calendar `venue_tier` filter dimension:
	 * the result feeds the existing venue tax_query path. Unknown or
	 * out-of-vocabulary tiers return an empty set so callers can fail closed.
	 *
	 * @param string $tier Tier slug.
	 * @return int[]
	 */
	public static function get_venue_term_ids_by_tier( string $tier ): array {
		$tier = sanitize_key( $tier );

		if ( '' === $tier || ! isset( self::get_venue_tier_vocabulary()[ $tier ] ) ) {
			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'               => 'venue',
				'hide_empty'             => false,
				'fields'                 => 'ids',
				'number'                 => 0,
				'orderby'                => 'none',
				'update_term_meta_cache' => false,
				'meta_query'             => array(
					array(
						'key'   => self::TIER_META_KEY,
						'value' => $tier,
					),
				),
			)
		);

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		return array_values( array_unique( array_map( 'absint', (array) $terms ) ) );
	}

	/**
	 * Find or create a venue with given name and metadata
	 *
	 * Matching cascade:
	 * 0. Address-in-name extraction (strips a trailing "street, city, ST zip"
	 *    blob baked into the name — common with AI-extracted venue strings —
	 *    and routes it into $venue_data BEFORE matching runs, so step 1 below
	 *    can resolve it against the canonical venue by address)
	 * 1. Address-based matching (normalized street + city comparison, qualified
	 *    by state/country when both the incoming and stored venue supply them)
	 * 2. Exact name match, qualified by supplied geographic evidence
	 * 3. "The" prefix toggle ("The Royal American" ↔ "Royal American"),
	 *    qualified by supplied geographic evidence
	 * 4. Normalized name matching (strips punctuation, dashes, case, articles),
	 *    qualified by supplied geographic evidence
	 *    Catches: "Saturn - Birmingham" = "Saturn Birmingham",
	 *             "Reggie's Rock Club" = "Reggies Rock Club",
	 *             "RADIO/EAST" = "Radio East"
	 * 4b. Core/variant name matching in the same city (#3965), run only when
	 *    no exact, article-toggle, or normalized candidate exists. When the
	 *    incoming side has no street address, listing-style name variants
	 *    count: "Iron Horse Music Hall" = "The Iron Horse", "Paradise Rock
	 *    Club" = "Paradise Rock Club presented by Citizens", "Rockwell" =
	 *    "Rockwell - MA". Several same-city variants are ambiguous.
	 * 5. Fuzzy name matching (edit distance ≤ 1–2, scaled for name length),
	 *    run only when no exact, article-toggle, or normalized candidate
	 *    exists, qualified by supplied geographic evidence (#921)
	 *    Catches: "Recoery Room Tavern" = "Recovery Room Tavern" when both
	 *             sit in the same city — the typo tier from public form
	 *             submissions and AI/flyer extraction. A near match in a
	 *             different location stays a conflict and still creates a
	 *             distinct term; several near matches stay ambiguous and
	 *             are logged.
	 *
	 * Conflict outcome (#806): when name candidates exist but every one is
	 * rejected by supplied geography, that is a different venue, not an
	 * ambiguity — a new term is created with a disambiguated slug when the
	 * incoming side carries a street address with a house number or a city.
	 * Without distinguishing geography the event stays venue-less and the
	 * rejection is logged at error level.
	 *
	 * @param string $venue_name Venue name
	 * @param array $venue_data Venue metadata (address, city, state, etc.)
	 * @param array $log_context Optional log context (e.g. post_id) merged into the conflict/ambiguity log entries.
	 * @return array Array with keys: term_id, was_created, and match_status; a match also carries matched_via and room (a room qualifier derived from a same-address match, #4292).
	 */
	public static function find_or_create_venue( $venue_name, $venue_data = array(), array $log_context = array() ) {
		// Venue tier is human/CLI-owned classification (#786). Every AI and
		// scraper-driven venue write funnels through this method, so the tier
		// key is stripped unconditionally before matching or merging. Human
		// writes go through the admin term screen or update_venue_meta().
		unset( $venue_data['tier'] );

		// Venue timezone is a function of venue location (#897). An import's
		// timezone describes the event datetime, not the venue, so it is never
		// merged as venue data. It survives only as a last-resort hint for a
		// venue whose location cannot resolve a zone.
		$timezone_hint = trim( (string) ( $venue_data['timezone'] ?? '' ) );
		unset( $venue_data['timezone'] );

		// Strip a trailing address blob baked into the venue name (AI
		// extraction sometimes returns "Venue Name, street, city, ST zip"
		// as a single string). Must run first: it both cleans the name used
		// for matching/creation below AND fills $venue_data so the
		// address-based match immediately below can use it. See #433.
		$extracted_address = self::extract_address_from_name( $venue_name );
		if ( ! empty( $extracted_address ) ) {
			$venue_name = $extracted_address['name'];
			foreach ( array( 'address', 'city', 'state', 'zip' ) as $field ) {
				if ( ! empty( $extracted_address[ $field ] ) && empty( $venue_data[ $field ] ) ) {
					$venue_data[ $field ] = $extracted_address[ $field ];
				}
			}
		}

		// "Los Angeles, CA" is a city plus its state (#4421). Split it before
		// matching and before persisting so _venue_city never stores the suffix.
		$venue_data = self::split_venue_data_city_state( $venue_data );

		$identity   = self::resolve_venue_identity( $venue_name, $venue_data );
		$venue_name = $identity['venue_name'];
		unset( $venue_data[ self::UNVERIFIED_FIELDS_KEY ] );

		if ( $identity['term'] ) {
			$term_id = $identity['term_id'];

			// A source alias means this source's venue data is known to be
			// wrong for the canonical term (#878); fill-empty merging would
			// put the source's bad values back into fields an editor cleared.
			if ( 'source_alias' !== $identity['matched_via'] ) {
				if ( ! empty( $venue_data ) ) {
					self::smart_merge_venue_meta( $term_id, $venue_data );
				}
				self::settle_import_timezone( (int) $term_id, $timezone_hint );
			}

			return array(
				'term_id'      => $term_id,
				'was_created'  => false,
				'match_status' => 'matched',
				'matched_via'  => $identity['matched_via'],
				'room'         => (string) ( $identity['room'] ?? '' ),
			);
		}

		if ( 'ambiguous' === $identity['match_status'] ) {
			// A published event left without its venue term is an error
			// condition (#803), so this is retained at error level with the
			// caller-supplied context (post_id when available).
			do_action(
				'datamachine_log',
				'error',
				'Venue name match rejected due to ambiguous geographic evidence',
				array_merge(
					array(
						'venue_name' => $venue_name,
						'venue_data' => $venue_data,
					),
					$log_context
				)
			);

			return array(
				'term_id'      => null,
				'was_created'  => false,
				'match_status' => 'ambiguous',
			);
		}

		if ( 'conflict' === $identity['match_status'] ) {
			$created = self::create_venue_on_geographic_conflict( $venue_name, $venue_data, $identity, $log_context );
			if ( ! empty( $created['term_id'] ) ) {
				self::settle_import_timezone( (int) $created['term_id'], $timezone_hint );
			}
			return $created;
		}

		// Create new venue
		$result = wp_insert_term( $venue_name, 'venue' );

		if ( is_wp_error( $result ) ) {
			do_action(
				'datamachine_log',
				'error',
				'Failed to create venue term',
				array(
					'venue_name' => $venue_name,
					'error'      => $result->get_error_message(),
				)
			);
			return array(
				'term_id'      => null,
				'was_created'  => false,
				'match_status' => 'error',
			);
		}

		$term_id = $result['term_id'];

		// Update all metadata for new venue
		self::update_venue_meta( $term_id, $venue_data );
		self::settle_import_timezone( (int) $term_id, $timezone_hint );

		return array(
			'term_id'      => $term_id,
			'was_created'  => true,
			'match_status' => 'created',
		);
	}

	/**
	 * Create a distinct venue term after a geographic conflict (#806).
	 *
	 * Same name + different place is a different venue, so when the incoming
	 * side carries enough geography to be a distinct place — a street address
	 * with a house number or a city — a new term is created with a
	 * disambiguated slug ("the-foundry-cleveland", or "-2" without a city) and
	 * the incoming geography. Without distinguishing geography nothing can be
	 * justified, so the previous behaviour stands: no term, error log.
	 *
	 * @param string               $venue_name  Cleaned venue name.
	 * @param array                $venue_data  Incoming venue metadata.
	 * @param array<string, mixed> $identity    Result of resolve_venue_identity().
	 * @param array                $log_context Caller log context (e.g. post_id).
	 * @return array Array with keys: term_id, was_created, and match_status.
	 */
	private static function create_venue_on_geographic_conflict( string $venue_name, array $venue_data, array $identity, array $log_context ): array {
		$city            = trim( (string) ( $venue_data['city'] ?? '' ) );
		$has_street      = self::address_has_street_component( (string) ( $venue_data['address'] ?? '' ) );
		$conflicting_ids = is_array( $identity['conflicting_term_ids'] ?? null ) ? $identity['conflicting_term_ids'] : array();

		if ( ! $has_street && '' === $city ) {
			do_action(
				'datamachine_log',
				'error',
				'Venue conflict detected but incoming geography cannot distinguish a new venue',
				array_merge(
					array(
						'venue_name'           => $venue_name,
						'venue_data'           => $venue_data,
						'conflicting_term_ids' => $conflicting_ids,
					),
					$log_context
				)
			);

			return array(
				'term_id'      => null,
				'was_created'  => false,
				'match_status' => 'conflict',
			);
		}

		$term_id = self::insert_venue_term_with_slug( $venue_name, $city );

		if ( null === $term_id ) {
			do_action(
				'datamachine_log',
				'error',
				'Failed to create distinct venue term after geographic conflict',
				array_merge(
					array(
						'venue_name'           => $venue_name,
						'conflicting_term_ids' => $conflicting_ids,
					),
					$log_context
				)
			);

			return array(
				'term_id'      => null,
				'was_created'  => false,
				'match_status' => 'error',
			);
		}

		self::update_venue_meta( $term_id, $venue_data );

		do_action(
			'datamachine_log',
			'info',
			'Distinct venue term created after geographic conflict',
			array_merge(
				array(
					'venue_name'           => $venue_name,
					'new_term_id'          => $term_id,
					'conflicting_term_ids' => $conflicting_ids,
				),
				$log_context
			)
		);

		return array(
			'term_id'      => $term_id,
			'was_created'  => true,
			'match_status' => 'created',
		);
	}

	/**
	 * Insert a venue term under the first available disambiguated slug (#806).
	 *
	 * The venue name already belongs to an existing term, so core's
	 * name-existence guard would refuse a plain insert; supplying an unused
	 * slug lets wp_insert_term create the distinct term.
	 *
	 * @param string $venue_name Venue name.
	 * @param string $city       Incoming city for slug disambiguation, may be empty.
	 * @return int|null New term ID, or null when insertion failed.
	 */
	private static function insert_venue_term_with_slug( string $venue_name, string $city ): ?int {
		foreach ( self::conflict_slug_candidates( $venue_name, $city ) as $slug ) {
			$result = wp_insert_term( $venue_name, 'venue', array( 'slug' => $slug ) );

			if ( ! is_wp_error( $result ) ) {
				return (int) $result['term_id'];
			}

			if ( 'term_exists' !== $result->get_error_code() ) {
				return null;
			}
		}

		return null;
	}

	/**
	 * Build ordered slug candidates for a conflict-created venue (#806).
	 *
	 * The sanitized city is appended when present ("the-foundry-cleveland");
	 * otherwise numeric suffixes disambiguate ("the-foundry-2", "-3"). Only
	 * slugs unused in the venue taxonomy are returned.
	 *
	 * @param string $venue_name Cleaned venue name.
	 * @param string $city       Incoming city, may be empty.
	 * @return string[]
	 */
	private static function conflict_slug_candidates( string $venue_name, string $city ): array {
		$base = sanitize_title( $venue_name );

		if ( '' === $base ) {
			return array();
		}

		$candidates = array();

		if ( '' !== $city ) {
			$city_slug    = sanitize_title( $city );
			$candidates[] = '' !== $city_slug ? $base . '-' . $city_slug : $base . '-2';
		}

		for ( $i = 2; $i <= 20; ++$i ) {
			$candidates[] = $base . '-' . $i;
		}

		$available = array();
		foreach ( $candidates as $candidate ) {
			if ( ! get_term_by( 'slug', $candidate, 'venue' ) ) {
				$available[] = $candidate;
			}
		}

		return $available;
	}

	/**
	 * Resolve an existing venue without creating a term or merging metadata.
	 *
	 * This exposes the same address-first and geographically qualified name
	 * rules to duplicate detection without introducing a separate identity
	 * service or mutating the venue taxonomy during a read.
	 *
	 * @param string $venue_name Venue name.
	 * @param array  $venue_data Venue metadata.
	 * Curated source aliases (#878) are checked first: an editor has declared
	 * that this source's venue is a specific term, so neither the source's
	 * address nor its name gets a vote. A name that is really the non-US
	 * street address of one venue is checked next (`street_name`).
	 * `matched_via` reports which rule produced a match (`source_alias`,
	 * `street_name`, `address`, `proximity`, or `name`; '' otherwise)
	 * while `match_status` keeps its existing values for callers.
	 *
	 * An address match also carries `room`: the qualifier the incoming name
	 * adds to the matched term's name ('' when none, #4292).
	 *
	 * @return array{term: \WP_Term|null, term_id: int|null, match_status: string, matched_via: string, conflicting_term_ids: int[], venue_name: string, room?: string}
	 */
	public static function resolve_venue_identity( string $venue_name, array $venue_data = array() ): array {
		$venue_name        = EventTermContributions::parseVenueName( $venue_name, $venue_data )['venue'];
		$extracted_address = self::extract_address_from_name( $venue_name );
		if ( ! empty( $extracted_address ) ) {
			$venue_name = $extracted_address['name'];
			foreach ( array( 'address', 'city', 'state', 'zip' ) as $field ) {
				if ( ! empty( $extracted_address[ $field ] ) && empty( $venue_data[ $field ] ) ) {
					$venue_data[ $field ] = $extracted_address[ $field ];
				}
			}
		}
		$venue_data = self::split_venue_data_city_state( $venue_data );

		$alias_match = VenueSourceAliases::resolve( $venue_name, $venue_data );
		if ( $alias_match ) {
			return array(
				'term'                 => $alias_match,
				'term_id'              => (int) $alias_match->term_id,
				'match_status'         => 'matched',
				'matched_via'          => 'source_alias',
				'conflicting_term_ids' => array(),
				'venue_name'           => $alias_match->name,
			);
		}

		$street_match = VenueStreetName::find_venue( $venue_name, $venue_data );
		if ( $street_match ) {
			return array(
				'term'                 => $street_match,
				'term_id'              => (int) $street_match->term_id,
				'match_status'         => 'matched',
				'matched_via'          => 'street_name',
				'conflicting_term_ids' => array(),
				'venue_name'           => $street_match->name,
			);
		}

		$address_match = self::find_venue_by_address(
			self::is_unverified_field( $venue_data, 'address' ) ? '' : ( $venue_data['address'] ?? '' ),
			$venue_data['city'] ?? '',
			$venue_data['state'] ?? '',
			$venue_data['country'] ?? '',
			self::is_unverified_field( $venue_data, 'zip' ) ? '' : ( $venue_data['zip'] ?? '' ),
			$venue_name
		);

		if ( $address_match ) {
			$term = get_term( $address_match, 'venue' );
			if ( $term instanceof \WP_Term ) {
				// Same street address + city is one physical venue: a distinct
				// qualifier in the incoming name ("Outdoors", "Upstairs") names
				// a room of it, not another venue (#4292).
				return array(
					'term'                 => $term,
					'term_id'              => (int) $term->term_id,
					'match_status'         => 'matched',
					'matched_via'          => 'address',
					'conflicting_term_ids' => array(),
					'venue_name'           => $venue_name,
					'room'                 => self::derive_room_qualifier(
						$venue_name,
						$term->name,
						(string) ( $venue_data['state'] ?? '' ),
						(string) ( $venue_data['city'] ?? '' )
					),
				);
			}
		}

		$geo_match = self::find_venue_by_proximity( $venue_data );
		if ( $geo_match ) {
			return array(
				'term'                 => $geo_match,
				'term_id'              => (int) $geo_match->term_id,
				'match_status'         => 'matched',
				'matched_via'          => 'proximity',
				'conflicting_term_ids' => array(),
				'venue_name'           => $venue_name,
			);
		}

		$venue_name = apply_filters( 'data_machine_events_normalize_venue_name', $venue_name );
		$name_match = self::find_venue_by_qualified_name( $venue_name, $venue_data );
		$term       = $name_match['term'];

		$match_status = 'no_match';
		if ( $name_match['ambiguous'] ) {
			$match_status = 'ambiguous';
		} elseif ( $name_match['conflict'] ) {
			$match_status = 'conflict';
		} elseif ( $term ) {
			$match_status = 'matched';
		}

		return array(
			'term'                 => $term,
			'term_id'              => $term ? (int) $term->term_id : null,
			'match_status'         => $match_status,
			'matched_via'          => $term ? (string) ( $name_match['matched_via'] ?? 'name' ) : '',
			'conflicting_term_ids' => $name_match['conflicting_term_ids'],
			'venue_name'           => $venue_name,
		);
	}

	/**
	 * Resolve name variants without crossing conflicting geographic evidence.
	 *
	 * Exact, article-toggle, and normalized matches retain their precedence. A
	 * tier with one compatible candidate wins; multiple compatible candidates
	 * are ambiguous (#803). A tier whose candidates are all rejected by
	 * supplied geography is a conflict, not an ambiguity — same name, different
	 * place is a different venue (#806). Conflicting tiers fall through to
	 * later tiers; when every tier is exhausted the rejected candidate term
	 * ids travel with the conflict result for logging and reporting.
	 *
	 * A fuzzy typo tier (#921) runs only when no earlier tier produced any
	 * candidate at all: an exact name that conflicts geographically is a
	 * distinct venue and must never be redirected to a similarly named one.
	 *
	 * @param string $venue_name Venue name to resolve.
	 * @param array  $venue_data Incoming venue metadata.
	 * @return array{term: \WP_Term|null, ambiguous: bool, conflict: bool, conflicting_term_ids: int[], matched_via?: string}
	 */
	private static function find_venue_by_qualified_name( string $venue_name, array $venue_data ): array {
		$no_match = array(
			'term'                 => null,
			'ambiguous'            => false,
			'conflict'             => false,
			'conflicting_term_ids' => array(),
		);

		$venues = get_terms(
			array(
				'taxonomy'   => 'venue',
				'hide_empty' => false,
				'number'     => 0,
			)
		);

		if ( is_wp_error( $venues ) || empty( $venues ) ) {
			return $no_match;
		}

		$alt_name           = 0 === stripos( $venue_name, 'The ' ) ? substr( $venue_name, 4 ) : 'The ' . $venue_name;
		$normalized_name    = self::normalize_venue_name_for_matching( $venue_name );
		$normalized_by_term = array();
		foreach ( $venues as $venue ) {
			$normalized_by_term[ (int) $venue->term_id ] = self::normalize_venue_name_for_matching( $venue->name );
		}
		$normalized_candidates = strlen( $normalized_name ) < 3
			? array()
			: array_filter(
				$venues,
				static fn( $venue ) => $normalized_name === $normalized_by_term[ (int) $venue->term_id ]
			);
		$tiers                 = array(
			array_filter(
				$venues,
				static fn( $venue ) => 0 === strcasecmp( trim( $venue->name ), trim( $venue_name ) )
			),
			array_filter(
				$venues,
				static fn( $venue ) => 0 === strcasecmp( trim( $venue->name ), trim( $alt_name ) )
			),
			$normalized_candidates,
		);
		$had_candidates        = false;
		$conflicting_term_ids  = array();

		foreach ( $tiers as $candidates ) {
			if ( empty( $candidates ) ) {
				continue;
			}

			$had_candidates = true;
			$compatible     = array();
			$conflicting    = array();

			foreach ( $candidates as $venue ) {
				// The name already matches, so differently formatted addresses
				// only conflict on a different house number (#4292). The same
				// pin or the same street + postal code is the same building, so
				// city labels never split it (#4421).
				if ( ! self::has_same_place_evidence( (int) $venue->term_id, $venue_data )
					&& self::has_geographic_conflict( (int) $venue->term_id, $venue_data, true ) ) {
					$conflicting[] = $venue;
				} else {
					$compatible[] = $venue;
				}
			}

			foreach ( $conflicting as $venue ) {
				$conflicting_term_ids[] = (int) $venue->term_id;
			}

			if ( 1 === count( $compatible ) ) {
				return array(
					'term'                 => $compatible[0],
					'ambiguous'            => false,
					'conflict'             => false,
					'conflicting_term_ids' => array(),
				);
			}

			if ( count( $compatible ) > 1 ) {
				$ranked = self::select_by_location_evidence( $venue_name, $compatible, $venue_data );
				if ( $ranked ) {
					return array(
						'term'                 => $ranked,
						'ambiguous'            => false,
						'conflict'             => false,
						'conflicting_term_ids' => array(),
						'matched_via'          => 'evidence_ranked',
					);
				}

				return array(
					'term'                 => null,
					'ambiguous'            => true,
					'conflict'             => false,
					'conflicting_term_ids' => array(),
				);
			}
		}

		if ( ! $had_candidates ) {
			$core_match = self::resolve_core_name_tier( $venue_name, $venues, $venue_data, $normalized_by_term );
			if ( $core_match['term'] || $core_match['ambiguous'] ) {
				return $core_match;
			}

			return self::resolve_fuzzy_name_tier( $venue_name, $normalized_name, $venues, $normalized_by_term, $venue_data );
		}

		// Every same-name candidate sits elsewhere, but the venue may still be
		// a same-city term named with a qualifier ("Off the Rails" in Boston
		// is "Off The Rails Boston", not the Worcester "Off the Rails"). The
		// core tier requires positive same-city evidence and never guesses
		// between several candidates, so it cannot cross into the conflicting
		// place (#4292). The fuzzy typo tier stays closed here.
		$core_match = self::resolve_core_name_tier( $venue_name, $venues, $venue_data, $normalized_by_term );
		if ( $core_match['term'] ) {
			return $core_match;
		}

		// Candidates existed but every compatible one was rejected by the
		// supplied geography — a distinct venue, not an ambiguity (#806).
		return array(
			'term'                 => null,
			'ambiguous'            => false,
			'conflict'             => true,
			'conflicting_term_ids' => array_values( array_unique( $conflicting_term_ids ) ),
		);
	}

	/**
	 * Core-name tier: same venue named with or without a source qualifier.
	 *
	 * Ticketing sources append the state to venue names ("The Catalyst-CA",
	 * "The Urban Lounge-UT") while artist tour pages add a generic word ("The
	 * Catalyst Club"). Neither is a typo, so the fuzzy tier misses them and a
	 * second venue term splits the venue's events. This tier compares names
	 * with a trailing state code (only when it equals the venue's own state)
	 * and a trailing "club"/"nightclub" removed. It also accepts the complete
	 * stored name followed by an explicit "at", "@", or dash place qualifier.
	 *
	 * Like the fuzzy tier it runs only when no exact, article-toggle, or
	 * normalized candidate exists, and a candidate needs positive location
	 * evidence (same non-empty city or street). One compatible candidate is a
	 * match; several are ambiguous.
	 *
	 * Address-less listings (#3965): multi-venue listing pages give only a
	 * venue name plus "City, ST", and their names are routinely variants of
	 * the venue's own name ("Iron Horse Music Hall" for "The Iron Horse",
	 * "Paradise Rock Club" for "Paradise Rock Club presented by Citizens").
	 * When the incoming side carries no street address, venue_names_are_variants()
	 * also qualifies a candidate. The same positive-city requirement and the
	 * same ambiguity rule apply, so a variant never crosses cities and two
	 * same-city variants never get a guess.
	 *
	 * @param string               $venue_name         Venue name as supplied.
	 * @param \WP_Term[]           $venues             All venue terms.
	 * @param array<string, mixed> $venue_data         Incoming venue metadata.
	 * @param array<int, string>   $normalized_by_term Normalized venue names keyed by term ID.
	 * @return array{term: \WP_Term|null, ambiguous: bool, conflict: bool, conflicting_term_ids: int[], matched_via?: string}
	 */
	private static function resolve_core_name_tier( string $venue_name, array $venues, array $venue_data, array $normalized_by_term = array() ): array {
		$no_match = array(
			'term'                 => null,
			'ambiguous'            => false,
			'conflict'             => false,
			'conflicting_term_ids' => array(),
		);

		$incoming_state = (string) ( $venue_data['state'] ?? '' );
		$incoming       = self::core_venue_name( $venue_name, $incoming_state );
		if ( strlen( $incoming ) < self::FUZZY_NAME_MIN_LENGTH ) {
			return $no_match;
		}

		// Name variants are only trusted when no street address can speak for
		// the venue; an addressed listing keeps the stricter rules above.
		$incoming_address = self::is_unverified_field( $venue_data, 'address' ) ? '' : (string) ( $venue_data['address'] ?? '' );
		$allow_variants   = ! self::address_has_street_component( $incoming_address )
			&& '' !== trim( (string) ( $venue_data['city'] ?? '' ) );
		$incoming_tokens  = $allow_variants ? array_filter( explode( ' ', self::normalize_venue_name_for_matching( $venue_name ) ) ) : array();

		$compatible  = array();
		$via_variant = array();
		foreach ( $venues as $venue ) {
			$state      = (string) get_term_meta( (int) $venue->term_id, self::$meta_fields['state'], true );
			$core_match = self::core_venue_name( $venue->name, $state ) === $incoming
				|| \DataMachineEvents\Utilities\EventIdentifierGenerator::hasLeadingVenueName( $venue_name, $venue->name );
			$is_variant = false;
			if ( ! $core_match && $allow_variants ) {
				// Cheap shared-word prefilter before the regex-heavy comparison:
				// the venue taxonomy holds tens of thousands of terms. Substring,
				// not whole-word, so glued names ("roadrunnerboston") pass.
				$existing_normalized = $normalized_by_term[ (int) $venue->term_id ] ?? self::normalize_venue_name_for_matching( $venue->name );
				$shares_word         = false;
				foreach ( $incoming_tokens as $token ) {
					if ( strlen( $token ) >= 4 && str_contains( $existing_normalized, $token ) ) {
						$shares_word = true;
						break;
					}
				}
				$is_variant = $shares_word && self::venue_names_are_variants(
					$venue_name,
					$venue->name,
					$incoming_state,
					$state,
					(string) $venue_data['city'],
					(string) get_term_meta( (int) $venue->term_id, self::$meta_fields['city'], true )
				);
			}
			if ( ! $core_match && ! $is_variant ) {
				continue;
			}
			if ( self::has_geographic_conflict( (int) $venue->term_id, $venue_data ) ) {
				continue;
			}
			if ( self::has_positive_location_evidence( (int) $venue->term_id, $venue_data ) ) {
				$compatible[] = $venue;
				if ( $is_variant ) {
					$via_variant[ (int) $venue->term_id ] = true;
				}
			}
		}

		// Variants are advisory: core-name candidates keep their original
		// semantics, and a variant only resolves when it is the single candidate.
		// Several same-city variants (rooms of one venue, e.g. "Middle East -
		// Upstairs" and "- Downstairs") fall through to term creation as before
		// rather than reporting ambiguity, which would leave the event venue-less.
		$core_compatible = array_values(
			array_filter(
				$compatible,
				static fn( $venue ) => ! isset( $via_variant[ (int) $venue->term_id ] )
			)
		);
		$same_key        = ! $core_compatible && count( $compatible ) > 1
			? self::single_same_variant_key( $venue_name, $compatible, $venue_data )
			: null;
		if ( $core_compatible ) {
			$compatible = $core_compatible;
		} elseif ( null !== $same_key ) {
			// One candidate shares the incoming name's full variant key ("The
			// Middle East" = "Middle East Restaurant and Club") while the others
			// only extend it ("Middle East - Upstairs"): the exact key is not a
			// guess (#4292). Two exact-key candidates still fall through below.
			$compatible = array( $same_key );
		} elseif ( count( $compatible ) > 1 ) {
			do_action(
				'datamachine_log',
				'info',
				'Venue name variants matched several same-city venues; not guessing',
				array(
					'input_name' => $venue_name,
					'candidates' => array_map( static fn( $venue ) => (int) $venue->term_id, $compatible ),
				)
			);
			return $no_match;
		}

		if ( 1 === count( $compatible ) ) {
			$variant = isset( $via_variant[ (int) $compatible[0]->term_id ] );
			do_action(
				'datamachine_log',
				'info',
				$variant ? 'Venue matched via same-city name variant' : 'Venue matched via core name match',
				array(
					'input_name'   => $venue_name,
					'matched_name' => $compatible[0]->name,
					'matched_id'   => (int) $compatible[0]->term_id,
				)
			);

			$no_match['term'] = $compatible[0];
			if ( $variant ) {
				$no_match['matched_via'] = 'name_variant';
			}
			return $no_match;
		}

		if ( count( $compatible ) > 1 ) {
			$ranked = self::select_by_location_evidence( $venue_name, $compatible, $venue_data );
			if ( $ranked ) {
				$no_match['term']        = $ranked;
				$no_match['matched_via'] = 'evidence_ranked';
				return $no_match;
			}
		}

		$no_match['ambiguous'] = count( $compatible ) > 1;
		return $no_match;
	}

	/**
	 * The single candidate whose variant key equals the incoming name's (#4292).
	 *
	 * @param string               $venue_name Incoming venue name.
	 * @param \WP_Term[]           $candidates Candidate venue terms.
	 * @param array<string, mixed> $venue_data Incoming venue metadata.
	 * @return \WP_Term|null Null when zero or several candidates share the key.
	 */
	private static function single_same_variant_key( string $venue_name, array $candidates, array $venue_data ): ?\WP_Term {
		$incoming = self::venue_variant_key( $venue_name, (string) ( $venue_data['state'] ?? '' ), (string) ( $venue_data['city'] ?? '' ) );
		if ( strlen( $incoming ) < self::FUZZY_NAME_MIN_LENGTH ) {
			return null;
		}

		$same = array();
		foreach ( $candidates as $venue ) {
			$key = self::venue_variant_key(
				$venue->name,
				(string) get_term_meta( (int) $venue->term_id, self::$meta_fields['state'], true ),
				(string) get_term_meta( (int) $venue->term_id, self::$meta_fields['city'], true )
			);
			if ( $key === $incoming ) {
				$same[] = $venue;
			}
		}

		return 1 === count( $same ) ? $same[0] : null;
	}

	/**
	 * Choose one same-name candidate by location evidence (#4030).
	 *
	 * Several compatible same-name terms are no longer automatically
	 * ambiguous. Candidates carrying strong evidence (stored coordinates near
	 * the incoming coordinates, or the same street identity plus postal code)
	 * are preferred; a single such candidate wins. When the remaining
	 * candidates all sit at the same coordinates they are one venue split
	 * across terms, so the term with the most events wins. Anything else
	 * (different streets, no coordinate agreement) stays ambiguous.
	 *
	 * Without strong evidence, all compatible candidates are considered only
	 * when the incoming side carries no coordinates: incoming coordinates that
	 * agree with none of the candidates are not evidence for any of them.
	 *
	 * @param string               $venue_name Venue name as supplied (for logging).
	 * @param \WP_Term[]           $candidates Compatible same-name candidates.
	 * @param array<string, mixed> $venue_data Incoming venue metadata.
	 * @return \WP_Term|null Selected term, or null when still ambiguous.
	 */
	private static function select_by_location_evidence( string $venue_name, array $candidates, array $venue_data ): ?\WP_Term {
		$candidates = array_values( $candidates );
		$strong     = array_values(
			array_filter(
				$candidates,
				static fn( $venue ) => self::has_strong_location_evidence( (int) $venue->term_id, $venue_data )
			)
		);

		if ( $strong ) {
			$pool = $strong;
		} elseif ( null === self::incoming_coordinates( $venue_data ) ) {
			$pool = $candidates;
		} else {
			return null;
		}

		$reason = 'strong_evidence';
		if ( count( $pool ) > 1 ) {
			if ( ! self::candidates_share_coordinates( $pool ) ) {
				return null;
			}

			usort(
				$pool,
				static function ( $a, $b ) {
					$by_count = (int) $b->count <=> (int) $a->count;
					return 0 !== $by_count ? $by_count : (int) $a->term_id <=> (int) $b->term_id;
				}
			);
			$reason = 'shared_coordinates';
		}

		$selected = $pool[0];

		do_action(
			'datamachine_log',
			'info',
			'Venue matched via evidence-ranked selection among same-name candidates',
			array(
				'input_name'   => $venue_name,
				'matched_name' => $selected->name,
				'matched_id'   => (int) $selected->term_id,
				'matched_via'  => 'evidence_ranked',
				'reason'       => $reason,
				'candidates'   => array_map( static fn( $venue ) => (int) $venue->term_id, $candidates ),
			)
		);

		return $selected;
	}

	/**
	 * Whether every candidate's stored coordinates lie within the evidence
	 * radius of every other candidate's (#4030).
	 *
	 * @param \WP_Term[] $candidates Venue terms.
	 * @return bool False when any candidate lacks usable coordinates.
	 */
	private static function candidates_share_coordinates( array $candidates ): bool {
		$points = array();
		foreach ( $candidates as $venue ) {
			$point = self::parse_coordinates( (string) get_term_meta( (int) $venue->term_id, self::$meta_fields['coordinates'], true ) );
			if ( null === $point ) {
				return false;
			}
			$points[] = $point;
		}

		$total = count( $points );
		for ( $i = 0; $i < $total; $i++ ) {
			for ( $j = $i + 1; $j < $total; $j++ ) {
				if ( self::coordinate_distance_meters( $points[ $i ], $points[ $j ] ) > self::EVIDENCE_PROXIMITY_METERS ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Strong location evidence for a stored venue (#4030): stored coordinates
	 * within the evidence radius of the incoming coordinates, or the same
	 * street identity plus the same postal code.
	 *
	 * @param int                  $term_id    Stored venue term ID.
	 * @param array<string, mixed> $venue_data Incoming venue metadata.
	 * @return bool
	 */
	private static function has_strong_location_evidence( int $term_id, array $venue_data ): bool {
		return self::has_nearby_coordinates( $term_id, $venue_data )
			|| self::has_matching_street_and_postal_code( $term_id, $venue_data );
	}

	/**
	 * Whether a stored venue sits within the evidence radius of the incoming coordinates.
	 *
	 * @param int                  $term_id    Stored venue term ID.
	 * @param array<string, mixed> $venue_data Incoming venue metadata.
	 * @return bool
	 */
	private static function has_nearby_coordinates( int $term_id, array $venue_data ): bool {
		$point = self::incoming_coordinates( $venue_data );
		if ( null === $point ) {
			return false;
		}

		$stored = self::parse_coordinates( (string) get_term_meta( $term_id, self::$meta_fields['coordinates'], true ) );

		return null !== $stored && self::coordinate_distance_meters( $point, $stored ) <= self::EVIDENCE_PROXIMITY_METERS;
	}

	/**
	 * Verified incoming coordinates as a [lat, lng] pair.
	 *
	 * @param array<string, mixed> $venue_data Incoming venue metadata.
	 * @return float[]|null
	 */
	private static function incoming_coordinates( array $venue_data ): ?array {
		if ( self::is_unverified_field( $venue_data, 'coordinates' ) ) {
			return null;
		}

		return self::parse_coordinates( (string) ( $venue_data['coordinates'] ?? '' ) );
	}

	/**
	 * Parse a "lat,lng" string into a [lat, lng] pair.
	 *
	 * @param string $value Coordinate string.
	 * @return float[]|null Null when malformed or out of range.
	 */
	private static function parse_coordinates( string $value ): ?array {
		$parts = explode( ',', $value );
		if ( 2 !== count( $parts ) || ! is_numeric( trim( $parts[0] ) ) || ! is_numeric( trim( $parts[1] ) ) ) {
			return null;
		}
		$point = array_map( 'floatval', $parts );

		return abs( $point[0] ) <= 90 && abs( $point[1] ) <= 180 ? $point : null;
	}

	/**
	 * Haversine distance between two [lat, lng] pairs, in meters.
	 *
	 * @param float[] $a First point.
	 * @param float[] $b Second point.
	 * @return float
	 */
	private static function coordinate_distance_meters( array $a, array $b ): float {
		$h = sin( deg2rad( $a[0] - $b[0] ) / 2 ) ** 2
			+ cos( deg2rad( $a[0] ) ) * cos( deg2rad( $b[0] ) ) * sin( deg2rad( $a[1] - $b[1] ) / 2 ) ** 2;

		return 6371000 * 2 * asin( sqrt( min( 1, $h ) ) );
	}

	/**
	 * Listing-style venue identity key (#3965).
	 *
	 * Builds on core_venue_name() (accents, punctuation, apostrophes, a
	 * leading article, a matching "-XX" state suffix, a trailing "club") and
	 * additionally drops sponsor suffixes ("presented by Citizens"), a
	 * trailing parenthetical, a trailing "<city>" / "-<city>" when it is the
	 * venue's own city ("Roadrunner-Boston", "Off The Rails Boston"), and
	 * treats "&", "and", "/", ",", "@", and a standalone "at" as the same
	 * separator ("Crystal Ballroom at Somerville Theatre" = "Crystal
	 * Ballroom, Somerville Theatre"; "Corner/Bakery" = "Corner & Bakery").
	 * Trailing generic suffixes ("Music Venue", "Restaurant and Club",
	 * "Music Hall", "Club", "Bar", "Venue", "Live") are dropped only while
	 * the rest of the name stays distinctive (#4292).
	 *
	 * @param string $name  Venue name.
	 * @param string $state Venue state (code or name); '' disables the state strip.
	 * @param string $city  Venue city; '' disables the city-suffix strip.
	 * @return string Variant key, normalized for matching.
	 */
	public static function venue_variant_key( string $name, string $state = '', string $city = '' ): string {
		$text = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '/\s+(?:presented|powered|sponsored|hosted)\s+by\s+.*$/iu', '', $text );
		$text = (string) preg_replace( '/\s*\([^)]*\)\s*$/u', '', $text );
		$city = trim( $city );
		if ( '' !== $city ) {
			$without_city = trim( (string) preg_replace( '/(?:\s*[-\x{2013}\x{2014},]\s*|\s+)' . preg_quote( $city, '/' ) . '$/iu', '', $text ) );
			if ( strlen( self::normalize_venue_name_for_matching( $without_city ) ) >= self::FUZZY_NAME_MIN_LENGTH ) {
				$text = $without_city;
			}
		}
		// Separator punctuation becomes a word break before normalization,
		// which would otherwise glue "Corner/Bakery" into one token.
		$text = (string) preg_replace( '/\s*[\/&+,@]\s*/u', ' ', $text );
		$core = self::strip_generic_venue_suffix( self::core_venue_name( $text, $state ) );
		$core = (string) preg_replace( '/(?<=\s)(?:at|and)(?=\s)/', ' ', $core );

		return trim( (string) preg_replace( '/\s+/', ' ', $core ) );
	}

	/**
	 * Normalized trailing generic venue words (#4292).
	 *
	 * "restaurant and" covers "Restaurant and Club" after core_venue_name()
	 * has already removed the trailing "club".
	 */
	private const GENERIC_VENUE_SUFFIX_PATTERN = '(?:restaurant\s+and(?:\s+(?:night)?club)?|music\s+venue|music\s+hall|venue|bar|live|(?:night)?club)';

	/**
	 * Drop trailing generic venue words while the remaining name stays distinctive
	 * (at least two words and FUZZY_NAME_MIN_LENGTH characters).
	 *
	 * @param string $normalized Name normalized by core_venue_name().
	 * @return string
	 */
	private static function strip_generic_venue_suffix( string $normalized ): string {
		$normalized = trim( $normalized );
		for ( $i = 0; $i < 3; $i++ ) {
			$stripped = trim( (string) preg_replace( '/\s+' . self::GENERIC_VENUE_SUFFIX_PATTERN . '$/', '', $normalized ) );
			// Distinctive = still several words and long enough to match on:
			// "Museum Bar" keeps "bar", or it would equal any "the Museum".
			if ( $stripped === $normalized || strlen( $stripped ) < self::FUZZY_NAME_MIN_LENGTH || ! str_contains( $stripped, ' ' ) ) {
				break;
			}
			$normalized = $stripped;
		}

		return $normalized;
	}

	/**
	 * Whether a normalized phrase is only a generic venue word ("Music Venue").
	 *
	 * @param string $phrase Phrase to test.
	 * @return bool
	 */
	private static function is_generic_venue_phrase( string $phrase ): bool {
		$normalized = self::normalize_venue_name_for_matching( $phrase );

		return '' === $normalized || 1 === preg_match( '/^' . self::GENERIC_VENUE_SUFFIX_PATTERN . '$/', $normalized );
	}

	/**
	 * Derive the room qualifier an incoming venue name adds to an existing term (#4292).
	 *
	 * Same street address + city is one physical venue, so an incoming name
	 * that wraps the existing venue's name in a distinct qualifier ("Upstairs
	 * at the Palladium", "Off The Rails Outdoors") names a room of that venue.
	 * The existing name's variant key must appear as a contiguous word run in
	 * the incoming name; the remaining words, minus connectors ("at", "the",
	 * "and"), the venue's city or state, and generic venue words ("Music
	 * Venue"), are the room. Returns '' when no such qualifier exists.
	 *
	 * @param string $incoming_name Incoming venue name.
	 * @param string $term_name     Matched venue term name.
	 * @param string $state         Venue state ('' when unknown).
	 * @param string $city          Venue city ('' when unknown).
	 * @return string Room label in the incoming name's own spelling, or ''.
	 */
	public static function derive_room_qualifier( string $incoming_name, string $term_name, string $state = '', string $city = '' ): string {
		$fillers   = array( 'the', 'at', 'and' );
		$key_words = array_values( array_diff( array_filter( explode( ' ', self::venue_variant_key( $term_name, $state, $city ) ) ), $fillers ) );
		if ( empty( $key_words ) ) {
			return '';
		}

		$text  = html_entity_decode( $incoming_name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text  = (string) preg_replace( '/[\/&+,@()\-\x{2013}\x{2014}]+/u', ' ', $text );
		$words = array();
		$split = preg_split( '/\s+/u', trim( $text ) );
		foreach ( false === $split ? array() : $split as $word ) {
			$normalized = self::normalize_venue_name_for_matching( $word );
			if ( '' === $normalized || in_array( $normalized, $fillers, true ) ) {
				continue;
			}
			$words[] = array( $word, $normalized );
		}

		$count = count( $key_words );
		$total = count( $words );
		for ( $start = 0; $start + $count <= $total; $start++ ) {
			$run = array_map( static fn( $word ) => $word[1], array_slice( $words, $start, $count ) );
			if ( $run !== $key_words ) {
				continue;
			}

			$geo  = array_filter( array( self::normalize_venue_name_for_matching( $city ), self::normalize_venue_name_for_matching( $state ) ) );
			$rest = array();
			foreach ( array_merge( array_slice( $words, 0, $start ), array_slice( $words, $start + $count ) ) as $word ) {
				if ( ! in_array( $word[1], $geo, true ) ) {
					$rest[] = $word[0];
				}
			}
			// A room is a short qualifier; a long remainder is a different
			// name that happens to contain the venue's, not a room label.
			if ( count( $rest ) > self::ROOM_QUALIFIER_MAX_WORDS ) {
				return '';
			}
			$room = trim( implode( ' ', $rest ) );

			return self::is_generic_venue_phrase( $room ) ? '' : sanitize_text_field( $room );
		}

		return '';
	}

	/**
	 * Whether two venue names are listing-style variants of one venue (#3965).
	 *
	 * True when the variant keys are equal, when the shorter key (at least two
	 * words) is the leading part of the longer one ("Paradise Rock Club" /
	 * "Paradise Rock Club Boston"), or when a comma-separated part of one name
	 * equals the other name ("John F. Swope Theater, Capitol Center for the
	 * Arts" / "Capitol Center for the Arts"). Single-word prefixes never count,
	 * so "The Basement" and "The Basement East" stay distinct.
	 *
	 * This is a name-only comparison: callers must also require the same city.
	 *
	 * @param string $name_a  First venue name.
	 * @param string $name_b  Second venue name.
	 * @param string $state_a State of the first venue ('' when unknown).
	 * @param string $state_b State of the second venue ('' when unknown).
	 * @param string $city_a  City of the first venue ('' when unknown).
	 * @param string $city_b  City of the second venue ('' when unknown).
	 * @return bool
	 */
	public static function venue_names_are_variants( string $name_a, string $name_b, string $state_a = '', string $state_b = '', string $city_a = '', string $city_b = '' ): bool {
		$key_a = self::venue_variant_key( $name_a, $state_a, $city_a );
		$key_b = self::venue_variant_key( $name_b, $state_b, $city_b );
		if ( strlen( $key_a ) < self::FUZZY_NAME_MIN_LENGTH || strlen( $key_b ) < self::FUZZY_NAME_MIN_LENGTH ) {
			return false;
		}
		if ( $key_a === $key_b ) {
			return true;
		}

		$shorter = strlen( $key_a ) <= strlen( $key_b ) ? $key_a : $key_b;
		$longer  = strlen( $key_a ) <= strlen( $key_b ) ? $key_b : $key_a;
		if ( str_contains( $shorter, ' ' ) && str_starts_with( $longer, $shorter . ' ' ) ) {
			return true;
		}

		foreach ( array( array( $name_a, $state_a, $key_b, $city_a ), array( $name_b, $state_b, $key_a, $city_b ) ) as $pair ) {
			$parts = explode( ',', html_entity_decode( $pair[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( count( $parts ) < 2 ) {
				continue;
			}
			foreach ( $parts as $part ) {
				$part_key = self::venue_variant_key( $part, $pair[1], $pair[3] );
				if ( str_contains( $part_key, ' ' ) && $part_key === $pair[2] ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Normalized venue name without a source qualifier.
	 *
	 * Strips a trailing "-XX" / " - XX" state code when it equals $state,
	 * then a trailing "club" or "nightclub".
	 *
	 * @param string $name  Venue name.
	 * @param string $state Venue state (code or name); '' disables the state strip.
	 * @return string Core name, normalized for matching.
	 */
	public static function core_venue_name( string $name, string $state ): string {
		$name  = trim( $name );
		$state = trim( $state );
		if ( 2 === strlen( $state ) && preg_match( '/\s*-\s*([A-Za-z]{2})$/', $name, $m ) && 0 === strcasecmp( $m[1], $state ) ) {
			$name = (string) preg_replace( '/\s*-\s*[A-Za-z]{2}$/', '', $name );
		}

		$core = self::normalize_venue_name_for_matching( $name );

		return trim( (string) preg_replace( '/\s+(?:night)?club$/', '', $core ) );
	}

	/**
	 * Fuzzy typo tier: tolerate near-miss venue names in the same location (#921).
	 *
	 * A public form submission or AI extraction with a one- or two-character
	 * typo ("Recoery Room Tavern") previously created a second venue term and
	 * split a venue's events across two archives. When no exact, article-
	 * toggle, or normalized candidate exists, venues whose normalized name
	 * sits within a small, length-scaled edit distance of the incoming name
	 * become candidates.
	 *
	 * Unlike the exact tiers, a near-miss name is weak evidence on its own,
	 * so "no geographic conflict" is not enough: has_geographic_conflict()
	 * skips any field that is empty on either side, which would let a
	 * payload with no city match a near-named venue in any market. A fuzzy
	 * candidate is compatible only with positive location evidence: the same
	 * non-empty city, or the same street address. Candidates with neither
	 * are ignored. One compatible candidate is a match, several are
	 * ambiguous, and only-conflicting candidates are a geographic conflict;
	 * the same typo in a different city is still a different venue (#806).
	 *
	 * @param string               $venue_name         Venue name as supplied (for logging).
	 * @param string               $normalized_name    Normalized incoming name.
	 * @param \WP_Term[]           $venues             All venue terms.
	 * @param array<int, string>   $normalized_by_term Normalized venue names keyed by term ID.
	 * @param array<string, mixed> $venue_data         Incoming venue metadata.
	 * @return array{term: \WP_Term|null, ambiguous: bool, conflict: bool, conflicting_term_ids: int[]}
	 */
	private static function resolve_fuzzy_name_tier( string $venue_name, string $normalized_name, array $venues, array $normalized_by_term, array $venue_data ): array {
		$no_match = array(
			'term'                 => null,
			'ambiguous'            => false,
			'conflict'             => false,
			'conflicting_term_ids' => array(),
		);

		if ( strlen( $normalized_name ) < self::FUZZY_NAME_MIN_LENGTH ) {
			return $no_match;
		}

		$candidates = array();
		$distances  = array();

		$incoming_length = strlen( $normalized_name );

		foreach ( $venues as $venue ) {
			$normalized_existing = $normalized_by_term[ (int) $venue->term_id ] ?? self::normalize_venue_name_for_matching( $venue->name );
			$threshold           = self::fuzzy_name_distance_threshold( $normalized_name, $normalized_existing );

			// Edit distance is at least the length difference, so most of
			// the ~64k venue names are rejected without running levenshtein().
			if ( $threshold < 1 || abs( strlen( $normalized_existing ) - $incoming_length ) > $threshold ) {
				continue;
			}

			$distance = levenshtein( $normalized_name, $normalized_existing );

			// Distance 0 is the normalized tier's business; empty candidates
			// (levenshtein() returns -1 past 255 bytes) are never matches.
			if ( $distance < 1 || $distance > $threshold ) {
				continue;
			}

			$candidates[]                       = $venue;
			$distances[ (int) $venue->term_id ] = $distance;
		}

		if ( empty( $candidates ) ) {
			return $no_match;
		}

		$compatible  = array();
		$conflicting = array();

		foreach ( $candidates as $venue ) {
			if ( self::has_geographic_conflict( (int) $venue->term_id, $venue_data ) ) {
				$conflicting[] = $venue;
			} elseif ( self::has_positive_location_evidence( (int) $venue->term_id, $venue_data ) ) {
				$compatible[] = $venue;
			}
		}

		if ( empty( $compatible ) && empty( $conflicting ) ) {
			// Near names exist, but nothing places them in the same city.
			return $no_match;
		}

		if ( 1 === count( $compatible ) ) {
			$matched = $compatible[0];

			do_action(
				'datamachine_log',
				'info',
				'Venue matched via fuzzy name match',
				array(
					'input_name'    => $venue_name,
					'matched_name'  => $matched->name,
					'matched_id'    => (int) $matched->term_id,
					'edit_distance' => $distances[ (int) $matched->term_id ],
				)
			);

			return array(
				'term'                 => $matched,
				'ambiguous'            => false,
				'conflict'             => false,
				'conflicting_term_ids' => array(),
			);
		}

		if ( count( $compatible ) > 1 ) {
			return array(
				'term'                 => null,
				'ambiguous'            => true,
				'conflict'             => false,
				'conflicting_term_ids' => array(),
			);
		}

		return array(
			'term'                 => null,
			'ambiguous'            => false,
			'conflict'             => true,
			'conflicting_term_ids' => array_values(
				array_unique(
					array_map(
						static fn( $venue ) => (int) $venue->term_id,
						$conflicting
					)
				)
			),
		);
	}

	/**
	 * Edit-distance budget for a fuzzy venue-name match (#921).
	 *
	 * Scaled for name length: normalized names shorter than five characters
	 * are never fuzzy-matched, names up to twelve characters tolerate one
	 * edit, and longer names tolerate two.
	 *
	 * @param string $incoming Normalized incoming name.
	 * @param string $existing Normalized stored name.
	 * @return int Maximum edit distance treated as a typo, 0 when disabled.
	 */
	private static function fuzzy_name_distance_threshold( string $incoming, string $existing ): int {
		$length = max( strlen( $incoming ), strlen( $existing ) );

		if ( $length < self::FUZZY_NAME_MIN_LENGTH ) {
			return 0;
		}

		return $length <= self::FUZZY_NAME_ONE_EDIT_MAX_LENGTH ? 1 : 2;
	}

	/**
	 * Whether incoming venue data positively places a stored venue in the same location (#921).
	 *
	 * The fuzzy name tier needs more than the absence of a conflict: the
	 * same non-empty city on both sides, or the same street identity when
	 * both sides carry a street address. Empty values on either side are no
	 * evidence.
	 *
	 * @param int                  $term_id    Stored venue term ID.
	 * @param array<string, mixed> $venue_data Incoming venue metadata.
	 * @return bool
	 */
	public static function is_same_event_location( int $term_id, array $venue_data ): bool {
		// Different streets are allowed for event identity within a city, but
		// state/country conflicts are not. Venue identity remains stricter.
		unset( $venue_data['address'] );
		return ! self::has_geographic_conflict( $term_id, $venue_data )
			&& self::has_positive_location_evidence( $term_id, $venue_data );
	}

	/**
	 * Select coordinate candidates in SQL before loading terms or their metadata.
	 *
	 * Coordinates are stored as "lat,lng", not separate numeric meta fields.
	 * The box is a superset of the 25m circle; PHP still validates coordinates
	 * and applies the exact distance and conflict rules. No index is cached, so
	 * term-meta updates are visible immediately.
	 *
	 * @param float[] $point Incoming latitude and longitude.
	 * @return int[] Candidate term IDs.
	 */
	private static function proximity_candidate_ids( array $point ): array {
		global $wpdb;

		// A small margin avoids excluding points on the floating-point boundary.
		$angle     = 25.2 / 6371000;
		$lat_delta = rad2deg( $angle );
		$min_lat   = max( -90, $point[0] - $lat_delta );
		$max_lat   = min( 90, $point[0] + $lat_delta );

		// A circle touching a pole can include every longitude.
		$check_lng = $min_lat > -90 && $max_lat < 90;
		$min_lng   = -180.0;
		$max_lng   = 180.0;
		if ( $check_lng ) {
			$lng_delta = rad2deg( asin( min( 1, sin( $angle ) / cos( deg2rad( $point[0] ) ) ) ) );
			$min_lng   = $point[1] - $lng_delta;
			$max_lng   = $point[1] + $lng_delta;
		}

		// Read only the raw coordinate strings (portable SQL, no term objects or
		// meta cache priming), then box-filter in PHP. PHP still applies the exact
		// distance and conflict rules to the survivors.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tm.term_id, tm.meta_value FROM {$wpdb->termmeta} tm
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id
				 WHERE tt.taxonomy = %s AND tm.meta_key = %s",
				'venue',
				self::$meta_fields['coordinates']
			)
		);

		$ids = array();
		foreach ( (array) $rows as $row ) {
			$parts = explode( ',', (string) $row->meta_value );
			if ( 2 !== count( $parts ) || ! is_numeric( trim( $parts[0] ) ) || ! is_numeric( trim( $parts[1] ) ) ) {
				continue;
			}
			$lat = (float) $parts[0];
			$lng = (float) $parts[1];
			if ( $lat < $min_lat || $lat > $max_lat ) {
				continue;
			}
			if ( $check_lng && ! self::longitude_in_window( $lng, $min_lng, $max_lng ) ) {
				continue;
			}
			$ids[ (int) $row->term_id ] = true;
		}

		return array_keys( $ids );
	}

	/** Longitude window test that handles a box crossing the antimeridian. */
	private static function longitude_in_window( float $lng, float $min_lng, float $max_lng ): bool {
		if ( $min_lng < -180 ) {
			return $lng >= $min_lng + 360 || $lng <= $max_lng;
		}
		if ( $max_lng > 180 ) {
			return $lng >= $min_lng || $lng <= $max_lng - 360;
		}
		return $lng >= $min_lng && $lng <= $max_lng;
	}

	/**
	 * Find other venues at the same physical location for search widening.
	 *
	 * Match only against the original seeds, never against newly found venues.
	 * Unlike import identity, this does not merge or choose a canonical venue.
	 *
	 * @param int[] $seed_ids Directly matched venue term IDs.
	 * @param int   $limit    Maximum extra venues to return.
	 * @return int[] Term taxonomy IDs in descending usage order.
	 */
	public static function colocated_venue_taxonomy_ids( array $seed_ids, int $limit ): array {
		global $wpdb;

		if ( ! $seed_ids || $limit < 1 ) {
			return array();
		}

		update_termmeta_cache( $seed_ids );
		$seeds     = array_fill_keys( $seed_ids, true );
		$addresses = array();
		$points    = array();
		foreach ( $seed_ids as $id ) {
			$key = self::colocated_address_key(
				(string) get_term_meta( $id, self::$meta_fields['address'], true ),
				(string) get_term_meta( $id, self::$meta_fields['city'], true )
			);
			if ( null !== $key ) {
				$addresses[ $key ] = true;
			}
			$point = self::parse_coordinates( (string) get_term_meta( $id, self::$meta_fields['coordinates'], true ) );
			if ( null !== $point ) {
				$points[] = $point;
			}
		}
		if ( ! $addresses && ! $points ) {
			return array();
		}

		// Read only location fields once per search cache miss, rather than
		// scanning candidate venues and priming their full metadata per seed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id, tt.term_taxonomy_id, tm.meta_key, tm.meta_value
				 FROM {$wpdb->term_taxonomy} tt
				 INNER JOIN {$wpdb->termmeta} tm ON tm.term_id = tt.term_id
				 WHERE tt.taxonomy = %s AND tt.count > 0 AND tm.meta_key IN (%s, %s, %s)
				 ORDER BY tt.count DESC, tt.term_taxonomy_id ASC, tm.meta_id ASC",
				'venue',
				self::$meta_fields['address'],
				self::$meta_fields['city'],
				self::$meta_fields['coordinates']
			)
		);

		$candidates = array();
		foreach ( (array) $rows as $row ) {
			if ( ! isset( $seeds[ $row->term_id ] ) ) {
				// Like get_term_meta( ..., true ), use the first value per key.
				$candidates[ $row->term_taxonomy_id ][ $row->meta_key ] ??= (string) $row->meta_value;
			}
		}

		$matches = array();
		foreach ( $candidates as $tt_id => $meta ) {
			$key   = self::colocated_address_key( $meta[ self::$meta_fields['address'] ] ?? '', $meta[ self::$meta_fields['city'] ] ?? '' );
			$point = $points ? self::parse_coordinates( $meta[ self::$meta_fields['coordinates'] ] ?? '' ) : null;
			if ( ( null !== $key && isset( $addresses[ $key ] ) ) || ( null !== $point && self::within_colocation_radius( $point, $points ) ) ) {
				$matches[] = (int) $tt_id;
				if ( count( $matches ) >= $limit ) {
					break;
				}
			}
		}

		return $matches;
	}

	/** Exact normalized address and city key, or null without both fields. */
	private static function colocated_address_key( string $address, string $city ): ?string {
		$city    = strtolower( trim( $city ) );
		$address = self::normalize_address_for_matching( $address );

		return '' !== $city && '' !== $address ? $city . "\n" . $address : null;
	}

	/** Whether a venue is within 25m of any directly matched venue. */
	private static function within_colocation_radius( array $point, array $seeds ): bool {
		foreach ( $seeds as $seed ) {
			// 0.00023 degrees of latitude is slightly wider than 25 meters.
			if ( abs( $point[0] - $seed[0] ) <= 0.00023 && self::coordinate_distance_meters( $point, $seed ) <= 25 ) {
				return true;
			}
		}

		return false;
	}

	/** Reuse only a unique venue within 25m, with no conflicting geography. */
	private static function find_venue_by_proximity( array $venue_data ): ?\WP_Term {
		$point = self::incoming_coordinates( $venue_data );
		if ( ! $point ) {
			return null;
		}
		$candidate_ids = self::proximity_candidate_ids( $point );
		if ( empty( $candidate_ids ) ) {
			return null;
		}
		$venues = get_terms( array(
			'taxonomy'   => 'venue',
			'hide_empty' => false,
			'include'    => $candidate_ids,
		) );
		if ( is_wp_error( $venues ) ) {
			return null;
		}
		$matches = array();
		foreach ( $venues as $venue ) {
			$other = self::parse_coordinates( (string) get_term_meta( $venue->term_id, '_venue_coordinates', true ) );
			if ( ! $other ) {
				continue;
			}
			// Only nearby venues need the expensive address and geography checks.
			if ( self::coordinate_distance_meters( $point, $other ) <= 25
				&& ! self::has_geographic_conflict( (int) $venue->term_id, $venue_data ) ) {
				$matches[] = $venue;
			}
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	private static function has_positive_location_evidence( int $term_id, array $venue_data ): bool {
		foreach ( array( 'address', 'city' ) as $field ) {
			if ( self::is_unverified_field( $venue_data, $field ) ) {
				$venue_data[ $field ] = '';
			}
		}

		$incoming_city = trim( (string) ( $venue_data['city'] ?? '' ) );
		$stored_city   = trim( (string) get_term_meta( $term_id, self::$meta_fields['city'], true ) );

		if ( '' !== $incoming_city && '' !== $stored_city
			&& self::normalize_geographic_value( $incoming_city, 'city' ) === self::normalize_geographic_value( $stored_city, 'city' ) ) {
			return true;
		}

		if ( self::stored_address_names_incoming_city( $term_id, $venue_data ) ) {
			return true;
		}

		$incoming_address = trim( (string) ( $venue_data['address'] ?? '' ) );
		$stored_address   = trim( (string) get_term_meta( $term_id, self::$meta_fields['address'], true ) );

		return '' !== $incoming_address && '' !== $stored_address
			&& self::address_has_street_component( $incoming_address )
			&& self::address_has_street_component( $stored_address )
			&& self::street_identity_key( $incoming_address ) === self::street_identity_key( $stored_address );
	}

	/**
	 * Whether the stored address names the incoming city (#4292).
	 *
	 * Covers a stored venue whose city field is wrong ("Boston" for a
	 * Cambridge venue) while its address reads "472 Massachusetts Ave,
	 * Cambridge, MA 02139". Only the reliable "street, city, ST [zip]" form
	 * counts; a bare street address yields no city, so the stored city field
	 * stays authoritative.
	 *
	 * @param int                  $term_id    Stored venue term ID.
	 * @param array<string, mixed> $venue_data Incoming venue metadata.
	 * @return bool
	 */
	private static function stored_address_names_incoming_city( int $term_id, array $venue_data ): bool {
		if ( self::is_unverified_field( $venue_data, 'city' ) ) {
			return false;
		}

		$incoming_city = trim( (string) ( $venue_data['city'] ?? '' ) );
		if ( '' === $incoming_city ) {
			return false;
		}

		$derived = self::address_derived_city( (string) get_term_meta( $term_id, self::$meta_fields['address'], true ) );
		if ( '' === $derived['city'] ) {
			return false;
		}

		$incoming_state = trim( (string) ( $venue_data['state'] ?? '' ) );
		if ( '' !== $incoming_state && self::normalize_geographic_value( $incoming_state, 'state' ) !== self::normalize_geographic_value( $derived['state'], 'state' ) ) {
			return false;
		}

		return self::normalize_geographic_value( $incoming_city, 'city' ) === self::normalize_geographic_value( $derived['city'], 'city' );
	}

	/**
	 * City and state named by a "street, city, ST [zip]" address (#4292).
	 *
	 * @param string $address Stored address.
	 * @return array{city: string, state: string} Empty strings when the address does not reliably name a city.
	 */
	public static function address_derived_city( string $address ): array {
		$none = array(
			'city'  => '',
			'state' => '',
		);
		if ( '' === trim( $address ) ) {
			return $none;
		}

		// extract_address_from_name() expects a leading name segment.
		$parsed = self::extract_address_from_name( 'venue, ' . $address );
		if ( empty( $parsed ) || '' === trim( $parsed['city'] ) || ! self::address_has_street_component( $parsed['address'] ) ) {
			return $none;
		}

		return array(
			'city'  => trim( $parsed['city'] ),
			'state' => $parsed['state'],
		);
	}

	/**
	 * Leading house number of a street address, '' when it has none (#4292).
	 *
	 * An ordinal ("44th St & Broadway") is a street name, not a house number.
	 *
	 * @param string $address Raw address.
	 * @return string
	 */
	private static function leading_house_number( string $address ): string {
		$tokens = explode( ' ', self::normalize_address_for_matching( $address ) );

		return 1 === preg_match( '/^\d+(?:-\d+)?$/', $tokens[0] ) ? $tokens[0] : '';
	}

	/**
	 * Strong street and postal evidence can reconcile differing city labels.
	 * State and country conflicts are still checked independently.
	 */
	private static function has_matching_street_and_postal_code( int $term_id, array $venue_data ): bool {
		if ( self::is_unverified_field( $venue_data, 'address' ) || self::is_unverified_field( $venue_data, 'zip' ) ) {
			return false;
		}

		$address        = trim( (string) ( $venue_data['address'] ?? '' ) );
		$stored_address = (string) get_term_meta( $term_id, self::$meta_fields['address'], true );
		$zip            = trim( (string) ( $venue_data['zip'] ?? '' ) );
		$stored_zip     = trim( (string) get_term_meta( $term_id, self::$meta_fields['zip'], true ) );

		return '' !== $zip && $zip === $stored_zip
			&& self::address_has_street_component( $address )
			&& self::address_has_street_component( $stored_address )
			&& self::street_identity_key( $address ) === self::street_identity_key( $stored_address );
	}

	/**
	 * Nearby coordinates plus an equal postal code reconcile differing city
	 * labels (#4030). State and country conflicts are still checked independently.
	 *
	 * @param int                  $term_id    Stored venue term ID.
	 * @param array<string, mixed> $venue_data Incoming venue metadata.
	 * @return bool
	 */
	private static function has_matching_coordinates_and_postal_code( int $term_id, array $venue_data ): bool {
		if ( self::is_unverified_field( $venue_data, 'zip' ) ) {
			return false;
		}

		$zip        = trim( (string) ( $venue_data['zip'] ?? '' ) );
		$stored_zip = trim( (string) get_term_meta( $term_id, self::$meta_fields['zip'], true ) );

		return '' !== $zip && $zip === $stored_zip && self::has_nearby_coordinates( $term_id, $venue_data );
	}

	/**
	 * Whether a venue-data field was supplied by the AI step, not the source.
	 *
	 * @param array  $venue_data Incoming venue metadata.
	 * @param string $field      Venue field (address, city, state, country).
	 * @return bool
	 */
	private static function is_unverified_field( array $venue_data, string $field ): bool {
		$unverified = $venue_data[ self::UNVERIFIED_FIELDS_KEY ] ?? array();

		return is_array( $unverified ) && in_array( $field, $unverified, true );
	}

	/**
	 * Determine whether supplied geography contradicts stored venue evidence.
	 *
	 * Missing values on either side are incomplete evidence, not a conflict.
	 * A partial incoming address with no street component (city/zip/country
	 * only) is likewise incomplete evidence, as is an address that is a less
	 * specific subset of the stored one (#798). A different street is still
	 * a conflict, protecting same-name venues in different locations.
	 *
	 * Lenient address mode (#4292) is for candidates whose name already
	 * matches exactly: an address without a leading house number
	 * (intersection-style, "44th St & Broadway") is then not evidence against
	 * a numbered one ("1515 Broadway Ave"). Two numbered addresses keep the
	 * strict street identity comparison, so a different house number or a
	 * different street is still a conflict.
	 *
	 * A stored city that disagrees with the incoming one is not a conflict
	 * when the stored address itself names the incoming city in a reliable
	 * "street, city, ST" form (address_derived_city()): the stored city field
	 * is then the wrong value, not the address.
	 *
	 * @param int   $term_id         Venue term ID.
	 * @param array $venue_data      Incoming venue metadata.
	 * @param bool  $lenient_address Compare addresses by house number only.
	 * @return bool
	 */
	private static function has_geographic_conflict( int $term_id, array $venue_data, bool $lenient_address = false ): bool {
		// A city carrying its state ("Los Angeles, CA") is compared as the
		// split city and state on both sides (#4421).
		$venue_data = self::split_venue_data_city_state( $venue_data );
		$stored_geo = self::split_city_state(
			(string) get_term_meta( $term_id, self::$meta_fields['city'], true ),
			(string) get_term_meta( $term_id, self::$meta_fields['state'], true ),
			(string) get_term_meta( $term_id, self::$meta_fields['country'], true )
		);

		// Equal street + postal code, or equal coordinates + postal code
		// (#4030: "Palms" vs "Isle of Palms"), reconcile differing city labels.
		$skip_city = self::has_matching_street_and_postal_code( $term_id, $venue_data )
			|| self::has_matching_coordinates_and_postal_code( $term_id, $venue_data )
			|| self::stored_address_names_incoming_city( $term_id, $venue_data );

		foreach ( array( 'address', 'city', 'state', 'country' ) as $field ) {
			if ( 'city' === $field && $skip_city ) {
				continue;
			}

			// A value the source never supplied is a guess, not evidence.
			$incoming = self::is_unverified_field( $venue_data, $field ) ? '' : ( $venue_data[ $field ] ?? '' );
			$stored   = isset( $stored_geo[ $field ] ) ? $stored_geo[ $field ] : get_term_meta( $term_id, self::$meta_fields[ $field ], true );

			if ( '' === trim( (string) $incoming ) || '' === trim( (string) $stored ) ) {
				continue;
			}

			if ( 'state' === $field ) {
				if ( self::states_conflict(
					(string) $incoming,
					(string) $stored,
					(string) ( $venue_data['country'] ?? '' ),
					(string) get_term_meta( $term_id, self::$meta_fields['country'], true )
				) ) {
					return true;
				}
				continue;
			}

			if ( 'address' === $field ) {
				if ( ! self::address_has_street_component( (string) $incoming ) ) {
					continue;
				}

				$incoming_normalized = self::normalize_address_for_matching( (string) $incoming );
				$stored_normalized   = self::normalize_address_for_matching( (string) $stored );

				// A less-specific subset of the stored address ("880 Island
				// Park Dr" against "880 Island Park Dr, Charleston, SC
				// 29492") is incomplete evidence, not a conflict (#798).
				// Must short-circuit BEFORE the reduced-key comparison,
				// which would flag the trailing city/state/zip tokens.
				if ( self::normalized_address_is_subset( $incoming_normalized, $stored_normalized ) ) {
					continue;
				}

				// An intersection-style address carries no house number
				// ("44th St & Broadway") and cannot contradict a numbered one.
				if ( $lenient_address && ( '' === self::leading_house_number( (string) $incoming ) || '' === self::leading_house_number( (string) $stored ) ) ) {
					continue;
				}

				// Both sides carry a street: compare the reduced street identity
				// key (#803). Directional, ordinal, and unit-suffix variants of
				// the same house number + street name are not a conflict — the
				// reduced key strips directionals and street-type words, so
				// "3780 S Las Vegas Blvd" and "3780 Las Vegas Blvd." match.
				if ( self::address_has_street_component( (string) $stored ) ) {
					if ( self::street_identity_key( (string) $incoming ) !== self::street_identity_key( (string) $stored ) ) {
						return true;
					}
					continue;
				}

				// Stored address carries no street component ("Killington,
				// VT", "San Luis Obispo, CA"): it is a city/region placeholder,
				// not a street to contradict. The mirror of #798 — a partial
				// stored address is incomplete evidence, never a conflict.
				// City/state/country are still compared on their own fields.
				continue;
			} else {
				$incoming_normalized = self::normalize_geographic_value( (string) $incoming, $field );
				$stored_normalized   = self::normalize_geographic_value( (string) $stored, $field );
			}

			if ( $incoming_normalized !== $stored_normalized ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Same-building evidence that overrides city-label differences (#4421).
	 *
	 * Stored coordinates within the evidence radius of the incoming ones, or
	 * the same street identity plus the same postal code, place a same-named
	 * candidate in the same building. A contradicting state or country still
	 * wins, so the evidence never crosses regions.
	 *
	 * @param int                  $term_id    Stored venue term ID.
	 * @param array<string, mixed> $venue_data Incoming venue metadata.
	 * @return bool
	 */
	private static function has_same_place_evidence( int $term_id, array $venue_data ): bool {
		$venue_data = self::split_venue_data_city_state( $venue_data );

		if ( ! self::has_strong_location_evidence( $term_id, $venue_data ) ) {
			return false;
		}

		$stored_country   = (string) get_term_meta( $term_id, self::$meta_fields['country'], true );
		$incoming_country = self::is_unverified_field( $venue_data, 'country' ) ? '' : (string) ( $venue_data['country'] ?? '' );
		if ( '' !== trim( $incoming_country ) && '' !== trim( $stored_country )
			&& self::normalize_geographic_value( $incoming_country, 'country' ) !== self::normalize_geographic_value( $stored_country, 'country' ) ) {
			return false;
		}

		$stored         = self::split_city_state(
			(string) get_term_meta( $term_id, self::$meta_fields['city'], true ),
			(string) get_term_meta( $term_id, self::$meta_fields['state'], true ),
			$stored_country
		);
		$incoming_state = self::is_unverified_field( $venue_data, 'state' ) ? '' : (string) ( $venue_data['state'] ?? '' );

		return ! self::states_conflict( $incoming_state, $stored['state'], $incoming_country, $stored_country );
	}

	/**
	 * Split a US city value that carries its state ("Los Angeles, CA",
	 * "Los Angeles, California") into city and state (#4421), and drop a
	 * country suffix ("Athens, Greece") that the country field owns.
	 *
	 * The suffix is split only when it names a US state, DC, or territory,
	 * the country is empty or US, and any supplied state agrees with it.
	 * An empty state is filled from the suffix. A country suffix is dropped
	 * under the rules of city_country_suffix(). Anything else is returned
	 * unchanged.
	 *
	 * @param string $city    City value.
	 * @param string $state   State value, when supplied.
	 * @param string $country Country value, when supplied.
	 * @return array{city: string, state: string}
	 */
	public static function split_city_state( string $city, string $state = '', string $country = '' ): array {
		$unchanged = array(
			'city'  => $city,
			'state' => $state,
		);

		if ( ! preg_match( '/^\s*([^,]+?)\s*,\s*([^,]+?)\s*$/u', $city, $parts ) ) {
			return $unchanged;
		}

		if ( '' !== self::city_country_suffix( $city, $country ) ) {
			return array(
				'city'  => $parts[1],
				'state' => $state,
			);
		}

		if ( '' !== trim( $country ) && 'us' !== self::normalize_geographic_value( $country, 'country' ) ) {
			return $unchanged;
		}

		$embedded = self::normalize_geographic_value( $parts[2], 'state' );
		if ( ! isset( self::$us_state_names[ strtoupper( $embedded ) ] ) ) {
			return $unchanged;
		}

		if ( '' !== trim( $state ) && self::normalize_geographic_value( $state, 'state' ) !== $embedded ) {
			return $unchanged;
		}

		return array(
			'city'  => $parts[1],
			'state' => '' !== trim( $state ) ? $state : $parts[2],
		);
	}

	/**
	 * Country named at the end of a "City, Country" value, or ''.
	 *
	 * Two-letter suffixes other than UK and US are ignored because they can be
	 * a state or province ("Paris, IN"). A US state name wins over a country
	 * of the same name unless the country field says otherwise, and a suffix
	 * that contradicts the supplied country is not treated as a country.
	 *
	 * @param string $city    City value.
	 * @param string $country Country value, when supplied.
	 * @return string Country as written in the city value, or ''.
	 */
	private static function city_country_suffix( string $city, string $country = '' ): string {
		if ( ! preg_match( '/^\s*[^,]+?\s*,\s*([^,]+?)\s*$/u', $city, $parts ) ) {
			return '';
		}

		$suffix = $parts[1];
		if ( 2 === strlen( $suffix ) && ! in_array( strtoupper( $suffix ), array( 'UK', 'US' ), true ) ) {
			return '';
		}

		$embedded = VenueTimezoneResolver::normalizeCountry( $suffix );
		if ( '' === $embedded ) {
			return '';
		}

		if ( '' !== trim( $country ) ) {
			return self::normalize_geographic_value( $country, 'country' ) === strtolower( $embedded ) ? $suffix : '';
		}

		$state = self::normalize_geographic_value( $suffix, 'state' );
		return isset( self::$us_state_names[ strtoupper( $state ) ] ) ? '' : $suffix;
	}

	/**
	 * Apply split_city_state() to a venue data array.
	 *
	 * A state or country is filled from the city only when the city is verified
	 * source data; an unverified city never supplies either.
	 *
	 * @param array<string, mixed> $venue_data Venue data.
	 * @return array<string, mixed>
	 */
	private static function split_venue_data_city_state( array $venue_data ): array {
		if ( ! isset( $venue_data['city'] ) || ! is_string( $venue_data['city'] ) || false === strpos( $venue_data['city'], ',' ) ) {
			return $venue_data;
		}

		$state          = (string) ( $venue_data['state'] ?? '' );
		$country        = (string) ( $venue_data['country'] ?? '' );
		$country_suffix = self::city_country_suffix( $venue_data['city'], $country );
		$split          = self::split_city_state( $venue_data['city'], $state, $country );

		$venue_data['city'] = $split['city'];
		if ( '' === trim( $state ) && '' !== $split['state'] && ! self::is_unverified_field( $venue_data, 'city' ) ) {
			$venue_data['state'] = $split['state'];
		}
		if ( '' === trim( $country ) && '' !== $country_suffix && ! self::is_unverified_field( $venue_data, 'city' ) ) {
			$venue_data['country'] = $country_suffix;
		}

		return $venue_data;
	}

	/**
	 * Determine whether an address string carries a street component.
	 *
	 * A street component requires a digit-led leading token (house number)
	 * followed by a recognized street-type word somewhere in the string.
	 * City/zip/country-only strings ("Charleston, SC 29492-2901, United
	 * States") and bare postal codes hold no street evidence and cannot
	 * contradict a stored street address (#798). The recognized list covers
	 * the full canonical street-type vocabulary so real venue addresses on
	 * ways, trails, terraces, squares, and the like count as evidence
	 * (#806).
	 *
	 * @param string $address Raw address string.
	 * @return bool
	 */
	public static function address_has_street_component( string $address ): bool {
		$normalized = self::normalize_address_for_matching( $address );

		if ( '' === $normalized ) {
			return false;
		}

		$tokens = explode( ' ', $normalized );

		if ( ! preg_match( '/^\d/', $tokens[0] ) ) {
			return false;
		}

		return 1 === preg_match(
			'/\b(st|ave|blvd|dr|rd|ln|ct|ste|apt|hwy|pkwy|pl|cir|way|walk|trl|ter|sq|loop|row|aly|plz|ctr|park|path|run|xing|rte|tpke)\b/',
			$normalized
		);
	}

	/**
	 * Determine whether one normalized address is a word-boundary subset of the other.
	 *
	 * @param string $incoming Normalized incoming address.
	 * @param string $stored   Normalized stored address.
	 * @return bool
	 */
	private static function normalized_address_is_subset( string $incoming, string $stored ): bool {
		if ( '' === $incoming || '' === $stored || $incoming === $stored ) {
			return false;
		}

		return 1 === preg_match( '/\b' . preg_quote( $incoming, '/' ) . '\b/', $stored )
			|| 1 === preg_match( '/\b' . preg_quote( $stored, '/' ) . '\b/', $incoming );
	}

	/**
	 * Reduce a normalized address to its street identity key (#803).
	 *
	 * The key is the house number plus street-name tokens with directionals
	 * and street-type words removed, so "8504 S Congress Ave" and
	 * "8504 South Congress Avenue" reduce to the same "8504 congress".
	 * Mirroring the normalizer, a directional immediately followed by a
	 * street-type word is a street NAME and is kept: "100 West Street"
	 * reduces to "100 west", distinct from "100 W Street" ("100 w").
	 * A differing key means a genuinely different street (or house number)
	 * and remains a geographic conflict.
	 *
	 * @param string $address Raw address string.
	 * @return string Space-separated identity key.
	 */
	public static function street_identity_key( string $address ): string {
		static $memo = array();

		if ( isset( $memo[ $address ] ) ) {
			return $memo[ $address ];
		}

		if ( count( $memo ) >= self::ADDRESS_MEMO_LIMIT ) {
			$memo = array();
		}

		$memo[ $address ] = self::compute_street_identity_key( $address );

		return $memo[ $address ];
	}

	/**
	 * Uncached implementation of street_identity_key().
	 *
	 * @param string $address Raw address string.
	 * @return string Space-separated identity key.
	 */
	private static function compute_street_identity_key( string $address ): string {
		$normalized = self::normalize_address_for_matching( $address );

		if ( '' === $normalized ) {
			return '';
		}

		$tokens = preg_split( '/\s+/', $normalized );
		if ( ! is_array( $tokens ) ) {
			return '';
		}

		$kept = array();
		foreach ( $tokens as $i => $token ) {
			if ( '' === $token || in_array( $token, self::STREET_TYPE_TOKENS, true ) ) {
				continue;
			}

			// A canonical directional is stripped unless the next token is a
			// street-type word, in which case it is a street-name token.
			$next_is_street_type = isset( $tokens[ $i + 1 ] ) && in_array( $tokens[ $i + 1 ], self::STREET_TYPE_TOKENS, true );
			if ( isset( self::DIRECTIONAL_ALIASES[ $token ] ) && ! $next_is_street_type ) {
				continue;
			}

			$kept[] = $token;
		}

		return implode( ' ', $kept );
	}

	/**
	 * Normalize a city, state, or country value for identity comparison.
	 *
	 * @param string $value Geographic value.
	 * @param string $field Geographic field name.
	 * @return string
	 */
	public static function normalize_geographic_value( string $value, string $field ): string {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = strtolower( remove_accents( $value ) );
		$value = preg_replace( '/[^a-z0-9]+/', ' ', $value );
		$value = trim( preg_replace( '/\s+/', ' ', $value ) );

		$us_country_aliases = array( 'us', 'u s', 'usa', 'u s a', 'united states', 'united states of america' );
		if ( 'country' === $field && in_array( $value, $us_country_aliases, true ) ) {
			return 'us';
		}

		// Collapse recognised country names and codes to ISO alpha-2 so
		// "GB" and "United Kingdom" are the same place (#931).
		if ( 'country' === $field ) {
			$iso = VenueTimezoneResolver::normalizeCountry( $value );
			if ( '' !== $iso ) {
				return strtolower( $iso );
			}
		}

		// "Saint Paul" / "St. Paul" / "St Paul" and "New York City" / "New
		// York" name one city. Different spellings must not read as a
		// geographic conflict and split a venue.
		if ( 'city' === $field ) {
			$value = preg_replace( '/\b(saint|st)\b/', 'st', $value );
			$value = preg_replace( '/\b(sainte|ste)\b/', 'ste', $value );
			$value = preg_replace( '/^(new york city|nyc)$/', 'new york', $value );
		}

		if ( 'state' === $field ) {
			foreach ( self::$us_state_names as $abbreviation => $state_name ) {
				$normalized_state_name = self::normalize_geographic_value( $state_name, '' );
				if ( strtolower( $abbreviation ) === $value || $normalized_state_name === $value ) {
					return strtolower( $abbreviation );
				}
			}
		}

		return $value;
	}

	/**
	 * Whether two non-empty state/region values place a venue in different places.
	 *
	 * Inside the US a state is a reliable, fixed-granularity identifier, so any
	 * difference is a conflict. Elsewhere sources fill "state" at whatever
	 * level they like for the same building: Ticketmaster sends "England",
	 * DICE sends "London"; "Ile-de-France" vs "Seine-Saint-Denis"; "North
	 * Holland" vs "Noord-Holland". When both sides name the same non-US
	 * country the region is therefore not evidence of a different place, and
	 * city, street, and country carry the identity instead (#931). Without a
	 * shared known country the region is still compared, so "London, Ontario"
	 * and "London, England" stay apart.
	 *
	 * @param string $state_a   First state/region value.
	 * @param string $state_b   Second state/region value.
	 * @param string $country_a Country paired with $state_a.
	 * @param string $country_b Country paired with $state_b.
	 * @return bool True when the regions contradict each other.
	 */
	public static function states_conflict( string $state_a, string $state_b, string $country_a, string $country_b ): bool {
		$state_a = self::normalize_geographic_value( $state_a, 'state' );
		$state_b = self::normalize_geographic_value( $state_b, 'state' );

		if ( '' === $state_a || '' === $state_b || $state_a === $state_b ) {
			return false;
		}

		$country_a = self::normalize_geographic_value( $country_a, 'country' );
		$country_b = self::normalize_geographic_value( $country_b, 'country' );

		return ! ( '' !== $country_a && $country_a === $country_b && 'us' !== $country_a );
	}

	/**
	 * Return equivalent stored forms for a US state or territory.
	 *
	 * @return array<int,string>
	 */
	public static function state_aliases_for_matching( string $state ): array {
		$normalized = self::normalize_geographic_value( $state, 'state' );
		$abbrev     = strtoupper( $normalized );

		if ( isset( self::$us_state_names[ $abbrev ] ) ) {
			return array( $abbrev, self::$us_state_names[ $abbrev ] );
		}

		$state = trim( $state );
		return '' === $state ? array() : array( $state );
	}

	/**
	 * Detect and strip a trailing address blob baked into a venue name.
	 *
	 * AI-driven venue extraction (AI_DECIDES resolution) sometimes returns
	 * the venue name and its address concatenated into ONE string, comma
	 * separated, e.g.:
	 *
	 *   "The Dinghy , 8 J C Long Blvd, Isle of Palms, SC 29451"
	 *   "Blind Tiger Pub, 36-38 Broad St, Charleston, SC 29403"
	 *   "Lake Oconee , Greensboro, GA"
	 *
	 * Left alone, this becomes the taxonomy term NAME, which (a) produces
	 * ugly terms and (b) defeats find_or_create_venue()'s dedup: the SAME
	 * venue splits into a clean term and an address-suffixed term depending
	 * on whether the AI happened to include the address that run. See #433.
	 *
	 * Heuristic (deliberately conservative — false negatives are cheap,
	 * false positives truncate a real venue name):
	 *
	 * 1. Split the string on commas.
	 * 2. A single-segment name (no commas) never matches — nothing to strip.
	 * 3. The LAST segment must look like "<City>, <ST> <zip?>" or a bare
	 *    "<ST> <zip>" / "<ST>" — i.e. it must end in a two-letter token that
	 *    is a real US state/territory abbreviation (see
	 *    self::$us_state_abbreviations), optionally followed by a 5 or
	 *    5+4 digit ZIP. This is the load-bearing guard: legitimate venue
	 *    names with commas ("Bar, Restaurant & Grill") never end in a state
	 *    abbreviation, so they never match and are never truncated.
	 * 4. Once the state-bearing tail segment is confirmed, everything from
	 *    the SECOND segment onward is treated as the address blob (segment
	 *    1 is the clean venue name). Within that blob, the last segment is
	 *    parsed for a "<city>? <ST> <zip?>" pattern — if it carries its own
	 *    leading city text (e.g. one comma-separated segment holds
	 *    "Isle of Palms SC 29451"), that leading text becomes the city;
	 *    otherwise the city is pulled from the next-to-last segment (e.g.
	 *    when city and state are each their own comma segment). Anything
	 *    remaining before the city is the street.
	 *
	 * Examples walked through the heuristic:
	 * - "The Dinghy , 8 J C Long Blvd, Isle of Palms, SC 29451"
	 *   → segments: ["The Dinghy", "8 J C Long Blvd", "Isle of Palms", "SC 29451"]
	 *   → last segment "SC 29451" ends in state+zip, no leading city text → match.
	 *   → name = "The Dinghy", street = "8 J C Long Blvd", city = "Isle of Palms",
	 *     state = "SC", zip = "29451".
	 * - "Lake Oconee , Greensboro, GA"
	 *   → segments: ["Lake Oconee", "Greensboro", "GA"]
	 *   → last segment "GA" is a bare state → match.
	 *   → name = "Lake Oconee", street = "" (only 2 tail segments: city + state),
	 *     city = "Greensboro", state = "GA".
	 * - "Bar, Restaurant & Grill"
	 *   → segments: ["Bar", "Restaurant & Grill"]
	 *   → last segment "Restaurant & Grill" does not end in a state
	 *     abbreviation → no match, name returned unchanged (empty array).
	 * - "The Dinghy"
	 *   → no commas → no match, name returned unchanged (empty array).
	 *
	 * @param string $venue_name Raw venue name, possibly with an address baked in.
	 * @return array{name: string, address: string, city: string, state: string, zip: string}|array{}
	 *         Empty array when no address tail was detected (name should be used as-is).
	 */
	public static function extract_address_from_name( string $venue_name ): array {
		if ( false === strpos( $venue_name, ',' ) ) {
			return array();
		}

		$segments = array_map( 'trim', explode( ',', $venue_name ) );
		$segments = array_values( array_filter( $segments, static fn( $segment ) => '' !== $segment ) );

		// Need at least "name" + one address segment to have anything to strip.
		if ( count( $segments ) < 2 ) {
			return array();
		}

		$last = end( $segments );

		// The tail segment must end in a real state/territory abbreviation,
		// optionally preceded by leading city text and optionally followed
		// by a ZIP (5 or ZIP+4). This is what distinguishes an address blob
		// from an ordinary comma-containing venue name (e.g.
		// "Restaurant & Grill" never matches this pattern).
		if ( ! preg_match(
			'/^(?<city>.*?)\s*\b(?<state>[A-Z]{2})\s*(?<zip>\d{5}(?:-\d{4})?)?$/',
			strtoupper( $last ),
			$tail_matches
		) ) {
			return array();
		}

		$state = $tail_matches['state'];
		$zip   = $tail_matches['zip'] ?? '';

		if ( ! in_array( $state, self::$us_state_abbreviations, true ) ) {
			return array();
		}

		// Confirmed: everything from the second segment onward is the
		// address blob. First segment is the clean venue name.
		$name         = array_shift( $segments );
		$address_tail = $segments; // Remaining segments, ending in the state(+zip) segment just parsed.

		// Drop the state(+zip) segment — already parsed above.
		array_pop( $address_tail );

		// Recover the original (non-uppercased) leading city text from
		// inside the last segment, if any (e.g. "Isle of Palms SC 29451").
		$city_in_last_segment = trim( mb_substr( $last, 0, mb_strlen( trim( $tail_matches['city'] ) ) ) );

		if ( '' !== $city_in_last_segment ) {
			// City was embedded in the same segment as the state/zip.
			$city   = $city_in_last_segment;
			$street = implode( ', ', $address_tail );
		} else {
			// City is its own comma-separated segment (or absent).
			$city   = ! empty( $address_tail ) ? array_pop( $address_tail ) : '';
			$street = implode( ', ', $address_tail );
		}

		return array(
			'name'    => $name,
			'address' => $street,
			'city'    => $city,
			'state'   => $state,
			'zip'     => $zip,
		);
	}

	/**
	 * Find an existing venue by normalized name comparison.
	 *
	 * Normalizes both the input name and all existing venue names by:
	 * - Decoding HTML entities
	 * - Lowercasing
	 * - Removing articles ("the", "a", "an")
	 * - Stripping all non-alphanumeric characters (punctuation, dashes, apostrophes)
	 * - Collapsing whitespace
	 *
	 * This catches variants that exact name matching misses:
	 * - "Saturn - Birmingham" vs "Saturn Birmingham"
	 * - "Reggie's Rock Club" vs "Reggies Rock Club"
	 * - "RADIO/EAST" vs "Radio East"
	 * - "Emo's-Austin" vs "Emo's Austin"
	 * - "Lo-Fi Brewing" vs "Lofi Brewing"
	 *
	 * Requires the normalized name to be at least 3 characters to avoid
	 * false matches on very short names.
	 *
	 * @param string $venue_name Venue name to search for.
	 * @return \WP_Term|null Matching term or null.
	 */
	private static function find_venue_by_normalized_name( string $venue_name ): ?\WP_Term {
		$normalized_input = self::normalize_venue_name_for_matching( $venue_name );

		if ( strlen( $normalized_input ) < 3 ) {
			return null;
		}

		$venues = get_terms(
			array(
				'taxonomy'   => 'venue',
				'hide_empty' => false,
				'number'     => 0,
			)
		);

		if ( is_wp_error( $venues ) || empty( $venues ) ) {
			return null;
		}

		foreach ( $venues as $venue ) {
			$normalized_existing = self::normalize_venue_name_for_matching( $venue->name );

			if ( $normalized_input === $normalized_existing ) {
				do_action(
					'datamachine_log',
					'info',
					'Venue matched via normalized name',
					array(
						'input_name'    => $venue_name,
						'matched_name'  => $venue->name,
						'matched_id'    => $venue->term_id,
						'normalized_as' => $normalized_input,
					)
				);
				return $venue;
			}
		}

		return null;
	}

	/**
	 * Normalize a venue name for matching purposes.
	 *
	 * Venue identity is event-domain state, so its persisted matching key is
	 * deliberately owned here rather than coupled to another plugin's class.
	 *
	 * @param string $name Venue name.
	 * @return string Normalized name.
	 */
	public static function normalize_venue_name_for_matching( string $name ): string {
		$text = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = remove_accents( $text );
		$text = strtolower( $text );
		$text = preg_replace( '/\s*[&+]\s*/', ' and ', $text );
		$text = preg_replace( '/^(the|a|an)\s+/i', '', $text );
		$text = preg_replace( '/[^a-z0-9\s]/', '', $text );
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );

		return $text;
	}

	/**
	 * Public accessor for normalized name venue lookup.
	 *
	 * Used by EventDuplicateStrategy to resolve venue names that differ
	 * in punctuation, dashes, or case from the stored term name.
	 *
	 * @param string $venue_name Venue name to search for.
	 * @return \WP_Term|null Matching term or null.
	 */
	public static function find_venue_by_normalized_name_public( string $venue_name ): ?\WP_Term {
		return self::find_venue_by_normalized_name( $venue_name );
	}

	/**
	 * Public accessor for address-based venue lookup.
	 *
	 * Used by EventDuplicateStrategy to resolve an incoming venue to a
	 * canonical taxonomy term when the venue string differs from the
	 * stored term name but the address matches. This mirrors the
	 * address-first cascade used by find_or_create_venue().
	 *
	 * Returns the resolved \WP_Term (rather than just the term ID) so
	 * callers can use it the same way as find_venue_by_normalized_name_public().
	 *
	 * @param string $address Street address.
	 * @param string $city    City name.
	 * @return \WP_Term|null Matching term or null.
	 */
	public static function find_venue_by_address_public( string $address, string $city ): ?\WP_Term {
		$term_id = self::find_venue_by_address( $address, $city );

		if ( ! $term_id ) {
			return null;
		}

		$term = get_term( $term_id, 'venue' );

		if ( ! $term || is_wp_error( $term ) ) {
			return null;
		}

		return $term;
	}

	/**
	 * Smartly merge new venue data into existing venue
	 * Only updates fields that are currently empty in the database
	 *
	 * Uses the canonical venue mutation contract's fill-empty strategy so the
	 * decision is rechecked after its per-venue lock is acquired.
	 *
	 * @param int $term_id Venue term ID
	 * @param array $venue_data New venue data
	 */
	private static function smart_merge_venue_meta( $term_id, $venue_data ) {
		$venue_data = self::split_venue_data_city_state( (array) $venue_data );
		$result     = VenueProfileMutations::updateSystem( (int) $term_id, $venue_data, VenueProfileMutations::STRATEGY_FILL_EMPTY );

		if ( is_wp_error( $result ) || empty( $result['success'] ) ) {
			return;
		}
	}

	/**
	 * Update venue term meta with venue data
	 *
	 * Supports selective updates - only updates fields present in $venue_data array.
	 * This allows updating only changed fields without overwriting unchanged ones.
	 * Automatically geocodes address to coordinates if address fields are updated.
	 *
	 * Uses the canonical venue mutation contract's overwrite strategy, including
	 * atomic clear-and-rederive behavior for location fields.
	 *
	 * @param int $term_id Venue term ID
	 * @param array $venue_data Venue data array (can contain subset of fields)
	 * @return bool Success status
	 */
	public static function update_venue_meta( $term_id, $venue_data ) {
		if ( ! $term_id ) {
			return false;
		}

		$venue_data = self::split_venue_data_city_state( (array) $venue_data );
		$result     = VenueProfileMutations::updateSystem( (int) $term_id, $venue_data );

		if ( is_wp_error( $result ) || empty( $result['success'] ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Geocode venue address if coordinates are missing, or always when forced.
	 *
	 * @param int  $term_id Venue term ID
	 * @param bool $force   Re-geocode even when coordinates exist. Existing
	 *                      coordinates are kept if no replacement can be found.
	 * @return bool True if geocoding was performed, false otherwise
	 */
	public static function maybe_geocode_venue( $term_id, bool $force = false ) {
		if ( ! $term_id ) {
			return false;
		}

		$existing_coords = get_term_meta( $term_id, '_venue_coordinates', true );
		if ( ! empty( $existing_coords ) && ! $force ) {
			self::maybe_derive_timezone( $term_id, $existing_coords );
			return false;
		}

		$venue_data   = self::get_venue_data( $term_id );
		$pin_is_wrong = ! empty( $existing_coords ) && false === self::stored_pin_matches_region( $venue_data );
		$coordinates  = self::geocode_address( $venue_data, $pin_is_wrong );

		// Keep the #903 guard unless reverse geocoding proves the pin wrong.
		if ( ! $coordinates && $pin_is_wrong ) {
			$coordinates = self::geocode_city_centroid( $venue_data );
		}
		if ( ! $coordinates && ! empty( $existing_coords ) ) {
			return false;
		}

		if ( $coordinates ) {
			$changes = array( 'coordinates' => $coordinates );
			if ( ! empty( $existing_coords ) ) {
				$changes['timezone'] = '';
			}
			$result   = VenueProfileMutations::updateSystem( (int) $term_id, $changes );
			$geocoded = ! is_wp_error( $result ) && ! empty( $result['success'] );

			// Derive the timezone in the same pass. Previously this only ran on
			// a *subsequent* call (via the existing-coordinates branch above), so
			// a freshly created venue always landed with coordinates but no
			// timezone and failed the canonical publication guard. See #766.
			if ( $geocoded ) {
				self::maybe_derive_timezone( $term_id, $coordinates );
			}

			return $geocoded;
		}

		// Geocoding failed, but country/state alone may still pin the zone.
		self::maybe_derive_timezone( $term_id );

		return false;
	}

	/**
	 * Give an imported venue a timezone derived from its location.
	 *
	 * Location wins. The import's timezone is used only when the venue still
	 * has no valid zone after derivation, i.e. its location cannot resolve one.
	 *
	 * @param int    $term_id       Venue term ID.
	 * @param string $timezone_hint Timezone carried by the import, if any.
	 */
	private static function settle_import_timezone( int $term_id, string $timezone_hint ): void {
		if ( $term_id <= 0 ) {
			return;
		}

		self::maybe_derive_timezone( $term_id );

		if ( ! DateTimeParser::isValidTimezone( $timezone_hint ) ) {
			return;
		}
		if ( DateTimeParser::isValidTimezone( (string) get_term_meta( $term_id, '_venue_timezone', true ) ) ) {
			return;
		}

		$result = VenueProfileMutations::updateSystem( $term_id, array( 'timezone' => $timezone_hint ) );
		if ( ! is_wp_error( $result ) && ! empty( $result['success'] ) ) {
			do_action(
				'datamachine_log',
				'warning',
				'Venue timezone taken from import because location could not resolve one',
				array(
					'term_id'  => $term_id,
					'timezone' => $timezone_hint,
				)
			);
		}
	}

	/**
	 * Derive timezone if timezone is missing.
	 *
	 * Delegates to VenueTimezoneResolver, which tries GeoNames first (when
	 * configured) and falls back to offline country / US-state / nearest-zone
	 * rules so a venue can publish on sites without GeoNames. See #766.
	 *
	 * @param int $term_id Venue term ID
	 * @param string $coordinates Coordinates as "lat,lng"
	 * @return bool True if timezone was derived and saved, false otherwise
	 */
	public static function maybe_derive_timezone( $term_id, $coordinates = '' ) {
		if ( ! $term_id ) {
			return false;
		}

		$existing_timezone = (string) get_term_meta( $term_id, '_venue_timezone', true );
		if ( DateTimeParser::isValidTimezone( $existing_timezone ) ) {
			return false;
		}

		if ( empty( $coordinates ) ) {
			$coordinates = get_term_meta( $term_id, '_venue_coordinates', true );
		}

		$resolved = VenueTimezoneResolver::resolve(
			(string) $coordinates,
			(string) get_term_meta( $term_id, '_venue_country', true ),
			(string) get_term_meta( $term_id, '_venue_state', true )
		);

		if ( ! $resolved ) {
			return false;
		}

		$result = VenueProfileMutations::updateSystem( (int) $term_id, array( 'timezone' => $resolved['timezone'] ) );
		$saved  = ! is_wp_error( $result ) && ! empty( $result['success'] );

		if ( $saved ) {
			do_action(
				'datamachine_log',
				VenueTimezoneResolver::isExactSource( $resolved['source'] ) ? 'info' : 'warning',
				'Venue timezone derived',
				array(
					'term_id'  => (int) $term_id,
					'timezone' => $resolved['timezone'],
					'source'   => $resolved['source'],
					'exact'    => VenueTimezoneResolver::isExactSource( $resolved['source'] ),
				)
			);
		}

		return $saved;
	}

	/**
	 * Geocode an address using Nominatim API
	 *
	 * Tries multiple query strategies to handle messy address data from imports.
	 * Falls back to venue name + city if structured address queries fail.
	 *
	 * @param array $venue_data Venue data with address fields.
	 * @param bool  $require_verified_region Require positive region evidence for a replacement pin.
	 * @return string|null Coordinates as "lat,lng" or null on failure.
	 */
	public static function geocode_address( $venue_data, bool $require_verified_region = false ) {
		$queries = self::build_geocode_queries( $venue_data );

		if ( empty( $queries ) ) {
			return null;
		}

		$region = self::geocode_expected_region( $venue_data );

		foreach ( $queries as $strategy => $query ) {
			$coordinates = self::query_nominatim( $query, $region['country'], $region['state'], $require_verified_region );

			if ( $coordinates ) {
				do_action(
					'datamachine_log',
					'info',
					'Geocoding succeeded',
					array(
						'strategy' => $strategy,
						'query'    => $query,
						'result'   => $coordinates,
						'name'     => $venue_data['name'] ?? '',
					)
				);
				return $coordinates;
			}
		}

		do_action(
			'datamachine_log',
			'warning',
			'Geocoding failed all strategies',
			array(
				'queries' => $queries,
				'name'    => $venue_data['name'] ?? '',
			)
		);

		return null;
	}

	/**
	 * Build ordered list of geocoding query strategies
	 *
	 * Handles common import data issues:
	 * - Address field containing full address with city/state/zip already embedded
	 * - Suite/unit numbers that confuse Nominatim
	 * - HTML entities in venue names
	 * - Written-out numbers (e.g., "One Lincoln Financial Way")
	 *
	 * @param array $venue_data Venue data with address fields
	 * @return array Ordered queries keyed by strategy name
	 */
	/**
	 * Replace spelled-out ordinals in a street with numeric ones.
	 *
	 * Only a word directly before a street-type word is converted, so names
	 * such as "Third Man Records Way" keep their spelling.
	 *
	 * @param string $street Street portion of an address.
	 * @return string
	 */
	public static function numeric_street_ordinals( string $street ): string {
		$words = implode( '|', array_keys( self::ORDINAL_ALIASES ) );

		$result = preg_replace_callback(
			'/\b(' . $words . ')(\s+)(st|street|ave|avenue|rd|road|blvd|boulevard|dr|drive|ln|lane|pl|place|way|ct|court|pkwy|parkway|ter|terrace)\b/i',
			static fn( array $m ): string => self::ORDINAL_ALIASES[ strtolower( $m[1] ) ] . $m[2] . $m[3],
			$street
		);

		return is_string( $result ) ? $result : $street;
	}

	/**
	 * Drop the trailing street-type word from a numbered street.
	 *
	 * Returns '' when the street has no leading house number or no trailing
	 * street type, so the fallback is only used where it stays precise.
	 *
	 * @param string $street Cleaned street portion of an address.
	 * @return string
	 */
	public static function strip_trailing_street_type( string $street ): string {
		if ( ! preg_match( '/^\d+[a-z]?\s+\S/i', $street ) ) {
			return '';
		}

		$types = 'st|street|ave|av|avenue|rd|road|blvd|bl|boulevard|dr|drive|ln|lane|pl|place|way|ct|court|pkwy|parkway|ter|terrace|cir|circle|hwy|highway';
		$bare  = preg_replace( '/\s+(?:' . $types . ')$/i', '', $street );

		if ( ! is_string( $bare ) || $bare === $street || ! preg_match( '/^\d+[a-z]?\s+\S/i', $bare ) ) {
			return '';
		}

		return $bare;
	}

	private static function build_geocode_queries( array $venue_data ): array {
		$address = html_entity_decode( trim( (string) ( $venue_data['address'] ?? '' ) ) );
		$city    = html_entity_decode( trim( (string) ( $venue_data['city'] ?? '' ) ) );
		$state   = trim( (string) ( $venue_data['state'] ?? '' ) );
		$zip     = trim( (string) ( $venue_data['zip'] ?? '' ) );
		$country = trim( (string) ( $venue_data['country'] ?? '' ) );
		$name    = html_entity_decode( trim( (string) ( $venue_data['name'] ?? '' ) ) );

		$queries = array();

		if ( empty( $address ) && empty( $city ) && empty( $name ) ) {
			return $queries;
		}

		// Detect if address already contains city/state/zip (common with imports)
		$address_has_city = ! empty( $city ) && false !== stripos( $address, $city );

		// Clean the street portion of the address
		$street = $address;

		if ( $address_has_city ) {
			// Extract just the street part before the city
			$street = self::extract_street_from_address( $address, $city );
		}

		// Strip suite/unit/apartment suffixes that confuse Nominatim
		// Word-bounded so street names that contain a unit word ("North
		// Halsted" holds "ste") are not truncated to "North Hal".
		$street = preg_replace( '/,?\s*(?:\b(?:Suite|Ste|Unit|Apt|Room|Rm)\b\.?|#)\s*[\w\-#]+.*/i', '', $street );
		// Strip "Located in: ..." annotations
		$street = preg_replace( '/,?\s*Located in:.*$/i', '', $street );
		// Strip floor annotations ("1808 West End Ave 2nd Floor") and
		// abbreviation periods ("4802 N. Broadway Ave.") — Nominatim's
		// free-text search misses both. See #971.
		$street = preg_replace( '/,?\s*\b(?:\d+(?:st|nd|rd|th)\s+(?:floor|fl)|(?:floor|fl)\s+\d+)\b\.?.*$/i', '', (string) $street );
		$street = str_replace( '.', '', (string) $street );
		$street = trim( $street, ', ' );

		// Nominatim indexes numbered streets as "3rd", not "Third": the
		// spelled form misses ("1200 West Third Avenue", Columbus) or lands
		// in another town ("454 Sixth Ave" resolved to Escondido for a San
		// Diego venue). Query with numeric ordinals; the spelled form is
		// never tried first.
		$street = self::numeric_street_ordinals( $street );

		// Strategy 1: Cleaned street + city + state + zip
		if ( ! empty( $street ) && ! empty( $city ) ) {
			$parts                      = array_filter( array( $street, $city, $state, $zip ) );
			$query                      = implode( ', ', $parts );
			$queries['cleaned_address'] = $query;
		}

		// Strategy 2: Street + city + state (no zip — zip sometimes causes false negatives)
		if ( ! empty( $street ) && ! empty( $city ) && ! empty( $state ) ) {
			$query = implode( ', ', array( $street, $city, $state ) );
			if ( ! isset( $queries['cleaned_address'] ) || $query !== $queries['cleaned_address'] ) {
				$queries['no_zip'] = $query;
			}
		}

		// Strategy 2b: Street without its trailing street-type word, house
		// number kept. Nominatim misses when the source's suffix differs from
		// OSM ("Broadway Ave" vs "Broadway", "Elm St" vs "Elm"). Dropping the
		// house number instead is not safe: it lands on the street centroid
		// or a same-named street in another town. See #971.
		$bare_street = self::strip_trailing_street_type( $street );
		if ( '' !== $bare_street && $bare_street !== $street && ! empty( $city ) ) {
			$queries['no_street_type'] = implode( ', ', array_filter( array( $bare_street, $city, $state ) ) );
		}

		// Strategy 3: Venue name + city + state (Nominatim indexes many POIs by name)
		if ( ! empty( $name ) && ! empty( $city ) ) {
			$parts                  = array_filter( array( $name, $city, $state ) );
			$queries['name_lookup'] = implode( ', ', $parts );
		}

		// Strategy 4: Raw address field as-is (in case it's already a complete, well-formatted address).
		//
		// Guard against coordinate roulette: a bare street with no embedded
		// city/state (e.g. "500 College Drive") must NOT be geocoded alone when
		// we have separate city meta to build a contextual query — Nominatim
		// will happily match the street number to an unrelated city (the real
		// "500 College Drive" resolves to Reno, NV, mis-placing a Lake Jackson,
		// TX venue 1,500+ miles away). See data-machine-events#379.
		//
		// Only fall back to the raw address when it carries its own context
		// (contains a comma, i.e. multi-part) OR when there is no city meta to
		// produce a better-scoped query in strategies 1-3.
		$raw_has_context = false !== strpos( $address, ',' );
		if (
			! empty( $address )
			&& $address !== ( $queries['cleaned_address'] ?? '' )
			&& ( $raw_has_context || empty( $city ) )
		) {
			$queries['raw_address'] = html_entity_decode( $address );
		}

		return $queries;
	}

	/**
	 * Extract just the street address from a full address string that contains city info
	 *
	 * @param string $address Full address string
	 * @param string $city City name to find
	 * @return string Street portion of the address
	 */
	private static function extract_street_from_address( string $address, string $city ): string {
		$parts = preg_split( '/,\s*/', $address );
		if ( false === $parts ) {
			$parts = array();
		}

		$street_parts = array();

		foreach ( $parts as $part ) {
			$part = trim( $part );

			// Stop if this part contains the city name
			if ( false !== stripos( $part, $city ) ) {
				break;
			}

			// Stop if this part looks like a state abbreviation
			if ( preg_match( '/^[A-Z]{2}$/', $part ) ) {
				break;
			}

			// Stop if this part looks like a zip code
			if ( preg_match( '/^\d{5}(-\d{4})?$/', $part ) ) {
				break;
			}

			// Stop if this part is a country
			if ( in_array( strtoupper( $part ), array( 'US', 'USA', 'UNITED STATES' ), true ) ) {
				break;
			}

			$street_parts[] = $part;
		}

		return ! empty( $street_parts ) ? implode( ', ', $street_parts ) : $address;
	}

	/**
	 * Query Nominatim API for coordinates.
	 *
	 * @deprecated 0.40.0 Use {@see NominatimClient::geocodeOne()} which
	 *             returns a richer array (`lat` / `lng` / `display_name` /
	 *             `cached`) instead of the legacy comma-joined string.
	 *             This method is preserved as a back-compat shim because
	 *             external consumers may still depend on the
	 *             `"lat,lng"` return contract.
	 *
	 * @param string $query Search query string.
	 * @param string $country_code Expected ISO alpha-2 country code.
	 * @param string $state_code Expected US postal state code.
	 * @param bool   $require_verified_region Reject results without region evidence.
	 * @return string|null Coordinates as "lat,lng" or null on failure.
	 */
	public static function query_nominatim( string $query, string $country_code = '', string $state_code = '', bool $require_verified_region = false ): ?string {
		if ( empty( $query ) ) {
			return null;
		}

		$result = NominatimClient::geocodeOne( $query, strtolower( $country_code ) );

		if ( is_wp_error( $result ) ) {
			$error_code = $result->get_error_code();

			// 'geocode_failed' is the no-results case — legacy contract
			// surfaced that as a silent null. Other errors (transport,
			// invalid response) keep the original log line.
			if ( 'geocode_failed' !== $error_code ) {
				do_action(
					'datamachine_log',
					'error',
					'Geocoding request failed',
					array(
						'error' => $result->get_error_message(),
						'query' => $query,
					)
				);
			}

			return null;
		}

		if ( empty( $result['lat'] ) || empty( $result['lng'] ) ) {
			return null;
		}

		if ( ! self::geocode_result_matches_region( $result, $country_code, $state_code ) ) {
			do_action(
				'datamachine_log',
				'warning',
				'Geocoding result rejected: outside the venue country/state',
				array(
					'query'            => $query,
					'expected_country' => $country_code,
					'expected_state'   => $state_code,
					'result_country'   => $result['country_code'],
					'result_region'    => $result['region_code'],
					'display_name'     => $result['display_name'],
				)
			);
			return null;
		}

		if ( $require_verified_region && ! self::geocode_result_has_region( $result, $state_code ) ) {
			return null;
		}

		return $result['lat'] . ',' . $result['lng'];
	}

	/**
	 * Country and US state a geocode result must fall in, from venue data.
	 *
	 * Either value is empty when the venue does not state it unambiguously,
	 * in which case that dimension is not enforced. See #899.
	 *
	 * @param array $venue_data Venue data.
	 * @return array{country: string, state: string} Uppercase ISO alpha-2 country and US postal state.
	 */
	public static function geocode_expected_region( array $venue_data ): array {
		$country = VenueTimezoneResolver::normalizeCountry( (string) ( $venue_data['country'] ?? '' ) );
		$state   = VenueTimezoneResolver::normalizeUsState( (string) ( $venue_data['state'] ?? '' ) );

		if ( '' === $country && '' !== $state ) {
			$country = 'US';
		}
		if ( 'US' !== $country ) {
			$state = '';
		}

		return array(
			'country' => $country,
			'state'   => $state,
		);
	}

	/**
	 * Check the stored pin against the venue's known country and US state.
	 *
	 * @param array $venue_data Venue data including coordinates.
	 * @return bool|null True for a match, false for a contradiction, null when unverified.
	 */
	public static function stored_pin_matches_region( array $venue_data ): ?bool {
		$region = self::geocode_expected_region( $venue_data );
		$point  = self::parse_coordinates( (string) ( $venue_data['coordinates'] ?? '' ) );
		if ( '' === $region['country'] || null === $point ) {
			return null;
		}

		$result = NominatimClient::reverseGeocode( ...$point );
		if ( is_wp_error( $result ) || ! is_array( $result['address'] ?? null ) ) {
			return null;
		}

		$address      = $result['address'];
		$country_code = (string) ( $address['country_code'] ?? '' );
		$region_code  = (string) ( $address['ISO3166-2-lvl4'] ?? '' );
		if ( '' === $region_code && 'us' === strtolower( $country_code ) ) {
			$state       = VenueTimezoneResolver::normalizeUsState( (string) ( $address['state'] ?? '' ) );
			$region_code = '' !== $state ? 'US-' . $state : '';
		}

		return self::verified_region_match(
			array(
				'country_code' => $country_code,
				'region_code'  => $region_code,
			),
			$region
		);
	}

	/**
	 * Unlike forward address matching, a verified match requires region evidence.
	 */
	private static function verified_region_match( array $result, array $region ): ?bool {
		if ( ! self::geocode_result_matches_region( $result, $region['country'], $region['state'] ) ) {
			return false;
		}

		return self::geocode_result_has_region( $result, $region['state'] ) ? true : null;
	}

	private static function geocode_result_has_region( array $result, string $state_code ): bool {
		$required = '' !== $state_code ? 'region_code' : 'country_code';
		return ! empty( $result[ $required ] );
	}

	/**
	 * Last-resort approximate pin for a venue whose old pin is known wrong.
	 */
	private static function geocode_city_centroid( array $venue_data ): ?string {
		$city   = html_entity_decode( trim( (string) ( $venue_data['city'] ?? '' ) ) );
		$region = self::geocode_expected_region( $venue_data );
		if ( '' === $city ) {
			return null;
		}

		// Use city + state where available, always scoped by country.
		$state  = '' !== $region['state'] ? $region['state'] : trim( (string) ( $venue_data['state'] ?? '' ) );
		$query  = '' !== $state ? $city . ', ' . $state : $city;
		$result = NominatimClient::geocodeOne( $query, strtolower( $region['country'] ) );
		if ( is_wp_error( $result ) || true !== self::verified_region_match( $result, $region ) ) {
			return null;
		}

		$coordinates = $result['lat'] . ',' . $result['lng'];
		return null !== self::parse_coordinates( $coordinates ) ? $coordinates : null;
	}

	/**
	 * Whether a geocode result lies in the expected country/state.
	 *
	 * Missing data on either side is not a contradiction.
	 *
	 * @param array  $result       geocodeOne() result.
	 * @param string $country_code Expected ISO alpha-2, or ''.
	 * @param string $state_code   Expected US postal state, or ''.
	 * @return bool
	 */
	public static function geocode_result_matches_region( array $result, string $country_code, string $state_code ): bool {
		$result_country = strtoupper( (string) ( $result['country_code'] ?? '' ) );
		$result_region  = strtoupper( (string) ( $result['region_code'] ?? '' ) );

		if ( '' !== $country_code && '' !== $result_country && strtoupper( $country_code ) !== $result_country ) {
			return false;
		}

		if ( '' !== $state_code && '' !== $result_region && 'US-' . strtoupper( $state_code ) !== $result_region ) {
			return false;
		}

		return true;
	}

	/**
	 * Normalize address string for consistent comparison
	 *
	 * Strips suite/unit/apartment suffixes BEFORE running the
	 * street-suffix replacements so "3010 Minnehaha Ave STE 420"
	 * and "3010 Minnehaha Ave" collapse to the same key.
	 *
	 * @param string $address Raw address string
	 * @return string Normalized address for matching
	 */
	public static function normalize_address_for_matching( string $address ): string {
		static $memo = array();

		if ( isset( $memo[ $address ] ) ) {
			return $memo[ $address ];
		}

		if ( count( $memo ) >= self::ADDRESS_MEMO_LIMIT ) {
			$memo = array();
		}

		$memo[ $address ] = self::compute_normalized_address( $address );

		return $memo[ $address ];
	}

	/**
	 * Uncached implementation of normalize_address_for_matching().
	 *
	 * @param string $address Raw address string
	 * @return string Normalized address for matching
	 */
	private static function compute_normalized_address( string $address ): string {
		$address = strtolower( trim( $address ) );

		// Strip suite/unit/apartment/room suffixes that produce false
		// non-matches for the same physical street address. Runs first
		// so the downstream replacements operate on the cleaned street.
		// Two passes:
		//   1. Word-prefixed suffix tokens (ste, suite, unit, apt, …) — \b works.
		//   2. Bare `#NNN` style — handled separately because `#` is not a
		//      word character and \b would not anchor it.
		$address = preg_replace(
			'/\b(ste|suite|unit|apt|apartment|room|rm)\s*[a-z0-9\-]+\b/i',
			'',
			$address
		);
		$address = preg_replace( '/#\s*[a-z0-9\-]+/i', '', $address );

		// Strip a hyphenated unit suffix from the leading house-number token
		// ("515-B N. McDonough St." → "515 N. McDonough St."). Only a letter
		// suffix is stripped, so hyphenated house-number ranges ("36-38 Broad
		// St") survive intact (#803).
		$address = preg_replace( '/^(\d+)-[a-z]{1,2}\b/', '$1', $address );

		// Collapse spacing inside digit ranges ("9 - 17" → "9-17") so the
		// same hyphenated range compares equal regardless of spacing (#806).
		$address = preg_replace( '/(\d+)\s*-\s*(\d+)/', '$1-$2', $address );

		$replacements = array(
			// Trailing plurals singularize first so the abbreviation map below
			// canonicalizes them ("Streets" → "street" → "st") (#806).
			'/\bstreets\b/'   => 'street',
			'/\bavenues\b/'   => 'avenue',
			'/\broads\b/'     => 'road',
			'/\bstreet\b/'    => 'st',
			'/\bavenue\b/'    => 'ave',
			'/\bboulevard\b/' => 'blvd',
			'/\bdrive\b/'     => 'dr',
			'/\broad\b/'      => 'rd',
			'/\blane\b/'      => 'ln',
			'/\bcourt\b/'     => 'ct',
			'/\bsuite\b/'     => 'ste',
			'/\bapartment\b/' => 'apt',
			'/\bhighway\b/'   => 'hwy',
			'/\bparkway\b/'   => 'pkwy',
			'/\bplace\b/'     => 'pl',
			'/\bcircle\b/'    => 'cir',
			// Additional street-type words with standard abbreviations; way,
			// walk, loop, row, park, path, and run are already canonical
			// (#806).
			'/\bterrace\b/'   => 'ter',
			'/\btrail\b/'     => 'trl',
			'/\bsquare\b/'    => 'sq',
			'/\bcentre\b/'    => 'ctr',
			'/\bcenter\b/'    => 'ctr',
			'/\bcrossing\b/'  => 'xing',
			'/\bturnpike\b/'  => 'tpke',
			'/\bplaza\b/'     => 'plz',
			'/\balley\b/'     => 'aly',
			'/\broute\b/'     => 'rte',
		);

		// Bounded ordinal map (#803): "First Avenue" and "1st Avenue" are the
		// same street for matching purposes.
		foreach ( self::ORDINAL_ALIASES as $word => $ordinal ) {
			$replacements[ '/\b' . $word . '\b/' ] = $ordinal;
		}

		$replacements['/[.,#]/'] = '';

		foreach ( $replacements as $pattern => $replacement ) {
			$address = preg_replace( $pattern, $replacement, $address );
		}

		// Canonicalize directional tokens (#803), bounded so a street *named*
		// "West" is not rewritten: only a directional NOT immediately
		// followed by a street-type word is canonicalized. "100 West Street"
		// keeps 'west' (street named West), while "8504 S Congress Ave"
		// canonicalizes ('s' is followed by 'congress').
		$tokens = preg_split( '/\s+/', trim( $address ) );
		if ( ! is_array( $tokens ) ) {
			$tokens = array();
		}
		foreach ( $tokens as $i => $token ) {
			// "saint" immediately after a house number (or house number +
			// directional) is the "st" street token: "111 Saint Claude Rd" =
			// "111 St Claude Rd" (#806). Elsewhere it is left untouched, as
			// a leading "Saint" may be a proper place name.
			if ( 'saint' === $token && $i > 0 ) {
				$prev = $tokens[ $i - 1 ];
				if ( 1 === preg_match( '/^\d/', $prev ) || isset( self::DIRECTIONAL_ALIASES[ $prev ] ) ) {
					$tokens[ $i ] = 'st';
				}
			}

			if ( ! isset( self::DIRECTIONAL_ALIASES[ $token ] ) ) {
				continue;
			}

			if ( isset( $tokens[ $i + 1 ] ) && in_array( $tokens[ $i + 1 ], self::STREET_TYPE_TOKENS, true ) ) {
				continue;
			}

			$tokens[ $i ] = self::DIRECTIONAL_ALIASES[ $token ];
		}
		$address = implode( ' ', $tokens );

		// Collapse whitespace and strip stray trailing separators
		// (suite-suffix removal can leave a dangling comma).
		$address = preg_replace( '/\s+/', ' ', trim( $address ) );
		$address = trim( $address, ' ,-' );

		return $address;
	}

	/**
	 * Build the get_terms() args that narrow address-match candidates (#4029).
	 *
	 * find_venue_by_address() only accepts a venue whose trimmed, lowercased
	 * city equals the incoming city, or whose street and postal code match
	 * (has_matching_street_and_postal_code(), #3903). Both rules require the
	 * stored value to contain the incoming value, so a LIKE on the trimmed
	 * input is a strict superset of every venue the PHP loop could accept:
	 * it tolerates surrounding whitespace in stored meta, and MySQL's
	 * case-insensitive collation folds at least as much as strtolower().
	 * The full matching rules still run unchanged on the narrowed set.
	 *
	 * @param string $city Incoming city.
	 * @param string $zip  Incoming verified postal code ('' when absent or unverified).
	 * @return array<string, mixed>
	 */
	public static function address_candidate_query_args( string $city, string $zip = '' ): array {
		$candidates = array(
			'relation' => 'OR',
			array(
				'key'     => self::$meta_fields['city'],
				'value'   => trim( $city ),
				'compare' => 'LIKE',
			),
		);

		$zip = trim( $zip );
		if ( '' !== $zip ) {
			$candidates[] = array(
				'key'     => self::$meta_fields['zip'],
				'value'   => $zip,
				'compare' => 'LIKE',
			);
		}

		return array(
			'taxonomy'   => 'venue',
			'hide_empty' => false,
			'meta_query' => array(
				'relation' => 'AND',
				array(
					'key'     => self::$meta_fields['city'],
					'compare' => 'EXISTS',
				),
				$candidates,
			),
		);
	}

	/**
	 * Find existing venue by address and geographic context.
	 *
	 * @param string $address Street address.
	 * @param string $city City name.
	 * @param string $state State or region, when supplied.
	 * @param string $country Country, when supplied.
	 * @param string $zip Postal code; equal street and postal evidence permits differing cities.
	 * @param string $venue_name Incoming venue name; breaks a tie between several
	 *                           terms at the address only when exactly one shares
	 *                           the name's variant key (#4292).
	 * @return int|null Term ID if found, null otherwise
	 */
	public static function find_venue_by_address(
		string $address,
		string $city,
		string $state = '',
		string $country = '',
		string $zip = '',
		string $venue_name = ''
	): ?int {
		if ( empty( $address ) || empty( $city ) || ! self::address_has_street_component( $address ) ) {
			return null;
		}

		$normalized_address = self::normalize_address_for_matching( $address );
		$normalized_city    = strtolower( trim( $city ) );
		$street_key         = self::street_identity_key( $address );
		$zip                = trim( $zip );
		$venue_data         = array(
			'address' => $address,
			'city'    => $city,
			'state'   => $state,
			'country' => $country,
			'zip'     => $zip,
		);

		$venues = get_terms( self::address_candidate_query_args( $city, $zip ) );

		if ( ! is_array( $venues ) || empty( $venues ) ) {
			return null;
		}

		$matches = array();

		foreach ( $venues as $venue ) {
			if ( ! $venue instanceof \WP_Term ) {
				continue;
			}

			$venue_address = get_term_meta( $venue->term_id, '_venue_address', true );
			$venue_city    = get_term_meta( $venue->term_id, '_venue_city', true );

			if ( empty( $venue_address ) || empty( $venue_city ) ) {
				continue;
			}

			$venue_normalized_city = strtolower( trim( $venue_city ) );
			// LIKE is deliberately a superset. Reject substring-only city/zip
			// hits before any stored-address normalization or street matching.
			if ( $venue_normalized_city !== $normalized_city
				&& ( '' === $zip || $zip !== trim( (string) get_term_meta( $venue->term_id, self::$meta_fields['zip'], true ) ) ) ) {
				continue;
			}

			$street_and_postal_match  = $venue_normalized_city !== $normalized_city
				&& self::has_matching_street_and_postal_code( (int) $venue->term_id, $venue_data );
			$venue_normalized_address = self::normalize_address_for_matching( $venue_address );

			if ( self::address_has_street_component( $venue_address ) &&
				( $venue_normalized_address === $normalized_address || $street_key === self::street_identity_key( $venue_address ) || self::normalized_address_is_subset( $normalized_address, $venue_normalized_address ) ) &&
				( $venue_normalized_city === $normalized_city || $street_and_postal_match ) &&
				! self::has_geographic_conflict(
					$venue->term_id,
					$venue_data
				) ) {
				$matches[] = $venue->term_id;
			}
		}

		if ( 1 === count( $matches ) ) {
			return $matches[0];
		}

		// Several terms at one address are usually rooms of one building
		// ("Off the Rails" and "Off The Rails Outdoors"). The incoming name
		// picks one only when exactly one term shares its variant key;
		// otherwise there is no guess (#3966, #4292).
		if ( count( $matches ) > 1 && '' !== trim( $venue_name ) ) {
			$terms = array();
			foreach ( $matches as $term_id ) {
				$term = get_term( (int) $term_id, 'venue' );
				if ( $term instanceof \WP_Term ) {
					$terms[] = $term;
				}
			}
			$same_key = self::single_same_variant_key( $venue_name, $terms, $venue_data );
			if ( $same_key ) {
				return (int) $same_key->term_id;
			}
		}

		return null;
	}

	/**
	 * Retrieves complete venue data with all canonical meta fields populated
	 */
	public static function get_venue_data( $term_id ) {
		$term = get_term( $term_id, 'venue' );
		if ( ! $term || is_wp_error( $term ) ) {
			return array();
		}

		$venue_data = array(
			'name'        => $term->name,
			'term_id'     => $term_id,
			'slug'        => $term->slug,
			'description' => $term->description,
		);

		foreach ( self::$meta_fields as $data_key => $meta_key ) {
			$value                   = get_term_meta( $term_id, $meta_key, true );
			$venue_data[ $data_key ] = 'logo_attachment_id' === $data_key ? absint( $value ) : $value;
		}
		$venue_data['logo'] = self::resolve_venue_logo( $venue_data['logo_attachment_id'] );

		return $venue_data;
	}

	/**
	 * Resolve a current-site image attachment into public venue logo data.
	 *
	 * The attachment ID remains the source of truth. A missing, deleted, or no
	 * longer usable attachment resolves to null without preserving a stale URL.
	 *
	 * @param int $attachment_id Current-site WordPress attachment ID.
	 * @return array{attachment_id:int,site_id:int,url:string,alt:string,mime_type:string,width:int,height:int}|null
	 */
	public static function resolve_venue_logo( int $attachment_id ): ?array {
		if ( $attachment_id < 1 ) {
			return null;
		}

		$attachment = get_post( $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type || 'trash' === $attachment->post_status || ! wp_attachment_is_image( $attachment ) ) {
			return null;
		}

		$url = wp_get_attachment_url( $attachment_id );
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		$metadata = is_array( $metadata ) ? $metadata : array();

		return array(
			'attachment_id' => $attachment_id,
			'site_id'       => get_current_blog_id(),
			'url'           => $url,
			'alt'           => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'mime_type'     => (string) $attachment->post_mime_type,
			'width'         => absint( $metadata['width'] ?? 0 ),
			'height'        => absint( $metadata['height'] ?? 0 ),
		);
	}

	/**
	 * Generate formatted address string from venue meta fields
	 *
	 * @param int $term_id Venue term ID
	 * @return string Formatted address string
	 */
	public static function get_formatted_address( $term_id, ?array $venue_data = null ) {
		if ( null === $venue_data ) {
			$venue_data = self::get_venue_data( $term_id );
		}

		$address_parts = array();

		if ( ! empty( $venue_data['address'] ) ) {
			$address_parts[] = $venue_data['address'];
		}

		$city_state = array();
		if ( ! empty( $venue_data['city'] ) ) {
			$city_state[] = $venue_data['city'];
		}
		if ( ! empty( $venue_data['state'] ) ) {
			$city_state[] = $venue_data['state'];
		}

		if ( ! empty( $city_state ) ) {
			$address_parts[] = implode( ', ', $city_state );
		}

		if ( ! empty( $venue_data['zip'] ) ) {
			$address_parts[] = $venue_data['zip'];
		}

		return implode( ', ', $address_parts );
	}

	public static function get_all_venues() {
		$venues = get_terms(
			array(
				'taxonomy'   => 'venue',
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $venues ) ) {
			return array();
		}

		$venue_data = array();
		foreach ( $venues as $venue ) {
			$venue_data[] = self::get_venue_data( $venue->term_id );
		}

		return $venue_data;
	}

	public static function get_venues_by_event_count( $min_events = 1 ) {
		$venues = get_terms(
			array(
				'taxonomy'   => 'venue',
				'hide_empty' => true,
				'number'     => 0,
			)
		);

		if ( is_wp_error( $venues ) ) {
			return array();
		}

		$venue_data = array();
		foreach ( $venues as $venue ) {
			if ( $venue->count >= $min_events ) {
				$venue_data[] = self::get_venue_data( $venue->term_id );
			}
		}

		return $venue_data;
	}

	private static function init_admin_hooks() {
		add_filter( 'wp_update_term_parent', array( VenueProfileMutations::class, 'guardNativeTermEdit' ), 10, 3 );
		add_filter( 'wp_update_term_data', array( VenueProfileMutations::class, 'serializeNativeTermEdit' ), 10, 3 );
		add_action( 'saved_venue', array( VenueProfileMutations::class, 'endNativeTermEdit' ), 99 );

		add_action( 'venue_add_form_fields', array( __CLASS__, 'add_venue_form_fields' ) );

		add_action( 'venue_edit_form_fields', array( __CLASS__, 'edit_venue_form_fields' ) );

		add_action( 'created_venue', array( __CLASS__, 'save_venue_meta' ) );

		add_action( 'edited_venue', array( __CLASS__, 'save_venue_meta' ) );

		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_term_edit_assets' ) );
	}
	public static function add_venue_form_fields( $taxonomy ) {
		foreach ( self::$meta_fields as $key => $meta_key ) {
			$label = self::$field_labels[ $key ] ?? ucfirst( $key );
			echo '<div class="form-field">';
			echo "<label for='$meta_key'>$label</label>";

			if ( 'tier' === $key ) {
				self::render_venue_tier_select( '' );
			} elseif ( 'address' === $key ) {
				echo "<input type='text' name='$meta_key' id='$meta_key' value='' class='regular-text venue-address-autocomplete' ";
				echo "data-city-field='_venue_city' data-state-field='_venue_state' data-zip-field='_venue_zip' data-country-field='_venue_country' />";
			} else {
				echo "<input type='text' name='$meta_key' id='$meta_key' value='' class='regular-text' />";
			}

			echo '</div>';
		}
	}

	public static function edit_venue_form_fields( $term ) {
		foreach ( self::$meta_fields as $key => $meta_key ) {
			$label = self::$field_labels[ $key ] ?? ucfirst( $key );
			$value = get_term_meta( $term->term_id, $meta_key, true );
			echo '<tr class="form-field">';
			echo "<th scope='row'><label for='$meta_key'>$label</label></th>";

			if ( 'tier' === $key ) {
				echo '<td>';
				self::render_venue_tier_select( (string) $value );
				echo '</td>';
			} elseif ( 'address' === $key ) {
				echo "<td><input type='text' name='$meta_key' id='$meta_key' value='" . esc_attr( $value ) . "' class='regular-text venue-address-autocomplete' ";
				echo "data-city-field='_venue_city' data-state-field='_venue_state' data-zip-field='_venue_zip' data-country-field='_venue_country' /></td>";
			} else {
				echo "<td><input type='text' name='$meta_key' id='$meta_key' value='" . esc_attr( $value ) . "' class='regular-text' /></td>";
			}

			echo '</tr>';
		}
	}

	/**
	 * Render the closed-vocabulary tier select used on both venue term screens.
	 *
	 * The empty option is "Unclassified" — an empty stored value is valid and
	 * is the default state for every venue. Save handling rides the existing
	 * save_venue_meta() loop (the select always submits `_venue_tier`, so
	 * choosing Unclassified clears the value).
	 *
	 * @param string $selected_value Currently stored tier slug.
	 */
	private static function render_venue_tier_select( string $selected_value ): void {
		echo "<select name='" . esc_attr( self::TIER_META_KEY ) . "' id='" . esc_attr( self::TIER_META_KEY ) . "'>";
		echo '<option value="">' . esc_html__( 'Unclassified', 'data-machine-events' ) . '</option>';

		foreach ( self::get_venue_tier_vocabulary() as $slug => $label ) {
			echo '<option value="' . esc_attr( $slug ) . '"' . selected( $selected_value, $slug, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select>';
	}

	public static function save_venue_meta( $term_id ) {
		if ( VenueProfileMutations::isInternalTermUpdate() ) {
			return;
		}

		$changes = array();

		foreach ( self::$meta_fields as $key => $meta_key ) {
			if ( isset( $_POST[ $meta_key ] ) ) {
				$changes[ $key ] = wp_unslash( $_POST[ $meta_key ] );
			}
		}

		if ( ! empty( $changes ) ) {
			VenueProfileMutations::updateSystem( (int) $term_id, $changes );
		}
	}

	public static function enqueue_term_edit_assets( $hook ) {
		if ( 'term.php' !== $hook && 'edit-tags.php' !== $hook ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'venue' !== $screen->taxonomy ) {
			return;
		}

		wp_enqueue_script(
			'data-machine-events-venue-autocomplete',
			DATA_MACHINE_EVENTS_PLUGIN_URL . 'assets/js/venue-autocomplete.js',
			array(),
			(string) filemtime( DATA_MACHINE_EVENTS_PLUGIN_DIR . 'assets/js/venue-autocomplete.js' ),
			true
		);

		// Localize the outbound Nominatim User-Agent off the deploying site host
		// so the client never announces one hard-coded site to OSM.
		wp_localize_script(
			'data-machine-events-venue-autocomplete',
			'dmEventsVenueAutocomplete',
			array(
				'userAgent' => NominatimClient::userAgent(),
			)
		);

		wp_enqueue_style(
			'data-machine-events-venue-autocomplete',
			DATA_MACHINE_EVENTS_PLUGIN_URL . 'assets/css/venue-autocomplete.css',
			array(),
			(string) filemtime( DATA_MACHINE_EVENTS_PLUGIN_DIR . 'assets/css/venue-autocomplete.css' )
		);
	}
}
