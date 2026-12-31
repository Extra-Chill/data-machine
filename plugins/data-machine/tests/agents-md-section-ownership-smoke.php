<?php
/**
 * Smoke test for section ownership and late AGENTS.md registration.
 *
 * @package DataMachine\Tests
 */

declare( strict_types=1 );

namespace {
	use DataMachine\Engine\AI\ComposableFileInvalidation;
	use DataMachine\Engine\AI\MemoryFileRegistry;
	use DataMachine\Engine\AI\SectionRegistry;

	define( 'ABSPATH', '/var/www/html/' );

	function is_multisite(): bool {
		return true;
	}

	function get_current_blog_id(): int {
		return 1;
	}

	function home_url( string $path ): string {
		return 'https://example.test' . $path;
	}

	function untrailingslashit( string $path ): string {
		return rtrim( $path, '/' );
	}

	function sanitize_key( string $key ): string {
		return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) );
	}

	function get_option( string $name, mixed $default = false ): mixed {
		return $default;
	}

	function wp_next_scheduled( string $hook ): bool {
		return in_array( $hook, $GLOBALS['scheduled_events'] ?? array(), true );
	}

	function wp_schedule_single_event( int $timestamp, string $hook ): bool {
		$GLOBALS['scheduled_events'][] = $hook;
		return true;
	}

	require_once __DIR__ . '/agents-api-smoke-helpers.php';
	agents_api_smoke_require_module();
	require_once dirname( __DIR__ ) . '/inc/Core/ActionScheduler/GroupRegistrar.php';
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/MemoryFileRegistry.php';
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/SectionRegistry.php';
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/ComposableFileInvalidation.php';
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/MultisiteSectionAggregator.php';
	require_once dirname( __DIR__ ) . '/inc/setup/agents-md.php';

	// Another file can trigger the lazy section action before the owner registers.
	SectionRegistry::get_sections( 'SITE.md' );
	if ( SectionRegistry::has_sections( 'AGENTS.md' ) ) {
		throw new \RuntimeException( 'Core AGENTS.md sections must wait for the file owner.' );
	}

	add_action( 'init', array( ComposableFileInvalidation::class, 'register_hooks' ) );
	add_action( 'init', static function (): void {
		MemoryFileRegistry::register( 'AGENTS.md', 5, array(
			'layer'           => MemoryFileRegistry::LAYER_SHARED,
			'composable'      => true,
			'convention_path' => 'AGENTS.md',
			'convention_dir'  => ABSPATH,
		) );
	}, 20 );
	do_action( 'init' );
	$sections = SectionRegistry::get_sections( 'AGENTS.md' );

	if ( ! isset( $sections['auto-generated-marker'], $sections['datamachine'], $sections['recurring-agent-tasks-1'], $sections['multisite'] ) || 1 !== did_action( 'datamachine_sections' ) ) {
		throw new \RuntimeException( 'Late registration must add core AGENTS.md sections without replaying the lazy action.' );
	}

	// The updating request mixes old classes with new files, so the rebuild waits for a later one.
	do_action( 'upgrader_process_complete' );
	do_action( 'upgrader_process_complete' );
	$events = $GLOBALS['scheduled_events'] ?? array();
	if ( 1 !== count( $events ) || ! in_array( array( ComposableFileInvalidation::class, 'regenerate' ), $GLOBALS['__agents_api_smoke_actions'][ $events[0] ][10] ?? array(), true ) || in_array( array( ComposableFileInvalidation::class, 'regenerate' ), $GLOBALS['__agents_api_smoke_actions']['upgrader_process_complete'][10] ?? array(), true ) ) {
		throw new \RuntimeException( 'An update must queue one regeneration in a later request.' );
	}

	do_action( 'wp_loaded' );
	if ( ! in_array( array( ComposableFileInvalidation::class, 'regenerate' ), $GLOBALS['__agents_api_smoke_actions']['shutdown'][10] ?? array(), true ) ) {
		throw new \RuntimeException( 'Late convention-file registration must queue initial multisite snapshot regeneration.' );
	}
	if ( isset( $sections['abilities'] ) || isset( $sections['wordpress-source'] ) ) {
		throw new \RuntimeException( 'Generic WordPress guidance must be registered by wp-coding-agents.' );
	}

	if ( ! str_contains( $sections['auto-generated-marker']['callback']( array(), array() ), '<!-- edit registered sections in their owning plugins -->' ) ) {
		throw new \RuntimeException( 'The generated marker must direct edits to the owning plugins.' );
	}

	// Registration above must succeed before the class is loaded or wpdb is available.
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/RecurringAgentTasksSection.php';
	$render_tasks = $sections['recurring-agent-tasks-1']['callback'];
	if ( '' !== $render_tasks( array(), array() ) ) {
		throw new \RuntimeException( 'Recurring tasks must be omitted without a WordPress database.' );
	}

	// A ready WordPress connection without a flows table must not select flow rows.
	class wpdb {
		public bool $ready = true;
		public string $prefix = 'wp_';
		public int $lookups = 0;

		public function prepare( string $query, string $table ): string {
			if ( 'SHOW TABLES LIKE %s' !== $query || 'wp_datamachine_flows' !== $table ) {
				throw new \RuntimeException( 'Unexpected query for an uninstalled flows table.' );
			}
			return $query;
		}

		public function get_var( string $query ): ?string {
			++$this->lookups;
			return null;
		}
	}

	require_once dirname( __DIR__ ) . '/inc/Core/Database/BaseRepository.php';
	require_once dirname( __DIR__ ) . '/inc/Core/Flows/WebhookCredentials.php';
	require_once dirname( __DIR__ ) . '/inc/Core/Database/Flows/Flows.php';
	$wpdb = new wpdb();
	// Clear the queue to verify a flow change independently schedules regeneration.
	unset( $GLOBALS['__agents_api_smoke_actions']['shutdown'] );
	do_action( 'datamachine_flow_changed' );
	if ( ! in_array( array( ComposableFileInvalidation::class, 'regenerate' ), $GLOBALS['__agents_api_smoke_actions']['shutdown'][10] ?? array(), true ) ) {
		throw new \RuntimeException( 'Flow changes must queue regeneration for the registered AGENTS.md.' );
	}
	if ( 0 !== $wpdb->lookups ) {
		throw new \RuntimeException( 'Registering or queuing recurring tasks must not query the database.' );
	}
	if ( '' !== $render_tasks( array(), array() ) || 1 !== $wpdb->lookups ) {
		throw new \RuntimeException( 'A missing flows table must omit recurring tasks after one table check.' );
	}

	fwrite( STDOUT, "agents-md section ownership smoke passed\n" );
}
