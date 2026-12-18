<?php
/**
 * Generic chat run-control primitives.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI;

use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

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
	private const OPTION_KEY                 = 'agents_api_chat_run_control';

	/** Maximum length of a client-addressable chat run ID. */
	public const MAX_RUN_ID_LENGTH = 128;

	/** JSON Schema pattern for client-addressable chat run IDs. */
	public const RUN_ID_PATTERN = '^[A-Za-z0-9_.:-]{1,128}$';

	/** Terminal runs older than this many seconds are evicted from run-control state. */
	public const TERMINAL_RUN_RETENTION_SECONDS = 86400;

	/** Maximum number of terminal runs retained in run-control state. */
	public const MAX_TERMINAL_RUNS = 100;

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
		);
	}

	/**
	 * Resolve canonical workspace, principal, and conversation store context.
	 *
	 * @param array<mixed> $input Ability input.
	 * @return array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store}|\WP_Error
	 */
	public static function context_from_input( array $input ) {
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

		$owner         = $principal instanceof WP_Agent_Execution_Principal ? $principal->conversation_owner() : null;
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
			'conversation_store' => WP_Agent_Conversation_Sessions::get_store( WP_Agent_Run_Control::string_keyed_array( $input ) ),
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
	 * @param string              $run_id     Run ID.
	 * @param string              $session_id Session ID.
	 * @param array<string,mixed> $metadata   Run metadata.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return array<string,mixed>|\WP_Error Normalized run.
	 */
	public static function start_run( string $run_id, string $session_id, array $metadata = array(), ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null, ?WP_Agent_Conversation_Store $conversation_store = null ) {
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
		unset( $metadata['_claim_token'] );

		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $session_id, $metadata, $canonical_owner, $claim_token ): array {
					$existing = $state['runs'][ $run_id ] ?? null;
					if ( is_array( $existing ) && ! self::fingerprint_matches( $existing['_owner'] ?? null, $canonical_owner ) ) {
						return array(
							'state'  => $state,
							'result' => new \WP_Error( 'agents_chat_run_owner_forbidden', 'The run_id is already bound to another session or owner.' ),
						);
					}
					if ( is_array( $existing ) ) {
						$stored_claim = self::string_value( $existing['_claim_token'] ?? '' );
						if ( '' !== $claim_token && '' !== $stored_claim && hash_equals( $stored_claim, $claim_token ) ) {
							if ( ! empty( $existing['_session_pending'] ) ) {
								$existing['session_id'] = $session_id;
								$existing['metadata']   = $metadata;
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
						if ( self::string_value( $existing['session_id'] ?? '' ) !== $session_id ) {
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

					$now                      = self::now();
					$run                      = array(
						'run_id'       => $run_id,
						'session_id'   => $session_id,
						'status'       => self::STATUS_RUNNING,
						'started_at'   => $now,
						'updated_at'   => $now,
						'metadata'     => $metadata,
						'_owner'       => $canonical_owner,
						'_claim_token' => $claim_token,
					);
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
		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		if ( ! is_array( $result ) ) {
			throw new \RuntimeException( 'Atomic chat run creation returned an invalid result.' );
		}
		return self::normalize_run( WP_Agent_Run_Control::string_keyed_array( $result ) );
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
	public static function finish_run( string $run_id, string $status = self::STATUS_COMPLETED, ?WP_Agent_Workspace_Scope $workspace = null, array $metadata = array() ) {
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
				$requested                = self::normalize_status( $status );
				$honors_cancellation      = in_array( $requested, array( self::STATUS_CANCELLED, self::STATUS_INTERRUPTED ), true );
				$run['status']            = self::is_cancellation_requested( $run ) && ! $honors_cancellation
					? self::STATUS_CANCELLED
					: $requested;
				$run['updated_at']        = self::now();
				$run                      = self::normalize_cancellation_state( $run );
				$state['runs'][ $run_id ] = $run;
				$state                    = self::record_event( $state, $run_id, 'run_finished', array( 'status' => $run['status'] ) );
				return array(
					'state'  => $state,
					'result' => self::normalize_run( $run ),
				);
			},
				$workspace,
				$allow_legacy
			);
		} catch ( \RuntimeException $error ) {
			return self::atomic_unavailable( $error );
		}
		return is_array( $result ) ? self::normalize_run( WP_Agent_Run_Control::string_keyed_array( $result ) ) : null;
	}

	/**
	 * Read a stored chat run.
	 *
	 * @param string $run_id Run ID.
	 * @param array<string,mixed>|null $owner Canonical conversation owner.
	 * @return array<string,mixed>|null Normalized run, or null when absent.
	 */
	public static function get_run( string $run_id, ?WP_Agent_Workspace_Scope $workspace = null, ?array $owner = null ): ?array {
		if ( ! self::can_access_run( $run_id, $workspace, $owner ) ) {
			return null;
		}

		$run = WP_Agent_Run_Control::get_run( self::OPTION_KEY, $run_id, $workspace );
		return null === $run ? null : self::normalize_run( $run );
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
		return is_array( $result ) ? self::normalize_run( WP_Agent_Run_Control::string_keyed_array( $result ) ) : null;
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

		$payload    = array(
			'agent'          => sanitize_title( self::string_value( $input['agent'] ?? null ) ),
			'message'        => self::string_value( $input['message'] ?? null ),
			'attachments'    => is_array( $input['attachments'] ?? null ) ? $input['attachments'] : array(),
			'client_context' => is_array( $input['client_context'] ?? null ) ? $input['client_context'] : array(),
		);
		$item_bytes = self::encoded_size( $payload );
		if ( $item_bytes > self::MAX_QUEUED_ITEM_BYTES ) {
			return new \WP_Error(
				'agents_chat_queue_item_too_large',
				sprintf( 'Queued messages are limited to %d bytes including attachments and client context.', self::MAX_QUEUED_ITEM_BYTES ),
				array( 'status' => 400 )
			);
		}

		try {
			$result = self::mutate_state(
			static function ( array $state ) use ( $input, $session_id, $canonical_owner, $payload, $item_bytes ): array {
				$target = self::queue_target_from_state( $input, $state, $canonical_owner );
				if ( $target instanceof \WP_Error ) {
					return array(
						'state'  => $state,
						'result' => $target,
					);
				}
				if ( self::is_terminal_status( $state['runs'][ $target['run_id'] ]['status'] ?? null ) ) {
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
		return self::normalize_run( WP_Agent_Run_Control::string_keyed_array( $result ) );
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
				$items = array_values( array_filter(
					$state['queues'][ $session_id ] ?? array(),
					static fn( array $item ): bool => self::fingerprint_matches( $item['_owner'] ?? null, $canonical_owner )
				) );
				unset( $state['queues'][ $session_id ] );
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

		return WP_Agent_Run_Control::list_events( self::OPTION_KEY, $run_id, $cursor, $limit, $workspace );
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

		if ( is_array( $target['run']['metadata'] ?? null ) && ! empty( $target['run']['metadata']['a2a_turn'] ) ) {
			foreach ( $appended as &$message ) {
				$message['metadata'] = array( '_agents_chat_run_id' => $run_id ) + ( is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array() );
			}
			unset( $message );
		}
		$transcript = array_merge( $target['messages'], $appended );
		if ( ! self::persist_session_transcript( $target, $transcript ) ) {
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

			if ( is_array( $target['run']['metadata'] ?? null ) && ! empty( $target['run']['metadata']['a2a_turn'] ) ) {
				if ( ! is_array( $stored['metadata'] ?? null ) || ( $stored['metadata']['_agents_chat_run_id'] ?? null ) !== $run_id ) {
					break;
				}
				$replacement['metadata'] = array( '_agents_chat_run_id' => $run_id ) + ( is_array( $replacement['metadata'] ?? null ) ? $replacement['metadata'] : array() );
			}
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

		if ( ! self::persist_session_transcript( $target, $transcript ) ) {
			return new \WP_Error( 'agents_chat_run_transcript_write_failed', 'The conversation store rejected the transcript write.' );
		}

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

		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		return is_array( $result ) ? WP_Agent_Run_Control::string_keyed_array( $result ) : new \WP_Error( 'agents_chat_run_atomic_unavailable', 'Atomic chat event append returned an invalid result.' );
	}

	/**
	 * Transition the status of a claimed run.
	 *
	 * A committed cancellation request stays visible: a non-honoring status is
	 * coerced to `cancelling` (non-terminal) or `cancelled` (terminal), exactly
	 * like the in-process finish path, so external runtimes observe cancellation
	 * through the returned `status`/`cancelled` fields.
	 *
	 * @param string $run_id      Run ID.
	 * @param string $claim_token Presented run claim token.
	 * @param string $status      Requested canonical status (any chat status except `queued`).
	 * @return array<string,mixed>|\WP_Error Normalized run, or an error.
	 */
	public static function set_run_status( string $run_id, string $claim_token, string $status, ?WP_Agent_Workspace_Scope $workspace = null ) {
		$requested = strtolower( trim( $status ) );
		if ( ! in_array( $requested, self::statuses(), true ) || self::STATUS_QUEUED === $requested ) {
			return new \WP_Error( 'agents_chat_run_invalid_status', 'status must be a canonical chat run status other than queued.' );
		}

		$allow_legacy = null === $workspace && ( ! class_exists( '\wpdb' ) || self::run_is_unowned( $run_id, $workspace ) );
		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $claim_token, $requested ): array {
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

					$honors_cancellation = in_array( $requested, array( self::STATUS_CANCELLED, self::STATUS_INTERRUPTED ), true );
					$next                = $requested;
					if ( self::is_cancellation_requested( $run ) && ! $honors_cancellation ) {
						$next = self::is_terminal_status( $requested ) ? self::STATUS_CANCELLED : self::STATUS_CANCELLING;
					}

					$run['status']            = $next;
					$run['updated_at']        = self::now();
					$run                      = self::normalize_cancellation_state( $run );
					$state['runs'][ $run_id ] = $run;
					$state                    = self::record_event( $state, $run_id, self::is_terminal_status( $next ) ? 'run_finished' : 'run_updated', array( 'status' => $next ) );
					return array(
						'state'  => $state,
						'result' => self::claimed_run_view( $run ),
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
		return is_array( $result ) ? WP_Agent_Run_Control::string_keyed_array( $result ) : new \WP_Error( 'agents_chat_run_atomic_unavailable', 'Atomic chat status transition returned an invalid result.' );
	}

	/**
	 * Claim queued user input for a claimed run.
	 *
	 * Interactive turns (for example `input_required`) are answered by clients
	 * through `agents/queue-chat-message`; this drains those answers for the
	 * runtime holding the run claim. Only items queued by the run's own
	 * conversation owner are returned.
	 *
	 * @param string $run_id      Run ID.
	 * @param string $claim_token Presented run claim token.
	 * @return array<string,mixed>|\WP_Error Claimed queue items and run status, or an error.
	 */
	public static function claim_run_input( string $run_id, string $claim_token, ?WP_Agent_Workspace_Scope $workspace = null ) {
		$allow_legacy = null === $workspace && ( ! class_exists( '\wpdb' ) || self::run_is_unowned( $run_id, $workspace ) );
		try {
			$result = self::mutate_state(
				static function ( array $state ) use ( $run_id, $claim_token ): array {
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
						if ( self::string_value( $item['_owner'] ?? '' ) === $owner ) {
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
	 * Resolve the raw stored run for a presented claim token.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>} $state Stored state.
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
	private static function claimed_writable_session( string $run_id, string $claim_token, ?WP_Agent_Workspace_Scope $workspace, ?WP_Agent_Conversation_Store $conversation_store ) {
		$run = self::claimed_run_from_state( self::state( $workspace ), $run_id, $claim_token );
		if ( $run instanceof \WP_Error ) {
			return $run;
		}
		if ( self::is_terminal_status( $run['status'] ?? null ) ) {
			return new \WP_Error( 'agents_chat_run_already_finished', 'The chat run has already reached a terminal status.' );
		}

		$session_id = self::string_value( $run['session_id'] ?? '' );
		if ( '' === $session_id || ! empty( $run['_session_pending'] ) || str_starts_with( $session_id, 'pending:' ) ) {
			return new \WP_Error( 'agents_chat_run_session_pending', 'The chat run is not bound to a canonical conversation session yet.' );
		}

		$conversation_store ??= WP_Agent_Conversation_Sessions::get_store();
		if ( ! $conversation_store instanceof WP_Agent_Conversation_Store ) {
			return new \WP_Error( 'agents_chat_run_session_store_required', 'Claim-bound transcript writes require an authoritative conversation session store.' );
		}

		$session = $conversation_store->get_session( $session_id );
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
	 * @return array<int,array<string,mixed>>|\WP_Error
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
	 * Persist a replaced transcript while preserving session row continuity fields.
	 *
	 * @param array{session:array<string,mixed>,session_id:string,store:WP_Agent_Conversation_Store} $target  Resolved session target.
	 * @param array<int,mixed>                                                                      $messages Complete transcript.
	 */
	private static function persist_session_transcript( array $target, array $messages ): bool {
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

	/** @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>} */
	private static function state( ?WP_Agent_Workspace_Scope $workspace = null ): array {
		return WP_Agent_Run_Control::state( self::OPTION_KEY, $workspace );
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
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>} $state Stored state.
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
			// Prefer the latest active run; a terminal run is only selected when
			// the session has no active run so callers get an explicit error.
			$latest_key = '';
			foreach ( $state['runs'] as $candidate_run_id => $candidate ) {
				if ( trim( self::string_value( $candidate['session_id'] ?? null ) ) === $session_id && self::fingerprint_matches( $candidate['_owner'] ?? null, $canonical_owner ) ) {
					$candidate_key = ( self::is_terminal_status( $candidate['status'] ?? null ) ? '0' : '1' ) . ':' . self::string_value( $candidate['updated_at'] ?? '' ) . ':' . self::string_value( $candidate['started_at'] ?? '' ) . ':' . $candidate_run_id;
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
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>} $state
	 * @param array<string,mixed> $metadata
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>}
	 */
	private static function record_event( array $state, string $run_id, string $type, array $metadata ): array {
		$events                     = array_values( $state['events'][ $run_id ] ?? array() );
		$events[]                   = array(
			'id'         => (string) count( $events ),
			'type'       => $type,
			'created_at' => self::now(),
			'metadata'   => $metadata,
		);
		$state['events'][ $run_id ] = $events;
		return $state;
	}

	private static function atomic_unavailable( \RuntimeException $error ): \WP_Error {
		return new \WP_Error( 'agents_chat_run_atomic_unavailable', $error->getMessage() );
	}

	private static function is_terminal_status( mixed $status ): bool {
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
	 * @param callable(array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>}):array{state:array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>},result:mixed} $mutation
	 */
	private static function mutate_state( callable $mutation, ?WP_Agent_Workspace_Scope $workspace, bool $allow_unowned_site_legacy ): mixed {
		$inner    = $mutation;
		$mutation = static function ( array $state ) use ( $inner ): array {
			/** @var array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>} $state */
			$mutated          = $inner( $state );
			$mutated['state'] = self::prune_state( $mutated['state'] );
			return $mutated;
		};
		$store    = WP_Agent_Run_Control::store();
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
			$mutated = $mutation( self::state() );
			WP_Agent_Run_Control::save_state( self::OPTION_KEY, $mutated['state'] );
			return $mutated['result'];
		}
		throw new \RuntimeException( 'The registered run-control store does not support atomic chat state mutation.' );
	}

	/**
	 * Apply retention to run-control state.
	 *
	 * Terminal runs are evicted by age and count together with their events,
	 * and queued messages are dropped once their run is terminal or evicted.
	 *
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>} $state
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>}
	 */
	private static function prune_state( array $state ): array {
		$cutoff   = time() - self::TERMINAL_RUN_RETENTION_SECONDS;
		$terminal = array();
		foreach ( $state['runs'] as $run_id => $run ) {
			if ( ! self::is_terminal_status( $run['status'] ?? null ) ) {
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
