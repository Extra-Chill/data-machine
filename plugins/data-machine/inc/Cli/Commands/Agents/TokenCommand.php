<?php
/**
 * WP-CLI `datamachine agents token` subcommands.
 *
 * @package DataMachine\Cli\Commands\Agents
 */

namespace DataMachine\Cli\Commands\Agents;

defined( 'ABSPATH' ) || exit;

use WP_CLI;
use DataMachine\Abilities\AgentTokenAbilities;
use DataMachine\Cli\AbilityRunner;
use DataMachine\Cli\BaseCommand;
use DataMachine\Core\Database\Agents\AgentTokens;
use DataMachine\Core\Database\Agents\Agents;

/**
 * Manage agent bearer tokens for runtime authentication.
 */
class TokenCommand extends BaseCommand {

	/**
	 * Create a bearer token for an agent.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Agent slug or numeric ID.
	 *
	 * [--label=<label>]
	 * : Human-readable label for the token.
	 *
	 * [--expires-in=<seconds>]
	 * : Token expiry in seconds from now. Default: never.
	 *
	 * [--capabilities=<json>]
	 * : JSON array of allowed capabilities. Default: all agent caps.
	 *
	 * [--format=<format>]
	 * : Output format. `json` prints the token ID, agent and raw token as one object.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Create a token for an agent
	 *     wp datamachine agents token create content-agent --label="desktop-client"
	 *
	 *     # Create a token with 90-day expiry
	 *     wp datamachine agents token create content-agent --label="ci" --expires-in=7776000
	 *
	 *     # Create a token with restricted capabilities
	 *     wp datamachine agents token create content-agent --capabilities='["datamachine_use_tools"]'
	 */
	public function create( array $args, array $assoc_args ): void {
		$agent        = $this->agent( $args );
		$agent_id     = (int) $agent['agent_id'];
		$label        = $assoc_args['label'] ?? '';
		$expires_in   = isset( $assoc_args['expires-in'] ) ? intval( $assoc_args['expires-in'] ) : null;
		$capabilities = null;

		if ( isset( $assoc_args['capabilities'] ) ) {
			$capabilities = json_decode( $assoc_args['capabilities'], true );
			if ( ! is_array( $capabilities ) ) {
				WP_CLI::error( 'Invalid JSON in --capabilities.' );
				return;
			}
		}

		$result = $this->require_success( ( new AgentTokenAbilities() )->executeCreateToken(
			array(
				'agent_id'     => $agent_id,
				'label'        => $label,
				'capabilities' => $capabilities,
				'expires_in'   => $expires_in,
			)
		), 'Failed to create token.' );

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log(
				(string) wp_json_encode(
					array(
						'token_id'   => (int) $result['token_id'],
						'agent_id'   => $agent_id,
						'agent_slug' => $agent['agent_slug'],
						'label'      => $label,
						'raw_token'  => $result['raw_token'],
					),
					JSON_UNESCAPED_SLASHES
				)
			);
			return;
		}

