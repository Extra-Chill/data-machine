<?php

namespace DataMachine\Engine\AI\Tools;

if ( ! defined('ABSPATH') ) {
	exit;
}

/**
 * Universal utility for finding AI tool execution results in data packets.
 *
 * Part of the engine infrastructure, providing reusable data packet interpretation
 * for all step types that participate in AI tool calling.
 *
 * @package DataMachine\Engine\AI\Tools
 * @since   0.2.1
 */
class ToolResultFinder {

	/**
	 * Project the stable tool-result data payload from a result packet.
	 *
	 * Packets carry both the full execution envelope and projected data.
	 *
	 * @param array $entry Tool result packet.
	 * @return array
	 */
	public static function projectResultData( array $entry ): array {
		$metadata = is_array( $entry['metadata'] ?? null ) ? $entry['metadata'] : array();
		$envelope = self::projectResultEnvelope( $entry );

		if ( ! empty( $metadata['tool_result_data'] ) && is_array( $metadata['tool_result_data'] ) ) {
			return $metadata['tool_result_data'];
		}

		if ( ! empty( $envelope ) ) {
			return self::projectEnvelopeData( $envelope );
		}

		if ( is_array( $metadata['tool_result_data'] ?? null ) ) {
			return $metadata['tool_result_data'];
		}

		return array();
	}

	/**
	 * Project payload data from a full tool-result envelope.
	 *
	 * @param array $envelope Full tool execution result envelope.
	 * @return array
	 */
	public static function projectEnvelopeData( array $envelope ): array {
		if ( is_array( $envelope['result'] ?? null ) ) {
			return $envelope['result'];
		}

		if ( is_array( $envelope['data'] ?? null ) ) {
			return $envelope['data'];
		}

		$payload = $envelope;
		foreach ( array( 'success', 'error', 'message', 'code', 'tool_name', 'ability', 'executor', 'wp_error_code', 'wp_error_data' ) as $semantic_key ) {
			unset( $payload[ $semantic_key ] );
		}

		return $payload;
	}

	/**
	 * Project the full tool-result envelope from a result packet.
	 *
	 * @param array $entry Tool result packet.
	 * @return array
	 */
	public static function projectResultEnvelope( array $entry ): array {
		$metadata = is_array( $entry['metadata'] ?? null ) ? $entry['metadata'] : array();

		if ( is_array( $metadata['tool_result_envelope'] ?? null ) ) {
			return $metadata['tool_result_envelope'];
		}

		if ( is_array( $metadata['tool_result_data'] ?? null ) ) {
			return array(
				'success' => (bool) ( $metadata['tool_success'] ?? false ),
				'result'  => $metadata['tool_result_data'],
			);
		}

		return array();
	}

	/**
	 * Return semantic success from a result packet.
	 *
	 * @param array $entry Tool result packet.
	 * @return bool
	 */
	public static function projectResultSuccess( array $entry ): bool {
		$metadata = is_array( $entry['metadata'] ?? null ) ? $entry['metadata'] : array();
		$envelope = self::projectResultEnvelope( $entry );

		if ( array_key_exists( 'success', $envelope ) ) {
			return (bool) $envelope['success'];
		}

		if ( array_key_exists( 'tool_success', $metadata ) ) {
			return (bool) $metadata['tool_success'];
		}

		return 'ai_handler_complete' === ( $entry['type'] ?? '' );
	}


	/**
	 * Find AI tool execution result by exact handler match.
	 *
	 * Searches data packet for tool_result or ai_handler_complete entries
	 * matching the specified handler slug. Logs error when no match found.
	 *
	 * @param  array  $dataPackets  Data packet array from pipeline execution
	 * @param  string $handler      Handler slug to match
	 * @param  string $flow_step_id Flow step ID for error logging context
	 * @param  bool   $log_error_on_missing Whether to log an error when no match is found.
	 * @return array|null Tool result entry or null if no match found
	 */
	public static function findHandlerResult( array $dataPackets, string $handler, string $flow_step_id, bool $log_error_on_missing = true ): ?array {
		foreach ( $dataPackets as $entry ) {
			$entry_type = $entry['type'] ?? '';

			// Only match successful handler completions.
			// 'ai_handler_complete' entries are already filtered for success during creation.
			// 'tool_result' entries must be checked for tool_success to avoid treating
			// failed tool calls as successful publish completions.
			if ( 'ai_handler_complete' === $entry_type ) {
				$handler_tool = $entry['metadata']['handler_tool'] ?? '';
				if ( $handler_tool === $handler ) {
					return $entry;
				}
			}

			if ( 'tool_result' === $entry_type ) {
				$handler_tool = $entry['metadata']['handler_tool'] ?? '';
				$tool_success = $entry['metadata']['tool_success'] ?? false;
				if ( $handler_tool === $handler && $tool_success ) {
					return $entry;
				}
			}
		}

		if ( $log_error_on_missing ) {
			do_action(
				'datamachine_log',
				'error',
				'AI did not execute handler tool',
				array(
					'handler'      => $handler,
					'flow_step_id' => $flow_step_id,
				)
			);
		}

		return null;
	}

	/**
	 * Find every per-call handler result emitted by an opt-in multi-call AI step.
	 *
	 * AI steps configured with `max_handler_calls` > 1 stamp each successful
	 * handler call with a `handler_call_key`. Default single-call steps never
	 * carry that key, so this returns an empty list for them and callers keep
	 * their single-result behavior.
	 *
	 * @param  array  $dataPackets Data packet array from pipeline execution.
	 * @param  string $handler     Handler slug to match.
	 * @return array<int,array> Matching handler-complete entries in packet order.
	 */
	public static function findMultiCallHandlerResults( array $dataPackets, string $handler ): array {
		$results = array();
		foreach ( $dataPackets as $entry ) {
			if ( ! is_array( $entry ) || 'ai_handler_complete' !== ( $entry['type'] ?? '' ) ) {
				continue;
			}
			$metadata = is_array( $entry['metadata'] ?? null ) ? $entry['metadata'] : array();
			if ( ( $metadata['handler_tool'] ?? '' ) === $handler && '' !== (string) ( $metadata['handler_call_key'] ?? '' ) ) {
				$results[] = $entry;
			}
		}

		return $results;
	}

	/**
	 * Find ALL handler results matching any of the given handler slugs.
	 *
	 * @param  array  $dataPackets   Data packets from pipeline
	 * @param  array  $handler_slugs Handler slugs to match
	 * @param  string $flow_step_id  Flow step ID for logging
	 * @return array Array of matching tool result entries
	 */
	public static function findAllHandlerResults( array $dataPackets, array $handler_slugs, string $flow_step_id ): array {
		$results = array();

		foreach ( $handler_slugs as $slug ) {
			foreach ( $dataPackets as $entry ) {
				$entry_type   = $entry['type'] ?? '';
				$handler_tool = $entry['metadata']['handler_tool'] ?? '';

				if ( 'ai_handler_complete' === $entry_type && $handler_tool === $slug ) {
					$results[] = $entry;
				} elseif ( 'tool_result' === $entry_type && $handler_tool === $slug && ( $entry['metadata']['tool_success'] ?? false ) ) {
					$results[] = $entry;
				}
			}
		}

		if ( empty($results) ) {
			do_action(
				'datamachine_log',
				'error',
				'AI did not execute any handler tools',
				array(
					'handlers'     => $handler_slugs,
					'flow_step_id' => $flow_step_id,
				)
			);
		}

		return $results;
	}
}
