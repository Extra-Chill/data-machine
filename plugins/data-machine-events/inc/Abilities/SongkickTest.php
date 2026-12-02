<?php
/**
 * Songkick Test Ability
 *
 * Fetches one Songkick listing page and shows the mapped events plus the
 * source status (reachable, blocked, backoff) without running a flow.
 *
 * @package DataMachineEvents\Abilities
 */

namespace DataMachineEvents\Abilities;

use DataMachineEvents\Steps\EventImport\Handlers\Songkick\Songkick;
use DataMachineEvents\Steps\EventImport\Handlers\Songkick\SongkickListingParser;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SongkickTest {

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		add_action(
			'wp_abilities_api_init',
			function () {
				wp_register_ability(
					'data-machine-events/test-songkick',
					array(
						'label'               => __( 'Test Songkick', 'data-machine-events' ),
						'description'         => __( 'Fetch one Songkick listing page and show mapped events and source status', 'data-machine-events' ),
						'category'            => 'datamachine-events-testing',
						'input_schema'        => array(
							'type'       => 'object',
							'required'   => array( 'url' ),
							'properties' => array(
								'url'   => array(
									'type'        => 'string',
									'description' => 'Songkick metro-area, artist or venue URL',
								),
								'page'  => array(
									'type'        => 'integer',
									'description' => 'Listing page to fetch (default: 1)',
								),
								'limit' => array(
									'type'        => 'integer',
									'description' => 'Max events to show (default: 5)',
								),
							),
						),
						'output_schema'       => array(
							'type'       => 'object',
							'properties' => array(
								'success'  => array( 'type' => 'boolean' ),
								'status'   => array(
									'type' => 'string',
									'enum' => array( 'ok', 'warning', 'blocked', 'error' ),
								),
								'listing'  => array( 'type' => 'object' ),
								'response' => array( 'type' => 'object' ),
								'events'   => array( 'type' => 'array' ),
							),
						),
						'execute_callback'    => array( $this, 'executeAbility' ),
						'permission_callback' => AbilityPermissions::canRead(),
						'meta'                => array( 'show_in_rest' => true ),
					)
				);
			}
		);

		self::$registered = true;
	}

	public function executeAbility( array $input ): array|\WP_Error {
		return $this->test( (string) ( $input['url'] ?? '' ), (int) ( $input['page'] ?? 1 ), (int) ( $input['limit'] ?? 5 ) );
	}

	/**
	 * Fetch and map one listing page.
	 *
	 * @param string $url   Listing URL.
	 * @param int    $page  Page number.
	 * @param int    $limit Max events to show.
	 */
	public function test( string $url, int $page = 1, int $limit = 5 ): array|\WP_Error {
		$listing = SongkickListingParser::normalizeListingUrl( $url );
		if ( null === $listing ) {
			return new \WP_Error( 'invalid_songkick_url', 'URL must be a songkick.com metro-areas, artists or venues URL.', array( 'status' => 400 ) );
		}

		$page_url = SongkickListingParser::pageUrl( $listing['url'], max( 1, $page ) );
		$result   = \DataMachine\Core\HttpClient::get(
			$page_url,
			array(
				'timeout' => 30,
				'headers' => array(
					'User-Agent'      => Songkick::USER_AGENT,
					'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
					'Accept-Language' => 'en-GB,en;q=0.9',
					'Referer'         => 'https://' . SongkickListingParser::HOST . '/',
				),
				'context' => 'Songkick Test',
			)
		);

		$status_code = (int) ( $result['status_code'] ?? 0 );
		$response    = array(
			'url'         => $page_url,
			'status_code' => $status_code,
		);

		if ( empty( $result['success'] ) ) {
			$blocked = in_array( $status_code, Songkick::BLOCK_STATUSES, true );
			if ( $blocked ) {
				$response['block_reason'] = Songkick::blockReason( $status_code, $result );
			}
			$response['error'] = $result['error'] ?? '';
			return new \WP_Error(
				$blocked ? 'songkick_listing_blocked' : 'songkick_listing_request_failed',
				$blocked ? 'Songkick blocked the listing request.' : 'The Songkick listing request failed.',
				array(
					'status'   => 502,
					'listing'  => $listing,
					'response' => $response,
				)
			);
		}

		$parsed                 = SongkickListingParser::parsePage( (string) ( $result['data'] ?? '' ) );
		$response['raw_events'] = $parsed['raw_count'];
		$response['mapped']     = count( $parsed['events'] );
		$response['unmappable'] = $parsed['unmappable'];
		$response['has_next']   = $parsed['has_next'];

		return array(
			'success'  => true,
			'status'   => ( $parsed['raw_count'] > 0 && 0 === $parsed['unmappable'] ) ? 'ok' : 'warning',
			'listing'  => $listing,
			'response' => $response,
			'events'   => array_slice( $parsed['events'], 0, max( 1, $limit ) ),
		);
	}
}
