<?php
/**
 * Smoke test for the headless agent bundle runner contract.
 *
 * Run with: php tests/agent-bundle-runner-contract-smoke.php
 *
 * @package DataMachine\Tests
 */

$root     = dirname( __DIR__ );
$failures = array();
$passes   = 0;

defined( 'ABSPATH' ) || define( 'ABSPATH', $root . '/' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code, private string $message, private $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? '';
	}
}

if ( ! function_exists( 'datamachine_merge_engine_data' ) ) {
	function datamachine_merge_engine_data( int $job_id, array $data ): bool {
		$GLOBALS['datamachine_bundle_runner_engine_data_merges'][] = array(
			'job_id' => $job_id,
			'data'   => $data,
		);
		return true;
	}
}

if ( ! function_exists( 'datamachine_append_engine_state_event' ) ) {
	function datamachine_append_engine_state_event( int $job_id, string $type, array $patch, array $metadata = array() ): ?array {
		$GLOBALS['datamachine_bundle_runner_engine_data_merges'][] = array(
			'job_id'   => $job_id,
			'type'     => $type,
			'data'     => $patch,
			'metadata' => $metadata,
		);
		return array( 'version' => count( $GLOBALS['datamachine_bundle_runner_engine_data_merges'] ) );
	}
}

function datamachine_bundle_runner_assert( bool $condition, string $label, array &$failures, int &$passes ): void {
	if ( $condition ) {
		++$passes;
		echo "  PASS {$label}\n";
		return;
	}

	$failures[] = $label;
	echo "  FAIL {$label}\n";
}

echo "agent-bundle-runner-contract-smoke\n";

echo "\n[3] Runner exposes semantic outputs while preserving raw engine data\n";
require_once $root . '/inc/Core/JobStatus.php';
require_once $root . '/inc/Core/DataPath.php';
require_once $root . '/inc/Core/AbilityResult.php';
require_once $root . '/inc/Engine/AI/Tools/HostToolPolicy.php';
require_once $root . '/inc/Engine/Bundle/AgentBundleRunner.php';
require_once $root . '/inc/Abilities/Flow/FlowHelpers.php';
require_once $root . '/inc/Abilities/Flow/QueueAbility.php';
require_once $root . '/inc/Core/Steps/FlowStepConfig.php';
require_once $root . '/inc/Core/Steps/FlowStepConfigFactory.php';
require_once $root . '/inc/Core/Steps/EphemeralPipelineStepId.php';
require_once $root . '/inc/Core/Steps/AI/HandlerCallLimit.php';
require_once $root . '/inc/Core/Steps/WorkflowConfigFactory.php';
$runner_reflection = new ReflectionClass( DataMachine\Engine\Bundle\AgentBundleRunner::class );
$runner_instance   = $runner_reflection->newInstanceWithoutConstructor();

$present_run_error = $runner_reflection->getMethod( 'present_run_error' );
$native_failure    = $present_run_error->invoke(
	$runner_instance,
	new WP_Error(
		'enqueue_failed',
		'Could not enqueue workflow.',
		array(
			'status'        => 503,
			'job_id'        => 77,
			'retryable'     => true,
			'enqueue_state' => 'insert_failed',
			'ownership'     => 'scheduler',
			'recovery'      => 'replay',
			'diagnostics'   => array( 'action_id' => 91 ),
		)
	)
);
datamachine_bundle_runner_assert( false === $native_failure['success'], 'native workflow failure normalizes to bundle envelope', $failures, $passes );
datamachine_bundle_runner_assert( 77 === $native_failure['job_id'], 'bundle failure keeps job id top-level', $failures, $passes );
datamachine_bundle_runner_assert( true === $native_failure['retryable'], 'bundle failure keeps retryability top-level', $failures, $passes );
datamachine_bundle_runner_assert( 'insert_failed' === $native_failure['enqueue_state'], 'bundle failure keeps enqueue state top-level', $failures, $passes );
datamachine_bundle_runner_assert( 'scheduler' === $native_failure['ownership'], 'bundle failure keeps ownership top-level', $failures, $passes );
datamachine_bundle_runner_assert( 'replay' === $native_failure['recovery'], 'bundle failure keeps recovery top-level', $failures, $passes );
datamachine_bundle_runner_assert( 91 === $native_failure['diagnostics']['action_id'], 'bundle failure keeps diagnostics top-level', $failures, $passes );
datamachine_bundle_runner_assert( 503 === $native_failure['wp_error_data']['status'], 'bundle failure retains complete native error data', $failures, $passes );

