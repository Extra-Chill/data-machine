<?php
/**
 * Send Email Queued Ability
 *
 * Queued companion to `datamachine/send-email`. Accepts the same payload
 * shape and defers the actual send to Action Scheduler.
 *
 * - When `send_at` is omitted, enqueues an async action that fires on the
 *   next AS dispatch.
 * - When `send_at` is set (ISO 8601 or unix timestamp), schedules a single
 *   action at that time.
 *
 * The worker hook `datamachine_send_email_worker` invokes
 * `datamachine/send-email` synchronously and retries on failure with a
 * 5-minute backoff, hard-capped at 3 total attempts. The attempt counter
 * rides in `_attempt` inside the payload and is not part of the public
 * input schema.
 *
 * Callers may pass an opaque `correlation` object of non-secret scalar values.
 * It rides inside the encrypted payload as `_correlation`, is stripped before
 * `datamachine/send-email` runs, is never logged, and is echoed back through
 * the `datamachine_queued_email_result` action once the queued email reaches a
 * terminal outcome (`sent` or `failed`). Intermediate retries fire nothing.
 *
 * @package DataMachine\Abilities\Publish
 */

namespace DataMachine\Abilities\Publish;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\Email\EmailMailboxPermission;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Agents\AgentTokens;

defined( 'ABSPATH' ) || exit;

class SendEmailQueuedAbility {

	use EmailMailboxPermission;

	private static bool $registered           = false;
	private static bool $registration_pending = false;
	private static bool $worker_registered    = false;
	private static ?self $instance            = null;

	/**
	 * Action Scheduler hook for the worker that performs the actual send.
	 */
	public const WORKER_HOOK = 'datamachine_send_email_worker';

	/**
	 * Action Scheduler hook for bounded orphan payload cleanup.
	 */
	public const CLEANUP_HOOK = 'datamachine_cleanup_queued_email_payload';

	/**
	 * Action Scheduler group for queued email actions.
	 */
	public const GROUP = 'data-machine-email';

	/**
	 * Hard cap on total send attempts (initial + retries).
	 */
	private const MAX_ATTEMPTS = 3;

	/**
	 * Retry backoff in seconds applied between attempts.
	 */
	private const RETRY_BACKOFF_SECONDS      = 300;
	private const CLEANUP_RETENTION_SECONDS  = 604800;
	private const CLEANUP_LOCK_RETRY_SECONDS = 300;
	private const MAX_CLEANUP_LOCK_RETRIES   = 1;
	private const LOCK_TIMEOUT_SECONDS       = 5;

	/**
	 * Terminal result action and correlation bounds.
	 */
	public const RESULT_ACTION                = 'datamachine_queued_email_result';
	private const CORRELATION_KEY             = '_correlation';
	private const CORRELATION_MAX_KEYS        = 20;
	private const CORRELATION_MAX_KEY_LENGTH  = 64;
	private const CORRELATION_MAX_VALUE_BYTES = 255;

	/**
	 * Action Scheduler action id currently executing, when known.
	 */
	private static int $current_action_id = 0;

	/**
	 * Authenticated queue payload and compact reference formats.
	 */
	private const ENVELOPE_KEY      = '_datamachine_encrypted_email';
	private const ENVELOPE_VERSION  = 1;
	private const REFERENCE_KEY     = '_datamachine_email_payload';
	private const REFERENCE_VERSION = 1;
	private const OPTION_PREFIX     = 'datamachine_email_payload_';
	private const CIPHER_ALGORITHM  = 'aes-256-gcm';
	private const IV_LENGTH         = 12;
	private const AUTH_TAG_LENGTH   = 16;
	private const KEY_CONTEXT       = 'datamachine-send-email-queued-v1';
	private const REFERENCE_CONTEXT = 'datamachine-send-email-queued-reference-v1';
	private const AAD               = 'datamachine/send-email-queued|v1|aes-256-gcm';

	public function __construct() {
		if ( null === self::$instance ) {
			self::$instance = $this;
		}

		self::ensure_registered();
		self::ensure_worker_registered( self::$instance );
	}

	/**
	 * Register the `datamachine/send-email-queued` ability.
	 *
	 * @return void
	 */
	public static function ensure_registered(): void {
		if ( self::$registered || self::$registration_pending ) {
			return;
		}

		if ( null === self::$instance ) {
			new self();
			return;
		}

		$register_via_helper = static function (): void {
			if ( null === self::$instance ) {
				return;
			}

			$definitions = self::get_ability_definitions( self::$instance );
			foreach ( $definitions as $name => $args ) {
				wp_register_ability( $name, $args );
			}
		};

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register_via_helper();
			self::$registered = true;
			return;
		}

		if ( ! did_action( 'wp_abilities_api_init' ) ) {
			self::$registration_pending = true;
			add_action(
				'wp_abilities_api_init',
				static function () use ( $register_via_helper ): void {
					if ( self::$registered ) {
						return;
					}
					$register_via_helper();
					self::$registered           = true;
					self::$registration_pending = false;
				}
			);
			return;
		}

