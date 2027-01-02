<?php
/**
 * Generic chat run-control primitives.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI;

use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Events;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Transcript_Visibility;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

use function AgentsAPI\AI\Connectors\agents_chat_waiting_input_allowed;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_row_owner;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_session_matches_workspace;

defined( 'ABSPATH' ) || exit;

/**
 * Shared helpers for canonical chat run-control contracts.
 */
class WP_Agent_Chat_Run_Control {

	public const STATUS_QUEUED               = 'queued';
	public const STATUS_RUNNING              = 'running';
	public const STATUS_CANCELLING           = 'cancelling';
	public const STATUS_CANCELLED            = 'cancelled';
	public const STATUS_COMPLETED            = 'completed';
	public const STATUS_FAILED               = 'failed';
	public const STATUS_RUNTIME_TOOL_PENDING = 'runtime_tool_pending';
	public const STATUS_APPROVAL_REQUIRED    = 'approval_required';
	public const STATUS_BUDGET_EXCEEDED      = 'budget_exceeded';
	public const STATUS_STALLED              = 'stalled';
	public const STATUS_INTERRUPTED          = 'interrupted';
	public const STATUS_WAITING_FOR_AGENT    = 'waiting_for_agent';
	private const WAIT_GRACE_SECONDS         = 300;
	private const MAX_WAIT_REQUESTS          = 100;
	private const SEND_HOLD_SECONDS          = 900;
	private const OPTION_KEY                 = 'agents_api_chat_run_control';

	/** Maximum length of a client-addressable chat run ID. */
	public const MAX_RUN_ID_LENGTH = 128;

	/** JSON Schema pattern for client-addressable chat run IDs. */
	public const RUN_ID_PATTERN = '^[A-Za-z0-9_.:-]{1,128}$';

	/** Terminal runs older than this many seconds are evicted from run-control state. */
	public const TERMINAL_RUN_RETENTION_SECONDS = 86400;

	/** Maximum number of terminal runs retained in run-control state. */
	public const MAX_TERMINAL_RUNS = 100;

	/** Seconds a run waits for an agent that can't be reached before it ends as failed. */
	public const WAITING_FOR_AGENT_SECONDS = 86400;

	/** `metadata.failure.code` of a run whose agent stayed away that long. */
	public const FAILURE_NO_ANSWER = 'agent_did_not_answer';

	/** Maximum encoded size in bytes of one queued message item. */
	public const MAX_QUEUED_ITEM_BYTES = 65536;

	/** Maximum number of queued messages per session. */
	public const MAX_QUEUED_ITEMS_PER_SESSION = 20;

	/** Maximum encoded size in bytes of all queued messages. */
	public const MAX_QUEUED_TOTAL_BYTES = 1048576;

	/** @var array<string,string> */
	private static array $active_claim_tokens = array();

	/** @return string[] */
	public static function statuses(): array {
		return array(
			self::STATUS_QUEUED,
			self::STATUS_RUNNING,
			self::STATUS_CANCELLING,
			self::STATUS_CANCELLED,
			self::STATUS_COMPLETED,
			self::STATUS_FAILED,
			self::STATUS_RUNTIME_TOOL_PENDING,
			self::STATUS_APPROVAL_REQUIRED,
			self::STATUS_BUDGET_EXCEEDED,
			self::STATUS_STALLED,
			self::STATUS_INTERRUPTED,
			self::STATUS_WAITING_FOR_AGENT,
		);
	}

	/**
	 * Resolve canonical workspace, principal, and conversation store context.
	 *
	 * @param array<mixed> $input Ability input.
	 * @param bool $allow_member_append Resolve shared session ownership for dispatch or enqueue.
	 * @return array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store}|\WP_Error
	 */
	public static function context_from_input( array $input, bool $allow_member_append = false ) {
		$workspace = null;
		if ( array_key_exists( 'workspace', $input ) ) {
			if ( ! is_array( $input['workspace'] ) ) {
				return new \WP_Error( 'agents_chat_run_invalid_workspace', 'workspace must be a canonical workspace object.' );
			}
			try {
				$workspace = WP_Agent_Workspace_Scope::from_array( WP_Agent_Run_Control::string_keyed_array( $input['workspace'] ) );
			} catch ( \InvalidArgumentException $error ) {
				return new \WP_Error( 'agents_chat_run_invalid_workspace', $error->getMessage() );
			}
		}

		// Identity comes from server-side state only. An in-process principal
		// object is honored; serializable (array) principals in input are not.
		$principal = null;
		try {
			if ( ( $input['principal'] ?? null ) instanceof WP_Agent_Execution_Principal ) {
				$principal = $input['principal'];
			} else {
				$request_context = WP_Agent_Run_Control::string_keyed_array( $input );
				unset( $request_context['principal'] );
				$request_context['request_context'] = WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST;
				$principal                          = WP_Agent_Execution_Principal::resolve( $request_context );
			}
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'agents_chat_run_invalid_principal', $error->getMessage() );
		}

		if ( ! $principal instanceof WP_Agent_Execution_Principal ) {
			$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			if ( $user_id > 0 ) {
				$agent     = self::string_value( $input['agent'] ?? '__wordpress_user__' );
				$principal = WP_Agent_Execution_Principal::user_session( $user_id, '' !== $agent ? $agent : '__wordpress_user__' );
			}
		}

		$owner      = $principal instanceof WP_Agent_Execution_Principal ? $principal->conversation_owner() : null;
		$store      = WP_Agent_Conversation_Sessions::get_store( WP_Agent_Run_Control::string_keyed_array( $input ) );
		$session_id = self::string_value( $input['session_id'] ?? '' );
		if ( $allow_member_append && '' !== $session_id && null !== $store && $principal instanceof WP_Agent_Execution_Principal ) {
			$site_scope = $workspace ?? WP_Agent_Workspace_Scope::from_parts( 'site', function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : 'default' );
			$owner      = WP_Agent_Conversation_Sessions::member_session_owner( $store, $session_id, $site_scope, $principal ) ?? $owner;
		}
		$claimed_owner = is_array( $input['session_owner'] ?? null ) ? WP_Agent_Run_Control::string_keyed_array( $input['session_owner'] ) : null;
		if ( is_array( $claimed_owner ) ) {
			$claimed_owner = array(
				'type' => sanitize_key( self::string_value( $claimed_owner['type'] ?? '' ) ),
				'key'  => trim( self::string_value( $claimed_owner['key'] ?? '' ) ),
			);
			if ( '' === $claimed_owner['type'] || '' === $claimed_owner['key'] ) {
				return new \WP_Error( 'agents_chat_run_invalid_owner', 'session_owner type and key are required.' );
			}
			if ( is_array( $owner ) && $claimed_owner !== $owner ) {
				return new \WP_Error( 'agents_chat_run_owner_forbidden', 'session_owner must match the authenticated conversation principal.' );
			}
			$owner = $owner ?? $claimed_owner;
		}

		if ( $workspace instanceof WP_Agent_Workspace_Scope && ! is_array( $owner ) ) {
			return new \WP_Error( 'agents_chat_run_owner_required', 'Explicit workspace run control requires an authenticated conversation owner.' );
		}
		if ( $workspace instanceof WP_Agent_Workspace_Scope && ! WP_Agent_Run_Control::supports_workspace_state() ) {
			return new \WP_Error( 'agents_chat_run_workspace_unsupported', 'The registered run-control store does not support explicit workspaces.' );
		}