echo "\n[2a] Runner accepts direct workflow overrides\n";
$workflow_override = $runner_reflection->getMethod( 'workflow_override_from_input' );
$inline_override   = $workflow_override->invoke(
	$runner_instance,
	array(
		'execute_workflow' => array(
			'workflow'     => array(
				'steps' => array(
					array(
						'step_type' => 'ai',
						'label'     => 'Inline override',
					),
				),
			),
			'initial_data' => array( 'job_source' => 'inline_override' ),
		),
	)
);
datamachine_bundle_runner_assert( true === ( $inline_override['success'] ?? false ), 'inline workflow override resolves', $failures, $passes );
datamachine_bundle_runner_assert( 'Inline override' === ( $inline_override['workflow']['steps'][0]['label'] ?? null ), 'inline workflow override unwraps workflow payload', $failures, $passes );
datamachine_bundle_runner_assert( 'inline_override' === ( $inline_override['initial_data']['job_source'] ?? null ), 'inline workflow override preserves initial_data', $failures, $passes );

$workflow_path = sys_get_temp_dir() . '/datamachine-agent-bundle-workflow-override-' . uniqid( '', true ) . '.json';
file_put_contents(
	$workflow_path,
	json_encode(
		array(
			'workflow' => array(
				'steps' => array(
					array(
						'step_type' => 'ai',
						'label'     => 'Path override',
					),
				),
			),
		)
	)
);
$path_override = $workflow_override->invoke( $runner_instance, array( 'execute_workflow_path' => $workflow_path ) );
@unlink( $workflow_path );
datamachine_bundle_runner_assert( true === ( $path_override['success'] ?? false ), 'file workflow override resolves', $failures, $passes );
datamachine_bundle_runner_assert( 'Path override' === ( $path_override['workflow']['steps'][0]['label'] ?? null ), 'file workflow override unwraps workflow payload', $failures, $passes );

$initial_data_from_workflow_input = $runner_reflection->getMethod( 'initial_data_from_workflow_input' );
$runtime_initial_data             = $initial_data_from_workflow_input->invoke(
	$runner_instance,
	array(
		'input' => array(
			'wait_for_completion' => true,
			'site_kind'           => 'store',
			'outputs'             => array(
				'typed_artifacts' => array(
					'concept_packet' => array(
						'schema'   => 'example-agent/ConceptPacket/v1',
						'artifact' => 'ConceptPacket',
						'payload'  => array( 'title' => 'Kiln Shelf Supply' ),
					),
				),
			),
		),
	)
);
datamachine_bundle_runner_assert( 'store' === ( $runtime_initial_data['site_kind'] ?? null ), 'runtime workflow input scalar is promoted to initial_data', $failures, $passes );
datamachine_bundle_runner_assert( ! isset( $runtime_initial_data['concept_packet'] ), 'runtime workflow artifact alias is not promoted to initial_data', $failures, $passes );
datamachine_bundle_runner_assert( 'Kiln Shelf Supply' === ( $runtime_initial_data['outputs']['typed_artifacts']['concept_packet']['payload']['title'] ?? null ), 'runtime workflow typed artifact envelope is promoted to initial_data', $failures, $passes );
datamachine_bundle_runner_assert( ! isset( $runtime_initial_data['wait_for_completion'] ), 'runtime workflow control field is not promoted to initial_data', $failures, $passes );

