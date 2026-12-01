<?php
/**
 * Pure-PHP smoke test for Action Scheduler group registration (#2528).
 *
 * Run with: php tests/action-scheduler-group-registration-smoke.php
 *
 * @package DataMachine\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/wordpress/' );
}

if ( defined( 'WPINC' ) ) {
	echo "action-scheduler-group-registration-smoke: skipped under real WordPress; standalone stubs drive this contract.\n";
	exit( 0 );
}

class ActionSchedulerGroupRegistrationWpdb {
	public string $prefix = 'wp_';
	public string $actionscheduler_groups = 'wp_actionscheduler_groups';
	public bool $group_exists = false;
	public array $inserted = array();
	public int $queries    = 0;
	public bool $table_missing = false;

	public function prepare( string $query, ...$args ) {
		return array(
			'query' => $query,
			'args'  => $args,
		);
	}

	public function get_var( $prepared ) {
		++$this->queries;
		$query = is_array( $prepared ) ? (string) $prepared['query'] : (string) $prepared;
		if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) {
			return $this->table_missing ? null : $this->actionscheduler_groups;
		}

		if ( false !== strpos( $query, 'SELECT group_id' ) ) {
			return $this->group_exists ? 7 : 0;
		}

		return null;
	}

	public function insert( string $table, array $data, array $format = array() ): bool {
		unset( $format );
		$this->inserted[] = array(
			'table' => $table,
			'data'  => $data,
		);
		$this->group_exists = true;

		return true;
	}
}

if ( ! function_exists( 'taxonomy_exists' ) ) {
	function taxonomy_exists( string $taxonomy ): bool {
		return 'action-group' === $taxonomy;
}
}

if ( ! function_exists( 'term_exists' ) ) {
	function term_exists( string $term, string $taxonomy ): bool {
		unset( $taxonomy );
		return in_array( $term, $GLOBALS['action_scheduler_group_terms'] ?? array(), true );
	}
}

if ( ! function_exists( 'wp_insert_term' ) ) {
	function wp_insert_term( string $term, string $taxonomy, array $args = array() ): array {
		unset( $taxonomy, $args );
		$GLOBALS['action_scheduler_group_terms'][] = $term;

		return array( 'term_id' => count( $GLOBALS['action_scheduler_group_terms'] ) );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $option, $default_value = false ) {
		return $GLOBALS['action_scheduler_group_options'][ $option ] ?? $default_value;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $option, $value, $autoload = null ): bool {
		unset( $autoload );
		$GLOBALS['action_scheduler_group_options'][ $option ] = $value;
		return true;
	}
}

$GLOBALS['action_scheduler_group_options'] = array();
$GLOBALS['wpdb']                         = new ActionSchedulerGroupRegistrationWpdb();
$GLOBALS['action_scheduler_group_terms'] = array();

$root       = dirname( __DIR__ );
$plugin_src = file_get_contents( $root . '/data-machine.php' ) ?: '';
$provider_src = file_get_contents( $root . '/inc/Core/Bootstrap/AlwaysOnServiceProvider.php' ) ?: '';
$group_src  = file_get_contents( $root . '/inc/Core/ActionScheduler/GroupRegistrar.php' ) ?: '';
// Claiming moved from the CLI command into the shared drain service.
$drain_src  = file_get_contents( $root . '/inc/Core/ActionScheduler/ScopedDrainService.php' ) ?: '';
require_once $root . '/inc/Core/ActionScheduler/GroupRegistrar.php';

$assertions = 0;

function assert_action_scheduler_group_true( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		fwrite( fopen( 'php://stderr', 'w' ), "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function assert_action_scheduler_group_contains( string $needle, string $haystack, string $message ): void {
	assert_action_scheduler_group_true( false !== strpos( $haystack, $needle ), $message );
}

assert_action_scheduler_group_contains( 'AlwaysOnServiceProvider::register_scheduler()', $plugin_src, 'plugin delegates Action Scheduler integration' );
assert_action_scheduler_group_contains( 'action_scheduler_init', $provider_src, 'provider registers an Action Scheduler init hook' );
assert_action_scheduler_group_contains( 'GroupRegistrar::class', $provider_src, 'provider hooks the Data Machine group registrar' );
assert_action_scheduler_group_contains( 'ensureDataMachineGroup', $provider_src, 'provider ensures Data Machine group during AS init' );

assert_action_scheduler_group_contains( "public const GROUP = '" . \DataMachine\Core\ActionScheduler\GroupRegistrar::GROUP . "'", $group_src, 'group registrar owns the Data Machine group slug' );
assert_action_scheduler_group_contains( 'ensureCustomTableGroup( self::GROUP )', $group_src, 'group registrar ensures custom-table group storage' );
assert_action_scheduler_group_contains( 'ensurePostStoreGroup( self::GROUP )', $group_src, 'group registrar ensures legacy post-store taxonomy storage' );
assert_action_scheduler_group_contains( 'actionscheduler_groups', $group_src, 'custom-table group storage targets Action Scheduler groups table' );
assert_action_scheduler_group_contains( 'wp_insert_term( $group, $taxonomy', $group_src, 'legacy post-store group storage creates missing action-group term' );

$ensure_pos = strpos( $drain_src, 'GroupRegistrar::ensureDataMachineGroup()' );
$claim_pos  = strpos( $drain_src, 'new WP_Agent_Workflow_Scoped_Drain()' );

assert_action_scheduler_group_true( false !== $ensure_pos, 'drain defensively ensures AS group before claiming' );
assert_action_scheduler_group_true( false !== $claim_pos, 'drain delegates group-scoped claims to the Agents API scoped drain' );
assert_action_scheduler_group_true( $ensure_pos < $claim_pos, 'drain ensures group before the scoped drain claims' );

\DataMachine\Core\ActionScheduler\GroupRegistrar::ensureDataMachineGroup();

assert_action_scheduler_group_true(
	array( 'table' => 'wp_actionscheduler_groups', 'data' => array( 'slug' => \DataMachine\Core\ActionScheduler\GroupRegistrar::GROUP ) ) === $GLOBALS['wpdb']->inserted[0],
	'group registrar creates the custom-table group row when missing'
);
assert_action_scheduler_group_true(
	in_array( \DataMachine\Core\ActionScheduler\GroupRegistrar::GROUP, $GLOBALS['action_scheduler_group_terms'], true ),
	'group registrar creates the legacy action-group taxonomy term when missing'
);

$insert_count = count( $GLOBALS['wpdb']->inserted );
\DataMachine\Core\ActionScheduler\GroupRegistrar::ensureDataMachineGroup();
assert_action_scheduler_group_true(
	$insert_count === count( $GLOBALS['wpdb']->inserted ),
	'group registrar does not duplicate the custom-table group row'
);

// Per-request gate (#3711): the AS init hook uses the TTL-gated entry point.
assert_action_scheduler_group_contains( "'ensureDataMachineGroupIfStale'", $provider_src, 'AS init hook uses the TTL-gated group check' );

$registrar = \DataMachine\Core\ActionScheduler\GroupRegistrar::class;
$GLOBALS['wpdb']->queries = 0;
$registrar::ensureDataMachineGroupIfStale();
assert_action_scheduler_group_true( 2 === $GLOBALS['wpdb']->queries, 'stale gate probes the groups table' );
assert_action_scheduler_group_true( (int) get_option( $registrar::GROUP_VERIFIED_OPTION, 0 ) > 0, 'confirmed group records the verification time' );

$GLOBALS['wpdb']->queries = 0;
$registrar::ensureDataMachineGroupIfStale();
$registrar::ensureDataMachineGroupIfStale();
assert_action_scheduler_group_true( 0 === $GLOBALS['wpdb']->queries, 'fresh gate skips the groups probe' );

update_option( $registrar::GROUP_VERIFIED_OPTION, time() - $registrar::VERIFY_TTL - 1 );
$registrar::ensureDataMachineGroupIfStale();
assert_action_scheduler_group_true( 2 === $GLOBALS['wpdb']->queries, 'expired gate probes again' );

$GLOBALS['action_scheduler_group_options'] = array();
$GLOBALS['wpdb']->group_exists = false;
$GLOBALS['wpdb']->table_missing = true;
$registrar::ensureDataMachineGroupIfStale();
assert_action_scheduler_group_true( 0 === (int) get_option( $registrar::GROUP_VERIFIED_OPTION, 0 ), 'unconfirmed group is not recorded as verified' );
$GLOBALS['wpdb']->table_missing = false;

echo "OK ({$assertions} assertions)\n";
