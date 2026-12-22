<?php
/**
 * CLI Command Registry
 *
 * Single source of truth mapping `wp data-machine-events ...` command strings
 * to their implementing command classes. The WP-CLI bootstrap calls
 * WP_CLI::add_command for each entry.
 *
 * @package DataMachineEvents\Cli
 */

namespace DataMachineEvents\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single source of truth for the events WP-CLI command map.
 */
class CommandRegistry {

	/**
	 * Map of command string => fully-qualified command class.
	 *
	 * Keys are the exact strings passed to WP_CLI::add_command (the command
	 * namespace, e.g. "data-machine-events check times").
	 *
	 * @return array<string, class-string>
	 */
	public static function map() {
		return array(
			'data-machine-events set-term-instagram'      => SetTermInstagramCommand::class,
			'data-machine-events set-term-links'          => SetTermLinksCommand::class,
			// Handler / scraper testing.
			'data-machine-events test-event-scraper'      => UniversalWebScraperTestCommand::class,
			'data-machine-events test-ticketmaster'       => TicketmasterTestCommand::class,
			'data-machine-events test-dice-fm'            => DiceFmTestCommand::class,
			'data-machine-events test-songkick'           => SongkickTestCommand::class,

			// Settings + venue event lookups.
			'data-machine-events settings'                => SettingsCommand::class,
			'data-machine-events merge-venue-as-room'     => MergeVenueAsRoomCommand::class,
			'data-machine-events get-venue-events'        => GetVenueEventsCommand::class,

			// Data quality checks (each a leaf __invoke command).
			'data-machine-events check times'             => Check\CheckTimesCommand::class,
			'data-machine-events check venues'            => Check\CheckVenuesCommand::class,
			'data-machine-events check encoding'          => Check\CheckEncodingCommand::class,
			'data-machine-events check duration'          => Check\CheckDurationCommand::class,
			'data-machine-events check duplicates'        => Check\CheckDuplicatesCommand::class,
			'data-machine-events check clean-duplicates'  => Check\CleanDuplicatesCommand::class,
			'data-machine-events check merged-bills'      => Check\CheckMergedBillsCommand::class,
			'data-machine-events check merge-duplicate-venues' => Check\CheckMergeDuplicateVenuesCommand::class,
			'data-machine-events check missing-venue-addresses' => Check\CheckMissingVenueAddressesCommand::class,
			'data-machine-events check orphan-venues'     => Check\CheckOrphanVenuesCommand::class,
			'data-machine-events check venue-timezones'   => Check\CheckVenueTimezonesCommand::class,
			'data-machine-events check venue-pins'        => Check\CheckVenuePinsCommand::class,
			'data-machine-events check orphan-pipelines'  => Check\CheckOrphanPipelinesCommand::class,
			'data-machine-events check quality'           => Check\CheckQualityCommand::class,
			'data-machine-events check malformed-dates'   => Check\CheckMalformedDatesCommand::class,
			'data-machine-events check event-date-status' => Check\CheckEventDateStatusCommand::class,
			'data-machine-events check source-health'     => Check\CheckSourceHealthCommand::class,
			'data-machine-events check stale-listings'    => Check\CheckStaleListingsCommand::class,
			'data-machine-events check all'               => Check\CheckAllCommand::class,

			// Event + venue maintenance.
			'data-machine-events cleanup-event-revisions' => CleanupEventRevisionsCommand::class,
			'data-machine-events update-event'            => UpdateEventCommand::class,
			'data-machine-events event-ownership'         => EventOwnershipCommand::class,
			'data-machine-events batch-time-fix'          => BatchTimeFixCommand::class,
			'data-machine-events fix-encoding'            => EncodingFixCommand::class,
			'data-machine-events resync-ticket-urls'      => TicketUrlResyncCommand::class,
			'data-machine-events repair-affiliate-redirects' => AffiliateRedirectRepairCommand::class,
			'data-machine-events repair-event-details-json' => EventDetailsJsonRepairCommand::class,
			'data-machine-events repair-series-ends'      => SeriesEndRepairCommand::class,
			'data-machine-events repair-entity-titles'    => EntityTitleRepairCommand::class,
			'data-machine-events repair-title-noise'      => TitleNoiseRepairCommand::class,
			'data-machine-events repair-festival-terms'   => FestivalTermRepairCommand::class,
			'data-machine-events repair-festival-lineups' => FestivalLineupRepairCommand::class,
			'data-machine-events backfill-canonical-ticket-urls' => TicketUrlCanonicalBackfillCommand::class,
			'data-machine-events geocode-venues'          => GeocodeVenuesCommand::class,
			'data-machine-events audit-venues'            => AuditVenuesCommand::class,
			'data-machine-events backfill-event-dates'    => BackfillEventDatesCommand::class,
			'data-machine-events backfill-date-only'      => BackfillDateOnlyCommand::class,
			'data-machine-events recover-batch-actions'   => BatchActionRecoveryCommand::class,
		);
	}
}