$output_projection = $runner_reflection->getMethod( 'output_projection' );
$projected_outputs = $output_projection->invoke(
	$runner_instance,
	array(
		'engine_data' => array(
			'completion_assertions_required' => array(
				'engine_data_keys' => array( 'issue_number', 'issue_url', 'missing_result_url' ),
				'artifact_outputs' => array(
					array(
						'output_key' => 'concept_packet',
						'schema'     => 'example-agent/ConceptPacket/v1',
						'artifact'   => 'ConceptPacket',
					),
				),
			),
			'issue_number'                   => 123,
			'issue_url'                      => 'https://github.com/Extra-Chill/data-machine/issues/2519',
			'result_path'                    => 'artifacts/result.json',
			'agent_id'                       => 7,
			'store_idea_agent'              => array(
				'issue_number' => 456,
				'issue_url'    => 'https://github.com/Extra-Chill/example-agent/issues/456',
			),
			'outputs'                        => array(
				'summary_title'    => 'semantic output projection',
				'typed_artifacts'  => array(
					'concept_packet' => array(
						'schema'   => 'example-agent/ConceptPacket/v1',
						'artifact' => 'ConceptPacket',
						'payload'  => array( 'title' => 'Projected typed artifact' ),
					),
				),
			),
		),
	),
	array(
		'required_outputs'    => array( 'issue_number', 'issue_url' ),
		'required_artifacts'   => array(),
		'engine_data_outputs' => array(
			'store_issue_number' => 'metadata.engine_data.store_idea_agent.issue_number',
			'store_issue_url'    => 'metadata.engine_data.store_idea_agent.issue_url',
			'missing_store_url'  => 'metadata.engine_data.store_idea_agent.missing_url',
		),
	)
);
datamachine_bundle_runner_assert( 123 === ( $projected_outputs['outputs']['issue_number'] ?? null ), 'declared issue_number output is projected', $failures, $passes );
datamachine_bundle_runner_assert( 'https://github.com/Extra-Chill/data-machine/issues/2519' === ( $projected_outputs['outputs']['issue_url'] ?? null ), 'declared issue_url output is projected', $failures, $passes );
datamachine_bundle_runner_assert( 'artifacts/result.json' === ( $projected_outputs['outputs']['result_path'] ?? null ), 'common scalar task output is projected', $failures, $passes );
datamachine_bundle_runner_assert( 'semantic output projection' === ( $projected_outputs['outputs']['summary_title'] ?? null ), 'explicit outputs map is projected', $failures, $passes );
datamachine_bundle_runner_assert( 456 === ( $projected_outputs['outputs']['store_issue_number'] ?? null ), 'declared nested engine_data output number is projected', $failures, $passes );
datamachine_bundle_runner_assert( 'https://github.com/Extra-Chill/example-agent/issues/456' === ( $projected_outputs['outputs']['store_issue_url'] ?? null ), 'declared nested engine_data output URL is projected', $failures, $passes );
datamachine_bundle_runner_assert( array( 'title' => 'Projected typed artifact' ) === ( $projected_outputs['outputs']['typed_artifacts']['concept_packet']['payload'] ?? null ), 'declared typed artifact envelope is projected', $failures, $passes );
datamachine_bundle_runner_assert( ! isset( $projected_outputs['outputs']['concept_packet'] ), 'typed artifact payload is not projected through legacy output alias', $failures, $passes );
datamachine_bundle_runner_assert( ! isset( $projected_outputs['outputs']['agent_id'] ), 'runtime identity fields are not projected as outputs', $failures, $passes );
datamachine_bundle_runner_assert( array( 'issue_number', 'issue_url', 'missing_result_url' ) === ( $projected_outputs['diagnostics']['required_outputs'] ?? null ), 'required semantic outputs are diagnosed', $failures, $passes );
datamachine_bundle_runner_assert( array( 'concept_packet' ) === ( $projected_outputs['diagnostics']['required_artifacts'] ?? null ), 'required typed artifacts are diagnosed', $failures, $passes );
datamachine_bundle_runner_assert( array( 'missing_result_url', 'missing_store_url' ) === ( $projected_outputs['diagnostics']['missing_outputs'] ?? null ), 'missing declared outputs are diagnosed semantically', $failures, $passes );

echo "\n[3a] Failed terminal status families are not successful\n";
$success_status = $runner_reflection->getMethod( 'is_success_status' );
datamachine_bundle_runner_assert( false === $success_status->invoke( null, 'failed - ai_response_without_tool_result' ), 'failed-prefixed status is terminal failure', $failures, $passes );
datamachine_bundle_runner_assert( false === $success_status->invoke( null, 'cancelled - operator aborted' ), 'cancelled-prefixed status is terminal failure', $failures, $passes );
datamachine_bundle_runner_assert( true === $success_status->invoke( null, 'completed' ), 'completed status remains successful', $failures, $passes );
datamachine_bundle_runner_assert( true === $success_status->invoke( null, 'completed_no_items' ), 'completed_no_items follows JobStatus success semantics', $failures, $passes );
datamachine_bundle_runner_assert( true === $success_status->invoke( null, 'agent_skipped - no matching source items' ), 'agent_skipped-prefixed status follows JobStatus success semantics', $failures, $passes );

