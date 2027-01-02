<?php
/**
 * Lets people set approval modes for themselves or for an agent they manage.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Approvals;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Message;

use function AgentsAPI\AI\Auth\agents_access_admin_permission;

defined( 'ABSPATH' ) || exit;

const AGENTS_APPROVAL_MODE_ASK     = 'ask';
const AGENTS_APPROVAL_MODE_APPROVE = 'approve';
const AGENTS_APPROVAL_MODE_OPTION  = 'agents_api_approval_modes';

const AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX = 'agents_api_agent_approval_mode_';
const AGENTS_AGENT_APPROVAL_MODE_RULE_LIMIT    = 500;

const AGENTS_GET_APPROVAL_MODE_ABILITY = 'agents/get-approval-mode';
const AGENTS_SET_APPROVAL_MODE_ABILITY = 'agents/set-approval-mode';

/**
 * The effective saved mode for a person on this site.
 *
 * @param int    $user_id Person.
 * @param string $agent   Agent, as pending actions name it.
 * @param string $tool    Tool, or '' when no tool is named.
 * @return string `ask` or `approve`.
 */
function agents_get_approval_mode( int $user_id, string $agent = '', string $tool = '' ): string {
	return agents_get_approval_mode_with_source( $user_id, $agent, $tool )['mode'];
}

/**
 * Resolve matching personal choices and agent rules. A personal ask always wins.
 *
 * @param int    $user_id Person.
 * @param string $agent   Agent, as pending actions name it.
 * @param string $tool    Tool, or '' when no tool is named.
 * @return array{mode:string,source:string}
 */
function agents_get_approval_mode_with_source( int $user_id, string $agent, string $tool = '' ): array {
	$exists   = $user_id > 0 && false !== get_userdata( $user_id );
	$modes    = $exists ? get_user_option( AGENTS_APPROVAL_MODE_OPTION, $user_id ) : false;
	$tools    = '' === $tool ? array( '' ) : array( $tool, '' );
	$personal = array();
	foreach ( array_unique( array( $agent, '' ) ) as $slug ) {
		$saved     = is_array( $modes ) ? ( $modes[ $slug ] ?? array() ) : array();
		$personal += is_array( $saved ) ? $saved : array( '' => $saved );
	}
	foreach ( $tools as $key ) {
		if ( isset( $personal[ $key ] ) && AGENTS_APPROVAL_MODE_APPROVE !== $personal[ $key ] ) {
			return array(
				'mode'   => AGENTS_APPROVAL_MODE_ASK,
				'source' => 'person',
			);
		}
	}

	$managed = array();
	foreach ( agents_get_agent_approval_rules( $agent ) as $rule ) {
		$person = $rule['person'] ?? 0;
		$key    = $rule['tool'] ?? '';
		if ( ( 0 === $person || ( $exists && $user_id === $person ) ) && in_array( $key, $tools, true ) ) {
			$managed[ $person ][ $key ] = $rule['mode'];
		}
	}
	foreach ( $tools as $key ) {
		// A personal approve sits at the same level as a named person's rule. Ask wins a tie.
		$mode = $user_id > 0 ? ( $managed[ $user_id ][ $key ] ?? null ) : null;
		if ( AGENTS_APPROVAL_MODE_ASK !== $mode && AGENTS_APPROVAL_MODE_APPROVE === ( $personal[ $key ] ?? null ) ) {
			return array(
				'mode'   => AGENTS_APPROVAL_MODE_APPROVE,
				'source' => 'person',
			);
		}
		$mode ??= $managed[0][ $key ] ?? null;
		if ( null !== $mode ) {
			return array(
				'mode'   => $mode,
				'source' => 'agent',
			);
		}
	}

	return array(
		'mode'   => AGENTS_APPROVAL_MODE_ASK,
		'source' => 'default',
	);
}

/**
 * Read the agent's stored rules, including a scalar mode saved by earlier releases.
 *
 * @param string $agent Agent slug.
 * @return list<array{person?:int,tool?:string,mode:string}>
 */
function agents_get_agent_approval_rules( string $agent ): array {
	$slug  = sanitize_title( $agent );
	$saved = '' === $slug ? false : get_option( AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX . $slug );
	$modes = array( AGENTS_APPROVAL_MODE_ASK, AGENTS_APPROVAL_MODE_APPROVE );
	if ( ! is_array( $saved ) ) {
		return in_array( $saved, $modes, true ) ? array( array( 'mode' => $saved ) ) : array();
	}

	$rules = array();
	foreach ( $saved as $rule ) {
		if ( ! is_array( $rule ) || ! in_array( $rule['mode'] ?? null, $modes, true ) ) {
			continue;
		}
		$person = $rule['person'] ?? 0;
		$tool   = $rule['tool'] ?? '';
		if ( ! is_int( $person ) || $person < 0 || ! is_string( $tool ) ) {
			continue;
		}
		$rules[] = ( $person > 0 ? array( 'person' => $person ) : array() )
			+ ( '' !== $tool ? array( 'tool' => $tool ) : array() )
			+ array( 'mode' => $rule['mode'] );
	}
	return $rules;
}

