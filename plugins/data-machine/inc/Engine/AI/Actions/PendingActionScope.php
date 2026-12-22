<?php
/**
 * Pending-action caller scoping helpers.
 *
 * @package DataMachine\Engine\AI\Actions
 */

namespace DataMachine\Engine\AI\Actions;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Workspace\WordPressWorkspaceScope;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the default pending-action visibility boundary for non-operator callers.
 */
final class PendingActionScope {

	/**
	 * Scope the canonical pending-action read abilities to their caller.
	 *
	 * Direct PHP callers of the Agents API functions apply their own scope.
	 *
	 * @param mixed  $args         Ability registration arguments.
	 * @param string $ability_name Ability slug.
	 * @return mixed Registration arguments.
	 */
	public static function scope_canonical_ability( $args, string $ability_name ) {
		if ( ! is_array( $args ) || ! is_callable( $args['execute_callback'] ?? null ) ) {
			return $args;
		}

		$callback = $args['execute_callback'];
		if ( in_array( $ability_name, array( 'agents/list-pending-actions', 'agents/summary-pending-actions' ), true ) ) {
			$args['execute_callback'] = static function ( $input = array() ) use ( $callback ) {
				$input   = is_array( $input ) ? $input : array();
				$filters = is_array( $input['filters'] ?? null ) ? $input['filters'] : array();
				$filters = self::filters( self::with_default_reach( $filters ) );
				if ( is_wp_error( $filters ) ) {
					return $filters;
				}

				return $callback( array( 'filters' => $filters ) + $input );
			};
		} elseif ( 'agents/get-pending-action' === $ability_name ) {
			$args['execute_callback'] = static function ( $input = array() ) use ( $callback ) {
				$input  = is_array( $input ) ? $input : array();
				$result = $callback( $input );
				$action = is_array( $result ) ? ( $result['action'] ?? null ) : null;
				if ( is_array( $action ) && ! self::can_access_payload( self::action_array_to_payload( $action ), self::with_default_reach( $input ) ) ) {
					return array( 'action' => null );
				}

				return $result;
			};
		}

		return $args;
	}

	/**
	 * Managers read across owners by default through the canonical abilities.
	 *
	 * @param array<string,mixed> $input Caller filters or input.
	 * @return array<string,mixed>
	 */
	private static function with_default_reach( array $input ): array {
		return self::operator_wide_allowed() ? array( 'operator_wide' => true ) + $input : $input;
	}

