<?php
/** Term links CLI transport. @package DataMachineEvents\Cli */
namespace DataMachineEvents\Cli;

defined( 'ABSPATH' ) || exit;

class SetTermLinksCommand {
	/**
	 * Set or clear streaming, website, and social links on an artist or venue.
	 *
	 * ## OPTIONS
	 *
	 * <taxonomy>
	 * : venue or artist.
	 *
	 * <term-id>
	 * : Positive local term ID.
	 *
	 * --links=<json>
	 * : JSON object of platform keys and URL strings. Use an empty string to clear a key.
	 *
	 * ## EXAMPLES
	 *
	 *     wp data-machine-events set-term-links artist 123 --links='{"spotify":"https://open.spotify.com/artist/example"}'
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$ability = wp_get_ability( 'data-machine-events/set-term-links' );
		if ( ! $ability ) {
			\WP_CLI::error( 'Term links ability unavailable.' );
		}

		$links = json_decode( $assoc_args['links'] ?? '' );
		if ( ! $links instanceof \stdClass ) {
			\WP_CLI::error( '--links must be a JSON object.' );
		}

		$result = $ability->execute(
			array(
				'taxonomy' => $args[0],
				'term_id'  => $args[1],
				'links'    => $links,
			)
		);
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::line( (string) wp_json_encode( $result ) );
	}
}
