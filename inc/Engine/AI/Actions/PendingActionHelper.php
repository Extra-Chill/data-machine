<?php
/**
 * PendingActionHelper — convenience wrapper for tool handlers that need to
 * stage an invocation for user approval.
 *
 * Tools that opt into WP_Agent_Action_Policy should never hand-roll the store/envelope
 * shape. Call PendingActionHelper::stage() from the 'preview' branch of the
 * tool handler and return its result directly. The AI sees the canonical Agents
 * API approval_required envelope. A human decides the action through the
 * `agents/resolve-pending-action` ability.
 *
 * @package DataMachine\Engine\AI\Actions
 * @since   0.72.0
 */

namespace DataMachine\Engine\AI\Actions;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Store;
use DataMachine\Core\Workspace\WordPressWorkspaceScope;

use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;

defined( 'ABSPATH' ) || exit;

class PendingActionHelper {

	/** Seconds an action waits for a decision before it expires. */
	private const DEFAULT_TTL = 604800;

	/** Shortest accepted waiting time in seconds. */
	private const MIN_TTL = 3600;

	/** Name of the tool that is running, or '' outside one. */
	private static string $tool = '';

	/**
	 * Run a tool so that every action raised meanwhile, also by an ability it runs, names it.
	 *
	 * Agents API reads the name from the action's metadata, to tell which tool a person's approval
	 * setting is about.
	 *
	 * @template T
	 * @param string        $tool Tool name.
	 * @param callable(): T $run  Runs the tool.
	 * @return T
	 */
	public static function for_tool( string $tool, callable $run ): mixed {
		$outer      = self::$tool;
		self::$tool = $tool;
		try {
			return $run();
		} finally {
			self::$tool = $outer;
		}
	}

	/**
	 * The store pending actions are kept in, or null when none is available.
	 */
	public static function store(): ?WP_Agent_Pending_Action_Store {
		return agents_get_pending_action_store();
	}

	/**
	 * Generate a unique action identifier.
	 */
	public static function generate_id(): string {
		return 'act_' . wp_generate_uuid4();
	}

	/**
	 * Canonical principal for a WordPress user ID, or null for non-positive IDs.
	 */
	public static function user_principal( int $user_id ): ?string {
		return $user_id > 0 ? 'user:' . $user_id : null;
	}

	/**
	 * Canonical principal for a Data Machine agent ID, or null for non-positive IDs.
	 */
	public static function agent_principal( int $agent_id ): ?string {
		return $agent_id > 0 ? 'agent:' . $agent_id : null;
	}

	/**
	 * Data Machine's own metadata on a pending action: context, resolver grants, audit context.
	 *
	 * @return array<string,mixed>
	 */
	public static function metadata( WP_Agent_Pending_Action $action ): array {
		$metadata = $action->get_metadata()['datamachine'] ?? null;
		return is_array( $metadata ) ? $metadata : array();
	}

	/**
	 * Context the action was staged with (job, session, WordPress site).
	 *
	 * @return array<string,mixed>
	 */
	public static function context( WP_Agent_Pending_Action $action ): array {
		$context = self::metadata( $action )['context'] ?? null;
		return is_array( $context ) ? $context : array();
	}

