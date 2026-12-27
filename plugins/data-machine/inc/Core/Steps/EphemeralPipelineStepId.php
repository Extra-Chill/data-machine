<?php
/**
 * Pipeline step identifiers for workflows without a saved pipeline.
 *
 * @package DataMachine\Core\Steps
 */

namespace DataMachine\Core\Steps;

defined( 'ABSPATH' ) || exit;

final class EphemeralPipelineStepId {

	private const PREFIX = 'ephemeral_pipeline_';

	/**
	 * Build the ID for a step in a direct workflow.
	 *
	 * @param int $index Zero-based step index.
	 * @return string Ephemeral pipeline step ID.
	 */
	public static function fromIndex( int $index ): string {
		return self::PREFIX . $index;
	}

	/**
	 * Check whether the ID belongs to the reserved ephemeral namespace.
	 *
	 * @param string $step_id Pipeline step ID.
	 * @return bool Whether this ID has no saved pipeline.
	 */
	public static function matches( string $step_id ): bool {
		return str_starts_with( $step_id, self::PREFIX );
	}
}
