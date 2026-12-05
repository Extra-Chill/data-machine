<?php
/**
 * Universal AI conversation message building utilities.
 *
 * Provides standardized message formatting for all AI agents (pipeline and system).
 * All methods are static with no state management.
 *
 * @package DataMachine\Engine\AI
 * @since 0.2.1
 */

namespace DataMachine\Engine\AI;

use AgentsAPI\AI\WP_Agent_Message;

defined( 'ABSPATH' ) || exit;

class ConversationManager {

	/** Maximum JSON bytes to expose in a model-facing tool result payload. */
	private const MODEL_FACING_TOOL_DATA_MAX_BYTES = 12000;

	/** Maximum string bytes to expose inside a model-facing tool result payload. */
	private const MODEL_FACING_TOOL_DATA_STRING_MAX_BYTES = 1000;

	/** Maximum nested depth to expose inside a model-facing tool result payload. */
	private const MODEL_FACING_TOOL_DATA_MAX_DEPTH = 6;

	/**
	 * Build standardized conversation message envelope.
	 *
	 * Content can be a plain string (text-only messages) or an array of content
	 * blocks for multi-modal messages (text + images). When an array is provided,
	 * each element should follow the content block format expected by AI providers:
	 *
	 *     [
	 *         ['type' => 'text', 'text' => 'Describe this image'],
	 *         ['type' => 'file', 'file_path' => '/path/to/image.jpg', 'mime_type' => 'image/jpeg'],
	 *     ]
	 *
	 * RequestBuilder currently supports string content for provider dispatch; callers
	 * should pass array content only when the active runtime can translate it.
	 *
	 * @since 0.2.1
	 * @since 0.53.0 Accepts array content for multi-modal messages.
	 *
	 * @param string       $role     Role identifier (user, assistant, system).
	 * @param string|array $content  Message content — string for text, array for multi-modal content blocks.
	 * @param array        $metadata Optional metadata for the message (e.g., type, tool_result, attachments).
	 * @return array Message envelope.
	 */
	public static function buildConversationMessage( string $role, $content, array $metadata = array() ): array {
		return WP_Agent_Message::text( $role, $content, array_merge( array( 'timestamp' => gmdate( 'c' ) ), $metadata ) );
	}

	/**
	 * Format tool execution result as conversation message.
	 *
	 * @param string $tool_name Tool identifier
	 * @param array  $tool_result Tool execution result
	 * @param array  $tool_parameters Original tool parameters
	 * @param bool   $is_handler_tool Whether tool is handler-specific (affects data inclusion)
	 * @param int    $turn_count Current conversation turn (0 = no turn display)
	 * @return array Formatted user message
	 */
	public static function formatToolResultMessage( string $tool_name, array $tool_result, array $tool_parameters, bool $is_handler_tool = false, int $turn_count = 0 ): array {
		$human_message = self::generateSuccessMessage( $tool_name, $tool_result, $tool_parameters );

		if ( $turn_count > 0 ) {
			$content = "TOOL RESPONSE (Turn {$turn_count}): " . $human_message;
		} else {
			$content = $human_message;
		}

		$payload = array(
			'success' => $tool_result['success'] ?? false,
			'turn'    => $turn_count,
		);

		$tool_data = self::modelFacingToolData( $tool_result );
		if ( ! empty( $tool_data ) ) {
			$payload['tool_data'] = $tool_data;

			// Still append to content for AI context, but frontend can use metadata to hide it
			if ( ! $is_handler_tool ) {
				$content .= "\n\n" . self::modelFacingToolDataJson( $tool_data );
			}
		}

		// Propagate media attachments from tool results to message metadata.
		// Tools can include a 'media' array in their result to signal renderable
		// media (images, videos) that the frontend should display inline.
		if ( ! empty( $tool_result['media'] ) ) {
			$payload['media'] = $tool_result['media'];
		}

		if ( isset( $tool_result['error'] ) ) {
			$payload['error'] = $tool_result['error'];
		}

		return WP_Agent_Message::toolResult( $content, $tool_name, $payload, array( 'timestamp' => gmdate( 'c' ) ) );
	}

