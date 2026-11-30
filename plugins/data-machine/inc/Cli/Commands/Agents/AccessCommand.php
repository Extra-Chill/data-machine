<?php
/**
 * WP-CLI `datamachine agents access` subcommands.
 *
 * @package DataMachine\Cli\Commands\Agents
 */

namespace DataMachine\Cli\Commands\Agents;

defined( 'ABSPATH' ) || exit;

use WP_CLI;
use DataMachine\Cli\UserResolver;
use DataMachine\Cli\AbilityRunner;
use DataMachine\Cli\BaseCommand;
use DataMachine\Core\Database\Agents\AgentAccess;
use DataMachine\Core\Database\Agents\Agents;

/**
 * Manage agent access grants.
 */
class AccessCommand extends BaseCommand {

	/**
	 * Grant a user access to an agent.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Agent slug.
	 *
	 * [<user>]
	 * : User ID, login, or email.
	 *
	 * [--role=<role>]
	 * : Access role.
	 * ---
	 * default: operator
	 * options:
	 *   - admin
	 *   - operator
	 *   - viewer
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents access grant content-agent 2 --role=admin
	 */
	public function grant( array $args, array $assoc_args ): void {
		$agent_id   = $this->agent_id( $args );
		$user_value = $args[1] ?? null;
		if ( null === $user_value ) {
			WP_CLI::error( 'User is required for grant. Usage: wp datamachine agents access grant <slug> <user> [--role=<role>]' );
			return;
		}

		$user_id = UserResolver::resolveIdentifier( $user_value );
		$role    = $assoc_args['role'] ?? 'operator';

		try {
			( new AgentAccess() )->grant_access( new \WP_Agent_Access_Grant( (string) $agent_id, $user_id, (string) $role ) );
		} catch ( \Throwable $e ) {
			WP_CLI::error( 'Failed to grant access.' );
			return;
		}

		$user = get_user_by( 'id', $user_id );
		WP_CLI::success( sprintf( 'Granted %s access to %s for agent "%s".', $role, $user ? $user->user_login : "user #{$user_id}", $args[0] ) );
	}

	/**
	 * Grant a non-user audience principal access to an agent.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Agent slug.
	 *
	 * [<audience>]
	 * : Audience slug or audience:<slug>.
	 *
	 * [--role=<role>]
	 * : Access role.
	 * ---
	 * default: operator
	 * options:
	 *   - admin
	 *   - operator
	 *   - viewer
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents access grant-audience content-agent audience:editors --role=operator
	 *
	 * @subcommand grant-audience
	 */
	public function grant_audience( array $args, array $assoc_args ): void {
		$agent_id = $this->agent_id( $args );
		$audience = $args[1] ?? null;
		if ( null === $audience ) {
			WP_CLI::error( 'Audience is required. Usage: wp datamachine agents access grant-audience <slug> <audience|audience:slug> [--role=<role>]' );
			return;
		}

		list( $principal_type, $principal_id ) = $this->audience_principal( (string) $audience );
		$role                                  = (string) ( $assoc_args['role'] ?? 'operator' );

		$result = AbilityRunner::execute(
			'datamachine/grant-agent-audience-access',
			array(
				'agent'          => (string) $agent_id,
				'principal_type' => $principal_type,
				'principal_id'   => $principal_id,
				'role'           => $role,
			)
		);
		if ( empty( $result['success'] ) ) {
			WP_CLI::error( 'Failed to grant audience access.' );
			return;
		}

		WP_CLI::success( sprintf( 'Granted %s access to %s:%s for agent "%s".', $role, $principal_type, $principal_id, $args[0] ) );
	}

	/**
	 * Revoke a user's access to an agent.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Agent slug.
	 *
	 * [<user>]
	 * : User ID, login, or email.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents access revoke content-agent 2
	 */
	public function revoke( array $args, array $assoc_args ): void {
		$agent_id   = $this->agent_id( $args );
		$user_value = $args[1] ?? null;
		if ( null === $user_value ) {
			WP_CLI::error( 'User is required for revoke.' );
			return;
		}

		$user_id = UserResolver::resolveIdentifier( $user_value );
		if ( ( new AgentAccess() )->revoke_access( (string) $agent_id, $user_id ) ) {
			WP_CLI::success( sprintf( 'Revoked access for user %d on agent "%s".', $user_id, $args[0] ) );
		} else {
			WP_CLI::warning( 'No access grant found to revoke.' );
		}
	}

