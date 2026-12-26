<?php
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
/**
 * VenueMergeHelper
 *
 * Shared primitive for merging a duplicate venue term (loser) into a
 * canonical venue term (winner). Used by the `wp data-machine-events
 * check merge-duplicate-venues` migration command and any future
 * agent-driven venue consolidation flows.
 *
 * Merge order is non-negotiable:
 *
 *   1. Smart-merge venue meta (fill empties only on the winner).
 *   2. Reassign post-term relationships via wp_set_object_terms() so
 *      tt_count stays in sync.
 *   3. Rewrite flow handler_config references that point at the loser.
 *   4. Delete the loser term (cascades term meta cleanup).
 *
 * Posts and flows MUST be reassigned BEFORE the loser term is deleted —
 * deleting first would orphan inbound references and break event
 * tagging on the next pipeline run.
 *
 * @package DataMachineEvents\Core\DuplicateDetection
 * @since   0.35.0
 */

namespace DataMachineEvents\Core\DuplicateDetection;

use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\VenueSourceAliases;

defined( 'ABSPATH' ) || exit;

class VenueMergeHelper {

	/**
	 * Term meta key signalling that a venue should never be auto-merged.
	 * Set on either winner or loser to skip the cluster entirely.
	 */
	public const NO_MERGE_META_KEY = '_venue_no_merge';

	/**
	 * Decide whether two venue names are similar enough that two terms
	 * sharing an address+city should be treated as the same venue.
	 *
	 * Used by the address-cluster path in CheckMergeDuplicateVenuesCommand
	 * to suppress false positives at multi-tenant addresses (issue #281).
	 * Multi-tenant buildings — Dolby Theatre vs Lucky Strike Hollywood,
	 * Pancho's Tacos vs ATHICA, V Theater vs Saxe Theater at Planet
	 * Hollywood — legitimately share a street address but are distinct
	 * operators that must not be merged.
	 *
	 * Two rules — either rule passing accepts the pair as "similar":
	 *
	 *   Rule 1: Exact equality after normalize_venue_name_for_matching().
	 *           Handles "Hi-Fi Indianapolis" vs "HI-FI Indianapolis".
	 *
	 *   Rule 2: Exact token-set equality after stop-word removal. This allows
	 *           harmless token reordering without treating a parent venue and
	 *           an added room/annex/patio token as aliases.
	 *
	 * If both rules fail, the names are dissimilar and the pair
	 * must NOT be clustered as duplicates even if they share an address.
	 *
	 * Empty or whitespace-only inputs return false. When
	 * in doubt the safer answer for a destructive merge is "not similar".
	 *
	 * @param string $a First venue name.
	 * @param string $b Second venue name.
	 * @param array  $geo_a Stored geography for the first venue.
	 * @param array  $geo_b Stored geography for the second venue.
	 * @return bool True if either rule accepts the pair.
	 */
	public static function names_are_similar( string $a, string $b, array $geo_a = array(), array $geo_b = array() ): bool {
		if ( ! self::geography_is_compatible( $geo_a, $geo_b ) ) {
			return false;
		}

		$norm_a = self::normalize_name_for_alias_matching(
			$a,
			(string) ( $geo_a['city'] ?? '' ),
			(string) ( $geo_a['state'] ?? '' )
		);
		$norm_b = self::normalize_name_for_alias_matching(
			$b,
			(string) ( $geo_b['city'] ?? '' ),
			(string) ( $geo_b['state'] ?? '' )
		);

		if ( '' === $norm_a || '' === $norm_b ) {
			return false;
		}

		// Rule 1: exact match after normalization.
		if ( $norm_a === $norm_b ) {
			return true;
		}

		// Rule 2: exact token-set equality after stop-word removal.
		$stops = array( 'the', 'a', 'an', 'and', 'of', 'at' );

		$tok_a = preg_split( '/\s+/', $norm_a, -1, PREG_SPLIT_NO_EMPTY );
		$tok_b = preg_split( '/\s+/', $norm_b, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $tok_a ) || ! is_array( $tok_b ) ) {
			return false;
		}

		$tok_a = array_values( array_diff( $tok_a, $stops ) );
		$tok_b = array_values( array_diff( $tok_b, $stops ) );

		if ( empty( $tok_a ) || empty( $tok_b ) ) {
			return false;
		}

