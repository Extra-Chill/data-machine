<?php
/**
 * Cross-flow Ticketmaster source identity lifecycle.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster;

use DataMachine\Core\Database\TrackedItems\TrackedItems;
use DataMachine\Core\ExecutionContext;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates stable source revisions and atomic claims across city flows.
 */
class TicketmasterSourceIdentity {

	public const CLAIM_SCOPE     = 'event_import:ticketmaster';
	public const TRACK_NAMESPACE = 'event_import:ticketmaster';
	public const CLAIM_TTL       = 3 * DAY_IN_SECONDS;

	/**
	 * Revision input: hashed name => mapped event key, in hash order.
	 *
	 * The hashed names and their order are frozen, because every stored revision
	 * depends on them. When a payload key is renamed, change only the value on
	 * the right. Adding, removing, renaming or reordering a hashed name
	 * re-imports every tracked event unless legacyRevisions() also learns the
	 * outgoing shape. A field absent from the event is left out of the hash.
	 *
	 * Left out on purpose: the source venue identity (#878) and source_url
	 * (#4092) are routing and attribution metadata, not content.
	 */
	private const REVISION_FIELDS = array(
		'title'             => 'title',
		'startDate'         => 'startDate',
		'endDate'           => 'endDate',
		'startTime'         => 'startTime',
		'endTime'           => 'endTime',
		'venue'             => 'venue',
		'performers'        => 'performers',
		'organizer'         => 'organizer',
		'price'             => 'price',
		'ticketUrl'         => 'ticketUrl',
		'description'       => 'description',
		'venueAddress'      => 'venueAddress',
		'venueCity'         => 'venueCity',
		'venueState'        => 'venueState',
		'venueZip'          => 'venueZip',
		'venueCountry'      => 'venueCountry',
		'venuePhone'        => 'venuePhone',
		'venueWebsite'      => 'venueWebsite',
		'venueCoordinates'  => 'venueCoordinates',
		'venueTimezone'     => 'venueTimezone',
		// Only cancelled, postponed and rescheduled events.
		'eventStatus'       => 'eventStatus',
		// Only events whose venue was rewritten by VenueSourceAliases.
		'venueTicketingUrl' => 'venueTicketingUrl',
		'venueCapacity'     => 'venueCapacity',
	);

	/**
	 * Hash order of the superseded shapes, by hashed name. Frozen.
	 *
	 * Before #4514 `artist` stood where `performers` stands now, and `lineup`
	 * followed the mapped fields. Before #4092 `source_url` was hashed too.
	 */
	private const LEGACY_FIELD_ORDER = array(
		'title',
		'startDate',
		'endDate',
		'startTime',
		'endTime',
		'venue',
		'artist',
		'performers',
		'organizer',
		'price',
		'ticketUrl',
		'source_url',
		'description',
		'venueAddress',
		'venueCity',
		'venueState',
		'venueZip',
		'venueCountry',
		'venuePhone',
		'venueWebsite',
		'venueCoordinates',
		'venueTimezone',
		'eventStatus',
		'lineup',
		'venueTicketingUrl',
		'venueCapacity',
	);

	/**
	 * Static lifecycle service.
	 */
	private function __construct() {
	}

	/**
	 * Build a revision from the mapped fields that EventUpsert can persist.
	 *
	 * @param array $event Standardized event data.
	 * @return string Source revision hash.
	 */
	public static function revision( array $event ): string {
		return self::hashContent( self::revisionContent( $event ) );
	}

	/**
	 * Revisions that earlier releases stored for this same event content.
	 *
	 * Rows keep the hash of the release that wrote them, so an unchanged event
	 * must match any of these shapes:
	 * - before #4514: `artist` (first performer or '') plus `lineup` for bills
	 *   with more than one act;
	 * - before #4092: either shape with `source_url` included.
	 *
	 * @param array $event Standardized event data.
	 * @return string[] Accepted legacy revision hashes.
	 */
	public static function legacyRevisions( array $event ): array {
		$content    = self::revisionContent( $event );
		$performers = (array) ( $content['performers'] ?? array() );

		$artist_content = $content;
		unset( $artist_content['performers'] );
		$artist_content['artist'] = $performers[0] ?? '';
		if ( count( $performers ) > 1 ) {
			$artist_content['lineup'] = $performers;
		}

		$source_url = array( 'source_url' => $event['source_url'] ?? '' );

		return array(
			self::hashContent( self::legacyOrder( $artist_content ) ),
			self::hashContent( self::legacyOrder( $artist_content + $source_url ) ),
			self::hashContent( self::legacyOrder( $content + $source_url ) ),
		);
	}

	/**
	 * Select the revision fields from an event, keyed by hashed name.
	 *
	 * @param array $event Standardized event data.
	 * @return array Revision input in hash order.
	 */
	private static function revisionContent( array $event ): array {
		$content = array();
		foreach ( self::REVISION_FIELDS as $name => $event_key ) {
			if ( array_key_exists( $event_key, $event ) ) {
				$content[ $name ] = $event[ $event_key ];
			}
		}

		return $content;
	}

	/**
	 * Put legacy revision input into its original hash order.
	 *
	 * @param array $content Revision input keyed by hashed name.
	 * @return array Ordered revision input.
	 */
	private static function legacyOrder( array $content ): array {
		return array_merge( array_intersect_key( array_flip( self::LEGACY_FIELD_ORDER ), $content ), $content );
	}

	/**
	 * Hash revision input in its given order.
	 *
	 * @param array $content Revision input keyed by hashed name.
	 * @return string Source revision hash.
	 */
	private static function hashContent( array $content ): string {
		return hash( 'sha256', (string) wp_json_encode( $content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Check whether the current revision should remain suppressed.
	 *
	 * The generic reprocess filter remains authoritative, using one stable scope
	 * shared by every Ticketmaster city flow.
	 *
	 * @param string           $item_id          Ticketmaster source item ID.
	 * @param string           $revision         Current content revision.
	 * @param ExecutionContext $context          Fetch execution context.
	 * @param string[]         $legacy_revisions Revisions earlier releases stored for the same content.
	 * @return bool Whether the revision should be skipped.
	 */
	public static function shouldSkip( string $item_id, string $revision, ExecutionContext $context, array $legacy_revisions ): bool {
		if ( $context->isDirect() || $context->isStandalone() ) {
			return false;
		}

		$tracked         = ( new TrackedItems() )->get( self::TRACK_NAMESPACE, $item_id );
		$stored_revision = (string) ( $tracked['source_revision'] ?? '' );
		$skip            = is_array( $tracked )
			&& TrackedItems::STATE_GENERATED === ( $tracked['state'] ?? '' )
			&& in_array( $stored_revision, array_merge( array( $revision ), $legacy_revisions ), true );

		return (bool) apply_filters(
			'datamachine_should_reprocess_item',
			$skip,
			array(
				'flow_step_id'    => self::CLAIM_SCOPE,
				'source_type'     => 'ticketmaster',
				'item_identifier' => $item_id,
				'job_id'          => (int) $context->getJobId(),
				'source_revision' => $revision,
			)
		);
	}
}
