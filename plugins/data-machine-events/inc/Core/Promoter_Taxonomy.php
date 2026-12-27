<?php
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found,WordPress.Security.NonceVerification.Missing -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
/**
 * Promoter Taxonomy Registration and Management
 *
 * Provides promoter taxonomy for events with metadata support.
 * Maps to Schema.org "organizer" property for structured data output.
 * Simpler than Venue_Taxonomy - no geocoding, exact name matching only.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Promoter_Taxonomy {

	/** @var array<string,string> */
	public static array $meta_fields = array(
		'url'  => '_promoter_url',
		'type' => '_promoter_type',
	);

	/** @var array<string,string> */
	private static array $type_options = array(
		'Organization' => 'Organization',
		'Person'       => 'Person',
	);

	public static function register() {
		self::register_promoter_taxonomy();
		self::init_admin_hooks();
	}

	private static function register_promoter_taxonomy() {
		if ( taxonomy_exists( 'promoter' ) ) {
			register_taxonomy_for_object_type( 'promoter', Event_Post_Type::POST_TYPE );
		} else {
			register_taxonomy(
				'promoter',
				array( Event_Post_Type::POST_TYPE ),
				array(
					'hierarchical'      => false,
					'labels'            => array(
						'name'          => _x( 'Promoters', 'taxonomy general name', 'data-machine-events' ),
						'singular_name' => _x( 'Promoter', 'taxonomy singular name', 'data-machine-events' ),
						'search_items'  => __( 'Search Promoters', 'data-machine-events' ),
						'all_items'     => __( 'All Promoters', 'data-machine-events' ),
						'edit_item'     => __( 'Edit Promoter', 'data-machine-events' ),
						'update_item'   => __( 'Update Promoter', 'data-machine-events' ),
						'add_new_item'  => __( 'Add New Promoter', 'data-machine-events' ),
						'new_item_name' => __( 'New Promoter Name', 'data-machine-events' ),
						'menu_name'     => __( 'Promoters', 'data-machine-events' ),
					),
					'show_ui'           => true,
					'show_in_menu'      => true,
					'show_admin_column' => true,
					'query_var'         => true,
					'rewrite'           => array( 'slug' => 'promoter' ),
					'show_in_rest'      => true,
				)
			);
		}

		register_taxonomy_for_object_type( 'promoter', Event_Post_Type::POST_TYPE );
	}

	/**
	 * Find or create a promoter with given name and metadata
	 *
	 * Composes Data Machine's resolve-term ability with merge-term-meta in either
	 * fill_empty or overwrite mode depending on whether the term existed).
	 *
	 * @param string $promoter_name Promoter name (or numeric ID / slug — resolver matches all three)
	 * @param array  $promoter_data Promoter metadata (url, type, description)
	 * @return array Array with keys: term_id, was_created
	 */
	public static function find_or_create_promoter( $promoter_name, $promoter_data = array() ) {
		// Decode entities before resolution/creation (issue #844): the
		// organizer name becomes the term name, and an entity-bearing string
		// would create a distinct, mis-named term.
		$promoter_name = trim( TextNormalization::decode_entities( (string) $promoter_name ) );

		if ( '' === $promoter_name ) {
			return array(
				'term_id'     => null,
				'was_created' => false,
			);
		}

		$term_args = array();
		if ( ! empty( $promoter_data['description'] ) ) {
			$term_args['description'] = $promoter_data['description'];
		}

		$resolve_ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'datamachine/resolve-term' ) : null;
		if ( ! $resolve_ability ) {
			do_action( 'datamachine_log', 'error', 'A compatible Data Machine version is required: datamachine/resolve-term is unavailable.' );
			return array(
				'term_id'     => null,
				'was_created' => false,
			);
		}

		$resolved = $resolve_ability->execute(
			array(
				'identifier' => $promoter_name,
				'taxonomy'   => 'promoter',
				'create'     => true,
				'args'       => $term_args,
			)
		);
		if ( is_wp_error( $resolved ) ) {
			$resolved = array(
				'success' => false,
				'error'   => $resolved->get_error_message(),
			);
		}

		if ( empty( $resolved['success'] ) ) {
			do_action(
				'datamachine_log',
				'error',
				'Failed to resolve promoter term',
				array(
					'promoter_name' => $promoter_name,
					'error'         => $resolved['error'] ?? 'unknown',
				)
			);
			return array(
				'term_id'     => null,
				'was_created' => false,
			);
		}

		$term_id     = (int) $resolved['term_id'];
		$was_created = ! empty( $resolved['created'] );

		// An alias identifies the promoter, but does not authorize editing the target's profile.
		if ( empty( $resolved['alias_used'] ) && ! empty( $promoter_data ) ) {
			$strategy = $was_created ? VenueProfileMutations::STRATEGY_OVERWRITE : VenueProfileMutations::STRATEGY_FILL_EMPTY;

			// Description was already applied by resolve-term on the create
			// path (via wp_insert_term args). Only the existing-term path needs
			// the merge to consider description, in fill_empty mode.
			$merge_description = ( ! $was_created && isset( $promoter_data['description'] ) )
				? (string) $promoter_data['description']
				: null;

			self::merge_promoter_meta( $term_id, $promoter_data, $strategy, $merge_description );
		}

		return array(
			'term_id'     => $term_id,
			'was_created' => $was_created,
		);
	}

	/**
	 * Update promoter term meta with promoter data
	 *
	 * Thin wrapper over merge-term-meta for backwards compatibility with
	 * any external callers. Uses the overwrite strategy to preserve the
	 * historical "write every supplied field" semantics.
	 *
	 * @param int   $term_id       Promoter term ID
	 * @param array $promoter_data Promoter data array
	 * @return bool Success status
	 */
	public static function update_promoter_meta( $term_id, $promoter_data ) {
		if ( ! $term_id ) {
			return false;
		}

		$result = self::merge_promoter_meta( (int) $term_id, $promoter_data, 'overwrite' );

		return ! empty( $result['success'] );
	}

	/** Execute the public term-meta contract and fail explicitly when unavailable. */
	private static function merge_promoter_meta( int $term_id, array $data, string $strategy, ?string $description = null ): array {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'datamachine/merge-term-meta' ) : null;
		if ( ! $ability ) {
			do_action( 'datamachine_log', 'error', 'A compatible Data Machine version is required: datamachine/merge-term-meta is unavailable.' );
			return array(
				'success' => false,
				'error'   => 'datamachine/merge-term-meta is unavailable',
			);
		}

		$input = array(
			'term_id'   => $term_id,
			'taxonomy'  => 'promoter',
			'data'      => $data,
			'field_map' => self::$meta_fields,
			'strategy'  => $strategy,
		);
		if ( null !== $description ) {
			$input['description'] = $description;
		}

		$result = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			return array(
				'success' => false,
				'error'   => $result->get_error_message(),
			);
		}

		return is_array( $result ) ? $result : array(
			'success' => false,
			'error'   => 'incompatible ability result',
		);
	}

	/**
	 * Retrieves complete promoter data with all meta fields populated
	 *
	 * @param int $term_id Promoter term ID
	 * @return array Promoter data
	 */
	public static function get_promoter_data( $term_id ) {
		$term = get_term( $term_id, 'promoter' );
		if ( ! $term || is_wp_error( $term ) ) {
			return array();
		}

		$promoter_data = array(
			'name'        => $term->name,
			'term_id'     => $term_id,
			'slug'        => $term->slug,
			'description' => $term->description,
		);

		foreach ( self::$meta_fields as $data_key => $meta_key ) {
			$promoter_data[ $data_key ] = get_term_meta( $term_id, $meta_key, true );
		}

		return $promoter_data;
	}

	/**
	 * Get all promoters
	 *
	 * @return array Array of promoter data
	 */
	public static function get_all_promoters() {
		$promoters = get_terms(
			array(
				'taxonomy'   => 'promoter',
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $promoters ) ) {
			return array();
		}

		$promoter_data = array();
		foreach ( $promoters as $promoter ) {
			$promoter_data[] = self::get_promoter_data( $promoter->term_id );
		}

		return $promoter_data;
	}

	/**
	 * Get promoters for dropdown options
	 *
	 * @return array Array of term_id => name for select fields
	 */
	public static function get_promoter_options() {
		$promoters = get_terms(
			array(
				'taxonomy'   => 'promoter',
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $promoters ) ) {
			return array();
		}

		$options = array();
		foreach ( $promoters as $promoter ) {
			$options[ $promoter->term_id ] = $promoter->name;
		}

		return $options;
	}

	private static function init_admin_hooks() {
		add_action( 'promoter_add_form_fields', array( __CLASS__, 'add_promoter_form_fields' ) );
		add_action( 'promoter_edit_form_fields', array( __CLASS__, 'edit_promoter_form_fields' ) );
		add_action( 'created_promoter', array( __CLASS__, 'save_promoter_meta' ) );
		add_action( 'edited_promoter', array( __CLASS__, 'save_promoter_meta' ) );
	}
	public static function add_promoter_form_fields( $taxonomy ) {
		?>
		<div class="form-field">
			<label for="_promoter_url"><?php esc_html_e( 'Website', 'data-machine-events' ); ?></label>
			<input type="url" name="_promoter_url" id="_promoter_url" value="" class="regular-text" />
			<p class="description"><?php esc_html_e( 'The promoter website URL.', 'data-machine-events' ); ?></p>
		</div>
		<div class="form-field">
			<label for="_promoter_type"><?php esc_html_e( 'Type', 'data-machine-events' ); ?></label>
			<select name="_promoter_type" id="_promoter_type">
				<?php foreach ( self::$type_options as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<p class="description"><?php esc_html_e( 'Organization or Person (for Schema.org).', 'data-machine-events' ); ?></p>
		</div>
		<?php
	}

	public static function edit_promoter_form_fields( $term ) {
		$url  = get_term_meta( $term->term_id, '_promoter_url', true );
		$type = get_term_meta( $term->term_id, '_promoter_type', true );
		?>
		<tr class="form-field">
			<th scope="row"><label for="_promoter_url"><?php esc_html_e( 'Website', 'data-machine-events' ); ?></label></th>
			<td>
				<input type="url" name="_promoter_url" id="_promoter_url" value="<?php echo esc_url( $url ); ?>" class="regular-text" />
				<p class="description"><?php esc_html_e( 'The promoter website URL.', 'data-machine-events' ); ?></p>
			</td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="_promoter_type"><?php esc_html_e( 'Type', 'data-machine-events' ); ?></label></th>
			<td>
				<select name="_promoter_type" id="_promoter_type">
					<?php foreach ( self::$type_options as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'Organization or Person (for Schema.org).', 'data-machine-events' ); ?></p>
			</td>
		</tr>
		<?php
	}

	public static function save_promoter_meta( $term_id ) {
		if ( isset( $_POST['_promoter_url'] ) ) {
			update_term_meta( $term_id, '_promoter_url', esc_url_raw( wp_unslash( $_POST['_promoter_url'] ) ) );
		}
		if ( isset( $_POST['_promoter_type'] ) ) {
			$type = sanitize_text_field( wp_unslash( $_POST['_promoter_type'] ) );
			if ( array_key_exists( $type, self::$type_options ) ) {
				update_term_meta( $term_id, '_promoter_type', $type );
			}
		}
	}
}
