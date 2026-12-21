<?php
/**
 * Ordered performer names at the event payload boundary.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\EngineData;

final class EventPerformers {

	/** Normalize names without interpreting the separate schema.org performer field. */
	public static function fromPayload( array $payload ): array {
		$billing = self::billing( $payload );
		return self::names( array_merge( (array) $billing['primary'], $billing['additional'] ) );
	}

	/** Read engine fields through get() so legacy metadata-backed jobs still work. */
	public static function enginePayload( EngineData $engine ): array {
		$payload = array();
		foreach ( array( 'performers', 'artist', 'headliner', 'lineup' ) as $field ) {
			$value = $engine->get( $field );
			if ( null !== $value ) {
				$payload[ $field ] = $value;
			}
		}
		return $payload;
	}

	/**
	 * Keep legacy billing strings and explicit term IDs intact for taxonomy assignment.
	 * Unlike an ordered names array, a legacy primary string may need splitting there.
	 *
	 * @return array{primary: string|array, additional: string[], canonical: bool}
	 */
	public static function billing( array $payload ): array {
		$names = self::names( $payload['performers'] ?? null );
		if ( ! empty( $names ) ) {
			return array(
				'primary'    => $names,
				'additional' => array(),
				'canonical'  => true,
			);
		}

		$primary = $payload['artist'] ?? '';
		if ( is_array( $primary ) ) {
			$primary = array_values( array_filter( $primary, static fn( $value ) => is_int( $value ) || ( is_string( $value ) && '' !== trim( $value ) ) ) );
		} else {
			$primary = is_string( $primary ) ? trim( $primary ) : '';
		}

		$headliner = $payload['headliner'] ?? '';
		$lineup    = $payload['lineup'] ?? array();
		return array(
			'primary'    => $primary,
			'additional' => self::names( array_merge( array( $headliner ), is_array( $lineup ) ? $lineup : array() ) ),
			'canonical'  => false,
		);
	}

	/** @return string[] Nonempty names in first-seen billing order. */
	private static function names( $values ): array {
		$names = array();
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			$name = trim( $value );
			$key  = mb_strtolower( $name );
			if ( ! isset( $names[ $key ] ) ) {
				$names[ $key ] = $name;
			}
		}
		return array_values( $names );
	}
}