		sort( $tok_a );
		sort( $tok_b );
		return array_values( array_unique( $tok_a ) ) === array_values( array_unique( $tok_b ) );
	}

	/**
	 * Normalize venue-only aliases without changing the generic taxonomy normalizer.
	 *
	 * Geography suffixes are removed only when they agree with the venue's stored
	 * city or state. This keeps broad words such as "Denver" meaningful when the
	 * term does not independently identify Denver as its location.
	 */
	public static function normalize_name_for_alias_matching( string $name, string $city = '', string $state = '' ): string {
		$name = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		do {
			$before = $name;
			foreach ( self::geography_suffixes( $city, $state ) as $suffix ) {
				$name = preg_replace( '/(?:\s|,|-)+' . preg_quote( $suffix, '/' ) . '\s*$/iu', '', $name );
			}
		} while ( $before !== $name );

		$normalized = Venue_Taxonomy::normalize_venue_name_for_matching( $name );
		return str_replace( array( 'amphitheatre', 'theatre' ), array( 'amphitheater', 'theater' ), $normalized );
	}

	/**
	 * Normalize venue addresses for the legacy-alias remediation command.
	 *
	 * Stored geography qualifies removal of redundant trailing city/state fields,
	 * while directional words are reduced to their common postal abbreviations.
	 */
	public static function normalize_address_for_alias_matching( string $address, string $city = '', string $state = '' ): string {
		$address = html_entity_decode( $address, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$city = trim( $city );
		if ( '' !== $city ) {
			$state_suffixes = self::geography_suffixes( '', $state );
			$state_pattern  = empty( $state_suffixes )
				? ''
				: '(?:\s*,?\s*(?:' . implode( '|', array_map( static fn( string $value ): string => preg_quote( $value, '/' ), $state_suffixes ) ) . '))?';
			$address        = preg_replace(
				'/\s*,?\s*' . preg_quote( $city, '/' ) . $state_pattern . '\s*$/iu',
				'',
				$address
			);
		}

		$address = preg_replace_callback(
			'/^(\s*\d+[a-z0-9-]*\s+)(north|south|east|west)\s+(?=(?:\d+(?:st|nd|rd|th)?\b|broadway\b))/i',
			static function ( array $matches ): string {
				$direction = array(
					'north' => 'n',
					'south' => 's',
					'east'  => 'e',
					'west'  => 'w',
				);
				return $matches[1] . $direction[ strtolower( $matches[2] ) ] . ' ';
			},
			$address
		);

		return Venue_Taxonomy::normalize_address_for_matching( $address );
	}

	/**
	 * Return suffixes authorized by stored geography, longest first.
	 *
	 * @return array<int,string>
	 */
	private static function geography_suffixes( string $city, string $state ): array {
		$suffixes = array_filter( array( trim( $city ) ) );
		$suffixes = array_merge( $suffixes, Venue_Taxonomy::state_aliases_for_matching( $state ) );

		$suffixes = array_values( array_unique( $suffixes ) );
		usort( $suffixes, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $suffixes;
	}

	/**
	 * Reject conflicting stored geography while allowing either side to omit it.
	 */
	private static function geography_is_compatible( array $geo_a, array $geo_b ): bool {
		if ( Venue_Taxonomy::states_conflict(
			(string) ( $geo_a['state'] ?? '' ),
			(string) ( $geo_b['state'] ?? '' ),
			(string) ( $geo_a['country'] ?? '' ),
			(string) ( $geo_b['country'] ?? '' )
		) ) {
			return false;
		}

		foreach ( array( 'city', 'country' ) as $field ) {
			$value_a = self::normalize_geography_value( $field, (string) ( $geo_a[ $field ] ?? '' ) );
			$value_b = self::normalize_geography_value( $field, (string) ( $geo_b[ $field ] ?? '' ) );

			if ( '' !== $value_a && '' !== $value_b && $value_a !== $value_b ) {
				return false;
			}
		}

		return true;
	}

	private static function normalize_geography_value( string $field, string $value ): string {
		return Venue_Taxonomy::normalize_geographic_value( $value, $field );
	}

	/**
	 * Merge a loser venue term into a winner venue term.
	 *
	 * @param int    $winner_id Term ID to keep.
	 * @param int    $loser_id Term ID to delete after reassignment.
	 * @param string $room Room to set on moved events without one.
	 * @param bool   $dry_run Preview without writing.
	 * @param bool   $record_aliases Keep supported source aliases on the target.
	 * @return array{
	 *     success: bool,
	 *     dry_run: bool,
	 *     posts_to_reassign?: int,
	 *     winner_id: int,
	 *     loser_id: int,
	 *     posts_reassigned: int,
	 *     flows_reassigned: int,
	 *     meta_filled: array<int,string>,
	 *     skipped_reason: string|null,
	 *     error: string|null,
	 * }
	 */
	public static function merge( int $winner_id, int $loser_id, string $room = '', bool $dry_run = false, bool $record_aliases = false ): array {
		$room   = sanitize_text_field( $room );
		$result = array(
			'success'          => false,
			'dry_run'          => $dry_run,
			'winner_id'        => $winner_id,
			'loser_id'         => $loser_id,
			'posts_reassigned' => 0,
			'flows_reassigned' => 0,
			'meta_filled'      => array(),
			'skipped_reason'   => null,
			'error'            => null,
		);

		if ( $winner_id <= 0 || $loser_id <= 0 ) {
			$result['error'] = 'Invalid term IDs.';
			return $result;
		}

		if ( $winner_id === $loser_id ) {
			$result['error'] = 'Winner and loser are the same term.';
			return $result;
		}

		$winner = get_term( $winner_id, 'venue' );
		$loser  = get_term( $loser_id, 'venue' );

		if ( ! $winner || is_wp_error( $winner ) || ! $loser || is_wp_error( $loser ) ) {
			$result['error'] = 'One or both terms do not exist.';
			return $result;
		}

		// Opt-out protection: skip if either side is flagged.
		$winner_optout = (int) get_term_meta( $winner_id, self::NO_MERGE_META_KEY, true );
		$loser_optout  = (int) get_term_meta( $loser_id, self::NO_MERGE_META_KEY, true );

		if ( $winner_optout || $loser_optout ) {
			$result['skipped_reason'] = sprintf(
				'opt-out flag set (winner=%d, loser=%d)',
				$winner_optout,
				$loser_optout
			);
			return $result;
		}

		$post_ids = get_objects_in_term( $loser_id, 'venue' );
		if ( is_wp_error( $post_ids ) ) {
			$result['error'] = $post_ids->get_error_message();
			return $result;
		}

		if ( $record_aliases ) {
			// An alias saved before validation may never match; drop it.
			$aliases     = array_filter( VenueSourceAliases::get( $loser_id ), static fn( string $alias ): bool => ! is_wp_error( VenueSourceAliases::normalize( $alias ) ) );
			$fingerprint = VenueSourceAliases::fingerprint( $loser->name, (string) get_term_meta( $loser_id, '_venue_address', true ) );
			if ( '' !== $fingerprint ) {
				$aliases[] = $fingerprint;
			}
			foreach ( array_unique( $aliases ) as $alias ) {
				$owner = VenueSourceAliases::find_term( array( $alias ) );
				if ( $owner && ! in_array( (int) $owner->term_id, array( $winner_id, $loser_id ), true ) ) {
					$result['error'] = 'A source alias is already owned by a different venue: ' . $alias;
					return $result;
				}
			}
		}

		if ( $dry_run ) {
			$result['posts_to_reassign'] = count( $post_ids );
			$result['success']           = true;
			return $result;
		}

		// 1. Smart-merge meta from loser into winner (fill empties only).
		$result['meta_filled'] = self::fill_empty_meta( $winner_id, $loser_id );

		// 2. Reassign every post tagged with the loser → winner.
		$result['posts_reassigned'] = self::reassign_post_terms( $winner_id, $loser_id, $post_ids, $room );
		if ( array() !== get_objects_in_term( $loser_id, 'venue' ) ) {
			$result['error'] = 'Could not confirm that the source venue is empty.';
			return $result;
		}

		// 3. Rewrite flow handler_config references that point at loser.
		$flows = self::reassign_flow_handler_configs( $winner, $loser, $room );
		if ( is_wp_error( $flows ) ) {
			$result['error'] = $flows->get_error_message();
			return $result;
		}
		$result['flows_reassigned'] = $flows;

		foreach ( array_unique( $aliases ?? array() ) as $alias ) {
			$added = VenueSourceAliases::add( $winner_id, $alias, $loser_id );
			if ( is_wp_error( $added ) ) {
				$result['error'] = $added->get_error_message();
				return $result;
			}
		}

		// 4. Delete the loser term (cascades term meta).
		$deleted = wp_delete_term( $loser_id, 'venue' );
		if ( is_wp_error( $deleted ) || true !== $deleted ) {
			$result['error'] = sprintf(
				'Failed to delete loser term %d: %s',
				$loser_id,
				is_wp_error( $deleted ) ? $deleted->get_error_message() : 'unknown error'
			);
			return $result;
		}

		// 5. Audit trail.
		do_action(
			'datamachine_log',
			'info',
			'venue_merge',
			array(
				'winner_id'        => $winner_id,
				'winner_name'      => $winner->name,
				'loser_id'         => $loser_id,
				'loser_name'       => $loser->name,
				'posts_reassigned' => $result['posts_reassigned'],
				'flows_reassigned' => $result['flows_reassigned'],
				'meta_filled'      => $result['meta_filled'],
			)
		);

		$result['success'] = true;
		return $result;
	}

	/**
	 * Fill empty winner meta from loser meta. Never overwrites a non-empty
	 * winner value. Returns the list of meta keys that were populated.
	 *
	 * @param int $winner_id Winner term ID.
	 * @param int $loser_id  Loser term ID.
	 * @return array<int,string> Meta keys filled (e.g. ["_venue_phone", "_venue_zip"]).
	 */
	private static function fill_empty_meta( int $winner_id, int $loser_id ): array {
		$incoming = array();

		foreach ( Venue_Taxonomy::$meta_fields as $field => $meta_key ) {
			$loser_value = get_term_meta( $loser_id, $meta_key, true );
			if ( ! empty( $loser_value ) ) {
				$incoming[ $field ] = $loser_value;
			}
		}

		$result = \DataMachineEvents\Core\VenueProfileMutations::updateSystem(
			$winner_id,
			$incoming,
			\DataMachineEvents\Core\VenueProfileMutations::STRATEGY_FILL_EMPTY
		);
		if ( is_wp_error( $result ) ) {
			return array();
		}

		$filled = array();
		foreach ( $result['updated_fields'] as $field ) {
			if ( isset( Venue_Taxonomy::$meta_fields[ $field ] ) ) {
				$filled[] = Venue_Taxonomy::$meta_fields[ $field ];
			}
		}
		return $filled;
	}

	/**
	 * Reassign every post currently tagged with the loser term to the
	 * winner term. Uses wp_set_object_terms() (not raw SQL) so the
	 * taxonomy cache and tt_count stay correct.
	 *
	 * @param int    $winner_id Winner term ID.
	 * @param int    $loser_id Loser term ID.
	 * @param array  $post_ids Source object IDs.
	 * @param string $room Room to assign, if any.
	 * @return int Number of posts reassigned.
	 */
	private static function reassign_post_terms( int $winner_id, int $loser_id, array $post_ids, string $room ): int {
		$reassigned = 0;

		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;

			// Replace the loser term with the winner on this post, preserving
			// any other venue terms the post might happen to carry (rare but
			// possible during partial migrations). The boolean false `$append`
			// arg means we hand wp_set_object_terms the FULL desired list.
			$existing = wp_get_object_terms( $post_id, 'venue', array( 'fields' => 'ids' ) );

			if ( is_wp_error( $existing ) ) {
				continue;
			}

			$existing = array_map( 'intval', $existing );
			$next     = array();

			foreach ( $existing as $tid ) {
				if ( $tid === $loser_id ) {
					$next[] = $winner_id;
				} else {
					$next[] = $tid;
				}
			}

			$next = array_values( array_unique( $next ) );

			if ( '' !== $room && Event_Post_Type::POST_TYPE === get_post_type( $post_id ) && '' === trim( (string) get_post_meta( $post_id, '_event_room', true ) ) ) {
				if ( ! update_post_meta( $post_id, '_event_room', wp_slash( $room ) ) ) {
					continue;
				}
			}

			$set = wp_set_object_terms( $post_id, $next, 'venue', false );
			if ( ! is_wp_error( $set ) ) {
				++$reassigned;
			}
		}

		return $reassigned;
	}

	/**
	 * Rewrite Data Machine flow handler_config references that point at the
	 * loser term ID. Stored shape (per VenueParameterProvider) is either:
	 *
	 *   handler_config: { "venue": "<term_id>" }
	 *   handler_config: { "universal_web_scraper": { "venue": "<term_id>" } }
	 *
	 * The Ticketmaster handler uses `venue_id` but that points at an
	 * external Ticketmaster venue identifier, NOT a WP term — we leave
	 * those alone.
	 *
	 * @param \WP_Term $winner Canonical venue.
	 * @param \WP_Term $loser Source venue.
	 * @param string   $room Room to assign, if any.
	 * @return int|\WP_Error Number of flow rows updated, or an error.
	 */
	private static function reassign_flow_handler_configs( \WP_Term $winner, \WP_Term $loser, string $room ): int|\WP_Error {
		global $wpdb;

		$table = $wpdb->prefix . 'datamachine_flows';
		// Bail quietly if the flows table is not present (e.g. unit-test env
		// without Data Machine core schema installed).
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( self::has_database_error( $wpdb ) ) {
			return new \WP_Error( 'flow_read_failed', 'Could not locate the flow configuration table.' );
		}
		if ( $exists !== $table ) {
			return 0;
		}

		$flows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT flow_id, flow_config FROM %i WHERE flow_config LIKE %s OR flow_config LIKE %s',
				$table,
				'%"venue"%',
				'%' . $wpdb->esc_like( '"title_venue_prefixes"' ) . '%'
			)
		);
		if ( self::has_database_error( $wpdb ) ) {
			return new \WP_Error( 'flow_read_failed', 'Could not read flow configuration.' );
		}

		if ( empty( $flows ) ) {
			return 0;
		}

		$updated = 0;

		foreach ( $flows as $row ) {
			$decoded = json_decode( $row->flow_config, true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}

			$changed = false;
			self::rewrite_venue_refs( $decoded, $loser, $winner, $room, $changed );

			if ( ! $changed ) {
				continue;
			}

			$encoded = wp_json_encode( $decoded );
			if ( false === $encoded ) {
				return new \WP_Error( 'flow_encode_failed', 'Could not encode updated flow configuration.' );
			}

			$result = $wpdb->update(
				$table,
				array( 'flow_config' => $encoded ),
				array(
					'flow_id'     => (int) $row->flow_id,
					'flow_config' => $row->flow_config,
				),
				array( '%s' ),
				array( '%d', '%s' )
			);

			if ( 1 !== $result ) {
				return new \WP_Error( 'flow_write_failed', 'Could not save updated flow configuration; retry the merge.' );
			}
			++$updated;
		}

		return $updated;
	}

	/**
	 * Check the current error, which wpdb can replace on each query.
	 *
	 * @param \wpdb $wpdb WordPress database connection.
	 * @phpstan-impure
	 */
	private static function has_database_error( \wpdb $wpdb ): bool {
		return '' !== $wpdb->last_error;
	}

	/**
	 * Recursively retarget venue settings and title mappings in a flow config.
	 *
	 * @param array    $node Current config node.
	 * @param \WP_Term $loser Source venue.
	 * @param \WP_Term $winner Canonical venue.
	 * @param string   $room Room to assign, if any.
	 * @param bool     $changed Whether any reference has changed.
	 */
	private static function rewrite_venue_refs( array &$node, \WP_Term $loser, \WP_Term $winner, string $room, bool &$changed ): void {
		$winner_id = (int) $winner->term_id;
		$matches   = static fn( $value ): bool => ( is_numeric( $value ) && (string) $value === (string) $loser->term_id )
			|| ( is_string( $value ) && 0 === strcasecmp( $value, $loser->name ) );

		if ( $matches( $node['venue'] ?? null ) ) {
			$node['venue'] = is_int( $node['venue'] ) ? $winner_id : (string) $winner_id;
			if ( array_key_exists( 'venue_name', $node ) ) {
				$node['venue_name'] = $winner->name;
			}
			if ( '' !== $room && '' === trim( (string) ( $node['event_room'] ?? '' ) ) ) {
				$node['event_room'] = $room;
			}
			$changed = true;
		}

		if ( is_string( $node['title_venue_prefixes'] ?? null ) ) {
			$lines = preg_split( '/(\R)/', $node['title_venue_prefixes'], -1, PREG_SPLIT_DELIM_CAPTURE );
			$lines = false === $lines ? array() : $lines;
			foreach ( $lines as &$line ) {
				$parts = explode( '=>', $line, 3 );
				if ( isset( $parts[2] ) && ! str_starts_with( trim( $parts[2] ), 'room:' ) ) {
					$parts[1] .= '=>' . array_pop( $parts );
				}
				if ( ! $matches( trim( $parts[1] ?? '' ) ) ) {
					continue;
				}
				$room_rule = trim( $parts[2] ?? ( '' === $room ? '' : 'room:' . $room ) );
				$line      = trim( $parts[0] ) . ' => ' . $winner_id . ( '' === $room_rule ? '' : ' => ' . $room_rule );
				$changed   = true;
			}
			unset( $line );
			$node['title_venue_prefixes'] = implode( '', $lines );
		}

		foreach ( $node as &$value ) {
			if ( is_array( $value ) ) {
				self::rewrite_venue_refs( $value, $loser, $winner, $room, $changed );
			}
		}
	}
}