echo "\n[3b] Runtime ability tools consume generic metadata only\n";
$apply_runtime_ability_tools = $runner_reflection->getMethod( 'apply_runtime_ability_tools' );
$initial_data                = array();
$apply_runtime_ability_tools->invokeArgs(
	$runner_instance,
	array(
		&$initial_data,
		array(),
		array(
			'metadata' => array(
				'agent_runtime' => array(
					'ability_tools' => array( array( 'name' => 'datamachine/generic-tool' ) ),
				),
			),
		)
	)
);
datamachine_bundle_runner_assert( 'datamachine/generic-tool' === ( $initial_data['job']['ability_tools'][0]['name'] ?? null ), 'generic agent_runtime ability tools are consumed from bundle metadata', $failures, $passes );

$initial_data = array();
$apply_runtime_ability_tools->invokeArgs(
	$runner_instance,
	array(
		&$initial_data,
		array(),
		array(
			'metadata' => array(
				'runtime' => array(
					'agent_runtime' => array(
						'ability_tools' => array( array( 'name' => 'datamachine/runtime-specific-tool' ) ),
					),
				),
			),
		)
	)
);
datamachine_bundle_runner_assert( empty( $initial_data['job']['ability_tools'] ?? array() ), 'runtime-specific metadata namespaces are ignored by the generic runner', $failures, $passes );

echo "\n[3c] Host tool policy is captured into durable job snapshots\n";
$apply_runtime_host_tool_policy = $runner_reflection->getMethod( 'apply_runtime_host_tool_policy' );
$initial_data                   = array();
$apply_runtime_host_tool_policy->invokeArgs(
	$runner_instance,
	array(
		&$initial_data,
		array(
			'host_tool_policy' => array(
				'schema'           => 'datamachine/host-tool-policy/v1',
				'default_location' => 'runner',
				'tools'            => array(
					'workspace_read' => array( 'execution_location' => 'control_plane' ),
				),
			),
		),
	)
);
datamachine_bundle_runner_assert( 'control_plane' === ( $initial_data['job']['host_tool_policy']['tools']['workspace_read']['execution_location'] ?? null ), 'explicit host tool policy is projected into job snapshot', $failures, $passes );

$previous_host_policy = getenv( 'DATAMACHINE_HOST_TOOL_POLICY_JSON' );
putenv(
	'DATAMACHINE_HOST_TOOL_POLICY_JSON=' . json_encode(
		array(
			'schema'           => 'generic/host-tool-policy/v1',
			'default_location' => 'runner',
			'tools'            => array(
				'workspace_grep' => array( 'execution_location' => 'control_plane' ),
			),
		)
	)
);
$initial_data = array();
$apply_runtime_host_tool_policy->invokeArgs( $runner_instance, array( &$initial_data, array() ) );
if ( false === $previous_host_policy ) {
	putenv( 'DATAMACHINE_HOST_TOOL_POLICY_JSON' );
} else {
	putenv( 'DATAMACHINE_HOST_TOOL_POLICY_JSON=' . $previous_host_policy );
}
datamachine_bundle_runner_assert( 'control_plane' === ( $initial_data['job']['host_tool_policy']['tools']['workspace_grep']['execution_location'] ?? null ), 'environment host tool policy is snapshotted for queued bundle jobs', $failures, $passes );

echo "\n[3d] Successful tool results can be recorded into engine data\n";
require_once $root . '/inc/Engine/AI/conversation-loop.php';
$GLOBALS['datamachine_bundle_runner_engine_data_merges'] = array();
\DataMachine\Engine\AI\datamachine_record_tool_results_to_engine_data(
	array(
		'job_id'         => 77,
		'tool_recorders' => array(
			array(
				'tool'   => 'github_pull_request_publish',
				'record' => array(
					'engine_key' => 'static_site_agent',
					'fields'     => array(
						'branch' => 'data.head',
						'pr_url' => 'data.html_url',
						'slug'   => array(
							'paths'        => array( 'data.head' ),
							'strip_prefix' => 'static/',
						),
					),
				),
			),
		),
	),
	array(
		array(
			'tool_name' => 'github_pull_request_publish',
			'result'    => array(
				'success' => true,
				'data'    => array(
					'head'     => 'static/issue-460-design-direction',
					'html_url' => 'https://github.com/Extra-Chill/example-agent/pull/461',
				),
			),
		),
	)
);
$recorded_merge = $GLOBALS['datamachine_bundle_runner_engine_data_merges'][0] ?? array();
datamachine_bundle_runner_assert( 77 === ( $recorded_merge['job_id'] ?? null ), 'tool recorder writes to the owning job', $failures, $passes );
datamachine_bundle_runner_assert( 'tool_result_recorded' === ( $recorded_merge['type'] ?? null ), 'tool recorder uses versioned append path when available', $failures, $passes );
datamachine_bundle_runner_assert( 'static/issue-460-design-direction' === ( $recorded_merge['data']['static_site_agent']['branch'] ?? null ), 'tool recorder maps branch from result data', $failures, $passes );
datamachine_bundle_runner_assert( 'https://github.com/Extra-Chill/example-agent/pull/461' === ( $recorded_merge['data']['static_site_agent']['pr_url'] ?? null ), 'tool recorder maps PR URL from result data', $failures, $passes );
datamachine_bundle_runner_assert( 'issue-460-design-direction' === ( $recorded_merge['data']['static_site_agent']['slug'] ?? null ), 'tool recorder applies strip_prefix transforms', $failures, $passes );

