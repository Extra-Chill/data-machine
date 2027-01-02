<?php
/**
 * Early recovery of Action Scheduler claims whose process has died.
 *
 * The branch reaper window protects long-running branches for an hour, which
 * also leaves the work of a killed process stuck for an hour, counted against
 * the concurrent-batch limit. With the opt-in `recover_dead_process_claims`
 * feature, every claim gets one small owner record while it is live, and each
 * queue run first recovers the claims whose owner is certainly gone. Anything
 * uncertain keeps the reaper window.
 *
 * Record lifecycle, one non-autoloaded option row per claim:
 *
 *   - Written when the claim is staked, by the claiming process itself and
 *     before any action joins the claim. Action Scheduler passes the claim id to
 *     its `action_scheduler_claim_actions_order_by` filter at exactly that point.
 *   - Deleted once the claim has no pending or in-progress action left: checked
 *     when the process stakes its next claim, when the queue run ends, and on
 *     shutdown. A request that exits halfway through an action therefore leaves
 *     its record behind, which is what makes the claim recoverable.
 *   - Deleted when a process that did not stake the claim runs one of its
 *     actions ("Run" in the admin list, `wp action-scheduler action run`): the
 *     owner's fate then says nothing about that action.
 *
 * Rows are read and written through `$wpdb` only, because the decisions depend
 * on compare-and-set semantics that the options cache cannot give.
 *
 * @package AgentsAPI
 * @since   0.65.0
 */

namespace AgentsAPI\AI\Workflows;

defined( 'ABSPATH' ) || exit;

/**
 * Records claim owners and recovers the claims of dead ones.
 */
final class WP_Agent_Action_Scheduler_Claim_Recovery {

	/** Option-name prefix of the owner records; the claim id is appended. */
	public const OPTION_PREFIX = 'agents_as_claim_owner_';

	/**
	 * Records written by this request: blog id => claim id => stored value.
	 *
	 * @var array<int, array<int, string>>
	 */
	private static array $owned = array();

	/**
	 * Register (or remove) the callbacks.
	 *
	 * @param bool $enabled Whether the feature is enabled for the current blog.
	 * @return void
	 */
	public static function apply( bool $enabled ): void {
		$callbacks = array(
			// Before Action Scheduler's own cleaner and concurrent-batch check.
			array( 'action_scheduler_before_process_queue', 'recover', 0, 0 ),
			array( 'action_scheduler_claim_actions_order_by', 'record_claim', 10, 2 ),
			array( 'action_scheduler_before_execute', 'disown_foreign_execution', 0, 1 ),
			array( 'action_scheduler_after_process_queue', 'forget_finished_claims', 10, 0 ),
			// After Action Scheduler's fatal-error monitor has released the claim.
			array( 'shutdown', 'forget_finished_claims', 100, 0 ),
		);
		foreach ( $callbacks as list( $hook, $method, $priority, $accepted_args ) ) {
			$callback = array( self::class, $method );
			$hooked   = false !== has_filter( $hook, $callback );
			if ( $enabled && ! $hooked ) {
				add_filter( $hook, $callback, $priority, $accepted_args );
			} elseif ( ! $enabled && $hooked ) {
				remove_filter( $hook, $callback, $priority );
			}
		}

		// The WP-CLI runner checks the concurrent-batch limit before it fires
		// `action_scheduler_before_process_queue`. WP-CLI hooks cannot be removed;
		// recover() checks the feature itself.
		static $cli_hooked = false;
		if ( $enabled && ! $cli_hooked && defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			$cli_hooked = true;
			\WP_CLI::add_hook(
				'before_invoke:action-scheduler run',
				static function (): void {
					self::recover();
				}
			);
		}
	}

