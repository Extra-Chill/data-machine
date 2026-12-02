<?php
/**
 * CLI Command Registry
 *
 * Single source of truth mapping `wp data-machine-events ...` command strings
 * to their implementing command classes. The WP-CLI bootstrap calls
 * WP_CLI::add_command for each entry.
 *
 * Each entry carries the command class's source file because command classes
 * are loaded only when WP-CLI is active.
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
	 * Map of command string => command descriptor.
	 *
	 * Keys are the exact strings passed to WP_CLI::add_command (the command
	 * namespace, e.g. "data-machine-events check times"). Each value is an
	 * array with:
	 *   - `file`  Absolute path to the command class source file.
	 *   - `class` Fully-qualified command class name.
	 *
	 * @return array<string, array{file: string, class: class-string}>
	 */
	public static function map() {
		$cli = DATA_MACHINE_EVENTS_PLUGIN_DIR . 'inc/Cli/';

		return array(
			'data-machine-events set-term-instagram'      => array(
				'file'  => $cli . 'SetTermInstagramCommand.php',
				'class' => SetTermInstagramCommand::class,
			),
			// Handler / scraper testing.
			'data-machine-events test-event-scraper'      => array(
				'file'  => $cli . 'UniversalWebScraperTestCommand.php',
				'class' => UniversalWebScraperTestCommand::class,
			),
			'data-machine-events test-ticketmaster'       => array(
				'file'  => $cli . 'TicketmasterTestCommand.php',
				'class' => TicketmasterTestCommand::class,
			),
			'data-machine-events test-dice-fm'            => array(
				'file'  => $cli . 'DiceFmTestCommand.php',
				'class' => DiceFmTestCommand::class,
			),
			'data-machine-events test-songkick'           => array(
				'file'  => $cli . 'SongkickTestCommand.php',
				'class' => SongkickTestCommand::class,
			),

			// Settings + venue event lookups.
			'data-machine-events settings'                => array(
				'file'  => $cli . 'SettingsCommand.php',
				'class' => SettingsCommand::class,
			),
			'data-machine-events merge-venue-as-room'     => array(
				'file'  => $cli . 'MergeVenueAsRoomCommand.php',
				'class' => MergeVenueAsRoomCommand::class,
			),
			'data-machine-events get-venue-events'        => array(
				'file'  => $cli . 'GetVenueEventsCommand.php',
				'class' => GetVenueEventsCommand::class,
			),

			// Data quality checks (each a leaf __invoke command).
			'data-machine-events check times'             => array(
				'file'  => $cli . 'Check/CheckTimesCommand.php',
				'class' => Check\CheckTimesCommand::class,
			),
			'data-machine-events check venues'            => array(
				'file'  => $cli . 'Check/CheckVenuesCommand.php',
				'class' => Check\CheckVenuesCommand::class,
			),
			'data-machine-events check encoding'          => array(
				'file'  => $cli . 'Check/CheckEncodingCommand.php',
				'class' => Check\CheckEncodingCommand::class,
			),
			'data-machine-events check duration'          => array(
				'file'  => $cli . 'Check/CheckDurationCommand.php',
				'class' => Check\CheckDurationCommand::class,
			),
			'data-machine-events check duplicates'        => array(
				'file'  => $cli . 'Check/CheckDuplicatesCommand.php',
				'class' => Check\CheckDuplicatesCommand::class,
			),
			'data-machine-events check clean-duplicates'  => array(
				'file'  => $cli . 'Check/CleanDuplicatesCommand.php',
				'class' => Check\CleanDuplicatesCommand::class,
			),
			'data-machine-events check merged-bills'      => array(
				'file'  => $cli . 'Check/CheckMergedBillsCommand.php',
				'class' => Check\CheckMergedBillsCommand::class,
			),
			'data-machine-events check merge-duplicate-venues' => array(
				'file'  => $cli . 'Check/CheckMergeDuplicateVenuesCommand.php',
				'class' => Check\CheckMergeDuplicateVenuesCommand::class,
			),
			'data-machine-events check missing-venue-addresses' => array(
				'file'  => $cli . 'Check/CheckMissingVenueAddressesCommand.php',
				'class' => Check\CheckMissingVenueAddressesCommand::class,
			),
			'data-machine-events check orphan-venues'     => array(
				'file'  => $cli . 'Check/CheckOrphanVenuesCommand.php',
				'class' => Check\CheckOrphanVenuesCommand::class,
			),
			'data-machine-events check venue-timezones'   => array(
				'file'  => $cli . 'Check/CheckVenueTimezonesCommand.php',
				'class' => Check\CheckVenueTimezonesCommand::class,
			),
			'data-machine-events check orphan-pipelines'  => array(
				'file'  => $cli . 'Check/CheckOrphanPipelinesCommand.php',
				'class' => Check\CheckOrphanPipelinesCommand::class,
			),
			'data-machine-events check quality'           => array(
				'file'  => $cli . 'Check/CheckQualityCommand.php',
				'class' => Check\CheckQualityCommand::class,
			),
			'data-machine-events check malformed-dates'   => array(
				'file'  => $cli . 'Check/CheckMalformedDatesCommand.php',
				'class' => Check\CheckMalformedDatesCommand::class,
			),
			'data-machine-events check event-date-status' => array(
				'file'  => $cli . 'Check/CheckEventDateStatusCommand.php',
				'class' => Check\CheckEventDateStatusCommand::class,
			),
			'data-machine-events check source-health'     => array(
				'file'  => $cli . 'Check/CheckSourceHealthCommand.php',
				'class' => Check\CheckSourceHealthCommand::class,
			),
			'data-machine-events check stale-listings'    => array(
				'file'  => $cli . 'Check/CheckStaleListingsCommand.php',
				'class' => Check\CheckStaleListingsCommand::class,
			),
			'data-machine-events check all'               => array(
				'file'  => $cli . 'Check/CheckAllCommand.php',
				'class' => Check\CheckAllCommand::class,
			),

			// Event + venue maintenance.
			'data-machine-events update-event'            => array(
				'file'  => $cli . 'UpdateEventCommand.php',
				'class' => UpdateEventCommand::class,
			),
			'data-machine-events event-ownership'         => array(
				'file'  => $cli . 'EventOwnershipCommand.php',
				'class' => EventOwnershipCommand::class,
			),
			'data-machine-events batch-time-fix'          => array(
				'file'  => $cli . 'BatchTimeFixCommand.php',
				'class' => BatchTimeFixCommand::class,
			),
			'data-machine-events fix-encoding'            => array(
				'file'  => $cli . 'EncodingFixCommand.php',
				'class' => EncodingFixCommand::class,
			),
			'data-machine-events resync-ticket-urls'      => array(
				'file'  => $cli . 'TicketUrlResyncCommand.php',
				'class' => TicketUrlResyncCommand::class,
			),
			'data-machine-events repair-affiliate-redirects' => array(
				'file'  => $cli . 'AffiliateRedirectRepairCommand.php',
				'class' => AffiliateRedirectRepairCommand::class,
			),
			'data-machine-events repair-event-details-json' => array(
				'file'  => $cli . 'EventDetailsJsonRepairCommand.php',
				'class' => EventDetailsJsonRepairCommand::class,
			),
			'data-machine-events repair-series-ends'      => array(
				'file'  => $cli . 'SeriesEndRepairCommand.php',
				'class' => SeriesEndRepairCommand::class,
			),
			'data-machine-events repair-entity-titles'    => array(
				'file'  => $cli . 'EntityTitleRepairCommand.php',
				'class' => EntityTitleRepairCommand::class,
			),
			'data-machine-events repair-title-noise'      => array(
				'file'  => $cli . 'TitleNoiseRepairCommand.php',
				'class' => TitleNoiseRepairCommand::class,
			),
			'data-machine-events backfill-canonical-ticket-urls' => array(
				'file'  => $cli . 'TicketUrlCanonicalBackfillCommand.php',
				'class' => TicketUrlCanonicalBackfillCommand::class,
			),
			'data-machine-events geocode-venues'          => array(
				'file'  => $cli . 'GeocodeVenuesCommand.php',
				'class' => GeocodeVenuesCommand::class,
			),
			'data-machine-events audit-venues'            => array(
				'file'  => $cli . 'AuditVenuesCommand.php',
				'class' => AuditVenuesCommand::class,
			),
			'data-machine-events backfill-event-dates'    => array(
				'file'  => $cli . 'BackfillEventDatesCommand.php',
				'class' => BackfillEventDatesCommand::class,
			),
			'data-machine-events recover-batch-actions'   => array(
				'file'  => $cli . 'BatchActionRecoveryCommand.php',
				'class' => BatchActionRecoveryCommand::class,
			),
		);
	}
}
