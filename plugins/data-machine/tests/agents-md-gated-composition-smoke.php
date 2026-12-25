<?php
/**
 * Smoke test for registration-gated AGENTS.md composition.
 *
 * Verifies:
 *  1. Without a registration, AGENTS.md is disabled and cannot be composed.
 *  2. The legacy constant does not enable AGENTS.md or its sections.
 *  3. The `datamachine` section renders bounded routing and live-help discovery
 *     rather than an exhaustive command map.
 *  4. The CLI provider remains authoritative and excludes relocated commands.
 *
 * Run with: php tests/agents-md-gated-composition-smoke.php
 *
 * @package DataMachine\Tests
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! defined( 'WP_CLI' ) ) {
	define( 'WP_CLI', true );
}

if ( ! class_exists( 'WP_CLI' ) ) {
	final class WP_CLI {
		/** @var array<string, class-string> */
		public static array $commands = array();

		public static function add_command( string $command, string|array $class ): void {
			self::$commands[ $command ] = $class;
		}

		public static function add_hook( string $when, $callback ): void {
			unset( $when, $callback );
		}
	}
}

if ( ! defined( 'STDERR' ) ) {
	define( 'STDERR', fopen( 'php://stderr', 'w' ) );
}

require_once __DIR__ . '/agents-api-smoke-helpers.php';
agents_api_smoke_require_module();

use DataMachine\Engine\AI\ComposableFileGenerator;
use DataMachine\Engine\AI\MemoryFileRegistry;
use DataMachine\Engine\AI\SectionRegistry;

function sanitize_key( string $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite(): bool {
		return false;
	}
}

$failures = array();

function datamachine_assert( bool $cond, string $message, array &$failures ): void {
	if ( $cond ) {
		fwrite( fopen( 'php://stdout', 'w' ), "PASS: {$message}\n" );
		return;
	}
	$failures[] = $message;
	fwrite( fopen( 'php://stdout', 'w' ), "FAIL: {$message}\n" );
}

require_once dirname( __DIR__ ) . '/inc/Core/Bootstrap/CliServiceProvider.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/MemoryFileRegistry.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/SectionRegistry.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/ComposableFileGenerator.php';
require_once dirname( __DIR__ ) . '/inc/setup/agents-md.php';
\DataMachine\Core\Bootstrap\CliServiceProvider::register();

// --- 1. No owner means no AGENTS.md composition. ----------------------------

datamachine_assert( ! datamachine_agents_md_enabled(), 'AGENTS.md is disabled without a registration', $failures );
datamachine_assert( ! isset( MemoryFileRegistry::get_composable()['AGENTS.md'] ), 'AGENTS.md is not a default composable file', $failures );

// --- 2. The old wp-config constant alone has no effect. ---------------------

define( 'DATAMACHINE_COMPOSE_AGENTS_MD', true );
datamachine_assert( ! datamachine_agents_md_enabled(), 'Legacy constant alone does not enable AGENTS.md', $failures );
datamachine_assert( ! SectionRegistry::has_sections( 'AGENTS.md' ), 'Core registers no AGENTS.md sections without a file owner', $failures );
$result = ComposableFileGenerator::regenerate( 'AGENTS.md' );
datamachine_assert( ! $result['success'] && str_contains( $result['message'], 'not registered' ), 'Composition refuses to write an unregistered AGENTS.md', $failures );

// --- 3. Generated section is routing-oriented, not an exhaustive CLI map. ----

$rendered = datamachine_agents_md_render_datamachine_section();
datamachine_assert( str_contains( $rendered, '## Data Machine' ), 'Section has a Data Machine heading', $failures );
datamachine_assert( str_contains( $rendered, '**Default routing**' ), 'Section provides default routing', $failures );
datamachine_assert( str_contains( $rendered, 'datamachine memory --help' ), 'Section routes memory work', $failures );
datamachine_assert( str_contains( $rendered, 'datamachine jobs --help' ), 'Section routes job and evidence work', $failures );
datamachine_assert( str_contains( $rendered, 'datamachine --help' ), 'Section points to live command discovery', $failures );
datamachine_assert( ! str_contains( $rendered, 'artifact-content|artifacts|cleanup' ), 'Section omits exhaustive reflected subcommands', $failures );

// --- 4. CLI registrations: analytics is gone, real commands present. --------

$map = WP_CLI::$commands;

foreach ( array( 'memory', 'flows', 'pipelines', 'jobs', 'worker', 'posts', 'blocks', 'image', 'email', 'pending-actions', 'agents', 'system' ) as $advertised_root ) {
	datamachine_assert(
		isset( $map[ 'datamachine ' . $advertised_root ] ),
		"Advertised routing root `datamachine {$advertised_root}` is registered",
		$failures
	);
}

datamachine_assert(
	! array_key_exists( 'datamachine analytics', $map ),
	'CLI provider does NOT register `datamachine analytics` (relocated to DMB)',
	$failures
);

$has_analytics_class = false;
foreach ( $map as $cmd => $class ) {
	if ( false !== stripos( $cmd, 'analytics' ) || false !== stripos( (string) ( is_array( $class ) ? $class[0] : $class ), 'Analytics' ) ) {
		$has_analytics_class = true;
	}
}
datamachine_assert( ! $has_analytics_class, 'No analytics command/class anywhere in the map', $failures );

datamachine_assert(
	isset( $map['datamachine memory'] ) && isset( $map['datamachine drain'] ) && isset( $map['datamachine retention'] ),
	'Map contains real core commands (memory, drain, retention)',
	$failures
);

// --- Report. ----------------------------------------------------------------

if ( empty( $failures ) ) {
	fwrite( fopen( 'php://stdout', 'w' ), "\nAll assertions passed.\n" );
	exit( 0 );
}

fwrite( fopen( 'php://stderr', 'w' ), "\n" . count( $failures ) . " assertion(s) failed.\n" );
exit( 1 );