		WP_CLI::success( 'Token created!' );
		WP_CLI::log( '' );
		WP_CLI::log( WP_CLI::colorize( '%YSave this token now — it cannot be retrieved again:%n' ) );
		WP_CLI::log( '' );
		WP_CLI::log( '  ' . $result['raw_token'] );
		WP_CLI::log( '' );
		WP_CLI::log( sprintf( 'Token ID:    %d', $result['token_id'] ) );
		WP_CLI::log( sprintf( 'Agent:       %s (ID: %d)', $agent['agent_slug'], $agent_id ) );
		if ( ! empty( $label ) ) {
			WP_CLI::log( sprintf( 'Label:       %s', $label ) );
		}
		if ( null !== $expires_in ) {
			WP_CLI::log( sprintf( 'Expires in:  %d days', intval( $expires_in / DAY_IN_SECONDS ) ) );
		}
		if ( null !== $capabilities ) {
			$scope = AgentTokens::normalize_capability_payload( $capabilities );
			WP_CLI::log( sprintf( 'Scope:       %s', AgentTokens::scope_label( $capabilities ) ) );
			WP_CLI::log( sprintf( 'Capabilities: %s', implode( ', ', $scope['allowed_capabilities'] ?? array() ) ) );
		}
	}

	/**
	 * List bearer tokens for an agent.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Agent slug or numeric ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents token list content-agent
	 *
	 * @subcommand list
	 */
	public function list_( array $args, array $assoc_args ): void {
		$agent  = $this->agent( $args );
		$result = $this->require_success( ( new AgentTokenAbilities() )->executeListTokens( array( 'agent_id' => (int) $agent['agent_id'] ) ), 'Failed to list tokens.' );
		$tokens = $result['tokens'] ?? array();

		if ( empty( $tokens ) ) {
			WP_CLI::warning( 'No tokens found for this agent.' );
			return;
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( (string) wp_json_encode( $tokens, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$items = array();
		foreach ( $tokens as $token ) {
			$expired = ! empty( $token['expires_at'] ) && strtotime( $token['expires_at'] ) < time();
			$items[] = array(
				'token_id'  => $token['token_id'],
				'prefix'    => $token['token_prefix'] . '...',
				'label'     => ! empty( $token['label'] ) ? $token['label'] : '(none)',
				'scope'     => $token['scope_label'] ?? 'Full owner ceiling',
				'last_used' => $token['last_used_at'] ?? 'never',
				'expires'   => $token['expires_at'] ?? 'never',
				'status'    => $expired ? 'expired' : 'active',
			);
		}

		$this->format_items( $items, array( 'token_id', 'prefix', 'label', 'scope', 'last_used', 'expires', 'status' ), $assoc_args, 'token_id' );
	}

	/**
	 * Update an agent token without rotating its secret.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Agent slug or numeric ID.
	 *
	 * <token_id>
	 * : Token ID to update.
	 *
	 * [--allow=<a,b>]
	 * : Comma-separated ability slugs to add to the explicit allow list.
	 *
	 * [--remove=<a,b>]
	 * : Comma-separated ability slugs to remove from the explicit allow list.
	 *
	 * [--capabilities=<json>]
	 * : Full replacement payload: a JSON object, list, or null. Do not combine with --allow or --remove.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents token update content-agent 3 --allow=datamachine/get-flows
	 */
	public function update( array $args, array $assoc_args ): void {
		$agent = $this->agent( $args );
		$input = array(
			'agent_id' => (int) $agent['agent_id'],
			'token_id' => (int) $args[1],
		);

		foreach ( array( 'allow', 'remove' ) as $option ) {
			if ( isset( $assoc_args[ $option ] ) ) {
				$input[ $option ] = explode( ',', $assoc_args[ $option ] );
			}
		}
		if ( isset( $assoc_args['capabilities'] ) ) {
			$payload = json_decode( $assoc_args['capabilities'], true );
			if ( JSON_ERROR_NONE !== json_last_error() || ( null !== $payload && ! is_array( $payload ) ) ) {
				WP_CLI::error( '--capabilities must be a JSON object, list, or null.' );
				return;
			}
			$input['capabilities'] = $payload;
		}

		$result = AbilityRunner::execute( 'datamachine/update-agent-token', $input );
		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'agent_token_unrestricted', 'agent_token_legacy_scope' ), true ) ) {
			WP_CLI::error( $result->get_error_message() . ' Use --capabilities=<json>.' );
			return;
		}
		$result = $this->require_success( $result, 'Failed to update token.' );

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$items = array();
		foreach ( array( 'before', 'after' ) as $stage ) {
			$items[] = array(
				'stage'     => $stage,
				'abilities' => empty( $result[ $stage ] ) ? '(none explicitly listed)' : implode( ', ', $result[ $stage ] ),
			);
		}
		$this->format_items( $items, array( 'stage', 'abilities' ), $assoc_args, 'stage' );
	}

	/**
	 * Revoke an agent bearer token.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Agent slug or numeric ID.
	 *
	 * [<token_id>]
	 * : Token ID to revoke.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents token revoke content-agent 3
	 */
	public function revoke( array $args, array $assoc_args ): void {
		$agent    = $this->agent( $args );
		$token_id = intval( $args[1] ?? 0 );
		if ( $token_id <= 0 ) {
			WP_CLI::error( 'Token ID is required for revoke. Usage: wp datamachine agents token revoke <slug> <token_id>' );
			return;
		}

		$result = $this->require_success( ( new AgentTokenAbilities() )->executeRevokeToken(
			array(
				'agent_id' => (int) $agent['agent_id'],
				'token_id' => $token_id,
			)
		), 'Failed to revoke token.' );

		WP_CLI::success( $result['message'] ?? 'Token revoked.' );
	}

	/**
	 * Resolve the <slug> positional (slug or numeric ID) to an agent row.
	 *
	 * @param array $args Positional arguments.
	 * @return array
	 */
	private function agent( array $args ): array {
		$identifier  = (string) ( $args[0] ?? '' );
		$agents_repo = new Agents();
		$agent       = is_numeric( $identifier )
			? $agents_repo->get_agent( (int) $identifier )
			: $agents_repo->get_by_slug( sanitize_title( $identifier ) );

		if ( ! $agent ) {
			WP_CLI::error( sprintf( 'Agent "%s" not found.', $identifier ) );
			return array();
		}

		return $agent;
	}
}