$GLOBALS['datamachine_bundle_runner_engine_data_merges'] = array();
\DataMachine\Engine\AI\datamachine_record_tool_results_to_engine_data(
	array(
		'job_id'         => 78,
		'tool_recorders' => array(
			array(
				'tool'   => 'github_pull_request_publish',
				'record' => array(
					'engine_key' => 'static_site_agent',
					'fields'     => array(
						'branch' => 'data.head',
						'pr_url' => 'data.html_url',
					),
				),
			),
		),
	),
	array(
		array(
			'tool_name'        => 'github_pull_request_publish',
			'result'           => array( 'success' => true ),
			'tool_result_data' => array(
				'data' => array(
					'head'     => 'static/issue-468-design-direction',
					'html_url' => 'https://github.com/Extra-Chill/example-agent/pull/470',
				),
			),
		),
	)
);
$recorded_envelope_merge = $GLOBALS['datamachine_bundle_runner_engine_data_merges'][0] ?? array();
datamachine_bundle_runner_assert( 'static/issue-468-design-direction' === ( $recorded_envelope_merge['data']['static_site_agent']['branch'] ?? null ), 'tool recorder maps branch from wrapped tool_result_data', $failures, $passes );
datamachine_bundle_runner_assert( 'https://github.com/Extra-Chill/example-agent/pull/470' === ( $recorded_envelope_merge['data']['static_site_agent']['pr_url'] ?? null ), 'tool recorder maps PR URL from wrapped tool_result_data', $failures, $passes );

$GLOBALS['datamachine_bundle_runner_engine_data_merges'] = array();
\DataMachine\Engine\AI\datamachine_record_tool_results_to_engine_data(
	array(
		'job_id'         => 79,
		'tool_recorders' => array(
			array(
				'tool'   => 'create_github_issue',
				'record' => array(
					'engine_key' => 'design_agent',
					'fields'     => array(
						'issue_number' => 'tool_result_data.issue_number',
						'issue_url'    => 'tool_result_data.issue_url',
					),
				),
			),
		),
	),
	array(
		array(
			'tool_name' => 'create_github_issue',
			'result'    => array(
				'success'  => true,
				'metadata' => array(
					'tool_result_data' => array(
						'issue_number' => 516,
						'issue_url'    => 'https://github.com/Extra-Chill/example-agent/issues/516',
					),
				),
			),
		),
	)
);
$recorded_direct_tool_merge = $GLOBALS['datamachine_bundle_runner_engine_data_merges'][0] ?? array();
datamachine_bundle_runner_assert( 516 === ( $recorded_direct_tool_merge['data']['design_agent']['issue_number'] ?? null ), 'tool recorder maps issue number from direct tool metadata payload', $failures, $passes );
datamachine_bundle_runner_assert( 'https://github.com/Extra-Chill/example-agent/issues/516' === ( $recorded_direct_tool_merge['data']['design_agent']['issue_url'] ?? null ), 'tool recorder maps issue URL from direct tool metadata payload', $failures, $passes );