/**
 * Read the agent's everyone/everything mode, or null if none is saved.
 *
 * @param string $agent Agent slug.
 */
function agents_get_agent_approval_mode( string $agent ): ?string {
	foreach ( agents_get_agent_approval_rules( $agent ) as $rule ) {
		if ( ! isset( $rule['person'] ) && ! isset( $rule['tool'] ) ) {
			return $rule['mode'];
		}
	}
	return null;
}

/**
 * Remove a deleted account's agent rules on the current site.
 *
 * @param int $user_id Deleted user ID.
 */
function agents_delete_user_approval_rules( int $user_id ): void {
	/** @var \wpdb $wpdb WordPress database. */
	global $wpdb;
	// Include hosts' saved agents that aren't registered during this request.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerate non-autoloaded approval options only on deletion.
	$options = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX ) . '%' ) );
	foreach ( $options as $option ) {
		if ( ! is_string( $option ) ) {
			continue;
		}
		$rules = agents_get_agent_approval_rules( substr( $option, strlen( AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX ) ) );
		$keep  = array_values( array_filter( $rules, static fn( array $rule ): bool => ( $rule['person'] ?? 0 ) !== $user_id ) );
		if ( $keep !== $rules ) {
			if ( array() === $keep ) {
				delete_option( $option );
			} else {
				update_option( $option, $keep, false );
			}
		}
	}
}

add_action(
	'deleted_user',
	static function ( int $user_id ): void {
		if ( ! is_multisite() ) {
			agents_delete_user_approval_rules( $user_id );
			return;
		}
		foreach ( get_sites( array(
			'fields' => 'ids',
			'number' => 0,
		) ) as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				agents_delete_user_approval_rules( $user_id );
			} finally {
				restore_current_blog();
			}
		}
	}
);

add_action(
	'wp_agent_deleted',
	static function ( string $slug ): void {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return;
		}
		delete_option( AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX . $slug );
		/** @var \wpdb $wpdb WordPress database. */
		global $wpdb;
		$key = $wpdb->get_blog_prefix() . AGENTS_APPROVAL_MODE_OPTION;
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Include personal choices of former site members on deletion.
		$users = get_users( array(
			'blog_id'  => 0,
			'fields'   => 'ID',
			'meta_key' => $key,
		) );
		foreach ( $users as $user_id ) {
			if ( ! is_numeric( $user_id ) ) {
				continue;
			}
			$modes = get_user_meta( (int) $user_id, $key, true );
			if ( is_array( $modes ) && array_key_exists( $slug, $modes ) ) {
				unset( $modes[ $slug ] );
				update_user_option( (int) $user_id, AGENTS_APPROVAL_MODE_OPTION, $modes );
			}
		}
	}
);

/**
 * Save a person's mode on this site. Call it only for a choice that person made.
 *
 * @param int         $user_id Person.
 * @param string|null $mode    `ask`, `approve`, or null to forget the choice.
 * @param string      $agent   Agent, as pending actions name it, or '' for all agents.
 * @param string      $tool    Tool, or '' for everything.
 */
function agents_set_approval_mode( int $user_id, ?string $mode, string $agent = '', string $tool = '' ): void {
	$modes = get_user_option( AGENTS_APPROVAL_MODE_OPTION, $user_id );
	$modes = is_array( $modes ) ? $modes : array();
	$saved = $modes[ $agent ] ?? array();
	$saved = is_array( $saved ) ? $saved : array( '' => $saved );
	unset( $saved[ $tool ], $modes[ $agent ] );
	if ( null !== $mode ) {
		$saved[ $tool ] = AGENTS_APPROVAL_MODE_APPROVE === $mode ? AGENTS_APPROVAL_MODE_APPROVE : AGENTS_APPROVAL_MODE_ASK;
	}
	if ( array() !== $saved ) {
		$modes[ $agent ] = array( '' ) === array_keys( $saved ) ? $saved[''] : $saved;
	}
	update_user_option( $user_id, AGENTS_APPROVAL_MODE_OPTION, $modes );
}

