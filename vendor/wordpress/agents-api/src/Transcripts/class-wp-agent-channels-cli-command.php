<?php
/**
 * WP-CLI access to recorded conversation channels.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

final class WP_Agent_Channels_CLI_Command {
	/**
	 * List readable channels. Select the user with --user.
	 *
	 * ## OPTIONS
	 *
	 * [--cursor=<number>]
	 * : Resume at the cursor from the previous page.
	 *
	 * [--limit=<number>]
	 * : Page size (1–100, default 50).
	 *
	 * @param list<string>             $args       Positional arguments.
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function list( array $args, array $assoc_args ): void {
		$input = array_intersect_key(
			$assoc_args,
			array(
				'cursor' => true,
				'limit'  => true,
			)
		);
		$this->output( agents_list_channels( $input ) );
	}

	/**
	 * Get a readable channel. Select the user with --user.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Local channel ID.
	 *
	 * @param list<string> $args Positional arguments.
	 */
	public function get( array $args ): void {
		$this->output( agents_get_channel( array( 'id' => $args[0] ?? '' ) ) );
	}

	/** @param array<string,mixed>|\WP_Error $result Ability result. */
	private function output( array|\WP_Error $result ): void {
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		$json = wp_json_encode( $result );
		if ( false === $json ) {
			\WP_CLI::error( 'Could not encode the channel result as JSON.' );
		}
		\WP_CLI::log( $json );
	}
}
