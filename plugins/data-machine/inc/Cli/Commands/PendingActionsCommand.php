<?php
/**
 * WP-CLI pending-actions command.
 *
 * @package DataMachine\Cli\Commands
 */

namespace DataMachine\Cli\Commands;

use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Store;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Cli\BaseCommand;
use DataMachine\Core\Auth\UserSessionAgentContext;
use DataMachine\Core\Database\Migrations\LegacyPendingActionsMigration;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use WP_CLI;

use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;
use function AgentsAPI\AI\Approvals\agents_resolve_pending_action;

defined( 'ABSPATH' ) || exit;

/**
 * Inspect durable pending-action approval queues.
 */
class PendingActionsCommand extends BaseCommand {

	/**
	 * Accept a pending action as the user selected with --user.
	 *
	 * ## OPTIONS
	 *
	 * <action_id>
	 * : Pending action ID.
	 *
	 * [--format=<format>]
	 * : Output format. Use json to include the resolver result.
	 */
	public function accept( array $args, array $assoc_args ): void {
		$this->resolve( $args, $assoc_args, 'accepted' );
	}

	/**
	 * Reject a pending action as the user selected with --user.
	 *
	 * ## OPTIONS
	 *
	 * <action_id>
	 * : Pending action ID.
	 *
	 * [--format=<format>]
	 * : Output format. Use json to include the resolver result.
	 */
	public function reject( array $args, array $assoc_args ): void {
		$this->resolve( $args, $assoc_args, 'rejected' );
	}

	private function resolve( array $args, array $assoc_args, string $decision ): void {
		$action_id = isset( $args[0] ) ? (string) $args[0] : '';
		if ( '' === $action_id ) {
			WP_CLI::error( 'action_id is required.' );
		}
		if ( get_current_user_id() <= 0 ) {
			WP_CLI::error( 'Select a WordPress user with --user to resolve pending actions.' );
		}

		LegacyPendingActionsMigration::import_one( $action_id );
		$result = UserSessionAgentContext::with_cli_user(
			static fn() => agents_resolve_pending_action(
				array(
					'action_id' => $action_id,
					'decision'  => $decision,
				)
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		WP_CLI::success( sprintf( 'Pending action %s.', $decision ) );
		if ( 'json' === ( $assoc_args['format'] ?? '' ) ) {
			WP_CLI::line( (string) wp_json_encode( $result ) );
		}
	}

	/**
	 * List pending actions.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter by status: pending, applying, accepted, rejected, failed, expired, deleted.
	 *
	 * [--kind=<kind>]
	 * : Filter by action kind.
	 *
	 * [--agent=<principal>]
	 * : Filter by canonical acting agent principal (e.g. agent:7).
	 *
	 * [--creator=<principal>]
	 * : Filter by canonical creator principal (e.g. user:12).
	 *
	 * [--agent_id=<id>]
	 * : Filter by acting agent ID (converted to agent:<id>).
	 *
	 * [--user_id=<id>]
	 * : Filter by creator user ID (converted to user:<id>).
	 *
	 * [--limit=<limit>]
	 * : Number of rows to return. Default 50, max 200.
	 *
	 * [--offset=<offset>]
	 * : Offset for pagination.
	 *
	 * [--operator-wide]
	 * : Explicitly inspect actions across all owners/agents/workspaces.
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
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine pending-actions list
	 *     wp datamachine pending-actions list --status=pending --format=json
	 */
	public function list( array $args, array $assoc_args ): void {
		$actions = self::store()->list( self::filters( $assoc_args ) );
		$rows    = array_map( array( self::class, 'row' ), array_values( $actions ) );

		$fields = array( 'action_id', 'kind', 'summary', 'status', 'agent', 'creator', 'created_at_iso', 'expires_at_iso' );
		$this->format_items( $rows, $fields, $assoc_args, 'action_id' );
	}

	/**
	 * Get a pending action by ID.
	 *
	 * ## OPTIONS
	 *
	 * <action_id>
	 * : Pending action ID.
	 *
	 * [--format=<format>]
	 * : Output format. Default json.
	 *
	 * [--operator-wide]
	 * : Explicitly inspect an action outside the current caller scope.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine pending-actions get act_123
	 */
	public function get( array $args, array $assoc_args ): void {
		$action_id = isset( $args[0] ) ? (string) $args[0] : '';
		if ( '' === $action_id ) {
			WP_CLI::error( 'action_id is required.' );
		}

		LegacyPendingActionsMigration::import_one( $action_id );
		$filters = self::filters( $assoc_args );
		$action  = self::store()->get( $action_id, true );
		if ( null === $action || ( isset( $filters['creator'] ) && $action->get_creator() !== $filters['creator'] ) ) {
			WP_CLI::error( 'Pending action not found.' );
			return;
		}

		$row    = self::row( $action );
		$format = $assoc_args['format'] ?? 'json';
		WP_CLI\Utils\format_items( $format, array( $row ), array_keys( $row ) );
	}

	/**
	 * Summarize pending actions.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter by status before summarizing.
	 *
	 * [--kind=<kind>]
	 * : Filter by action kind before summarizing.
	 *
	 * [--operator-wide]
	 * : Explicitly summarize actions across all owners/agents/workspaces.
	 *
	 * [--format=<format>]
	 * : Output format. Default json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine pending-actions summary
	 */
	public function summary( array $args, array $assoc_args ): void {
		$summary = self::store()->summary( self::filters( $assoc_args ) );
		$format  = $assoc_args['format'] ?? 'json';

		WP_CLI\Utils\format_items( $format, array( $summary ), array_keys( $summary ) );
	}

	/** The registered pending-action store. */
	private static function store(): WP_Agent_Pending_Action_Store {
		$store = agents_get_pending_action_store();
		if ( null === $store ) {
			WP_CLI::error( 'No pending action store is available.' );
		}

		return $store;
	}

	/**
	 * Store filters for a command. A user selected with --user sees their own
	 * actions unless --operator-wide is given.
	 *
	 * @param array<string,mixed> $assoc_args Command options.
	 * @return array<string,mixed>
	 */
	private static function filters( array $assoc_args ): array {
		$filters = array_filter(
			array_intersect_key( $assoc_args, array_flip( array( 'status', 'kind', 'agent', 'creator', 'limit', 'offset' ) ) ),
			static fn( $value ): bool => '' !== (string) $value
		);
		$agent   = PendingActionHelper::agent_principal( (int) ( $assoc_args['agent_id'] ?? 0 ) );
		$creator = PendingActionHelper::user_principal( (int) ( $assoc_args['user_id'] ?? 0 ) );
		$filters = $filters + array_filter(
			array(
				'agent'   => $agent,
				'creator' => $creator,
			)
		);

		if ( ! empty( $assoc_args['operator-wide'] ) ) {
			if ( ! PermissionHelper::can_manage() ) {
				WP_CLI::error( 'Viewing the actions of other users requires manage permissions.' );
			}
			return $filters;
		}

		$person = PendingActionHelper::user_principal( get_current_user_id() );
		return null === $person ? $filters : array( 'creator' => $person ) + $filters;
	}

	/**
	 * Output row for one action.
	 *
	 * @return array<string,mixed>
	 */
	private static function row( WP_Agent_Pending_Action $action ): array {
		$row                    = $action->to_array();
		$row['context']         = PendingActionHelper::context( $action );
		$row['created_at_iso']  = $action->get_created_at();
		$row['expires_at_iso']  = $action->get_expires_at();
		$row['resolved_at_iso'] = $action->get_resolved_at();

		return $row;
	}
}
