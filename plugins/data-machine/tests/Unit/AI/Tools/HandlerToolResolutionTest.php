<?php
/**
 * Tests for handler tool resolution via the unified `datamachine_tools` registry.
 *
 * Covers the `_handler_callable` protocol that replaced the legacy
 * `chubes_ai_tools` filter:
 *
 *  - Exact slug matching (`'handler' => 'wp_publish'`)
 *  - Cross-cutting type and category matching
 *  - Per-scope caching
 *  - Pipeline gather flow through ToolPolicyResolver
 *
 * @package DataMachine\Tests\Unit\AI\Tools
 */

namespace DataMachine\Tests\Unit\AI\Tools;

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Engine\AI\Tools\ToolManager;
use DataMachine\Engine\AI\Tools\ToolPolicyResolver;
use WP_UnitTestCase;

class HandlerToolResolutionTest extends WP_UnitTestCase {

	private ToolManager $tool_manager;
	private static ?array $filter_baseline = null;

	public function set_up(): void {
		parent::set_up();
		self::$filter_baseline ??= self::capture_filter_ids();
		datamachine_register_capabilities();

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		ToolManager::clearCache();
		$this->tool_manager = new ToolManager();
	}

	public function tear_down(): void {
		self::remove_test_filters();
		ToolManager::clearCache();
		parent::tear_down();
	}

