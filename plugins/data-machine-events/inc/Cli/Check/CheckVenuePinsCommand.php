<?php
/**
 * Audit saved venue pins against their stated country and US state.
 *
 * @package DataMachineEvents\Cli\Check
 */

namespace DataMachineEvents\Cli\Check;

use DataMachineEvents\Core\Venue_Taxonomy;

defined( 'ABSPATH' ) || exit;

class CheckVenuePinsCommand {

	/**
	 * Report or repair venue pins outside the venue's country or US state.
	 *
	 * Uses cached, rate-limited Nominatim lookups. Pins that cannot be verified
	 * are reported separately and are never repaired by this check.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Force re-geocoding of mismatched pins. Defaults to report only.
	 *
	 * [--venue-id=<id>]
	 * : Audit just this venue, ignoring the batch options.
	 *
	 * [--limit=<count>]
	 * : Maximum venues with saved coordinates to audit per batch.
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--offset=<count>]
	 * : Skip this many venues with saved coordinates, ordered by term ID.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format for mismatched and unverified pins.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp data-machine-events check venue-pins
	 *     wp data-machine-events check venue-pins --venue-id=5840 --apply
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$apply  = isset( $assoc_args['apply'] );
		$format = (string) ( $assoc_args['format'] ?? 'table' );

		if ( isset( $assoc_args['venue-id'] ) ) {
			$term = get_term( (int) $assoc_args['venue-id'], 'venue' );
			if ( ! $term instanceof \WP_Term ) {
				\WP_CLI::error( 'Venue not found.' );
				return;
			}
			$terms = array( $term );
		} else {
			$terms = get_terms(
				array(
					'taxonomy'   => 'venue',
					'hide_empty' => false,
					'orderby'    => 'term_id',
					'order'      => 'ASC',
					'number'     => max( 1, (int) ( $assoc_args['limit'] ?? 100 ) ),
					'offset'     => max( 0, (int) ( $assoc_args['offset'] ?? 0 ) ),
					'meta_query' => array(
						array(
							'key'     => '_venue_coordinates',
							'value'   => '',
							'compare' => '!=',
						),
					),
				)
			);
			if ( is_wp_error( $terms ) ) {
				\WP_CLI::error( $terms->get_error_message() );
				return;
			}
		}

		$rows     = array();
		$mismatch = 0;
		$unknown  = 0;
		$repaired = 0;
		$failed   = 0;

		foreach ( $terms as $term ) {
			$venue = Venue_Taxonomy::get_venue_data( $term->term_id );
			$match = Venue_Taxonomy::stored_pin_matches_region( $venue );
			if ( true === $match ) {
				continue;
			}

			$action = '';
			if ( false === $match ) {
				++$mismatch;
				if ( ! $apply ) {
					$action = 'would_repair';
				} elseif ( Venue_Taxonomy::maybe_geocode_venue( $term->term_id, true ) ) {
					$action = 'repaired';
					++$repaired;
				} else {
					$action = 'failed';
					++$failed;
				}
			} else {
				++$unknown;
			}

			$rows[] = array(
				'term_id'     => $term->term_id,
				'name'        => html_entity_decode( $term->name ),
				'coordinates' => $venue['coordinates'] ?? '',
				'country'     => $venue['country'] ?? '',
				'state'       => $venue['state'] ?? '',
				'status'      => false === $match ? 'mismatch' : 'unverified',
				'action'      => $action,
			);
		}

		\WP_CLI\Utils\format_items( $format, $rows, array( 'term_id', 'name', 'coordinates', 'country', 'state', 'status', 'action' ) );
		if ( 'table' === $format ) {
			\WP_CLI::log( sprintf( 'Audited %d venue(s): %d mismatched, %d unverified.', count( $terms ), $mismatch, $unknown ) );
			if ( ! $apply ) {
				\WP_CLI::log( 'Report only. Re-run with --apply to repair mismatched pins.' );
			} else {
				\WP_CLI::log( sprintf( 'Repaired %d venue(s).', $repaired ) );
			}
		}
		if ( $failed > 0 ) {
			\WP_CLI::warning( sprintf( '%d mismatched pin(s) could not be repaired.', $failed ) );
		}
	}
}
