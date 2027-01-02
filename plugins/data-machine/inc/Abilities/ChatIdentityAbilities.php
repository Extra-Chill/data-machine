<?php
/**
 * Chat Identity Abilities
 *
 * Admin-only abilities that link, unlink and list platform-scoped chat identities
 * on WordPress users, and resolve a chat actor to a WordPress person for an agent
 * (`datamachine/resolve-chat-person`), and run a registered ability as that agent
 * for the actor (`datamachine/run-chat-agent-ability`).
 *
 * Platform names are data: nothing here knows or enumerates specific platforms.
 *
 * @package DataMachine\Abilities
 */

namespace DataMachine\Abilities;

use DataMachine\Core\Agents\ChatIdentityLinks;
use DataMachine\Core\Agents\ChatPersonResolver;

defined( 'ABSPATH' ) || exit;

class ChatIdentityAbilities {

	/**
	 * Abilities that `datamachine/run-chat-agent-ability` never runs: itself and
	 * the ones that decide who a chat actor is.
	 */
	private const NOT_RUNNABLE_FROM_CHAT = array(
		'datamachine/run-chat-agent-ability',
		'datamachine/resolve-chat-person',
		'datamachine/link-chat-identity',
		'datamachine/unlink-chat-identity',
		'datamachine/list-chat-identities',
	);

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbilities();
		self::$registered = true;
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			$this->registerLink();
			$this->registerUnlink();
			$this->registerList();
			$this->registerResolve();
			$this->registerRunAgentAbility();
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	private function registerLink(): void {
		wp_register_ability(
			'datamachine/link-chat-identity',
			array(
				'label'               => __( 'Link Chat Identity', 'data-machine' ),
				'description'         => __( 'Link a platform-scoped external chat actor ID to a WordPress user.', 'data-machine' ),
				'category'            => AbilityCategories::AGENT,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'user_id', 'platform', 'actor_id' ),
					'properties' => self::linkProperties(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array( 'success' => array( 'type' => 'boolean' ) ) + self::linkProperties(),
				),
				'execute_callback'    => array( self::class, 'link' ),
				'permission_callback' => array( self::class, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'         => false,
					'datamachine_internal' => true,
				),
			)
		);
	}

	private function registerUnlink(): void {
		wp_register_ability(
			'datamachine/unlink-chat-identity',
			array(
				'label'               => __( 'Unlink Chat Identity', 'data-machine' ),
				'description'         => __( 'Remove a WordPress user\'s chat identity links for a platform: one actor when actor_id is given, otherwise all of them.', 'data-machine' ),
				'category'            => AbilityCategories::AGENT,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'user_id', 'platform' ),
					'properties' => array(
						'user_id'  => array( 'type' => 'integer' ),
						'platform' => array( 'type' => 'string' ),
						'actor_id' => array(
							'type'        => 'string',
							'description' => 'Optional actor ID to unlink. Omit to remove every link the user holds on the platform.',
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'removed' => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( self::class, 'unlink' ),
				'permission_callback' => array( self::class, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'         => false,
					'datamachine_internal' => true,
				),
			)
		);
	}

	private function registerList(): void {
		wp_register_ability(
			'datamachine/list-chat-identities',
			array(
				'label'               => __( 'List Chat Identities', 'data-machine' ),
				'description'         => __( 'List linked chat identities, optionally filtered by user or platform.', 'data-machine' ),
				'category'            => AbilityCategories::AGENT,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'user_id'  => array( 'type' => 'integer' ),
						'platform' => array( 'type' => 'string' ),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'    => array( 'type' => 'boolean' ),
						'identities' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => self::linkProperties(),
							),
						),
					),
				),
				'execute_callback'    => array( self::class, 'listLinks' ),
				'permission_callback' => array( self::class, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'         => false,
					'datamachine_internal' => true,
					'annotations'          => array( 'readonly' => true ),
				),
			)
		);
	}

	private function registerResolve(): void {
		wp_register_ability(
			'datamachine/resolve-chat-person',
			array(
				'label'               => __( 'Resolve Chat Person', 'data-machine' ),
				'description'         => __( 'Resolve a chat actor to a WordPress user for an agent: access decision, role (admin|operator|viewer) and memory sections. Fails closed for unlinked or unauthorized actors. A non-turn event with no actor returns agent-layer memory only, without admitting anyone.', 'data-machine' ),
				'category'            => AbilityCategories::AGENT,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug', 'platform' ),
					'properties' => array(
						'agent_slug' => array( 'type' => 'string' ),
						'platform'   => array( 'type' => 'string' ),
						'actor_id'   => array(
							'type'        => 'string',
							'description' => 'External actor ID on the platform. Omit or leave empty when the event has no speaker: a non-turn event then returns agent-layer memory with allowed false and reason no_actor; a turn event is denied.',
						),
						'event'      => array(
							'type'        => 'string',
							'description' => 'Event name. The turn event returns personal memory for the speaker; any other event returns agent memory.',
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'allowed'  => array( 'type' => 'boolean' ),
						'user_id'  => array( 'type' => 'integer' ),
						'role'     => array(
							'type'        => 'string',
							'description' => 'admin, operator or viewer; empty string when not allowed.',
						),
						'sections' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'name'            => array( 'type' => 'string' ),
									'layer'           => array( 'type' => 'string' ),
									'priority'        => array( 'type' => 'integer' ),
									'content'         => array( 'type' => 'string' ),
									'convention_path' => array(
										'type'        => 'string',
										'description' => 'Path relative to the WordPress root where a convention copy of this file is materialized (e.g. AGENTS.md). Present only when the memory file registry declares one.',
									),
								),
							),
						),
						'reason'   => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( self::class, 'resolve' ),
				'permission_callback' => array( self::class, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'         => false,
					'datamachine_internal' => true,
					'annotations'          => array( 'readonly' => true ),
				),
			)
		);
	}

	/**
	 * No output schema: the result belongs to the ability that ran.
	 */
	private function registerRunAgentAbility(): void {
		wp_register_ability(
			'datamachine/run-chat-agent-ability',
			array(
				'label'               => __( 'Run Chat Agent Ability', 'data-machine' ),
				'description'         => __( 'Run a registered ability as an agent, on behalf of a linked chat actor with operator or admin access to that agent. Returns the result or error of the ability unchanged.', 'data-machine' ),
				'category'            => AbilityCategories::AGENT,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug', 'platform', 'actor_id', 'ability' ),
					'properties' => array(
						'agent_slug' => array( 'type' => 'string' ),
						'platform'   => array( 'type' => 'string' ),
						'actor_id'   => array(
							'type'        => 'string',
							'description' => 'External actor ID on the platform of the person the agent is working for.',
						),
						'ability'    => array(
							'type'        => 'string',
							'description' => 'Name of the registered ability to run. This ability, resolve-chat-person and the chat identity link abilities are refused.',
						),
						'input'      => array(
							'description' => 'Input for that ability, validated by its own schema. Omit when it takes none.',
							'anyOf'       => array(
								array( 'type' => 'object' ),
								array( 'type' => 'array' ),
								array( 'type' => 'string' ),
								array( 'type' => 'number' ),
								array( 'type' => 'boolean' ),
								array( 'type' => 'null' ),
							),
						),
					),
				),
				'execute_callback'    => array( self::class, 'runAgentAbility' ),
				'permission_callback' => array( self::class, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'         => false,
					'datamachine_internal' => true,
				),
			)
		);
	}

	/**
	 * Admin-only. The chat bridge calls these as a host operator.
	 *
	 * WP-CLI is treated as the host operator, matching PermissionHelper.
	 */
	/**
	 * Schema properties shared by every chat identity link record.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function linkProperties(): array {
		return array(
			'user_id'  => array( 'type' => 'integer' ),
			'platform' => array( 'type' => 'string' ),
			'actor_id' => array( 'type' => 'string' ),
		);
	}

	public static function checkPermission(): bool {
		// Links say which of the network's users a chat account is, and act as that user.
		if ( current_user_can( 'manage_options' ) && ! PermissionHelper::is_limited_to_site() ) {
			return true;
		}

		return defined( 'WP_CLI' ) && WP_CLI;
	}

	public static function link( array $input ): array|\WP_Error {
		$result = ChatIdentityLinks::link(
			(int) ( $input['user_id'] ?? 0 ),
			(string) ( $input['platform'] ?? '' ),
			(string) ( $input['actor_id'] ?? '' )
		);

		return is_wp_error( $result ) ? $result : array_merge( array( 'success' => true ), $result );
	}

	public static function unlink( array $input ): array {
		return array(
			'success' => true,
			'removed' => ChatIdentityLinks::unlink(
				(int) ( $input['user_id'] ?? 0 ),
				(string) ( $input['platform'] ?? '' ),
				(string) ( $input['actor_id'] ?? '' )
			),
		);
	}

	public static function listLinks( array $input ): array {
		return array(
			'success'    => true,
			'identities' => ChatIdentityLinks::list_links( (int) ( $input['user_id'] ?? 0 ), (string) ( $input['platform'] ?? '' ) ),
		);
	}

	public static function resolve( array $input ): array|\WP_Error {
		return ( new ChatPersonResolver() )->resolve(
			(string) ( $input['agent_slug'] ?? '' ),
			(string) ( $input['platform'] ?? '' ),
			(string) ( $input['actor_id'] ?? '' ),
			(string) ( $input['event'] ?? '' )
		);
	}

	/**
	 * Run a registered ability in an agent's context for a chat actor.
	 *
	 * The actor is resolved here again, so a caller cannot pass in a role. The
	 * ability then runs through the Abilities API, which applies its own
	 * permission check and input validation.
	 *
	 * @param array $input Ability input.
	 * @return mixed|\WP_Error The ability's own result or error, or a refusal.
	 */
	public static function runAgentAbility( array $input ): mixed {
		$name = (string) ( $input['ability'] ?? '' );
		if ( in_array( $name, self::NOT_RUNNABLE_FROM_CHAT, true ) ) {
			return new \WP_Error(
				'ability_not_runnable_from_chat',
				sprintf( 'Ability "%s" cannot be run on behalf of a chat actor.', $name ),
				array( 'status' => 403 )
			);
		}

		$access = ( new ChatPersonResolver() )->resolve_access(
			(string) ( $input['agent_slug'] ?? '' ),
			(string) ( $input['platform'] ?? '' ),
			(string) ( $input['actor_id'] ?? '' )
		);
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$identity = $access['identity'];
		if ( null === $identity ) {
			return new \WP_Error(
				$access['reason'],
				'The chat actor has no access to this agent.',
				array( 'status' => 'agent_not_found' === $access['reason'] ? 404 : 403 )
			);
		}

		$minimum_role = \WP_Agent_Access_Grant::ROLE_OPERATOR;
		$may_operate  = in_array( $access['role'], array( $minimum_role, \WP_Agent_Access_Grant::ROLE_ADMIN ), true );

		// The filter may withhold operator access here, but not raise a viewer to it.
		/** This filter is documented in inc/Abilities/PermissionHelper.php */
		if ( ! $may_operate || ! apply_filters( 'datamachine_can_access_agent', true, $identity->agent_id, $access['user_id'], $minimum_role ) ) {
			return new \WP_Error(
				'operator_access_required',
				'Running an ability as this agent requires operator or admin access to it.',
				array( 'status' => 403 )
			);
		}

		$ability = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		if ( null === $ability ) {
			return new \WP_Error(
				'ability_not_found',
				sprintf( 'Ability "%s" is not registered.', $name ),
				array( 'status' => 404 )
			);
		}

		// An ability without an input schema accepts only null, but a JSON bridge sends {}.
		$ability_input = $input['input'] ?? null;
		if ( array() === $ability_input && array() === $ability->get_input_schema() ) {
			$ability_input = null;
		}

		return PermissionHelper::run_as_agent_context(
			$identity->agent_id,
			$identity->owner_id,
			static fn() => $ability->execute( $ability_input )
		);
	}
}
