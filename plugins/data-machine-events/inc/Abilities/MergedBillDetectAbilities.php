<?php
// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Universal.ControlStructures.DisallowLonelyIf.Found,Squiz.Operators.IncrementDecrementUsage.Found,PSR2.Files.EndFileNewline.TooMany -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reviewed legacy SQL identifiers and trusted renderer output; dynamic values remain prepared and fields escaped.
/**
 * Merged-Bill Detector Ability
 *
 * Scans upcoming events for the merged-bill duplicate pattern: the same show
 * scraped from multiple artist landing pages, producing one post per
 * headliner. Different titles mean title-based dedup never relates them.
 * The signal lives in the post body lineups, not the title.
 *
 * Hard preconditions before scoring:
 *   - Same venue_term_id
 *   - Same start_datetime to the minute
 *   - Different titles
 *   - Both posts publish status
 *   - start_datetime >= NOW (upcoming only)
 *
 * Scoring signals (per issue #256):
 *   - Matching canonical ticket identity +5
 *   - Mutual body-lineup mention      +5
 *   - Identical end_datetime          +2
 *   - Matching price                  +1
 *   - Matching source URL host        +1
 *
 * Pairs at or above the threshold (default 5 = mutual lineup mention minimum)
 * are queued as pending actions with kind
 * `merged_bill_resolve`. MergedBillReviewer starts one agent review per queued
 * pair, which records a verdict through the merged-bill-decide ability.
 *
 * @package DataMachineEvents\Abilities
 * @since   0.34.0
 */

namespace DataMachineEvents\Abilities;

use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use DataMachine\Core\Database\Migrations\LegacyPendingActionsMigration;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventPerformers;
use DataMachineEvents\Utilities\EventSourceUrl;
use function DataMachineEvents\Core\datamachine_extract_ticket_identity;
use function DataMachineEvents\Core\datamachine_unwrap_affiliate_url;
use const DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY;

defined( 'ABSPATH' ) || exit;

class MergedBillDetectAbilities {

	public const PENDING_ACTION_KIND = 'merged_bill_resolve';
	public const DEFAULT_THRESHOLD   = 5;
	public const DEFAULT_DAYS_AHEAD  = 90;
	public const DEFAULT_LIMIT       = 50;

	private static bool $registered = false;

	/**
	 * Stored outcomes by pair key, read once per scan.
	 *
	 * @var array<string, array<int, array{status: string, resolution: array}>>
	 */
	private array $outcomes = array();