/**
 * Approve an action just saved in the built-in store, when the person it was raised for has that on.
 *
 * It goes through the built-in resolver as that person, so their permissions, the action's handler
 * and the audit trail apply as if they had accepted it.
 *
 * @param WP_Agent_Pending_Action           $action    Saved action.
 * @param WP_Agent_Execution_Principal|null $principal Who the agent is answering. Defaults to the running ability call's;
 *                                                     pass it when raising an action outside one.
 * @return array{result:mixed}|null What applying it returned, which can be a WP_Error. Null when
 *                                  the action is still waiting for a decision.
 */
function agents_maybe_approve_pending_action( WP_Agent_Pending_Action $action, ?WP_Agent_Execution_Principal $principal = null ): ?array {
	$store    = agents_get_pending_action_store();
	$resolver = agents_get_pending_action_resolver();
	$record   = $store instanceof WP_Agent_Table_Pending_Action_Store ? $store->find( $action->get_action_id() ) : null;
	if ( null === $record || ! $resolver instanceof WP_Agent_Default_Pending_Action_Resolver ) {
		return null;
	}
	$person = get_current_user_id();
	if ( $person <= 0 || $record['user_id'] !== $person ) {
		return null;
	}
	// Someone else can be talking to an agent that runs as this person, such as through a connector.
	$principal ??= WP_Agent_Ability_Dispatcher::current_model_principal();
	if ( null !== $principal && ( $principal->is_autonomous_execution() || ( null !== $principal->actor_type && ( 'user' !== $principal->actor_type || (string) $person !== $principal->actor_key ) ) ) ) {
		return null;
	}

	$action   = $record['action'];
	$metadata = $action->get_metadata();
	$tool     = array_key_exists( 'tool', $metadata ) ? $metadata['tool'] : ( '' !== $record['ability_name'] ? $record['ability_name'] : $action->get_kind() );
	if ( ! is_string( $tool ) || '' === $tool ) {
		return null;
	}
	/**
	 * Filters whether an action always waits for a person, whatever their approval mode.
	 *
	 * @param bool                    $always_ask Whether the action's metadata has `always_ask` set to true.
	 * @param WP_Agent_Pending_Action $action     Action.
	 */
	if ( false !== apply_filters( 'agents_api_pending_action_always_ask', true === ( $action->get_metadata()['always_ask'] ?? null ), $action ) ) {
		return null;
	}
	/**
	 * Filters whether to ask a person about an action or approve it for them.
	 *
	 * For hosts with their own setting, such as one per conversation or per kind of action. Return
	 * only a choice the person made, never one from a model or from ability input.
	 *
	 * @param string                  $mode   Effective saved mode, `ask` or `approve`. Only `approve` approves.
	 * @param WP_Agent_Pending_Action $action Action.
	 * @param int                     $person Person the action was raised for, who is the current user.
	 * @param string                  $tool   Tool the action is for. A host that looks up the mode itself has to pass it on.
	 */
	if ( AGENTS_APPROVAL_MODE_APPROVE !== apply_filters( 'agents_api_approval_mode', agents_get_approval_mode( $person, (string) $action->get_agent(), $tool ), $action, $person, $tool ) ) {
		return null;
	}

	$result = $resolver->resolve_pending_action( $action->get_action_id(), WP_Agent_Approval_Decision::accepted(), WP_Agent_Resolution_Actor::automatic( $person ) );
	// Refused, for example because this person may not run it. Someone else may still decide.
	$waiting = is_wp_error( $result ) && WP_Agent_Pending_Action_Status::PENDING === ( $store->find( $action->get_action_id() ) ?? $record )['action']->get_status();

	return $waiting ? null : array( 'result' => $result );
}

/**
 * Validate the agent for an agent-scoped approval mode.
 *
 * @param array<string,mixed> $input Ability input.
 * @return string|\WP_Error
 */
function agents_approval_mode_agent_input( array $input ) {
	$agent = sanitize_title( agents_pending_action_string_input( $input, 'agent' ) );
	if ( '' === $agent ) {
		return new \WP_Error( 'agents_approval_mode_invalid_agent', 'agent must be a non-empty string.' );
	}
	if ( ! \WP_Agents_Registry::get_instance()?->is_registered( $agent ) ) {
		return new \WP_Error( 'agents_approval_mode_unknown_agent', sprintf( 'Agent "%s" is not registered.', $agent ) );
	}

	return $agent;
}

/**
 * Ability callback: read the person's effective mode or the agent's own mode.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{mode:string,source?:string,rules?:list<array{person?:int,tool?:string,mode:string}>}|\WP_Error
 */