	/**
	 * Return scoped filters for list/summary inspection.
	 *
	 * @param array<string,mixed> $filters Normalized query filters.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function filters( array $filters ) {
		if ( self::operator_wide_requested( $filters ) ) {
			return self::operator_wide_allowed() ? self::without_operator_flags( $filters ) : self::operator_wide_error();
		}

		return self::apply_scope_to_filters( self::without_operator_flags( $filters ), self::current_scope( $filters ) );
	}

	/**
	 * Check whether the current caller may inspect or resolve a payload.
	 *
	 * @param array<string,mixed> $payload              Stored pending-action payload.
	 * @param array<string,mixed> $input                Caller input/context.
	 * @param bool                $delegated_resolution Whether a verified grant authorizes acting for the creator.
	 */
	public static function can_access_payload( array $payload, array $input = array(), bool $delegated_resolution = false ): bool {
		if ( self::operator_wide_requested( $input ) ) {
			return self::operator_wide_allowed();
		}

		$scope = self::current_scope( $input );
		if ( ! self::workspace_matches( $payload, $scope ) ) {
			return false;
		}

		if ( ! $delegated_resolution && ! empty( $scope['creator'] ) && (string) ( $payload['creator'] ?? '' ) !== (string) $scope['creator'] ) {
			return false;
		}

		if ( ! $delegated_resolution && ! empty( $scope['agent'] ) && (string) ( $payload['agent'] ?? '' ) !== (string) $scope['agent'] ) {
			return false;
		}

		foreach ( $scope['context'] ?? array() as $key => $value ) {
			$context = isset( $payload['context'] ) && is_array( $payload['context'] ) ? $payload['context'] : array();
			if ( ! array_key_exists( $key, $context ) || (string) $context[ $key ] !== (string) $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Convert a canonical Agents API action array into Data Machine's payload shape.
	 *
	 * @param array<string,mixed> $action Canonical pending-action array.
	 * @return array<string,mixed>
	 */
	public static function action_array_to_payload( array $action ): array {
		$metadata    = isset( $action['metadata'] ) && is_array( $action['metadata'] ) ? $action['metadata'] : array();
		$datamachine = isset( $metadata['datamachine'] ) && is_array( $metadata['datamachine'] ) ? $metadata['datamachine'] : array();

		return array(
			'action_id'   => $action['action_id'] ?? '',
			'kind'        => $action['kind'] ?? '',
			'summary'     => $action['summary'] ?? '',
			'preview'     => $action['preview'] ?? array(),
			'apply_input' => $action['apply_input'] ?? array(),
			'workspace'   => $action['workspace'] ?? null,
			'agent'       => $action['agent'] ?? null,
			'creator'     => $action['creator'] ?? null,
			'context'     => isset( $datamachine['context'] ) && is_array( $datamachine['context'] ) ? $datamachine['context'] : array(),
			'metadata'    => $metadata,
		);
	}

	/**
	 * Return an explicit operator-wide denial error.
	 */
	public static function operator_wide_error(): \WP_Error {
		return new \WP_Error(
			'datamachine_pending_action_operator_wide_forbidden',
			'operator_wide pending-action access requires manage-level Data Machine permissions.'
		);
	}

	/**
	 * Build the current default visibility scope.
	 *
	 * @param array<string,mixed> $input Caller input/context.
	 * @return array<string,mixed>
	 */
	private static function current_scope( array $input ): array {
		$workspace = WordPressWorkspaceScope::current();
		$scope     = array(
			'workspace_type' => $workspace->workspace_type,
			'workspace_id'   => $workspace->workspace_id,
			'context'        => self::session_context_from_input( $input ),
		);

		$creator = PendingActionStore::user_principal( PermissionHelper::acting_user_id() );
		if ( null !== $creator ) {
			$scope['creator'] = $creator;
		}

		$agent = PendingActionStore::agent_principal( (int) PermissionHelper::get_acting_agent_id() );
		if ( null !== $agent ) {
			$scope['agent'] = $agent;
		} else {
			$principal = PermissionHelper::get_execution_principal();
			if ( null !== $principal && '' !== trim( (string) $principal->effective_agent_id ) ) {
				$scope['agent'] = (string) $principal->effective_agent_id;
			}
		}

		/**
		 * Filter the default pending-action caller scope.
		 *
		 * @param array<string,mixed> $scope Current scope.
		 * @param array<string,mixed> $input Caller input/context.
		 */
		$scope = apply_filters( 'datamachine_pending_action_current_scope', $scope, $input );

		return is_array( $scope ) ? $scope : array();
	}

	/**
	 * Apply caller scope as mandatory filters.
	 *
	 * @param array<string,mixed> $filters Query filters.
	 * @param array<string,mixed> $scope   Caller scope.
	 * @return array<string,mixed>
	 */
	private static function apply_scope_to_filters( array $filters, array $scope ): array {
		foreach ( array( 'workspace_type', 'workspace_id' ) as $key ) {
			if ( isset( $scope[ $key ] ) && '' !== $scope[ $key ] && null !== $scope[ $key ] ) {
				$filters[ $key ] = $scope[ $key ];
			}
		}

		if ( ! empty( $scope['creator'] ) ) {
			unset( $filters['creator'] );
			$filters['owner'] = (string) $scope['creator'];
		}

		if ( ! empty( $scope['agent'] ) ) {
			unset( $filters['agent'] );
			$filters['agent_scope'] = (string) $scope['agent'];
		}

		if ( ! empty( $scope['context'] ) && is_array( $scope['context'] ) ) {
			$filters['context'] = array_merge(
				isset( $filters['context'] ) && is_array( $filters['context'] ) ? $filters['context'] : array(),
				$scope['context']
			);
		}

		return $filters;
	}

	/**
	 * Extract supported session context from caller input.
	 *
	 * @param array<string,mixed> $input Caller input/context.
	 * @return array<string,string>
	 */
	private static function session_context_from_input( array $input ): array {
		$context = isset( $input['context'] ) && is_array( $input['context'] ) ? $input['context'] : array();
		foreach ( array( 'session_id', 'transcript_session_id' ) as $key ) {
			if ( ! empty( $context[ $key ] ) ) {
				return array( $key => (string) $context[ $key ] );
			}
			if ( ! empty( $input[ $key ] ) ) {
				return array( $key => (string) $input[ $key ] );
			}
		}

		$principal = PermissionHelper::get_execution_principal();
		if ( null !== $principal ) {
			foreach ( array( 'session_id', 'transcript_session_id' ) as $key ) {
				if ( ! empty( $principal->request_metadata[ $key ] ) ) {
					return array( $key => (string) $principal->request_metadata[ $key ] );
				}
			}
		}

		return array();
	}

	/**
	 * Check whether explicit operator-wide access was requested.
	 *
	 * @param array<string,mixed> $input Caller input/context.
	 */
	private static function operator_wide_requested( array $input ): bool {
		foreach ( array( 'operator_wide', 'operator-wide', 'all' ) as $key ) {
			if ( ! empty( $input[ $key ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove internal operator flags before passing filters to the store.
	 *
	 * @param array<string,mixed> $filters Query filters.
	 * @return array<string,mixed>
	 */
	private static function without_operator_flags( array $filters ): array {
		unset( $filters['operator_wide'], $filters['operator-wide'], $filters['all'] );
		return $filters;
	}

	/**
	 * Whether the current caller may use the operator-wide view.
	 */
	private static function operator_wide_allowed(): bool {
		return PermissionHelper::can_manage();
	}

	/**
	 * Compare payload workspace with scope workspace.
	 *
	 * @param array<string,mixed> $payload Stored pending-action payload.
	 * @param array<string,mixed> $scope   Caller scope.
	 */
	private static function workspace_matches( array $payload, array $scope ): bool {
		if ( empty( $scope['workspace_type'] ) || empty( $scope['workspace_id'] ) ) {
			return true;
		}

		$workspace = isset( $payload['workspace'] ) && is_array( $payload['workspace'] ) ? $payload['workspace'] : array();
		return (string) ( $workspace['workspace_type'] ?? '' ) === (string) $scope['workspace_type']
			&& (string) ( $workspace['workspace_id'] ?? '' ) === (string) $scope['workspace_id'];
	}
}
