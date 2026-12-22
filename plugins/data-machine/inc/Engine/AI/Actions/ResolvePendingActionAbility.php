<?php
/**
 * ResolvePendingActionAbility — accept or reject a pending tool invocation.
 *
 * When a tool runs under WP_Agent_Action_Policy::POLICY_PREVIEW, it stages an invocation
 * via PendingActionHelper::stage() instead of executing directly. This ability
 * is the generic resolver that replays (accept) or discards (reject) the
 * stored payload, dispatching to the correct handler by `kind`.
 *
 * Handlers register themselves via the `datamachine_pending_action_handlers`
 * filter:
 *
 *   add_filter( 'datamachine_pending_action_handlers', function ( $handlers ) {
 *       $handlers['content_change'] = array(
 *           'apply'       => function ( array $input, array $payload, array $receipt ) {
 *               return ContentMutator::apply_pending_action( $input, $payload, $receipt );
 *           },
 *           'can_resolve' => array( __CLASS__, 'canResolveContentChange' ), // optional
 *       );
 *       return $handlers;
 *   } );
 *
 * Each handler entry:
 *
 *   - apply       (callable, required): invoked with the stored apply_input,
 *                 canonical payload, and required one-time receipt on
 *                 'accepted'. Return value is included in the
 *                 response. Return a WP_Error or an array with `success=>false`
 *                 to surface failure.
 *   - can_resolve (callable, optional): invoked with ($payload, $decision, $user_id, $context)
 *                 before apply. Must return true. Return a WP_Error (or false)
 *                 to deny. Defaults to "anyone with access to the ability".
 *
 * Ability slug: agents/resolve-pending-action (REST: /wp-abilities/v1)
 *
 * @package DataMachine\Engine\AI\Actions
 * @since   0.72.0
 */

namespace DataMachine\Engine\AI\Actions;

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Handler;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Status;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;

defined( 'ABSPATH' ) || exit;

class ResolvePendingActionAbility {

	/**
	 * Agents API resolver adapter singleton.
	 *
	 * @var PendingActionResolverAdapter|null
	 */
	private static ?PendingActionResolverAdapter $adapter = null;

	/**
	 * Return the Agents API resolver adapter.
	 */
	public static function adapter(): PendingActionResolverAdapter {
		if ( null === self::$adapter ) {
			self::$adapter = new PendingActionResolverAdapter();
		}

		return self::$adapter;
	}