function agents_get_approval_mode_ability( array $input = array() ) {
	if ( 'agent' === ( $input['scope'] ?? 'person' ) ) {
		$agent = agents_approval_mode_agent_input( $input );
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}
		$users = array();
		$rules = array();
		foreach ( agents_get_agent_approval_rules( $agent ) as $rule ) {
			if ( isset( $rule['person'] ) ) {
				$users[ $rule['person'] ] ??= false !== get_userdata( $rule['person'] );
				if ( ! $users[ $rule['person'] ] ) {
					continue;
				}
			}
			$rules[] = $rule;
		}
		return array(
			'mode'  => agents_get_agent_approval_mode( $agent ) ?? AGENTS_APPROVAL_MODE_ASK,
			'rules' => $rules,
		);
	}

	$tool = $input['tool'] ?? '';
	if ( ! is_string( $tool ) ) {
		return new \WP_Error( 'agents_approval_mode_invalid_tool', 'tool must be a string.' );
	}
	return agents_get_approval_mode_with_source( get_current_user_id(), agents_pending_action_string_input( $input, 'agent' ), $tool );
}

/**
 * Ability callback: save a mode for the person or for the agent.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{mode:string}|\WP_Error
 */
function agents_set_approval_mode_ability( array $input ) {
	$choice = $input['mode'] ?? null;
	$mode   = 'default' === $choice ? null : ( AGENTS_APPROVAL_MODE_APPROVE === $choice ? AGENTS_APPROVAL_MODE_APPROVE : AGENTS_APPROVAL_MODE_ASK );
	$tool   = $input['tool'] ?? '';
	$person = $input['person'] ?? 0;
	if ( ! is_string( $tool ) ) {
		return new \WP_Error( 'agents_approval_mode_invalid_tool', 'tool must be a string.' );
	}
	if ( 'agent' === ( $input['scope'] ?? 'person' ) ) {
		$agent = agents_approval_mode_agent_input( $input );
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}
		if ( array_key_exists( 'person', $input ) && ( ! is_int( $person ) || $person <= 0 || false === get_userdata( $person ) ) ) {
			return new \WP_Error( 'agents_approval_mode_invalid_person', 'person must be the ID of an existing user.' );
		}
		$rules = array_values( array_filter( agents_get_agent_approval_rules( $agent ), static fn( array $rule ): bool => ( $rule['person'] ?? 0 ) !== $person || ( $rule['tool'] ?? '' ) !== $tool ) );
		if ( null !== $mode ) {
			if ( count( $rules ) >= AGENTS_AGENT_APPROVAL_MODE_RULE_LIMIT ) {
				return new \WP_Error( 'agents_approval_mode_rule_limit', 'An agent can have at most 500 approval rules. Remove a rule before adding another.' );
			}
			$rules[] = ( $person > 0 ? array( 'person' => $person ) : array() )
				+ ( '' !== $tool ? array( 'tool' => $tool ) : array() )
				+ array( 'mode' => $mode );
		}
		$option = AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX . $agent;
		$saved  = array() === $rules ? delete_option( $option ) : update_option( $option, $rules, false );
		if ( ! $saved && agents_get_agent_approval_rules( $agent ) !== $rules ) {
			return new \WP_Error( 'agents_approval_mode_not_saved', 'The agent approval rule could not be saved.' );
		}
		return array( 'mode' => $mode ?? agents_get_agent_approval_mode( $agent ) ?? AGENTS_APPROVAL_MODE_ASK );
	}

	if ( array_key_exists( 'person', $input ) ) {
		return new \WP_Error( 'agents_approval_mode_invalid_person', 'person can only be named in agent scope.' );
	}
	$agent = agents_pending_action_string_input( $input, 'agent' );
	agents_set_approval_mode( get_current_user_id(), $mode, $agent, $tool );
	return array( 'mode' => agents_get_approval_mode( get_current_user_id(), $agent, $tool ) );
}

/**
 * Settle a tool or ability result that asks for approval, when the person has that approved for them.
 *
 * Covers plugins that save an action themselves and return its `approval_required` envelope.
 * `WP_Agent_Ability_Dispatcher::dispatch_for_model()` does this already; a runtime that runs tools
 * another way calls it on each result.
 *
 * @param mixed                             $result    Result.
 * @param WP_Agent_Execution_Principal|null $principal See `agents_maybe_approve_pending_action()`.
 * @return mixed What applying the action returned, which can be a WP_Error, or `$result` unchanged.
 */