	/**
	 * Record this process as the owner of the claim being staked.
	 *
	 * @param mixed $order_by Order-by clause, returned unchanged.
	 * @param mixed $claim_id Claim id (Action Scheduler 3.8.3 and later).
	 * @return mixed
	 */
	public static function record_claim( $order_by, $claim_id = 0 ) {
		global $wpdb;

		$claim_id = is_numeric( $claim_id ) ? (int) $claim_id : 0;
		if ( $claim_id <= 0 || ! $wpdb instanceof \wpdb || ! self::is_enabled() ) {
			return $order_by;
		}

		// Staking another claim normally means the previous one was released.
		self::forget_finished_claims();

		$owner = WP_Agent_Process_Identity::current();
		$value = null === $owner ? false : wp_json_encode( $owner );
		if ( false === $value ) {
			return $order_by;
		}

		$written = $wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => self::OPTION_PREFIX . $claim_id,
				'option_value' => $value,
				'autoload'     => 'no',
			)
		);
		if ( false !== $written ) {
			self::$owned[ self::blog_id() ][ $claim_id ] = $value;
		}
		return $order_by;
	}

	/**
	 * Drop the owner record of a claim when another process runs its action.
	 *
	 * Runs before the action's status changes, which {@see self::recover_claim()}
	 * relies on.
	 *
	 * @param mixed $action_id Action about to be executed.
	 * @return void
	 */
	public static function disown_foreign_execution( $action_id ): void {
		global $wpdb;

		if ( ! is_numeric( $action_id ) || ! $wpdb instanceof \wpdb || ! self::is_enabled() || ! self::is_available() ) {
			return;
		}
		$claim_id = (int) \ActionScheduler::store()->get_claim_id( (int) $action_id );
		if ( $claim_id > 0 && ! isset( self::$owned[ self::blog_id() ][ $claim_id ] ) ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => self::OPTION_PREFIX . $claim_id ) );
		}
	}

	/**
	 * Delete this request's records whose claims have no work left.
	 *
	 * @return void
	 */
	public static function forget_finished_claims(): void {
		$blog_id = self::blog_id();
		if ( empty( self::$owned[ $blog_id ] ) || ! self::is_available() ) {
			return;
		}
		foreach ( self::$owned[ $blog_id ] as $claim_id => $value ) {
			if ( ! self::has_open_actions( $claim_id ) ) {
				self::delete_record( $claim_id, $value );
				unset( self::$owned[ $blog_id ][ $claim_id ] );
			}
		}
	}

	/**
	 * Recover every claim whose owner is certainly gone.
	 *
	 * @return void
	 */
	public static function recover(): void {
		if ( ! self::is_enabled() || ! self::is_available() ) {
			return;
		}
		foreach ( self::records() as $claim_id => $value ) {
			try {
				$owner = json_decode( $value, true );
				$owner = is_array( $owner ) ? $owner : array();
				$state = WP_Agent_Process_Identity::state( $owner );
				if ( WP_Agent_Process_Identity::STATE_GONE === $state || WP_Agent_Process_Identity::STATE_FINISHED === $state ) {
					self::recover_claim( $claim_id, $value, $owner, $state );
				} elseif ( WP_Agent_Process_Identity::STATE_UNKNOWN === $state && ! self::has_open_actions( $claim_id ) ) {
					// Left by a host that no longer exists; the reaper window has passed.
					self::delete_record( $claim_id, $value );
				}
			} catch ( \Throwable $error ) {
				// One claim must not stop the queue run. Its record stays, so a later
				// run retries, and the reaper window still applies.
				unset( $error );
			}
		}
	}

	/**
	 * Recover one claim, unless another process gets to it first.
	 *
	 * @param int          $claim_id Claim id.
	 * @param string       $value    Stored record of the dead owner.
	 * @param array<mixed> $owner    Decoded record.
	 * @param string       $state    Why the owner is considered dead.
	 * @return void
	 */
	private static function recover_claim( int $claim_id, string $value, array $owner, string $state ): void {
		$heir = WP_Agent_Process_Identity::current();
		$mine = null === $heir ? false : wp_json_encode( $heir );
		// Take the record over instead of deleting it: exactly one process can, and
		// if that one dies halfway, it is itself found as a dead owner.
		if ( false === $mine || ! self::replace_record( $claim_id, $value, $mine ) ) {
			return;
		}
		self::$owned[ self::blog_id() ][ $claim_id ] = $mine;

		$store   = \ActionScheduler::store();
		$pending = self::claimed_actions( $claim_id, \ActionScheduler_Store::STATUS_PENDING );
		$running = self::claimed_actions( $claim_id, \ActionScheduler_Store::STATUS_RUNNING );

		// disown_foreign_execution() deletes the record before the action's status
		// changes, so if any of these runs in a foreign process, the record is gone.
		if ( ( self::records()[ $claim_id ] ?? '' ) !== $mine ) {
			unset( self::$owned[ self::blog_id() ][ $claim_id ] );
			return;
		}

		$reason = sprintf(
			WP_Agent_Process_Identity::STATE_FINISHED === $state
				? 'the request in process %1$d on %2$s ended without finishing its claim %3$d'
				: 'process %1$d on %2$s died while holding claim %3$d',
			is_int( $owner['pid'] ?? null ) ? $owner['pid'] : 0,
			is_string( $owner['host'] ?? null ) ? $owner['host'] : '',
			$claim_id
		);

		try {
			$store->release_claim( new \ActionScheduler_ActionClaim( (string) $claim_id, $pending ) );
			foreach ( $pending as $action_id ) {
				self::log( $action_id, sprintf( 'action released: %s', $reason ) );
			}
		} finally {
			foreach ( $running as $action_id ) {
				self::fail_action( $action_id, $reason );
			}
		}
		self::forget_finished_claims();
	}

	/**
	 * Give an interrupted action the outcome of Action Scheduler's own
	 * `ActionScheduler_QueueCleaner::mark_failures()`: failed, never re-run, and
	 * announced through `action_scheduler_failed_action`.
	 *
	 * @param int    $action_id Action id.
	 * @param string $reason    Why it is considered interrupted.
	 * @return void
	 */
	private static function fail_action( int $action_id, string $reason ): void {
		$store = \ActionScheduler::store();
		try {
			// For an action that has started, this is when it did.
			$started = $store->get_date( $action_id );
			$elapsed = $started instanceof \DateTimeInterface ? max( 0, time() - $started->getTimestamp() ) : 0;
			$store->mark_failure( $action_id );
		} catch ( \Throwable $error ) {
			// Still in progress, so the claim's record stays and a later run retries.
			unset( $error );
			return;
		}
		self::log( $action_id, sprintf( 'action interrupted: %s', $reason ) );

		/** This action is documented in Action Scheduler's ActionScheduler_QueueCleaner. */
		do_action( 'action_scheduler_failed_action', $action_id, $elapsed );
	}

	/**
	 * Write an action log entry. A logging failure must not interrupt recovery.
	 *
	 * @param int    $action_id Action id.
	 * @param string $message   Message.
	 * @return void
	 */
	private static function log( int $action_id, string $message ): void {
		try {
			\ActionScheduler::logger()->log( (string) $action_id, $message );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Whether a claim still holds pending or in-progress actions.
	 *
	 * @param int $claim_id Claim id.
	 * @return bool
	 */
	private static function has_open_actions( int $claim_id ): bool {
		return array() !== self::claimed_actions(
			$claim_id,
			array( \ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING ),
			1
		);
	}

	/**
	 * Ids of a claim's actions in the given status.
	 *
	 * @param int                      $claim_id Claim id.
	 * @param string|array<int,string> $status   Status or statuses.
	 * @param int                      $limit    Maximum number of ids, or -1 for all.
	 * @return array<int,int>
	 */
	private static function claimed_actions( int $claim_id, $status, int $limit = -1 ): array {
		$ids = \ActionScheduler::store()->query_actions(
			array(
				'status'   => $status,
				'claimed'  => $claim_id,
				'per_page' => $limit,
				'orderby'  => 'none',
			)
		);
		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * All owner records of the current blog.
	 *
	 * @return array<int,string> Claim id => stored value.
	 */
	private static function records(): array {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			return array();
		}
		$query = $wpdb->prepare(
			'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( self::OPTION_PREFIX ) . '%'
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is built by $wpdb->prepare() above.
		$rows    = is_string( $query ) ? $wpdb->get_results( $query, ARRAY_A ) : null;
		$records = array();
		foreach ( $rows ?? array() as $row ) {
			if ( ! is_string( $row['option_name'] ?? null ) || ! is_string( $row['option_value'] ?? null ) ) {
				continue;
			}
			$claim_id = substr( $row['option_name'], strlen( self::OPTION_PREFIX ) );
			if ( ctype_digit( $claim_id ) ) {
				$records[ (int) $claim_id ] = $row['option_value'];
			}
		}
		return $records;
	}

	/**
	 * Atomically replace a record that still has the expected value.
	 *
	 * @param int    $claim_id Claim id.
	 * @param string $expected Value the decision was based on.
	 * @param string $value    New value.
	 * @return bool Whether this process replaced it.
	 */
	private static function replace_record( int $claim_id, string $expected, string $value ): bool {
		global $wpdb;
		return $wpdb instanceof \wpdb && 1 === $wpdb->update(
			$wpdb->options,
			array( 'option_value' => $value ),
			array(
				'option_name'  => self::OPTION_PREFIX . $claim_id,
				'option_value' => $expected,
			)
		);
	}

	/**
	 * Delete a record that still has the expected value.
	 *
	 * @param int    $claim_id Claim id.
	 * @param string $expected Value the decision was based on.
	 * @return void
	 */
	private static function delete_record( int $claim_id, string $expected ): void {
		global $wpdb;
		if ( $wpdb instanceof \wpdb ) {
			$wpdb->delete(
				$wpdb->options,
				array(
					'option_name'  => self::OPTION_PREFIX . $claim_id,
					'option_value' => $expected,
				)
			);
		}
	}

	/**
	 * Whether the feature is on for the current blog, which may have been
	 * switched since registration.
	 *
	 * @return bool
	 */
	private static function is_enabled(): bool {
		return WP_Agent_Action_Scheduler_Runner_Policy::recover_dead_process_claims();
	}

	/**
	 * Whether Action Scheduler's store can be used.
	 *
	 * @return bool
	 */
	private static function is_available(): bool {
		return class_exists( '\ActionScheduler' ) && \ActionScheduler::is_initialized();
	}

	/**
	 * Current blog id.
	 *
	 * @return int
	 */
	private static function blog_id(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	}
}
