<?php
/**
 * Event performers.
 *
 * Reads ordered performer names from event payloads (including the legacy
 * `artist` / `headliner` / `lineup` keys) and owns the vertical-neutral
 * performer taxonomy contract. Data Machine Events does not
 * assume any performer taxonomy: a site (for example extrachill-events, which
 * registers `artist`) opts in through filters.
 *
 * Filters:
 *
 *  - `data_machine_events_performer_taxonomy` ( string $taxonomy = '' ) — the
 *    taxonomy slug performers are assigned to, or `''` for none. Performers
 *    still feed schema.org `performer` and duplicate detection without one.
 *  - `data_machine_events_split_performers` ( string[] $names, string $raw ) —
 *    split a raw billing string into names. Default splits on `,`, `|`, and `;` outside parentheses.
 *  - `data_machine_events_normalize_performer_name` ( string $name, string $taxonomy )
 *    — normalize one performer name before term lookup. Default identity.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\EngineData;

defined( 'ABSPATH' ) || exit;

final class EventPerformers {

	/** Skip balanced groups, including nested parentheses, before matching separators. */
	private const SKIP_PARENS = '(\((?:[^()]++|(?1))*\))(*SKIP)(*F)';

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
	 * Keep raw billing strings and explicit term IDs intact for taxonomy assignment.
	 * A single canonical entry with a top-level semicolon can also be a raw bill.
	 *
	 * @return array{primary: string|array, additional: string[], canonical: bool}
	 */
	public static function billing( array $payload ): array {
		$names = self::names( $payload['performers'] ?? null );
		if ( ! empty( $names ) ) {
			$is_raw_bill = 1 === count( $names ) && 1 === preg_match( '~' . self::SKIP_PARENS . '|;~u', self::decodeBilling( $names[0] ) );
			return array(
				'primary'    => $is_raw_bill ? $names[0] : $names,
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

	/**
	 * Resolved performer taxonomy slug.
	 *
	 * Returns `''` when no taxonomy is configured, the configured taxonomy is
	 * not registered, or it is not attached to the event post type.
	 *
	 * @return string Taxonomy slug or empty string.
	 */
	public static function taxonomy(): string {
		$taxonomy = apply_filters( 'data_machine_events_performer_taxonomy', '' );
		$taxonomy = is_string( $taxonomy ) ? sanitize_key( $taxonomy ) : '';

		if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) || ! is_object_in_taxonomy( Event_Post_Type::POST_TYPE, $taxonomy ) ) {
			return '';
		}

		return $taxonomy;
	}

	/**
	 * Whether a taxonomy slug is the resolved performer taxonomy.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool
	 */
	public static function isTaxonomy( string $taxonomy ): bool {
		$performer_taxonomy = self::taxonomy();
		return '' !== $performer_taxonomy && $performer_taxonomy === $taxonomy;
	}

	/**
	 * Flow handler config key holding the performer taxonomy selection.
	 *
	 * Follows Data Machine's `taxonomy_{slug}_selection` pattern, so an
	 * `artist` taxonomy keeps reading the stored `taxonomy_artist_selection`.
	 *
	 * @return string Config key, or `''` when no performer taxonomy resolves.
	 */
	public static function selectionKey(): string {
		$taxonomy = self::taxonomy();
		return '' === $taxonomy ? '' : 'taxonomy_' . $taxonomy . '_selection';
	}

	/**
	 * Read the performer taxonomy selection from a handler config.
	 *
	 * @param array $handler_config Flow handler config.
	 * @return mixed Selection value, `skip` when unset or no taxonomy resolves.
	 */
	public static function selection( array $handler_config ) {
		$key = self::selectionKey();
		return '' === $key ? 'skip' : ( $handler_config[ $key ] ?? 'skip' );
	}

	/**
	 * Split a raw billing string into performer names.
	 *
	 * The default splits on `,`, `|`, and `;` outside parentheses; verticals add their own
	 * separators via `data_machine_events_split_performers`. Results are
	 * trimmed, empties dropped, and duplicates removed case-insensitively.
	 *
	 * @param string $raw Raw billing string.
	 * @return string[] Performer names.
	 */
	public static function split( string $raw ): array {
		$raw   = self::decodeBilling( $raw );
		$parts = preg_split( '~' . self::SKIP_PARENS . '|\s*[,|;]\s*~u', $raw );
		$names = self::clean( false === $parts ? array( $raw ) : $parts );

		$filtered = apply_filters( 'data_machine_events_split_performers', $names, $raw );

		return is_array( $filtered ) ? self::clean( $filtered ) : $names;
	}

	/** Decode up to two layers so an entity terminator is not mistaken for a separator. */
	private static function decodeBilling( string $raw ): string {
		return TextNormalization::decode_entities( TextNormalization::decode_entities( $raw ) );
	}

	/**
	 * Normalize one performer name before term lookup.
	 *
	 * @param string $name     Performer name.
	 * @param string $taxonomy Performer taxonomy slug (may be empty).
	 * @return string Normalized name.
	 */
	public static function normalizeName( string $name, string $taxonomy ): string {
		$normalized = apply_filters( 'data_machine_events_normalize_performer_name', $name, $taxonomy );
		return is_string( $normalized ) ? $normalized : $name;
	}

	/**
	 * Trim, drop empties, and de-duplicate names case-insensitively.
	 *
	 * @param array $names Raw names.
	 * @return string[]
	 */
	private static function clean( array $names ): array {
		$unique = array();
		foreach ( $names as $name ) {
			if ( ! is_scalar( $name ) ) {
				continue;
			}
			$name = trim( (string) $name );
			if ( '' === $name ) {
				continue;
			}
			$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );
			if ( ! isset( $unique[ $key ] ) ) {
				$unique[ $key ] = $name;
			}
		}
		return array_values( $unique );
	}
}