	/**
	 * Generate success or failure message from tool result.
	 *
	 * @param string $tool_name Tool identifier
	 * @param array  $tool_result Tool execution result
	 * @param array  $tool_parameters Original tool parameters
	 * @return string Human-readable success/failure message
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Kept for callers that pass original tool params alongside result data.
	public static function generateSuccessMessage( string $tool_name, array $tool_result, array $tool_parameters ): string {
		$success = $tool_result['success'] ?? false;
		$data    = self::modelFacingToolData( $tool_result );

		if ( ! $success ) {
			$error = $tool_result['error'] ?? 'Unknown error occurred';
			return "TOOL FAILED: {$tool_name} execution failed - {$error}";
		}

		// Use tool-provided message if available
		if ( ! empty( $data['message'] ) ) {
			$identifiers = self::extractKeyIdentifiers( $data );
			$prefix      = ! empty( $data['already_exists'] ) ? 'EXISTING' : 'SUCCESS';

			if ( ! empty( $identifiers ) ) {
				return "{$prefix}: {$identifiers}\n{$data['message']}";
			}

			return "{$prefix}: {$data['message']}";
		}

		// Default fallback for tools without custom message
		return 'SUCCESS: ' . ucwords( str_replace( '_', ' ', $tool_name ) ) . ' completed successfully.';
	}

	/**
	 * Return bounded, model-facing tool data from common result shapes.
	 *
	 * Some extension tools return canonical outputs (for example `url`) at the
	 * top level instead of inside `data`; expose safe scalars so follow-up tools
	 * can reference exact created resources without re-querying.
	 *
	 * @param array $tool_result Tool result envelope.
	 * @return array<string,mixed>
	 */
	private static function modelFacingToolData( array $tool_result ): array {
		$data = array();
		if ( is_array( $tool_result['data'] ?? null ) ) {
			$data = $tool_result['data'];
		} elseif ( is_array( $tool_result['result'] ?? null ) ) {
			$data = $tool_result['result'];
		} elseif ( array_key_exists( 'result', $tool_result ) && ( is_scalar( $tool_result['result'] ) || null === $tool_result['result'] ) ) {
			$data = array( 'result' => $tool_result['result'] );
		}

		$public_keys = array(
			'kind',
			'repo',
			'number',
			'issue_number',
			'pull_number',
			'url',
			'html_url',
			'issue_url',
			'pull_request_url',
			'message',
		);
		foreach ( $public_keys as $key ) {
			if ( ! array_key_exists( $key, $data ) && array_key_exists( $key, $tool_result ) && ( is_scalar( $tool_result[ $key ] ) || null === $tool_result[ $key ] ) ) {
				$data[ $key ] = $tool_result[ $key ];
			}
		}

		return self::boundModelFacingToolData( $data );
	}

	/**
	 * Encode bounded model-facing tool data.
	 *
	 * @param array<string,mixed> $tool_data Bounded tool data.
	 * @return string JSON string.
	 */
	private static function modelFacingToolDataJson( array $tool_data ): string {
		$json = wp_json_encode( $tool_data );

		return is_string( $json ) ? $json : '{}';
	}

	/**
	 * Bound model-facing tool data while preserving useful payload shape.
	 *
	 * @param array<string,mixed> $data Tool data payload.
	 * @return array<string,mixed>
	 */
	private static function boundModelFacingToolData( array $data ): array {
		foreach ( array( 50, 20, 10 ) as $max_items ) {
			$bounded = self::boundModelFacingToolValue( $data, 0, $max_items );
			$json    = self::modelFacingToolDataJson( $bounded );

			if ( strlen( $json ) <= self::MODEL_FACING_TOOL_DATA_MAX_BYTES ) {
				return $bounded;
			}
		}

		$keys = array_slice( array_keys( $data ), 0, 50 );

		return array(
			'__truncated__' => true,
			'keys'          => $keys,
			'preview'       => substr( self::modelFacingToolDataJson( self::boundModelFacingToolValue( $data, 0, 3 ) ), 0, self::MODEL_FACING_TOOL_DATA_MAX_BYTES ),
		);
	}

