<?php
/**
 * WP-CLI access to conversation member abilities.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

final class WP_Agent_Members_CLI_Command {
	/**
	 * List conversation members and response policies. Select the caller with --user.
	 *
	 * ## OPTIONS
	 *
	 * [--session=<id>]
	 * : Session ID.
	 *
	 * [--channel=<id>]
	 * : Channel ID.
	 *
	 * [--site]
	 * : The site team and agents, with each agent's site default for site managers. Specify exactly one of --session, --channel and --site.
	 *
	 * @param list<string>              $args       Positional arguments.
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function list( array $args, array $assoc_args ): void {
		$this->execute( 'agents/list-members', array( 'scope' => $this->scope( $assoc_args ) ) );
	}

	/**
	 * Set or remove local membership or an agent's site default. Select the caller with --user.
	 *
	 * Setting a policy replaces the member's local overrides, rather than merging them.
	 *
	 * ## OPTIONS
	 *
	 * [--session=<id>]
	 * : Session ID.
	 *
	 * [--channel=<id>]
	 * : Channel ID.
	 *
	 * [--site]
	 * : Set or clear an agent's site default. Specify exactly one of --session, --channel and --site.
	 *
	 * --member=<member>
	 * : Member key: agent:slug or user:id.
	 *
	 * [--policy=<json>]
	 * : JSON object replacing the local overrides. Specify either --policy or --remove.
	 *
	 * [--remove]
	 * : Remove the explicit membership or clear the agent's site default.
	 *
	 * @param list<string>              $args       Positional arguments.
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function update( array $args, array $assoc_args ): void {
		$remove = isset( $assoc_args['remove'] );
		$member = $assoc_args['member'] ?? null;
		if ( isset( $assoc_args['policy'] ) === $remove ) {
			\WP_CLI::error( 'Specify exactly one of --policy and --remove.' );
		}
		if ( ! is_string( $member ) || ! WP_Agent_Response_Policy::is_member( $member ) ) {
			\WP_CLI::error( '--member must be agent:slug or user:id.' );
		}
		$input = array(
			'scope'     => $this->scope( $assoc_args ),
			'member'    => $member,
			'operation' => $remove ? 'remove' : 'set',
		);
		if ( ! $remove ) {
			$json   = $assoc_args['policy'] ?? '';
			$policy = is_string( $json ) ? json_decode( $json ) : null;
			if ( ! $policy instanceof \stdClass ) {
				\WP_CLI::error( '--policy must be a JSON object.' );
			}
			$input['policy'] = (array) $policy;
		}
		$this->execute( 'agents/update-member', $input );
	}

	/**
	 * @param array<string,string|bool> $options Command options.
	 * @return array{type:string,id?:string}
	 */
	private function scope( array $options ): array {
		if ( isset( $options['site'] ) ) {
			if ( isset( $options['session'] ) || isset( $options['channel'] ) ) {
				\WP_CLI::error( 'Specify exactly one of --session, --channel and --site.' );
			}
			return array( 'type' => 'site' );
		}
		if ( isset( $options['session'] ) === isset( $options['channel'] ) ) {
			\WP_CLI::error( 'Specify exactly one of --session, --channel and --site.' );
		}
		$type = isset( $options['session'] ) ? 'session' : 'channel';
		$id   = $options[ $type ] ?? '';
		if ( ! is_string( $id ) || ! WP_Agent_Conversation_Member_Store::valid_scope( $type, $id ) ) {
			\WP_CLI::error( 'A valid conversation scope is required.' );
		}
		return array(
			'type' => $type,
			'id'   => $id,
		);
	}

	/** @param array<string,mixed> $input Ability input. */
	private function execute( string $name, array $input ): void {
		$ability = wp_get_ability( $name );
		if ( null === $ability ) {
			\WP_CLI::error( "The $name ability is not registered." );
		}
		$result = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		$json = wp_json_encode( $result );
		if ( false === $json ) {
			\WP_CLI::error( 'Could not encode the member result as JSON.' );
		}
		\WP_CLI::log( $json );
	}
}
