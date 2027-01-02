<?php
/**
 * Built-in per-site pending action store.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Approvals;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Agents API owns this table.

/**
 * Keeps pending actions and their audit trail in one table.
 *
 * The table is created by the first write. Until then every read is empty.
 *
 * Each saved change is announced once with a WordPress action. The update marks
 * its rows with a new token in `claim`, so only the caller that made the change
 * reads them back and announces them.
 *
 * @phpstan-type PendingActionRecord array{action:WP_Agent_Pending_Action,user_id:int,ability_name:string}
 */
final class WP_Agent_Table_Pending_Action_Store implements WP_Agent_Pending_Action_Store {
	public const TABLE_SUFFIX          = 'agents_api_pending_actions';
	public const SCHEMA_VERSION        = '3';
	public const SCHEMA_VERSION_OPTION = 'agents_api_pending_actions_schema_version';
	public const MAX_LIST_LIMIT        = 200;

	/** Stands for "no date", so due actions are found with one comparison. */
	private const NEVER = '9999-12-31 23:59:59';

	/** Seconds after which an apply that never reported back counts as failed. */
	private const APPLY_TIMEOUT = 86400;

	/** Filters matched exactly against a column of the same name. */
	private const EXACT_FILTERS = array( 'status', 'kind', 'agent', 'creator', 'session_id', 'resolver', 'workspace_type', 'workspace_id' );

	/**
	 * Database connection.
	 *
	 * @var \wpdb
	 */
	private \wpdb $db;

	/**
	 * Use the site's database unless another is given.
	 *
	 * @param \wpdb|null $database Database connection.
	 */
	public function __construct( ?\wpdb $database = null ) {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$this->db = $database ?? $wpdb;
	}

	/** Table name on this site. */
	public function table_name(): string {
		return $this->db->prefix . self::TABLE_SUFFIX;
	}