	public function __construct() {
		if ( ! self::$registered ) {
			$this->registerAbility();
			self::$registered = true;
		}
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'data-machine-events/merged-bill-detect',
				array(
					'label'               => __( 'Detect merged-bill duplicate events', 'data-machine-events' ),
					'description'         => __( 'Scan upcoming events for same-venue + same-time + different-title pairs that share canonical ticket or lineup evidence. Queues high-confidence pairs to the pending-actions queue for agent resolution.', 'data-machine-events' ),
					'category'            => 'datamachine-events-events',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'days_ahead' => array(
								'type'        => 'integer',
								'description' => 'How many days ahead to scan. Default 90.',
							),
							'threshold'  => array(
								'type'        => 'integer',
								'description' => 'Minimum score to queue a pair. Default 5 (mutual lineup mention).',
							),
							'limit'      => array(
								'type'        => 'integer',
								'description' => 'Max pairs to queue this run. Default 50.',
							),
							'dry_run'    => array(
								'type'        => 'boolean',
								'description' => 'If true, return scored pairs without writing to pending_actions.',
							),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/**
	 * Execute the detector.
	 *
	 * @param array $input {
	 *     @type int  $days_ahead
	 *     @type int  $threshold
	 *     @type int  $limit
	 *     @type bool $dry_run
	 * }
	 * @return array {
	 *     @type int   $scanned_pairs       Count of pairs evaluated.
	 *     @type int   $queued              Pairs persisted to pending_actions.
	 *     @type int   $skipped_decided     Pairs skipped because already decided.
	 *     @type array $pairs               Per-pair details (always included; in dry_run nothing is persisted).
	 *     @type int   $threshold
	 *     @type bool  $dry_run
	 * }
	 */
	public function execute( array $input ): array|\WP_Error {
		$days_ahead = (int) ( $input['days_ahead'] ?? self::DEFAULT_DAYS_AHEAD );
		$threshold  = (int) ( $input['threshold'] ?? self::DEFAULT_THRESHOLD );
		$limit      = (int) ( $input['limit'] ?? self::DEFAULT_LIMIT );
		$dry_run    = (bool) ( $input['dry_run'] ?? false );

		if ( $days_ahead <= 0 ) {
			$days_ahead = self::DEFAULT_DAYS_AHEAD;
		}
		if ( $limit <= 0 ) {
			$limit = self::DEFAULT_LIMIT;
		}

		// Until every earlier verdict is in the store, a decided pair would look new.
		if ( ! ( new LegacyPendingActionsMigration() )->isComplete() ) {
			return new \WP_Error( 'approvals_not_migrated', 'Earlier merged-bill decisions are still being migrated. Try again once the Data Machine migrations are complete.', array( 'status' => 503 ) );
		}

		$this->loadOutcomes();
		$groups = $this->findCandidateGroups( $days_ahead );

		$pairs           = array();
		$queued          = 0;
		$skipped_decided = 0;

		foreach ( $groups as $group ) {
			$rows  = $group['rows'];
			$count = count( $rows );

			// Pairwise within each (venue, start_datetime) group.
			for ( $i = 0; $i < $count; $i++ ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					$a = $rows[ $i ];
					$b = $rows[ $j ];

					// Must have different titles (same titles aren't a
					// merged-bill — those are caught by clean-duplicates).
					if ( mb_strtolower( trim( $a['title'] ) ) === mb_strtolower( trim( $b['title'] ) ) ) {
						continue;
					}

					$pair_key = $this->buildPairKey( (int) $a['post_id'], (int) $b['post_id'] );

					if ( $this->isAlreadyDecided( $pair_key, (int) $a['post_id'], (int) $b['post_id'] ) ) {
						++$skipped_decided;
						continue;
					}

					$score_info = $this->scorePair( $a, $b );
					$pair       = array(
						'pair_key'       => $pair_key,
						'post_a_id'      => (int) $a['post_id'],
						'post_a_title'   => $a['title'],
						'post_b_id'      => (int) $b['post_id'],
						'post_b_title'   => $b['title'],
						'venue_term_id'  => (int) $a['venue_term_id'],
						'start_datetime' => $a['start_datetime'],
						'score'          => $score_info['score'],
						'signals'        => $score_info['signals'],
					);

					$pairs[] = $pair;

					if ( $score_info['score'] >= $threshold && ! $dry_run && $queued < $limit ) {
						if ( $this->queuePair( $pair ) ) {
							++$queued;
						}
					}
				}
			}
		}

		// Sort by score desc for readability.
		usort(
			$pairs,
			static function ( $left, $right ) {
				return $right['score'] <=> $left['score'];
			}
		);

		return array(
			'scanned_pairs'   => count( $pairs ),
			'queued'          => $queued,
			'skipped_decided' => $skipped_decided,
			'threshold'       => $threshold,
			'dry_run'         => $dry_run,
			'pairs'           => $pairs,
		);
	}

	/**
	 * Find candidate groups: events that share (venue_term_id, start_datetime)
	 * and are upcoming + published.
	 *
	 * Returns one group per (venue, start_datetime) tuple where 2+ posts
	 * exist. Each group has the minimal fields needed for pairwise scoring;
	 * the heavier per-post content (body, price, source) is loaded lazily
	 * inside scorePair() only for the pair being evaluated.
	 *
	 * @return array<int, array{key: string, rows: array<int, array<string, mixed>>}>
	 */
	private function findCandidateGroups( int $days_ahead ): array {
		global $wpdb;

		$dates_table = EventDatesTable::table_name();
		$tt          = $wpdb->term_relationships;
		$tx          = $wpdb->term_taxonomy;

		$now_mysql  = current_time( 'mysql' );
		$horizon_ts = strtotime( $now_mysql . ' +' . $days_ahead . ' days' );
		$horizon    = false !== $horizon_ts ? gmdate( 'Y-m-d H:i:s', $horizon_ts ) : '';

		// Pull all candidate rows: upcoming published events with a venue
		// term resolved.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Both table names are generated by internal table helpers; all values remain prepared.
		$sql = $wpdb->prepare(
			"SELECT
				ed.post_id            AS post_id,
				ed.start_datetime     AS start_datetime,
				ed.end_datetime       AS end_datetime,
				p.post_title          AS title,
				tt.term_id            AS venue_term_id
			FROM {$dates_table} ed
			INNER JOIN {$wpdb->posts} p ON p.ID = ed.post_id
			INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
			WHERE ed.post_status = %s
				AND p.post_type = %s
				AND ed.start_datetime >= %s
				AND ed.start_datetime <= %s
			ORDER BY tt.term_id ASC, ed.start_datetime ASC, ed.post_id ASC",
			'venue',
			'publish',
			Event_Post_Type::POST_TYPE,
			$now_mysql,
			$horizon
		);

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $rows ) ) {
			return array();
		}

