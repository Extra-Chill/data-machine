<?php
/**
 * PublishWordPressAbility taxonomy assignment tests.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\Publish\PublishWordPressAbility;
use DataMachine\Core\Steps\Publish\Handlers\WordPress\WordPress;
use WP_UnitTestCase;

class PublishWordPressAbilityTaxonomyTest extends WP_UnitTestCase {

	private const TAXONOMY = 'region';

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		register_taxonomy( self::TAXONOMY, array( 'post' ), array( 'public' => true ) );
	}

	public function tear_down(): void {
		remove_all_filters( 'datamachine_taxonomy_assign_value' );
		unregister_taxonomy( self::TAXONOMY );
		parent::tear_down();
	}

	public function test_filter_rewrites_value_and_runs_once_per_taxonomy(): void {
		$calls = array();
		add_filter(
			'datamachine_taxonomy_assign_value',
			static function ( $value, $taxonomy, $post_id ) use ( &$calls ) {
				$calls[] = array( $value, $taxonomy, $post_id );
				return self::TAXONOMY === $taxonomy ? 'North' : $value;
			},
			10,
			3
		);

		$result = $this->publish(
			array(
				self::TAXONOMY => array( 'Nrth', 'Up north' ),
				'post_tag'     => 'News',
			)
		);

		$this->assertSame(
			array(
				array( array( 'Nrth', 'Up north' ), self::TAXONOMY, $result['post_id'] ),
				array( 'News', 'post_tag', $result['post_id'] ),
			),
			$calls
		);
		$this->assertSame( array( 'North' ), $this->assigned( $result ) );
		$this->assertSame( array( 'North' ), $this->all_terms() );
	}

	/**
	 * @dataProvider empty_values
	 *
	 * @param mixed $empty_value Value returned by the filter.
	 */
	public function test_filter_refuses_value_and_post_still_publishes( $empty_value ): void {
		add_filter( 'datamachine_taxonomy_assign_value', static fn() => $empty_value );

		$result = $this->publish( array( self::TAXONOMY => 'Invented' ) );

		$this->assertSame( 'publish', get_post_status( $result['post_id'] ) );
		$this->assert_nothing_assigned( $result );
	}

	public static function empty_values(): array {
		return array(
			'string' => array( '' ),
			'null'   => array( null ),
			'array'  => array( array() ),
		);
	}

	/**
	 * @dataProvider reserved_values
	 *
	 * @param mixed $value Reserved value.
	 */
	public function test_reserved_mode_is_never_a_term( $value ): void {
		$this->assert_nothing_assigned( $this->publish( array( self::TAXONOMY => $value ) ) );
	}

	/**
	 * @dataProvider reserved_values
	 *
	 * @param mixed $value Reserved value.
	 */
	public function test_reserved_mode_returned_by_filter_is_never_a_term( $value ): void {
		add_filter( 'datamachine_taxonomy_assign_value', static fn() => $value );

		$this->assert_nothing_assigned( $this->publish( array( self::TAXONOMY => 'North' ) ) );
	}

	public static function reserved_values(): array {
		return array(
			'ai_decides' => array( 'ai_decides' ),
			'skip'       => array( 'skip' ),
			'padded'     => array( ' ai_decides ' ),
			'list'       => array( array( 'skip', 'ai_decides' ) ),
		);
	}

	public function test_existing_reserved_mode_term_is_not_assigned(): void {
		self::factory()->term->create(
			array(
				'taxonomy' => self::TAXONOMY,
				'name'     => 'ai_decides',
			)
		);

		$result = $this->publish( array( self::TAXONOMY => array( 'ai_decides', 'North' ) ) );

		$this->assertSame( array( 'North' ), $this->assigned( $result ) );
	}

	public function test_term_id_name_and_slug_resolve_to_the_existing_term(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => self::TAXONOMY,
				'name'     => 'North Region',
				'slug'     => 'far-north',
			)
		);

		foreach ( array( $term_id, (string) $term_id, 'North Region', 'far-north' ) as $value ) {
			$result = $this->publish( array( self::TAXONOMY => $value ) );

			$this->assertSame(
				array(
					'success'  => true,
					'term_ids' => array( $term_id ),
				),
				$result['taxonomy_results'][ self::TAXONOMY ]
			);
			$this->assertSame( array( 'North Region' ), $this->assigned( $result ) );
		}

		$this->assertSame( array( 'North Region' ), $this->all_terms() );
	}

	public function test_missing_term_is_created(): void {
		$result = $this->publish( array( self::TAXONOMY => array( 'East', 'West' ) ) );

		$this->assertTrue( $result['taxonomy_results'][ self::TAXONOMY ]['success'] );
		$this->assertCount( 2, $result['taxonomy_results'][ self::TAXONOMY ]['term_ids'] );
		$this->assertSame( array( 'East', 'West' ), $this->assigned( $result ) );
	}

	public function test_missing_integer_term_id_is_an_error_and_not_a_new_term(): void {
		$result = $this->publish( array( self::TAXONOMY => 999999 ) );

		$this->assertSame( 'term_not_found', $result['taxonomy_results'][ self::TAXONOMY ]['errors'][0]['code'] );
		$this->assertSame( array(), $this->all_terms() );
	}

	public function test_term_error_is_reported_and_other_terms_are_assigned(): void {
		add_filter(
			'pre_insert_term',
			static fn( $term ) => 'Broken' === $term ? new \WP_Error( 'term_refused', 'Term refused.' ) : $term
		);

		$result     = $this->publish( array( self::TAXONOMY => array( 'Broken', 'North' ) ) );
		$assignment = $result['taxonomy_results'][ self::TAXONOMY ];

		$this->assertTrue( $result['success'] );
		$this->assertSame( array( 'success', 'term_ids', 'errors' ), array_keys( $assignment ) );
		$this->assertFalse( $assignment['success'] );
		$this->assertCount( 1, $assignment['term_ids'] );
		$this->assertSame(
			array(
				array(
					'code'    => 'term_refused',
					'message' => 'Term refused.',
					'term'    => 'Broken',
				),
			),
			$assignment['errors']
		);
		$this->assertSame( array( 'North' ), $this->assigned( $result ) );
		$this->assertContains( 'warning', array_column( $result['logs'], 'level' ) );
	}

	public function test_unknown_taxonomy_is_reported(): void {
		$result     = $this->publish( array( 'missing_taxonomy' => 'North' ) );
		$assignment = $result['taxonomy_results']['missing_taxonomy'];

		$this->assertTrue( $result['success'] );
		$this->assertFalse( $assignment['success'] );
		$this->assertSame( array(), $assignment['term_ids'] );
		$this->assertSame( 'invalid_taxonomy', $assignment['errors'][0]['code'] );
	}

	public function test_publish_handler_filters_ai_values_and_never_names_a_term_after_a_stale_preselected_id(): void {
		$filtered = array();
		add_filter(
			'datamachine_taxonomy_assign_value',
			static function ( $value, $taxonomy ) use ( &$filtered ) {
				$filtered[ $taxonomy ][] = $value;
				return $value;
			},
			10,
			2
		);

		$execute = new \ReflectionMethod( WordPress::class, 'executePublish' );
		$result  = $execute->invoke(
			new WordPress(),
			array(
				'title'   => 'Handler post',
				'content' => '<p>Body.</p>',
				'tags'    => array( 'News', 'ai_decides' ),
			),
			array(
				'post_type'                                => 'post',
				'post_status'                              => 'publish',
				'dedup_enabled'                            => false,
				'taxonomy_post_tag_selection'              => 'ai_decides',
				'taxonomy_' . self::TAXONOMY . '_selection' => '999999',
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( array( array( 'News', 'ai_decides' ) ), $filtered['post_tag'] );
		$this->assertSame(
			array( 'News' ),
			wp_get_object_terms( $result['data']['post_id'], 'post_tag', array( 'fields' => 'names' ) )
		);
		$this->assertFalse( get_term_by( 'name', 'ai_decides', 'post_tag' ) );
		$this->assertFalse( $result['data']['taxonomy_results'][ self::TAXONOMY ]['success'] );
		$this->assertSame( array(), $this->all_terms() );
	}

	private function publish( array $taxonomies ): array {
		$result = ( new PublishWordPressAbility() )->execute(
			array(
				'title'       => 'Taxonomy post',
				'content'     => '<p>Body.</p>',
				'post_type'   => 'post',
				'post_status' => 'publish',
				'taxonomies'  => $taxonomies,
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );

		return $result;
	}

	private function assert_nothing_assigned( array $result ): void {
		$this->assertSame(
			array(
				'success'  => true,
				'term_ids' => array(),
			),
			$result['taxonomy_results'][ self::TAXONOMY ]
		);
		$this->assertSame( array(), $this->assigned( $result ) );
		$this->assertSame( array(), $this->all_terms() );
	}

	private function assigned( array $result ): array {
		return wp_get_object_terms( $result['post_id'], self::TAXONOMY, array( 'fields' => 'names' ) );
	}

	private function all_terms(): array {
		return get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'names',
			)
		);
	}
}
