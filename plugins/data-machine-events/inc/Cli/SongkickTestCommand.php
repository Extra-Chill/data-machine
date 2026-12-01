<?php
/**
 * WP-CLI command for testing the Songkick handler.
 *
 * @package DataMachineEvents\Cli
 */

namespace DataMachineEvents\Cli;

use DataMachineEvents\Abilities\SongkickTest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SongkickTestCommand {

	/**
	 * Fetch one Songkick listing page and show mapped events and source status.
	 *
	 * ## OPTIONS
	 *
	 * --url=<url>
	 * : Songkick metro-area, artist or venue URL.
	 *
	 * [--page=<page>]
	 * : Listing page to fetch (default: 1).
	 *
	 * [--limit=<count>]
	 * : Max events to show (default: 5).
	 *
	 * ## EXAMPLES
	 *
	 *     wp data-machine-events test-songkick --url=https://www.songkick.com/metro-areas/24426-uk-london
	 *     wp data-machine-events test-songkick --url=https://www.songkick.com/artists/12345-artist --limit=10
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		if ( empty( $_SERVER['argv'] ) ) {
			return;
		}

		$url = (string) ( $assoc_args['url'] ?? '' );
		if ( '' === $url ) {
			\WP_CLI::error( 'Missing required --url parameter.' );
		}

		$result = ( new SongkickTest() )->test(
			$url,
			isset( $assoc_args['page'] ) ? (int) $assoc_args['page'] : 1,
			isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 5
		);

		if ( $result instanceof \WP_Error ) {
			\WP_CLI::error( $result->get_error_message() );
			return;
		}

		\WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

		if ( 'ok' === $result['status'] ) {
			\WP_CLI::success( 'Songkick listing reachable.' );
		} elseif ( 'blocked' === $result['status'] ) {
			\WP_CLI::warning( 'Songkick blocked the request: ' . ( $result['response']['block_reason'] ?? '' ) );
		} else {
			\WP_CLI::warning( 'Songkick test completed with status ' . $result['status'] . '.' );
		}
	}
}
