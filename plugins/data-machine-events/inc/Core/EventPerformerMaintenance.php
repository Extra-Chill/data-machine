<?php
/**
 * Bounded performer maintenance within the daily lineup check (#4713).
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\WordPress\TaxonomyHandler;
use DataMachine\Core\WordPress\TermAliases;
use DataMachine\Core\WordPress\TermMerge;
use DataMachine\Core\WordPress\TermMergeReferences;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;
use WP_Term;

defined( 'ABSPATH' ) || exit;

final class EventPerformerMaintenance {

	public const UNUSED_SINCE = '_datamachine_performer_unused_since';
	public const ACTIONS      = array(
		'placeholder_removed' => 'Placeholder Performer Links Removed',
		'billing_split'       => 'Joined Performer Links Split',
		'joined_merged'       => 'Joined Performer Terms Retired',
		'fragment_removed'    => 'Redundant Billing Fragment Links Removed',
		'leak_removed'        => 'Co-leaked Performer Links Removed',
		'unused_marked'       => 'Unused Performer Terms First Seen',
		'unused_deleted'      => 'Unused Performer Terms Deleted',
	);

	private const GRACE           = 14 * DAY_IN_SECONDS;
	private const REDIRECT_TARGET = '_datamachine_performer_redirect_target';

	private string $taxonomy;
	private array $modes;
	private EventTaxonomyAssigner $assigner;
	private array $result;
	private array $visited = array();

	public function __construct() {
		$this->taxonomy = EventPerformers::taxonomy();
		$this->assigner = new EventTaxonomyAssigner();
		$this->result   = array(
			'applied' => array_fill_keys( array_keys( self::ACTIONS ), 0 ),
			'planned' => array_fill_keys( array_keys( self::ACTIONS ), 0 ),
			'listing' => array(),
			'failed'  => 0,
		);
		/** Each step accepts 'off', 'report', or 'apply'. Unknown values are off. */
		$this->modes = (array) apply_filters( 'datamachine_events_performer_maintenance_modes', array(
			'changed'   => 'off',
			'archive'   => 'off',
			'merge'     => 'off',
			'unused'    => 'off',
			'fragments' => 'off',
			'leaks'     => 'off',
		) );
	}

	private function mode( string $step ): string {
		$mode = $this->modes[ $step ] ?? 'off';
		return in_array( $mode, array( 'report', 'apply' ), true ) ? $mode : 'off';
	}

	public function active(): bool {
		return '' !== $this->taxonomy && ! TaxonomyHandler::shouldSkipTaxonomy( $this->taxonomy ) && class_exists( TermMerge::class ) && class_exists( TermMergeReferences::class )
			&& array_intersect( array( 'report', 'apply' ), array_map( $this->mode( ... ), array( 'changed', 'archive', 'merge', 'unused', 'fragments', 'leaks' ) ) );
	}

	public function totals(): array {
		return $this->result;
	}

	/** A relationship, even a transient one to a draft, restarts the waiting period. */
	public static function resetUnusedAge( int $object_id, int $tt_id, string $taxonomy ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WordPress action signature.
		if ( EventPerformers::isTaxonomy( $taxonomy ) ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy );
			if ( $term && metadata_exists( 'term', $term->term_id, self::UNUSED_SINCE ) ) {
				delete_term_meta( $term->term_id, self::UNUSED_SINCE );
			}
		}
	}

	public function changedEvent( int $event_id ): void {
		if ( 'off' !== $this->mode( 'changed' ) && ! isset( $this->visited[ $event_id ] ) ) {
			$this->visited[ $event_id ] = true;
			$this->repairEvent( $event_id, $this->mode( 'changed' ) );
		}
	}

	/** Null means keep the term; an empty array means remove a rejected placeholder. */
	private function replacement( WP_Term $term ): ?array {
		$name = TextNormalization::decode_entities( $term->name );
		// Sanitizing can reintroduce entity semicolons (e.g. <3 becomes &lt;3).
		$acts     = self::splitBilling( $name );
		$rejected = '' === trim( EventPerformers::normalizeName( sanitize_text_field( $name ), $this->taxonomy ) );
		if ( ( ! $acts && ! $rejected ) || $this->hasAlias( $term ) ) {
			return null;
		}
		return $rejected ? array() : $acts;
	}

	/** Only semicolons outside parentheses are safe in a stored individual name. */
	private static function splitBilling( string $name ): array {
		$parts = preg_split( '~(\((?:[^()]++|(?1))*\))(*SKIP)(*F)|;~u', $name );
		return is_array( $parts ) && count( $parts ) > 1 ? array_values( array_filter( array_map( 'trim', $parts ), static fn( string $part ): bool => '' !== $part ) ) : array();
	}

	private function hasAlias( WP_Term $term ): bool {
		return array() !== TermAliases::get( $this->taxonomy, $term->term_id ) || null !== TermAliases::find( $term->name, $this->taxonomy );
	}

	/** @param WP_Term|null $only For the archive, repair just the term whose relationships are being paged. */
	private function repairEvent( int $event_id, string $mode, ?WP_Term $only = null ): void {
		if ( Event_Post_Type::POST_TYPE !== get_post_type( $event_id ) || in_array( get_post_status( $event_id ), array( 'trash', 'auto-draft' ), true ) || EventOwnership::isHumanOwned( $event_id ) ) {
			return;
		}
		$existing = $this->assigner->orderedPerformerIds( $event_id )['ids'];
		$next     = array();
		$changes  = array();
		foreach ( $existing as $id ) {
			$term = null === $only ? get_term( $id, $this->taxonomy ) : ( $id === $only->term_id ? $only : null );
			if ( ! $term instanceof WP_Term ) {
				$next[] = $id;
				continue;
			}
			$acts = $this->replacement( $term );
			if ( null === $acts ) {
				$next[] = $id;
				continue;
			}
			$action = $acts ? 'billing_split' : 'placeholder_removed';
			if ( 'report' === $mode ) {
				$acts = array_map( 'sanitize_text_field', $acts );
				$this->record( $mode, $action, $term, array(
					'event_id'    => $event_id,
					'acts'        => $acts,
					'replacement' => implode( '; ', $acts ),
				) );
				continue;
			}
			$ids = $acts ? $this->resolveActs( $acts ) : array();
			if ( null === $ids || ( $acts && ! $ids ) || in_array( $id, $ids, true ) ) {
				++$this->result['failed'];
				$next[] = $id;
				continue;
			}
			$next      = array_merge( $next, $ids );
			$changes[] = array( $action, $term );
		}
		if ( ! $changes ) {
			return;
		}
		$next = array_values( array_unique( $next ) );
		// Add and verify replacements before dropping any existing relationship.
		$added = wp_set_object_terms( $event_id, array_values( array_diff( $next, $existing ) ), $this->taxonomy, true );
		if ( is_wp_error( $added ) || array_diff( $next, $this->assigner->orderedPerformerIds( $event_id )['ids'] ) ) {
			++$this->result['failed'];
			return;
		}
		$saved  = wp_set_object_terms( $event_id, $next, $this->taxonomy );
		$actual = $this->assigner->orderedPerformerIds( $event_id )['ids'];
		$tax    = get_taxonomy( $this->taxonomy );
		if ( is_wp_error( $saved ) || ( ! empty( $tax->sort ) ? $next !== $actual : count( $next ) !== count( $actual ) || array_diff( $next, $actual ) ) ) {
			wp_set_object_terms( $event_id, $existing, $this->taxonomy );
			++$this->result['failed'];
			return;
		}
		foreach ( $changes as list( $action, $term ) ) {
			$this->record( $mode, $action, $term );
		}
	}

	/** Resolve through the same per-act import path, never re-splitting names on commas or pipes. */
	private function resolveActs( array $acts ): ?array {
		return $this->resolveNormalizedActs( $this->normalizedActs( $acts ) );
	}

	private function normalizedActs( array $acts ): array {
		return array_values( array_filter( $this->assigner->normalizePerformers( $acts ), static fn( $act ): bool => '' !== trim( (string) $act ) ) );
	}

	private function resolveNormalizedActs( array $acts ): ?array {
		$ids = $this->assigner->resolvePerformerTerms( $acts );
		if ( is_wp_error( $ids ) ) {
			return null;
		}
		foreach ( $ids as &$id ) {
			// Numeric names are not converted into unrelated term IDs.
			if ( is_string( $id ) ) {
				$literal = get_term_by( 'name', $id, $this->taxonomy );
				$created = $literal ? array( 'term_id' => $literal->term_id ) : wp_insert_term( wp_slash( $id ), $this->taxonomy );
				if ( is_wp_error( $created ) ) {
					return null;
				}
				$id = (int) $created['term_id'];
			}
		}
		return $ids;
	}

	/** Continue the archive and orphan passes independently of the changed-event cursor. */
	public function sweep( array $progress, int $now, string $settled_before, float $deadline ): array {
		$archive = $this->mode( 'archive' );
		$merge   = $this->mode( 'merge' );
		$unused  = $this->mode( 'unused' );
		// A preview must not move the starting point of the later apply pass.
		$key = array( $this->taxonomy, $archive, $merge, $unused );
		if ( ( $progress['key'] ?? null ) !== $key ) {
			unset( $progress['archive'], $progress['unused'] );
			$progress['key'] = $key;
		}
		if ( 'off' !== $archive || 'off' !== $merge ) {
			$progress['archive'] = $this->scanArchive( $progress['archive'] ?? array( 0, 0 ), $archive, $merge, $settled_before, $deadline );
		}
		if ( 'off' !== $unused ) {
			$progress['unused'] = $this->scanUnused( $progress['unused'] ?? 0, $unused, $now, $deadline );
		}
		$fragment_key = array( $this->taxonomy, $this->mode( 'fragments' ) );
		if ( ( $progress['fragment_key'] ?? null ) !== $fragment_key ) {
			unset( $progress['fragments'] );
			$progress['fragment_key'] = $fragment_key;
		}
		if ( 'off' !== $fragment_key[1] ) {
			$progress['fragments'] = $this->scanPublished( $progress['fragments'] ?? 0, 'fragments', $this->limit( 'fragment_limit', 250 ), $settled_before, $deadline );
		}
		$leak_key = array( $this->taxonomy, $this->mode( 'leaks' ) );
		if ( ( $progress['leak_key'] ?? null ) !== $leak_key ) {
			unset( $progress['leaks'] );
			$progress['leak_key'] = $leak_key;
		}
		if ( 'off' !== $leak_key[1] && microtime( true ) < $deadline ) {
			$progress['leaks'] = $this->scanPublished( $progress['leaks'] ?? 0, 'leaks', min( 25000, $this->limit( 'leak_limit', 250 ) ), $settled_before, $deadline );
		}
		return $progress;
	}

	/** Walk existing events, including ones older than the daily change cursor. */
	private function scanPublished( int $cursor, string $step, int $limit, string $settled_before, float $deadline ): int {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded maintenance cursor.
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID > %d AND post_modified_gmt <= %s ORDER BY ID LIMIT %d",
				Event_Post_Type::POST_TYPE,
				$cursor,
				$settled_before,
				$limit
			)
		);
		if ( $wpdb->last_error ) {
			++$this->result['failed'];
			return $cursor;
		}
		$repair = new EventLineupRepair();
		$mode   = $this->mode( $step );
		if ( 'leaks' === $step ) {
			// Plan the whole bounded page before writing; a repair must not erase
			// evidence for another event on the same page.
			$plans = array();
			foreach ( $ids as $index => $id ) {
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				if ( $index > 0 && 0 === $index % EventScanCache::CHUNK ) {
					EventScanCache::flush();
				}
				$repair->forget_events();
				$rows = $repair->leaked_artists( (int) $id, $settled_before, $deadline );
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				$plans[ (int) $id ] = $rows;
			}
			$processed = 0;
			foreach ( $plans as $id => $rows ) {
				if ( microtime( true ) >= $deadline ) {
					return $cursor;
				}
				if ( 0 === $processed % EventScanCache::CHUNK ) {
					EventScanCache::flush();
				}
				++$processed;
				$cursor = $id;
				if ( $rows && 'apply' === $mode && ! $repair->apply_leak_repair( $id, $rows, $settled_before ) ) {
					++$this->result['failed'];
					continue;
				}
				foreach ( $rows as $row ) {
					$term = get_term( $row['artist_id'], $this->taxonomy );
					if ( $term instanceof WP_Term ) {
						$this->record( $mode, 'leak_removed', $term, array( 'event_id' => $id ) + $row );
					}
				}
			}
			return count( $plans ) === count( $ids ) && count( $ids ) < $limit ? 0 : $cursor;
		}
		foreach ( $ids as $index => $id ) {
			if ( microtime( true ) >= $deadline ) {
				return $cursor;
			}
			if ( $index > 0 && 0 === $index % EventScanCache::CHUNK ) {
				EventScanCache::flush();
				$repair->forget_events();
			}
			$cursor    = (int) $id;
			$fragments = $repair->billing_fragments( $cursor );
			if ( ! $fragments ) {
				continue;
			}
			if ( 'apply' === $mode && ! $repair->remove_artists( $cursor, $fragments, true ) ) {
				++$this->result['failed'];
				continue;
			}
			foreach ( $fragments as $fragment ) {
				$term = get_term( $fragment, $this->taxonomy );
				if ( $term instanceof WP_Term ) {
					$this->record( $mode, 'fragment_removed', $term, array( 'event_id' => $cursor ) );
				}
			}
		}
		return count( $ids ) < $limit ? 0 : $cursor;
	}

	private function scanArchive( array $cursor, string $archive, string $merge, string $settled_before, float $deadline ): array {
		$limit     = $this->limit( 'scan_limit', 5000 );
		$budget    = $this->limit( 'archive_limit', 100 );
		$merges    = $this->limit( 'merge_limit', 25 );
		$terms     = $this->termIds( $cursor[0] - ( $cursor[1] > 0 ? 1 : 0 ), $limit, false );
		$processed = 0;
		foreach ( $terms as $index => $id ) {
			if ( 0 === $index % EventScanCache::CHUNK ) {
				if ( $index > 0 ) {
					EventScanCache::flush();
				}
				_prime_term_caches( array_slice( $terms, (int) $index, EventScanCache::CHUNK ), false );
			}
			if ( microtime( true ) >= $deadline ) {
				return $cursor;
			}
			$term = get_term( $id, $this->taxonomy );
			if ( ! $term instanceof WP_Term ) {
				$cursor = array( $id, 0 );
				continue;
			}
			$acts = $this->replacement( $term );
			if ( null !== $acts && 'off' !== $archive ) {
				$after = $id === $cursor[0] ? $cursor[1] : 0;
				$rows  = $this->relationships( $term, $after, $budget + 1, $settled_before );
				if ( null === $rows ) {
					return $cursor;
				}
				foreach ( $rows as $event_id ) {
					if ( ! $budget || microtime( true ) >= $deadline ) {
						return $cursor;
					}
					++$processed;
					if ( 0 === $processed % EventScanCache::CHUNK ) {
						EventScanCache::flush();
					}
					--$budget;
					if ( ! isset( $this->visited[ $event_id ] ) || $archive !== $this->mode( 'changed' ) ) {
						$this->repairEvent( $event_id, $archive, $term );
					}
					$cursor = array( $id, $event_id );
				}
			}
			if ( $acts && 'off' !== $merge && array() === $this->relationships( $term, 0, 1 ) ) {
				if ( ! $merges ) {
					return $cursor;
				}
				--$merges;
				$this->retireBilling( $term, $acts, $merge );
			}
			$cursor = array( $id, 0 );
		}
		return count( $terms ) < $limit ? array( 0, 0 ) : $cursor;
	}

	private function retireBilling( WP_Term $term, array $acts, string $mode ): void {
		$normalized = $this->normalizedActs( $acts );
		$first      = $normalized[0] ?? '';
		if ( '' === $first ) {
			return;
		}
		$target = is_int( $first ) ? get_term( $first, $this->taxonomy ) : get_term_by( 'name', $first, $this->taxonomy );
		if ( ! $target instanceof WP_Term ) {
			if ( is_int( $first ) || $this->hasRetirementBlocker( $term ) ) {
				return;
			}
			if ( 'report' === $mode ) {
				$this->record( $mode, 'joined_merged', $term, array( 'target_name' => $first ) );
				return;
			}
			$ids    = $this->resolveNormalizedActs( array( $first ) );
			$target = $ids ? get_term( $ids[0], $this->taxonomy ) : null;
			if ( ! $target instanceof WP_Term ) {
				++$this->result['failed'];
				return;
			}
		}
		$plan = TermMerge::run( $this->taxonomy, array( $term->term_id ), $target->term_id );
		if ( is_wp_error( $plan ) || ! $plan['success'] || 0 !== ( $plan['sources'][0]['object_count'] ?? null ) ) {
			return;
		}
		if ( 'apply' === $mode ) {
			if ( array() !== $this->relationships( $term, 0, 1 ) || $this->hasAlias( $term ) ) {
				return;
			}
			// TermMerge can move relationships for normal merges. Refuse that here,
			// including relationships added while its blockers are being evaluated.
			$guard = function ( array $blockers, WP_Term $source ) use ( $term ): array {
				if ( $source->term_taxonomy_id === $term->term_taxonomy_id && array() !== $this->relationships( $source, 0, 1 ) ) {
					$blockers[] = array(
						'code'    => 'performer_in_use',
						'message' => 'The joined performer still has a relationship.',
					);
				}
				return $blockers;
			};
			add_filter( 'datamachine_term_merge_blockers', $guard, PHP_INT_MAX, 2 );
			try {
				$result = TermMerge::run( $this->taxonomy, array( $term->term_id ), $target->term_id, true );
			} finally {
				remove_filter( 'datamachine_term_merge_blockers', $guard, PHP_INT_MAX );
			}
			if ( is_wp_error( $result ) || empty( $result['sources'][0]['deleted'] ) ) {
				++$this->result['failed'];
				return;
			}
			// An empty first act can still be the destination of a live redirect.
			// Preserve it from later orphan pruning without adding a name alias.
			if ( ! update_term_meta( $target->term_id, self::REDIRECT_TARGET, 1 ) && ! get_term_meta( $target->term_id, self::REDIRECT_TARGET, true ) ) {
				++$this->result['failed'];
			}
			// Keep the redirect from TermMerge, but don't teach imports that the
			// entire bill means just the first act.
			if ( is_wp_error( TermAliases::remove( $this->taxonomy, $target->term_id, $term->name ) ) || ! $result['success'] ) {
				++$this->result['failed'];
			}
		}
		$this->record( $mode, 'joined_merged', $term, array(
			'target_id'   => $target->term_id,
			'target_name' => $target->name,
		) );
	}

	private function scanUnused( int $cursor, string $mode, int $now, float $deadline ): int {
		$limit = $this->limit( 'unused_limit', 100 );
		$ids   = $this->termIds( $cursor, $limit, true );
		foreach ( $ids as $index => $id ) {
			if ( microtime( true ) >= $deadline ) {
				return $cursor;
			}
			if ( $index > 0 && 0 === $index % EventScanCache::CHUNK ) {
				EventScanCache::flush();
			}
			$cursor = $id;
			$term   = get_term( $id, $this->taxonomy );
			if ( $term instanceof WP_Term ) {
				$this->checkUnused( $term, $mode, $now );
			}
		}
		return count( $ids ) < $limit ? 0 : $cursor;
	}

	private function checkUnused( WP_Term $term, string $mode, int $now ): void {
		$id   = $term->term_id;
		$meta = get_term_meta( $id );
		$seen = (int) ( $meta[ self::UNUSED_SINCE ][0] ?? 0 );
		unset( $meta[ self::UNUSED_SINCE ] );
		// Joined terms go through TermMerge (including its redirect), never deletion.
		if ( $meta || '' !== $term->description || self::splitBilling( TextNormalization::decode_entities( $term->name ) ) || $this->hasAlias( $term ) ) {
			return;
		}
		if ( $this->hasRetirementBlocker( $term ) || ( $seen > 0 && $now - $seen < self::GRACE ) ) {
			return;
		}
		$action = $seen > 0 ? 'unused_deleted' : 'unused_marked';
		if ( 'apply' === $mode ) {
			// A callback may have changed the term or restarted its grace period.
			$fresh      = get_term( $id, $this->taxonomy );
			$fresh_meta = get_term_meta( $id );
			if ( ! $fresh instanceof WP_Term || '' !== $fresh->description || $fresh->name !== $term->name
				|| array_diff_key( $fresh_meta, array( self::UNUSED_SINCE => true ) )
				|| (int) ( $fresh_meta[ self::UNUSED_SINCE ][0] ?? 0 ) !== $seen
				|| array() !== $this->relationships( $term, 0, 1 ) ) {
				return;
			}
			$saved = $seen > 0 ? wp_delete_term( $id, $this->taxonomy ) : add_term_meta( $id, self::UNUSED_SINCE, $now, true );
			if ( is_wp_error( $saved ) || ! $saved ) {
				++$this->result['failed'];
				return;
			}
		}
		$this->record( $mode, $action, $term );
	}

	private function hasRetirementBlocker( WP_Term $term ): bool {
		global $wpdb;
		$id = $term->term_id;
		if ( ( 'category' === $this->taxonomy && (int) get_option( 'default_category' ) === $id ) || (int) get_option( 'default_term_' . $this->taxonomy ) === $id ) {
			return true;
		}
		$children = get_terms( array(
			'taxonomy'   => $this->taxonomy,
			'parent'     => $id,
			'hide_empty' => false,
			'fields'     => 'ids',
			'number'     => 1,
		) );
		if ( array() !== $children || '' !== $wpdb->last_error || array() !== $this->relationships( $term, 0, 1 ) ) {
			return true;
		}
		$blockers = TermMergeReferences::blockers( $term );
		// No destination exists yet. Supply the source twice so existing typed
		// blocker callbacks can run; TermMerge checks again with the real target.
		return apply_filters( 'datamachine_term_merge_blockers', $blockers, $term, $term ) || $blockers;
	}

	/** Read actual relationships across all statuses (and even other object types) for destructive checks. */
	private function relationships( WP_Term $term, int $after, int $limit, ?string $settled_before = null ): ?array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify actual relationships, never published-term counts.
		$ids = null !== $settled_before ? $wpdb->get_col( $wpdb->prepare(
			'SELECT tr.object_id FROM %i tr INNER JOIN %i p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id = %d AND tr.object_id > %d AND p.post_type = %s AND p.post_status NOT IN (\'trash\', \'auto-draft\') AND p.post_modified_gmt <= %s ORDER BY tr.object_id LIMIT %d',
			$wpdb->term_relationships, $wpdb->posts, $term->term_taxonomy_id, $after, Event_Post_Type::POST_TYPE, $settled_before, $limit
		) ) : $wpdb->get_col( $wpdb->prepare(
			'SELECT object_id FROM %i WHERE term_taxonomy_id = %d AND object_id > %d ORDER BY object_id LIMIT %d',
			$wpdb->term_relationships, $term->term_taxonomy_id, $after, $limit
		) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return '' === $wpdb->last_error ? array_map( 'intval', $ids ) : null;
	}

	private function termIds( int $after, int $limit, bool $unused ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keyset pagination over terms, with an actual relationship check rather than a cached count.
		$ids = $unused ? $wpdb->get_col( $wpdb->prepare(
			'SELECT tt.term_id FROM %i tt WHERE tt.taxonomy = %s AND tt.term_id > %d AND NOT EXISTS (SELECT 1 FROM %i tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id) ORDER BY tt.term_id LIMIT %d',
			$wpdb->term_taxonomy, $this->taxonomy, $after, $wpdb->term_relationships, $limit
		) ) : $wpdb->get_col( $wpdb->prepare(
			'SELECT term_id FROM %i WHERE taxonomy = %s AND term_id > %d ORDER BY term_id LIMIT %d',
			$wpdb->term_taxonomy, $this->taxonomy, $after, $limit
		) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', $ids );
	}

	private function limit( string $name, int $fallback ): int {
		$limits = (array) apply_filters( 'datamachine_events_performer_maintenance_limits', array() );
		return max( 1, (int) ( $limits[ $name ] ?? $fallback ) );
	}

	private function record( string $mode, string $action, WP_Term $term, array $context = array() ): void {
		if ( 'apply' === $mode ) {
			++$this->result['applied'][ $action ];
			return;
		}
		++$this->result['planned'][ $action ];
		// Keep stored run history small. The full report is available in the log.
		$row = array(
			'action'    => $action,
			'term_id'   => $term->term_id,
			'term_name' => $term->name,
		) + $context;
		if ( count( $this->result['listing'] ) < 100 ) {
			$this->result['listing'][] = $row;
		}
		do_action( 'datamachine_log', 'info', 'Performer maintenance dry run.', $row );
	}
}