	/**
	 * Bound a model-facing tool result value recursively.
	 *
	 * @param mixed $value     Value to bound.
	 * @param int   $depth     Current depth.
	 * @param int   $max_items Maximum array entries to preserve at each level.
	 * @return mixed
	 */
	private static function boundModelFacingToolValue( $value, int $depth, int $max_items ) {
		if ( is_string( $value ) ) {
			if ( strlen( $value ) <= self::MODEL_FACING_TOOL_DATA_STRING_MAX_BYTES ) {
				return $value;
			}

			return substr( $value, 0, self::MODEL_FACING_TOOL_DATA_STRING_MAX_BYTES ) . '... [truncated]';
		}

		if ( is_scalar( $value ) || null === $value ) {
			return $value;
		}

		if ( ! is_array( $value ) ) {
			return '[unserializable]';
		}

		if ( $depth >= self::MODEL_FACING_TOOL_DATA_MAX_DEPTH ) {
			return array(
				'__truncated__' => true,
				'reason'        => 'max_depth',
			);
		}

		$bounded = array();
		$count   = 0;
		foreach ( $value as $key => $child ) {
			if ( $count >= $max_items ) {
				$bounded['__truncated__'] = true;
				$bounded['__omitted__']   = max( 0, count( $value ) - $count );
				break;
			}

			$bounded[ $key ] = self::boundModelFacingToolValue( $child, $depth + 1, $max_items );
			++$count;
		}

		return $bounded;
	}

	/**
	 * Extract key identifiers from tool result data for structured responses.
	 *
	 * @param array $data Tool result data
	 * @return string Formatted identifier string
	 */
	private static function extractKeyIdentifiers( array $data ): string {
		$parts = array();

		// Flow identifiers
		if ( isset( $data['flow_id'] ) ) {
			$name    = $data['flow_name'] ?? null;
			$parts[] = $name
				? "Flow \"{$name}\" (ID: {$data['flow_id']})"
				: "Flow ID: {$data['flow_id']}";
		}

		// Pipeline identifiers (only if no flow_id to avoid redundancy)
		if ( isset( $data['pipeline_id'] ) && ! isset( $data['flow_id'] ) ) {
			$name    = $data['pipeline_name'] ?? null;
			$parts[] = $name
				? "Pipeline \"{$name}\" (ID: {$data['pipeline_id']})"
				: "Pipeline ID: {$data['pipeline_id']}";
		}

		// Post identifiers
		if ( isset( $data['post_id'] ) ) {
			$parts[] = "Post ID: {$data['post_id']}";
		}

		// Job identifiers
		if ( isset( $data['job_id'] ) ) {
			$parts[] = "Job ID: {$data['job_id']}";
		}

		// Step counts
		if ( isset( $data['synced_steps'] ) ) {
			$parts[] = "{$data['synced_steps']} steps synced";
		}

		if ( isset( $data['steps_modified'] ) ) {
			$parts[] = "{$data['steps_modified']} steps modified";
		}

		return implode( ' | ', $parts );
	}

