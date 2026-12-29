<?php
/**
 * Music performer filters used by tests.
 *
 * Mirrors the extrachill-events side of the performer contract: `artist` as
 * the performer taxonomy, music billing separators, and billing-suffix
 * aliasing. Data Machine Events itself ships none of this.
 *
 * Install after parent::setUp() so WP_UnitTestCase restores hooks afterwards.
 *
 * @package DataMachineEvents\Tests\Support
 */

namespace DataMachineEvents\Tests\Support;

use DataMachineEvents\Core\TextNormalization;

final class MusicPerformerFilters {

	/**
	 * Register the three performer filters for the current test.
	 */
	public static function install(): void {
		add_filter( 'data_machine_events_performer_taxonomy', array( self::class, 'taxonomy' ) );
		add_filter( 'data_machine_events_split_performers', array( self::class, 'split' ), 10, 2 );
		add_filter( 'data_machine_events_normalize_performer_name', array( self::class, 'normalize' ), 10, 2 );
	}

	/**
	 * Performer taxonomy slug.
	 */
	public static function taxonomy(): string {
		return 'artist';
	}

	/**
	 * Split on music lineup separators: `,`, `|`, ` / `, ` w/ `, `feat.` /
	 * `ft.` / `featuring`, and ` + ` (except `+ The ...`). `&` and `and`
	 * never split.
	 *
	 * @param string[] $names Default names.
	 * @param string   $raw   Raw billing string.
	 * @return string[]
	 */
	public static function split( array $names, string $raw ): array {
		$raw   = TextNormalization::decode_entities( $raw );
		$parts = preg_split(
			'~(\((?!(?:feat\.?|ft\.|featuring)\s)(?:[^()]++|(?1))*\))(*SKIP)(*F)|\s*[,|]\s*|\s+/\s+|\s+w/\s*|(?:\s*\(|\s+)(?:feat\.?|ft\.|featuring)\s+|\s+\+\s+(?!the\b)~iu',
			$raw
		);
		if ( false === $parts ) {
			return $names;
		}

		$split = array();
		foreach ( $parts as $part ) {
			$part = trim( $part );
			// A trailing ")" left over from "(feat. X)" is not part of the name.
			if ( str_ends_with( $part, ')' ) && ! str_contains( $part, '(' ) ) {
				$part = rtrim( $part, ') ' );
			}
			$split[] = $part;
		}

		return $split;
	}

	/**
	 * Alias a billing suffix ("X & Friends") to an existing base artist term.
	 *
	 * @param string $name     Performer name.
	 * @param string $taxonomy Performer taxonomy.
	 */
	public static function normalize( string $name, string $taxonomy ): string {
		if ( '' === $taxonomy ) {
			return $name;
		}

		$base = trim( (string) preg_replace( '/\s+(?:&|and)\s+(?:friends|(?:his|her|the)\s+band)\s*$/iu', '', $name ) );
		if ( '' !== $base && $base !== $name ) {
			$term = get_term_by( 'name', $base, $taxonomy );
			if ( $term ) {
				return $term->name;
			}
		}

		return $name;
	}
}
