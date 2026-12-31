<?php
/**
 * Smoke test: abilities that take an agent, flow, job, account, or memory scope
 * check access to the addressed resource, not only the management capability.
 *
 * Run with: php tests/ability-resource-scope-smoke.php
 *
 * Exercises the registered permission callbacks and the executors for an
 * administrator, a delegated manager, the owner, a granted user, a narrowed
 * administrator token, WP-CLI, and the Action Scheduler queue.
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Core\Database\Flows {
	class Flows {
		public function get_flow( int $flow_id ): ?array {
			return $GLOBALS['ars_flows'][ $flow_id ] ?? null;
		}
		public function get_problem_flows( int $threshold ): array {
			return array_values( $GLOBALS['ars_flows'] );
		}
	}
}

namespace DataMachine\Core\Database\Pipelines {
	class Pipelines {
		public function get_pipeline( int $pipeline_id ): ?array {
			return $GLOBALS['ars_pipelines'][ $pipeline_id ] ?? null;
		}
	}
}

namespace DataMachine\Core\Database\ProcessedItems {
	class ProcessedItems {
		public function find_stale_deferrals( int $hours, int $limit, int $after ): array {
			return array(
				'items'         => array( array( 'flow_step_id' => 'a_1' ), array( 'flow_step_id' => 'a_3' ) ),
				'has_more'      => false,
				'next_after_id' => 2,
			);
		}
	}
}

namespace DataMachine\Core\Database\Jobs {
	class Jobs {
		public function get_job( int $job_id ): ?array {
			return $GLOBALS['ars_jobs'][ $job_id ] ?? null;
		}
		public function get_flow_health( int $flow_id ): array {
			return array( 'latest_job' => array( 'flow_id' => $flow_id ) );
		}
		public function has_query_error(): bool {
			return false;
		}
		public function __call( string $name, array $args ) {
			return null;
		}
	}
}

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public function get_agent( int $agent_id ): ?array {
			return $GLOBALS['ars_agents'][ $agent_id ] ?? null;
		}
		public function get_by_slug( string $slug ): ?array {
			foreach ( $GLOBALS['ars_agents'] as $agent ) {
				if ( $agent['agent_slug'] === $slug ) {
					return $agent;
				}
			}
			return null;
		}
		public function get_all(): array {
			return array_values( $GLOBALS['ars_agents'] );
		}
		public function get_all_by_owner_id( int $owner_id ): array {
			return array_values( array_filter( $GLOBALS['ars_agents'], static fn( $a ) => $a['owner_id'] === $owner_id ) );
		}
		public function get_by_owner_id( int $owner_id ): ?array {
			return $this->get_all_by_owner_id( $owner_id )[0] ?? null;
		}
		public function keep_only_agent_active( int $owner_id ): void {}
		public function create_if_missing( string $slug, string $name, int $owner_id, array $config, $site_scope ): int {
			$GLOBALS['ars_created'] = compact( 'slug', 'owner_id', 'config' );
			return 0; // Stop before filesystem scaffolding.
		}
	}

	class AgentAccess {
		public function get_access( string $agent_id, int $user_id ) {
			$role = $GLOBALS['ars_grants'][ $user_id ][ (int) $agent_id ] ?? null;
			return $role ? new \WP_Agent_Access_Grant( $agent_id, $user_id, $role ) : null;
		}
		public function get_agent_ids_for_user( int $user_id ): array {
			return array_keys( $GLOBALS['ars_grants'][ $user_id ] ?? array() );
		}
		public function user_can_access( int $agent_id, int $user_id ): bool {
			return isset( $GLOBALS['ars_grants'][ $user_id ][ $agent_id ] );
		}
	}
}

namespace DataMachine\Engine\Bundle {
	class AgentBundleArtifactState {
		public static function installed_for_agent( array $agent ): array {
			return array();
		}
	}
}

namespace DataMachine\Core\FilesRepository {
	class AgentMemory {
		public function __construct( public int $user_id = 0, public int $agent_id = 0, public string $filename = '', ?string $layer = null ) {}
		public static function filename_error( string $filename ): ?string {
			return null;
		}
		public static function is_valid_filename( string $filename ): bool {
			return true;
		}
		public static function resolve_layer_for( string $filename ): string {
			return 'USER.md' === $filename ? 'user' : 'agent';
		}
		public function get_all(): array {
			return array( 'success' => true, 'user_id' => $this->user_id, 'agent_id' => $this->agent_id );
		}
		public function exists(): bool {
			return false;
		}
	}
}

namespace {
	if ( in_array( 'cli', $argv ?? array(), true ) ) {
		define( 'WP_CLI', true );
	}
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
	class WP_Ability {}

	$bundle_config            = static fn( string $slug ): array => array( 'datamachine_bundle' => array( 'bundle_slug' => $slug ) );
	$GLOBALS['wpdb']          = (object) array( 'last_error' => '' );
	$GLOBALS['ars_user']      = 0;
	$GLOBALS['ars_doing']     = array( 'wp_abilities_api_init' );
	$GLOBALS['ars_abilities'] = array();
	$GLOBALS['ars_created']   = null;
	// 1: administrator. 5: manager who owns agent 6. 8: manager with grants only.
	// 7: member without management. 9: log viewer. 11: settings manager.
	$GLOBALS['ars_caps']      = array(
		1  => array( 'manage_options' ),
		5  => array( 'datamachine_manage_flows', 'datamachine_manage_agents' ),
		7  => array( 'datamachine_use_tools', 'datamachine_create_own_agent' ),
		8  => array( 'datamachine_manage_flows' ),
		9  => array( 'datamachine_view_logs' ),
		11 => array( 'datamachine_manage_settings' ),
	);
	$GLOBALS['ars_grants']    = array( 8 => array( 2 => 'admin', 6 => 'viewer' ) );
	$GLOBALS['ars_agents']    = array(
		2 => array( 'agent_id' => 2, 'agent_slug' => 'main', 'agent_name' => 'Main', 'owner_id' => 1, 'agent_config' => $bundle_config( 'main-bundle' ) ),
		6 => array( 'agent_id' => 6, 'agent_slug' => 'team', 'agent_name' => 'Team', 'owner_id' => 5, 'agent_config' => $bundle_config( 'team-bundle' ) ),
	);
	$GLOBALS['ars_flows']     = array(
		1 => array( 'flow_id' => 1, 'flow_name' => 'One', 'agent_id' => 2, 'user_id' => 1, 'consecutive_failures' => 9 ),
		3 => array( 'flow_id' => 3, 'flow_name' => 'Three', 'agent_id' => 6, 'user_id' => 5, 'consecutive_failures' => 9 ),
	);
	$GLOBALS['ars_pipelines'] = array(
		1 => array( 'pipeline_id' => 1, 'agent_id' => 2, 'user_id' => 1 ),
		4 => array( 'pipeline_id' => 4, 'agent_id' => 6, 'user_id' => 5 ),
	);
	$GLOBALS['ars_jobs']      = array(
		10 => array( 'job_id' => 10, 'agent_id' => 2, 'user_id' => 1 ),
		12 => array( 'job_id' => 12, 'agent_id' => 6, 'user_id' => 5 ),
		13 => array( 'job_id' => 13, 'agent_id' => null, 'user_id' => 0 ),
		14 => array( 'job_id' => 14, 'agent_id' => null, 'user_id' => 9 ),
	);

	function __( $text ) {
		return $text;
	}
	function esc_html( $text ) {
		return (string) $text;
	}
	function absint( $value ) {
		return abs( (int) $value );
	}
	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
	}
	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}
	function sanitize_title( $value ) {
		return trim( strtolower( preg_replace( '/[^a-z0-9_\-]+/i', '-', (string) $value ) ), '-' );
	}
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
	function is_user_logged_in(): bool {
		return $GLOBALS['ars_user'] > 0;
	}
	function get_current_user_id(): int {
		return $GLOBALS['ars_user'];
	}
	function get_user_by( $field, $id ) {
		return isset( $GLOBALS['ars_caps'][ (int) $id ] ) ? (object) array( 'ID' => (int) $id ) : false;
	}
	function user_can( $user_id, $cap, ...$args ): bool {
		return in_array( $cap, $GLOBALS['ars_caps'][ (int) $user_id ] ?? array(), true );
	}
	function current_user_can( $cap, ...$args ): bool {
		return user_can( $GLOBALS['ars_user'], $cap );
	}
	function doing_action( $hook = null ): bool {
		return in_array( $hook, $GLOBALS['ars_doing'], true );
	}
	function did_action( $hook ): int {
		return 0;
	}
	function wp_doing_cron(): bool {
		return false;
	}
	function add_action( ...$args ): bool {
		return true;
	}
	function add_filter( ...$args ): bool {
		return true;
	}
	function do_action( ...$args ): void {}
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
	function get_site_option( $name, $default = false ) {
		return $default;
	}
	function get_option( $name, $default = false ) {
		return $default;
	}
	function wp_has_ability_category( $slug ): bool {
		return true;
	}
	function wp_register_ability_category( ...$args ) {
		return null;
	}
	function wp_register_ability( string $name, array $args ) {
		$GLOBALS['ars_abilities'][ $name ] = $args;
		return null;
	}

	require __DIR__ . '/smoke-bootstrap.php';

	use DataMachine\Abilities\PermissionHelper as P;

	new \DataMachine\Abilities\AgentAbilities();
	new \DataMachine\Abilities\AI\InspectRequestAbility();
	new \DataMachine\Abilities\Job\DeleteJobsAbility();
	new \DataMachine\Abilities\Job\RecoverStuckJobsAbility();
	$flow_health   = new \DataMachine\Abilities\Job\FlowHealthAbility();
	$problem_flows = new \DataMachine\Abilities\Job\ProblemFlowsAbility();
	new \DataMachine\Abilities\Handler\TestHandlerAbility();
	new \DataMachine\Abilities\DuplicateCheck\DuplicateCheckAbility();
	$processed = new \DataMachine\Abilities\ProcessedItemsAbilities();
	new \DataMachine\Abilities\AuthAbilities();
	$GLOBALS['ars_doing'] = array();

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		}
	};
	$as       = static function ( int $user_id ): void {
		P::clear_agent_context();
		$GLOBALS['ars_doing'] = array();
		$GLOBALS['ars_user']  = $user_id;
	};
	$allowed  = static fn( string $ability, array $input = array() ): bool => true === call_user_func( $GLOBALS['ars_abilities'][ "datamachine/{$ability}" ]['permission_callback'], $input );
	$code     = static fn( $result ): string => is_wp_error( $result ) ? $result->get_error_code() : '';

	$source       = array( 'source' => '/tmp/bundle.zip', 'slug' => 'main' );
	$site_wide    = array(
		array( 'inspect-agent-bundle', $source ),
		array( 'validate-agent-bundle', $source ),
		array( 'plan-agent-bundle-upgrade', $source ),
		array( 'rebase-agent-bundle-artifacts', $source ),
		array( 'apply-agent-bundle-upgrade', $source ),
		array( 'adopt-agent-bundle', $source ),
		array( 'resolve-agent-bundle-upgrade-action', array( 'pending_action_id' => 'x' ) ),
		array( 'run-agent-bundle', $source ),
		array( 'prune-agents', array() ),
		array( 'delete-jobs', array( 'type' => 'all' ) ),
		array( 'recover-stuck-jobs', array() ),
		array( 'disconnect-auth', array( 'handler_slug' => 'x' ) ),
		array( 'refresh-auth', array( 'handler_slug' => 'x' ) ),
		array( 'save-auth-config', array( 'handler_slug' => 'x' ) ),
	);
	// Ability, input naming agent 2's resources, input naming agent 6's.
	$per_resource = array(
		array( 'get-agent', array( 'agent' => 'main' ), array( 'agent' => 'team' ) ),
		array( 'update-agent', array( 'agent_id' => 2 ), array( 'agent_id' => 6 ) ),
		array( 'delete-agent', array( 'agent_slug' => 'main' ), array( 'agent_slug' => 'team' ) ),
		array( 'grant-agent-audience-access', array( 'agent' => 'main' ), array( 'agent' => 'team' ) ),
		array( 'rename-agent', array( 'old_slug' => 'main', 'new_slug' => 'n' ), array( 'old_slug' => 'team', 'new_slug' => 'n' ) ),
		array( 'recover-stuck-jobs', array( 'job_id' => 10 ), array( 'job_id' => 12 ) ),
		array( 'recover-stuck-jobs', array( 'flow_id' => 1 ), array( 'flow_id' => 3 ) ),
		array( 'test-handler', array( 'flow_id' => 1 ), array( 'flow_id' => 3 ) ),
		array( 'check-duplicate', array( 'flow_step_id' => 'a_1' ), array( 'flow_step_id' => 'a_3' ) ),
		array( 'clear-processed-items', array( 'clear_type' => 'flow', 'target_id' => 1 ), array( 'clear_type' => 'flow', 'target_id' => 3 ) ),
		array( 'clear-processed-items', array( 'clear_type' => 'pipeline', 'target_id' => 1 ), array( 'clear_type' => 'pipeline', 'target_id' => 4 ) ),
		array( 'check-processed-item', array( 'flow_step_id' => 'a_1' ), array( 'flow_step_id' => 'a_3' ) ),
		array( 'mark-items-processed', array( 'flow_step_id' => 'a_1' ), array( 'flow_step_id' => 'a_3' ) ),
		array( 'has-processed-history', array( 'flow_step_id' => 'a_1' ), array( 'flow_step_id' => 'a_3' ) ),
		array( 'set-auth-token', array( 'agent_id' => 2 ), array( 'agent_id' => 6 ) ),
	);
	$full_access  = static function ( string $who ) use ( $check, $allowed, $site_wide, $per_resource ): void {
		foreach ( $site_wide as $case ) {
			$check( $allowed( $case[0], $case[1] ), "{$who} keeps {$case[0]}" );
		}
		foreach ( $per_resource as $case ) {
			$check( $allowed( $case[0], $case[1] ) && $allowed( $case[0], $case[2] ), "{$who} keeps {$case[0]} for every owner" );
		}
	};

	if ( defined( 'WP_CLI' ) ) {
		$full_access( 'WP-CLI' );
		P::set_system_agent_context( 6, 5 );
		foreach ( $site_wide as $case ) {
			$check( ! $allowed( $case[0], $case[1] ), "WP-CLI: manager-owned agent is refused {$case[0]}" );
		}
		P::clear_agent_context();
		$check( 2 === count( \DataMachine\Abilities\AgentAbilities::listAgentBundles()['bundles'] ), 'WP-CLI lists every bundle' );
		exit( $failures ? 1 : 0 );
	}

	// Administrators and trusted runtimes keep full behaviour.
	$as( 1 );
	$full_access( 'administrator' );
	$as( 0 );
	$GLOBALS['ars_doing'] = array( 'action_scheduler_run_queue' );
	$full_access( 'scheduled queue' );
	P::set_system_agent_context( 6, 5 );
	foreach ( $site_wide as $case ) {
		$check( ! $allowed( $case[0], $case[1] ), "scheduled manager-owned agent is refused {$case[0]}" );
	}
	$check( ! $allowed( 'update-agent', array( 'agent' => 'main' ) ), 'scheduled manager-owned agent is refused another agent' );
	\DataMachine\Abilities\AgentAbilities::createAgent( array( 'agent_slug' => 'fresh', 'owner_id' => 1 ) );
	$check( null === $GLOBALS['ars_created'], 'scheduled manager-owned agent stays on the self-service limit' );
	P::set_system_agent_context( 2, 1 );
	$check( $allowed( 'run-agent-bundle', $source ), 'scheduled administrator-owned agent keeps bundle runs' );
	$output = array();
	$status = 0;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' cli 2>&1', $output, $status );
	$check( 0 === $status, 'WP-CLI child assertions: ' . implode( ' | ', $output ) );

	// A delegated manager works with owned resources only.
	$as( 5 );
	foreach ( $site_wide as $case ) {
		$check( ! $allowed( $case[0], $case[1] ), "manager is refused site-wide {$case[0]}" );
	}
	foreach ( $per_resource as $case ) {
		$check( ! $allowed( $case[0], $case[1] ), "manager is refused {$case[0]} for another owner" );
		$check( $allowed( $case[0], $case[2] ), "manager keeps {$case[0]} for an owned resource" );
	}
	$check( $allowed( 'get-agent', array( 'me' => true ) ), 'manager keeps the me lookup' );
	$check( ! $allowed( 'get-agent', array( 'me' => true, 'agent' => 'main' ) ), 'me does not widen a named lookup' );
	$check( $allowed( 'delete-agent', array( 'agent' => 'missing' ) ), 'unknown agents reach the executor for a not-found result' );

	// Role grants.
	$as( 8 );
	$check( $allowed( 'update-agent', array( 'agent' => 'main' ) ), 'admin grant allows updating the agent' );
	$check( ! $allowed( 'update-agent', array( 'agent' => 'team' ) ), 'viewer grant does not allow updating the agent' );

	// A token narrowed to flow management does not administer agents or accounts.
	$as( 1 );
	P::set_agent_context( 6, 1, array( 'datamachine_manage_flows' ), 77 );
	$check( ! $allowed( 'apply-agent-bundle-upgrade', $source ), 'narrowed token is refused bundle upgrades' );
	$check( ! $allowed( 'save-auth-config', array( 'handler_slug' => 'x' ) ), 'narrowed token is refused provider settings' );
	$narrowed_scope = \DataMachine\Abilities\DailyMemoryAbilities::resolveScope( array( 'user_id' => 5, 'agent_id' => 2 ) );
	$check( 'daily_memory_scope_denied' === $code( $narrowed_scope ), 'token narrowed to flows is refused another daily memory scope' );
	P::set_agent_context( 6, 1, array( 'datamachine_manage_settings' ), 79 );
	$check( ! $allowed( 'delete-jobs', array( 'type' => 'all' ) ), 'token without flow management is refused job deletion' );
	$check( ! $allowed( 'recover-stuck-jobs' ), 'token without flow management is refused site-wide recovery' );
	P::set_agent_context( 6, 1, null, 78 );
	$check( $allowed( 'delete-jobs', array( 'type' => 'all' ) ), 'unrestricted administrator token keeps job deletion' );
	$check( $allowed( 'apply-agent-bundle-upgrade', $source ), 'unrestricted administrator token keeps bundle upgrades' );

	// Bundle listings.
	$as( 5 );
	$bundles = \DataMachine\Abilities\AgentAbilities::listAgentBundles()['bundles'];
	$check( array( 6 ) === array_column( $bundles, 'agent_id' ), 'manager lists accessible bundles only' );
	$check( empty( \DataMachine\Abilities\AgentAbilities::getAgentBundleStatus( array( 'slug' => 'main' ) )['success'] ), 'manager is refused another owner bundle status' );

	// Agent creation: only agent administrators choose owner and full config.
	$create = array( 'agent_slug' => 'fresh', 'owner_id' => 1, 'config' => array( 'description' => 'd', 'tool_policy' => array( 'x' ) ) );
	$as( 8 );
	\DataMachine\Abilities\AgentAbilities::createAgent( $create );
	$check( 8 === ( $GLOBALS['ars_created']['owner_id'] ?? 0 ), 'manager creates agents for themselves' );
	$check( array( 'description' => 'd' ) === ( $GLOBALS['ars_created']['config'] ?? null ), 'manager-created agents keep descriptive config only' );
	$as( 1 );
	\DataMachine\Abilities\AgentAbilities::createAgent( array( 'owner_id' => 5 ) + $create );
	$check( 5 === $GLOBALS['ars_created']['owner_id'] && $create['config'] + array( 'human_facing' => true ) === $GLOBALS['ars_created']['config'], 'administrator chooses owner and config' );

	// Job and flow reports.
	$as( 5 );
	$check( 'flow_access_denied' === $code( $flow_health->execute( array( 'flow_id' => 1 ) ) ), 'manager is refused another owner flow health' );
	$check( 'flow_access_denied' !== $code( $flow_health->execute( array( 'flow_id' => 3 ) ) ), 'manager reads own flow health' );
	$check( array( 3 ) === array_column( $problem_flows->execute( array( 'threshold' => 3 ) )['failing'], 'flow_id' ), 'manager sees own problem flows' );
	$check( 1 === $processed->executeReportStaleDeferrals( array() )['count'], 'manager sees own stale deferrals' );
	$as( 1 );
	$check( 2 === count( $problem_flows->execute( array( 'threshold' => 3 ) )['failing'] ), 'administrator sees every problem flow' );
	$check( 2 === $processed->executeReportStaleDeferrals( array() )['count'], 'administrator sees every stale deferral' );

	// Request inspection.
	$inspect = $GLOBALS['ars_abilities']['datamachine/inspect-ai-request']['execute_callback'];
	$inspected = static function ( int $job_id ) use ( $inspect, $code ): string {
		try {
			return $code( call_user_func( $inspect, array( 'job_id' => $job_id ) ) );
		} catch ( \Throwable $e ) {
			return 'reached-inspector';
		}
	};
	$as( 9 );
	$check( 'job_access_denied' === $inspected( 10 ), 'log viewer is refused another owner job' );
	$check( 'job_access_denied' === $inspected( 13 ), 'log viewer is refused an ownerless job' );
	$check( 'job_access_denied' !== $inspected( 14 ), 'log viewer inspects an owned job' );
	$as( 1 );
	$check( 'job_access_denied' !== $inspected( 13 ), 'administrator inspects any job' );

	// Connected accounts.
	$as( 5 );
	$check( ! $allowed( 'revoke-auth-for-user', array( 'user_id' => 1 ) ), 'manager is refused revoking another user account' );
	$check( $allowed( 'revoke-auth-for-user', array( 'user_id' => 5 ) ), 'manager revokes own account' );
	$check( ! $allowed( 'set-auth-token', array( 'user_id' => 1 ) ), 'manager is refused setting another user token' );
	$check( $allowed( 'set-auth-token', array() ), 'manager sets own token' );
	$as( 11 );
	$check( $allowed( 'save-auth-config', array( 'handler_slug' => 'x' ) ), 'settings manager saves provider settings' );
	$check( ! $allowed( 'save-auth-config', array( 'agent_id' => 2 ) ), 'settings manager is refused another agent account' );

	// Memory scopes.
	$daily  = static fn( array $input, string $role = 'viewer' ) => \DataMachine\Abilities\DailyMemoryAbilities::resolveScope( $input, $role );
	$memory = static fn( array $input ) => \DataMachine\Abilities\AgentMemoryAbilities::getMemory( $input );
	$files  = static fn( array $input ): string => $code( \DataMachine\Abilities\InjectableMemoryFilesAbility::listInjectableFiles( $input ) );
	$as( 5 );
	$check( 'daily_memory_scope_denied' === $code( $daily( array( 'agent_id' => 2 ) ) ), 'manager is refused another agent daily memory' );
	$check( 'daily_memory_scope_denied' === $code( $daily( array( 'user_id' => 1 ) ) ), 'manager is refused another user daily memory' );
	$check( array( 'user_id' => 5, 'agent_id' => 6 ) === $daily( array( 'agent_id' => 6 ), 'operator' ), 'manager keeps own daily memory' );
	$check( 'memory_agent_access_denied' === $code( $memory( array( 'agent_id' => 2 ) ) ), 'manager is refused another agent memory' );
	$check( 'memory_user_scope_mismatch' === $code( $memory( array( 'file' => 'USER.md', 'user_id' => 1 ) ) ), 'manager is refused another user memory' );
	$check( ! is_wp_error( $memory( array( 'agent_id' => 6 ) ) ), 'manager reads own agent memory' );
	$check( 'memory_scope_denied' === $files( array( 'agent_id' => 2 ) ), 'manager is refused another agent injectable files' );
	$as( 8 );
	$check( ! is_wp_error( $memory( array( 'agent_id' => 6 ) ) ), 'viewer grant reads agent memory' );
	$check( 'daily_memory_scope_denied' === $code( $daily( array( 'agent_id' => 6 ), 'operator' ) ), 'viewer grant does not write daily memory' );
	$as( 1 );
	$check( array( 'user_id' => 5, 'agent_id' => 6 ) === $daily( array( 'user_id' => 5, 'agent_id' => 6 ), 'operator' ), 'administrator names any daily memory scope' );
	$check( ! is_wp_error( $memory( array( 'agent_id' => 6, 'user_id' => 5 ) ) ), 'administrator reads any agent memory' );
	$lists = static function ( array $input ) use ( $files ): bool {
		try {
			return 'memory_scope_denied' !== $files( $input );
		} catch ( \Throwable $e ) {
			return true; // Reached the listing.
		}
	};
	$slug = static fn( int $id ): array => array( 'agent_slug' => $GLOBALS['ars_agents'][ $id ]['agent_slug'] );
	$check( $lists( array( 'agent_id' => 6 ) ), 'administrator lists any agent injectable files' );
	$check( $lists( $slug( 6 ) ), 'administrator lists any agent injectable files by slug' );
	$as( 8 );
	$check( $lists( $slug( 6 ) ), 'viewer grant lists agent injectable files by slug' );
	$check( ! $lists( $slug( 6 ) + array( 'user_id' => 5 ) ), 'viewer grant is refused another user injectable files' );
	$as( 5 );
	$check( ! $lists( $slug( 2 ) ), 'manager is refused another agent injectable files by slug' );

	if ( $failures ) {
		fwrite( STDERR, "{$failures} failure(s)\n" );
		exit( 1 );
	}
	echo "Ability resource scope smoke passed.\n";
}
