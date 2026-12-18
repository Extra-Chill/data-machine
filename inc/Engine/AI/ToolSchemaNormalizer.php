<?php
/**
 * Canonical tool schema normalization.
 *
 * @package DataMachine\Engine\AI
 */

namespace DataMachine\Engine\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes tool parameter declarations to provider-ready JSON Schema objects.
 */
class ToolSchemaNormalizer {

	/**
	 * Normalize a root JSON Schema object for provider requests.
	 *
	 * Tool parameters must be declared as root object schemas with a
	 * `properties` map and an optional root `required` array. Normalization
	 * only fills in the object `type` and encodes empty `properties` as a JSON
	 * object.
	 *
	 * @param mixed $parameters Tool parameters schema.
	 * @return array<string, mixed>
	 */
	public static function normalize( mixed $parameters ): array {
		$schema         = is_array( $parameters ) ? $parameters : array();
		$schema['type'] = $schema['type'] ?? 'object';

		if ( ! isset( $schema['properties'] ) || ( is_array( $schema['properties'] ) && empty( $schema['properties'] ) ) ) {
			$schema['properties'] = (object) array();
		}

		return $schema;
	}
}