	private static function capture_filter_ids(): array {
		global $wp_filter;
		$ids = array();
		foreach ( array( 'datamachine_handlers', 'datamachine_step_types', 'datamachine_tools' ) as $hook ) {
			$ids[ $hook ] = array();
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				$ids[ $hook ][ $priority ] = array_keys( $callbacks );
			}
		}
		return $ids;
	}

	private static function remove_test_filters(): void {
		global $wp_filter;
		if ( null === self::$filter_baseline ) {
			return;
		}
		foreach ( self::$filter_baseline as $hook => $baseline ) {
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				$known = $baseline[ $priority ] ?? array();
				foreach ( $callbacks as $id => $callback ) {
					if ( ! in_array( $id, $known, true ) ) {
						remove_filter( $hook, $callback['function'], $priority );
					}
				}
			}
		}
	}

	// ============================================
	// EXACT SLUG MATCHING
	// ============================================

	public function test_resolves_handler_tool_with_exact_slug_match(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['__handler_tools_widget_publish'] = array(
					'_handler_callable' => static function ( $slug, $config, $engine ) {
						return array(
							'widget_publish' => array(
								'description' => 'Publish to widget',
								'parameters'  => array( 'name' => array( 'type' => 'string' ) ),
								'_observed'   => array(
									'slug'   => $slug,
									'config' => $config,
									'engine' => $engine,
								),
							),
						);
					},
					'handler'           => 'widget_publish',
					'modes'             => array( 'pipeline' ),
					'access_level'      => 'admin',
				);
				return $tools;
			}
		);

		$resolved = $this->tool_manager->resolveHandlerTools(
			'widget_publish',
			array( 'site_id' => 42 ),
			array( 'job_id' => 99 ),
			'flow_step_xyz'
		);

		$this->assertArrayHasKey( 'widget_publish', $resolved );
		$this->assertSame( 'Publish to widget', $resolved['widget_publish']['description'] );
		$this->assertSame( 'widget_publish', $resolved['widget_publish']['handler'] );
		$this->assertSame(
			array( 'pipeline' ),
			$resolved['widget_publish']['modes']
		);
		$this->assertSame( 'admin', $resolved['widget_publish']['access_level'] );
		$this->assertSame( 'widget_publish', $resolved['widget_publish']['_observed']['slug'] );
		$this->assertSame( array( 'site_id' => 42 ), $resolved['widget_publish']['_observed']['config'] );
		$this->assertSame( array( 'job_id' => 99 ), $resolved['widget_publish']['_observed']['engine'] );
		$this->assertArrayNotHasKey( 'client_context_bindings', $resolved['widget_publish'] );
	}

	public function test_preserves_explicit_handler_context_bindings(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['__handler_tools_widget_publish_bound'] = array(
					'_handler_callable' => static function () {
						return array(
							'widget_publish_bound' => array(
								'description'             => 'Publish to widget with job context',
								'client_context_bindings' => array( 'job_id' ),
							),
						);
					},
					'handler'           => 'widget_publish_bound',
					'modes'             => array( 'pipeline' ),
				);
				return $tools;
			}
		);

		$resolved = $this->tool_manager->resolveHandlerTools(
			'widget_publish_bound',
			array(),
			array( 'job_id' => 99 ),
			'flow_step_xyz'
		);

		$this->assertArrayHasKey( 'widget_publish_bound', $resolved );
		$this->assertSame( array( 'job_id' ), $resolved['widget_publish_bound']['client_context_bindings'] );
	}

	public function test_claimed_packet_centrally_requires_disposition_id_on_handler_tool(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['__handler_tools_claimed_publish'] = ToolManager::handlerToolDeclaration(
					static fn(): array => array(
						'claimed_publish' => array(
							'description' => 'Publish one claimed packet',
							'parameters'  => array(
								'type'       => 'object',
								'properties' => array( 'title' => array( 'type' => 'string' ) ),
								'required'   => array( 'title' ),
							),
						),
					),
					array( 'handler' => 'claimed_publish' )
				);
				return $tools;
			}
		);
		$claim = array(
			'identity_scope'  => 'fetch-step',
			'source_type'     => 'fixture',
			'item_identifier' => 'item-2',
			'ownership_token' => 'opaque-owner-token',
			'disposition_id'  => ProcessedItems::disposition_identity( 'fetch-step', 'fixture', 'item-2' ),
		);

		$second_claim = array(
			'identity_scope'  => 'fetch-step',
			'source_type'     => 'fixture',
			'item_identifier' => 'item-3',
			'ownership_token' => 'opaque-owner-token-3',
			'disposition_id'  => ProcessedItems::disposition_identity( 'fetch-step', 'fixture', 'item-3' ),
		);

		$resolved = $this->tool_manager->resolveHandlerTools(
			'claimed_publish',
			array(),
			array( ProcessedItems::CLAIMS_METADATA_KEY => array( $claim ) ),
			'claimed-publish-scope'
		);

		$this->assertTrue( $resolved['claimed_publish']['packet_disposition_bound'] );
		$this->assertArrayHasKey( 'disposition_id', $resolved['claimed_publish']['parameters']['properties'] );
		$this->assertNotContains( 'disposition_id', $resolved['claimed_publish']['parameters']['required'] );
		$this->assertContains( 'title', $resolved['claimed_publish']['parameters']['required'] );
		$this->assertStringNotContainsString( 'opaque-owner-token', wp_json_encode( $resolved ) );

		$multi_resolved = $this->tool_manager->resolveHandlerTools(
			'claimed_publish',
			array(),
			array( ProcessedItems::CLAIMS_METADATA_KEY => array( $claim, $second_claim ) ),
			'claimed-publish-scope-multi'
		);
		$this->assertTrue( $multi_resolved['claimed_publish']['packet_disposition_bound'] );
		$this->assertContains( 'disposition_id', $multi_resolved['claimed_publish']['parameters']['required'] );
		$this->assertStringContainsString(
			'p' . substr( $second_claim['disposition_id'], 0, 6 ),
			(string) $multi_resolved['claimed_publish']['parameters']['properties']['disposition_id']['description']
		);
	}

	public function test_resolves_three_param_filter_style_handler_callable_before_static_tool(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['wiki_upsert'] = array(
					'description' => 'Global wiki upsert tool',
					'modes'       => array( 'pipeline' ),
				);

				$tools['__handler_tools_wiki_upsert'] = array(
					'_handler_callable' => static function ( $tools, $handler_slug, $handler_config ) {
						if ( 'wiki_upsert' !== $handler_slug ) {
							return $tools;
						}

						$tools['wiki_upsert'] = array(
							'description' => 'Handler-scoped wiki upsert tool',
							'parameters'  => array(),
							'config_seen' => $handler_config,
						);

						return $tools;
					},
					'handler'           => 'wiki_upsert',
					'modes'             => array( 'pipeline' ),
					'access_level'      => 'admin',
				);

				return $tools;
			}
		);

		$resolver = new ToolPolicyResolver();
		$tools    = $resolver->resolve(
			array(
				'mode'             => ToolPolicyResolver::MODE_PIPELINE,
				'next_step_config' => array(
					'flow_step_id'    => 'fs_wiki_upsert',
					'step_type'       => 'upsert',
					'handler_slugs'   => array( 'wiki_upsert' ),
					'handler_configs' => array( 'wiki_upsert' => array( 'fixed_parent_path' => 'woocommerce' ) ),
				),
			)
		);

		$this->assertArrayHasKey( 'wiki_upsert', $tools );
		$this->assertSame( 'wiki_upsert', $tools['wiki_upsert']['handler'] );
		$this->assertSame( 'Handler-scoped wiki upsert tool', $tools['wiki_upsert']['description'] );
		$this->assertSame( array( 'fixed_parent_path' => 'woocommerce' ), $tools['wiki_upsert']['config_seen'] );
	}

	public function test_skips_handler_tools_with_non_matching_slug(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['__handler_tools_widget_publish'] = array(
					'_handler_callable' => static fn() => array( 'widget_publish' => array( 'description' => 'x' ) ),
					'handler'           => 'widget_publish',
					'modes'             => array( 'pipeline' ),
				);
				return $tools;
			}
		);

		$resolved = $this->tool_manager->resolveHandlerTools(
			'something_else',
			array(),
			array(),
			'scope'
		);

		$this->assertSame( array(), $resolved );
	}

	public function test_callback_returning_non_array_is_silently_skipped(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['__handler_tools_widget'] = array(
					'_handler_callable' => static fn() => null,
					'handler'           => 'widget',
					'modes'             => array( 'pipeline' ),
				);
				return $tools;
			}
		);

		$resolved = $this->tool_manager->resolveHandlerTools( 'widget', array(), array(), 'scope' );

		$this->assertSame( array(), $resolved );
	}

	// ============================================
	// HANDLER TYPE MATCHING (cross-cutting)
	// ============================================

	public function test_resolves_cross_cutting_tool_via_handler_types(): void {
		// Register a handler so the type lookup succeeds.
		add_filter(
			'datamachine_handlers',
			function ( array $handlers ): array {
				$handlers['rss_feed'] = array(
					'type'  => 'fetch',
					'class' => 'StubRssHandler',
					'label' => 'RSS',
				);
				return $handlers;
			}
		);

		// Register a tool that applies to ANY fetch-type handler.
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['__handler_tools_skip_item_test'] = array(
					'_handler_callable' => static function ( $slug ) {
						return array(
							'skip_item_test' => array(
								'description'    => "Skip item from {$slug}",
								'_resolved_slug' => $slug,
							),
						);
					},
					'handler_types'     => array( 'fetch', 'event_import' ),
					'modes'             => array( 'pipeline' ),
					'access_level'      => 'admin',
				);
				return $tools;
			}
		);

		$resolved = $this->tool_manager->resolveHandlerTools(
			'rss_feed',
			array(),
			array(),
			'scope'
		);

		$this->assertArrayHasKey( 'skip_item_test', $resolved );
		$this->assertSame( 'Skip item from rss_feed', $resolved['skip_item_test']['description'] );
		$this->assertSame( 'rss_feed', $resolved['skip_item_test']['handler'] );
		$this->assertSame( 'rss_feed', $resolved['skip_item_test']['_resolved_slug'] );
	}

	public function test_resolves_cross_cutting_tool_via_handler_category(): void {
		add_filter(
			'datamachine_handlers',
			static function ( array $handlers ): array {
				$handlers['external_feed'] = array( 'type' => 'external_source' );
				return $handlers;
			}
		);
		add_filter(
			'datamachine_step_types',
			static function ( array $step_types ): array {
				$step_types['external_source'] = array( 'handler_category' => 'source' );
				return $step_types;
			}
		);
		add_filter(
			'datamachine_tools',
			static function ( array $tools ): array {
				$tools['__handler_tools_source_test'] = array(
					'_handler_callable'  => static fn() => array( 'source_test' => array( 'description' => 'Source tool' ) ),
					'handler_categories' => array( 'source' ),
				);
				return $tools;
			}
		);

		$resolved = $this->tool_manager->resolveHandlerTools( 'external_feed', array(), array(), 'category-scope' );

		$this->assertArrayHasKey( 'source_test', $resolved );
	}

	public function test_handler_types_skips_non_matching_handler_type(): void {
		add_filter(
			'datamachine_handlers',
			function ( array $handlers ): array {
				$handlers['twitter'] = array(
					'type'  => 'publish',
					'class' => 'StubTwitter',
				);
				return $handlers;
			}
		);

		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['__handler_tools_skip_item_test'] = array(
					'_handler_callable' => static fn() => array( 'skip_item_test' => array( 'description' => 'x' ) ),
					'handler_types'     => array( 'fetch' ),
					'modes'             => array( 'pipeline' ),
				);
				return $tools;
			}
		);

		$resolved = $this->tool_manager->resolveHandlerTools(
			'twitter',
			array(),
			array(),
			'scope'
		);

		$this->assertArrayNotHasKey( 'skip_item_test', $resolved );
	}

	// ============================================
	// PER-SCOPE CACHING
	// ============================================

	public function test_resolution_cached_per_scope(): void {
		$invocations = 0;
		add_filter(
			'datamachine_tools',
			function ( array $tools ) use ( &$invocations ): array {
				$tools['__handler_tools_caching'] = array(
					'_handler_callable' => function () use ( &$invocations ) {
						$invocations++;
						return array( 'caching' => array( 'description' => 'x' ) );
					},
					'handler'           => 'caching',
					'modes'             => array( 'pipeline' ),
				);
				return $tools;
			}
		);

		$this->tool_manager->resolveHandlerTools( 'caching', array(), array(), 'scope_a' );
		$this->tool_manager->resolveHandlerTools( 'caching', array(), array(), 'scope_a' );

		$this->assertSame( 1, $invocations, 'Same scope should only invoke callback once.' );

		$this->tool_manager->resolveHandlerTools( 'caching', array(), array(), 'scope_b' );

		$this->assertSame( 2, $invocations, 'Different scope must re-invoke callback.' );
	}

	public function test_resolution_cache_varies_by_handler_config_and_job(): void {
		$invocations = 0;
		add_filter(
			'datamachine_tools',
			function ( array $tools ) use ( &$invocations ): array {
				$tools['__handler_tools_pinned'] = array(
					'_handler_callable' => function ( string $slug, array $config ) use ( &$invocations ) {
						unset( $slug );
						$invocations++;
						return array(
							'pinned' => array(
								'description'    => 'Pinned handler',
								'handler_config' => $config,
							),
						);
					},
					'handler'           => 'pinned',
					'modes'             => array( 'pipeline' ),
				);
				return $tools;
			}
		);

		$first = $this->tool_manager->resolveHandlerTools(
			'pinned',
			array( 'fixed_slug' => '13751' ),
			array( 'job' => array( 'job_id' => 55300 ) ),
			'ephemeral_step_2'
		);
		$second = $this->tool_manager->resolveHandlerTools(
			'pinned',
			array( 'fixed_slug' => '13378' ),
			array( 'job' => array( 'job_id' => 55301 ) ),
			'ephemeral_step_2'
		);

		$this->assertSame( 2, $invocations, 'Same ephemeral step must not reuse handler tools across different jobs/configs.' );
		$this->assertSame( '13751', $first['pinned']['handler_config']['fixed_slug'] ?? null );
		$this->assertSame( '13378', $second['pinned']['handler_config']['fixed_slug'] ?? null );
	}

	public function test_no_caching_when_scope_is_empty(): void {
		$invocations = 0;
		add_filter(
			'datamachine_tools',
			function ( array $tools ) use ( &$invocations ): array {
				$tools['__handler_tools_no_cache'] = array(
					'_handler_callable' => function () use ( &$invocations ) {
						$invocations++;
						return array( 'no_cache' => array( 'description' => 'x' ) );
					},
					'handler'           => 'no_cache',
					'modes'             => array( 'pipeline' ),
				);
				return $tools;
			}
		);

		$this->tool_manager->resolveHandlerTools( 'no_cache', array(), array(), '' );
		$this->tool_manager->resolveHandlerTools( 'no_cache', array(), array(), '' );

		$this->assertSame( 2, $invocations, 'Empty scope must bypass cache.' );
	}

	// ============================================
	// REGISTRY INTROSPECTION
	// ============================================

	public function test_get_handler_tool_entries_returns_only_handler_callable_entries(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['static_global']          = array(
					'description' => 'A static tool',
					'modes'       => array( 'system' ),
				);
				$tools['__handler_tools_widget'] = array(
					'_handler_callable' => static fn() => array( 'widget' => array() ),
					'handler'           => 'widget',
					'modes'             => array( 'pipeline' ),
				);
				return $tools;
			}
		);

		$entries = $this->tool_manager->get_handler_tool_entries();

		$this->assertArrayHasKey( '__handler_tools_widget', $entries );
		$this->assertArrayNotHasKey( 'static_global', $entries );
	}

	// ============================================
	// PIPELINE GATHER FLOW
	// ============================================

	public function test_pipeline_resolver_surfaces_handler_tools_for_adjacent_step(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['__handler_tools_pubtest'] = array(
					'_handler_callable' => static function ( $slug, $config ) {
						return array(
							'pubtest_publish' => array(
								'description' => 'Publish via pubtest',
								'parameters'  => array(),
								'config_seen' => $config,
							),
						);
					},
					'handler'           => 'pubtest',
					'modes'             => array( 'pipeline' ),
					'access_level'      => 'admin',
				);
				return $tools;
			}
		);

		$resolver = new ToolPolicyResolver();
		$tools    = $resolver->resolve(
			array(
				'mode'             => ToolPolicyResolver::MODE_PIPELINE,
				'next_step_config' => array(
					'flow_step_id'    => 'fs_pipeline_test',
					'step_type'       => 'publish',
					'handler_slugs'   => array( 'pubtest' ),
					'handler_configs' => array( 'pubtest' => array( 'site' => 'example.com' ) ),
				),
			)
		);

		$this->assertArrayHasKey( 'pubtest_publish', $tools );
		$this->assertSame( 'pubtest', $tools['pubtest_publish']['handler'] );
		$this->assertSame( array( 'site' => 'example.com' ), $tools['pubtest_publish']['config_seen'] );
	}

	public function test_pipeline_resolver_omits_handler_wrappers_from_static_tools(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['__handler_tools_unused'] = array(
					'_handler_callable' => static fn() => array( 'unused' => array() ),
					'handler'           => 'no_match',
					'modes'             => array( 'pipeline' ),
				);
				return $tools;
			}
		);

		$resolver = new ToolPolicyResolver();
		$tools    = $resolver->resolve(
			array(
				'mode' => ToolPolicyResolver::MODE_PIPELINE,
			)
		);

		$this->assertArrayNotHasKey( '__handler_tools_unused', $tools );
	}
}