	/**
	 * Resolve through the canonical Agents API ability.
	 *
	 * @param array $input { action_id, decision, operator_wide?, context? }.
	 * @return array|\WP_Error
	 */
	public static function execute( array $input ): array|\WP_Error {
		$action_id      = isset( $input['action_id'] ) ? sanitize_text_field( $input['action_id'] ) : '';
		$decision_value = isset( $input['decision'] ) ? sanitize_text_field( $input['decision'] ) : '';

		if ( '' === $action_id || '' === $decision_value ) {
			return new \WP_Error( 'pending_action_input_required', 'action_id and decision are required.', array( 'status' => 400 ) );
		}

		$context = isset( $input['context'] ) && is_array( $input['context'] ) ? $input['context'] : array();
		if ( ! empty( $input['operator_wide'] ) ) {
			// The Agents API resolver forwards context, not arbitrary top-level input.
			$context['operator_wide'] = true;
		}

		$result = \AgentsAPI\AI\Approvals\agents_resolve_pending_action(
			array(
				'action_id' => $action_id,
				'decision'  => $decision_value,
				'payload'   => isset( $input['payload'] ) && is_array( $input['payload'] ) ? $input['payload'] : array(),
				'context'   => $context,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $result['result'];
	}

	/**
	 * A filtered value as an array; anything else (a misbehaving filter) is empty.
	 *
	 * @param mixed $value Filtered value.
	 * @return array<string, mixed>
	 */
	private static function array_or_empty( mixed $value ): array {
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Normalize a resolver WP_Error into the array result shape (#3602).
	 *
	 * execute() returns WP_Error for refused or failed resolutions; HTTP and
	 * CLI callers that report results as arrays use this instead of indexing
	 * the WP_Error.
	 *
	 * @param \WP_Error $error Resolver error.
	 * @return array{success: false, error: string, code: string, action_id?: string, kind?: string, status_code: int}
	 */
	public static function error_result( \WP_Error $error ): array {
		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : array();

		return array_filter(
			array(
				'success'     => false,
				'error'       => $error->get_error_message(),
				'code'        => (string) $error->get_error_code(),
				'action_id'   => isset( $data['action_id'] ) ? (string) $data['action_id'] : null,
				'kind'        => isset( $data['kind'] ) ? (string) $data['kind'] : null,
				'status_code' => (int) ( $data['status'] ?? 400 ),
			),
			static fn( $value ): bool => null !== $value
		);
	}

	/**
	 * Resolve through Data Machine's concrete handler map.
	 *
	 * This is the internal adapter target used by the canonical Agents API
	 * resolver. Public Data Machine clients should call the Agents API ability.
	 *
	 * @param array $input { action_id, decision, payload, context }.
	 * @param WP_Agent_Resolution_Actor $actor Authenticated resolver provenance.
	 * @return array
	 */
	public static function resolve_with_datamachine_handlers( array $input, WP_Agent_Resolution_Actor $actor ): array {
		$action_id      = isset( $input['action_id'] ) ? sanitize_text_field( $input['action_id'] ) : '';
		$decision_value = isset( $input['decision'] ) ? sanitize_text_field( $input['decision'] ) : '';

		if ( '' === $action_id || '' === $decision_value ) {
			return array(
				'success' => false,
				'error'   => 'action_id and decision are required.',
			);
		}

		$origin_blog_id  = self::originBlogIdFromInput( $input );
		$current_blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( empty( $input['_origin_routed'] ) && $origin_blog_id > 0 && $origin_blog_id !== $current_blog_id ) {
			return self::resolveAtOrigin( $input, $origin_blog_id, $actor );
		}

		$decision = self::approvalDecisionFromValue( $decision_value );
		if ( null === $decision ) {
			return array(
				'success' => false,
				'error'   => 'decision must be "accepted" or "rejected".',
			);
		}

		$decision_value = $decision->value();

		$payload = PendingActionStore::get( $action_id );
		if ( null === $payload ) {
			return array(
				'success'   => false,
				'error'     => 'Pending action not found or expired.',
				'action_id' => $action_id,
			);
		}

		if ( $origin_blog_id > 0 && ! self::payloadMatchesOrigin( $payload, $origin_blog_id ) ) {
			return array(
				'success'   => false,
				'error'     => 'Pending action origin could not be verified.',
				'action_id' => $action_id,
			);
		}

		$kind             = (string) ( $payload['kind'] ?? '' );
		$user_id          = $actor->acting_user_id;
		$apply_input      = isset( $payload['apply_input'] ) && is_array( $payload['apply_input'] ) ? $payload['apply_input'] : array();
		$resolver_payload = isset( $input['payload'] ) && is_array( $input['payload'] ) ? $input['payload'] : array();
		$resolver_context = isset( $input['context'] ) && is_array( $input['context'] ) ? $input['context'] : array();
		$resolver         = null !== $actor->actor_key ? $actor->actor_type . ':' . $actor->actor_key : 'user:' . $actor->acting_user_id;
		$audit_metadata   = array( 'actor' => $actor->to_array() );

		$resolver_context['resolver'] = $resolver;
		unset( $resolver_context['resolution_transport'] );
		if ( SignPendingActionResolutionAbility::AUTH_SOURCE === $actor->auth_source ) {
			$resolver_context['resolution_transport'] = 'signed_url';
		} elseif ( WP_Agent_Execution_Principal::REQUEST_CONTEXT_CLI === $actor->request_context ) {
			$resolver_context['resolution_transport'] = 'cli';
		}

		$resolver_type = self::resolverType( $actor );
		$grant         = self::canResolveWithGrant( $payload, $decision, $resolver_type, $resolver, $resolver_payload, $resolver_context );

		$scope_input = $input;
		if ( ! empty( $resolver_context['operator_wide'] ) ) {
			$scope_input['operator_wide'] = true;
		}
		// A matching machine grant delegates ownership, not workspace, session, or operator-wide access.
		$delegated = '' !== $kind && true === $grant && in_array( $resolver_type, array( 'agent', 'system_task' ), true );
		if ( ! PendingActionScope::can_access_payload( $payload, $scope_input, $delegated ) ) {
			return array(
				'success'   => false,
				'error'     => 'You do not have permission to resolve this pending action.',
				'action_id' => $action_id,
			);
		}

		if ( '' === $kind ) {
			PendingActionStore::delete( $action_id );
			return array(
				'success'   => false,
				'error'     => 'Stored pending action has no kind; cannot resolve.',
				'action_id' => $action_id,
			);
		}

		if ( is_wp_error( $grant ) ) {
			return array(
				'success'   => false,
				'error'     => $grant->get_error_message(),
				'action_id' => $action_id,
				'kind'      => $kind,
			);
		}

		if ( false === $grant ) {
			return array(
				'success'   => false,
				'error'     => 'This resolver is not granted permission to resolve this pending action.',
				'action_id' => $action_id,
				'kind'      => $kind,
			);
		}

		$handlers = self::getKindHandlers();
		$handler  = $handlers[ $kind ] ?? null;
		if ( ! is_array( $handler ) || empty( $handler['apply'] ) || ! self::isApplyHandler( $handler['apply'] ) ) {
			// No handler registered — can't apply, but reject is still safe.
			if ( $decision->is_rejected() ) {
				$claimed = PendingActionStore::claim_for_resolution( $action_id, $resolver );
				if ( null === $claimed ) {
					return self::claimed_elsewhere_response( $action_id, $kind );
				}
				PendingActionStore::complete_claim( $action_id, (string) $claimed['receipt_nonce'], WP_Agent_Pending_Action_Status::REJECTED, null, null, $resolver, $audit_metadata + array( 'reason' => 'no_handler_rejected' ) );
				return array(
					'success'   => true,
					'decision'  => 'rejected',
					'action_id' => $action_id,
					'kind'      => $kind,
				);
			}

			return array(
				'success'   => false,
				'error'     => sprintf( 'No handler registered for pending action kind "%s".', $kind ),
				'action_id' => $action_id,
				'kind'      => $kind,
			);
		}

		// Optional permission hook per kind.
		$pending_action = PendingActionStore::get_action( $action_id );
		$allowed        = self::canResolveWithHandler( $handler, $pending_action, $payload, $decision, $user_id, $resolver_payload, $resolver_context );
		if ( true !== $allowed ) {
			return array(
				'success'   => false,
				'error'     => is_wp_error( $allowed ) ? $allowed->get_error_message() : 'You do not have permission to resolve this pending action.',
				'action_id' => $action_id,
				'kind'      => $kind,
			);
		}

		if ( $decision->is_rejected() ) {
			$claimed = PendingActionStore::claim_for_resolution( $action_id, $resolver );
			if ( null === $claimed ) {
				return self::claimed_elsewhere_response( $action_id, $kind );
			}
			PendingActionStore::complete_claim( $action_id, (string) $claimed['receipt_nonce'], WP_Agent_Pending_Action_Status::REJECTED, null, null, $resolver, $audit_metadata );
			return array(
				'success'   => true,
				'decision'  => 'rejected',
				'action_id' => $action_id,
				'kind'      => $kind,
			);
		}

		$claimed = PendingActionStore::claim_for_resolution( $action_id, $resolver );
		if ( null === $claimed ) {
			return self::claimed_elsewhere_response( $action_id, $kind );
		}
		$receipt          = PendingActionAuthorizationReceipt::issue( $claimed, $resolver );
		$resolver_context = array_merge(
			$resolver_context,
			array(
				'authorization_receipt' => $receipt,
				'pending_action'        => $claimed,
			)
		);

		// Accepted: invoke the apply handler with the stored input.
		$result = self::applyHandler( $handler, $decision, $apply_input, $payload, $resolver_payload, $resolver_context, $pending_action, $receipt );

		if ( is_wp_error( $result ) ) {
			PendingActionStore::complete_claim( $action_id, (string) $claimed['receipt_nonce'], 'failed', null, $result->get_error_message(), $resolver, $audit_metadata );
			return array(
				'success'   => false,
				'decision'  => 'accepted',
				'action_id' => $action_id,
				'kind'      => $kind,
				'error'     => $result->get_error_message(),
			);
		}

		if ( is_array( $result ) && array_key_exists( 'success', $result ) && false === $result['success'] ) {
			PendingActionStore::complete_claim( $action_id, (string) $claimed['receipt_nonce'], 'failed', $result, $result['error'] ?? 'Apply handler reported failure.', $resolver, $audit_metadata );
			return array(
				'success'   => false,
				'decision'  => 'accepted',
				'action_id' => $action_id,
				'kind'      => $kind,
				'result'    => $result,
				'error'     => $result['error'] ?? 'Apply handler reported failure.',
			);
		}

		if ( ! PendingActionStore::complete_claim( $action_id, (string) $claimed['receipt_nonce'], WP_Agent_Pending_Action_Status::ACCEPTED, $result, null, $resolver, $audit_metadata ) ) {
			return array(
				'success'   => false,
				'decision'  => 'accepted',
				'action_id' => $action_id,
				'kind'      => $kind,
				'error'     => 'The mutation may have completed, but its consumed authorization claim could not be finalized. Automatic replay is blocked.',
			);
		}

		return array(
			'success'   => true,
			'decision'  => 'accepted',
			'action_id' => $action_id,
			'kind'      => $kind,
			'result'    => is_array( $result ) ? $result : array( 'value' => $result ),
		);
	}

	/**
	 * Resolve in the site-local store identified by an untrusted routing hint.
	 *
	 * The switched store remains authoritative: the loaded action must repeat the
	 * same stamped blog ID before authorization, handler execution, or audit.
	 *
	 * @param array $input          Resolver input.
	 * @param int   $origin_blog_id Claimed originating blog ID.
	 * @param WP_Agent_Resolution_Actor $actor Authenticated resolver provenance.
	 * @return array
	 */
	private static function resolveAtOrigin( array $input, int $origin_blog_id, WP_Agent_Resolution_Actor $actor ): array {
		$action_id = isset( $input['action_id'] ) ? sanitize_text_field( $input['action_id'] ) : '';
		if ( ! function_exists( 'switch_to_blog' ) || ! function_exists( 'restore_current_blog' )
			|| ( function_exists( 'get_site' ) && ! get_site( $origin_blog_id ) ) ) {
			return array(
				'success'   => false,
				'error'     => 'Pending action origin could not be verified.',
				'action_id' => $action_id,
			);
		}

		switch_to_blog( $origin_blog_id );

		try {
			$input['_origin_routed'] = true;
			return self::resolve_with_datamachine_handlers( $input, $actor );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Read the WordPress origin supplied with the canonical pending action.
	 *
	 * @param array $input Resolver input.
	 */
	private static function originBlogIdFromInput( array $input ): int {
		$context   = is_array( $input['context'] ?? null ) ? $input['context'] : array();
		$wordpress = is_array( $context['wordpress'] ?? null ) ? $context['wordpress'] : array();
		return isset( $wordpress['blog_id'] ) ? absint( $wordpress['blog_id'] ) : 0;
	}

	/**
	 * Verify a routing hint against canonical metadata loaded from the store.
	 *
	 * @param array $payload        Stored pending action.
	 * @param int   $origin_blog_id Claimed originating blog ID.
	 */
	private static function payloadMatchesOrigin( array $payload, int $origin_blog_id ): bool {
		$context   = is_array( $payload['context'] ?? null ) ? $payload['context'] : array();
		$wordpress = is_array( $context['wordpress'] ?? null ) ? $context['wordpress'] : array();
		return absint( $wordpress['blog_id'] ?? 0 ) === $origin_blog_id;
	}

	/**
	 * Read the registered kind => handler map.
	 *
	 * @return array
	 */
	private static function getKindHandlers(): array {
		/**
		 * Filter the map of pending-action-kind => handler config.
		 *
		 * Handlers should return:
		 *
		 *   array(
		 *       'apply'       => callable ( array $apply_input, array $payload, array $receipt ): mixed,
		 *       'can_resolve' => callable ( array $payload, string $decision, int $user_id, array $context ): bool|WP_Error,
		 *   )
		 *
		 * @since 0.72.0
		 *
		 * @param array<string, array{apply: callable, can_resolve?: callable}> $handlers Current map.
		 */
		$handlers = apply_filters( 'datamachine_pending_action_handlers', array() );
		return self::array_or_empty( $handlers );
	}

	/**
	 * Apply a pending-action handler.
	 *
	 * @param array            $handler          Handler configuration.
	 * @param WP_Agent_Approval_Decision $decision         Accepted decision.
	 * @param array            $apply_input      Stored apply input.
	 * @param array            $payload          Stored pending action payload.
	 * @param array            $resolver_payload Resolver-supplied payload.
	 * @param array            $resolver_context Resolver context carrying the receipt.
	 * @param WP_Agent_Pending_Action|null $pending_action Canonical action object.
	 * @param array            $receipt          One-time authorization receipt.
	 * @return mixed
	 */
	private static function applyHandler( array $handler, WP_Agent_Approval_Decision $decision, array $apply_input, array $payload, array $resolver_payload, array $resolver_context, ?WP_Agent_Pending_Action $pending_action, array $receipt ) {
		$apply = $handler['apply'];
		if ( $apply instanceof WP_Agent_Pending_Action_Handler ) {
			if ( null === $pending_action ) {
				return new \WP_Error( 'invalid_pending_action', 'Stored pending action could not be normalized.' );
			}

			return $apply->handle_pending_action( $pending_action, $decision, $resolver_payload, $resolver_context );
		}

		return call_user_func( $apply, $apply_input, $payload, $receipt );
	}

	private static function claimed_elsewhere_response( string $action_id, string $kind ): array {
		return array(
			'success'   => false,
			'error'     => 'Pending action has already been claimed or resolved.',
			'action_id' => $action_id,
			'kind'      => $kind,
		);
	}

	/**
	 * Determine if a handler entry can apply accepted actions.
	 *
	 * @param mixed $apply Handler entry.
	 * @return bool
	 */
	private static function isApplyHandler( $apply ): bool {
		if ( $apply instanceof WP_Agent_Pending_Action_Handler ) {
			return true;
		}
		if ( ! is_callable( $apply ) ) {
			return false;
		}

		try {
			$reflection = new \ReflectionFunction( \Closure::fromCallable( $apply ) );
			return $reflection->isVariadic() || $reflection->getNumberOfParameters() >= 3;
		} catch ( \ReflectionException $error ) {
			return false;
		}
	}

	/**
	 * Whether an actor could resolve an action both ways without a signed link.
	 *
	 * Signing hands out the resolution authority itself, so it uses the same
	 * grant and handler checks as resolving. Visibility scope is the caller's job.
	 *
	 * @param array                     $payload Stored pending action payload.
	 * @param WP_Agent_Resolution_Actor $actor   Authenticated actor.
	 * @return bool
	 */
	public static function actor_can_resolve( array $payload, WP_Agent_Resolution_Actor $actor ): bool {
		$handler  = self::getKindHandlers()[ (string) ( $payload['kind'] ?? '' ) ] ?? null;
		$resolver = null !== $actor->actor_key ? $actor->actor_type . ':' . $actor->actor_key : 'user:' . $actor->acting_user_id;
		$context  = array( 'resolver' => $resolver );
		if ( WP_Agent_Execution_Principal::REQUEST_CONTEXT_CLI === $actor->request_context ) {
			$context['resolution_transport'] = 'cli';
		}

		$pending_action = PendingActionStore::get_action( (string) ( $payload['action_id'] ?? '' ) );
		foreach ( array( WP_Agent_Approval_Decision::ACCEPTED, WP_Agent_Approval_Decision::REJECTED ) as $value ) {
			$decision = WP_Agent_Approval_Decision::from_string( $value );
			if ( true !== self::canResolveWithGrant( $payload, $decision, self::resolverType( $actor ), $resolver, array(), $context ) ) {
				return false;
			}
			if ( is_array( $handler )
				&& true !== self::canResolveWithHandler( $handler, $pending_action, $payload, $decision, $actor->acting_user_id, array(), $context ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Run the permission check a kind's handler declares, if any.
	 *
	 * @return bool|\WP_Error True when allowed or when the handler declares no check.
	 */
	private static function canResolveWithHandler( array $handler, ?WP_Agent_Pending_Action $pending_action, array $payload, WP_Agent_Approval_Decision $decision, int $user_id, array $resolver_payload, array $resolver_context ) {
		$allowed = self::canResolveWithHandlerContract( $handler, $pending_action, $decision, $resolver_payload, $resolver_context );
		if ( null !== $allowed ) {
			return $allowed;
		}

		if ( empty( $handler['can_resolve'] ) || ! is_callable( $handler['can_resolve'] ) ) {
			return true;
		}

		$allowed = call_user_func( $handler['can_resolve'], $payload, $decision->value(), $user_id, $resolver_context );
		return is_wp_error( $allowed ) ? $allowed : true === $allowed;
	}

	/**
	 * Run the canonical Agents API handler permission contract when present.
	 *
	 * @return bool|\WP_Error|null Null means no contract handler was provided.
	 */
	private static function canResolveWithHandlerContract( array $handler, ?WP_Agent_Pending_Action $pending_action, WP_Agent_Approval_Decision $decision, array $resolver_payload, array $resolver_context ) {
		$apply = $handler['apply'] ?? null;
		if ( ! $apply instanceof WP_Agent_Pending_Action_Handler ) {
			return null;
		}
		if ( null === $pending_action ) {
			return new \WP_Error( 'invalid_pending_action', 'Stored pending action could not be normalized.' );
		}

		return $apply->can_resolve_pending_action( $pending_action, $decision, $resolver_payload, $resolver_context );
	}

	/**
	 * Enforce explicit resolver grants for agent/system-led resolutions.
	 *
	 * Human user and signed-token approvals remain valid by default. Machine
	 * resolvers must be represented by a stored grant so the policy is auditable.
	 *
	 * @return bool|\WP_Error True when allowed, false when denied.
	 */
	private static function canResolveWithGrant( array $payload, WP_Agent_Approval_Decision $decision, string $resolver_type, string $resolver, array $resolver_payload, array $resolver_context ) {
		if ( in_array( $resolver_type, array( 'user', 'signed_url' ), true ) ) {
			return true;
		}

		$grants = self::resolverGrants( $payload );
		foreach ( $grants as $grant ) {
			if ( ! self::grantMatchesResolverType( $grant, $resolver_type ) ) {
				continue;
			}

			if ( ! self::grantMatchesDecision( $grant, $decision->value() ) ) {
				continue;
			}

			if ( ! self::grantMatchesResolver( $grant, $resolver ) ) {
				continue;
			}

			if ( ! self::grantMatchesKind( $grant, (string) ( $payload['kind'] ?? '' ) ) ) {
				continue;
			}

			if ( ! self::grantMatchesAgent( $grant, PendingActionStore::principal_id( $payload['agent'] ?? null, 'agent' ) ) ) {
				continue;
			}

			if ( ! self::grantMatchesSession( $grant, $payload, $resolver_context ) ) {
				continue;
			}

			$missing = self::missingRequiredGrantFields( $grant, $resolver_payload, $resolver_context );
			if ( ! empty( $missing ) ) {
				return new \WP_Error( 'missing_resolver_evidence', sprintf( 'Resolver grant requires %s.', implode( ', ', $missing ) ) );
			}

			return true;
		}

		return false;
	}

	/**
	 * Normalize stored resolver grants from the pending action payload.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function resolverGrants( array $payload ): array {
		$metadata             = isset( $payload['metadata'] ) && is_array( $payload['metadata'] ) ? $payload['metadata'] : array();
		$datamachine_metadata = isset( $metadata['datamachine'] ) && is_array( $metadata['datamachine'] ) ? $metadata['datamachine'] : array();
		$grants               = isset( $payload['resolver_grants'] ) && is_array( $payload['resolver_grants'] ) ? $payload['resolver_grants'] : array();
		$metadata_grants      = isset( $datamachine_metadata['resolver_grants'] ) && is_array( $datamachine_metadata['resolver_grants'] ) ? $datamachine_metadata['resolver_grants'] : array();

		$grants = array_merge( $grants, $metadata_grants );

		if ( ! empty( $payload['agent_resolvable'] ) ) {
			$grants[] = array( 'type' => 'agent' );
		}

		if ( ! empty( $payload['system_resolvable'] ) ) {
			$grants[] = array( 'type' => 'system_task' );
		}

		return array_values( array_filter( $grants, 'is_array' ) );
	}

	private static function grantMatchesResolverType( array $grant, string $resolver_type ): bool {
		$types = self::stringList( $grant['types'] ?? ( $grant['type'] ?? ( $grant['resolver_type'] ?? null ) ) );
		if ( empty( $types ) ) {
			return true;
		}

		return in_array( $resolver_type, $types, true );
	}

	private static function grantMatchesDecision( array $grant, string $decision ): bool {
		$decisions = self::stringList( $grant['decisions'] ?? ( $grant['decision'] ?? null ) );
		if ( empty( $decisions ) ) {
			return true;
		}

		return in_array( $decision, $decisions, true );
	}

	private static function grantMatchesResolver( array $grant, string $resolver ): bool {
		$resolvers = self::stringList( $grant['resolvers'] ?? ( $grant['resolver'] ?? null ) );
		if ( empty( $resolvers ) ) {
			return true;
		}

		return in_array( $resolver, $resolvers, true );
	}

	private static function grantMatchesKind( array $grant, string $kind ): bool {
		$kinds = self::stringList( $grant['kinds'] ?? ( $grant['kind'] ?? null ) );
		if ( empty( $kinds ) ) {
			return true;
		}

		return in_array( $kind, $kinds, true );
	}

	private static function grantMatchesAgent( array $grant, int $agent_id ): bool {
		if ( ! isset( $grant['agent_id'] ) ) {
			return true;
		}

		return (int) $grant['agent_id'] === $agent_id;
	}

	private static function grantMatchesSession( array $grant, array $payload, array $resolver_context ): bool {
		if ( ! isset( $grant['session_id'] ) ) {
			return true;
		}

		$payload_context = isset( $payload['context'] ) && is_array( $payload['context'] ) ? $payload['context'] : array();
		$session_id      = (string) ( $resolver_context['session_id'] ?? ( $payload_context['session_id'] ?? '' ) );

		return (string) $grant['session_id'] === $session_id;
	}

	/**
	 * Check required evidence fields declared by a machine resolver grant.
	 *
	 * @return string[] Missing field labels.
	 */
	private static function missingRequiredGrantFields( array $grant, array $resolver_payload, array $resolver_context ): array {
		$missing = array();
		foreach ( self::stringList( $grant['required_payload_fields'] ?? null ) as $field ) {
			if ( ! array_key_exists( $field, $resolver_payload ) || null === $resolver_payload[ $field ] || '' === $resolver_payload[ $field ] ) {
				$missing[] = 'payload.' . $field;
			}
		}

		foreach ( self::stringList( $grant['required_context_fields'] ?? null ) as $field ) {
			if ( ! array_key_exists( $field, $resolver_context ) || null === $resolver_context[ $field ] || '' === $resolver_context[ $field ] ) {
				$missing[] = 'context.' . $field;
			}
		}

		return $missing;
	}

	/**
	 * Match grant types against authenticated provenance, not caller data.
	 */
	private static function resolverType( WP_Agent_Resolution_Actor $actor ): string {
		return match ( $actor->auth_source ) {
			SignPendingActionResolutionAbility::AUTH_SOURCE => 'signed_url',
			WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN => 'agent',
			WP_Agent_Execution_Principal::AUTH_SOURCE_SYSTEM => 'system_task',
			WP_Agent_Execution_Principal::AUTH_SOURCE_USER,
			WP_Agent_Execution_Principal::AUTH_SOURCE_APPLICATION_PASSWORD => $actor->autonomous ? 'agent' : 'user',
			default => 'operator' === $actor->actor_type ? 'operator' : 'unknown',
		};
	}

	/**
	 * Normalize grant scalar/list fields to strings.
	 *
	 * @return string[]
	 */
	private static function stringList( $value ): array {
		if ( null === $value ) {
			return array();
		}

		$values = is_array( $value ) ? $value : array( $value );
		$values = array_map( 'strval', $values );
		$values = array_map( 'sanitize_text_field', $values );

		return array_values( array_filter( $values, static fn ( string $item ): bool => '' !== $item ) );
	}

	/**
	 * Normalize an external decision value to the Agents API approval contract.
	 *
	 * @param string $value Request decision value.
	 * @return WP_Agent_Approval_Decision|null
	 */
	private static function approvalDecisionFromValue( string $value ): ?WP_Agent_Approval_Decision {
		try {
			return WP_Agent_Approval_Decision::from_string( $value );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}
}