$GLOBALS['datamachine_bundle_runner_engine_data_merges'] = array();
\DataMachine\Engine\AI\datamachine_record_tool_results_to_engine_data(
	array(
		'job_id'         => 80,
		'tool_recorders' => array(
			array(
				'tool'   => 'create_github_issue',
				'record' => array(
					'engine_key' => 'design_agent',
					'fields'     => array(
						'issue_number' => 'tool_result_data.issue_number',
						'issue_url'    => 'tool_result_data.issue_url',
					),
				),
			),
		),
	),
	array(
		array(
			'tool_name' => 'create_github_issue',
			'result'    => array(
				'success' => true,
				'result'  => array(
					'kind'         => 'issue',
					'issue_number' => 522,
					'issue_url'    => 'https://github.com/Extra-Chill/example-agent/issues/522',
				),
			),
		),
	)
);
$recorded_direct_envelope_merge = $GLOBALS['datamachine_bundle_runner_engine_data_merges'][0] ?? array();
datamachine_bundle_runner_assert( 522 === ( $recorded_direct_envelope_merge['data']['design_agent']['issue_number'] ?? null ), 'tool recorder maps issue number from direct result envelope payload', $failures, $passes );
datamachine_bundle_runner_assert( 'https://github.com/Extra-Chill/example-agent/issues/522' === ( $recorded_direct_envelope_merge['data']['design_agent']['issue_url'] ?? null ), 'tool recorder maps issue URL from direct result envelope payload', $failures, $passes );

echo "\n[3d] Runner applies run-scoped flow step patches\n";
$workflow_from_bundle_flow = $runner_reflection->getMethod( 'workflow_from_bundle_flow' );
$patched_workflow          = $workflow_from_bundle_flow->invoke(
	$runner_instance,
	array(
		'steps' => array(
			array(
				'flow_step_id'     => 'fetch-issue',
				'pipeline_step_id' => 'fetch-pipeline',
				'step_position'    => 0,
				'step_type'        => 'fetch',
				'handler_configs'  => array(
					'github' => array(
						'repo'   => 'Extra-Chill/example-agent',
						'labels' => 'status:idea-ready',
					),
				),
			),
			array(
				'flow_step_id'     => 'publish-static-site',
				'pipeline_step_id' => 'publish-pipeline',
				'step_position'    => 1,
				'step_type'        => 'ai',
			),
		),
	),
	array(
		'steps' => array(
			array(
				'step_position' => 0,
				'step_type'     => 'fetch',
				'step_config'   => array( 'queue_mode' => 'static' ),
			),
			array(
				'step_position' => 1,
				'step_type'     => 'ai',
				'step_config'   => array( 'queue_mode' => 'static' ),
			),
		),
	),
	array(
		'flow_step_patches' => array(
			array(
				'step_type' => 'fetch',
				'merge'     => array(
					'handler_configs' => array(
						'github' => array( 'issue_number' => 429 ),
					),
				),
			),
		),
		'tool_recorders'     => array(
			array(
				'tool'   => 'github_pull_request_publish',
				'record' => array(
					'engine_key' => 'static_site_agent',
					'fields'     => array( 'branch' => 'data.head' ),
				),
			),
		),
	)
);
datamachine_bundle_runner_assert( 429 === ( $patched_workflow['steps'][0]['handler_configs']['github']['issue_number'] ?? null ), 'flow step patch merges nested handler config', $failures, $passes );
datamachine_bundle_runner_assert( 'Extra-Chill/example-agent' === ( $patched_workflow['steps'][0]['handler_configs']['github']['repo'] ?? null ), 'flow step patch preserves existing handler config', $failures, $passes );
datamachine_bundle_runner_assert( 'github_pull_request_publish' === ( $patched_workflow['steps'][1]['tool_recorders'][0]['tool'] ?? null ), 'run-scoped tool recorders are projected onto AI workflow steps', $failures, $passes );

$ephemeral_configs = DataMachine\Core\Steps\WorkflowConfigFactory::buildEphemeralConfigs( $patched_workflow );
datamachine_bundle_runner_assert( 'github_pull_request_publish' === ( $ephemeral_configs['flow_config']['ephemeral_step_1']['tool_recorders'][0]['tool'] ?? null ), 'ephemeral flow config preserves AI tool recorders', $failures, $passes );
datamachine_bundle_runner_assert( 'github_pull_request_publish' === ( $ephemeral_configs['pipeline_config']['ephemeral_pipeline_1']['tool_recorders'][0]['tool'] ?? null ), 'ephemeral pipeline config preserves AI tool recorders', $failures, $passes );