		// The public Abilities API does not expose a late-registration surface.
		// Once the init action has fired, avoid mutating registry internals.
	}

	/**
	 * Ability definitions used by every registration path in ensure_registered().
	 *
	 * @param self $instance Instance used for execute and permission callbacks.
	 * @return array<string, array<string, mixed>>
	 */
	private static function get_ability_definitions( self $instance ): array {
		return AbilityRegistration::with_lazy_runtime( array(
			'datamachine/send-email-queued' => array(
				'label'               => __( 'Send Email (Queued)', 'data-machine' ),
				'description'         => __( 'Queue an email for delivery via Action Scheduler. Accepts the same payload as datamachine/send-email plus optional send_at and priority. Returns the scheduled action id.', 'data-machine' ),
				'category'            => 'datamachine-publishing',
				'input_schema'        => array(
					'type'       => 'object',
					// Mirror datamachine/send-email: `to` + `subject` are required at the
					// schema level; `body`/`template` are validated by the worker when the
					// underlying ability runs.
					'required'   => array( 'to', 'subject' ),
					'properties' => array(
						'auth_ref'     => array(
							'type'        => 'string',
							'description' => __( 'Optional non-secret mailbox auth ref authorizing the sender identity', 'data-machine' ),
						),
						'to'           => array(
							'type'        => 'string',
							'description' => __( 'Comma-separated recipient email addresses', 'data-machine' ),
						),
						'cc'           => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Comma-separated CC addresses', 'data-machine' ),
						),
						'bcc'          => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Comma-separated BCC addresses', 'data-machine' ),
						),
						'subject'      => array(
							'type'        => 'string',
							'description' => __( 'Email subject line. Supports placeholders.', 'data-machine' ),
						),
						'body'         => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Email body (HTML or plain text). Ignored when an explicit template id other than `none` is supplied.', 'data-machine' ),
						),
						'template'     => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Template id resolved at worker run time. Omit to allow the site default for HTML mail without a mailbox ref, or pass `none` to send the supplied body without a template.', 'data-machine' ),
						),
						'context'      => array(
							'type'        => 'object',
							'default'     => array(),
							'description' => __( 'Context passed to the template callable. For the site default, missing body_html, subject, and subject_html keys are filled automatically.', 'data-machine' ),
						),
						'mail_site_id' => array(
							'type'        => 'integer',
							'default'     => 0,
							'description' => __( 'Optional multisite blog id used to wrap wp_mail() in switch_to_blog().', 'data-machine' ),
						),
						'content_type' => array(
							'type'        => 'string',
							'default'     => 'text/html',
							'description' => __( 'Content type: text/html or text/plain', 'data-machine' ),
						),
						'from_name'    => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Sender name override for managers or system sends without a mailbox ref. Defaults to the site sender name.', 'data-machine' ),
						),
						'from_email'   => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Sender address override for managers or system sends without a mailbox ref. Defaults to the site sender address.', 'data-machine' ),
						),
						'reply_to'     => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Reply-to email address.', 'data-machine' ),
						),
						'attachments'  => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'default'     => array(),
							'description' => __( 'Array of server file paths to attach. Files must be inside the uploads or Data Machine files directories.', 'data-machine' ),
						),
						'send_at'      => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'When to send. Accepts ISO 8601 string or unix timestamp (as string or int). Empty enqueues asynchronously.', 'data-machine' ),
						),
						'priority'     => array(
							'type'        => 'integer',
							'default'     => 10,
							'description' => __( 'Reserved for future Action Scheduler priority/group hints; currently informational.', 'data-machine' ),
						),
						'correlation'  => array(
							'type'                 => 'object',
							'default'              => array(),
							'additionalProperties' => array( 'anyOf' => array( array( 'type' => 'string' ), array( 'type' => 'integer' ), array( 'type' => 'boolean' ) ) ),
							'description'          => __( 'Optional opaque, non-secret scalar key/value pairs (string, integer, boolean; at most 20 keys, keys up to 64 characters, string values up to 255 bytes). Never logged and never forwarded to datamachine/send-email. When non-empty, it is passed back via do_action( \'datamachine_queued_email_result\', \'sent\'|\'failed\', $correlation, $meta ) once the queued email reaches a terminal outcome.', 'data-machine' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'       => array( 'type' => 'boolean' ),
						'action_id'     => array( 'type' => 'integer' ),
						'scheduled_for' => array( 'type' => 'integer' ),
						'error'         => array( 'type' => 'string' ),
						'logs'          => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( $instance, 'execute' ),
				'permission_callback' => array( $instance, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			),
		) );
	}

	/**
	 * Register the worker action hook.
	 *
	 * Hooked on plugins_loaded so Action Scheduler can dispatch it even when
	 * the originating HTTP request that scheduled the job is no longer alive.
	 */
	private static function ensure_worker_registered( self $instance ): void {
		if ( self::$worker_registered ) {
			return;
		}

		add_action( self::WORKER_HOOK, array( $instance, 'runWorker' ), 10, 1 );
		add_action( self::CLEANUP_HOOK, array( $instance, 'runCleanup' ), 10, 1 );
		add_action( 'action_scheduler_begin_execute', array( self::class, 'trackActionStart' ), 10, 1 );
		add_action( 'action_scheduler_after_execute', array( self::class, 'trackActionEnd' ), 10, 0 );
		add_action( 'action_scheduler_failed_execution', array( self::class, 'trackActionEnd' ), 10, 0 );
		self::$worker_registered = true;
	}

	/**
	 * Record the Action Scheduler action id that is about to execute.
	 *
	 * @param mixed $action_id Action id supplied by Action Scheduler.
	 */
	public static function trackActionStart( $action_id = 0 ): void {
		self::$current_action_id = is_numeric( $action_id ) ? max( 0, (int) $action_id ) : 0;
	}

	/**
	 * Forget the executing action id once Action Scheduler finishes it.
	 */
	public static function trackActionEnd(): void {
		self::$current_action_id = 0;
	}

	/**
	 * Permission callback for ability.
	 *
	 * This is the queuing call only — always synchronous, always with live
	 * ambient `PermissionHelper` context. The deferred send performed by
	 * `runWorker()` is dispatched directly by Action Scheduler against the
	 * `datamachine_send_email_worker` hook, never through
	 * `wp_get_ability('datamachine/send-email-queued')->execute()`, so this
	 * callback never runs inside that async context and needs no
	 * `_mailbox_grant` special case (unlike `SendEmailAbility::checkPermission()`,
	 * which the worker does reach via `datamachine/send-email`).
	 *
	 * @param mixed $input Normalized ability input.
	 * @return bool True if user has permission.
	 */
	public function checkPermission( $input = null ): bool {
		return $this->authorizeMailboxRef( $input, 'send' );
	}

	/**
	 * Execute: schedule the send via Action Scheduler.
	 *
	 * @param array $input Send-email payload + send_at/priority.
	 * @return array Result with success flag, action_id, scheduled_for.
	 */
	public function execute( array $input ): array|\WP_Error {
		$logs    = array();
		$context = array(
			'user_id'  => PermissionHelper::acting_user_id(),
			'agent_id' => absint( PermissionHelper::get_acting_agent_id() ),
			'token_id' => absint( PermissionHelper::get_acting_token_id() ),
			'system'   => PermissionHelper::is_authenticated_context(),
		);
		if ( $context['user_id'] <= 0 && ! $context['system'] ) {
			return $this->queueError( 'email_queue_issuer_required', 'An identified issuer is required to queue email.', 403, $logs );
		}
		if ( ! empty( $input['auth_ref'] ) ) {
			$providers = apply_filters( 'datamachine_auth_providers', array() );
			$auth      = $providers['email_imap'] ?? null;
			if ( ! is_object( $auth ) || ! method_exists( $auth, 'resolve_mailbox' ) || is_wp_error( $auth->resolve_mailbox( $input['auth_ref'], 'send' ) ) ) {
				return $this->queueError( 'email_queue_authorization_failed', 'Mailbox send authorization failed.', 403, $logs );
			}
		} elseif ( ! $this->canOverrideLegacySender() ) {
			if ( ! $this->canUseLegacySender() ) {
				return $this->queueError( 'email_queue_mailbox_required', 'An authorized mailbox ref is required to queue email.', 403, $logs );
			}
			// Do not sign overrides the issuer is not currently allowed to use.
			unset( $input['from_name'], $input['from_email'] );
		}

		// Validate the bare minimum here. The underlying ability re-validates
		// the full payload when the worker runs.
		$to = isset( $input['to'] ) ? (string) $input['to'] : '';
		if ( '' === trim( $to ) ) {
			return $this->queueError( 'invalid_email_recipient', 'Recipient (to) is required.', 400, $logs );
		}

		$send_at_raw = $input['send_at'] ?? '';
		unset( $input['send_at'] ); // Not forwarded to the underlying ability.

		// Strip control fields from payload before scheduling.
		$priority = isset( $input['priority'] ) ? (int) $input['priority'] : 10;
		unset( $input['priority'] );

		// Correlation is caller bookkeeping, not message content: keep it out of
		// the mailbox grant signature and carry it as an internal field.
		$correlation = self::sanitizeCorrelation( $input['correlation'] ?? array() );
		unset( $input['correlation'], $input[ self::CORRELATION_KEY ] );
		$input['_mailbox_grant'] = $this->createMailboxGrant( $input, $context );
		if ( array() !== $correlation ) {
			$input[ self::CORRELATION_KEY ] = $correlation;
		}

		// Initialize the attempt counter. `_attempt` is internal — not part of
		// the public input schema.
		if ( ! isset( $input['_attempt'] ) ) {
			$input['_attempt'] = 1;
		}

		$timestamp = $this->parseSendAt( $send_at_raw );

		if ( $timestamp instanceof \WP_Error ) {
			return new \WP_Error( $timestamp->get_error_code(), $timestamp->get_error_message(), array_merge( array( 'status' => 400 ), is_array( $timestamp->get_error_data() ) ? $timestamp->get_error_data() : array(), array( 'logs' => $logs ) ) );
		}

		$reference = $this->storeQueuedPayload( $input );
		if ( is_wp_error( $reference ) ) {
			return $this->queueError( 'email_queue_encryption_failed', 'Failed to protect queued email payload.', 500, $logs );
		}

		// Action Scheduler receives only a compact authenticated reference. The
		// encrypted envelope remains in a non-autoloaded option until dispatch.
		$as_args       = array( $reference );
		$scheduled_for = null === $timestamp ? time() : $timestamp;

		// Establish bounded orphan cleanup before making the send runnable. If
		// cleanup cannot be scheduled, no send action may retain this payload.
		if ( ! $this->schedulePayloadCleanup( $reference, $scheduled_for ) ) {
			$this->deleteStoredPayload( $reference );
			return $this->queueError( 'email_queue_cleanup_failed', 'Failed to schedule email payload cleanup.', 500, $logs );
		}

		try {
			if ( null === $timestamp ) {
				$action_id = as_enqueue_async_action( self::WORKER_HOOK, $as_args, self::GROUP );
			} else {
				$action_id = as_schedule_single_action( $timestamp, self::WORKER_HOOK, $as_args, self::GROUP );
			}
		} catch ( \Throwable ) {
			$this->deleteStoredPayload( $reference );
			return $this->queueError( 'email_queue_failed', 'Failed to schedule email action.', 500, $logs );
		}

		if ( empty( $action_id ) ) {
			$this->deleteStoredPayload( $reference );
			$logs[] = array(
				'level'   => 'error',
				'message' => 'Email queue: Action Scheduler did not return an action id',
			);
			return $this->queueError( 'email_queue_failed', 'Failed to schedule email action.', 500, $logs );
		}

		$logs[] = array(
			'level'   => 'info',
			'message' => 'Email queued',
			'data'    => array(
				'action_id'     => (int) $action_id,
				'scheduled_for' => $scheduled_for,
				'priority'      => $priority,
			),
		);

		return array(
			'success'       => true,
			'action_id'     => (int) $action_id,
			'scheduled_for' => (int) $scheduled_for,
			'logs'          => $logs,
		);
	}

	/**
	 * Worker callback — runs when Action Scheduler dispatches the hook.
	 *
	 * Loads the encrypted payload for the stored reference and calls `datamachine/send-email`. On failure, re-enqueues
	 * a retry with a 5-minute delay, up to MAX_ATTEMPTS total attempts.
	 *
	 * @param mixed $payload Compact stored-payload reference.
	 * @return void
	 */
	public function runWorker( $payload ): void {
		if ( ! is_array( $payload ) ) {
			do_action(
				'datamachine_log',
				'error',
				'Email worker: payload was not an array',
				array( 'payload_type' => gettype( $payload ) )
			);
			return;
		}

		$reference_id = $this->validatePayloadReference( $payload );
		if ( is_wp_error( $reference_id ) ) {
			$this->deleteReferencedOptionByShape( $payload );
			do_action( 'datamachine_log', 'error', 'Email worker: stored payload reference rejected', array( 'reason' => $reference_id->get_error_code() ) );
			return;
		}

		if ( ! $this->acquireReferenceLock( $reference_id ) ) {
			do_action( 'datamachine_log', 'warning', 'Email worker: payload dispatch already active', array( 'reason' => 'email_queue_dispatch_locked' ) );
			return;
		}

		try {
			// Re-read only after acquiring the lock. A prior worker may have sent
			// and deleted the option while this worker waited.
			$envelope = get_option( $this->payloadOptionName( $reference_id ), null );
			if ( ! is_array( $envelope ) ) {
				do_action( 'datamachine_log', 'error', 'Email worker: stored payload unavailable', array( 'reason' => 'email_queue_payload_missing' ) );
				return;
			}

			$decrypted = $this->decryptQueuedPayload( $envelope, $reference_id );
			if ( is_wp_error( $decrypted ) ) {
				$this->deleteStoredPayload( $payload );
				do_action( 'datamachine_log', 'error', 'Email worker: stored payload rejected', array( 'reason' => $decrypted->get_error_code() ) );
				return;
			}

			$this->dispatchPayload( $decrypted, $payload );
		} finally {
			$this->releaseReferenceLock( $reference_id );
		}
	}

	/**
	 * Delete an orphaned encrypted payload after its bounded retention window.
	 *
	 * @param mixed $reference Compact authenticated payload reference.
	 */
	public function runCleanup( $reference ): void {
		if ( ! is_array( $reference ) ) {
			return;
		}
		$reference_id = $this->validatePayloadReference( $reference );
		if ( is_wp_error( $reference_id ) ) {
			$this->deleteReferencedOptionByShape( $reference );
			return;
		}
		if ( ! $this->acquireReferenceLock( $reference_id ) ) {
			$retry_reference = $this->nextCleanupReference( $reference );
			$retry_scheduled = ! is_wp_error( $retry_reference ) && $this->scheduleCleanupLockRetry( $retry_reference );
			do_action(
				'datamachine_log',
				'warning',
				'Email queue cleanup: payload dispatch still active',
				array(
					'reason'          => 'email_queue_cleanup_locked',
					'retry_scheduled' => $retry_scheduled,
				)
			);
			return;
		}
		try {
			delete_option( $this->payloadOptionName( $reference_id ) );
		} finally {
			$this->releaseReferenceLock( $reference_id );
		}
	}

	/**
	 * Verify authorization and dispatch one decrypted payload.
	 */
	private function dispatchPayload( array $payload, array $reference ): void {

		$attempt     = isset( $payload['_attempt'] ) ? max( 1, (int) $payload['_attempt'] ) : 1;
		$correlation = self::sanitizeCorrelation( $payload[ self::CORRELATION_KEY ] ?? array() );
		$grant       = $this->verifyMailboxGrant( $payload );
		if ( is_wp_error( $grant ) || ! $this->currentIssuerAuthorized( $grant ) ) {
			$this->deleteStoredPayload( $reference );
			do_action( 'datamachine_log', 'error', 'Email worker: queued authorization denied', array( 'attempt' => $attempt ) );
			$this->fireResult( 'failed', $correlation, $attempt, 'email_queue_authorization_denied' );
			return;
		}

		$ability = wp_get_ability( 'datamachine/send-email' );
		if ( ! $ability ) {
			$this->deleteStoredPayload( $reference );
			do_action(
				'datamachine_log',
				'error',
				'Email worker: datamachine/send-email ability not registered',
				array( 'attempt' => $attempt )
			);
			$this->fireResult( 'failed', $correlation, $attempt, 'email_queue_send_ability_missing' );
			return;
		}

		// Strip internal control fields before forwarding to the underlying ability.
		$ability_input = $payload;
		unset( $ability_input['_attempt'], $ability_input[ self::CORRELATION_KEY ] );

		// Delivery is intentionally at-least-once. A process crash after the mail
		// provider accepts the message but before local option deletion can replay
		// it; exactly-once requires provider-supported idempotency.
		$result = $ability->execute( $ability_input );

		$success = is_array( $result ) && ! empty( $result['success'] );

		if ( $success ) {
			$this->deleteStoredPayload( $reference );
			do_action(
				'datamachine_log',
				'info',
				'Email worker: send succeeded',
				array( 'attempt' => $attempt )
			);
			$this->fireResult( 'sent', $correlation, $attempt );
			return;
		}

		if ( $attempt >= self::MAX_ATTEMPTS ) {
			$this->deleteStoredPayload( $reference );
			do_action(
				'datamachine_log',
				'error',
				'Email worker: send failed after max attempts, giving up',
				array(
					'attempt'      => $attempt,
					'max_attempts' => self::MAX_ATTEMPTS,
				)
			);
			$this->fireResult( 'failed', $correlation, $attempt, self::sendErrorCode( $result ) );
			return;
		}

		// Re-enqueue with backoff. Bump the attempt counter on the payload.
		$payload['_attempt'] = $attempt + 1;
		$retry_at            = time() + self::RETRY_BACKOFF_SECONDS;
		$retry_reference     = $this->replaceStoredPayload( $reference, $payload );
		if ( is_wp_error( $retry_reference ) ) {
			$this->deleteStoredPayload( $reference );
			do_action(
				'datamachine_log',
				'error',
				'Email worker: retry payload encryption failed',
				array( 'attempt' => $attempt )
			);
			$this->fireResult( 'failed', $correlation, $attempt, 'email_queue_retry_encryption_failed' );
			return;
		}
		try {
			$retry_action_id = as_schedule_single_action( $retry_at, self::WORKER_HOOK, array( $retry_reference ), self::GROUP );
		} catch ( \Throwable ) {
			$this->deleteStoredPayload( $retry_reference );
			do_action( 'datamachine_log', 'error', 'Email worker: retry scheduling failed', array( 'attempt' => $attempt ) );
			$this->fireResult( 'failed', $correlation, $attempt, 'email_queue_retry_scheduling_failed' );
			return;
		}
		if ( empty( $retry_action_id ) ) {
			$this->deleteStoredPayload( $retry_reference );
			do_action( 'datamachine_log', 'error', 'Email worker: retry scheduling failed', array( 'attempt' => $attempt ) );
			$this->fireResult( 'failed', $correlation, $attempt, 'email_queue_retry_scheduling_failed' );
			return;
		}
		do_action(
			'datamachine_log',
			'warning',
			'Email worker: send failed, retry scheduled',
			array(
				'attempt'         => $attempt,
				'next_attempt'    => $attempt + 1,
				'retry_at'        => $retry_at,
				'retry_action_id' => $retry_action_id,
			)
		);
	}

	/**
	 * Fire the terminal queued-email result action for correlated sends.
	 *
	 * Never fires without a correlation, so existing callers observe nothing.
	 *
	 * @param string $status      Terminal status: `sent` or `failed`.
	 * @param array  $correlation Sanitized caller correlation.
	 * @param int    $attempt     Attempt number that reached the outcome.
	 * @param string $error       Non-secret error code for failures.
	 */
	private function fireResult( string $status, array $correlation, int $attempt, string $error = '' ): void {
		if ( array() === $correlation ) {
			return;
		}

		$meta = array(
			'attempt'   => $attempt,
			'action_id' => self::$current_action_id,
		);
		if ( 'failed' === $status ) {
			$meta['error'] = '' !== $error ? $error : 'email_send_failed';
		}

		do_action( self::RESULT_ACTION, $status, $correlation, $meta );
	}

	/**
	 * Extract a non-secret error code from a failed send ability result.
	 *
	 * @param mixed $result Send ability result.
	 */
	private static function sendErrorCode( $result ): string {
		if ( is_wp_error( $result ) ) {
			$code = (string) $result->get_error_code();
			if ( 1 === preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/D', $code ) ) {
				return $code;
			}
		}
		return 'email_send_failed';
	}

	/**
	 * Bound a caller correlation to non-secret scalar key/value pairs.
	 *
	 * Keys are limited to `[A-Za-z0-9_.:-]` and 64 characters; values must be
	 * strings (at most 255 bytes), integers, or booleans. Anything else is
	 * dropped, and at most 20 entries are kept.
	 *
	 * @param mixed $correlation Raw correlation input.
	 * @return array<string, string|int|bool>
	 */
	public static function sanitizeCorrelation( $correlation ): array {
		if ( is_object( $correlation ) ) {
			$correlation = get_object_vars( $correlation );
		}
		if ( ! is_array( $correlation ) ) {
			return array();
		}

		$clean = array();
		foreach ( $correlation as $key => $value ) {
			if ( count( $clean ) >= self::CORRELATION_MAX_KEYS ) {
				break;
			}
			$key = (string) $key;
			if ( '' === $key || strlen( $key ) > self::CORRELATION_MAX_KEY_LENGTH || 1 !== preg_match( '/^[A-Za-z0-9_.:-]+$/D', $key ) ) {
				continue;
			}
			if ( is_string( $value ) ) {
				if ( strlen( $value ) > self::CORRELATION_MAX_VALUE_BYTES ) {
					continue;
				}
				$clean[ $key ] = $value;
			} elseif ( is_int( $value ) || is_bool( $value ) ) {
				$clean[ $key ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * Encrypt a complete worker payload before it enters scheduler storage.
	 *
	 * The key is deliberately domain-separated from OAuth credential storage.
	 * There is no key ring: rotating WordPress auth salts makes outstanding jobs
	 * undecryptable, and the worker rejects them with a non-secret reason code.
	 *
	 * @param array $payload Plaintext worker payload.
	 * @return array<string, array<string, int|string>>|\WP_Error
	 */
	private function encryptQueuedPayload( array $payload, ?string $reference_id = null ): array|\WP_Error {
		try {
			$iv = random_bytes( self::IV_LENGTH );
		} catch ( \Throwable ) {
			return new \WP_Error( 'email_queue_random_failed', 'Queued email encryption could not generate a nonce.' );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Authenticated internal payload preserves exact PHP values across dispatch.
		$plaintext  = serialize( $payload );
		$tag        = '';
		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER_ALGORITHM, $this->queuedPayloadKey(), OPENSSL_RAW_DATA, $iv, $tag, $this->envelopeAad( $reference_id ), self::AUTH_TAG_LENGTH );
		if ( false === $ciphertext || self::AUTH_TAG_LENGTH !== strlen( $tag ) ) {
			return new \WP_Error( 'email_queue_encryption_failed', 'Queued email encryption failed.' );
		}

		return array(
			self::ENVELOPE_KEY => array(
				'version'    => self::ENVELOPE_VERSION,
				'algorithm'  => self::CIPHER_ALGORITHM,
				// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding binary authenticated-envelope fields.
				'iv'         => base64_encode( $iv ),
				'tag'        => base64_encode( $tag ),
				'ciphertext' => base64_encode( $ciphertext ),
				// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			),
		);
	}

	/**
	 * Validate and decrypt a scheduler envelope at dispatch time.
	 *
	 * @param array $payload Raw worker argument.
	 * @return array|\WP_Error
	 */
	private function decryptQueuedPayload( array $payload, ?string $reference_id = null ): array|\WP_Error {
		if ( array( self::ENVELOPE_KEY ) !== array_keys( $payload ) || ! is_array( $payload[ self::ENVELOPE_KEY ] ) ) {
			return new \WP_Error( 'email_queue_envelope_malformed', 'Encrypted queued email payload is malformed.' );
		}

		$envelope = $payload[ self::ENVELOPE_KEY ];
		if ( array( 'version', 'algorithm', 'iv', 'tag', 'ciphertext' ) !== array_keys( $envelope ) ) {
			return new \WP_Error( 'email_queue_envelope_malformed', 'Encrypted queued email payload is malformed.' );
		}
		if ( self::ENVELOPE_VERSION !== $envelope['version'] || self::CIPHER_ALGORITHM !== $envelope['algorithm'] ) {
			return new \WP_Error( 'email_queue_envelope_unsupported', 'Encrypted queued email payload version is unsupported.' );
		}
		if ( ! is_string( $envelope['iv'] ) || ! is_string( $envelope['tag'] ) || ! is_string( $envelope['ciphertext'] ) ) {
			return new \WP_Error( 'email_queue_envelope_malformed', 'Encrypted queued email payload is malformed.' );
		}

		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding binary authenticated-envelope fields.
		$iv         = base64_decode( $envelope['iv'], true );
		$tag        = base64_decode( $envelope['tag'], true );
		$ciphertext = base64_decode( $envelope['ciphertext'], true );
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $iv || false === $tag || false === $ciphertext || self::IV_LENGTH !== strlen( $iv ) || self::AUTH_TAG_LENGTH !== strlen( $tag ) || '' === $ciphertext ) {
			return new \WP_Error( 'email_queue_envelope_malformed', 'Encrypted queued email payload is malformed.' );
		}

		$plaintext = openssl_decrypt( $ciphertext, self::CIPHER_ALGORITHM, $this->queuedPayloadKey(), OPENSSL_RAW_DATA, $iv, $tag, $this->envelopeAad( $reference_id ) );
		if ( false === $plaintext ) {
			return new \WP_Error( 'email_queue_envelope_decryption_failed', 'Encrypted queued email payload could not be decrypted.' );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Only authenticated ciphertext created by this class reaches unserialize.
		$decrypted = unserialize( $plaintext, array( 'allowed_classes' => false ) );
		if ( ! is_array( $decrypted ) ) {
			return new \WP_Error( 'email_queue_envelope_payload_invalid', 'Encrypted queued email payload is invalid.' );
		}

		return $decrypted;
	}

	/**
	 * Persist an encrypted payload and return its compact scheduler reference.
	 */
	private function storeQueuedPayload( array $payload ): array|\WP_Error {
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			try {
				$reference_id = bin2hex( random_bytes( 16 ) );
			} catch ( \Throwable ) {
				return new \WP_Error( 'email_queue_random_failed', 'Queued email storage could not generate a reference.' );
			}

			$envelope = $this->encryptQueuedPayload( $payload, $reference_id );
			if ( is_wp_error( $envelope ) ) {
				return $envelope;
			}
			if ( add_option( $this->payloadOptionName( $reference_id ), $envelope, '', false ) ) {
				return $this->payloadReference( $reference_id );
			}
		}

		return new \WP_Error( 'email_queue_storage_failed', 'Queued email payload could not be stored.' );
	}

	/**
	 * Replace a stored envelope before scheduling its retry.
	 */
	private function replaceStoredPayload( array $reference, array $payload ): array|\WP_Error {
		$reference_id = $this->validatePayloadReference( $reference );
		if ( is_wp_error( $reference_id ) ) {
			return $reference_id;
		}

		$envelope = $this->encryptQueuedPayload( $payload, $reference_id );
		if ( is_wp_error( $envelope ) ) {
			return $envelope;
		}
		if ( ! update_option( $this->payloadOptionName( $reference_id ), $envelope, false ) ) {
			return new \WP_Error( 'email_queue_storage_failed', 'Queued email retry payload could not be stored.' );
		}

		return $reference;
	}

	/**
	 * Schedule idempotent orphan cleanup well beyond the maximum retry horizon.
	 */
	private function schedulePayloadCleanup( array $reference, int $scheduled_for ): bool {
		$retry_window = ( self::MAX_ATTEMPTS - 1 ) * self::RETRY_BACKOFF_SECONDS;
		$cleanup_at   = $scheduled_for + $retry_window + self::CLEANUP_RETENTION_SECONDS;
		try {
			return ! empty( as_schedule_single_action( $cleanup_at, self::CLEANUP_HOOK, array( $reference ), self::GROUP ) );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Reschedule cleanup once when a live dispatch owns the reference lock.
	 */
	private function scheduleCleanupLockRetry( array $reference ): bool {
		try {
			return ! empty( as_schedule_single_action( time() + self::CLEANUP_LOCK_RETRY_SECONDS, self::CLEANUP_HOOK, array( $reference ), self::GROUP ) );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Acquire a bounded connection-scoped MySQL lock for one opaque reference.
	 */
	private function acquireReferenceLock( string $reference_id ): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- MySQL advisory locks have no WordPress API.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $this->referenceLockName( $reference_id ), self::LOCK_TIMEOUT_SECONDS ) );
		return '1' === (string) $acquired;
	}

	/**
	 * Release a connection-scoped lock on every worker exit path.
	 */
	private function releaseReferenceLock( string $reference_id ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- Releases the matching connection-scoped advisory lock.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->referenceLockName( $reference_id ) ) );
	}

	private function referenceLockName( string $reference_id ): string {
		return 'datamachine_email_' . $reference_id;
	}

	/**
	 * Build an authenticated opaque scheduler reference.
	 */
	private function payloadReference( string $reference_id, int $cleanup_attempt = 0 ): array {
		return array(
			self::REFERENCE_KEY => array(
				'version'         => self::REFERENCE_VERSION,
				'id'              => $reference_id,
				'cleanup_attempt' => $cleanup_attempt,
				'mac'             => $this->referenceMac( $reference_id, $cleanup_attempt ),
			),
		);
	}

	/**
	 * Advance the authenticated cleanup generation at most once.
	 */
	private function nextCleanupReference( array $reference ): array|\WP_Error {
		$reference_id = $this->validatePayloadReference( $reference );
		if ( is_wp_error( $reference_id ) ) {
			return $reference_id;
		}
		$cleanup_attempt = (int) $reference[ self::REFERENCE_KEY ]['cleanup_attempt'];
		if ( $cleanup_attempt >= self::MAX_CLEANUP_LOCK_RETRIES ) {
			return new \WP_Error( 'email_queue_cleanup_retry_exhausted', 'Queued email cleanup retry is exhausted.' );
		}
		return $this->payloadReference( $reference_id, $cleanup_attempt + 1 );
	}

	/**
	 * Validate a scheduler reference before using it as an option key.
	 */
	private function validatePayloadReference( array $reference ): string|\WP_Error {
		if ( array( self::REFERENCE_KEY ) !== array_keys( $reference ) || ! is_array( $reference[ self::REFERENCE_KEY ] ) ) {
			return new \WP_Error( 'email_queue_reference_malformed', 'Queued email payload reference is malformed.' );
		}

		$value = $reference[ self::REFERENCE_KEY ];
		if ( array( 'version', 'id', 'cleanup_attempt', 'mac' ) !== array_keys( $value ) || self::REFERENCE_VERSION !== $value['version'] || ! is_string( $value['id'] ) || ! is_int( $value['cleanup_attempt'] ) || $value['cleanup_attempt'] < 0 || $value['cleanup_attempt'] > self::MAX_CLEANUP_LOCK_RETRIES || ! is_string( $value['mac'] ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $value['id'] ) ) {
			return new \WP_Error( 'email_queue_reference_malformed', 'Queued email payload reference is malformed.' );
		}

		$expected = $this->referenceMac( $value['id'], $value['cleanup_attempt'] );
		if ( ! hash_equals( $expected, $value['mac'] ) ) {
			return new \WP_Error( 'email_queue_reference_invalid', 'Queued email payload reference is invalid.' );
		}

		return $value['id'];
	}

	private function referenceMac( string $reference_id, int $cleanup_attempt ): string {
		return hash_hmac( 'sha256', self::REFERENCE_CONTEXT . '|' . $reference_id . '|' . $cleanup_attempt, $this->queuedPayloadKey() );
	}

	private function deleteStoredPayload( ?array $reference ): void {
		if ( null === $reference ) {
			return;
		}
		$reference_id = $this->validatePayloadReference( $reference );
		if ( ! is_wp_error( $reference_id ) ) {
			delete_option( $this->payloadOptionName( $reference_id ) );
		}
	}

	/**
	 * Remove storage for a syntactically bounded reference that cannot be
	 * authenticated, including after salt rotation. The opaque 128-bit id is
	 * accepted only in the exact reference schema and cannot select other options.
	 */
	private function deleteReferencedOptionByShape( array $reference ): void {
		$value = $reference[ self::REFERENCE_KEY ] ?? null;
		if ( ! is_array( $value ) || array( 'version', 'id', 'cleanup_attempt', 'mac' ) !== array_keys( $value ) || ! is_string( $value['id'] ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $value['id'] ) ) {
			return;
		}
		if ( ! $this->acquireReferenceLock( $value['id'] ) ) {
			return;
		}
		try {
			delete_option( $this->payloadOptionName( $value['id'] ) );
		} finally {
			$this->releaseReferenceLock( $value['id'] );
		}
	}

	private function payloadOptionName( string $reference_id ): string {
		return self::OPTION_PREFIX . $reference_id;
	}

	private function envelopeAad( ?string $reference_id ): string {
		return null === $reference_id ? self::AAD : self::AAD . '|' . $reference_id;
	}

	/**
	 * Derive a queue-only 256-bit key from the WordPress auth salts.
	 */
	private function queuedPayloadKey(): string {
		return hash_hmac( 'sha256', self::KEY_CONTEXT, wp_salt( 'auth' ), true );
	}

	private function createMailboxGrant( array $input, array $context ): array {
		$issued_at = time();
		$nonce     = wp_generate_uuid4();
		$system    = ! empty( $context['system'] ) && (int) $context['user_id'] <= 0;
		$grant     = array(
			'user_id'       => (int) $context['user_id'],
			'agent_id'      => (int) $context['agent_id'],
			'token_id'      => (int) $context['token_id'],
			'issuer_type'   => $system ? 'system' : ( (int) $context['agent_id'] > 0 ? ( (int) $context['token_id'] > 0 ? 'agent_token' : 'agent' ) : 'user' ),
			'issued_at'     => $issued_at,
			'nonce'         => $nonce,
			'legacy_sender' => empty( $input['auth_ref'] ),
		);

		$grant['signature'] = hash_hmac( 'sha256', $this->mailboxGrantPayload( $input, $grant ), wp_salt( 'auth' ) );
		return $grant;
	}

	private function queueError( string $code, string $message, int $status, array $logs ): \WP_Error {
		return new \WP_Error(
			$code,
			$message,
			array(
				'status' => $status,
				'logs'   => $logs,
			)
		);
	}

	private function verifyMailboxGrant( array $payload ): array|\WP_Error {
		$grant = $payload['_mailbox_grant'] ?? null;
		if ( ! is_array( $grant ) || empty( $grant['signature'] ) ) {
			return new \WP_Error( 'email_queue_grant_missing', 'Queued email authorization is missing.' );
		}
		$expected = hash_hmac( 'sha256', $this->mailboxGrantPayload( $payload, $grant ), wp_salt( 'auth' ) );
		if ( ! hash_equals( $expected, (string) $grant['signature'] ) ) {
			return new \WP_Error( 'email_queue_grant_invalid', 'Queued email authorization is invalid.' );
		}
		return $grant;
	}

	private function mailboxGrantPayload( array $input, array $grant ): string {
		$payload = $input;
		unset( $payload['_attempt'], $payload['_mailbox_grant'], $payload[ self::CORRELATION_KEY ] );
		$payload = $this->canonicalizeGrantValue( $payload );
		return implode( '|', array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Existing queued grants depend on this signature payload.
			hash( 'sha256', serialize( $payload ) ),
			(string) absint( $grant['user_id'] ?? 0 ),
			(string) absint( $grant['agent_id'] ?? 0 ),
			(string) absint( $grant['token_id'] ?? 0 ),
			(string) ( $grant['issuer_type'] ?? '' ),
			(string) absint( $grant['issued_at'] ?? 0 ),
			(string) ( $grant['nonce'] ?? '' ),
			! empty( $grant['legacy_sender'] ) ? '1' : '0',
		) );
	}

	private function currentIssuerAuthorized( array $grant ): bool {
		$user_id     = absint( $grant['user_id'] ?? 0 );
		$agent_id    = absint( $grant['agent_id'] ?? 0 );
		$token_id    = absint( $grant['token_id'] ?? 0 );
		$issuer_type = (string) ( $grant['issuer_type'] ?? '' );
		if ( 'system' === $issuer_type ) {
			return 0 === $user_id && 0 === $agent_id && 0 === $token_id;
		}
		if ( $user_id <= 0 || ! get_user_by( 'id', $user_id ) ) {
			return false;
		}

		if ( 'user' === $issuer_type ) {
			return 0 === $agent_id && 0 === $token_id && $this->userHasQueueCapability( $user_id );
		}
		if ( ! in_array( $issuer_type, array( 'agent', 'agent_token' ), true ) || $agent_id <= 0 ) {
			return false;
		}

		$agent = ( new Agents() )->get_agent( $agent_id );
		if ( ! is_array( $agent ) || absint( $agent['owner_id'] ?? 0 ) !== $user_id ) {
			return false;
		}
		if ( 'agent' === $issuer_type ) {
			return 0 === $token_id && $this->userHasQueueCapability( $user_id );
		}
		if ( $token_id <= 0 ) {
			return false;
		}

		$token = ( new AgentTokens() )->get_token( $token_id );
		if ( ! $token instanceof \WP_Agent_Token || $token->is_expired() || $agent_id !== (int) $token->agent_id || $user_id !== $token->owner_user_id ) {
			return false;
		}
		if ( ! $this->userHasQueueCapability( $user_id, $token->allowed_capabilities ) ) {
			return false;
		}

		$scope = isset( $token->metadata['datamachine_scope'] ) && is_array( $token->metadata['datamachine_scope'] )
			? $token->metadata['datamachine_scope']
			: $token->allowed_capabilities;
		return $this->scopeAllowsQueuedEmail( $scope );
	}

	private function userHasQueueCapability( int $user_id, ?array $ceiling = null ): bool {
		foreach ( array( 'datamachine_use_tools', 'datamachine_manage_flows', 'datamachine_manage_settings', 'datamachine_manage_agents' ) as $capability ) {
			if ( null !== $ceiling && ! in_array( $capability, $ceiling, true ) ) {
				continue;
			}
			if ( user_can( $user_id, $capability ) || user_can( $user_id, 'manage_options' ) ) {
				return true;
			}
		}
		return false;
	}

	private function scopeAllowsQueuedEmail( ?array $payload ): bool {
		$scope = AgentTokens::normalize_capability_payload( $payload )['stored_payload'];
		if ( null === $scope || array_is_list( $scope ) ) {
			return true;
		}
		$ability = 'datamachine/send-email-queued';
		if ( in_array( $ability, (array) ( $scope['ability_deny'] ?? array() ), true ) ) {
			return false;
		}
		if ( in_array( $ability, (array) ( $scope['ability_allow'] ?? array() ), true ) ) {
			return true;
		}
		$categories = (array) ( $scope['ability_categories'] ?? array() );
		return array() === $categories || in_array( 'datamachine-publishing', $categories, true );
	}

	private function canonicalizeGrantValue( array $value ): array {
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = $this->canonicalizeGrantValue( $item );
			}
		}
		return $value;
	}

	private function canUseLegacySender(): bool {
		return PermissionHelper::acting_user_id() > 0 && PermissionHelper::can( 'send_site_email' );
	}

	private function canOverrideLegacySender(): bool {
		// Trusted server code sending as the system (PermissionHelper::run_as_system())
		// carries the same trust as WP-CLI for the site default sender.
		if ( PermissionHelper::is_system_context() ) {
			return true;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return PermissionHelper::can_manage();
		}
		return PermissionHelper::acting_user_id() > 0 && PermissionHelper::can_manage();
	}

	/**
	 * Parse a `send_at` input into a unix timestamp.
	 *
	 * Accepts:
	 *  - empty string / null         → null (caller enqueues async)
	 *  - integer or numeric string   → treated as unix timestamp
	 *  - ISO 8601 / strtotime-parseable string → converted via strtotime()
	 *
	 * @param mixed $raw Raw send_at value.
	 * @return int|null|\WP_Error Unix timestamp, null for "send now async", or WP_Error on invalid input.
	 */
	private function parseSendAt( $raw ) {
		if ( null === $raw || '' === $raw ) {
			return null;
		}

		if ( is_int( $raw ) ) {
			return $raw > 0 ? $raw : new \WP_Error( 'invalid_send_at', 'send_at must be a positive timestamp.' );
		}

		if ( is_string( $raw ) ) {
			$trimmed = trim( $raw );
			if ( '' === $trimmed ) {
				return null;
			}

			// Numeric strings: treat as unix timestamp.
			if ( ctype_digit( ltrim( $trimmed, '+' ) ) ) {
				$ts = (int) $trimmed;
				return $ts > 0 ? $ts : new \WP_Error( 'invalid_send_at', 'send_at must be a positive timestamp.' );
			}

			$ts = strtotime( $trimmed );
			if ( false === $ts ) {
				return new \WP_Error( 'invalid_send_at', sprintf( 'Could not parse send_at: %s', $trimmed ) );
			}

			return $ts;
		}

		return new \WP_Error( 'invalid_send_at', 'send_at must be a string or integer.' );
	}
}