	/**
	 * Stage a tool invocation for user approval.
	 *
	 * The returned value is the canonical Agents API approval_required envelope.
	 * The envelope payload carries the full canonical pending-action shape
	 * (action_id, kind, summary, preview, status, expires_at, …) plus the
	 * standardized `instruction` and `grants` slots the AI uses to confirm or
	 * reject the invocation.
	 *
	 * @param array $args {
	 *     Staging arguments.
	 *
	 *     @type string   $kind         Required. Handler dispatch key (e.g. 'socials_publish_instagram').
	 *                                  Registered via the `wp_agent_pending_action_handlers` filter.
	 *     @type string   $summary      Required. Human-readable one-liner describing what will happen.
	 *                                  Used by the AI to narrate the preview to the user.
	 *     @type array    $apply_input  Required. Input that will replay through the kind's apply callback
	 *                                  when the user accepts. Must be fully self-contained.
	 *     @type array    $preview_data Optional. Renderable preview payload (copy, images, counts, etc.).
	 *                                  Surfaced in the envelope so the AI can summarize to the user.
	 *     @type string   $action_id    Optional. Pre-generated action identifier. Useful when the caller
	 *                                  has to embed the id in the preview payload (e.g. Gutenberg diff
	 *                                  block attributes) before staging. Must be produced by
	 *                                  PendingActionHelper::generate_id(); anything else is replaced.
	 *     @type int|null $agent_id     Optional. Acting agent ID, stored as the canonical `agent:N` principal.
	 *     @type int|null $user_id      Optional. Acting user ID (defaults to current user), stored as the
	 *                                  canonical `user:N` creator principal.
	 *     @type array    $context      Optional. Free-form context (session_id, bridge_app, etc.).
	 *     @type array    $resolver_grants Optional. Explicit non-human resolver grants.
	 *     @type int      $ttl          Optional. Seconds until the action expires. Default 7 days, at least 1 hour.
	 *     @type int|string $expires_at Optional. Exact expiry as a Unix timestamp or date. Wins over `ttl`.
	 *     @type array    $metadata     Optional. Extra metadata kept with the action.
	 * }
	 * @return array Agents API approval_required envelope, or a `staged=>false`
	 *               error array when staging fails.
	 */
	public static function stage( array $args ): array {
		$kind         = isset( $args['kind'] ) ? sanitize_key( $args['kind'] ) : '';
		$summary      = isset( $args['summary'] ) ? (string) $args['summary'] : '';
		$apply_input  = isset( $args['apply_input'] ) && is_array( $args['apply_input'] ) ? $args['apply_input'] : array();
		$preview_data = isset( $args['preview_data'] ) && is_array( $args['preview_data'] ) ? $args['preview_data'] : array();
		$agent        = self::agent_principal( isset( $args['agent_id'] ) ? (int) $args['agent_id'] : 0 );
		$creator      = self::user_principal( isset( $args['user_id'] ) ? (int) $args['user_id'] : get_current_user_id() );
		$context      = isset( $args['context'] ) && is_array( $args['context'] ) ? $args['context'] : array();
		$action_id    = isset( $args['action_id'] ) ? (string) $args['action_id'] : '';
		$grants       = isset( $args['resolver_grants'] ) && is_array( $args['resolver_grants'] ) ? $args['resolver_grants'] : array();
		$metadata     = isset( $args['metadata'] ) && is_array( $args['metadata'] ) ? $args['metadata'] : array();

		if ( '' === $kind ) {
			return array(
				'staged'     => false,
				'error'      => 'PendingActionHelper::stage() requires a non-empty kind.',
				'error_code' => 'invalid_kind',
			);
		}

		if ( empty( $apply_input ) ) {
			return array(
				'staged'     => false,
				'error'      => 'PendingActionHelper::stage() requires apply_input.',
				'error_code' => 'missing_apply_input',
			);
		}

		// Accept a caller-supplied action_id only if it matches the generated
		// shape; otherwise produce a fresh one.
		if ( '' === $action_id || ! preg_match( '/^act_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $action_id ) ) {
			$action_id = self::generate_id();
		}

		$grants = array_values( array_filter( $grants, 'is_array' ) );

		if ( '' !== self::$tool ) {
			$metadata += array( 'tool' => self::$tool );
		}
		$context['wordpress']    = WordPressWorkspaceScope::metadata();
		$metadata['datamachine'] = array_merge(
			is_array( $metadata['datamachine'] ?? null ) ? $metadata['datamachine'] : array(),
			array(
				'context'         => $context,
				'resolver_grants' => $grants,
				'resolve_with'    => 'agents/resolve-pending-action',
			)
		);

		$session = WP_Agent_Ability_Dispatcher::current_session_id();
		$summary = wp_strip_all_tags( $summary );
		$now     = time();
		$expires = isset( $args['expires_at'] ) ? self::timestamp( $args['expires_at'] ) : $now + max( self::MIN_TTL, (int) ( $args['ttl'] ?? self::DEFAULT_TTL ) );

		try {
			$action = WP_Agent_Pending_Action::from_array(
				array(
					'action_id'   => $action_id,
					'kind'        => $kind,
					'summary'     => $summary,
					'preview'     => $preview_data,
					'apply_input' => $apply_input,
					'workspace'   => WordPressWorkspaceScope::current()->to_array(),
					'agent'       => $agent,
					'creator'     => $creator,
					'session_id'  => '' === $session ? null : $session,
					'metadata'    => $metadata,
					'created_at'  => gmdate( 'c', $now ),
					'expires_at'  => $expires > 0 ? gmdate( 'c', $expires ) : null,
				)
			);
		} catch ( \InvalidArgumentException $error ) {
			return array(
				'staged'     => false,
				'error'      => $error->getMessage(),
				'error_code' => 'invalid_action',
			);
		}

		$store = self::store();
		if ( null === $store || ! $store->store( $action ) ) {
			return array(
				'staged'     => false,
				'error'      => 'Failed to persist pending action.',
				'error_code' => 'store_failed',
			);
		}

		$payload = array(
			'kind'            => $kind,
			'summary'         => $summary,
			'apply_input'     => $apply_input,
			'preview_data'    => $preview_data,
			'resolver_grants' => $grants,
			'agent'           => $agent,
			'creator'         => $creator,
			'context'         => $context,
			'metadata'        => $metadata,
		);

		/**
		 * Fires when a pending action has been staged and is awaiting resolution.
		 *
		 * Hook this to notify users (email, messaging ping, etc.), log audit trails,
		 * or mirror the pending action into a visible queue.
		 *
		 * @since 0.72.0
		 *
		 * @param string $action_id Action identifier.
		 * @param array  $payload   What was staged: kind, summary, apply_input, preview_data, resolver_grants, agent, creator, context and metadata.
		 */
		do_action( 'datamachine_pending_action_staged', $action_id, $payload );

		$instruction = sprintf(
			'This action is staged for human approval and has not been applied. Report the preview and stop; do not retry the action. %sA human resolves it through the agents/resolve-pending-action ability (REST /wp-abilities/v1 or wp datamachine pending-actions accept|reject) with action_id "%s".',
			'' === $session ? '' : 'The request belongs to this conversation, and chats that support approvals show it here, so mention the way below only to someone who can\'t see it. ',
			$action_id
		);

		$envelope_metadata = array(
			'adapter'     => 'data-machine',
			'datamachine' => array(
				'kind'         => $kind,
				'resolve_with' => 'agents/resolve-pending-action',
			),
		);

		$envelope = $action->to_approval_envelope( $instruction, $grants, $envelope_metadata );

		// Surface staged + action_id at the top level so internal callers
		// (content abilities, ToolExecutor, bundle/memory pending actions)
		// can detect success and reference the new pending action without
		// digging into the envelope payload. Everything else — kind, summary,
		// preview, status, instruction, grants, timestamps — lives inside the
		// canonical Agents API envelope payload (envelope.payload).
		return array_merge(
			$envelope,
			array(
				'staged'    => true,
				'action_id' => $action_id,
			)
		);
	}

	/**
	 * Read an expiry given as a Unix timestamp or a date. 0 means it never expires.
	 *
	 * @param mixed $value Expiry.
	 */
	private static function timestamp( mixed $value ): int {
		if ( is_numeric( $value ) ) {
			return (int) $value;
		}

		return is_string( $value ) ? (int) strtotime( $value ) : 0;
	}
}
