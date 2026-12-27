<?php
/**
 * Smoke tests for the mode-aware duplicate-tool-call correction message.
 *
 * Regression coverage for #1441: when a pipeline AI step double-calls a tool,
 * the correction message must instruct the model to keep going to the next
 * pipeline action rather than the system-mode "task is done — end the
 * conversation". System mode (the default) keeps the pre-fix-1441 message.
 *
 * Run with: php tests/duplicate-tool-call-mode-aware-smoke.php
 *
 * @package DataMachine\Tests
 */

require_once __DIR__ . '/fixtures/namespaced-wp-fn-stubs.php';
require_once __DIR__ . '/bootstrap-unit.php';

use DataMachine\Engine\AI\ConversationManager;

function datamachine_dup_msg_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	$GLOBALS['datamachine_dup_msg_assertions'] = ( $GLOBALS['datamachine_dup_msg_assertions'] ?? 0 ) + 1;
}

$GLOBALS['datamachine_dup_msg_assertions'] = 0;

// --- Tool name is rendered into the error. ----------------------------------

$default_error = ConversationManager::duplicateToolCallError( 'local_search', 'system' );

datamachine_dup_msg_assert(
	str_contains( $default_error, 'local_search' ),
	'Duplicate-correction error renders the duplicated tool name.'
);

// --- Explicit system mode matches default. -----------------------------------

$system_error = ConversationManager::duplicateToolCallError( 'foo', 'system' );

datamachine_dup_msg_assert(
	str_contains( $system_error, 'Use the result you already have. The task is done — end the conversation now.' ),
	'Explicit system mode directs the AI to use the earlier result and end the conversation immediately.'
);
datamachine_dup_msg_assert(
	! str_contains( $system_error, 'publish handler' ),
	'Explicit system mode does NOT mention the publish handler.'
);

// --- Pipeline mode tells the AI to continue the pipeline. --------------------

$pipeline_error = ConversationManager::duplicateToolCallError( 'foo', 'pipeline' );

datamachine_dup_msg_assert(
	str_contains( $pipeline_error, 'Move on to the next required pipeline action using the result you already have.' ),
	'Pipeline mode directs the AI to use the earlier result for the next required pipeline action.'
);
datamachine_dup_msg_assert(
	! str_contains( $pipeline_error, 'end the conversation' ),
	'Pipeline mode does NOT tell the AI to end the conversation.'
);
datamachine_dup_msg_assert(
	! str_contains( $pipeline_error, 'publish handler' ),
	'Pipeline mode does NOT assume a publish handler is configured.'
);
datamachine_dup_msg_assert(
	str_contains( $pipeline_error, 'foo' ),
	'Pipeline mode renders the duplicated tool name into the error.'
);

// --- Bridge mode tells the AI to continue its response. ----------------------

$bridge_error = ConversationManager::duplicateToolCallError( 'foo', 'bridge' );

datamachine_dup_msg_assert(
	str_contains( $bridge_error, 'Continue your response to the user using the result you already have.' ),
	'Bridge mode directs the AI to use the earlier result to continue its response.'
);
datamachine_dup_msg_assert(
	! str_contains( $bridge_error, 'end the conversation' ),
	'Bridge mode does NOT tell the AI to end the conversation.'
);

// --- Unknown modes fall through to system semantics. -------------------------

$unknown_error = ConversationManager::duplicateToolCallError( 'foo', 'totally-not-a-mode' );

datamachine_dup_msg_assert(
	str_contains( $unknown_error, 'end the conversation' ),
	'Unknown mode falls back to system-mode "end the conversation" wording.'
);

// --- Done. -------------------------------------------------------------------

printf(
	"OK  %d assertions passed (duplicate-tool-call mode-aware smoke).\n",
	(int) $GLOBALS['datamachine_dup_msg_assertions']
);