echo "\n[3e] Runner treats no-item terminal states as JobStatus success\n";
$response_method = $runner_reflection->getMethod( 'response' );
$no_item_response = $response_method->invoke(
	$runner_instance,
	array(
		'success'    => true,
		'job_status' => 'completed_no_items',
	),
	array( 'wait_for_completion' => true )
);
datamachine_bundle_runner_assert( 'completed_no_items' === ( $no_item_response['status'] ?? null ), 'no-item terminal status is preserved', $failures, $passes );
datamachine_bundle_runner_assert( true === ( $no_item_response['success'] ?? null ), 'no-item terminal status is a successful bundle run', $failures, $passes );
datamachine_bundle_runner_assert( true === ( $no_item_response['completion_outcome']['success'] ?? null ), 'no-item completion outcome is successful', $failures, $passes );

$incomplete_wait_response = $response_method->invoke(
	$runner_instance,
	array(
		'success'             => true,
		'wait_for_completion' => true,
		'wait_result'         => array(
			'success'           => false,
			'terminal_state'    => null,
			'remaining_actions' => 1,
		),
		'job_status'          => 'processing',
	),
	array( 'wait_for_completion' => true )
);
datamachine_bundle_runner_assert( false === ( $incomplete_wait_response['success'] ?? null ), 'non-terminal wait result fails the bundle run', $failures, $passes );
datamachine_bundle_runner_assert( 'failed' === ( $incomplete_wait_response['status'] ?? null ), 'non-terminal wait result exposes failed status', $failures, $passes );
datamachine_bundle_runner_assert( 'wait_incomplete' === ( $incomplete_wait_response['error_type'] ?? null ), 'non-terminal wait result exposes typed error', $failures, $passes );

echo "\n[3f] Completed bundle runs enforce required semantic outputs\n";
$missing_artifact_response = $response_method->invoke(
	$runner_instance,
	array(
		'success'     => true,
		'job_status'  => 'completed',
		'engine_data' => array(
			'outputs' => array(
				'typed_artifacts' => array(
					'concept_packet' => array(
						'schema'   => 'example-agent/ConceptPacket/v1',
						'artifact' => 'ConceptPacket',
						'payload'  => array(),
					),
				),
			),
		),
	),
	array(
		'wait_for_completion' => true,
		'required_artifacts'   => array( 'concept_packet' ),
	)
);
datamachine_bundle_runner_assert( false === ( $missing_artifact_response['success'] ?? null ), 'empty required artifact output fails a completed run', $failures, $passes );
datamachine_bundle_runner_assert( array( 'concept_packet' ) === ( $missing_artifact_response['output_diagnostics']['missing_required'] ?? null ), 'missing required artifact is identified', $failures, $passes );
datamachine_bundle_runner_assert( false !== strpos( (string) ( $missing_artifact_response['error'] ?? '' ), 'concept_packet' ), 'failure message names missing artifact output', $failures, $passes );

$present_artifact_response = $response_method->invoke(
	$runner_instance,
	array(
		'success'     => true,
		'job_status'  => 'completed',
		'engine_data' => array(
			'outputs' => array(
				'typed_artifacts' => array(
					'concept_packet' => array(
						'schema'   => 'example-agent/ConceptPacket/v1',
						'artifact' => 'ConceptPacket',
						'payload'  => array( 'title' => 'Concept Packet' ),
					),
				),
			),
		),
	),
	array(
		'wait_for_completion' => true,
		'required_artifacts'   => array( 'concept_packet' ),
	)
);
datamachine_bundle_runner_assert( true === ( $present_artifact_response['success'] ?? null ), 'non-empty required artifact output keeps completed run successful', $failures, $passes );

$scheduled_required_response = $response_method->invoke(
	$runner_instance,
	array(
		'success' => true,
	),
	array(
		'required_outputs' => array( 'future_result_url' ),
	)
);
datamachine_bundle_runner_assert( true === ( $scheduled_required_response['success'] ?? null ), 'required outputs do not fail an async scheduled run before completion', $failures, $passes );
datamachine_bundle_runner_assert( array( 'future_result_url' ) === ( $scheduled_required_response['output_diagnostics']['missing_outputs'] ?? null ), 'async scheduled run still exposes missing output diagnostics', $failures, $passes );

if ( $failures ) {
	echo "\nFAILED: " . count( $failures ) . " bundle runner assertion(s) failed.\n";
	exit( 1 );
}

echo "\nAgent bundle runner contract smoke passed ({$passes} assertions).\n";