	/**
	 * Validate if a tool call is a duplicate of any previous tool call in the conversation.
	 *
	 * Scans the ENTIRE conversation history (not just the most recent tool call)
	 * to catch non-consecutive duplicates. For example: AI calls upsert_event(A),
	 * then some other tool, then upsert_event(A) again — the old logic only checked
	 * the immediately previous call and would miss this. This broader check prevents
	 * wasted AI credits on duplicate tool executions.
	 *
	 * @param string     $tool_name Tool name to validate
	 * @param array      $tool_parameters Tool parameters to validate
	 * @param array      $conversation_messages Conversation history
	 * @param array|null $tool_definition Tool definition, when available.
	 * @return array Validation result with is_duplicate and message
	 */
	public static function validateToolCall( string $tool_name, array $tool_parameters, array $conversation_messages, ?array $tool_definition = null ): array {
		if ( empty( $conversation_messages ) ) {
			return array(
				'is_duplicate' => false,
				'message'      => '',
			);
		}

		if ( self::toolAllowsRepeatCalls( $tool_definition ) ) {
			return array(
				'is_duplicate' => false,
				'message'      => '',
			);
		}

		// Scan ALL previous tool_call messages, not just the most recent one.
		for ( $i = count( $conversation_messages ) - 1; $i >= 0; $i-- ) {
			$message = WP_Agent_Message::normalize( $conversation_messages[ $i ] );

			if ( 'assistant' !== $message['role'] ) {
				continue;
			}

			if ( WP_Agent_Message::TYPE_TOOL_CALL !== $message['type'] ) {
				continue;
			}

			$prev_tool_name  = $message['payload']['tool_name'] ?? null;
			$prev_parameters = $message['payload']['parameters'] ?? null;

			if ( ! is_string( $prev_tool_name ) || ! is_array( $prev_parameters ) ) {
				continue;
			}

			if ( $prev_tool_name === $tool_name && $prev_parameters === $tool_parameters && self::hasSuccessfulToolResultAfter( $conversation_messages, $i, $tool_name ) ) {
				$correction_message = "You already called the {$tool_name} tool with these exact parameters earlier in this conversation. That call already executed successfully. Do not retry — move on to the next step or end the conversation.";
				return array(
					'is_duplicate' => true,
					'message'      => $correction_message,
				);
			}
		}

		return array(
			'is_duplicate' => false,
			'message'      => '',
		);
	}

	/**
	 * Determine whether a previous tool call already completed successfully.
	 *
	 * Tool-call echoes can appear in restored conversation history before their
	 * corresponding result exists. Those are not safe duplicates: blocking the
	 * retry prevents completion tools such as reject_source/defer_item from ever
	 * satisfying runtime assertions.
	 *
	 * @param array<int,array<string,mixed>> $conversation_messages Conversation history.
	 * @param int                           $call_index Index of the previous tool call.
	 * @param string                        $tool_name Tool name to match.
	 * @return bool Whether a later successful result exists for the call.
	 */
	private static function hasSuccessfulToolResultAfter( array $conversation_messages, int $call_index, string $tool_name ): bool {
		$count = count( $conversation_messages );
		for ( $i = $call_index + 1; $i < $count; $i++ ) {
			$message = WP_Agent_Message::normalize( $conversation_messages[ $i ] );

			if ( WP_Agent_Message::TYPE_TOOL_RESULT !== $message['type'] ) {
				continue;
			}

			if ( ( $message['payload']['tool_name'] ?? null ) !== $tool_name ) {
				continue;
			}

			return true === ( $message['payload']['success'] ?? null );
		}

		return false;
	}

	private static function toolAllowsRepeatCalls( ?array $tool_definition ): bool {
		$runtime = is_array( $tool_definition['runtime'] ?? null ) ? $tool_definition['runtime'] : array();

		return 'repeatable' === ( $runtime['duplicate_policy'] ?? '' );
	}

	/**
	 * Return the mode-appropriate duplicate tool-call correction text.
	 *
	 * @param string $tool_name Tool name that was duplicated.
	 * @param string $mode      Execution mode slug.
	 * @return string Correction message routed to the AI.
	 */
	public static function duplicateToolCallError( string $tool_name, string $mode = 'system' ): string {
		return self::buildDuplicateToolCallError( $tool_name, $mode );
	}

	/**
	 * Build the mode-appropriate correction text for a duplicate tool call.
	 *
	 * @param string $tool_name Tool name that was duplicated.
	 * @param string $mode      Execution mode slug.
	 * @return string Correction message routed to the AI.
	 */
	private static function buildDuplicateToolCallError( string $tool_name, string $mode ): string {
		switch ( $mode ) {
			case 'pipeline':
				return "DUPLICATE REJECTED: You already called {$tool_name} with these exact parameters earlier in this conversation. Do NOT call it again. Move on to the next required pipeline action using the result you already have.";
			case 'bridge':
				return "DUPLICATE REJECTED: You already called {$tool_name} with these exact parameters. Do NOT call it again. Continue your response to the user using the result you already have.";
			case 'system':
			default:
				return "DUPLICATE REJECTED: You already called {$tool_name} with these exact parameters earlier in this conversation and it succeeded. Do NOT call it again. Do NOT call skip_item about this. The task is done — end the conversation.";
		}
	}
}
