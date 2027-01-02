<?php
/**
 * Function and hook registration for the selected Agents API copy.
 *
 * @package AgentsAPI
 */

defined( 'ABSPATH' ) || exit;

$agents_api_root = dirname( __DIR__ ) . '/';

/** @var array<string, string> $classmap */
$classmap = require __DIR__ . '/classmap.php';
spl_autoload_register(
	static function ( string $symbol ) use ( $classmap, $agents_api_root ): void {
		$file = $classmap[ strtolower( $symbol ) ] ?? null;
		if ( null !== $file ) {
			require_once $agents_api_root . $file;
		}
	},
	true,
	true
);

require_once $agents_api_root . 'src/Auth/register-agent-access-abilities.php';
require_once $agents_api_root . 'src/Auth/register-default-access-store.php';
require_once $agents_api_root . 'src/Auth/agent-application-passwords.php';
require_once $agents_api_root . 'src/Runtime/functions-input-normalization.php';
require_once $agents_api_root . 'src/Runtime/functions-sse-response.php';
require_once $agents_api_root . 'src/Registry/register-agents.php';
require_once $agents_api_root . 'src/Registry/register-agent-runtime-bundle-importer.php';
require_once $agents_api_root . 'src/Packages/register-agent-package-artifacts.php';
add_action( 'wp_agent_package_artifacts_init', array( 'WP_Agent_Workspace_Preload_Artifact', 'register' ) );
require_once $agents_api_root . 'src/Workspace/register-safe-execution-workspace.php';
require_once $agents_api_root . 'src/Transcripts/register-default-conversation-store.php';
require_once $agents_api_root . 'src/Approvals/register-default-pending-action-store.php';
require_once $agents_api_root . 'src/Approvals/register-pending-action-abilities.php';
require_once $agents_api_root . 'src/Approvals/register-approval-mode.php';
require_once $agents_api_root . 'src/Approvals/register-pending-action-conversation-record.php';
require_once $agents_api_root . 'src/Transcripts/register-agents-conversation-session-abilities.php';
require_once $agents_api_root . 'src/Transcripts/register-agents-channel-abilities.php';
require_once $agents_api_root . 'src/Transcripts/register-agents-member-abilities.php';
require_once $agents_api_root . 'src/Transcripts/register-agents-pause-abilities.php';
require_once $agents_api_root . 'src/Transcripts/register-agents-invite-abilities.php';
require_once $agents_api_root . 'src/Transcripts/register-agents-upload-file-ability.php';
require_once $agents_api_root . 'src/Transcripts/register-agents-invite-page.php';
require_once $agents_api_root . 'src/Abilities/functions-ability-dispatch.php';
require_once $agents_api_root . 'src/Tools/register-agent-ability-meta-abilities.php';
require_once $agents_api_root . 'src/Runtime/functions-agent-runtime-profile.php';
require_once $agents_api_root . 'src/Runtime/register-runtime-tool-lifecycle-abilities.php';
require_once $agents_api_root . 'src/Guidelines/guidelines.php';
require_once $agents_api_root . 'src/Connectors/register-agents-chat-ability.php';
require_once $agents_api_root . 'src/Connectors/functions-agents-chat-send.php';
require_once $agents_api_root . 'src/Connectors/register-agents-send-message-ability.php';
require_once $agents_api_root . 'src/Connectors/register-agents-list-send-targets-ability.php';
AgentsAPI\AI\Connectors\register_default_chat_handler();
require_once $agents_api_root . 'src/Connectors/register-agents-chat-run-control-abilities.php';
require_once $agents_api_root . 'src/Connectors/register-agents-chat-run-write-abilities.php';
require_once $agents_api_root . 'src/Runtime/register-runtime-package-run-ability.php';
require_once $agents_api_root . 'src/Tasks/register-agents-task-abilities.php';
require_once $agents_api_root . 'src/Connectors/register-frontend-chat-rest-route.php';
require_once $agents_api_root . 'src/Connectors/register-frontend-chat-session-list-rest-route.php';
require_once $agents_api_root . 'src/Connectors/register-agents-chat-jsonrpc-route.php';
require_once $agents_api_root . 'src/Connectors/register-agents-a2a-card.php';
require_once $agents_api_root . 'src/Connectors/register-agents-chat-context-ability.php';
require_once $agents_api_root . 'src/Connectors/functions-agents-a2a-tasks.php';
require_once $agents_api_root . 'src/Connectors/register-agents-dispatch-message-ability.php';
require_once $agents_api_root . 'src/Workflows/register-workflow-step-types.php';
require_once $agents_api_root . 'src/Workflows/register-workflows.php';
require_once $agents_api_root . 'src/Workflows/register-workflow-step-executor.php';
require_once $agents_api_root . 'src/Workflows/register-agents-workflow-abilities.php';
require_once $agents_api_root . 'src/Workflows/register-reconcile-workflow-branch.php';
require_once $agents_api_root . 'src/Workflows/register-action-scheduler-runner-policy.php';
require_once $agents_api_root . 'src/Workflows/register-workflow-branch-executor.php';
require_once $agents_api_root . 'src/Workflows/register-workflow-await.php';
require_once $agents_api_root . 'src/Workflows/register-workflow-bridge-sync.php';
require_once $agents_api_root . 'src/Workflows/register-action-scheduler-listener.php';
require_once $agents_api_root . 'src/Routines/register-routines.php';
require_once $agents_api_root . 'src/Routines/register-routine-abilities.php';
require_once $agents_api_root . 'src/Routines/register-routine-bridge-sync.php';
require_once $agents_api_root . 'src/Routines/register-action-scheduler-listener.php';
require_once $agents_api_root . 'src/Triggers/register-event-triggers.php';
require_once $agents_api_root . 'src/Triggers/register-event-trigger-handler.php';

add_action(
	'init',
	static function (): void {
		WP_Agents_Registry::init();
	},
	10
);
add_action( 'init', array( 'WP_Guidelines_Substrate', 'register' ), 9 );
add_action( 'init', array( 'AgentsAPI\\AI\\Abilities\\WP_Agent_Ability_Lifecycle_Bridge', 'register' ), 5 );
