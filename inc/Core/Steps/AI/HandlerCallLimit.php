<?php
/**
 * Per-step handler call limit for AI steps.
 *
 * @package DataMachine\Core\Steps\AI
 */

namespace DataMachine\Core\Steps\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes and resolves the opt-in `max_handler_calls` AI step setting.
 *
 * By default an AI step ends its conversation after the first successful
 * handler-tool call, producing one downstream record per input packet. When a
 * flow step sets `max_handler_calls` above 1, the model may call handler tools
 * up to that many times for the same input packet; every successful call is
 * emitted as its own handler-complete packet and handled by the downstream
 * handler step.
 */
final class HandlerCallLimit {

	/** Flow/pipeline step config field name. */
	public const FIELD = 'max_handler_calls';

	/** Default: one handler call per input packet (historical behavior). */
	public const DEFAULT_LIMIT = 1;

	/** Hard ceiling to keep a single packet from producing unbounded records. */
	public const MAX_LIMIT = 100;

	/** Packet metadata key carrying the per-call identity in multi-call mode. */
	public const CALL_KEY_METADATA = 'handler_call_key';

	/** Packet metadata key carrying the 1-based handler call index in multi-call mode. */
	public const CALL_INDEX_METADATA = 'handler_call_index';

	/**
	 * Normalize a configured value.
	 *
	 * @param mixed $value Raw configured value.
	 * @return int Normalized limit between 1 and MAX_LIMIT.
	 * @throws \InvalidArgumentException When the value is not a positive integer.
	 */
	public static function normalize( $value ): int {
		if ( is_string( $value ) && '' !== trim( $value ) && ctype_digit( trim( $value ) ) ) {
			$value = (int) trim( $value );
		}

		if ( ! is_int( $value ) || $value < 1 || $value > self::MAX_LIMIT ) {
			throw new \InvalidArgumentException(
				sprintf( '%s must be an integer between 1 and %d.', self::FIELD, self::MAX_LIMIT ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is not rendered directly.
			);
		}

		return $value;
	}

	/**
	 * Resolve the effective limit from flow and pipeline step config.
	 *
	 * The flow step value wins over the pipeline step value. Invalid values
	 * fall back to the default so a malformed stored value never widens
	 * behavior.
	 *
	 * @param array $flow_step_config     Flow step config.
	 * @param array $pipeline_step_config Pipeline step config.
	 * @return int
	 */
	public static function resolve( array $flow_step_config, array $pipeline_step_config = array() ): int {
		foreach ( array( $flow_step_config, $pipeline_step_config ) as $config ) {
			if ( ! array_key_exists( self::FIELD, $config ) || null === $config[ self::FIELD ] ) {
				continue;
			}

			try {
				return self::normalize( $config[ self::FIELD ] );
			} catch ( \InvalidArgumentException $e ) {
				return self::DEFAULT_LIMIT;
			}
		}

		return self::DEFAULT_LIMIT;
	}

	/**
	 * Read the limit carried on a loop/tool payload.
	 *
	 * @param array $payload Loop or tool payload.
	 * @return int
	 */
	public static function fromPayload( array $payload ): int {
		$value = $payload[ self::FIELD ] ?? self::DEFAULT_LIMIT;
		return is_int( $value ) && $value > 1 ? min( $value, self::MAX_LIMIT ) : self::DEFAULT_LIMIT;
	}

	/**
	 * Whether a payload opts into multiple handler calls.
	 *
	 * @param array $payload Loop or tool payload.
	 * @return bool
	 */
	public static function isMultiCall( array $payload ): bool {
		return self::fromPayload( $payload ) > 1;
	}

	/**
	 * Stable identity for one handler call: tool name plus canonical parameters.
	 *
	 * The packet disposition identity is excluded because it is shared by every
	 * call for the same input packet. Identical calls collapse to the same key so
	 * replay/duplicate protection still applies per call.
	 *
	 * @param string $tool_name  Tool name.
	 * @param array  $parameters Tool call parameters.
	 * @return string
	 */
	public static function callKey( string $tool_name, array $parameters ): string {
		unset( $parameters['disposition_id'] );
		$canonical = self::canonicalize( $parameters );
		$encoded   = function_exists( 'wp_json_encode' ) ? wp_json_encode( $canonical ) : json_encode( $canonical ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fallback outside WordPress.

		return $tool_name . '#' . substr( hash( 'sha256', (string) $encoded ), 0, 16 );
	}

	/**
	 * Count successful handler-tool results in a list of tool execution results.
	 *
	 * @param array $tool_results Tool execution result entries.
	 * @param array $tools        Tool declarations keyed by name.
	 * @return int
	 */
	public static function countSuccessfulHandlerCalls( array $tool_results, array $tools ): int {
		$count = 0;
		foreach ( $tool_results as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$tool_name = (string) ( $entry['tool_name'] ?? $entry['name'] ?? '' );
			$tool_def  = $tools[ $tool_name ] ?? null;
			$result    = is_array( $entry['result'] ?? null ) ? $entry['result'] : array();
			if ( is_array( $tool_def ) && isset( $tool_def['handler'] ) && ! empty( $result['success'] ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Recursively sort associative arrays for a stable encoding.
	 *
	 * @param mixed $value Value to canonicalize.
	 * @return mixed
	 */
	private static function canonicalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}

		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::canonicalize( $item );
		}

		return $value;
	}
}