		return array(
			'workspace'          => $workspace,
			'owner'              => $owner,
			'principal'          => $principal,
			'conversation_store' => $store,
		);
	}

	/**
	 * Whether a run ID is acceptable as a client-addressable chat run key.
	 */
	public static function is_valid_run_id( string $run_id ): bool {
		return 1 === preg_match( '/' . self::RUN_ID_PATTERN . '/D', $run_id );
	}

	/**
	 * Return an invalid-run-id error, or null when the run ID is acceptable.
	 */
	public static function run_id_error( string $run_id ): ?\WP_Error {
		if ( self::is_valid_run_id( $run_id ) ) {
			return null;
		}

		return new \WP_Error(
			'agents_chat_run_invalid_run_id',
			sprintf( 'run_id must be 1-%d characters of letters, digits, "_", ".", ":" or "-".', self::MAX_RUN_ID_LENGTH ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Generate an opaque client-addressable run ID.
	 */
	public static function generate_run_id( string $prefix = 'run_' ): string {
		return WP_Agent_Run_Control::generate_run_id( $prefix );
	}

	public static function activate_run_claim( string $run_id, string $claim_token ): void {
		self::$active_claim_tokens[ $run_id ] = $claim_token;
	}

	/** Check that a runtime input belongs to the in-process claimed turn. */
	public static function is_active_run_claim( mixed $run_id, mixed $claim_token ): bool {
		return is_string( $run_id ) && is_string( $claim_token ) && isset( self::$active_claim_tokens[ $run_id ] ) && hash_equals( self::$active_claim_tokens[ $run_id ], $claim_token );
	}

	/** @param array<string,mixed> $run Stored run. */
	private static function tracks_reply( array $run ): bool {
		$metadata = $run['metadata'] ?? null;
		return is_array( $metadata ) && ( ! empty( $metadata['a2a_turn'] ) || ! empty( $metadata['routed_turn'] ) );
	}

	public static function deactivate_run_claim( string $run_id, string $claim_token ): void {
		if ( isset( self::$active_claim_tokens[ $run_id ] ) && hash_equals( self::$active_claim_tokens[ $run_id ], $claim_token ) ) {
			unset( self::$active_claim_tokens[ $run_id ] );
		}
	}

	/**
	 * Normalize a run status payload returned by a runtime.
	 *
	 * @param array<string,mixed> $run Raw run status.
	 * @return array<string,mixed>
	 */
	public static function normalize_run( array $run ): array {
		$run_id     = trim( self::string_value( $run['run_id'] ?? null ) );
		$session_id = trim( self::string_value( $run['session_id'] ?? null ) );
		$status     = self::normalize_status( $run['status'] ?? self::STATUS_RUNNING );

		if ( '' === $run_id ) {
			throw new \InvalidArgumentException( 'run_id must be a non-empty string' );
		}

		if ( '' === $session_id ) {
			throw new \InvalidArgumentException( 'session_id must be a non-empty string' );
		}

		$normalized = array(
			'run_id'     => $run_id,
			'session_id' => $session_id,
			'status'     => $status,
			'started_at' => self::string_value( $run['started_at'] ?? null ),
			'updated_at' => self::string_value( $run['updated_at'] ?? null ),
			'metadata'   => isset( $run['metadata'] ) && is_array( $run['metadata'] ) ? $run['metadata'] : array(),
		);

		unset( $normalized['metadata']['_send_source'], $normalized['metadata']['_send_origin'], $normalized['metadata']['_send_chain'], $normalized['metadata']['_send_callback'], $normalized['metadata']['_send_callback_for'] );

		if ( isset( $run['queued_message_id'] ) ) {
			$normalized['queued_message_id'] = self::string_value( $run['queued_message_id'] );
		}

		if ( isset( $run['position'] ) ) {
			$normalized['position'] = max( 0, self::int_value( $run['position'] ) );
		}

		if ( isset( $run['cancelled'] ) ) {
			$normalized['cancelled'] = (bool) $run['cancelled'];
		}

		return $normalized;
	}

	/**
	 * Normalize status values while keeping the public vocabulary bounded.
	 */
	public static function normalize_status( mixed $status ): string {
		$status = WP_Agent_Run_Control::normalize_status( $status );
		return in_array( $status, self::statuses(), true ) ? $status : self::STATUS_RUNNING;
	}

	/**
	 * Start or update an addressable chat run in the default store.
	 *
	 * An agent has one active run per session. Different agents, named by the
	 * `agent` metadata, can work at the same time; a run without one has the
	 * session to itself. An agent that others call back waits until every agent
	 * it called on is done.
	 *
	 * @param string              $run_id     Run ID.
	 * @param string              $session_id Session ID.
	 * @param array<string,mixed> $metadata   Run metadata.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @param array{entry?:array<string,mixed>,append:callable(callable(\Closure():void):void):bool,target?:callable(callable(\Closure():void):void):(string|\WP_Error)}|null $pending Routed ingress. The entry is the turn that waits when its agent is busy; target can save to the source and resolve the session to claim.
	 * @return array<string,mixed>|\WP_Error Normalized run or queued ingress receipt.
	 */
	public static function start_run( string $run_id, string $session_id, array $metadata = array(), ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null, ?WP_Agent_Conversation_Store $conversation_store = null, ?array $pending = null ) {
		$invalid = self::run_id_error( $run_id );
		if ( $invalid instanceof \WP_Error ) {
			return $invalid;
		}
		$canonical_owner = self::session_owner_fingerprint( $session_id, $workspace, $owner, $conversation_store );
		if ( $canonical_owner instanceof \WP_Error ) {
			return $canonical_owner;
		}
		$claim_token = trim( self::string_value( $metadata['_claim_token'] ?? '' ) );
		if ( '' === $claim_token && 'conversation_loop' === self::string_value( $metadata['source'] ?? '' ) ) {
			$claim_token = self::$active_claim_tokens[ $run_id ] ?? '';
		}
		$lease = max( 0, self::int_value( $metadata['_lease_seconds'] ?? 0 ) );
		unset( $metadata['_claim_token'], $metadata['_lease_seconds'] );

		/** Filter the maximum number of turns that can wait for one run. */
		$cap     = null === $pending ? 0 : max( 0, self::int_value( apply_filters( 'agents_chat_pending_message_limit', self::MAX_QUEUED_ITEMS_PER_SESSION, $session_id ) ) );
		$publish = null;
		$defer   = static function ( \Closure $notify ) use ( &$publish ): void {
			$publish = $notify;
		};
		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $session_id, $metadata, $canonical_owner, $claim_token, $lease, $pending, $cap, $defer ): array {
					$existing = $state['runs'][ $run_id ] ?? null;
					foreach ( $state['runs'] as $other ) {
						$released = is_array( $other['_released_turns'] ?? null ) ? $other['_released_turns'] : array();
						if ( is_array( $released[ $run_id ] ?? null ) && ! empty( $released[ $run_id ]['input_claimed'] ) ) {
							return array(
								'state'  => $state,
								'result' => new \WP_Error( 'agents_chat_run_already_started', 'The run_id has already been claimed as chat run input.' ),
							);
						}
					}
					if ( is_array( $existing ) && ! self::fingerprint_matches( $existing['_owner'] ?? null, $canonical_owner ) ) {
						return array(
							'state'  => $state,
							'result' => new \WP_Error( 'agents_chat_run_owner_forbidden', 'The run_id is already bound to another session or owner.' ),
						);
					}
					$suspended = array( self::STATUS_RUNTIME_TOOL_PENDING, self::STATUS_APPROVAL_REQUIRED );
					if ( $lease > 0 && isset( $existing['_lease_seconds'] ) && ( $existing['session_id'] ?? null ) === $session_id && in_array( $existing['status'] ?? null, $suspended, true ) ) {
						// The caller answers the pause, so the same run goes on under a new claim.
						if ( null !== self::active_session_claim( $state['runs'], $session_id, $run_id, self::run_agent( $existing ) ) ) {
							return array(
								'state'  => $state,
								'result' => self::session_busy(),
							);
						}
						$existing['status']         = self::STATUS_RUNNING;
						$existing['updated_at']     = self::now();
						$existing['_claim_token']   = $claim_token;
						$existing['_lease_seconds'] = $lease;
						$existing['_lease_until']   = time() + $lease;
						$state['runs'][ $run_id ]   = $existing;
						$state                      = self::record_event( $state, $run_id, 'run_updated', array( 'status' => self::STATUS_RUNNING ) );
						return array(
							'state'  => $state,
							'result' => self::normalize_run( $existing ),
						);
					}
					if ( is_array( $existing ) ) {
						$stored_claim = self::string_value( $existing['_claim_token'] ?? '' );
						if ( '' !== $claim_token && '' !== $stored_claim && hash_equals( $stored_claim, $claim_token ) ) {
							if ( ! empty( $existing['_session_pending'] ) ) {
								if ( null !== self::active_session_claim( $state['runs'], $session_id, $run_id, self::run_agent( $existing ) ) ) {
									return array(
										'state'  => $state,
										'result' => self::session_busy(),
									);
								}
								$existing['session_id'] = $session_id;
								$existing['metadata']   = ( is_array( $existing['metadata'] ?? null ) ? $existing['metadata'] : array() ) + $metadata;
								$existing['updated_at'] = self::now();
								unset( $existing['_session_pending'] );
								$state['runs'][ $run_id ] = $existing;
								return array(
									'state'  => $state,
									'result' => self::normalize_run( $existing ),
								);
							}
							if ( self::string_value( $existing['session_id'] ?? '' ) !== $session_id ) {
								return array(
									'state'  => $state,
									'result' => new \WP_Error( 'agents_chat_run_owner_forbidden', 'The run_id is already bound to another session or owner.' ),
								);
							}
							return array(
								'state'  => $state,
								'result' => self::normalize_run( $existing ),
							);
						}
						$stored_metadata = is_array( $existing['metadata'] ?? null ) ? $existing['metadata'] : array();
						if ( self::string_value( $existing['session_id'] ?? '' ) !== $session_id && ( $stored_metadata['message_session_id'] ?? null ) !== $session_id ) {
							return array(
								'state'  => $state,
								'result' => new \WP_Error( 'agents_chat_run_owner_forbidden', 'The run_id is already bound to another session or owner.' ),
							);
						}
						return array(
							'state'  => $state,
							'result' => new \WP_Error( 'agents_chat_run_already_started', 'The run_id has already been claimed for execution.' ),
						);
					}

					if ( isset( $pending['target'] ) ) {
						// Resolve the new session only after ruling out a replay. The source
						// and target have the same owner, and no event is sent under the lock.
						$target = $pending['target']( $defer );
						if ( is_wp_error( $target ) ) {
							return array(
								'state'  => $state,
								'result' => $target,
							);
						}
						$metadata['message_session_id'] = $session_id;
						$session_id                     = $target;
						if ( isset( $pending['entry'] ) && is_array( $pending['entry']['input'] ?? null ) ) {
							$pending['entry']['input']['session_id'] = $target;
						}
					}
					$agent       = self::run_agent( array( 'metadata' => $metadata ) );
					$called_back = null !== $pending && ! isset( $metadata['_send_origin'] ) && ! isset( $metadata['_send_callback_for'] ) && self::int_value( $metadata['hops'] ?? 0 ) > 0;
					$active      = self::active_session_claim( $state['runs'], $session_id, $run_id, $agent );
					if ( $called_back ) {
						if ( self::has_heard( $state['runs'], $session_id, $agent, self::string_value( $metadata['called_by_run'] ?? '' ) ) ) {
							return array(
								'state'  => $state,
								'result' => array(
									'session_id'       => $session_id,
									'queued'           => true,
									'already_heard'    => true,
									'message_appended' => true,
									'responders'       => array(),
								),
							);
						}
						$active ??= self::called_run( $state['runs'], $session_id, $agent, $cap );
					}
					if ( '' !== $claim_token && null !== $active ) {
						return self::enqueue_routed_message( $state, $active, $run_id, $session_id, $canonical_owner, $pending, $cap, $defer );
					}
					if ( null !== $pending && ! $pending['append']( $defer ) ) {
						return array(
							'state'  => $state,
							'result' => self::transcript_write_failed(),
						);
					}
					$now = self::now();
					$run = array(
						'run_id'       => $run_id,
						'session_id'   => $session_id,
						'status'       => self::STATUS_RUNNING,
						'started_at'   => $now,
						'updated_at'   => $now,
						'metadata'     => $metadata,
						'_owner'       => $canonical_owner,
						'_claim_token' => $claim_token,
					);
					if ( self::int_value( $metadata['hops'] ?? 0 ) > 0 ) {
						$run['_heard'] = self::ended_calls( $state['runs'], $session_id, self::run_agent( $run ) );
					}
					if ( isset( $metadata['_send_origin'] ) ) {
						// Finishing the runtime is not the end of routing its reply.
						$run['_send_routing'] = true;
					}
					if ( $lease > 0 ) {
						$run['_lease_seconds'] = $lease;
						$run['_lease_until']   = time() + $lease;
						// The conversation moved on, so nothing will answer its paused runs.
						foreach ( $state['runs'] as $paused_id => $paused ) {
							if ( isset( $paused['_lease_seconds'] ) && ( $paused['session_id'] ?? null ) === $session_id && in_array( $paused['status'] ?? null, $suspended, true ) ) {
								$state['runs'][ $paused_id ]['status']     = self::STATUS_INTERRUPTED;
								$state['runs'][ $paused_id ]['updated_at'] = $now;
								$state                                     = self::record_event( $state, (string) $paused_id, 'run_finished', array( 'status' => self::STATUS_INTERRUPTED ) );
							}
						}
					}
					$state['runs'][ $run_id ] = $run;
					$state                    = self::record_event( $state, $run_id, 'run_started', array( 'status' => self::STATUS_RUNNING ) );
					return array(
						'state'  => $state,
						'result' => self::normalize_run( $run ),
					);
				},
				$workspace,
				'' === $canonical_owner
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		// The source post may have committed even if its thread could not be created.
		if ( null !== $publish && ( ! is_wp_error( $result ) || isset( $pending['target'] ) ) ) {
			$publish();
		}
		if ( is_array( $result ) && is_array( $result['_input_queued'] ?? null ) ) {
			$event = $result['_input_queued'];
			unset( $result['_input_queued'] );
			self::publish_input_queued( $event, $workspace );
		}
		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		if ( ! is_array( $result ) ) {
			throw new \RuntimeException( 'Atomic chat run creation returned an invalid result.' );
		}
		return ! empty( $result['queued'] ) ? WP_Agent_Run_Control::string_keyed_array( $result ) : self::normalize_run( WP_Agent_Run_Control::string_keyed_array( $result ) );
	}

	/**
	 * Append under the run-state lock so completion cannot overtake admission.
	 * Only a routed user message for the blocking run's own agent can wake it.
	 * A message that starts no turn is only appended.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @param array{entry?:array<string,mixed>,append:callable(callable(\Closure():void):void):bool}|null $pending Routed ingress.
	 * @param callable(\Closure():void):void $defer Capture post-commit notification.
	 * @return array{state:array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>},result:array<string,mixed>|\WP_Error}
	 */
	private static function enqueue_routed_message( array $state, string $active, string $run_id, string $session_id, string $owner, ?array $pending, int $cap, callable $defer ): array {
		$run   = $state['runs'][ $active ];
		$items = is_array( $run['_waiting_turns'] ?? null ) ? $run['_waiting_turns'] : array();
		$entry = $pending['entry'] ?? null;
		if ( null === $pending || ! self::fingerprint_matches( $run['_owner'] ?? null, $owner ) || ( null !== $entry && ( count( $items ) >= $cap || self::encoded_size( $entry ) > self::MAX_QUEUED_ITEM_BYTES ) ) ) {
			$result = self::session_busy();
		} elseif ( isset( $items[ $run_id ] ) ) {
			$result = new \WP_Error( 'agents_chat_run_already_started', 'The run_id has already been queued for routing.' );
		} elseif ( ! $pending['append']( $defer ) ) {
			$result = self::transcript_write_failed();
		} else {
			if ( null !== $entry ) {
				$items[ $run_id ]                           = $entry;
				$state['runs'][ $active ]['_waiting_turns'] = $items;
				$origin                                     = self::waiting_send_origin( $entry );
				if ( isset( $state['runs'][ $origin ] ) ) {
					$waiting                                   = $state['runs'][ $origin ]['_send_waiting'] ?? null;
					$waiting                                   = is_array( $waiting ) ? $waiting : array();
					$waiting[ $run_id ]                        = time() + self::SEND_HOLD_SECONDS;
					$state['runs'][ $origin ]['_send_waiting'] = $waiting;
				}
			}
			$result     = array(
				'session_id'       => $session_id,
				'queued'           => true,
				'message_appended' => true,
				'responders'       => array(),
			);
			$message_id = null === $entry ? '' : self::waiting_input_id( $entry, $run );
			if ( '' !== $message_id ) {
				$result['_input_queued'] = array(
					'run_id'            => $active,
					'session_id'        => $session_id,
					'agent_slug'        => self::run_agent( $run ),
					'queued_message_id' => $message_id,
				);
			}
		}
		return array(
			'state'  => $state,
			'result' => $result,
		);
	}

	/**
	 * Reserve a run before a handler creates and returns its canonical session.
	 *
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @param array<string,mixed> $metadata Safe run audit metadata.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function claim_pending_run( string $run_id, string $claim_token, ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null, array $metadata = array() ) {
		$invalid = self::run_id_error( $run_id );
		if ( $invalid instanceof \WP_Error ) {
			return $invalid;
		}
		$fingerprint = self::owner_fingerprint( $owner );
		if ( $workspace instanceof WP_Agent_Workspace_Scope && '' === $fingerprint ) {
			return new \WP_Error( 'agents_chat_run_owner_required', 'Explicit workspace run control requires an authenticated conversation owner.' );
		}
		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $claim_token, $fingerprint, $metadata ): array {
					if ( isset( $state['runs'][ $run_id ] ) ) {
						return array(
							'state'  => $state,
							'result' => new \WP_Error( 'agents_chat_run_already_started', 'The run_id has already been claimed for execution.' ),
						);
					}
					$now                      = self::now();
					$run                      = array(
						'run_id'           => $run_id,
						'session_id'       => 'pending:' . $run_id,
						'status'           => self::STATUS_RUNNING,
						'started_at'       => $now,
						'updated_at'       => $now,
						'metadata'         => $metadata,
						'_owner'           => $fingerprint,
						'_claim_token'     => $claim_token,
						'_session_pending' => true,
					);
					$state['runs'][ $run_id ] = $run;
					$state                    = self::record_event( $state, $run_id, 'run_started', array( 'status' => self::STATUS_RUNNING ) );
					return array(
						'state'  => $state,
						'result' => self::normalize_run( $run ),
					);
				},
				$workspace,
				'' === $fingerprint
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		return is_array( $result ) ? self::normalize_run( WP_Agent_Run_Control::string_keyed_array( $result ) ) : new \WP_Error( 'agents_chat_run_atomic_unavailable', 'Atomic pending run claim returned an invalid result.' );
	}

	/**
	 * Complete a stored chat run.
	 *
	 * @param string $run_id Run ID.
	 * @param string $status Terminal status.
	 * @param array<string,mixed> $metadata Server-side result metadata.
	 * @return array<string,mixed>|null|\WP_Error Normalized run, null when absent, or a storage error.
	 */
	public static function finish_run( string $run_id, string $status = self::STATUS_COMPLETED, ?WP_Agent_Workspace_Scope $workspace = null, array $metadata = array(), ?WP_Agent_Conversation_Store $conversation_store = null ) {
		$allow_legacy = null === $workspace && ( ! class_exists( '\wpdb' ) || self::run_is_unowned( $run_id, $workspace ) );
		try {
			$result = self::mutate_state(
			static function ( array $state ) use ( $run_id, $status, $metadata ): array {
				$run = $state['runs'][ $run_id ] ?? null;
				if ( ! is_array( $run ) ) {
					return array(
						'state'  => $state,
						'result' => null,
					);
				}
				$run = self::normalize_cancellation_state( $run );
				if ( array() !== $metadata ) {
					$run['metadata'] = $metadata + ( is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array() );
				}
				$state['runs'][ $run_id ] = $run;
				if ( self::is_terminal_status( $run['status'] ?? null ) ) {
					return array(
						'state'  => $state,
						'result' => self::normalize_run( $run ),
					);
				}

				// A committed cancellation request wins over a success claim, but a
				// caller that already terminalized the run as cancelled or interrupted
				// keeps its own, more specific cancellation representation.
				$previous_status          = $run['status'] ?? null;
				$requested                = self::normalize_status( $status );
				$honors_cancellation      = in_array( $requested, array( self::STATUS_CANCELLED, self::STATUS_INTERRUPTED ), true );
				$run['status']            = self::is_cancellation_requested( $run ) && ! $honors_cancellation
					? self::STATUS_CANCELLED
					: $requested;
				$run['updated_at']        = self::now();
				$run                      = self::normalize_cancellation_state( $run );
				$state['runs'][ $run_id ] = $run;
				$state                    = self::record_event( $state, $run_id, 'run_finished', array( 'status' => $run['status'] ) );
				return self::transition_result( $state, $run, false, $previous_status );
			},
				$workspace,
				$allow_legacy
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		return is_array( $result ) ? self::publish_transition( $result, $workspace, $conversation_store ) : null;
	}

	/**
	 * Register a private continuation, including when the run let go of the session first.
	 *
	 * @param array<string,mixed> $continuation Server-generated continuation data.
	 * @return true|\WP_Error
	 */
	public static function continue_after_run( string $run_id, ?WP_Agent_Workspace_Scope $workspace, array $continuation ) {
		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $continuation ): array {
					$run = $state['runs'][ $run_id ] ?? null;
					if ( ! is_array( $run ) || isset( $run['_continuation'] ) ) {
						return array(
							'state'  => $state,
							'result' => null,
						);
					}
					$run['_continuation'] = $continuation;
					if ( is_array( $continuation['turns'] ?? null ) ) {
						// The others have started by now, so only these still come after it.
						$run['metadata'] = array( 'next_agents' => array_column( $continuation['turns'], 'agent_slug' ) ) + ( is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array() );
					}
					$state['runs'][ $run_id ] = $run;
					if ( self::has_let_go( $run['status'] ?? null ) ) {
						$ready = self::transition_result( $state, $run );
						unset( $ready['result']['_terminal_transition'] );
						return $ready;
					}
					return array(
						'state'  => $state,
						'result' => true,
					);
				},
				$workspace,
				null === $workspace && ( ! class_exists( '\wpdb' ) || self::run_is_unowned( $run_id, $workspace ) )
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		if ( is_array( $result ) ) {
			self::publish_transition( $result, $workspace );
		}
		return null !== $result ? true : new \WP_Error( 'agents_chat_continuation_unavailable', 'The chat run could not accept a continuation.' );
	}

	/**
	 * Take the continuation and the waiting turns in the same mutation that releases the run claim.
	 *
	 * A run lets go of its session once, when it starts waiting for its agent or
	 * when it ends. A waiting run keeps its own turn, so a later reply can still
	 * call on other agents.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @param array<string,mixed> $run Stored run.
	 * @return array{state:array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>},result:array<string,mixed>}
	 */
	private static function transition_result( array $state, array $run, bool $claimed = false, mixed $previous_status = null ): array {
		$view = $claimed ? self::claimed_run_view( $run ) : self::normalize_run( $run );
		if ( self::STATUS_APPROVAL_REQUIRED === ( $run['status'] ?? null ) && self::STATUS_APPROVAL_REQUIRED !== $previous_status ) {
			$view['_approval_transition'] = true;
		}
		$run_id = self::string_value( $view['run_id'] );
		$status = $run['status'] ?? null;
		$ended  = self::is_terminal_status( $status );
		if ( $ended && isset( $run['_send_routing'] ) ) {
			$state['runs'][ $run_id ]['_send_routing'] = time() + self::SEND_HOLD_SECONDS;
		}
		$waited   = self::STATUS_WAITING_FOR_AGENT === $previous_status;
		$lets_go  = $waited ? self::STATUS_COMPLETED === $status : self::has_let_go( $status );
		$previous = $run['_continuation'] ?? null;
		$routed   = is_array( $previous ) && isset( $previous['turn'], $previous['turns'] );
		if ( $lets_go ) {
			$view['_continuation'] = $ended || $routed ? $previous : null;
		} elseif ( $ended && $routed ) {
			// A failed turn that already released its session still has a routing hold.
			unset( $state['runs'][ $run_id ]['_send_routing'] );
		}
		if ( self::has_let_go( $status ) ) {
			$view['_waiting_turns'] = $run['_waiting_turns'] ?? null;
			$state                  = self::detach_waiting_turns( $state, $run_id );
		}
		if ( self::STATUS_RUNNING !== $status ) {
			unset( $state['runs'][ $run_id ]['_activity_label'] );
		}
		if ( $ended ) {
			$view['_terminal_transition'] = true;
			unset( $state['runs'][ $run_id ]['_continuation'] );
		} elseif ( $lets_go && $routed ) {
			$state['runs'][ $run_id ]['_continuation'] = array( 'turns' => array() ) + $previous;
		}
		return array(
			'state'  => $state,
			'result' => $view,
		);
	}

	/**
	 * Notify listeners outside the run-state transaction.
	 *
	 * @param array<mixed> $result Transition result.
	 * @return array<string,mixed>
	 */
	private static function publish_transition( array $result, ?WP_Agent_Workspace_Scope $workspace, ?WP_Agent_Conversation_Store $conversation_store = null ): array {
		$terminal     = $result['_terminal_transition'] ?? false;
		$approval     = $result['_approval_transition'] ?? false;
		$continuation = $result['_continuation'] ?? null;
		$waiting      = $result['_waiting_turns'] ?? null;
		unset( $result['_terminal_transition'], $result['_approval_transition'], $result['_continuation'], $result['_waiting_turns'] );
		if ( $approval ) {
			WP_Agent_Conversation_Events::approval_required( WP_Agent_Run_Control::string_keyed_array( $result ), $workspace, $conversation_store );
		}
		if ( $terminal && function_exists( 'do_action' ) ) {
			do_action( 'agents_chat_run_terminal', $result, $workspace );
		}
		$waiting = is_array( $waiting ) ? array_values( $waiting ) : array();
		if ( is_array( $continuation ) ) {
			// Its reply can call on an agent that already waits, which still answers once.
			do_action( 'agents_chat_run_continue', $result, $workspace, $continuation + array( 'waiting' => $waiting ) );
		} elseif ( array() !== $waiting ) {
			do_action( 'agents_chat_turns_ready', $waiting, $workspace );
		}
		return WP_Agent_Run_Control::string_keyed_array( $result );
	}

	/**
	 * Read a stored chat run.
	 *
	 * @param string $run_id Run ID.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return array<string,mixed>|null Normalized run, or null when absent.
	 */
	public static function get_run( string $run_id, ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null, ?callable $shared_owner = null ): ?array {
		$run = self::state( $workspace )['runs'][ $run_id ] ?? null;
		return is_array( $run ) && self::run_owner_matches( $run, $owner, $shared_owner ) ? self::normalize_run( $run ) : null;
	}

	/**
	 * Read the run that answers a message, including one still waiting for a busy agent.
	 *
	 * A waiting message reads as queued until its turn starts. Messages answered
	 * together share the last one's run, which the earlier ones resolve to.
	 *
	 * @param string $run_id Run ID the message was accepted with.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return array<string,mixed>|null Normalized run, or null when absent.
	 */
	public static function get_answering_run( string $run_id, ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null, ?callable $shared_owner = null ): ?array {
		$runs = self::state( $workspace )['runs'];
		$run  = self::answering_run( $runs, $run_id );
		return null !== $run && self::run_owner_matches( $run, $owner, $shared_owner ) ? self::normalize_run( $run ) : null;
	}

	/**
	 * @param array<string,array<string,mixed>> $runs Stored runs.
	 * @return array<string,mixed>|null
	 */
	private static function answering_run( array $runs, string $run_id ): ?array {
		if ( isset( $runs[ $run_id ] ) ) {
			return $runs[ $run_id ];
		}
		foreach ( $runs as $run ) {
			$waiting  = is_array( $run['_waiting_turns'] ?? null ) ? $run['_waiting_turns'] : array();
			$released = is_array( $run['_released_turns'] ?? null ) ? $run['_released_turns'] : array();
			if ( is_array( $waiting[ $run_id ] ?? null ) && empty( $waiting[ $run_id ]['input_claimed'] ) ) {
				$metadata = self::waiting_turn_metadata( $waiting[ $run_id ] );
			} elseif ( is_array( $released[ $run_id ] ?? null ) ) {
				$metadata = is_array( $released[ $run_id ]['metadata'] ?? null ) ? $released[ $run_id ]['metadata'] : array();
				$next     = self::string_value( $released[ $run_id ]['run_id'] ?? null );
				// A claimed input points directly to the run that took it. Other aliases point forward to a later message.
				$answer = ! empty( $released[ $run_id ]['input_claimed'] ) ? $run : ( $next === $run_id ? null : self::answering_run( $runs, $next ) );
				if ( null !== $answer ) {
					$answer['metadata'] = $metadata + ( is_array( $answer['metadata'] ?? null ) ? $answer['metadata'] : array() );
					return $answer;
				}
				if ( self::int_value( $released[ $run_id ]['until'] ?? 0 ) <= time() ) {
					continue; // Its turn never started, for example because the sender lost access.
				}
			} else {
				continue;
			}
			return array(
				'run_id'   => $run_id,
				'status'   => self::STATUS_QUEUED,
				'metadata' => $metadata,
			) + array_intersect_key( $run, array_flip( array( 'session_id', 'started_at', 'updated_at', '_owner' ) ) );
		}
		return null;
	}

	/**
	 * @param array<mixed> $item Private waiting turn.
	 * @return array{agent:string,a2a_addressee:string}
	 */
	private static function waiting_turn_metadata( array $item ): array {
		$turn  = is_array( $item['turn'] ?? null ) ? $item['turn'] : array();
		$input = is_array( $item['input'] ?? null ) ? $item['input'] : array();
		$agent = self::string_value( $turn['agent_slug'] ?? null );
		return array(
			'agent'         => $agent,
			'a2a_addressee' => self::string_value( $input['agent'] ?? $agent ),
		);
	}

	/**
	 * List an owner's stored chat runs, most recently updated first.
	 *
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return list<array<string,mixed>> Normalized runs.
	 */
	public static function list_runs( ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null, ?callable $shared_owner = null ): array {
		$runs = array();
		foreach ( array_reverse( self::state( $workspace )['runs'] ) as $run ) {
			if ( self::run_owner_matches( $run, $owner, $shared_owner ) ) {
				$runs[] = self::normalize_run( $run );
			}
		}
		usort( $runs, static fn( array $a, array $b ): int => (int) strtotime( self::string_value( $b['updated_at'] ?? '' ) ) <=> (int) strtotime( self::string_value( $a['updated_at'] ?? '' ) ) );
		return $runs;
	}

	/**
	 * @param array<string,mixed> $run Stored run.
	 * @param array<string,mixed>|null $owner Principal owner.
	 * @param (callable(string):(?array{type:string,key:string}))|null $shared_owner Resolve an authorized shared session owner.
	 */
	private static function run_owner_matches( array $run, ?array $owner, ?callable $shared_owner ): bool {
		if ( self::owner_matches( $run['_owner'] ?? '', $owner ) ) {
			return true;
		}
		$shared = null === $shared_owner ? null : $shared_owner( self::string_value( $run['session_id'] ?? null ) );
		return null !== $shared && self::owner_matches( $run['_owner'] ?? '', $shared );
	}

	/**
	 * Project saved questions for an already authorized session, keyed by message ID.
	 *
	 * @param array<mixed> $messages Complete saved transcript.
	 * @return array<string,array<string,mixed>>
	 */
	public static function session_questions( string $session_id, array $messages, ?WP_Agent_Workspace_Scope $workspace = null ): array {
		return self::questions_from_state( self::state( $workspace ), $session_id, $messages );
	}

	/**
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @param array<mixed> $messages Complete saved transcript.
	 * @return array<string,array<string,mixed>>
	 */
	private static function questions_from_state( array $state, string $session_id, array $messages ): array {
		$questions = array();
		$latest    = array();
		$answered  = array();
		$run_ids   = array();
		foreach ( $messages as $message ) {
			if ( ! is_array( $message ) || ! is_array( $message['metadata'] ?? null ) ) {
				continue;
			}
			$metadata  = $message['metadata'];
			$run_id    = self::string_value( $metadata['_agents_chat_run_id'] ?? null );
			$id        = self::string_value( $message['id'] ?? null );
			$answer_to = $metadata['_agents_answer_to'] ?? null;
			if ( 'user' === ( $message['role'] ?? null ) && is_string( $answer_to ) ) {
				$answered[ $run_id ][ $answer_to ] = true;
			}
			$question = WP_Agent_Message::input_question( $message );
			if ( '' !== $id && null !== $question ) {
				$questions[ $id ]  = $question;
				$run_ids[ $id ]    = $run_id;
				$latest[ $run_id ] = $id;
			}
		}
		foreach ( $state['queues'][ $session_id ] ?? array() as $item ) {
			$run_id = self::string_value( $item['run_id'] ?? null );
			if ( isset( $latest[ $run_id ] ) ) {
				$id                         = self::string_value( $item['question_id'] ?? $latest[ $run_id ] );
				$answered[ $run_id ][ $id ] = true;
			}
		}
		$cancelled = array();
		foreach ( array_keys( $latest ) as $run_id ) {
			foreach ( $state['events'][ $run_id ] ?? array() as $event ) {
				$metadata = $event['metadata'] ?? null;
				if ( ! is_array( $metadata ) || ! is_string( $metadata['message_id'] ?? null ) ) {
					continue;
				}
				if ( 'question_cancelled' === ( $event['type'] ?? null ) ) {
					$cancelled[ $run_id ][ $metadata['message_id'] ] = true;
				} elseif ( 'question_answer_claimed' === ( $event['type'] ?? null ) ) {
					$answered[ $run_id ][ $metadata['message_id'] ] = true;
				}
			}
		}
		foreach ( $questions as $id => &$question ) {
			$run_id            = $run_ids[ $id ];
			$run               = $state['runs'][ $run_id ] ?? array();
			$open              = ( $run['session_id'] ?? null ) === $session_id && self::STATUS_RUNNING === ( $run['status'] ?? null )
				&& ! self::is_cancellation_requested( $run ) && $latest[ $run_id ] === $id && ! isset( $cancelled[ $run_id ][ $id ] );
			$question['state'] = isset( $answered[ $run_id ][ $id ] ) ? 'answered' : ( $open ? 'open' : 'cancelled' );
		}
		unset( $question );
		return $questions;
	}

	/**
	 * The agents working on a session, and those whose turn comes after them.
	 * The caller must have checked access to the session.
	 *
	 * @return array{active_agents:list<string>,next_agents:list<string>,activity:list<array{agent:string,run_id:string,label:string}>,waiting_agents:list<array<string,mixed>>}
	 */
	public static function session_agents( string $session_id, ?WP_Agent_Workspace_Scope $workspace = null ): array {
		return self::sessions_agents( array( $session_id ), $workspace )[ $session_id ];
	}

	/**
	 * The working and next agents of several sessions, from one read of the runs.
	 * The caller must have checked access to the sessions.
	 *
	 * @param list<string> $session_ids Session IDs.
	 * @return array<string,array{active_agents:list<string>,next_agents:list<string>,activity:list<array{agent:string,run_id:string,label:string}>,waiting_agents:list<array<string,mixed>>}> By session ID.
	 */
	public static function sessions_agents( array $session_ids, ?WP_Agent_Workspace_Scope $workspace = null ): array {
		$state = self::state( $workspace );
		$waits = array();
		foreach ( $state['waits'] ?? array() as $wait ) {
			if ( self::wait_visible( $wait ) ) {
				$waits[ self::string_value( $wait['session_id'] ?? '' ) ][] = array_intersect_key( $wait, array_flip( array( 'agent', 'wait_id', 'wake_at', 'reason' ) ) );
			}
		}
		$agents = array();
		foreach ( $session_ids as $session_id ) {
			$agents[ $session_id ] = self::agents_in_runs( $state['runs'], $session_id ) + array( 'waiting_agents' => $waits[ $session_id ] ?? array() );
		}
		return $agents;
	}

	/**
	 * @param array<string,array<string,mixed>> $runs Runs by ID.
	 * @return array{active_agents:list<string>,next_agents:list<string>,activity:list<array{agent:string,run_id:string,label:string}>}
	 */
	private static function agents_in_runs( array $runs, string $session_id ): array {
		$active   = array();
		$next     = array();
		$activity = array();
		foreach ( $runs as $run_id => $run ) {
			$status = $run['status'] ?? null;
			if ( ( $run['session_id'] ?? null ) !== $session_id || self::has_let_go( $status ) ) {
				continue;
			}
			$metadata = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
			// A paused run waits on a person, so its agent isn't working.
			if ( in_array( $status, array( self::STATUS_RUNNING, self::STATUS_CANCELLING, self::STATUS_QUEUED ), true ) ) {
				$active[] = self::string_value( $metadata['agent'] ?? '' );
			}
			if ( self::STATUS_RUNNING === $status && is_string( $run['_activity_label'] ?? null ) ) {
				$activity[] = array(
					'agent'  => self::run_agent( $run ),
					'run_id' => (string) $run_id,
					'label'  => $run['_activity_label'],
				);
			}
			foreach ( is_array( $metadata['next_agents'] ?? null ) ? $metadata['next_agents'] : array() as $slug ) {
				$next[] = self::string_value( $slug );
			}
			foreach ( is_array( $run['_waiting_turns'] ?? null ) ? $run['_waiting_turns'] : array() as $waiting ) {
				$waiting = is_array( $waiting ) ? $waiting : array();
				$turns   = array_merge( array( $waiting['turn'] ?? null ), is_array( $waiting['turns'] ?? null ) ? $waiting['turns'] : array() );
				$next    = array_merge( $next, array_map( array( self::class, 'string_value' ), array_column( array_filter( $turns, 'is_array' ), 'agent_slug' ) ) );
			}
		}
		$active = array_values( array_unique( array_filter( $active ) ) );
		return array(
			'active_agents' => $active,
			'next_agents'   => array_values( array_diff( array_unique( array_filter( $next ) ), $active ) ),
			'activity'      => $activity,
		);
	}

	/**
	 * Request cancellation of a stored chat run.
	 *
	 * @param string $run_id Run ID.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return array<string,mixed>|null|\WP_Error Normalized run, null when absent, or a storage error.
	 */
	public static function request_cancel( string $run_id, ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null ) {
		if ( ! self::can_access_run( $run_id, $workspace, $owner ) ) {
			return null;
		}

		try {
			$result = self::mutate_state(
			static function ( array $state ) use ( $run_id, $owner ): array {
				$run = $state['runs'][ $run_id ] ?? null;
				if ( ! is_array( $run ) || ! self::owner_matches( $run['_owner'] ?? '', $owner ) ) {
					return array(
						'state'  => $state,
						'result' => null,
					);
				}
				$run = self::normalize_cancellation_state( $run );
				if ( self::is_terminal_status( $run['status'] ?? null ) ) {
					$state['runs'][ $run_id ] = $run;
					return array(
						'state'  => $state,
						'result' => self::normalize_run( $run ),
					);
				}

				if ( self::STATUS_WAITING_FOR_AGENT === ( $run['status'] ?? null ) ) {
					// Nobody is working on this run, so nobody would confirm the cancellation.
					$run['status']            = self::STATUS_CANCELLED;
					$run['cancelled']         = true;
					$run['updated_at']        = self::now();
					$state['runs'][ $run_id ] = $run;
					$state                    = self::record_event( $state, $run_id, 'run_finished', array( 'status' => $run['status'] ) );
					return self::transition_result( $state, $run, false, self::STATUS_WAITING_FOR_AGENT );
				}

				$run['status']            = self::STATUS_CANCELLING;
				$run['cancelled']         = true;
				$run['updated_at']        = self::now();
				$state['runs'][ $run_id ] = $run;
				$state                    = self::record_event( $state, $run_id, 'cancel_requested', array( 'status' => $run['status'] ) );
				return array(
					'state'  => $state,
					'result' => self::normalize_run( $run ),
				);
			},
				$workspace,
				null === $workspace && '' === self::owner_fingerprint( $owner )
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		return is_array( $result ) ? self::normalize_run( self::publish_transition( $result, $workspace ) ) : null;
	}

	/**
	 * Return a cancellation interrupt when one was requested for the run.
	 *
	 * @param string $run_id     Run ID.
	 * @param string $session_id Session ID.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return array<string,mixed>|null Interrupt message or null.
	 */
	public static function cancellation_interrupt_for_run( string $run_id, string $session_id = '', ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null ): ?array {
		$run = self::get_run( $run_id, $workspace, $owner );
		if ( null === $run || self::STATUS_CANCELLING !== $run['status'] ) {
			return null;
		}

		$resolved_session_id = '' !== $session_id ? $session_id : self::string_value( $run['session_id'] ?? null );

		return self::cancellation_interrupt_message( $run_id, $resolved_session_id );
	}

	/**
	 * Queue a follow-up message for a chat session.
	 *
	 * @param array<string,mixed> $input Canonical queue input.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return array<string,mixed>|\WP_Error Queue result.
	 */
	public static function queue_message( array $input, ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null, ?WP_Agent_Conversation_Store $conversation_store = null ) {
		$session_id = trim( self::string_value( $input['session_id'] ?? null ) );
		if ( '' === $session_id ) {
			throw new \InvalidArgumentException( 'session_id must be a non-empty string' );
		}

		$canonical_owner = self::session_owner_fingerprint( $session_id, $workspace, $owner, $conversation_store );
		if ( $canonical_owner instanceof \WP_Error ) {
			return $canonical_owner;
		}

		$conversation_store ??= WP_Agent_Conversation_Sessions::get_store();
		$publish              = null;
		$agent_slug           = '';
		$payload              = array(
			'agent'          => sanitize_title( self::string_value( $input['agent'] ?? null ) ),
			'message'        => self::string_value( $input['message'] ?? null ),
			'attachments'    => is_array( $input['attachments'] ?? null ) ? $input['attachments'] : array(),
			'client_context' => is_array( $input['client_context'] ?? null ) ? $input['client_context'] : array(),
		);
		$item_bytes           = self::encoded_size( $payload );
		if ( count( $payload['attachments'] ) > 20 ) {
			return new \WP_Error( 'agents_chat_queue_item_too_large', 'Queued messages are limited to 20 attachments.', array( 'status' => 400 ) );
		}
		if ( $item_bytes > self::MAX_QUEUED_ITEM_BYTES ) {
			return new \WP_Error(
				'agents_chat_queue_item_too_large',
				sprintf( 'Queued messages are limited to %d bytes including attachments and client context.', self::MAX_QUEUED_ITEM_BYTES ),
				array( 'status' => 400 )
			);
		}

		try {
			$result = self::mutate_state(
			static function ( array $state ) use ( $input, $session_id, $canonical_owner, $payload, $item_bytes, $conversation_store, $owner, &$publish, &$agent_slug ): array {
				$target = self::queue_target_from_state( $input, $state, $canonical_owner );
				if ( $target instanceof \WP_Error ) {
					return array(
						'state'  => $state,
						'result' => $target,
					);
				}
				$run         = $state['runs'][ $target['run_id'] ];
				$agent_slug  = self::run_agent( $run );
				$question_id = self::queue_question( $state, $run, $input, $conversation_store );
				if ( $question_id instanceof \WP_Error ) {
					return array(
						'state'  => $state,
						'result' => $question_id,
					);
				}
				if ( self::is_terminal_status( $run['status'] ?? null ) ) {
					return array(
						'state'  => $state,
						'result' => new \WP_Error( 'agents_chat_run_already_finished', 'Messages cannot be queued for a chat run that has reached a terminal status.', array( 'status' => 409 ) ),
					);
				}
				$session_queue = array_values( $state['queues'][ $session_id ] ?? array() );
				if ( count( $session_queue ) >= self::MAX_QUEUED_ITEMS_PER_SESSION ) {
					return array(
						'state'  => $state,
						'result' => new \WP_Error( 'agents_chat_queue_full', 'The chat session has too many queued messages.', array( 'status' => 429 ) ),
					);
				}
				if ( self::encoded_size( $state['queues'] ) + $item_bytes > self::MAX_QUEUED_TOTAL_BYTES ) {
					return array(
						'state'  => $state,
						'result' => new \WP_Error( 'agents_chat_queue_full', 'The chat message queue is full.', array( 'status' => 429 ) ),
					);
				}
				$queued_id = 'queued_' . str_replace( 'run_', '', self::generate_run_id() );
				$item      = array(
					'queued_message_id' => $queued_id,
					'session_id'        => $session_id,
					'run_id'            => $target['run_id'],
					'agent'             => $payload['agent'],
					'message'           => $payload['message'],
					'attachments'       => $payload['attachments'],
					'client_context'    => $payload['client_context'],
					'created_at'        => self::now(),
					'_owner'            => $canonical_owner,
				);

				if ( null !== $question_id && null !== $conversation_store ) {
					if ( '' === trim( $payload['message'] ) && array() === $payload['attachments'] ) {
						return array(
							'state'  => $state,
							'result' => new \WP_Error( 'agents_chat_answer_empty', 'An answer must contain text or files.', array( 'status' => 400 ) ),
						);
					}
					$item['question_id'] = $question_id;
					$answer              = WP_Agent_Message::normalize( array(
						'id'          => $queued_id,
						'role'        => 'user',
						'content'     => $payload['message'],
						'attachments' => $payload['attachments'],
						'created_at'  => $item['created_at'],
						'metadata'    => array(
							'_agents_chat_run_id' => $target['run_id'],
							'_agents_answer_to'   => $question_id,
						),
					) );
					$principal           = $input['principal'] ?? null;
					$user_id             = $principal instanceof WP_Agent_Execution_Principal ? $principal->acting_user_id : 0;
					$answer              = WP_Agent_Message::with_turn_author( $answer, '', $user_id );
					$defer               = static function ( \Closure $notify ) use ( &$publish ): void {
						$publish = $notify;
					};
					$expected_owner      = null === $owner ? null : array(
						'type' => self::string_value( $owner['type'] ?? null ),
						'key'  => self::string_value( $owner['key'] ?? null ),
					);
					if ( ! WP_Agent_Conversation_Events::append( $conversation_store, $session_id, array( $answer ), $run, $defer, $expected_owner ) ) {
						return array(
							'state'  => $state,
							'result' => self::transcript_write_failed(),
						);
					}
				}

				$session_queue[]                = $item;
				$state['queues'][ $session_id ] = $session_queue;
				$position                       = count( $state['queues'][ $session_id ] );
				return array(
					'state'  => $state,
					'result' => self::normalize_run( array(
						'run_id'            => $target['run_id'],
						'session_id'        => $session_id,
						'status'            => self::STATUS_QUEUED,
						'updated_at'        => self::now(),
						'queued_message_id' => $queued_id,
						'position'          => $position,
					) ),
				);
			},
				$workspace,
				'' === $canonical_owner
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		if ( ! is_array( $result ) ) {
			throw new \RuntimeException( 'Atomic chat queue mutation returned an invalid result.' );
		}
		if ( null !== $publish ) {
			$publish();
		}
		$queued = self::normalize_run( WP_Agent_Run_Control::string_keyed_array( $result ) );
		self::publish_input_queued( array(
			'run_id'            => $queued['run_id'],
			'session_id'        => $queued['session_id'],
			'agent_slug'        => $agent_slug,
			'queued_message_id' => $queued['queued_message_id'],
		) );
		return $queued;
	}

	/** @param array<mixed> $event Queued input identifiers only. */
	private static function publish_input_queued( array $event, ?WP_Agent_Workspace_Scope $workspace = null ): void {
		try {
			/**
			 * Fires once after a message or an answer is queued for a running chat run.
			 *
			 * Carries no message text; the run's claimant reads it with
			 * `agents/claim-chat-run-input`. Exceptions thrown by listeners are
			 * swallowed and cannot change the queued message.
			 *
			 * @param array $event run_id, session_id, agent_slug (the run's agent), and queued_message_id.
			 */
			if ( null === $workspace ) {
				do_action( 'agents_chat_run_input_queued', $event );
			} else {
				do_action( 'agents_chat_run_input_queued', $event, $workspace );
			}
		} catch ( \Throwable $error ) {
			// The message is queued, whatever a listener does.
			unset( $error );
		}
	}

	/**
	 * Select the latest question under the same lock that admits its answer.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @param array<string,mixed> $run Target run.
	 * @param array<string,mixed> $input Queue input.
	 */
	private static function queue_question( array $state, array $run, array $input, ?WP_Agent_Conversation_Store $store ): string|\WP_Error|null {
		$requested = self::string_value( $input['question_id'] ?? null );
		if ( '' === $requested && in_array( $run['status'] ?? null, array( self::STATUS_APPROVAL_REQUIRED, self::STATUS_RUNTIME_TOOL_PENDING ), true ) ) {
			return null;
		}
		$session_id = self::string_value( $run['session_id'] ?? null );
		$run_id     = $run['run_id'] ?? null;
		$session    = $store?->get_session( $session_id );
		$messages   = is_array( $session['messages'] ?? null ) ? $session['messages'] : array();
		foreach ( array_reverse( $messages ) as $message ) {
			if ( ! is_array( $message ) || ! is_array( $message['metadata'] ?? null ) || ( $message['metadata']['_agents_chat_run_id'] ?? null ) !== $run_id || null === WP_Agent_Message::input_question( $message ) ) {
				continue;
			}
			$id = self::string_value( $message['id'] ?? null );
			if ( '' === $id ) {
				continue;
			}
			$question = self::questions_from_state( $state, $session_id, $messages )[ $id ];
			if ( ( '' === $requested || $requested === $id ) && 'open' === $question['state'] ) {
				return $id;
			}
			return self::question_closed();
		}
		return '' === $requested ? null : self::question_closed();
	}

	public static function question_closed(): \WP_Error {
		return new \WP_Error( 'agents_chat_question_closed', 'The question is no longer open. It may have been answered or cancelled, or its run has ended.', array( 'status' => 409 ) );
	}

	/**
	 * Claim queued messages for a session.
	 *
	 * @param string $session_id Session ID.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return array<int,array<string,mixed>>|\WP_Error Queued items or a storage error.
	 */
	public static function claim_queued_messages( string $session_id, ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null, ?WP_Agent_Conversation_Store $conversation_store = null ): array|\WP_Error {
		$canonical_owner = self::session_owner_fingerprint( $session_id, $workspace, $owner, $conversation_store );
		if ( $canonical_owner instanceof \WP_Error ) {
			return $canonical_owner;
		}

		try {
			$result = self::mutate_state(
			static function ( array $state ) use ( $session_id, $canonical_owner ): array {
				$items                          = array_values( array_filter(
					$state['queues'][ $session_id ] ?? array(),
					static fn( array $item ): bool => self::fingerprint_matches( $item['_owner'] ?? null, $canonical_owner ) && ! isset( $item['question_id'] )
				) );
				$state['queues'][ $session_id ] = array_values( array_filter( $state['queues'][ $session_id ] ?? array(), static fn( array $item ): bool => isset( $item['question_id'] ) ) );
				return array(
					'state'  => $state,
					'result' => array_map( array( self::class, 'public_queue_item' ), $items ),
				);
			},
				$workspace,
				'' === $canonical_owner
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		if ( ! is_array( $result ) ) {
			return array();
		}
		$items = array();
		foreach ( $result as $item ) {
			if ( is_array( $item ) ) {
				$items[] = WP_Agent_Run_Control::string_keyed_array( $item );
			}
		}
		return $items;
	}

	/**
	 * Check whether queue input resolves to a session owned by the principal.
	 *
	 * @param array<string,mixed>      $input Canonical queue input.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 */
	public static function can_queue_message( array $input, ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null, ?WP_Agent_Conversation_Store $conversation_store = null ): bool {
		return ! ( self::queue_target( $input, $workspace, $owner, $conversation_store ) instanceof \WP_Error );
	}

	/**
	 * List lifecycle events for a principal-owned run.
	 *
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return array<string,mixed>|null
	 */
	public static function list_events( string $run_id, string $cursor = '', int $limit = 100, ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null ): ?array {
		if ( ! self::can_access_run( $run_id, $workspace, $owner ) ) {
			return null;
		}

		$state = self::state( $workspace );
		$run   = $state['runs'][ $run_id ] ?? null;
		return is_array( $run ) ? WP_Agent_Run_Control::events_page( self::normalize_run( $run ), array_values( $state['events'][ $run_id ] ?? array() ), $cursor, $limit ) : null;
	}

	/**
	 * Verify that a presented run claim matches the stored run claim token.
	 *
	 * The run claim token is the write credential handed to the chat handler as
	 * `_agents_run_claim_token` when `agents/chat` reserves the run. An external
	 * runtime presents it back to the claim-bound write surface; no client
	 * principal, capability, or owner claim can substitute for it.
	 *
	 * @param string $run_id      Run ID.
	 * @param string $claim_token Presented run claim token.
	 * @return array<string,mixed>|\WP_Error Normalized run (with cancellation visibility), or an error.
	 */
	public static function verify_run_claim( string $run_id, string $claim_token, ?WP_Agent_Workspace_Scope $workspace = null ) {
		$run = self::claimed_run_from_state( self::state( $workspace ), $run_id, $claim_token );
		return $run instanceof \WP_Error ? $run : self::claimed_run_view( $run );
	}

	/** @return array{run_id:string,metadata:mixed}|null Verified run, confined to this conversation. */
	public static function transcript_read_claim( string $session_id, mixed $run_id, mixed $token, ?WP_Agent_Workspace_Scope $workspace ): ?array {
		if ( ! is_string( $run_id ) || '' === $run_id || ! is_string( $token ) || '' === $token ) {
			return null;
		}
		try {
			$run = self::verify_run_claim( $run_id, $token, $workspace );
			return is_array( $run ) && $session_id === $run['session_id'] ? array(
				'run_id'   => $run_id,
				'metadata' => $run['metadata'],
			) : null;
		} catch ( \RuntimeException $error ) {
			return null;
		}
	}

	/**
	 * Read the private sender context of a running, runtime-bound turn.
	 *
	 * @return array{session_id:string,agent:string,hops:int,source:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int},chain:string}|\WP_Error
	 */
	public static function send_source( string $run_id, string $token, string $agent, ?WP_Agent_Workspace_Scope $workspace ): array|\WP_Error {
		$run = self::send_run( self::state( $workspace ), $run_id, $token, $agent );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$metadata = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
		/** @var array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}|null $source */
		$source = $metadata['_send_source'] ?? null;
		if ( null === $source || empty( $source['principal'] ) ) {
			return new \WP_Error( 'agents_send_no_person', 'This turn has no stored asking person.' );
		}
		return array(
			'session_id' => self::string_value( $run['session_id'] ),
			'agent'      => self::run_agent( $run ),
			'hops'       => max( 0, self::int_value( $metadata['hops'] ?? 0 ) ),
			'source'     => $source,
			'chain'      => self::string_value( $metadata['_send_chain'] ?? $run_id ),
		);
	}

	/**
	 * Return private context references, and who asked, only to the holder of this callback turn.
	 *
	 * @return array{targets:array<string,mixed>,source:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}}|null
	 */
	public static function send_callback( string $run_id, string $token, string $session_id, string $agent, ?WP_Agent_Workspace_Scope $workspace ): ?array {
		$run = self::claimed_run_from_state( self::state( $workspace ), $run_id, $token );
		if ( is_wp_error( $run ) || self::is_terminal_status( $run['status'] ?? null ) || ( $run['session_id'] ?? null ) !== $session_id || self::run_agent( $run ) !== $agent ) {
			return null;
		}
		$metadata = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
		$source   = $metadata['_send_source'] ?? null;
		$targets  = $metadata['_send_callback'] ?? null;
		if ( ! is_array( $source ) || ! is_array( $source['input'] ?? null ) || ! is_array( $targets ) ) {
			return null;
		}
		return array(
			'targets' => WP_Agent_Run_Control::string_keyed_array( $targets ),
			'source'  => array(
				'input'     => $source['input'],
				'principal' => is_array( $source['principal'] ?? null ) ? WP_Agent_Run_Control::string_keyed_array( $source['principal'] ) : null,
				'user_id'   => self::int_value( $source['user_id'] ?? 0 ),
			),
		);
	}

	/**
	 * Reserve a send key before posting, or return its saved receipt. Never hold
	 * the run-state lock while dispatching another runtime.
	 *
	 * @param array<string,mixed>|null $receipt Set after the message is sent.
	 * @return array<string,mixed>|true|\WP_Error
	 */
	public static function send_receipt( string $run_id, string $token, string $agent, ?WP_Agent_Workspace_Scope $workspace, string $key, string $target, ?array $receipt = null ): array|true|\WP_Error {
		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $token, $agent, $key, $target, $receipt ): array {
					$run = null === $receipt ? self::send_run( $state, $run_id, $token, $agent ) : self::claimed_run_from_state( $state, $run_id, $token );
					if ( is_wp_error( $run ) ) {
						return array(
							'state'  => $state,
							'result' => $run,
						);
					}
					$sent = is_array( $run['_sent'] ?? null ) ? $run['_sent'] : array();
					if ( null === $receipt && isset( $sent[ $key ] ) ) {
						$entry  = is_array( $sent[ $key ] ) ? $sent[ $key ] : array();
						$result = ( $entry['target'] ?? null ) === $target
							? ( $entry['receipt'] ?? new \WP_Error( 'agents_send_in_progress', 'This send key has already been reserved.', array( 'status' => 409 ) ) )
							: new \WP_Error( 'agents_send_key_conflict', 'This send key belongs to a different target.', array( 'status' => 409 ) );
						return array(
							'state'  => $state,
							'result' => $result,
						);
					}
					if ( null === $receipt && count( $sent ) >= 100 ) {
						return array(
							'state'  => $state,
							'result' => new \WP_Error( 'agents_send_limit', 'This turn cannot reserve any more sends.', array( 'status' => 429 ) ),
						);
					}
					$sent[ $key ] = array(
						'target'  => $target,
						'receipt' => array() === $receipt ? null : $receipt,
					);
					$inflight     = $run['_send_inflight'] ?? null;
					$inflight     = is_array( $inflight ) ? $inflight : array();
					if ( null === $receipt ) {
						$inflight[ $key ] = time() + self::SEND_HOLD_SECONDS;
					} else {
						unset( $inflight[ $key ] );
					}
					$state['runs'][ $run_id ]['_sent']          = $sent;
					$state['runs'][ $run_id ]['_send_inflight'] = $inflight;
					return array(
						'state'  => $state,
						'result' => true,
					);
				},
				$workspace,
				false
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		return is_array( $result ) ? WP_Agent_Run_Control::string_keyed_array( $result ) : ( true === $result || is_wp_error( $result ) ? $result : self::atomic_unavailable( new \RuntimeException( 'Invalid send receipt.' ) ) );
	}

	/**
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function send_run( array $state, string $run_id, string $token, string $agent ): array|\WP_Error {
		$run = self::claimed_run_from_state( $state, $run_id, $token );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		if ( '' === $agent || self::run_agent( $run ) !== $agent || self::STATUS_RUNNING !== $run['status'] || ! empty( $run['_session_pending'] ) ) {
			return new \WP_Error( 'agents_send_run_forbidden', 'Only the agent of a running turn can send messages.', array( 'status' => 403 ) );
		}
		return $run;
	}

	/**
	 * Append canonical message envelopes to the transcript of a claimed run.
	 *
	 * @param string                    $run_id      Run ID.
	 * @param string                    $claim_token Presented run claim token.
	 * @param array<int,mixed>          $messages    Canonical message envelopes or plain role/content messages.
	 * @return array<string,mixed>|\WP_Error Appended envelopes (with stable ids) and run status, or an error.
	 */
	public static function append_run_messages( string $run_id, string $claim_token, array $messages, ?WP_Agent_Workspace_Scope $workspace = null, ?WP_Agent_Conversation_Store $conversation_store = null ) {
		$target = self::claimed_writable_session( $run_id, $claim_token, $workspace, $conversation_store );
		if ( $target instanceof \WP_Error ) {
			return $target;
		}

		$appended = self::normalize_write_messages( $messages );
		if ( $appended instanceof \WP_Error ) {
			return $appended;
		}

		foreach ( $appended as &$message ) {
			if ( self::tracks_reply( $target['run'] ) || WP_Agent_Message::TYPE_INPUT_REQUIRED === $message['type'] || WP_Agent_Transcript_Visibility::is_tool_step( $message ) ) {
				$message['metadata'] = array( '_agents_chat_run_id' => $run_id ) + ( is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array() );
			}
		}
		unset( $message );
		$appended = array_map( static fn( array $message ): array => self::attribute_run_message( $message, $target ), $appended );
		if ( ! WP_Agent_Conversation_Events::append( $target['store'], $target['session_id'], $appended, $target['run'] ) ) {
			return new \WP_Error( 'agents_chat_run_transcript_write_failed', 'The conversation store rejected the transcript write.' );
		}

		return self::claimed_run_view( $target['run'] ) + array(
			'messages' => $appended,
			'count'    => count( $appended ),
		);
	}

	/**
	 * Update (replace in place) one message previously appended to a claimed run.
	 *
	 * Message identity is the envelope `id` assigned on append, so streamed text
	 * can be edited in place without re-appending.
	 *
	 * @param string       $run_id      Run ID.
	 * @param string       $claim_token Presented run claim token.
	 * @param string       $message_id  Stable message id assigned on append.
	 * @param array<mixed> $message     Replacement canonical envelope or plain message.
	 * @return array<string,mixed>|\WP_Error Updated envelope and run status, or an error.
	 */
	public static function update_run_message( string $run_id, string $claim_token, string $message_id, array $message, ?WP_Agent_Workspace_Scope $workspace = null, ?WP_Agent_Conversation_Store $conversation_store = null ) {
		$message_id = trim( $message_id );
		if ( '' === $message_id ) {
			return new \WP_Error( 'agents_chat_run_invalid_message', 'message_id must be a non-empty string.' );
		}

		$publish = null;
		$defer   = static function ( \Closure $notify ) use ( &$publish ): void {
			$publish = $notify;
		};
		// A read/replace transcript edit must not overwrite a concurrent routed append.
		try {
			/** @var array<string,mixed>|\WP_Error $result */
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $claim_token, $message_id, $message, $workspace, $conversation_store, $defer ): array {
					return array(
						'state'  => $state,
						'result' => self::replace_run_message( $run_id, $claim_token, $message_id, $message, $workspace, $conversation_store, $defer ),
					);
				},
				$workspace,
				null === $workspace && ( ! class_exists( '\wpdb' ) || self::run_is_unowned( $run_id, $workspace ) )
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		if ( null !== $publish ) {
			$publish();
		}
		return $result;
	}

	/**
	 * Replace an existing message while holding the run-state mutation lock.
	 *
	 * @param array<mixed> $message Replacement message.
	 * @param callable(\Closure():void):void $defer Capture post-commit notification.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function replace_run_message( string $run_id, string $claim_token, string $message_id, array $message, ?WP_Agent_Workspace_Scope $workspace, ?WP_Agent_Conversation_Store $conversation_store, callable $defer ) {
		$target = self::claimed_writable_session( $run_id, $claim_token, $workspace, $conversation_store );
		if ( $target instanceof \WP_Error ) {
			return $target;
		}

		try {
			$replacement = WP_Agent_Message::normalize( $message );
		} catch ( \InvalidArgumentException $error ) {
			return new \WP_Error( 'agents_chat_run_invalid_message', $error->getMessage() );
		}

		$transcript = $target['messages'];
		$updated    = null;
		foreach ( $transcript as $index => $stored ) {
			if ( ! is_array( $stored ) || self::string_value( $stored['id'] ?? '' ) !== $message_id ) {
				continue;
			}

			// An in-place edit cannot transfer a tool step to another requester.
			$stored_metadata = is_array( $stored['metadata'] ?? null ) ? $stored['metadata'] : array();
			$new_metadata    = is_array( $replacement['metadata'] ?? null ) ? $replacement['metadata'] : array();
			$tracks_run      = self::tracks_reply( $target['run'] ) || WP_Agent_Transcript_Visibility::is_tool_step( $stored );
			if ( $tracks_run && ( $stored_metadata['_agents_chat_run_id'] ?? null ) !== $run_id ) {
				break;
			}
			if ( $tracks_run || WP_Agent_Message::TYPE_INPUT_REQUIRED === $replacement['type'] || WP_Agent_Transcript_Visibility::is_tool_step( $replacement ) ) {
				$new_metadata['_agents_chat_run_id'] = $run_id;
			}
			if ( isset( $stored_metadata['_agents_sent'] ) ) {
				break;
			}
			unset( $new_metadata['_agents_send_origin'], $new_metadata['_agents_sent'], $new_metadata['origin'], $new_metadata['sent'] );
			foreach ( array( 'agent_slug', 'author_id', 'author_display_name', 'author_is_bot' ) as $field ) {
				unset( $new_metadata[ $field ] );
				if ( array_key_exists( $field, $stored_metadata ) ) {
					$new_metadata[ $field ] = $stored_metadata[ $field ];
				}
			}
			$replacement['metadata'] = $new_metadata;
			$replacement             = WP_Agent_Transcript_Visibility::stamp( $replacement, $target['run'], $target['session'] );

			$replacement['id'] = $message_id;
			if ( ! isset( $replacement['created_at'] ) && is_string( $stored['created_at'] ?? null ) && '' !== $stored['created_at'] ) {
				$replacement['created_at'] = $stored['created_at'];
			}
			$replacement['updated_at'] = self::now();
			$transcript[ $index ]      = $replacement;
			$updated                   = $replacement;
			break;
		}

		if ( null === $updated ) {
			return new \WP_Error( 'agents_chat_run_message_not_found', 'No transcript message was found for the requested message_id.' );
		}

		// Other agents may be adding messages, so change only this one where the store can.
		$written = $target['store'] instanceof WP_Agent_Table_Conversation_Store
			? $target['store']->update_message( $target['session_id'], $updated )
			: self::replace_session_transcript( $target, $transcript );
		if ( ! $written ) {
			return new \WP_Error( 'agents_chat_run_transcript_write_failed', 'The conversation store rejected the transcript write.' );
		}

		$defer( static fn() => WP_Agent_Conversation_Events::messages_saved( $target['store'], $target['session_id'], array( $updated ), $target['run'] ) );

		return self::claimed_run_view( $target['run'] ) + array( 'message' => $updated );
	}

	/**
	 * Append lifecycle events to a claimed run.
	 *
	 * @param string                            $run_id      Run ID.
	 * @param string                            $claim_token Presented run claim token.
	 * @param array<int,mixed>                  $events      Events with `type`, optional `message`, optional `metadata`.
	 * @return array<string,mixed>|\WP_Error Appended events and run status, or an error.
	 */
	public static function append_run_events( string $run_id, string $claim_token, array $events, ?WP_Agent_Workspace_Scope $workspace = null ) {
		$pending_events = array();
		$rename         = '';
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) ) {
				return new \WP_Error( 'agents_chat_run_invalid_event', 'Each event must be an object.' );
			}
			$type = trim( self::string_value( $event['type'] ?? '' ) );
			if ( '' === $type ) {
				return new \WP_Error( 'agents_chat_run_invalid_event', 'Each event requires a non-empty type.' );
			}
			$entry = array(
				'type'     => $type,
				'metadata' => is_array( $event['metadata'] ?? null ) ? WP_Agent_Run_Control::string_keyed_array( $event['metadata'] ) : array(),
			);
			if ( isset( $event['message'] ) ) {
				$entry['message'] = self::string_value( $event['message'] );
			}
			$pending_events[] = $entry;
			if ( 'rename' === $type ) {
				$rename = $entry['message'] ?? '';
			}
		}

		if ( array() === $pending_events ) {
			return new \WP_Error( 'agents_chat_run_invalid_event', 'events must contain at least one event.' );
		}

		$allow_legacy = null === $workspace && ( ! class_exists( '\wpdb' ) || self::run_is_unowned( $run_id, $workspace ) );
		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $claim_token, $pending_events ): array {
					$run = self::claimed_run_from_state( $state, $run_id, $claim_token );
					if ( $run instanceof \WP_Error ) {
						return array(
							'state'  => $state,
							'result' => $run,
						);
					}
					if ( self::is_terminal_status( $run['status'] ?? null ) ) {
						return array(
							'state'  => $state,
							'result' => new \WP_Error( 'agents_chat_run_already_finished', 'The chat run has already reached a terminal status.' ),
						);
					}

					$stored   = array_values( $state['events'][ $run_id ] ?? array() );
					$appended = array();
					foreach ( $pending_events as $entry ) {
						$entry['id']         = (string) count( $stored );
						$entry['created_at'] = self::now();
						$stored[]            = $entry;
						$appended[]          = $entry;
					}
					$state['events'][ $run_id ] = $stored;

					return array(
						'state'  => $state,
						'result' => self::claimed_run_view( $run ) + array(
							'events' => $appended,
							'count'  => count( $appended ),
						),
					);
				},
				$workspace,
				$allow_legacy
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}

		if ( ! is_array( $result ) ) {
			return $result instanceof \WP_Error ? $result : new \WP_Error( 'agents_chat_run_atomic_unavailable', 'Atomic chat event append returned an invalid result.' );
		}
		$result = WP_Agent_Run_Control::string_keyed_array( $result );
		if ( '' !== $rename ) {
			try {
				self::apply_run_rename( $run_id, $claim_token, $workspace, self::display_line( $rename, 80 ) );
			} catch ( \Throwable ) {
				// The title is best-effort; the event has already been committed.
				return $result;
			}
		}
		return $result;
	}

	/** Apply a runtime title only while the session still has its default title. */
	private static function apply_run_rename( string $run_id, string $claim_token, ?WP_Agent_Workspace_Scope $workspace, string $name ): void {
		if ( '' === $name ) {
			return;
		}
		$target = self::claimed_writable_session( $run_id, $claim_token, $workspace, null, false );
		if ( $target instanceof \WP_Error ) {
			return;
		}
		$title = WP_Agent_Conversation_Sessions::title_source_text( $target['session']['title'] ?? null );
		if ( '' !== $title ) {
			// Look for the opening user message without loading the whole transcript.
			$page = $target['store']->read_messages( $target['session_id'], 0, 20 );
			if ( ! is_array( $page ) || ! self::matches_opening_title( $title, $page['messages'] ) ) {
				return;
			}
		}
		$target['store']->update_title( $target['session_id'], $name );
	}

	/** @param list<mixed> $messages Opening page of transcript messages. */
	private static function matches_opening_title( string $title, array $messages ): bool {
		foreach ( $messages as $message ) {
			if ( ! is_array( $message ) || 'user' !== ( $message['role'] ?? null ) ) {
				continue;
			}
			$content   = $message['content'] ?? null;
			$generated = WP_Agent_Conversation_Sessions::message_thread_title( $content, $message['metadata'] ?? null );
			$prefix    = rtrim( preg_replace( '/(?:…|\.{3})$/u', '', $title ) ?? '' );
			return $generated === $title
				|| ( '' !== $prefix && str_starts_with( WP_Agent_Conversation_Sessions::title_source_text( $content ), $prefix ) );
		}
		return false;
	}

	/**
	 * Transition the status of a claimed run.
	 *
	 * A committed cancellation request stays visible: a non-honoring status is
	 * coerced to `cancelling` (non-terminal) or `cancelled` (terminal), exactly
	 * like the in-process finish path, so external runtimes observe cancellation
	 * through the returned `status`/`cancelled` fields.
	 *
	 * Each call renews the lease of a run started with one.
	 *
	 * `waiting_for_agent` lets go of the session until the agent is back. Setting
	 * such a run to `running` takes the session again, or returns
	 * `agents_chat_run_session_busy` while another run holds it.
	 *
	 * @param string      $run_id Run ID.
	 * @param string      $claim_token Presented run claim token.
	 * @param string      $status Requested canonical status (any chat status except `queued`).
	 * @param string|null $reply  Reply text of the turn, read back by its A2A task.
	 * @return array<string,mixed>|\WP_Error Normalized run, or an error.
	 */
	public static function set_run_status( string $run_id, string $claim_token, string $status, ?WP_Agent_Workspace_Scope $workspace = null, ?string $reply = null ) {
		$requested = strtolower( trim( $status ) );
		if ( ! in_array( $requested, self::statuses(), true ) || self::STATUS_QUEUED === $requested ) {
			return new \WP_Error( 'agents_chat_run_invalid_status', 'status must be a canonical chat run status other than queued.' );
		}

		$allow_legacy = null === $workspace && ( ! class_exists( '\wpdb' ) || self::run_is_unowned( $run_id, $workspace ) );
		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $claim_token, $requested, $reply ): array {
					$run = self::claimed_run_from_state( $state, $run_id, $claim_token );
					if ( $run instanceof \WP_Error ) {
						return array(
							'state'  => $state,
							'result' => $run,
						);
					}

					$run                      = self::normalize_cancellation_state( $run );
					$state['runs'][ $run_id ] = $run;
					if ( self::is_terminal_status( $run['status'] ?? null ) ) {
						return array(
							'state'  => $state,
							'result' => self::claimed_run_view( $run ),
						);
					}

					$previous_status     = $run['status'] ?? null;
					$honors_cancellation = in_array( $requested, array( self::STATUS_CANCELLED, self::STATUS_INTERRUPTED ), true );
					$next                = $requested;
					if ( self::is_cancellation_requested( $run ) && ! $honors_cancellation ) {
						// An agent that can't be reached can't confirm the cancellation either.
						$next = self::has_let_go( $requested ) ? self::STATUS_CANCELLED : self::STATUS_CANCELLING;
					}
					if ( self::STATUS_WAITING_FOR_AGENT === $previous_status && ( self::STATUS_COMPLETED === $next || ! self::has_let_go( $next ) ) && null !== self::active_session_claim( $state['runs'], self::string_value( $run['session_id'] ?? '' ), $run_id, self::run_agent( $run ) ) ) {
						return array(
							'state'  => $state,
							'result' => self::session_busy(),
						);
					}
					if ( self::STATUS_WAITING_FOR_AGENT === $next && $next !== $previous_status ) {
						// Counted from the first wait, so an agent that keeps dropping out doesn't wait forever.
						$run['_waiting_until'] ??= time() + self::WAITING_FOR_AGENT_SECONDS;
					}

					if ( isset( $run['_lease_seconds'] ) ) {
						$run['_lease_until'] = time() + self::int_value( $run['_lease_seconds'] );
					}
					if ( null !== $reply ) {
						$run['metadata'] = array( 'a2a_output_reply' => $reply ) + ( is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array() );
					}
					$run['status']            = $next;
					$run['updated_at']        = self::now();
					$run                      = self::normalize_cancellation_state( $run );
					$state['runs'][ $run_id ] = $run;
					$state                    = self::record_event( $state, $run_id, self::is_terminal_status( $next ) ? 'run_finished' : 'run_updated', array( 'status' => $next ) );
					return self::transition_result( $state, $run, true, $previous_status );
				},
				$workspace,
				$allow_legacy
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}

		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		return is_array( $result ) ? self::publish_transition( $result, $workspace ) : new \WP_Error( 'agents_chat_run_atomic_unavailable', 'Atomic chat status transition returned an invalid result.' );
	}

	/** Update only the run-control row, without a heartbeat, event or transcript write. */
	public static function set_activity( string $run_id, string $claim_token, ?string $label, ?WP_Agent_Workspace_Scope $workspace ): true|\WP_Error {
		$label = self::display_line( $label );
		try {
			$result = self::commit_state(
				static function ( array $state ) use ( $run_id, $claim_token, $label ): array {
					$run = self::running_claim( $state, $run_id, $claim_token );
					if ( is_wp_error( $run ) ) {
						return array(
							'state'  => $state,
							'result' => $run,
						);
					}
					if ( '' === $label ) {
						unset( $state['runs'][ $run_id ]['_activity_label'] );
					} elseif ( ( $run['_activity_label'] ?? null ) !== $label ) {
						$state['runs'][ $run_id ]['_activity_label'] = $label;
					}
					return array(
						'state'  => $state,
						'result' => true,
					);
				},
				$workspace,
				false
			);
			return $result instanceof \WP_Error ? $result : true;
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
	}

	/**
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function running_claim( array $state, string $run_id, string $claim_token ): array|\WP_Error {
		$run = self::claimed_run_from_state( $state, $run_id, $claim_token );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		if ( self::STATUS_RUNNING !== ( $run['status'] ?? null ) || ! empty( $run['_session_pending'] ) || ( isset( $run['_lease_until'] ) && self::int_value( $run['_lease_until'] ) <= time() ) ) {
			return new \WP_Error( 'agents_chat_run_not_running', 'The run is not running.' );
		}
		return $run;
	}

	private static function display_line( ?string $text, int $limit = 160 ): string {
		return mb_substr( trim( preg_replace( '/[\p{Z}\p{Cc}]+/u', ' ', wp_strip_all_tags( $text ?? '' ) ) ?? '' ), 0, $limit, 'UTF-8' );
	}

	private static function wait_key( string $session_id, string $agent ): string {
		return hash( 'sha256', $session_id . "\0" . $agent );
	}

	/** @param array<string,mixed> $wait Stored wait. */
	private static function wait_visible( array $wait ): bool {
		return self::int_value( $wait['_expires'] ?? 0 ) > time();
	}

	/**
	 * Set a wait from a running claim, or update/clear it using its own credential.
	 * The agent's running turn replaces or clears an earlier wait, whose credential may be lost.
	 *
	 * @param array<string,mixed> $input Canonical ability input.
	 * @return array{wait_id:?string,wait_token:?string}|\WP_Error
	 */
	public static function set_wait( array $input, ?WP_Agent_Workspace_Scope $workspace ): array|\WP_Error {
		if ( ! array_key_exists( 'wake_at', $input ) ) {
			return new \WP_Error( 'agents_chat_wait_invalid_time', 'wake_at is required.' );
		}
		$wake_at = $input['wake_at'];
		$wake    = null;
		if ( null !== $wake_at ) {
			// Accept UTC ISO 8601, including the milliseconds emitted by Date.toISOString().
			$wake = is_string( $wake_at ) && preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,3})?(?:Z|\+00:00)$/D', $wake_at ) ? strtotime( $wake_at ) : false;
			if ( ! is_string( $wake_at ) || false === $wake || ! checkdate( (int) substr( $wake_at, 5, 2 ), (int) substr( $wake_at, 8, 2 ), (int) substr( $wake_at, 0, 4 ) ) || substr( $wake_at, 11, 8 ) !== gmdate( 'H:i:s', $wake ) ) {
				return new \WP_Error( 'agents_chat_wait_invalid_time', 'wake_at must be a UTC ISO 8601 timestamp or null.' );
			}
		}
		$reason = self::display_line( self::string_value( $input['reason'] ?? '' ) );
		return self::mutate_waits(
			static function ( array $state ) use ( $input, $wake, $reason ): array {
				$token = self::string_value( $input['wait_token'] ?? '' );
				if ( isset( $input['wait_token'] ) ) {
					$key  = self::wait_key( self::string_value( $input['session_id'] ?? '' ), self::string_value( $input['agent'] ?? '' ) );
					$wait = self::authorized_wait( $state['waits'][ $key ] ?? array(), $token );
					if ( is_wp_error( $wait ) ) {
						return array(
							'state'  => $state,
							'result' => $wait,
						);
					}
				} else {
					$run_id = self::string_value( $input['run_id'] ?? '' );
					$run    = self::running_claim( $state, $run_id, self::string_value( $input['claim_token'] ?? '' ) );
					if ( is_wp_error( $run ) ) {
						return array(
							'state'  => $state,
							'result' => $run,
						);
					}
					$session_id = self::string_value( $run['session_id'] ?? '' );
					$agent      = self::run_agent( $run );
					$key        = self::wait_key( $session_id, $agent );
					if ( '' === $agent || '' === $session_id ) {
						return array(
							'state'  => $state,
							'result' => new \WP_Error( 'agents_chat_wait_unavailable', 'A wait requires a running conversation turn of an agent.' ),
						);
					}
					$token = 'wait_claim_' . bin2hex( random_bytes( 32 ) );
					$wait  = array(
						'wait_id'     => self::generate_run_id( 'wait_' ),
						'session_id' => $session_id,
						'agent'      => $agent,
						'run_id'     => $run_id,
						'_owner'     => self::string_value( $run['_owner'] ?? '' ),
						'_token'     => hash( 'sha256', $token ),
					);
				}
				if ( null === $wake ) {
					unset( $state['waits'][ $key ] );
					return array(
						'state'  => $state,
						'result' => array(
							'wait_id'     => null,
							'wait_token' => null,
						),
					);
				}
				if ( $wake + self::WAIT_GRACE_SECONDS <= time() ) {
					return array(
						'state'  => $state,
						'result' => new \WP_Error( 'agents_chat_wait_invalid_time', 'wake_at is past the wait grace period.' ),
					);
				}
				$wait['wake_at']         = gmdate( 'Y-m-d\TH:i:s\Z', $wake );
				$wait['reason']         = '' === $reason ? null : $reason;
				$wait['_expires']       = $wake + self::WAIT_GRACE_SECONDS;
				$state['waits'][ $key ] = $wait;
				return array(
					'state'  => $state,
					'result' => array(
						'wait_id'     => self::string_value( $wait['wait_id'] ),
						'wait_token' => $token,
					),
				);
			},
			$workspace
		);
	}

	/**
	 * @param array<string,mixed> $wait Stored wait.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function authorized_wait( array $wait, string $token ): array|\WP_Error {
		if ( ! self::wait_visible( $wait ) || '' === $token || ! hash_equals( self::string_value( $wait['_token'] ?? '' ), hash( 'sha256', $token ) ) ) {
			return new \WP_Error( 'agents_chat_wait_forbidden', 'The wait is unavailable to the presented wait credential.' );
		}
		return $wait;
	}

	/**
	 * Queue a control for the original runtime. The caller must authorize sending.
	 *
	 * @param array{type:string,key:string} $owner Verified conversation owner.
	 * @return array{accepted:bool}|\WP_Error
	 */
	public static function request_wait_control( string $session_id, string $agent, string $wait_id, string $action, string $request_id, array $owner, ?WP_Agent_Workspace_Scope $workspace ): array|\WP_Error {
		if ( ! in_array( $action, array( 'wake_now', 'cancel' ), true ) || ! self::is_valid_run_id( $request_id ) ) {
			return new \WP_Error( 'agents_chat_wait_invalid_control', 'A valid action and request_id are required.' );
		}
		$key    = self::wait_key( $session_id, $agent );
		$result = self::mutate_waits(
			static function ( array $state ) use ( $key, $owner, $wait_id, $action, $request_id ): array {
				$wait = $state['waits'][ $key ] ?? array();
				if ( ! self::wait_visible( $wait ) || ( $wait['wait_id'] ?? null ) !== $wait_id || ! self::owner_matches( $wait['_owner'] ?? null, $owner ) ) {
					return array(
						'state'  => $state,
						'result' => new \WP_Error( 'agents_chat_wait_not_found', 'No matching wait was found.', array( 'status' => 404 ) ),
					);
				}
				$requests = is_array( $wait['_requests'] ?? null ) ? $wait['_requests'] : array();
				if ( isset( $requests[ $request_id ] ) ) {
					$result = $requests[ $request_id ] === $action ? array() : new \WP_Error( 'agents_chat_wait_request_conflict', 'This request_id already identifies another action.' );
					return array(
						'state'  => $state,
						'result' => $result,
					);
				}
				if ( count( $requests ) >= self::MAX_WAIT_REQUESTS ) {
					return array(
						'state'  => $state,
						'result' => new \WP_Error( 'agents_chat_wait_queue_full', 'This wait cannot accept more requests.' ),
					);
				}
				$item                                = array(
					'run_id'            => $wait['run_id'] ?? '',
					'session_id'        => $wait['session_id'] ?? '',
					'agent_slug'        => $wait['agent'] ?? '',
					'wait_id'            => $wait_id,
					'queued_message_id' => self::generate_run_id( 'wait_input_' ),
					'request_id'        => $request_id,
					'action'            => $action,
				);
				$state['waits'][ $key ]['_requests'] = array( $request_id => $action ) + $requests;
				$state['waits'][ $key ]['_input']    = array_merge( is_array( $wait['_input'] ?? null ) ? $wait['_input'] : array(), array( $item ) );
				return array(
					'state'  => $state,
					'result' => $item,
				);
			},
			$workspace
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( array() !== $result ) {
			do_action( 'agents_chat_run_input_queued', $result, $workspace );
		}
		return array( 'accepted' => true );
	}

	/** Verify the independent wait credential without exposing it to readers. */
	public static function verify_wait_claim( string $session_id, string $agent, string $token, ?WP_Agent_Workspace_Scope $workspace ): bool {
		$key   = self::wait_key( $session_id, $agent );
		$state = WP_Agent_Run_Control::state( self::OPTION_KEY, $workspace );
		return ! is_wp_error( self::authorized_wait( $state['waits'][ $key ] ?? array(), $token ) );
	}

	/** @return array<string,mixed>|\WP_Error */
	public static function claim_wait_input( string $session_id, string $agent, string $token, ?WP_Agent_Workspace_Scope $workspace ): array|\WP_Error {
		$key = self::wait_key( $session_id, $agent );
		return self::mutate_waits(
			static function ( array $state ) use ( $key, $token ): array {
				$wait = self::authorized_wait( $state['waits'][ $key ] ?? array(), $token );
				if ( is_wp_error( $wait ) ) {
					return array(
						'state'  => $state,
						'result' => $wait,
					);
				}
				$items = is_array( $wait['_input'] ?? null ) ? array_values( $wait['_input'] ) : array();
				unset( $state['waits'][ $key ]['_input'] );
				return array(
					'state'  => $state,
					'result' => array(
						'events' => $items,
						'count'  => count( $items ),
					),
				);
			},
			$workspace
		);
	}

	/**
	 * @template TResult of array<string,mixed>
	 * @param callable(array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}):array{state:array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>},result:TResult|\WP_Error} $mutation Wait mutation.
	 * @return TResult|\WP_Error
	 */
	private static function mutate_waits( callable $mutation, ?WP_Agent_Workspace_Scope $workspace ): array|\WP_Error {
		try {
			$result = self::commit_state(
				static function ( array $state ) use ( $mutation ): array {
					$mutated = $mutation( self::prune_waits( $state ) );
					if ( empty( $mutated['state']['waits'] ) ) {
						unset( $mutated['state']['waits'] );
					}
					return $mutated;
				},
				$workspace,
				false
			);
			return $result;
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
	}

	/**
	 * Claim queued user input for a claimed run.
	 *
	 * Interactive turns (for example `input_required`) are answered by clients
	 * through `agents/queue-chat-message`; this drains those answers for the
	 * runtime holding the run claim, along with routed user messages that would
	 * otherwise start a new turn for this agent.
	 *
	 * @param string $run_id      Run ID.
	 * @param string $claim_token Presented run claim token.
	 * @return array<string,mixed>|\WP_Error Claimed queue items and run status, or an error.
	 */
	public static function claim_run_input( string $run_id, string $claim_token, ?WP_Agent_Workspace_Scope $workspace = null ) {
		$allow_legacy = null === $workspace && ( ! class_exists( '\wpdb' ) || self::run_is_unowned( $run_id, $workspace ) );
		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $claim_token, $workspace ): array {
					$run = self::claimed_run_from_state( $state, $run_id, $claim_token );
					if ( $run instanceof \WP_Error ) {
						return array(
							'state'  => $state,
							'result' => $run,
						);
					}

					$session_id = self::string_value( $run['session_id'] ?? '' );
					$owner      = self::string_value( $run['_owner'] ?? '' );
					$claimed    = array();
					$remaining  = array();
					foreach ( array_values( $state['queues'][ $session_id ] ?? array() ) as $item ) {
						if ( self::string_value( $item['_owner'] ?? '' ) === $owner && self::string_value( $item['run_id'] ?? '' ) === $run_id ) {
							if ( isset( $item['question_id'] ) ) {
								// Keep the claim visible even if another request cached the pre-answer transcript.
								$state = self::record_event( $state, $run_id, 'question_answer_claimed', array( 'message_id' => $item['question_id'] ) );
							}
							$claimed[] = self::public_queue_item( $item );
							continue;
						}
						$remaining[] = $item;
					}
					if ( array() === $remaining ) {
						unset( $state['queues'][ $session_id ] );
					} else {
						$state['queues'][ $session_id ] = $remaining;
					}

					$waiting                  = self::claim_waiting_messages( $run, $workspace );
					$state['runs'][ $run_id ] = $waiting['run'];
					$claimed                  = array_merge( $claimed, $waiting['messages'] );
					return array(
						'state'  => $state,
						'result' => self::claimed_run_view( $run ) + array(
							'messages' => $claimed,
							'count'    => count( $claimed ),
						),
					);
				},
				$workspace,
				$allow_legacy
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}

		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		return is_array( $result ) ? WP_Agent_Run_Control::string_keyed_array( $result ) : new \WP_Error( 'agents_chat_run_atomic_unavailable', 'Atomic chat input claim returned an invalid result.' );
	}

	/**
	 * Identify a routed user message the blocking run can take as input.
	 * One the agent still has to judge needs its own turn.
	 *
	 * @param array<mixed>        $item Waiting turn.
	 * @param array<string,mixed> $run  Blocking run.
	 */
	private static function waiting_input_id( array $item, array $run ): string {
		$input = is_array( $item['input'] ?? null ) ? $item['input'] : array();
		$turn  = is_array( $item['turn'] ?? null ) ? $item['turn'] : array();
		$agent = self::run_agent( $run );
		if ( ! empty( $item['input_claimed'] ) || self::has_let_go( $run['status'] ?? null ) || self::is_cancellation_requested( $run ) || '' === $agent || ( $turn['agent_slug'] ?? null ) !== $agent
			|| ! empty( $turn['judge'] ) || 0 !== ( $turn['depth'] ?? null ) || isset( $input['_agents_send_origin'] ) || isset( $input['_agents_send_callback_for'] ) ) {
			return '';
		}
		return self::string_value( $input['_agents_chat_input_id'] ?? null );
	}

	/**
	 * Resolve the payload before consuming anything. Both marking the head and
	 * keeping the other responders are part of the run-state mutation.
	 *
	 * @param array<string,mixed> $run Claimed run.
	 * @return array{run:array<string,mixed>,messages:list<array<string,mixed>>}
	 */
	private static function claim_waiting_messages( array $run, ?WP_Agent_Workspace_Scope $workspace ): array {
		$items = is_array( $run['_waiting_turns'] ?? null ) ? $run['_waiting_turns'] : array();
		$ids   = array();
		foreach ( $items as $id => $item ) {
			$message_id = is_array( $item ) ? self::waiting_input_id( $item, $run ) : '';
			if ( '' !== $message_id ) {
				$ids[ $id ] = $message_id;
			}
		}
		$result = array(
			'run'      => $run,
			'messages' => array(),
		);
		if ( array() === $ids ) {
			return $result;
		}

		$session_id = self::string_value( $run['session_id'] ?? '' );
		$store      = WP_Agent_Conversation_Sessions::get_store();
		$session    = $store?->get_session( $session_id );
		$owner      = null === $session ? null : agents_conversation_sessions_row_owner( $session );
		$scope      = $workspace ?? WP_Agent_Workspace_Scope::from_parts( 'site', function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : 'default' );
		if ( null === $session || ( $session['session_id'] ?? null ) !== $session_id || null === $owner
			|| ! self::fingerprint_matches( $run['_owner'] ?? null, self::owner_fingerprint( $owner ) ) || ! agents_conversation_sessions_session_matches_workspace( $session, $scope ) ) {
			return $result;
		}
		$messages = array();
		foreach ( is_array( $session['messages'] ?? null ) ? $session['messages'] : array() as $message ) {
			if ( is_array( $message ) && 'user' === ( $message['role'] ?? null ) && ! WP_Agent_Transcript_Visibility::is_tool_step( $message ) && is_string( $message['id'] ?? null ) ) {
				$messages[ $message['id'] ] = $message;
			}
		}
		$agent    = self::run_agent( $run );
		$run_id   = self::string_value( $run['run_id'] ?? '' );
		$released = is_array( $run['_released_turns'] ?? null ) ? $run['_released_turns'] : array();
		foreach ( $ids as $id => $message_id ) {
			$item     = $items[ $id ];
			$message  = $messages[ $message_id ] ?? null;
			$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
			if ( ! is_array( $item ) || null === $message || ( $metadata['_agents_chat_ingress_id'] ?? null ) !== $message_id
				|| ! agents_chat_waiting_input_allowed( $item, $agent, $owner, $session ) ) {
				continue;
			}
			$result['messages'][] = array(
				'queued_message_id'   => $message_id,
				'message_id'          => $message_id,
				'run_id'              => $run_id,
				'session_id'          => $session_id,
				'agent'               => $agent,
				'message'             => self::string_value( $message['content'] ?? '' ),
				'attachments'         => WP_Agent_Message::url_attachments( $message['attachments'] ?? null ),
				'author_id'           => self::string_value( $metadata['author_id'] ?? '' ),
				'author_display_name' => self::string_value( $metadata['author_display_name'] ?? '' ),
				'created_at'          => self::string_value( $message['created_at'] ?? '' ),
			);
			$released[ $id ]      = array(
				'run_id'        => $run_id,
				'metadata'      => self::waiting_turn_metadata( $item ),
				'input_claimed' => true,
			);
			if ( empty( $item['turns'] ) ) {
				unset( $items[ $id ] );
			} else {
				$items[ $id ] = array( 'input_claimed' => true ) + $item;
			}
		}
		if ( array() !== $result['messages'] ) {
			$result['run']['_waiting_turns']  = $items;
			$result['run']['_released_turns'] = $released;
		}
		return $result;
	}

	/**
	 * Resolve the raw stored run for a presented claim token.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Stored state.
	 * @return array<string,mixed>|\WP_Error Raw stored run.
	 */
	private static function claimed_run_from_state( array $state, string $run_id, string $claim_token ) {
		$run = $state['runs'][ $run_id ] ?? null;
		if ( ! is_array( $run ) ) {
			return new \WP_Error( 'agents_chat_run_not_found', 'No chat run was found for the requested run_id.' );
		}

		$stored      = self::string_value( $run['_claim_token'] ?? '' );
		$claim_token = trim( $claim_token );
		if ( '' === $claim_token || '' === $stored || ! hash_equals( $stored, $claim_token ) ) {
			return new \WP_Error( 'agents_chat_run_claim_forbidden', 'The chat run is not writable with the presented run claim.' );
		}

		return $run;
	}

	/**
	 * Normalize a claimed run into the public write-result envelope.
	 *
	 * @param array<string,mixed> $run Raw stored run.
	 * @return array<string,mixed>
	 */
	private static function claimed_run_view( array $run ): array {
		$normalized              = self::normalize_run( self::normalize_cancellation_state( $run ) );
		$normalized['cancelled'] = (bool) ( $normalized['cancelled'] ?? false );
		return $normalized;
	}

	/**
	 * Resolve the writable transcript session for a claimed run.
	 *
	 * @return array{run:array<string,mixed>,session:array<string,mixed>,session_id:string,store:WP_Agent_Conversation_Store,messages:array<int,mixed>}|\WP_Error
	 */
	private static function claimed_writable_session( string $run_id, string $claim_token, ?WP_Agent_Workspace_Scope $workspace, ?WP_Agent_Conversation_Store $conversation_store, bool $include_messages = true ) {
		$run = self::claimed_run_from_state( self::state( $workspace ), $run_id, $claim_token );
		if ( $run instanceof \WP_Error ) {
			return $run;
		}
		if ( self::is_terminal_status( $run['status'] ?? null ) ) {
			return new \WP_Error( 'agents_chat_run_already_finished', 'The chat run has already reached a terminal status.' );
		}
		if ( self::STATUS_WAITING_FOR_AGENT === ( $run['status'] ?? null ) ) {
			return new \WP_Error( 'agents_chat_run_waiting_for_agent', 'The chat run is waiting for its agent. Set its status to running before writing to the conversation.', array( 'status' => 409 ) );
		}

		$session_id = self::string_value( $run['session_id'] ?? '' );
		if ( '' === $session_id || ! empty( $run['_session_pending'] ) || str_starts_with( $session_id, 'pending:' ) ) {
			return new \WP_Error( 'agents_chat_run_session_pending', 'The chat run is not bound to a canonical conversation session yet.' );
		}

		$conversation_store ??= WP_Agent_Conversation_Sessions::get_store();
		if ( ! $conversation_store instanceof WP_Agent_Conversation_Store ) {
			return new \WP_Error( 'agents_chat_run_session_store_required', 'Claim-bound transcript writes require an authoritative conversation session store.' );
		}

		$session = $conversation_store->get_session( $session_id, $include_messages );
		if ( ! is_array( $session ) ) {
			return new \WP_Error( 'agents_chat_run_session_not_found', 'No conversation session was found for the claimed run.' );
		}

		if ( array_key_exists( 'messages', $session ) && ! is_array( $session['messages'] ) ) {
			return new \WP_Error( 'agents_chat_run_session_unreadable', 'The conversation transcript for the claimed run could not be read.' );
		}

		return array(
			'run'        => $run,
			'session'    => $session,
			'session_id' => $session_id,
			'store'      => $conversation_store,
			'messages'   => is_array( $session['messages'] ?? null ) ? array_values( $session['messages'] ) : array(),
		);
	}

	/**
	 * Normalize appended envelopes and assign stable message identity.
	 *
	 * @param array<int,mixed> $messages Raw messages.
	 * @return list<array<string,mixed>>|\WP_Error
	 */
	private static function normalize_write_messages( array $messages ) {
		if ( array() === $messages ) {
			return new \WP_Error( 'agents_chat_run_invalid_message', 'messages must contain at least one message.' );
		}

		$normalized = array();
		foreach ( $messages as $message ) {
			if ( ! is_array( $message ) ) {
				return new \WP_Error( 'agents_chat_run_invalid_message', 'Each message must be an object.' );
			}
			try {
				$envelope = WP_Agent_Message::normalize( $message );
			} catch ( \InvalidArgumentException $error ) {
				return new \WP_Error( 'agents_chat_run_invalid_message', $error->getMessage() );
			}
			if ( '' === self::string_value( $envelope['id'] ?? '' ) ) {
				$envelope['id'] = WP_Agent_Run_Control::generate_run_id( 'msg_' );
			}
			if ( '' === self::string_value( $envelope['created_at'] ?? '' ) ) {
				$envelope['created_at'] = self::now();
			}
			$normalized[] = $envelope;
		}

		return $normalized;
	}

	/**
	 * Explicit rewrite path for editing an existing streamed message in place.
	 *
	 * @param array{session:array<string,mixed>,session_id:string,store:WP_Agent_Conversation_Store} $target  Resolved session target.
	 * @param array<int,mixed>                                                                      $messages Complete transcript.
	 */
	private static function replace_session_transcript( array $target, array $messages ): bool {
		$session              = $target['session'];
		$provider_response_id = is_string( $session['provider_response_id'] ?? null ) && '' !== $session['provider_response_id'] ? $session['provider_response_id'] : null;

		return $target['store']->update_session(
			$target['session_id'],
			array_values( $messages ),
			is_array( $session['metadata'] ?? null ) ? $session['metadata'] : array(),
			self::string_value( $session['provider'] ?? '' ),
			self::string_value( $session['model'] ?? '' ),
			$provider_response_id
		);
	}

	/**
	 * @param array<string,mixed> $message Canonical message.
	 * @param array{run:array<string,mixed>,session:array<string,mixed>} $target Claimed session.
	 * @return array<string,mixed>
	 */
	private static function attribute_run_message( array $message, array $target ): array {
		$metadata  = $target['run']['metadata'] ?? null;
		$metadata  = is_array( $metadata ) ? $metadata : array();
		$principal = $metadata['principal'] ?? null;
		$user_id   = is_array( $principal ) ? self::int_value( $principal['acting_user_id'] ?? 0 ) : 0;
		$agent     = self::string_value( $metadata['agent'] ?? '' );
		return WP_Agent_Message::with_turn_author( $message, '' !== $agent ? $agent : self::string_value( $target['session']['agent_slug'] ?? '' ), $user_id );
	}

	/** @param array<string,mixed> $run Stored run. */
	private static function run_agent( array $run ): string {
		return is_array( $run['metadata'] ?? null ) ? self::string_value( $run['metadata']['agent'] ?? '' ) : '';
	}

	/**
	 * The active run that this agent has to wait for.
	 *
	 * @param array<string,array<string,mixed>> $runs Workspace runs.
	 */
	private static function active_session_claim( array $runs, string $session_id, string $run_id, string $agent ): ?string {
		foreach ( $runs as $id => $run ) {
			$other = self::run_agent( $run );
			if ( '' !== $agent && '' !== $other && $agent !== $other ) {
				continue;
			}
			$status   = $run['status'] ?? null;
			$metadata = $run['metadata'] ?? null;
			$active   = in_array( $status, array( self::STATUS_RUNNING, self::STATUS_CANCELLING ), true )
				|| ( is_array( $metadata ) && ! empty( $metadata['routed_turn'] ) && ! self::has_let_go( $status ) );
			if ( $active && (string) $id !== $run_id && ( $run['session_id'] ?? null ) === $session_id && ! empty( $run['_claim_token'] ) ) {
				return (string) $id;
			}
		}
		return null;
	}

	/**
	 * The run that an agent which is called back waits for: one with a turn that this agent called on,
	 * now or next. The agent then hears from all of them at once. A run that can't hold more turns doesn't count.
	 *
	 * @param array<string,array<string,mixed>> $runs Workspace runs.
	 */
	private static function called_run( array $runs, string $session_id, string $agent, int $cap ): ?string {
		foreach ( $runs as $id => $run ) {
			$waiting = is_array( $run['_waiting_turns'] ?? null ) ? $run['_waiting_turns'] : array();
			if ( ( $run['session_id'] ?? null ) !== $session_id || self::has_let_go( $run['status'] ?? null ) || empty( $run['_claim_token'] ) || count( $waiting ) >= $cap ) {
				continue;
			}
			$metadata = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
			$callers  = array_column( array_filter( array_column( $waiting, 'turn' ), static fn( mixed $turn ): bool => is_array( $turn ) && ! isset( $turn['caller_session'] ) ), 'caller' );
			if ( ( $metadata['called_by'] ?? null ) === $agent || in_array( $agent, $callers, true ) ) {
				return (string) $id;
			}
		}
		return null;
	}

	/**
	 * The ended runs that this agent called on. A turn that starts now reads their replies.
	 *
	 * @param array<string,array<string,mixed>> $runs Workspace runs.
	 * @return list<string> Run IDs.
	 */
	private static function ended_calls( array $runs, string $session_id, string $agent ): array {
		$ended = array_filter( $runs, static fn( array $run ): bool => ( $run['session_id'] ?? null ) === $session_id && self::is_terminal_status( $run['status'] ?? null ) && is_array( $run['metadata'] ?? null ) && ( $run['metadata']['called_by'] ?? null ) === $agent );
		return array_map( 'strval', array_keys( $ended ) );
	}

	/**
	 * Whether an agent was already called back after this run ended, for example by a run that ended at the same time.
	 *
	 * @param array<string,array<string,mixed>> $runs Workspace runs.
	 */
	private static function has_heard( array $runs, string $session_id, string $agent, string $run_id ): bool {
		foreach ( $runs as $run ) {
			if ( ( $run['session_id'] ?? null ) === $session_id && self::run_agent( $run ) === $agent && in_array( $run_id, is_array( $run['_heard'] ?? null ) ? $run['_heard'] : array(), true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function transcript_write_failed(): \WP_Error {
		return new \WP_Error( 'agents_chat_transcript_write_failed', 'The conversation store rejected the message.' );
	}

	private static function session_busy(): \WP_Error {
		return new \WP_Error( 'agents_chat_run_session_busy', 'Another turn is active in this conversation session.', array( 'status' => 409 ) );
	}

	/**
	 * Build the interrupt message shape consumed by WP_Agent_Conversation_Loop.
	 *
	 * Runtimes that cannot abort an in-flight provider request immediately can
	 * persist this message for their loop-level `interrupt_source` to return.
	 *
	 * @param string              $run_id     Run to cancel.
	 * @param string              $session_id Session containing the run.
	 * @param array<string,mixed> $metadata   Additional runtime metadata.
	 * @return array<string,mixed>
	 */
	public static function cancellation_interrupt_message(
		string $run_id,
		string $session_id = '',
		array $metadata = array()
	): array {
		return WP_Agent_Message::text(
			'user',
			'Cancel this run.',
			array_merge(
				$metadata,
				array(
					'type'             => 'chat_run_interrupt',
					'interrupt_action' => 'cancel',
					'run_id'           => $run_id,
					'session_id'       => $session_id,
				)
			)
		);
	}

	/** @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} */
	private static function state( ?WP_Agent_Workspace_Scope $workspace = null ): array {
		return self::expire_leases( WP_Agent_Run_Control::state( self::OPTION_KEY, $workspace ) );
	}

	/**
	 * End running runs whose runtime let its lease lapse, so a crashed runtime
	 * never holds its session. A suspended run waits on a person, not a runtime.
	 * A run that waited too long for its agent ends as failed.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state
	 * @param list<array<string,mixed>> $expired Receives each run ended here.
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}
	 */
	private static function expire_leases( array $state, array &$expired = array() ): array {
		$expired = array();
		foreach ( $state['runs'] as $run_id => $run ) {
			if ( self::STATUS_WAITING_FOR_AGENT === ( $run['status'] ?? null ) && self::int_value( $run['_waiting_until'] ?? 0 ) <= time() ) {
				$message           = 'The agent didn\'t answer within 24 hours.';
				$run['status']     = self::STATUS_FAILED;
				$run['updated_at'] = gmdate( 'c', self::int_value( $run['_waiting_until'] ?? 0 ) );
				$run['metadata']   = array(
					'failure' => array(
						'code'    => self::FAILURE_NO_ANSWER,
						'message' => $message,
					),
				) + ( is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array() );
				unset( $run['_continuation'], $run['_send_routing'], $run['_activity_label'] );
				$state['runs'][ $run_id ] = $run;
				$state                    = self::record_event( $state, (string) $run_id, 'run_finished', array( 'status' => $run['status'] ), $message );
				$expired[]                = self::normalize_run( $run );
				continue;
			}
			if ( ! isset( $run['_lease_until'] ) || self::int_value( $run['_lease_until'] ) > time() || ! in_array( $run['status'] ?? null, array( self::STATUS_RUNNING, self::STATUS_CANCELLING ), true ) ) {
				continue;
			}
			$run['status']     = self::is_cancellation_requested( $run ) ? self::STATUS_CANCELLED : self::STATUS_INTERRUPTED;
			$run['updated_at'] = gmdate( 'c', self::int_value( $run['_lease_until'] ) );
			unset( $run['_send_routing'], $run['_activity_label'] );
			$run                      = self::normalize_cancellation_state( $run );
			$state['runs'][ $run_id ] = $run;
			$state                    = self::record_event( $state, (string) $run_id, 'run_finished', array( 'status' => $run['status'] ) );
			$expired[]                = self::normalize_run( $run );
		}
		return $state;
	}

	private static function string_value( mixed $value ): string {
		return is_int( $value ) || is_float( $value ) || is_string( $value ) || is_bool( $value ) ? (string) $value : '';
	}

	private static function int_value( mixed $value ): int {
		return is_int( $value ) || is_float( $value ) || is_string( $value ) || is_bool( $value ) ? (int) $value : 0;
	}

	/** @param array<string,mixed>|null $owner */
	private static function owner_fingerprint( ?array $owner ): string {
		if ( ! is_string( $owner['type'] ?? null ) || ! is_string( $owner['key'] ?? null ) ) {
			return '';
		}

		return hash( 'sha256', $owner['type'] . ':' . $owner['key'] );
	}

	/** @param array<string,mixed>|null $owner */
	private static function owner_matches( mixed $stored, ?array $owner ): bool {
		$stored      = is_string( $stored ) ? $stored : '';
		$fingerprint = self::owner_fingerprint( $owner );
		return '' === $stored ? '' === $fingerprint : '' !== $fingerprint && hash_equals( $stored, $fingerprint );
	}

	private static function fingerprint_matches( mixed $stored, string $expected ): bool {
		return is_string( $stored ) && hash_equals( $expected, $stored );
	}

	/**
	 * Resolve a queue target from stored run state, which is authoritative for
	 * both the session identity and its canonical owner.
	 *
	 * @param array<string,mixed>      $input Queue input.
	 * @param array<string,mixed>|null $owner Resolved principal owner.
	 * @return array{run_id:string,owner_fingerprint:string}|\WP_Error
	 */
	private static function queue_target( array $input, ?WP_Agent_Workspace_Scope $workspace, ?array $owner, ?WP_Agent_Conversation_Store $conversation_store ) {
		$session_id      = trim( self::string_value( $input['session_id'] ?? null ) );
		$canonical_owner = self::session_owner_fingerprint( $session_id, $workspace, $owner, $conversation_store );
		if ( $canonical_owner instanceof \WP_Error ) {
			return $canonical_owner;
		}
		return self::queue_target_from_state( $input, self::state( $workspace ), $canonical_owner );
	}

	/**
	 * @param array<string,mixed> $input Queue input.
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Stored state.
	 * @return array{run_id:string,owner_fingerprint:string}|\WP_Error
	 */
	private static function queue_target_from_state( array $input, array $state, string $canonical_owner ) {
		$session_id = trim( self::string_value( $input['session_id'] ?? null ) );
		$run_id     = trim( self::string_value( $input['run_id'] ?? null ) );

		if ( '' !== $run_id ) {
			$candidate = $state['runs'][ $run_id ] ?? null;
			if ( ! is_array( $candidate ) || trim( self::string_value( $candidate['session_id'] ?? null ) ) !== $session_id || ! self::fingerprint_matches( $candidate['_owner'] ?? null, $canonical_owner ) ) {
				return new \WP_Error( 'agents_chat_run_not_found', 'No chat run was found for the requested session owner.' );
			}
		} else {
			// Prefer the latest active run, then one waiting for its agent; a terminal run is only selected when
			// the session has no active run so callers get an explicit error.
			$latest_key = '';
			foreach ( $state['runs'] as $candidate_run_id => $candidate ) {
				if ( trim( self::string_value( $candidate['session_id'] ?? null ) ) === $session_id && self::fingerprint_matches( $candidate['_owner'] ?? null, $canonical_owner ) ) {
					$rank          = self::has_let_go( $candidate['status'] ?? null ) ? '1' : '2';
					$candidate_key = ( self::is_terminal_status( $candidate['status'] ?? null ) ? '0' : $rank ) . ':' . self::string_value( $candidate['updated_at'] ?? '' ) . ':' . self::string_value( $candidate['started_at'] ?? '' ) . ':' . $candidate_run_id;
					if ( '' !== $run_id && $candidate_key <= $latest_key ) {
						continue;
					}
					$latest_key = $candidate_key;
					$run_id     = $candidate_run_id;
				}
			}
		}

		if ( '' === $run_id ) {
			return new \WP_Error( 'agents_chat_run_not_found', 'No chat run was found for the requested session.' );
		}

		return array(
			'run_id'            => $run_id,
			'owner_fingerprint' => $canonical_owner,
		);
	}

	/**
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state
	 * @param array<string,mixed> $metadata
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}
	 */
	private static function record_event( array $state, string $run_id, string $type, array $metadata, string $message = '' ): array {
		$events                     = array_values( $state['events'][ $run_id ] ?? array() );
		$events[]                   = array(
			'id'         => (string) count( $events ),
			'type'       => $type,
			'created_at' => self::now(),
			'metadata'   => $metadata,
		) + ( '' === $message ? array() : array( 'message' => $message ) );
		$state['events'][ $run_id ] = $events;
		return $state;
	}

	private static function atomic_unavailable( \RuntimeException $error ): \WP_Error {
		return new \WP_Error( 'agents_chat_run_atomic_unavailable', $error->getMessage() );
	}

	public static function is_terminal_status( mixed $status ): bool {
		return in_array(
			self::normalize_status( $status ),
			array(
				self::STATUS_COMPLETED,
				self::STATUS_FAILED,
				self::STATUS_CANCELLED,
				self::STATUS_BUDGET_EXCEEDED,
				self::STATUS_STALLED,
				self::STATUS_INTERRUPTED,
			),
			true
		);
	}

	/** Whether a run in this status leaves the session to others: it ended, or its agent can't be reached. */
	private static function has_let_go( mixed $status ): bool {
		return self::STATUS_WAITING_FOR_AGENT === $status || self::is_terminal_status( $status );
	}

	/** @param array<string,mixed> $run */
	private static function is_cancellation_requested( array $run ): bool {
		return self::STATUS_CANCELLING === self::normalize_status( $run['status'] ?? null ) || true === ( $run['cancelled'] ?? false );
	}

	/**
	 * @param array<string,mixed> $run
	 * @return array<string,mixed>
	 */
	private static function normalize_cancellation_state( array $run ): array {
		$status = self::normalize_status( $run['status'] ?? null );
		if ( in_array( $status, array( self::STATUS_CANCELLING, self::STATUS_CANCELLED ), true ) ) {
			$run['cancelled'] = true;
		} elseif ( isset( $run['cancelled'] ) ) {
			$run['cancelled'] = false;
		}

		return $run;
	}

	/**
	 * @param callable(array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}):array{state:array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>},result:mixed} $mutation
	 */
	private static function mutate_state( callable $mutation, ?WP_Agent_Workspace_Scope $workspace, bool $allow_unowned_site_legacy ): mixed {
		$expired  = array();
		$waiting  = array();
		$inner    = $mutation;
		$ready    = array();
		$mutation = static function ( array $state ) use ( $inner, &$expired, &$waiting, &$ready ): array {
			/** @var array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state */
			$current = self::expire_leases( $state, $expired );
			$waiting = array();
			foreach ( array_column( $expired, 'run_id' ) as $run_id ) {
				$run_id  = self::string_value( $run_id );
				$waiting = array_merge( $waiting, array_values( is_array( $current['runs'][ $run_id ]['_waiting_turns'] ?? null ) ? $current['runs'][ $run_id ]['_waiting_turns'] : array() ) );
				$current = self::detach_waiting_turns( $current, $run_id );
			}
			$mutated          = $inner( $current );
			$ready            = array();
			$mutated['state'] = self::prune_state( self::ready_send_callbacks( self::expire_send_holds( $mutated['state'] ), $ready ) );
			return $mutated;
		};
		$result   = self::commit_state( $mutation, $workspace, $allow_unowned_site_legacy );
		foreach ( $expired as $run ) {
			do_action( 'agents_chat_run_terminal', $run, $workspace );
		}
		if ( array() !== $waiting ) {
			do_action( 'agents_chat_turns_ready', $waiting, $workspace );
		}
		foreach ( $ready as $item ) {
			// Independent origins do not share a waiting batch or its conversation context.
			do_action( 'agents_chat_turns_ready', array( $item ), $workspace );
		}
		return $result;
	}

	/**
	 * @template TResult
	 * @param callable(array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}):array{state:array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>},result:TResult} $mutation
	 * @return TResult
	 */
	private static function commit_state( callable $mutation, ?WP_Agent_Workspace_Scope $workspace, bool $allow_unowned_site_legacy ): mixed {
		$store = WP_Agent_Run_Control::store();
		if ( null === $workspace && method_exists( $store, 'mutate_state' ) ) {
			try {
				return $store->mutate_state( self::OPTION_KEY, $mutation );
			} catch ( \RuntimeException $error ) {
				if ( ! $allow_unowned_site_legacy || class_exists( '\wpdb' ) ) {
					throw $error;
				}
			}
		}
		if ( $workspace instanceof WP_Agent_Workspace_Scope && method_exists( $store, 'mutate_workspace_state' ) ) {
			return $store->mutate_workspace_state( self::OPTION_KEY, $workspace, $mutation );
		}
		if ( null === $workspace && $allow_unowned_site_legacy ) {
			$mutated = $mutation( WP_Agent_Run_Control::state( self::OPTION_KEY ) );
			WP_Agent_Run_Control::save_state( self::OPTION_KEY, $mutated['state'] );
			return $mutated['result'];
		}
		throw new \RuntimeException( 'The registered run-control store does not support atomic chat state mutation.' );
	}

	/**
	 * Release routing holds only after any replacement turns have been admitted.
	 *
	 * @param list<string> $runs Runs whose replies have been routed.
	 * @param array<string,list<string>> $waiting Waiting turn IDs by sending run.
	 * @param list<string> $callbacks Sending runs whose callback was handled.
	 */
	public static function finish_send_routing( array $runs, array $waiting, ?WP_Agent_Workspace_Scope $workspace, array $callbacks = array() ): void {
		if ( array() === $runs && array() === $waiting && array() === $callbacks ) {
			return;
		}
		self::mutate_state( static function ( array $state ) use ( $runs, $waiting, $callbacks ): array {
			foreach ( $callbacks as $id ) {
				unset( $state['runs'][ $id ]['_send_callback_pending'] );
			}
			foreach ( $runs as $id ) {
				unset( $state['runs'][ $id ]['_send_routing'] );
			}
			foreach ( $waiting as $origin => $ids ) {
				$items = $state['runs'][ $origin ]['_send_waiting'] ?? null;
				if ( ! is_array( $items ) ) {
					continue;
				}
				foreach ( $ids as $id ) {
					if ( ! self::send_turn_is_waiting( $state['runs'], $id ) ) {
						unset( $items[ $id ] );
					}
				}
				$state['runs'][ $origin ]['_send_waiting'] = $items;
			}
			return array(
				'state'  => $state,
				'result' => null,
			);
		}, $workspace, false );
	}

	/**
	 * Give turns taken out of the waiting queue time to reach their next claim.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}
	 */
	private static function detach_waiting_turns( array $state, string $run_id ): array {
		$items    = $state['runs'][ $run_id ]['_waiting_turns'] ?? null;
		$released = array();
		$answers  = array();
		foreach ( is_array( $items ) ? $items : array() as $id => $item ) {
			$input    = is_array( $item ) && is_array( $item['input'] ?? null ) ? $item['input'] : array();
			$callback = self::string_value( $input['_agents_send_callback_for'] ?? null );
			if ( isset( $state['runs'][ $callback ] ) ) {
				$state['runs'][ $callback ]['_send_callback_pending'] = time() + self::SEND_HOLD_SECONDS;
			}
			$origin = is_array( $item ) ? self::waiting_send_origin( $item ) : '';
			if ( is_array( $state['runs'][ $origin ]['_send_waiting'] ?? null ) && isset( $state['runs'][ $origin ]['_send_waiting'][ $id ] ) ) {
				$state['runs'][ $origin ]['_send_waiting'][ $id ] = time() + self::SEND_HOLD_SECONDS;
			}
			if ( is_array( $item ) && empty( $item['input_claimed'] ) && '' === $callback && '' === $origin ) {
				$metadata        = self::waiting_turn_metadata( $item );
				$released[ $id ] = array(
					'metadata' => $metadata,
					'until'    => time() + self::SEND_HOLD_SECONDS,
				);
				// One turn answers all of an agent's waiting messages, as the last of them. See agents_chat_start_ready_turns().
				$answers[ $metadata['agent'] ] = (string) $id;
			}
		}
		if ( array() !== $released ) {
			foreach ( $released as $id => $turn ) {
				$released[ $id ]['run_id'] = $answers[ $turn['metadata']['agent'] ];
			}
			$earlier = $state['runs'][ $run_id ]['_released_turns'] ?? null;

			$state['runs'][ $run_id ]['_released_turns'] = $released + ( is_array( $earlier ) ? $earlier : array() );
		}
		unset( $state['runs'][ $run_id ]['_waiting_turns'] );
		return $state;
	}

	/** @param array<mixed> $item Private waiting turn. */
	private static function waiting_send_origin( array $item ): string {
		$input  = is_array( $item['input'] ?? null ) ? $item['input'] : array();
		$origin = is_array( $input['_agents_send_origin'] ?? null ) ? $input['_agents_send_origin'] : array();
		return self::string_value( $origin['run_id'] ?? null );
	}

	/** @param array<string,array<string,mixed>> $runs Stored runs. */
	private static function send_turn_is_waiting( array $runs, string $id ): bool {
		foreach ( $runs as $run ) {
			if ( is_array( $run['_waiting_turns'] ?? null ) && isset( $run['_waiting_turns'][ $id ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Expire handover holds, but not turns still attached to a busy run.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}
	 */
	private static function expire_send_holds( array $state ): array {
		$now = time();
		foreach ( $state['runs'] as &$run ) {
			$ended = self::is_terminal_status( $run['status'] ?? null );
			foreach ( array( '_send_routing', '_send_callback_pending' ) as $key ) {
				if ( $ended && isset( $run[ $key ] ) && self::int_value( $run[ $key ] ) <= $now ) {
					unset( $run[ $key ] );
				}
			}
			foreach ( array( '_send_waiting', '_send_inflight' ) as $key ) {
				if ( ! is_array( $run[ $key ] ?? null ) ) {
					continue;
				}
				foreach ( $run[ $key ] as $id => $expires ) {
					if ( '_send_waiting' === $key ? self::int_value( $expires ) <= $now && ! self::send_turn_is_waiting( $state['runs'], (string) $id ) : $ended || self::int_value( $expires ) <= $now ) {
						unset( $run[ $key ][ $id ] );
					}
				}
			}
		}
		unset( $run );
		return $state;
	}

	/**
	 * Claim a single return turn under the same lock that finishes target and sender runs.
	 * Keep only transcript references, not target reply text, in the waiting turn.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @param list<array<string,mixed>> $ready Turns to start after commit.
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}
	 */
	private static function ready_send_callbacks( array $state, array &$ready ): array {
		$calls = array();
		$open  = array();
		foreach ( $state['runs'] as $id => $run ) {
			$metadata = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
			$origin   = $metadata['_send_origin'] ?? null;
			if ( ! is_array( $origin ) ) {
				continue;
			}
			$sender = self::string_value( $origin['run_id'] ?? '' );
			if ( ! isset( $state['runs'][ $sender ] ) || ! empty( $state['runs'][ $sender ]['_send_heard'] ) ) {
				continue;
			}
			$status = self::normalize_status( $run['status'] ?? null );
			if ( ! self::is_terminal_status( $status ) || isset( $run['_send_routing'] ) ) {
				$open[ $sender ] = true;
			}
			$calls[ $sender ][ self::string_value( $run['session_id'] ?? '' ) ][] = array(
				'run_id' => (string) $id,
				'agent'  => self::run_agent( $run ),
				'status' => $status,
			);
		}
		// A target that sends work of its own is not done until its callback can
		// take over in that target. The callback inherits its upstream origin.
		foreach ( $state['runs'] as $id => $run ) {
			if ( ! isset( $calls[ $id ] ) && empty( $run['_send_waiting'] ) && ! isset( $run['_send_callback_pending'] ) ) {
				continue;
			}
			$metadata = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
			$origin   = is_array( $metadata['_send_origin'] ?? null ) ? self::string_value( $metadata['_send_origin']['run_id'] ?? null ) : '';
			if ( '' !== $origin ) {
				$open[ $origin ] = true;
			}
		}
		foreach ( $calls as $id => $targets ) {
			$run = $state['runs'][ $id ];
			if ( isset( $open[ $id ] ) || ! empty( $run['_send_waiting'] ) || ! empty( $run['_send_inflight'] ) || ! self::is_terminal_status( $run['status'] ?? null ) ) {
				continue;
			}
			$state['runs'][ $id ]['_send_heard'] = true;
			$metadata                            = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
			$source                              = $metadata['_send_source'] ?? null;
			if ( ! is_array( $source ) || ! is_array( $source['input'] ?? null ) ) {
				continue;
			}
			$chain = self::string_value( $metadata['_send_chain'] ?? $id );
			if ( ! isset( $state['runs'][ $chain ] ) ) {
				continue;
			}
			$count = self::int_value( $state['runs'][ $chain ]['_send_callback_count'] ?? 0 );
			$limit = max( 0, self::int_value( apply_filters( 'agents_chat_send_callback_limit', 10 ) ) );
			if ( $count >= $limit ) {
				$state = self::record_event( $state, (string) $id, 'run_updated', array( 'code' => 'agents_chat_send_callback_limit' ), 'No more send callbacks: the callback limit was reached.' );
			} else {
				$state['runs'][ $chain ]['_send_callback_count'] = $count + 1;
			}
			$agent = self::run_agent( $run );
			$input = array(
				'agent'                     => $agent,
				'session_id'                => self::string_value( $run['session_id'] ?? '' ),
				'_agents_send_chain'        => $chain,
				'_agents_send_as_person'    => true,
				'_agents_send_callback'     => $targets,
				'_agents_send_callback_for' => (string) $id,
			) + $source['input'];
			if ( $count >= $limit ) {
				$input['_agents_send_notice'] = true;
			}
			if ( is_array( $metadata['_send_origin'] ?? null ) ) {
				$input['_agents_send_origin'] = $metadata['_send_origin'];
			}
			$principal = $source['principal'] ?? null;
			if ( is_array( $principal ) ) {
				$input['principal'] = $principal;
			}
			$state['runs'][ $id ]['_send_callback_pending'] = time() + self::SEND_HOLD_SECONDS;
			$ready[]                                        = array(
				'input'     => $input,
				'principal' => $principal,
				'user_id'   => self::int_value( $source['user_id'] ?? 0 ),
				'turn'      => array(
					'agent_slug' => $agent,
					'run_id'     => self::generate_run_id(),
					'judge'      => true,
					'criteria'   => 'The agents you called in other conversations are done. Answer if you still need to summarize, decide, or continue the job.',
					'depth'      => self::int_value( $metadata['hops'] ?? 0 ),
					'together'   => true,
				),
				'turns'     => array(),
			);
		}
		return $state;
	}

	/**
	 * Apply retention to run-control state.
	 *
	 * Terminal runs are evicted by age and count together with their events,
	 * and queued messages are dropped once their run is terminal or evicted.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}
	 */
	private static function prune_state( array $state ): array {
		$state  = self::prune_waits( $state );
		$pinned = array();
		foreach ( $state['runs'] as $id => $run ) {
			foreach ( is_array( $run['_waiting_turns'] ?? null ) ? $run['_waiting_turns'] : array() as $item ) {
				$input = is_array( $item ) && is_array( $item['input'] ?? null ) ? $item['input'] : array();
				$pinned[ self::string_value( $input['_agents_send_chain'] ?? '' ) ] = true;
			}
			$metadata = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
			$origin   = is_array( $metadata['_send_origin'] ?? null ) ? self::string_value( $metadata['_send_origin']['run_id'] ?? '' ) : '';
			if ( isset( $state['runs'][ $origin ] ) && empty( $state['runs'][ $origin ]['_send_heard'] ) ) {
				$pinned[ $origin ] = true;
				$pinned[ $id ]     = true;
			}
			if ( ! self::is_terminal_status( $run['status'] ?? null ) || isset( $run['_send_callback_pending'] ) || ! empty( $run['_send_waiting'] ) ) {
				$pinned[ self::string_value( $metadata['_send_chain'] ?? '' ) ] = true;
				$pinned[ $id ] = true;
			}
		}
		foreach ( array_keys( $pinned ) as $id ) {
			$metadata = $state['runs'][ $id ]['metadata'] ?? null;
			if ( is_array( $metadata ) ) {
				$pinned[ self::string_value( $metadata['_send_chain'] ?? '' ) ] = true;
			}
		}
		$cutoff   = time() - self::TERMINAL_RUN_RETENTION_SECONDS;
		$terminal = array();
		foreach ( $state['runs'] as $run_id => $run ) {
			if ( isset( $pinned[ $run_id ] ) || ! self::is_terminal_status( $run['status'] ?? null ) ) {
				continue;
			}
			$updated = strtotime( self::string_value( $run['updated_at'] ?? '' ) );
			$updated = false === $updated ? 0 : $updated;
			if ( $updated < $cutoff ) {
				unset( $state['runs'][ $run_id ] );
				continue;
			}
			$terminal[ (string) $run_id ] = $updated;
		}

		if ( count( $terminal ) > self::MAX_TERMINAL_RUNS ) {
			// Stable sort keeps insertion order among equal timestamps, so the
			// oldest-inserted runs are evicted first.
			asort( $terminal );
			foreach ( array_slice( array_keys( $terminal ), 0, count( $terminal ) - self::MAX_TERMINAL_RUNS ) as $run_id ) {
				unset( $state['runs'][ $run_id ] );
			}
		}

		foreach ( array_keys( $state['events'] ) as $run_id ) {
			if ( ! isset( $state['runs'][ $run_id ] ) ) {
				unset( $state['events'][ $run_id ] );
			}
		}

		foreach ( $state['queues'] as $session_id => $items ) {
			$kept = array();
			foreach ( $items as $item ) {
				$run = $state['runs'][ self::string_value( $item['run_id'] ?? '' ) ] ?? null;
				if ( is_array( $run ) && ! self::is_terminal_status( $run['status'] ?? null ) ) {
					$kept[] = $item;
				}
			}
			if ( array() === $kept ) {
				unset( $state['queues'][ $session_id ] );
			} else {
				$state['queues'][ $session_id ] = $kept;
			}
		}

		return $state;
	}

	/**
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state Run state.
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}
	 */
	private static function prune_waits( array $state ): array {
		foreach ( $state['waits'] ?? array() as $key => $wait ) {
			if ( ! self::wait_visible( $wait ) ) {
				unset( $state['waits'][ $key ] );
			}
		}
		if ( empty( $state['waits'] ) ) {
			unset( $state['waits'] );
		}
		return $state;
	}

	private static function encoded_size( mixed $value ): int {
		$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $value ) : json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fallback outside WordPress.
		return is_string( $encoded ) ? strlen( $encoded ) : PHP_INT_MAX;
	}

	private static function run_is_unowned( string $run_id, ?WP_Agent_Workspace_Scope $workspace ): bool {
		$run = self::state( $workspace )['runs'][ $run_id ] ?? null;
		return is_array( $run ) && '' === self::string_value( $run['_owner'] ?? '' );
	}

	/**
	 * Resolve ownership from the canonical conversation store.
	 *
	 * @param array<string,mixed>|null $owner Resolved principal owner.
	 * @return string|\WP_Error Canonical owner fingerprint.
	 */
	private static function session_owner_fingerprint( string $session_id, ?WP_Agent_Workspace_Scope $workspace, ?array $owner, ?WP_Agent_Conversation_Store $conversation_store ) {
		$session_id           = trim( $session_id );
		$fingerprint          = self::owner_fingerprint( $owner );
		$conversation_store ??= WP_Agent_Conversation_Sessions::get_store();
		if ( '' === $session_id ) {
			return new \WP_Error( 'agents_chat_run_not_found', 'No chat session was requested.' );
		}
		if ( $workspace instanceof WP_Agent_Workspace_Scope && '' === $fingerprint ) {
			return new \WP_Error( 'agents_chat_run_owner_required', 'Explicit workspace run control requires an authenticated conversation owner.' );
		}

		$canonical_workspace = $workspace;
		if ( null === $canonical_workspace && $conversation_store instanceof WP_Agent_Conversation_Store && is_array( $owner ) ) {
			$canonical_workspace = WP_Agent_Workspace_Scope::from_parts( 'site', function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : 'default' );
		}

		if ( $canonical_workspace instanceof WP_Agent_Workspace_Scope && $conversation_store instanceof WP_Agent_Conversation_Store ) {
			if ( ! is_array( $owner ) ) {
				return new \WP_Error( 'agents_chat_run_owner_forbidden', 'The canonical conversation session is not owned by this workspace principal.' );
			}
			$canonical_owner = array(
				'type' => self::string_value( $owner['type'] ?? '' ),
				'key'  => self::string_value( $owner['key'] ?? '' ),
			);
			if ( ! is_array( WP_Agent_Conversation_Sessions::get_owned_session( $conversation_store, $session_id, $canonical_workspace, $canonical_owner ) ) ) {
				return new \WP_Error( 'agents_chat_run_owner_forbidden', 'The canonical conversation session is not owned by this workspace principal.' );
			}
			return $fingerprint;
		}

		if ( $workspace instanceof WP_Agent_Workspace_Scope ) {
			if ( ! $conversation_store instanceof WP_Agent_Conversation_Store ) {
				return new \WP_Error( 'agents_chat_run_session_store_required', 'Explicit workspace run control requires an authoritative conversation session store.' );
			}
		}

		// Omitted-workspace compatibility is limited to ownership already proven
		// by a site-local run. New principal-owned sessions need a canonical store.
		$historical_owners = array();
		foreach ( self::state( $workspace )['runs'] as $run ) {
			if ( self::string_value( $run['session_id'] ?? '' ) !== $session_id ) {
				continue;
			}
			$stored                       = is_string( $run['_owner'] ?? null ) ? $run['_owner'] : '';
			$historical_owners[ $stored ] = true;
		}

		if ( count( $historical_owners ) > 1 ) {
			return new \WP_Error( 'agents_chat_run_owner_forbidden', 'The session has conflicting historical owner state.' );
		}
		if ( 1 === count( $historical_owners ) ) {
			$stored = (string) array_key_first( $historical_owners );
			if ( ! self::fingerprint_matches( $stored, $fingerprint ) ) {
				return new \WP_Error( 'agents_chat_run_owner_forbidden', 'The session is owned by another conversation principal.' );
			}
			$fingerprint = $stored;
		} elseif ( '' !== $fingerprint ) {
			return new \WP_Error( 'agents_chat_run_session_store_required', 'Principal-owned run control requires an authoritative conversation session store.' );
		}

		return $fingerprint;
	}

	/** @param array<string,mixed>|null $owner */
	private static function can_access_run( string $run_id, ?WP_Agent_Workspace_Scope $workspace, ?array $owner ): bool {
		$state = self::state( $workspace );
		$run   = $state['runs'][ $run_id ] ?? null;
		return is_array( $run ) && self::owner_matches( $run['_owner'] ?? '', $owner );
	}

	/**
	 * @param array<string,mixed> $item Stored queue item.
	 * @return array<string,mixed>
	 */
	private static function public_queue_item( array $item ): array {
		unset( $item['_owner'] );
		return $item;
	}

	private static function now(): string {
		return gmdate( 'c' );
	}
}
