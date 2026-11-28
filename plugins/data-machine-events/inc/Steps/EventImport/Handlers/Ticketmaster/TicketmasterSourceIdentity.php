<?php
/**
 * Cross-flow Ticketmaster source identity lifecycle.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster;

use DataMachine\Core\Database\TrackedItems\TrackedItems;
use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Core\VenueSourceAliases;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates stable source revisions and atomic claims across city flows.
 */
class TicketmasterSourceIdentity {

	public const CLAIM_SCOPE     = 'event_import:ticketmaster';
	public const TRACK_NAMESPACE = 'event_import:ticketmaster';
	public const CLAIM_TTL       = 3 * DAY_IN_SECONDS;

	private const NON_CONTENT_FIELDS = array( VenueSourceAliases::EVENT_FIELD, 'source_url' );

	/**
	 * Static lifecycle service.
	 */
	private function __construct() {
	}

	/**
	 * Build a revision from the mapped fields that EventUpsert can persist.
	 *
	 * Ignore routing and attribution metadata (#878, #4092). The canonical
	 * venue fields and ticketUrl still contribute to the revision.
	 *
	 * @param array $event Standardized event data.
	 * @return string Source revision hash.
	 */
	public static function revision( array $event ): string {
		foreach ( self::NON_CONTENT_FIELDS as $field ) {
			unset( $event[ $field ] );
		}

		return self::hashEvent( $event );
	}

	/**
	 * Transitional #4092 compatibility: match rows tracked with source_url
	 * still in the event. Preserve the original field order and exclusions.
	 *
	 * @param array $event Standardized event data.
	 * @return string Legacy source revision hash.
	 */
	public static function legacyRevision( array $event ): string {
		unset( $event[ VenueSourceAliases::EVENT_FIELD ] );

		return self::hashEvent( $event );
	}

	/**
	 * Hash mapped fields in their existing order.
	 *
	 * @param array $event Revision input fields.
	 * @return string Source revision hash.
	 */
	private static function hashEvent( array $event ): string {
		return hash( 'sha256', (string) wp_json_encode( $event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Check whether the current revision should remain suppressed.
	 *
	 * The generic reprocess filter remains authoritative, using one stable scope
	 * shared by every Ticketmaster city flow.
	 *
	 * @param string           $item_id         Ticketmaster source item ID.
	 * @param string           $revision        Current content revision.
	 * @param ExecutionContext $context         Fetch execution context.
	 * @param string           $legacy_revision Transitional revision including source_url (#4092).
	 * @return bool Whether the revision should be skipped.
	 */
	public static function shouldSkip( string $item_id, string $revision, ExecutionContext $context, string $legacy_revision ): bool {
		if ( $context->isDirect() || $context->isStandalone() ) {
			return false;
		}

		$tracked         = ( new TrackedItems() )->get( self::TRACK_NAMESPACE, $item_id );
		$stored_revision = (string) ( $tracked['source_revision'] ?? '' );
		$skip            = is_array( $tracked )
			&& TrackedItems::STATE_GENERATED === ( $tracked['state'] ?? '' )
			&& ( hash_equals( $stored_revision, $revision ) || hash_equals( $stored_revision, $legacy_revision ) );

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