	/**
	 * Revoke a non-user audience principal's access to an agent.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Agent slug.
	 *
	 * [<audience>]
	 * : Audience slug or audience:<slug>.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents access revoke-audience content-agent audience:editors
	 *
	 * @subcommand revoke-audience
	 */
	public function revoke_audience( array $args, array $assoc_args ): void {
		$agent_id = $this->agent_id( $args );
		$audience = $args[1] ?? null;
		if ( null === $audience ) {
			WP_CLI::error( 'Audience is required for revoke-audience.' );
			return;
		}

		list( $principal_type, $principal_id ) = $this->audience_principal( (string) $audience );
		if ( ( new AgentAccess() )->revoke_principal_access( (string) $agent_id, $principal_type, $principal_id ) ) {
			WP_CLI::success( sprintf( 'Revoked access for %s:%s on agent "%s".', $principal_type, $principal_id, $args[0] ) );
		} else {
			WP_CLI::warning( 'No audience access grant found to revoke.' );
		}
	}

	/**
	 * List user and audience access grants for an agent.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Agent slug.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents access list content-agent
	 *
	 * @subcommand list
	 */
	public function list_( array $args, array $assoc_args ): void {
		$agent_id         = (string) $this->agent_id( $args );
		$access_repo      = new AgentAccess();
		$grants           = $access_repo->get_users_for_agent( $agent_id );
		$principal_grants = $access_repo->get_principals_for_agent( $agent_id );

		if ( empty( $grants ) && empty( $principal_grants ) ) {
			WP_CLI::warning( sprintf( 'No access grants for agent "%s".', $args[0] ) );
			return;
		}

		$items = array();
		/** @var list<\WP_Agent_Access_Grant> $grants */
		foreach ( $grants as $grant ) {
			$user    = get_user_by( 'id', $grant->user_id );
			$items[] = array(
				'principal' => 'user:' . $grant->user_id,
				'label'     => $user ? $user->user_login : '(deleted)',
				'role'      => $grant->role,
			);
		}
		foreach ( $principal_grants as $grant ) {
			$principal_id = (string) ( $grant['principal_id'] ?? '' );
			$items[]      = array(
				'principal' => (string) ( $grant['principal_type'] ?? '' ) . ':' . $principal_id,
				'label'     => $principal_id,
				'role'      => (string) ( $grant['role'] ?? '' ),
			);
		}

		$this->format_items( $items, array( 'principal', 'label', 'role' ), $assoc_args, 'principal' );
	}

	/**
	 * Resolve the <slug> positional to an agent ID, erroring when missing.
	 *
	 * @param array $args Positional arguments.
	 * @return int
	 */
	private function agent_id( array $args ): int {
		$slug  = (string) ( $args[0] ?? '' );
		$agent = ( new Agents() )->get_by_slug( sanitize_title( $slug ) );
		if ( ! $agent ) {
			WP_CLI::error( sprintf( 'Agent "%s" not found.', $slug ) );
			return 0;
		}

		return (int) $agent['agent_id'];
	}

	/**
	 * Resolve audience CLI syntax to an explicit principal tuple.
	 *
	 * @param string $audience Audience slug or type:slug.
	 * @return array{0:string,1:string}
	 */
	private function audience_principal( string $audience ): array {
		$audience = trim( $audience );
		$type     = 'audience';
		$id       = $audience;

		if ( false !== strpos( $audience, ':' ) ) {
			list( $type, $id ) = explode( ':', $audience, 2 );
		}

		$type = sanitize_key( $type );
		$id   = sanitize_title( $id );

		if ( '' === $type || '' === $id || 'user' === $type ) {
			WP_CLI::error( 'Audience principal must be a non-user value such as audience:editors.' );
		}

		return array( $type, $id );
	}
}
