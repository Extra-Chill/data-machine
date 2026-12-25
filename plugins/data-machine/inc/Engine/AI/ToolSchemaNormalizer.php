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

	/**
	 * Drop call arguments a tool does not declare in its parameter schema.
	 *
	 * Tools that declare no schema (or are flagged `schema_undeclared` because
	 * the host added properties to such a tool), and tools whose schema
	 * explicitly allows additional properties, keep every argument.
	 *
	 * @param array    $arguments Call arguments.
	 * @param array    $tool_def  Tool declaration.
	 * @param string[] $allowed   Extra argument names the host accepts.
	 * @return array Declared arguments.
	 */
	public static function onlyDeclaredArguments( array $arguments, array $tool_def, array $allowed = array() ): array {
		$schema = is_array( $tool_def['parameters'] ?? null ) ? $tool_def['parameters'] : array();
		if ( ! empty( $tool_def['schema_undeclared'] ) || ! self::isClosed( $schema ) ) {
			return $arguments;
		}

		$names    = array_fill_keys( $allowed, true ) + self::propertyNames( $schema );
		$patterns = array_map( 'strval', array_keys( (array) ( $schema['patternProperties'] ?? array() ) ) );

		return array_filter(
			$arguments,
			static function ( $name ) use ( $names, $patterns ): bool {
				if ( isset( $names[ $name ] ) ) {
					return true;
				}
				foreach ( $patterns as $pattern ) {
					if ( 1 === preg_match( '~' . str_replace( '~', '\\~', $pattern ) . '~u', (string) $name ) ) {
						return true;
					}
				}
				return false;
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Whether a schema names the arguments it accepts.
	 *
	 * @param array $schema Tool parameters schema.
	 */
	private static function isClosed( array $schema ): bool {
		if ( false !== ( $schema['additionalProperties'] ?? false ) ) {
			return false;
		}

		return isset( $schema['properties'] ) || array() !== self::propertyNames( $schema );
	}

	/**
	 * Parameter names a schema declares, including composed branches and the
	 * legacy flat map of name => schema.
	 *
	 * @param array $schema Schema node.
	 * @return array<string,bool>
	 */
	private static function propertyNames( array $schema ): array {
		$names = array();
		if ( isset( $schema['properties'] ) ) {
			$names = array_fill_keys( array_keys( (array) $schema['properties'] ), true );
		} else {
			foreach ( $schema as $name => $value ) {
				if ( is_string( $name ) && is_array( $value ) && ! array_is_list( $value ) && 'patternProperties' !== $name ) {
					$names[ $name ] = true;
				}
			}
		}

		foreach ( array( 'allOf', 'anyOf', 'oneOf' ) as $composition ) {
			foreach ( is_array( $schema[ $composition ] ?? null ) ? $schema[ $composition ] : array() as $branch ) {
				if ( is_array( $branch ) && isset( $branch['properties'] ) ) {
					$names += self::propertyNames( $branch );
				}
			}
		}

		return $names;
	}
}