		$buckets = array();
		foreach ( $rows as $row ) {
			$key               = $row['venue_term_id'] . '|' . $row['start_datetime'];
			$buckets[ $key ][] = $row;
		}

		$groups = array();
		foreach ( $buckets as $key => $bucket ) {
			if ( count( $bucket ) < 2 ) {
				continue;
			}
			$groups[] = array(
				'key'  => $key,
				'rows' => $bucket,
			);
		}

		return $groups;
	}

	/**
	 * Score a pair according to the issue #256 signal table.
	 *
	 * @return array{score: int, signals: array<string, bool>}
	 */
	private function scorePair( array $a, array $b ): array {
		$signals = array(
			'matching_ticket_identity' => false,
			'mutual_lineup_mention'    => false,
			'identical_end'            => false,
			'matching_price'           => false,
			'matching_source_host'     => false,
		);

		$detail_a = $this->loadEventDetail( (int) $a['post_id'] );
		$detail_b = $this->loadEventDetail( (int) $b['post_id'] );

		// Matching canonical ticket identity (+5). Stable provider IDs remain
		// authoritative when affiliate wrappers or lineup-derived slugs drift.
		if ( $this->ticketIdentitiesMatch( $detail_a['ticket_url'], $detail_b['ticket_url'] ) ) {
			$signals['matching_ticket_identity'] = true;
		}

		// Mutual lineup mention (+5).
		$mutual = $this->hasMutualLineupMention(
			$a['title'],
			$detail_a['performer'],
			$detail_a['body_text'],
			$b['title'],
			$detail_b['performer'],
			$detail_b['body_text']
		);
		if ( $mutual ) {
			$signals['mutual_lineup_mention'] = true;
		}

		// Identical end_datetime (+2).
		$end_a = (string) ( $a['end_datetime'] ?? '' );
		$end_b = (string) ( $b['end_datetime'] ?? '' );
		if ( '' !== $end_a && '' !== $end_b && $end_a === $end_b ) {
			$signals['identical_end'] = true;
		}

		// Matching price (+1).
		if ( $this->pricesMatch( $detail_a['price'], $detail_b['price'] ) ) {
			$signals['matching_price'] = true;
		}

		// Matching source URL host (+1).
		if ( $this->sourceHostsMatch( $detail_a['source_url'], $detail_b['source_url'] ) ) {
			$signals['matching_source_host'] = true;
		}

		$score = 0;
		if ( $signals['matching_ticket_identity'] ) {
			$score += 5;
		}
		if ( $signals['mutual_lineup_mention'] ) {
			$score += 5;
		}
		if ( $signals['identical_end'] ) {
			$score += 2;
		}
		if ( $signals['matching_price'] ) {
			$score += 1;
		}
		if ( $signals['matching_source_host'] ) {
			$score += 1;
		}

		return array(
			'score'   => $score,
			'signals' => $signals,
		);
	}

	/**
	 * Compare stable provider ticket identities after unwrapping affiliates.
	 */
	public function ticketIdentitiesMatch( string $url_a, string $url_b ): bool {
		$identity_a = datamachine_extract_ticket_identity( $url_a );
		$identity_b = datamachine_extract_ticket_identity( $url_b );

		return '' !== $identity_a && '' !== $identity_b && $identity_a === $identity_b;
	}

	/**
	 * Detect mutual lineup mention.
	 *
	 * For each direction: does the other post's title or performer field
	 * appear as a whole-word substring inside this post's body text?
	 *
	 * Returns true only when BOTH directions hold — that is the "mutual"
	 * part. One-sided mentions are noisy (record-release shows often
	 * reference the headliner of another bill without sharing it).
	 */
	public function hasMutualLineupMention(
		string $title_a,
		string $performer_a,
		string $body_a,
		string $title_b,
		string $performer_b,
		string $body_b
	): bool {
		$a_in_b = $this->bodyMentionsArtist( $body_b, $title_a ) || $this->bodyMentionsArtist( $body_b, $performer_a );
		$b_in_a = $this->bodyMentionsArtist( $body_a, $title_b ) || $this->bodyMentionsArtist( $body_a, $performer_b );

		return $a_in_b && $b_in_a;
	}

	/**
	 * Check whether $body mentions $artist as a meaningful substring.
	 *
	 * Normalizes whitespace and case, and ignores artist strings that are
	 * too short to be discriminative (e.g. "Boy", "Jay"). Whole-word match
	 * with a 3-character minimum.
	 */
	private function bodyMentionsArtist( string $body, string $artist ): bool {
		$artist = trim( $artist );
		if ( '' === $artist || strlen( $artist ) < 3 ) {
			return false;
		}

		$body_norm   = $this->normalizeForMatch( $body );
		$artist_norm = $this->normalizeForMatch( $artist );

		if ( '' === $body_norm || '' === $artist_norm ) {
			return false;
		}

		$pattern = '/\b' . preg_quote( $artist_norm, '/' ) . '\b/u';
		return 1 === preg_match( $pattern, $body_norm );
	}

	private function normalizeForMatch( string $value ): string {
		$value = wp_strip_all_tags( $value );
		// Collapse whitespace.
		$value = preg_replace( '/\s+/u', ' ', $value ) ?? $value;
		return mb_strtolower( trim( $value ) );
	}

	private function pricesMatch( string $a, string $b ): bool {
		$a_n = $this->normalizePrice( $a );
		$b_n = $this->normalizePrice( $b );
		if ( '' === $a_n || '' === $b_n ) {
			return false;
		}
		return $a_n === $b_n;
	}

	private function normalizePrice( string $price ): string {
		$price = trim( mb_strtolower( $price ) );
		$price = preg_replace( '/\s+/u', '', $price ) ?? $price;
		// Drop currency symbols and dollar sign decoration; keep digits/dots/dashes.
		$price = preg_replace( '/[^\d\.\-]/u', '', $price ) ?? '';
		return $price;
	}

	private function sourceHostsMatch( string $url_a, string $url_b ): bool {
		$host_a = $this->extractHost( $url_a );
		$host_b = $this->extractHost( $url_b );
		if ( '' === $host_a || '' === $host_b ) {
			return false;
		}
		return $host_a === $host_b;
	}

	private function extractHost( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$parsed = wp_parse_url( $url );
		$host   = $parsed['host'] ?? '';
		return mb_strtolower( ltrim( $host, 'www.' ) );
	}

	/**
	 * Load the per-post detail needed for scoring (body, performer, price, URLs).
	 *
	 * Public so the decide ability can reuse it: the
	 * decide step can use the same extraction logic without duplicating it.
	 *
	 * @return array{body_text: string, performer: string, price: string, ticket_url: string, source_url: string}
	 */
	public function loadEventDetail( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array(
				'body_text'  => '',
				'performer'  => '',
				'price'      => '',
				'ticket_url' => '',
				'source_url' => '',
			);
		}

		$body_text = '';
		$performer = '';
		$price     = '';

		$blocks = parse_blocks( $post->post_content );
		foreach ( $blocks as $block ) {
			if ( Event_Post_Type::EVENT_DETAILS_BLOCK_NAME === $block['blockName'] ) {
				$attrs     = $block['attrs'];
				$performer = (string) ( $attrs['performer'] ?? '' );
				$price     = (string) ( $attrs['price'] ?? '' );

				if ( ! empty( $block['innerBlocks'] ) ) {
					$parts = array();
					foreach ( $block['innerBlocks'] as $inner ) {
						if ( ! empty( $inner['innerHTML'] ) ) {
							$parts[] = wp_strip_all_tags( $inner['innerHTML'] );
						}
					}
					$body_text = trim( implode( ' ', $parts ) );
				}
				break;
			}
		}

		// Fall back to full post_content text if we didn't find a paragraph body.
		if ( '' === $body_text ) {
			$body_text = wp_strip_all_tags( $post->post_content );
		}

		return array(
			'body_text'  => $body_text,
			'performer'  => $performer,
			'price'      => $price,
			'ticket_url' => (string) get_post_meta( $post_id, EVENT_TICKET_URL_META_KEY, true ),
			'source_url' => (string) get_post_meta( $post_id, EventSourceUrl::META_KEY, true ),
		);
	}

	/**
	 * Build a stable pair key from two post IDs (order-independent).
	 *
	 * Used both as the pending-action context key and as a dedupe key when
	 * checking whether a pair has already been decided.
	 */
	public function buildPairKey( int $id_a, int $id_b ): string {
		$lo = min( $id_a, $id_b );
		$hi = max( $id_a, $id_b );
		return 'mb_pair_' . $lo . '_' . $hi;
	}

	/**
	 * Evidence, read from the live posts, that both posts are the same show.
	 *
	 * @return array{same_venue_and_time: bool, matching_ticket_identity: bool, mutual_lineup_mention: bool, separately_ticketed: bool, same_show: bool}
	 */
	public function mergeEvidence( int $post_a_id, int $post_b_id ): array {
		$detail_a = $this->loadEventDetail( $post_a_id );
		$detail_b = $this->loadEventDetail( $post_b_id );
		$start_a  = $this->startDatetime( $post_a_id );
		$venues_a = $this->venueIds( $post_a_id );

		$same_slot = '' !== $start_a
			&& $start_a === $this->startDatetime( $post_b_id )
			&& array() !== array_intersect( $venues_a, $this->venueIds( $post_b_id ) );

		$ticket_a    = $this->specificTicket( $detail_a['ticket_url'] );
		$ticket_b    = $this->specificTicket( $detail_b['ticket_url'] );
		$has_tickets = '' !== $ticket_a['identity'] && '' !== $ticket_b['identity'];
		$same_ticket = $has_tickets && $ticket_a['identity'] === $ticket_b['identity'];

		// Two different event pages on one ticket seller are two shows on sale.
		$separately_ticketed = $has_tickets && ! $same_ticket && $ticket_a['host'] === $ticket_b['host'];

		$mutual = $this->hasMutualLineupMention(
			$this->rawTitle( $post_a_id ),
			$detail_a['performer'],
			$detail_a['body_text'],
			$this->rawTitle( $post_b_id ),
			$detail_b['performer'],
			$detail_b['body_text']
		);

		return array(
			'same_venue_and_time'      => $same_slot,
			'matching_ticket_identity' => $same_ticket,
			'mutual_lineup_mention'    => $mutual,
			'separately_ticketed'      => $separately_ticketed,
			'same_show'                => $same_slot && ! $separately_ticketed && ( $same_ticket || $mutual ),
		);
	}

	/**
	 * Fingerprint of the facts a verdict rests on: titles, dates, venue,
	 * ticket URLs and performers. Independent of post order.
	 */
	public function pairFingerprint( int $post_a_id, int $post_b_id ): string {
		$facts = array();
		foreach ( array( min( $post_a_id, $post_b_id ), max( $post_a_id, $post_b_id ) ) as $post_id ) {
			$dates    = (array) EventDatesTable::get( $post_id );
			$detail   = $this->loadEventDetail( $post_id );
			$venues   = $this->venueIds( $post_id );
			$taxonomy = EventPerformers::taxonomy();
			$terms    = '' === $taxonomy ? array() : wp_get_post_terms( $post_id, $taxonomy, array( 'fields' => 'names' ) );
			$terms    = is_wp_error( $terms ) ? array() : array_map( array( $this, 'normalizeForMatch' ), $terms );
			$identity = datamachine_extract_ticket_identity( $detail['ticket_url'] );
			sort( $venues );
			sort( $terms );

			$facts[] = array(
				'id'         => $post_id,
				'title'      => $this->normalizeForMatch( $this->rawTitle( $post_id ) ),
				'start'      => (string) ( $dates['start_datetime'] ?? '' ),
				'end'        => (string) ( $dates['end_datetime'] ?? '' ),
				'venues'     => $venues,
				// The identity ignores tracking parameters and affiliate wrappers.
				'ticket'     => '' !== $identity ? $identity : $detail['ticket_url'],
				'performer'  => $this->normalizeForMatch( $detail['performer'] ),
				'performers' => $terms,
			);
		}

		return hash( 'sha256', (string) wp_json_encode( $facts ) );
	}

	/** Stored title. Display filters would turn apostrophes into entities. */
	private function rawTitle( int $post_id ): string {
		$post = get_post( $post_id );
		return $post ? $post->post_title : '';
	}

	/** Start datetime from the event dates table, or ''. */
	private function startDatetime( int $post_id ): string {
		$dates = (array) EventDatesTable::get( $post_id );
		return (string) ( $dates['start_datetime'] ?? '' );
	}

	/** @return int[] Venue term IDs. */
	private function venueIds( int $post_id ): array {
		$ids = wp_get_post_terms( $post_id, 'venue', array( 'fields' => 'ids' ) );
		return is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
	}

	/**
	 * Ticket identity and seller host for a URL that names one event.
	 *
	 * A bare site address or a general listings page identifies a seller, not a
	 * show, so it is no evidence.
	 *
	 * @return array{identity: string, host: string}
	 */
	private function specificTicket( string $url ): array {
		$parsed  = '' === $url ? false : wp_parse_url( datamachine_unwrap_affiliate_url( $url ) );
		$path    = is_array( $parsed ) ? trim( (string) ( $parsed['path'] ?? '' ), '/' ) : '';
		$query   = is_array( $parsed ) ? (string) ( $parsed['query'] ?? '' ) : '';
		$listing = 1 === preg_match( '#^(?:(?:events?|calendar|shows?|tickets?|schedule|upcoming)(?:/|$))*$#i', $path );
		if ( ! is_array( $parsed ) || ( $listing && '' === $query ) ) {
			return array(
				'identity' => '',
				'host'     => '',
			);
		}

		return array(
			// http/https and www variants are the same page.
			'identity' => (string) preg_replace( '#^https?://(?:www\.)?#i', '', datamachine_extract_ticket_identity( $url ) ),
			'host'     => (string) preg_replace( '/^www\./', '', strtolower( (string) ( $parsed['host'] ?? '' ) ) ),
		);
	}

	/**
	 * Is this pair already queued, or decided on the facts it has now?
	 *
	 *   - pending: queued, waiting for or under review.
	 *   - accepted / rejected / deleted: decided once, final. An uncertain
	 *     verdict is final only while the pair's fingerprint is unchanged.
	 *   - expired, or closed as stale: no verdict, so it may be queued again.
	 */
	private function isAlreadyDecided( string $pair_key, int $post_a_id, int $post_b_id ): bool {
		foreach ( $this->outcomes[ $pair_key ] ?? array() as $row ) {
			if ( 'expired' === $row['status'] ) {
				continue;
			}

			$resolution = $row['resolution'];
			$verdict    = $resolution['verdict'] ?? '';

			// Closed because a post was unpublished. Older rows are expired instead.
			if ( MergedBillDecideAbilities::OUTCOME_STALE === $verdict ) {
				continue;
			}

			if ( MergedBillDecideAbilities::VERDICT_UNCERTAIN === $verdict ) {
				if ( ( $resolution['fingerprint'] ?? '' ) === $this->pairFingerprint( $post_a_id, $post_b_id ) ) {
					return true;
				}
				continue;
			}

			// A rejected merge is an older failed attempt, not a verdict.
			if ( 'rejected' === $row['status'] && MergedBillDecideAbilities::VERDICT_MERGE === $verdict ) {
				continue;
			}

			return true;
		}

		return false;
	}

	/** Read what is stored about every pair. */
	private function loadOutcomes(): void {
		$this->outcomes = array();
		foreach ( self::storedActions() as $action ) {
			$pair_key = (string) ( ( (array) $action->get_apply_input() )['pair_key'] ?? '' );
			if ( '' !== $pair_key ) {
				$this->outcomes[ $pair_key ][] = array(
					'status'     => $action->get_status(),
					'resolution' => $action->get_resolution_metadata(),
				);
			}
		}
	}

	/**
	 * Every stored merged-bill action, newest first.
	 *
	 * @param string $status Only this status. '' for all.
	 * @return iterable<WP_Agent_Pending_Action>
	 */
	public static function storedActions( string $status = '' ): iterable {
		$store   = PendingActionHelper::store();
		$filters = array(
			'kind'   => self::PENDING_ACTION_KIND,
			'limit'  => 200,
			'offset' => 0,
		);
		if ( '' !== $status ) {
			$filters['status'] = $status;
		}

		do {
			$actions = null === $store ? array() : array_values( $store->list( $filters ) );
			foreach ( $actions as $action ) {
				yield $action;
			}
			$filters['offset'] += 200;
			$found              = count( $actions );
		} while ( 200 === $found );
	}

	/**
	 * Queue a candidate pair as a pending action.
	 */
	private function queuePair( array $pair ): bool {
		$action_id = PendingActionHelper::generate_id();

		$summary = sprintf(
			'Merged-bill candidate: posts %d + %d at venue term %d on %s (score %d).',
			$pair['post_a_id'],
			$pair['post_b_id'],
			$pair['venue_term_id'],
			$pair['start_datetime'],
			$pair['score']
		);

		// A pair stays reviewable until its show starts.
		$starts_at = (int) get_gmt_from_date( $pair['start_datetime'], 'U' );

		$staged = PendingActionHelper::stage( array(
			'action_id'    => $action_id,
			'kind'         => self::PENDING_ACTION_KIND,
			'expires_at'   => max( $starts_at, time() + HOUR_IN_SECONDS ),
			'summary'      => $summary,
			'preview_data' => array(
				'post_a_id'      => $pair['post_a_id'],
				'post_a_title'   => $pair['post_a_title'],
				'post_b_id'      => $pair['post_b_id'],
				'post_b_title'   => $pair['post_b_title'],
				'venue_term_id'  => $pair['venue_term_id'],
				'start_datetime' => $pair['start_datetime'],
				'score'          => $pair['score'],
				'signals'        => $pair['signals'],
			),
			'apply_input'  => array(
				'pair_id'   => $action_id,
				'pair_key'  => $pair['pair_key'],
				'post_a_id' => $pair['post_a_id'],
				'post_b_id' => $pair['post_b_id'],
			),
			'context'      => array(
				'pair_key'   => $pair['pair_key'],
				'source'     => 'merged_bill_detector',
				'venue_term' => $pair['venue_term_id'],
			),
		) );
		if ( true !== ( $staged['staged'] ?? false ) ) {
			return false;
		}

		$this->outcomes[ $pair['pair_key'] ][] = array(
			'status'     => 'pending',
			'resolution' => array(),
		);

		return true;
	}
}
