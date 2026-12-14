<?php

declare( strict_types=1 );

namespace DataMachine\Engine\AI {
	final class MemoryFileRegistry {
		public const LAYER_SHARED = 'shared';
		public const MODE_ALL = 'all';

		public static function register( string $file, int $priority, array $metadata ): void {}
	}

	final class SectionRegistry {
		public static array $sections = array();

		public static function register( string $file, string $section, int $priority, callable $callback, array $metadata ): void {
			self::$sections[ $section ] = compact( 'file', 'section', 'priority', 'callback', 'metadata' );
		}
	}
}

namespace {
	define( 'ABSPATH', '/var/www/html/' );
	define( 'DATAMACHINE_COMPOSE_AGENTS_MD', true );

	function apply_filters( string $hook, mixed $value ): mixed {
		return $value;
	}

	function add_action( string $hook, callable $callback, int $priority = 10 ): void {}

	function is_multisite(): bool {
		return false;
	}

	require_once dirname( __DIR__ ) . '/inc/Core/ActionScheduler/GroupRegistrar.php';
	require_once dirname( __DIR__ ) . '/inc/setup/agents-md.php';

	datamachine_register_agents_md_sections();
	$sections = \DataMachine\Engine\AI\SectionRegistry::$sections;

	if ( ! isset( $sections['auto-generated-marker'], $sections['datamachine'], $sections['recurring-agent-tasks'] ) ) {
		throw new \RuntimeException( 'Data Machine-owned AGENTS.md sections were not registered.' );
	}
	if ( isset( $sections['abilities'] ) || isset( $sections['wordpress-source'] ) ) {
		throw new \RuntimeException( 'Generic WordPress guidance must be registered by wp-coding-agents.' );
	}

	if ( ! str_contains( $sections['auto-generated-marker']['callback'](), '<!-- edit registered sections in their owning plugins -->' ) ) {
		throw new \RuntimeException( 'The generated marker must direct edits to the owning plugins.' );
	}

	// Registration above must succeed before the class is loaded or wpdb is available.
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/RecurringAgentTasksSection.php';
	if ( '' !== $sections['recurring-agent-tasks']['callback']() ) {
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
	require_once dirname( __DIR__ ) . '/inc/Core/Database/Flows/Flows.php';
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/ComposableFileInvalidation.php';
	$wpdb = new wpdb();
	datamachine_register_agents_md_sections();
	datamachine_queue_flow_context_regeneration();
	if ( 0 !== $wpdb->lookups ) {
		throw new \RuntimeException( 'Registering or queuing recurring tasks must not query the database.' );
	}
	if ( '' !== $sections['recurring-agent-tasks']['callback']() || 1 !== $wpdb->lookups ) {
		throw new \RuntimeException( 'A missing flows table must omit recurring tasks after one table check.' );
	}

	fwrite( STDOUT, "agents-md section ownership smoke passed\n" );
}