function agents_maybe_approve_result( $result, ?WP_Agent_Execution_Principal $principal = null ) {
	$payload = is_array( $result ) && WP_Agent_Message::TYPE_APPROVAL_REQUIRED === ( $result['type'] ?? null ) ? ( $result['payload'] ?? null ) : null;
	$id      = is_array( $payload ) ? ( $payload['action_id'] ?? null ) : null;
	$action  = is_string( $id ) ? agents_get_pending_action_store()?->get( $id ) : null;
	$settled = null === $action ? null : agents_maybe_approve_pending_action( $action, $principal );

	return null === $settled ? $result : $settled['result'];
}

add_action(
	'wp_abilities_api_init',
	static function (): void {
		$agent                               = array(
			'type'        => 'string',
			'description' => 'Agent, as pending actions name it. Required for agent scope. Omit for a personal choice for all agents.',
			'default'     => '',
		);
		$mode                                = array(
			'type'        => 'string',
			'enum'        => array( AGENTS_APPROVAL_MODE_ASK, AGENTS_APPROVAL_MODE_APPROVE ),
			'description' => 'Ask about each action, or approve them automatically.',
		);
		$write_mode                          = array(
			'type'        => 'string',
			'enum'        => array( AGENTS_APPROVAL_MODE_ASK, AGENTS_APPROVAL_MODE_APPROVE, 'default' ),
			'description' => 'Ask, approve automatically, or remove the selected setting with default.',
		);
		$person                              = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => 'For agent scope only. Omit to set the mode for everyone.',
		);
		$tool                                = array(
			'type'        => 'string',
			'description' => 'Exact tool name. Omit to select the mode for everything.',
		);
		$scope                               = array(
			'type'        => 'string',
			'enum'        => array( 'person', 'agent' ),
			'description' => 'Choose a personal mode or manage approval rules for the named agent.',
			'default'     => 'person',
		);
		$output                              = array(
			'type'       => 'object',
			'required'   => array( 'mode' ),
			'properties' => array( 'mode' => $mode ),
		);
		$read_output                         = $output;
		$read_output['properties']['source'] = array(
			'type'        => 'string',
			'enum'        => array( 'person', 'agent', 'default' ),
			'description' => 'Where the effective mode came from, returned for person scope.',
		);
		$read_output['properties']['rules']  = array(
			'type'        => 'array',
			'description' => 'Saved approval rules, returned for agent scope.',
			'items'       => array(
				'type'       => 'object',
				'required'   => array( 'mode' ),
				'properties' => array(
					'person' => $person,
					'tool'   => $tool,
					'mode'   => $mode,
				),
			),
		);
		$permission                          = static fn( ?array $input = null ): bool => null === WP_Agent_Ability_Dispatcher::current_model_call()
			&& null !== agents_pending_action_execution_principal()
			&& agents_pending_action_viewer()['person'] > 0
			&& ( 'agent' !== ( $input['scope'] ?? 'person' ) || agents_access_admin_permission( array( 'agent' => $input['agent'] ?? '' ) ) );

		if ( ! wp_has_ability( AGENTS_GET_APPROVAL_MODE_ABILITY ) ) {
			wp_register_ability(
				AGENTS_GET_APPROVAL_MODE_ABILITY,
				array(
					'label'               => 'Get Approval Mode',
					'description'         => 'Read the effective approval mode for the signed-in person or the rules set for an agent. Agents cannot read this.',
					'category'            => 'agents-api',
					'input_schema'        => array(
						'type'       => 'object',
						'default'    => array(),
						'properties' => array(
							'agent' => $agent,
							'scope' => $scope,
							'tool'  => $tool,
						),
					),
					'output_schema'       => $read_output,
					'execute_callback'    => __NAMESPACE__ . '\\agents_get_approval_mode_ability',
					'permission_callback' => $permission,
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		}
		if ( ! wp_has_ability( AGENTS_SET_APPROVAL_MODE_ABILITY ) ) {
			wp_register_ability(
				AGENTS_SET_APPROVAL_MODE_ABILITY,
				array(
					'label'               => 'Set Approval Mode',
					'description'         => 'Choose an approval mode for the signed-in person or manage approval rules for an agent. Agents cannot change this.',
					'category'            => 'agents-api',
					'input_schema'        => array(
						'type'                 => 'object',
						'required'             => array( 'mode' ),
						'additionalProperties' => false,
						'properties'           => array(
							'mode'   => $write_mode,
							'agent'  => $agent,
							'scope'  => $scope,
							'person' => $person,
							'tool'   => $tool,
						),
					),
					'output_schema'       => $output,
					'execute_callback'    => __NAMESPACE__ . '\\agents_set_approval_mode_ability',
					'permission_callback' => $permission,
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		}
	}
);