	/** Create or update the table once per schema version. */
	public function maybe_install_schema(): bool {
		if ( self::SCHEMA_VERSION === get_option( self::SCHEMA_VERSION_OPTION ) ) {
			return true;
		}
		if ( ! function_exists( 'dbDelta' ) && is_file( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			return false;
		}

		$table   = $this->table_name();
		$collate = $this->db->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 action_id varchar(191) NOT NULL,
 kind varchar(191) NOT NULL,
 status varchar(20) NOT NULL,
 agent varchar(191) NOT NULL DEFAULT '',
 creator varchar(191) NOT NULL DEFAULT '',
 user_id bigint(20) unsigned NOT NULL DEFAULT 0,
 session_id varchar(191) NOT NULL DEFAULT '',
 workspace_type varchar(191) NOT NULL DEFAULT '',
 workspace_id varchar(191) NOT NULL DEFAULT '',
 ability_name varchar(191) NOT NULL DEFAULT '',
 claim varchar(64) NOT NULL DEFAULT '',
 resolver varchar(191) NOT NULL DEFAULT '',
 created_at datetime NOT NULL,
 expires_at datetime NOT NULL,
 resolved_at datetime NOT NULL,
 proposal longtext NOT NULL,
 resolution longtext NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY action_id (action_id),
 KEY status_expires (status,expires_at),
 KEY claim (claim),
 KEY user_id (user_id),
 KEY session_id (session_id)
) {$collate};"
		);
		if ( $table !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) ) || array() === $this->results( $this->db->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'session_id' ) ) ) {
			return false;
		}
		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, true );
		return true;
	}

	/** {@inheritDoc} */
	public function store( WP_Agent_Pending_Action $action ): bool {
		return $this->propose( $action, '' );
	}

	/**
	 * Save a gated ability call. Approving it runs the ability with the action's `apply_input`.
	 *
	 * @param WP_Agent_Pending_Action $action       Proposed action.
	 * @param string                  $ability_name Ability the call was for.
	 */
	public function store_ability_call( WP_Agent_Pending_Action $action, string $ability_name ): bool {
		return $this->propose( $action, $ability_name );
	}

	/** {@inheritDoc} */
	public function get( string $action_id, bool $include_resolved = false ): ?WP_Agent_Pending_Action {
		$action = $this->find( $action_id )['action'] ?? null;
		return null === $action || ( ! $include_resolved && WP_Agent_Pending_Action_Status::is_terminal( $action->get_status() ) ) ? null : $action;
	}

	/**
	 * Bring in an existing action as it is, in any status. Nothing is announced.
	 *
	 * @param WP_Agent_Pending_Action $action Action from another store.
	 * @return bool|\WP_Error True when imported, false when the ID is already present and was left untouched.
	 */
	public function import( WP_Agent_Pending_Action $action ): bool|\WP_Error {
		if ( $this->has( $action->get_action_id() ) ) {
			return false;
		}
		// An apply without a date or resolver still has to be able to time out.
		$applying = WP_Agent_Pending_Action_Status::APPLYING === $action->get_status();
		$resolved = null === $action->get_resolved_at() ? null : self::datetime( $action->get_resolved_at() );
		$saved    = $this->insert(
			$action,
			self::user_id( $action->get_creator() ) ?? 0,
			array(
				'resolver'    => $action->get_resolver() ?? ( $applying ? 'system' : '' ),
				'resolved_at' => $resolved ?? ( $applying ? self::now() : self::NEVER ),
				'resolution'  => self::encode_resolution( $action->get_resolution_result(), $action->get_resolution_error(), $action->get_resolution_metadata() ),
			)
		);
		if ( $saved ) {
			return true;
		}
		// Another import may have saved it meanwhile.
		return $this->has( $action->get_action_id() ) ? false : new \WP_Error( 'agents_pending_action_not_imported', 'The action could not be saved. Check that its expiry is a date and that the database is available.', array( 'status' => 500 ) );
	}

	/**
	 * Get an action in any state, with who it was raised for and the ability it runs.
	 *
	 * @param string $action_id Action ID.
	 * @return PendingActionRecord|null
	 */
	public function find( string $action_id ): ?array {
		if ( ! $this->has_table() ) {
			return null;
		}
		$this->expire();
		return $this->rows( $this->db->prepare( 'SELECT * FROM %i WHERE action_id = %s', $this->table_name(), $action_id ) )[0] ?? null;
	}

	/** {@inheritDoc} */
	public function list( array $filters = array() ): array {
		return array_column( $this->find_all( $filters ), 'action' );
	}

	/**
	 * List actions, newest first.
	 *
	 * Filters: `status`, `kind`, `agent`, `creator`, `session_id`, `resolver`,
	 * `workspace_type`, `workspace_id`, `user_id` (who the action was raised for), `created_after`,
	 * `created_before`, `limit` (50 by default, at most 200) and `offset`.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return list<PendingActionRecord>
	 */
	public function find_all( array $filters = array() ): array {
		if ( ! $this->has_table() ) {
			return array();
		}
		$this->expire();
		$limit  = is_numeric( $filters['limit'] ?? null ) ? max( 1, min( self::MAX_LIST_LIMIT, (int) $filters['limit'] ) ) : 50;
		$offset = is_numeric( $filters['offset'] ?? null ) ? max( 0, (int) $filters['offset'] ) : 0;

		return $this->rows( $this->filtered( 'SELECT * FROM %i', $filters, ' ORDER BY id DESC LIMIT %d OFFSET %d', array( $limit, $offset ) ) );
	}

	/**
	 * Count actions by status and kind. Takes the filters of find_all().
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return array{total:int,by_status:array<string,int>,by_kind:array<string,int>}
	 */
	public function summary( array $filters = array() ): array {
		$summary = array(
			'total'     => 0,
			'by_status' => array(),
			'by_kind'   => array(),
		);
		if ( ! $this->has_table() ) {
			return $summary;
		}
		$this->expire();
		foreach ( $this->results( $this->filtered( 'SELECT status, kind, COUNT(*) AS total FROM %i', $filters, ' GROUP BY status, kind ORDER BY status, kind' ) ) as $row ) {
			$count                           = (int) self::text( $row, 'total' );
			$status                          = self::text( $row, 'status' );
			$kind                            = self::text( $row, 'kind' );
			$summary['total']               += $count;
			$summary['by_status'][ $status ] = ( $summary['by_status'][ $status ] ?? 0 ) + $count;
			$summary['by_kind'][ $kind ]     = ( $summary['by_kind'][ $kind ] ?? 0 ) + $count;
		}
		return $summary;
	}

	/**
	 * Take a pending, unexpired action. Of several simultaneous calls, one succeeds.
	 *
	 * @param string              $action_id Action ID.
	 * @param string              $status    `applying`, or `rejected` when nothing is left to do.
	 * @param string              $resolver  Who decided.
	 * @param array<string,mixed> $metadata  Private audit data about the decision.
	 * @return string|null Token for finish(), or null when the action could not be taken.
	 */
	public function claim( string $action_id, string $status, string $resolver, array $metadata = array() ): ?string {
		return $this->take( $action_id, $status, $resolver, self::encode_resolution( null, null, $metadata ) );
	}

	/**
	 * Record how a claimed action ended, and announce it. Works once per claim.
	 *
	 * @param string                          $claim    Token from claim().
	 * @param string                          $status   Terminal status.
	 * @param mixed                           $result   Result to keep.
	 * @param string|null                     $error    Error to keep.
	 * @param array<string,mixed>             $metadata Private audit data about the decision.
	 * @param WP_Agent_Approval_Decision|null $decision Decision to announce. Read from the status by default.
	 */
	public function finish( string $claim, string $status, mixed $result = null, ?string $error = null, array $metadata = array(), ?WP_Agent_Approval_Decision $decision = null ): bool {
		if ( '' === $claim ) {
			return false;
		}
		$mark  = self::token();
		$saved = 1 === $this->run(
			$this->db->prepare(
				'UPDATE %i SET status = %s, claim = %s, resolved_at = %s, resolution = %s WHERE claim = %s',
				$this->table_name(),
				$status,
				$mark,
				self::now(),
				self::encode_resolution( $result, $error, $metadata ),
				$claim
			)
		);
		// The claim already saved a rejection, so that is announced even when its handler's result can't be kept.
		$this->announce( $saved ? $mark : $claim, $decision );
		return $saved;
	}

	/** {@inheritDoc} */
	public function record_resolution( string $action_id, WP_Agent_Approval_Decision $decision, string $resolver, $result = null, ?string $error = null, array $metadata = array() ): bool {
		$status = WP_Agent_Pending_Action_Status::REJECTED;
		if ( $decision->is_accepted() ) {
			$status = null === $error ? WP_Agent_Pending_Action_Status::ACCEPTED : WP_Agent_Pending_Action_Status::FAILED;
		}
		$claim = $this->take( $action_id, $status, $resolver, self::encode_resolution( $result, $error, $metadata ) );
		if ( null === $claim ) {
			return false;
		}
		$this->announce( $claim, $decision );
		return true;
	}

	/** {@inheritDoc} */
	public function expire( ?string $before = null ): int {
		$boundary = self::datetime( $before ?? 'now' );
		if ( null === $boundary || ! $this->has_table() ) {
			return 0;
		}
		$mark    = self::token();
		$expired = (int) $this->run( $this->db->prepare( 'UPDATE %i SET status = %s, claim = %s, resolved_at = %s WHERE status = %s AND expires_at <= %s', $this->table_name(), WP_Agent_Pending_Action_Status::EXPIRED, $mark, self::now(), WP_Agent_Pending_Action_Status::PENDING, $boundary ) );
		// Replacing the claim makes this final: an apply that reports back later can't change it.
		$failed = (int) $this->run( $this->db->prepare( 'UPDATE %i SET status = %s, claim = %s WHERE status = %s AND resolved_at <= %s', $this->table_name(), WP_Agent_Pending_Action_Status::FAILED, $mark, WP_Agent_Pending_Action_Status::APPLYING, gmdate( 'Y-m-d H:i:s', time() - self::APPLY_TIMEOUT ) ) );
		if ( $expired + $failed > 0 ) {
			$this->announce( $mark );
		}
		return $expired;
	}

	/** Withdraw a pending action, keeping its row for audit. */
	public function delete( string $action_id ): bool {
		$user_id = get_current_user_id();
		return null !== $this->claim( $action_id, WP_Agent_Pending_Action_Status::DELETED, $user_id > 0 ? 'user:' . $user_id : 'system' );
	}

	/**
	 * Save a new action and announce it.
	 *
	 * @param WP_Agent_Pending_Action $action       Proposed action.
	 * @param string                  $ability_name Gated ability, or ''.
	 */
	private function propose( WP_Agent_Pending_Action $action, string $ability_name ): bool {
		if ( WP_Agent_Pending_Action_Status::PENDING !== $action->get_status() ) {
			return false;
		}

		// The person comes from the trusted execution, unless the host named one as creator.
		$principal = WP_Agent_Ability_Dispatcher::current_model_principal();
		$user_id   = null === $principal ? get_current_user_id() : $principal->acting_user_id;
		$creator   = $action->get_creator() ?? ( $user_id > 0 ? 'user:' . $user_id : null );
		$user_id   = self::user_id( $creator ) ?? $user_id;
		/**
		 * Filters the person a new action is raised for: they see it, may decide it, and it can be
		 * approved for them.
		 *
		 * For a host whose agent runs as one account whoever is asking. Return only a person the host
		 * itself knows asked, never one from a model or from ability input. Their permissions still
		 * decide what they may approve.
		 *
		 * @param int                     $user_id Who the action is raised for, or 0.
		 * @param WP_Agent_Pending_Action $action  Proposed action.
		 */
		$person = apply_filters( 'agents_pending_action_person', $user_id, $action );
		/** @var mixed $person A callback can return anything. */
		if ( is_int( $person ) && $person > 0 && $person !== $user_id ) {
			$user_id = $person;
			$creator = 'user:' . $person;
		}
		$agent = $action->get_agent() ?? ( WP_Agent_Ability_Dispatcher::current_model_call()['agent'] ?? '' );
		$agent = '' === $agent && null !== $principal ? $principal->effective_agent_id : $agent;

		$session_id = WP_Agent_Ability_Dispatcher::current_session_id();

		$action = WP_Agent_Pending_Action::from_array(
			array(
				'agent'      => '' === $agent ? null : $agent,
				'creator'    => $creator,
				'session_id' => $action->get_session_id() ?? ( '' === $session_id ? null : $session_id ),
			) + $action->to_array()
		);
		if ( ! $this->insert( $action, $user_id, array( 'ability_name' => $ability_name ) ) ) {
			return false;
		}
		try {
			/**
			 * Fires after the built-in store saved a new pending action.
			 *
			 * @param WP_Agent_Pending_Action $action Saved action.
			 */
			do_action( 'wp_agent_pending_action_stored', $action );
		} catch ( \Throwable $thrown ) {
			unset( $thrown ); // The action is saved, whatever a callback does.
		}
		return true;
	}

	/**
	 * Insert a row. An ID can be used once, so a decided action is never reopened.
	 *
	 * @param WP_Agent_Pending_Action $action  Action.
	 * @param int                     $user_id Who it was raised for, or 0.
	 * @param array<string,string>    $columns Values for columns that don't follow from the action.
	 */
	private function insert( WP_Agent_Pending_Action $action, int $user_id, array $columns ): bool {
		$expires_at = null === $action->get_expires_at() ? self::NEVER : self::datetime( $action->get_expires_at() );
		if ( null === $expires_at || ! $this->maybe_install_schema() ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() alters invalid text; what is approved must be exactly what was proposed.
		$json      = json_encode( $action->to_array(), JSON_PRESERVE_ZERO_FRACTION );
		$workspace = $action->get_workspace()?->to_array();

		return false !== $json && 1 === $this->db->insert(
			$this->table_name(),
			$columns + array(
				'action_id'      => $action->get_action_id(),
				'kind'           => $action->get_kind(),
				'status'         => $action->get_status(),
				'agent'          => (string) $action->get_agent(),
				'creator'        => (string) $action->get_creator(),
				'user_id'        => $user_id,
				'session_id'     => (string) $action->get_session_id(),
				'workspace_type' => $workspace['workspace_type'] ?? '',
				'workspace_id'   => $workspace['workspace_id'] ?? '',
				'created_at'     => self::datetime( $action->get_created_at() ) ?? self::now(),
				'expires_at'     => $expires_at,
				'resolved_at'    => self::NEVER,
				'proposal'       => $json,
				'resolution'     => '',
			)
		);
	}

	/**
	 * Move a pending, unexpired action to another status. Of several simultaneous calls, one succeeds.
	 *
	 * @param string $action_id  Action ID.
	 * @param string $status     New status.
	 * @param string $resolver   Who decided.
	 * @param string $resolution Encoded outcome.
	 * @return string|null Token marking the row, or null when the action could not be taken.
	 */
	private function take( string $action_id, string $status, string $resolver, string $resolution ): ?string {
		if ( ! $this->has_table() ) {
			return null;
		}
		$claim = self::token();
		$now   = self::now();
		$taken = $this->run(
			$this->db->prepare(
				'UPDATE %i SET status = %s, claim = %s, resolver = %s, resolved_at = %s, resolution = %s WHERE action_id = %s AND status = %s AND expires_at > %s',
				$this->table_name(),
				$status,
				$claim,
				$resolver,
				$now,
				$resolution,
				$action_id,
				WP_Agent_Pending_Action_Status::PENDING,
				$now
			)
		);
		return 1 === $taken ? $claim : null;
	}

	/**
	 * Announce the final outcomes this caller just saved.
	 *
	 * @param string                          $mark     Token the update put on its rows.
	 * @param WP_Agent_Approval_Decision|null $decision Decision, or null to read it from the status.
	 */
	private function announce( string $mark, ?WP_Agent_Approval_Decision $decision = null ): void {
		foreach ( $this->rows( $this->db->prepare( 'SELECT * FROM %i WHERE claim = %s ORDER BY id', $this->table_name(), $mark ) ) as $record ) {
			$action = $record['action'];
			$status = $action->get_status();
			try {
				if ( WP_Agent_Pending_Action_Status::EXPIRED === $status ) {
					/**
					 * Fires after the built-in store marked an undecided action as expired.
					 *
					 * @param WP_Agent_Pending_Action $action Expired action.
					 */
					do_action( 'wp_agent_pending_action_expired', $action );
				} elseif ( WP_Agent_Pending_Action_Status::is_terminal( $status ) ) {
					$rejected = WP_Agent_Pending_Action_Status::REJECTED === $status;
					/**
					 * Fires after the built-in store saved the final outcome of a decision.
					 *
					 * @param WP_Agent_Pending_Action    $action   Action with its final status (accepted, rejected or failed), result and error.
					 * @param WP_Agent_Approval_Decision $decision Decision.
					 * @param string                     $resolver Who decided.
					 */
					do_action( 'wp_agent_pending_action_resolved', $action, $decision ?? ( $rejected ? WP_Agent_Approval_Decision::rejected() : WP_Agent_Approval_Decision::accepted() ), (string) $action->get_resolver() );
				}
			} catch ( \Throwable $thrown ) {
				unset( $thrown ); // The change is saved, and the other actions still have to be announced.
			}
		}
	}

	/**
	 * Whether an action ID is in use. Unlike find(), this expires nothing.
	 *
	 * @phpstan-impure
	 * @param string $action_id Action ID.
	 */
	private function has( string $action_id ): bool {
		return $this->has_table() && array() !== $this->results( $this->db->prepare( 'SELECT id FROM %i WHERE action_id = %s', $this->table_name(), $action_id ) );
	}

	/** Whether the first write has created the table. Brings an older table up to date. */
	private function has_table(): bool {
		return false !== get_option( self::SCHEMA_VERSION_OPTION, false ) && $this->maybe_install_schema();
	}

	/**
	 * Prepare a query with filters.
	 *
	 * @param literal-string      $select  Query up to the conditions, with one %i for the table.
	 * @param array<string,mixed> $filters Filters.
	 * @param literal-string      $suffix  Query after the conditions.
	 * @param array<int,mixed>    $args    Values for the suffix.
	 */
	private function filtered( string $select, array $filters, string $suffix, array $args = array() ): ?string {
		$where  = array( '1 = 1' );
		$values = array( $this->table_name() );
		foreach ( self::EXACT_FILTERS as $column ) {
			if ( is_scalar( $filters[ $column ] ?? null ) && '' !== (string) $filters[ $column ] ) {
				$where[]  = '%i = %s';
				$values[] = $column;
				$values[] = (string) $filters[ $column ];
			}
		}
		if ( is_numeric( $filters['user_id'] ?? null ) ) {
			$where[]  = 'user_id = %d';
			$values[] = (int) $filters['user_id'];
		}
		foreach ( array(
			'created_after'  => 'created_at > %s',
			'created_before' => 'created_at < %s',
		) as $filter => $condition ) {
			$boundary = is_string( $filters[ $filter ] ?? null ) ? self::datetime( $filters[ $filter ] ) : null;
			if ( null !== $boundary ) {
				$where[]  = $condition;
				$values[] = $boundary;
			}
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built from fixed fragments; every value is a placeholder.
		return $this->db->prepare( $select . ' WHERE ' . implode( ' AND ', $where ) . $suffix, ...$values, ...$args );
	}

	/**
	 * Run a write.
	 *
	 * @param string|null $query Prepared query.
	 * @return int|bool Rows changed, or false on failure.
	 */
	private function run( ?string $query ): int|bool {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers prepare the query.
		return null === $query ? false : $this->db->query( $query );
	}

	/**
	 * Read raw rows.
	 *
	 * @param string|null $query Prepared query.
	 * @return array<mixed>
	 */
	private function results( ?string $query ): array {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers prepare the query.
		return null === $query ? array() : ( $this->db->get_results( $query, ARRAY_A ) ?? array() );
	}

	/**
	 * Read actions.
	 *
	 * @param string|null $query Prepared query.
	 * @return list<PendingActionRecord>
	 */
	private function rows( ?string $query ): array {
		$records = array();
		foreach ( $this->results( $query ) as $row ) {
			$status   = self::text( $row, 'status' );
			$proposal = self::decode( self::text( $row, 'proposal' ) );
			$record   = array(
				'user_id'      => (int) self::text( $row, 'user_id' ),
				'ability_name' => self::text( $row, 'ability_name' ),
			);
			// Only an import saves an action that isn't pending. Until its status changes, it is returned as it came.
			if ( WP_Agent_Pending_Action_Status::PENDING !== $status && ( $proposal['status'] ?? null ) === $status ) {
				$records[] = array( 'action' => WP_Agent_Pending_Action::from_array( $proposal ) ) + $record;
				continue;
			}
			$resolver   = self::text( $row, 'resolver' );
			$resolution = self::decode( self::text( $row, 'resolution' ) );
			$error      = $resolution['error'] ?? null;
			if ( null === $error && WP_Agent_Pending_Action_Status::FAILED === $status ) {
				$error = 'Applying the action did not finish, so its outcome is unknown.';
			}
			$records[] = array(
				'action' => WP_Agent_Pending_Action::from_array(
					array(
						'status'              => $status,
						'resolver'            => '' === $resolver ? null : $resolver,
						'resolved_at'         => WP_Agent_Pending_Action_Status::is_terminal( $status ) ? str_replace( ' ', 'T', self::text( $row, 'resolved_at' ) ) . 'Z' : null,
						'resolution_result'   => $resolution['result'] ?? null,
						'resolution_error'    => $error,
						'resolution_metadata' => $resolution['metadata'] ?? array(),
					) + $proposal
				),
			) + $record;
		}
		return $records;
	}

	/**
	 * Read a column as text.
	 *
	 * @param mixed  $row    Database row.
	 * @param string $column Column name.
	 */
	private static function text( mixed $row, string $column ): string {
		$value = is_array( $row ) ? ( $row[ $column ] ?? '' ) : '';
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Encode an outcome. An unencodable result is dropped so the outcome itself is still recorded.
	 *
	 * @param mixed               $result   Result.
	 * @param string|null         $error    Error.
	 * @param array<string,mixed> $metadata Metadata.
	 */
	private static function encode_resolution( mixed $result, ?string $error, array $metadata ): string {
		$error = null === $error || '' !== trim( $error ) ? $error : 'Unknown error.';
		$json  = wp_json_encode( compact( 'result', 'error', 'metadata' ) );
		return false !== $json ? $json : (string) wp_json_encode( compact( 'error' ) );
	}

	/**
	 * Decode a stored JSON object.
	 *
	 * @param string $json JSON.
	 * @return array<string,mixed>
	 */
	private static function decode( string $json ): array {
		$value = json_decode( $json, true );
		/** @var array<string,mixed> $value */
		$value = is_array( $value ) ? $value : array();
		return $value;
	}

	/**
	 * Read the person out of a `user:<id>` creator.
	 *
	 * @param string|null $creator Creator.
	 */
	private static function user_id( ?string $creator ): ?int {
		return preg_match( '/^user:([1-9]\d*)$/', (string) $creator, $matches ) ? (int) $matches[1] : null;
	}

	/** New token for the `claim` column. */
	private static function token(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/** Current UTC time. */
	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Convert a timestamp to a UTC column value.
	 *
	 * @param string $time Timestamp.
	 * @return string|null Null when it is not a date.
	 */
	private static function datetime( string $time ): ?string {
		$timestamp = strtotime( $time );
		return false === $timestamp ? null : gmdate( 'Y-m-d H:i:s', $timestamp );
	}
}
