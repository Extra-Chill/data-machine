<?php
/**
 * Smoke test: PermissionHelper scope enforcement for runtime contexts,
 * workflow rows, settings, logs, and agent files.
 *
 * Run with: php tests/permission-scope-hardening-smoke.php
 *
 * Covers:
 * - An acting agent is bounded by its owner's capabilities and token ceiling
 *   inside Action Scheduler and WP-CLI runs; principal-less operator runtimes
 *   stay trusted.
 * - Flow, pipeline, flow-step, job, and agent references in workflow ability
 *   input require row access; list filters are scoped for non-privileged callers.
 * - Settings writes and unmasked tool config require manage_settings.
 * - Log reads are scoped to accessible agents, clearing logs is settings-level,
 *   and credential-like URL query values are redacted before storage.
 * - Agent-file abilities require access to the addressed agent and user.
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Core\Database\Flows {
	class Flows {
		public function get_flow( int $flow_id ): ?array {
			return $GLOBALS['psh_flows'][ $flow_id ] ?? null;
		}
	}
}

namespace DataMachine\Core\Database\Pipelines {
	class Pipelines {
		public function get_pipeline( int $pipeline_id ): ?array {
			return $GLOBALS['psh_pipelines'][ $pipeline_id ] ?? null;
		}
	}
}

namespace DataMachine\Core\Database\Jobs {
	class Jobs {
		public function get_job( int $job_id ): ?array {
			return $GLOBALS['psh_jobs'][ $job_id ] ?? null;
		}
	}
}

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public function get_agent( int $agent_id ): ?array {
			return $GLOBALS['psh_agents'][ $agent_id ] ?? null;
		}

		public function get_all_by_owner_id( int $owner_id ): array {
			return array_values( array_filter( $GLOBALS['psh_agents'], static fn( $a ) => (int) $a['owner_id'] === $owner_id ) );
		}

		public function get_by_owner_id( int $owner_id ): ?array {
			return $this->get_all_by_owner_id( $owner_id )[0] ?? null;
		}
	}

	class AgentAccess {
		public function get_access( string $agent_id, int $user_id ) {
			return null;
		}

		public function get_agent_ids_for_user( int $user_id ): array {
			return $GLOBALS['psh_grants'][ $user_id ] ?? array();
		}
	}
}

namespace {
	if ( in_array( 'cli', $argv ?? array(), true ) ) {
		define( 'WP_CLI', true );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['psh_user']    = 0;
	$GLOBALS['psh_doing']   = array();
	$GLOBALS['psh_filters'] = array();
	$GLOBALS['psh_caps']    = array(
		1 => array( 'read', 'manage_options' ),
		5 => array( 'read', 'datamachine_manage_flows', 'datamachine_manage_agents' ),
		7 => array( 'read', 'edit_posts', 'datamachine_use_tools' ),
		9 => array( 'read', 'datamachine_view_logs' ),
	);
	$GLOBALS['psh_agents']    = array(
		2 => array( 'agent_id' => 2, 'owner_id' => 1 ),
		6 => array( 'agent_id' => 6, 'owner_id' => 5 ),
		42 => array( 'agent_id' => 42, 'owner_id' => 7 ),
	);
	$GLOBALS['psh_flows']     = array(
		1 => array( 'flow_id' => 1, 'agent_id' => '2', 'user_id' => '1' ),
		3 => array( 'flow_id' => 3, 'agent_id' => '6', 'user_id' => '5' ),
	);
	$GLOBALS['psh_pipelines'] = array(
		1 => array( 'pipeline_id' => 1, 'agent_id' => '2', 'user_id' => '1' ),
		4 => array( 'pipeline_id' => 4, 'agent_id' => '6', 'user_id' => '5' ),
	);
	$GLOBALS['psh_jobs']      = array(
		10 => array( 'job_id' => 10, 'agent_id' => '2', 'user_id' => '1' ),
	);
	$GLOBALS['psh_grants']    = array();

	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
	}
	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}
	function __( $text ) {
		return $text;
	}
	function absint( $value ) {
		return abs( (int) $value );
	}
	function is_user_logged_in(): bool {
		return $GLOBALS['psh_user'] > 0;
	}
	function get_current_user_id(): int {
		return $GLOBALS['psh_user'];
	}
	function user_can( $user_id, $cap, ...$args ): bool {
		return in_array( $cap, $GLOBALS['psh_caps'][ (int) $user_id ] ?? array(), true );
	}
	function current_user_can( $cap, ...$args ): bool {
		return user_can( $GLOBALS['psh_user'], $cap, ...$args );
	}
	function doing_action( $hook = null ): bool {
		return in_array( $hook, $GLOBALS['psh_doing'], true );
	}
	function wp_doing_cron(): bool {
		return false;
	}
	function map_meta_cap( $cap, $user_id, ...$args ): array {
		return array( 'edit_others_posts' );
	}
	function apply_filters( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['psh_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}

	require __DIR__ . '/smoke-bootstrap.php';

	use DataMachine\Abilities\PermissionHelper as P;

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		}
	};

	$reset = static function (): void {
		P::clear_agent_context();
		$GLOBALS['psh_user']    = 0;
		$GLOBALS['psh_doing']   = array();
		$GLOBALS['psh_filters'] = array();
		$GLOBALS['psh_grants']  = array();
	};

	// ---------------------------------------------------------------------
	// CLI child process: acting agents stay bounded under WP-CLI.
	// ---------------------------------------------------------------------
	if ( defined( 'WP_CLI' ) ) {
		P::set_system_agent_context( 42, 7 );
		$check( ! P::can( 'manage_settings' ), 'CLI: author-owned agent cannot manage settings' );
		$check( ! P::can( 'manage_agents' ), 'CLI: author-owned agent cannot manage agents' );
		$check( ! P::can_wp_capability( 'edit_post', 1 ), 'CLI: author-owned agent lacks edit_post' );
		$check( P::can( 'use_tools' ), 'CLI: author-owned agent keeps owner use_tools' );
		P::clear_agent_context();

		$check( P::can( 'manage_settings' ), 'CLI: operator CLI with no acting agent stays trusted' );
		$check( P::can_wp_capability( 'edit_post', 1 ), 'CLI: operator CLI can_wp_capability stays trusted' );
		$check( P::can_access_agent( 2 ), 'CLI: operator CLI can address any agent' );
		$check( P::can_access_workflow_input( array( 'flow_id' => 1 ) ), 'CLI: operator CLI can address any flow' );

		exit( $failures ? 1 : 0 );
	}

	// ---------------------------------------------------------------------
	// Runtime contexts.
	// ---------------------------------------------------------------------
	$reset();
	$GLOBALS['psh_doing'] = array( 'action_scheduler_run_queue' );

	P::set_system_agent_context( 42, 7 );
	$check( ! P::can( 'manage_settings' ), 'queue: author-owned agent cannot manage settings' );
	$check( ! P::can( 'manage_agents' ), 'queue: author-owned agent cannot manage agents' );
	$check( ! P::can_manage(), 'queue: author-owned agent is not an operator' );
	$check( ! P::can_wp_capability( 'edit_post', 1 ), 'queue: author-owned agent lacks edit_post' );
	$check( ! P::can_wp_capability( 'publish_posts' ), 'queue: author-owned agent lacks publish_posts' );
	$check( P::can( 'use_tools' ), 'queue: author-owned agent keeps owner use_tools' );
	$check( ! P::is_trusted_runtime(), 'queue: acting agent disables trusted runtime' );

	P::set_agent_context( 42, 7, array( 'read' ), 99 );
	$check( ! P::can( 'manage_settings' ), 'queue: read-ceiling token cannot manage settings' );
	$check( ! P::can_wp_capability( 'edit_post', 1 ), 'queue: read-ceiling token lacks edit_post' );
	P::clear_agent_context();

	$check( P::is_trusted_runtime(), 'queue: principal-less run is trusted' );
	$check( P::can( 'manage_settings' ), 'queue: principal-less run keeps operator access' );
	$check( P::can_wp_capability( 'edit_post', 1 ), 'queue: principal-less run keeps object access' );

	$authenticated_result = P::run_as_authenticated( static fn() => P::can( 'manage_settings' ), 7 );
	$check( ! $authenticated_result, 'queue: authenticated acting user is evaluated on its own capabilities' );
	$check( P::run_as_authenticated( static fn() => P::can( 'manage_settings' ) ), 'queue: system authenticated context stays trusted' );

	$GLOBALS['psh_filters']['datamachine_trusted_runtime_context'][] = static fn() => false;
	$check( ! P::can( 'manage_settings' ), 'queue: trusted runtime is filterable' );
	$reset();

	$check( ! P::can( 'manage_settings' ), 'web: anonymous request is not trusted' );

	$output = array();
	$code   = 0;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' cli 2>&1', $output, $code );
	$check( 0 === $code, 'CLI child process assertions: ' . implode( ' | ', $output ) );

	// ---------------------------------------------------------------------
	// Workflow row access.
	// ---------------------------------------------------------------------
	$reset();
	$GLOBALS['psh_user'] = 5; // Operator with manage_flows/manage_agents, not an administrator.

	$check( P::can_manage(), 'operator passes the coarse management gate' );
	$check( ! P::can_access_workflow_input( array( 'flow_id' => 1 ) ), 'operator cannot address another owner flow' );
	$check( P::can_access_workflow_input( array( 'flow_id' => 3 ) ), 'operator can address own flow' );
	$check( P::can_access_workflow_input( array( 'flow_id' => 999 ) ), 'missing flow defers to not-found handling' );
	$check( ! P::can_access_workflow_input( array( 'source_flow_id' => 1 ) ), 'duplicate source flow is checked' );
	$check( ! P::can_access_workflow_input( array( 'flow_step_id' => 'abc-def_1' ) ), 'flow_step_id resolves its flow' );
	$check( P::can_access_workflow_input( array( 'flow_step_id' => 'abc-def_3' ) ), 'own flow_step_id is accessible' );
	$check( ! P::can_access_workflow_input( array( 'pipeline_id' => 1 ) ), 'operator cannot address another owner pipeline' );
	$check( P::can_access_workflow_input( array( 'pipeline_id' => 4 ) ), 'operator can address own pipeline' );
	$check( ! P::can_access_workflow_input( array( 'target_pipeline_id' => 1 ) ), 'duplicate target pipeline is checked' );
	$check( ! P::can_access_workflow_input( array( 'pipeline_ids' => array( 4, 1 ) ) ), 'export pipeline_ids are checked' );
	$check( ! P::can_access_workflow_input( array( 'pipeline_step_id' => '1_uuid' ) ), 'pipeline_step_id resolves its pipeline' );
	$check( ! P::can_access_workflow_input( array( 'agent_id' => 2 ) ), 'create/update cannot bind a foreign agent' );
	$check( P::can_access_workflow_input( array( 'agent_id' => 6 ) ), 'create/update can bind own agent' );
	$check( ! P::can_access_workflow_input( array( 'job_id' => 10 ) ), 'engine job_id is checked' );
	$check( ! P::can_access_workflow_input( array( 'updates' => array( array( 'flow_id' => 3 ), array( 'flow_id' => 1 ) ) ) ), 'nested updates are checked' );
	$check( ! P::can_access_workflow_input( array( 'flows' => array( array( 'pipeline_id' => 1 ) ) ) ), 'bulk create entries are checked' );
	$check( ! P::can_access_workflow_input( array( 'global_scope' => true ) ), 'global scope needs privileged access' );
	$check( ! P::can_manage_workflow_input( array( 'flow_id' => 1 ) ), 'combined gate denies foreign flow' );
	$check( P::can_manage_workflow_input( array( 'flow_id' => 3 ) ), 'combined gate allows own flow' );
	$check( P::can_manage_workflow_input(), 'combined gate without input is the management gate' );

	$check( array( 5, null ) === P::scope_owner_filters( null, null ), 'unfiltered list scoped to acting user' );
	$check( array( 5, null ) === P::scope_owner_filters( 1, null ), 'foreign user filter replaced by acting user' );
	$check( array( 5, null ) === P::scope_owner_filters( null, 2 ), 'foreign agent filter replaced by acting user' );
	$check( array( null, 6 ) === P::scope_owner_filters( null, 6 ), 'accessible agent filter kept' );

	$GLOBALS['psh_user'] = 1; // Administrator.
	$check( P::can_access_workflow_input( array( 'flow_id' => 3, 'pipeline_id' => 4, 'agent_id' => 6, 'job_id' => 10 ) ), 'administrator can address any row' );
	$check( array( 3, null ) === P::scope_owner_filters( 3, null ), 'administrator keeps requested filters' );
	$check( P::can_access_workflow_input( array( 'global_scope' => true ) ), 'administrator can use global scope' );

	// Pipeline AI step for an operator-owned agent inside the queue.
	$reset();
	$GLOBALS['psh_doing'] = array( 'action_scheduler_run_queue' );
	$GLOBALS['psh_user']  = 5;
	P::set_system_agent_context( 6, 5 );
	$check( ! P::can_access_workflow_input( array( 'flow_id' => 1 ) ), 'pipeline agent cannot address another owner flow' );
	$check( P::can_access_workflow_input( array( 'flow_id' => 3 ) ), 'pipeline agent can address own flow' );
	$reset();

	$helper_sources = array(
		'inc/Abilities/Flow/FlowHelpers.php',
		'inc/Abilities/FlowStep/FlowStepHelpers.php',
		'inc/Abilities/Pipeline/PipelineHelpers.php',
		'inc/Abilities/Engine/EngineHelpers.php',
		'inc/Abilities/PipelineStepAbilities.php',
		'inc/Abilities/File/FlowFileAbilities.php',
	);
	foreach ( $helper_sources as $relative ) {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/' . $relative );
		$check( false !== strpos( $source, 'PermissionHelper::can_manage_workflow_input( $input )' ), "{$relative} gates on workflow row access" );
	}
	foreach ( array( 'inc/Abilities/Flow/GetFlowsAbility.php', 'inc/Abilities/Pipeline/GetPipelinesAbility.php' ) as $relative ) {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/' . $relative );
		$check( false !== strpos( $source, 'PermissionHelper::scope_owner_filters(' ), "{$relative} scopes list filters" );
	}

	// ---------------------------------------------------------------------
	// Settings.
	// ---------------------------------------------------------------------
	$settings = ( new \ReflectionClass( \DataMachine\Abilities\SettingsAbilities::class ) )->newInstanceWithoutConstructor();

	$GLOBALS['psh_user'] = 5;
	$check( ! P::can_manage_settings(), 'flow/agent manager is not a settings manager' );
	$check( $settings->checkPermission(), 'flow/agent manager keeps read-only settings access' );
	$check( $settings->checkToolConfigReadPermission( array( 'tool_id' => 'web_search' ) ), 'masked tool config stays readable' );
	$check( ! $settings->checkToolConfigReadPermission( array( 'tool_id' => 'web_search', 'show_secrets' => true ) ), 'unmasked tool config needs manage_settings' );
	$check( ! $settings->checkSettingsWritePermission(), 'settings writes need manage_settings' );

	$GLOBALS['psh_user'] = 1;
	$check( $settings->checkToolConfigReadPermission( array( 'show_secrets' => true ) ), 'administrator can read unmasked tool config' );
	$check( $settings->checkSettingsWritePermission(), 'administrator can write settings' );

	$settings_source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Abilities/SettingsAbilities.php' );
	$check( 3 === substr_count( $settings_source, "'permission_callback' => array( \$this, 'checkSettingsWritePermission' )" ), 'update-settings, save-tool-config, update-handler-defaults use the settings gate' );
	$check( false !== strpos( $settings_source, "! empty( \$input['show_secrets'] ) && PermissionHelper::can_manage_settings()" ), 'executor re-checks show_secrets' );

	// ---------------------------------------------------------------------
	// Logs.
	// ---------------------------------------------------------------------
	$reset();
	$GLOBALS['psh_user'] = 9; // view_logs only.
	$check( \DataMachine\Abilities\LogAbilities::canReadLogs( array() ), 'log viewer can read logs' );
	$check( ! \DataMachine\Abilities\LogAbilities::canReadLogs( array( 'agent_id' => 2 ) ), 'log viewer cannot target an inaccessible agent' );
	$check( ! P::can_manage_settings(), 'log viewer cannot clear logs' );

	$scoped = new \ReflectionMethod( \DataMachine\Abilities\LogAbilities::class, 'scopedLogAgentIds' );
	$check( array() === $scoped->invoke( null, array() ), 'log viewer without agents sees no agent rows' );
	$GLOBALS['psh_grants'][9] = array( 6 );
	$GLOBALS['psh_filters']['datamachine_can_access_agent'][] = static fn( $can, $agent_id, $user_id ) => $can || in_array( (int) $agent_id, $GLOBALS['psh_grants'][ $user_id ] ?? array(), true );
	$check( array( 6 ) === $scoped->invoke( null, array() ), 'log viewer sees granted agents only' );
	$check( null === $scoped->invoke( null, array( 'agent_id' => 6 ) ), 'log viewer may target a granted agent' );

	$GLOBALS['psh_user'] = 1;
	$check( null === $scoped->invoke( null, array() ), 'administrator reads every agent log' );
	$check( P::can_manage_settings(), 'administrator can clear logs' );

	$log_source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Abilities/LogAbilities.php' );
	$check( false !== strpos( $log_source, "'permission_callback' => fn() => PermissionHelper::can_manage_settings()," ), 'clear-logs uses the settings gate' );

	$redacted = \DataMachine\Core\Database\Logs\LogRepository::redact_url_secrets( 'Request failed for https://feeds.example.com/private.xml?token=FEED-SECRET-123&page=2&api_key=abc&X-Amz-Signature=deadbeef' );
	$check( false === strpos( $redacted, 'FEED-SECRET-123' ), 'token query value redacted' );
	$check( false === strpos( $redacted, '=abc' ), 'api_key query value redacted' );
	$check( false === strpos( $redacted, 'deadbeef' ), 'signature query value redacted' );
	$check( false !== strpos( $redacted, 'page=2' ), 'ordinary query values kept' );
	$check( 'No URL here' === \DataMachine\Core\Database\Logs\LogRepository::redact_url_secrets( 'No URL here' ), 'plain messages unchanged' );

	// ---------------------------------------------------------------------
	// Agent files.
	// ---------------------------------------------------------------------
	$files = ( new \ReflectionClass( \DataMachine\Abilities\File\AgentFileAbilities::class ) )->newInstanceWithoutConstructor();

	$GLOBALS['psh_user'] = 5;
	$check( ! $files->checkPermission( array( 'agent_id' => 2, 'filename' => 'MEMORY.md' ) ), 'manager cannot read a foreign agent file' );
	$check( ! $files->checkWritePermission( array( 'agent_id' => 2, 'filename' => 'MEMORY.md' ) ), 'manager cannot write a foreign agent file' );
	$check( $files->checkPermission( array( 'agent_id' => 6, 'filename' => 'MEMORY.md' ) ), 'manager can read own agent file' );
	$check( $files->checkWritePermission( array( 'agent_id' => 6, 'filename' => 'MEMORY.md' ) ), 'manager can write own agent file' );
	$check( ! $files->checkPermission( array( 'agent_id' => 6, 'user_id' => 1 ) ), 'manager cannot address another user layer' );
	$check( $files->checkPermission( array() ), 'manager without targets addresses own layer' );

	$GLOBALS['psh_user'] = 7; // No management capability.
	$check( ! $files->checkPermission( array() ), 'non-manager cannot list agent files' );

	$GLOBALS['psh_user'] = 1;
	$check( $files->checkWritePermission( array( 'agent_id' => 6, 'user_id' => 5 ) ), 'administrator can address any agent and user' );

	if ( $failures ) {
		fwrite( STDERR, "{$failures} failure(s)\n" );
		exit( 1 );
	}

	echo "Permission scope hardening smoke passed.\n";
}
