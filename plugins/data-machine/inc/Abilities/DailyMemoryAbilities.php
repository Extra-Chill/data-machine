<?php
/**
 * Daily Memory Abilities
 *
 * WordPress 6.9 Abilities API primitives for daily memory operations.
 * Provides read/write/list/search/delete access to daily memory.
 *
 * Ability-level storage is resolved via the
 * `datamachine_daily_memory_storage` filter. The default implementation
 * is DailyMemory, which persists through the unified
 * canonical Agents API memory store seam as agent-layer files under
 * `daily/YYYY/MM/DD.md`.
 *
 * Precedence: a valid DailyMemoryStorage returned by
 * `datamachine_daily_memory_storage` replaces the backend for these
 * abilities. If that filter is absent or returns an invalid value,
 * DailyMemory remains active and the active WP_Agent_Memory_Store
 * selected by the canonical Agents API memory store resolver handles persistence.
 *
 * @package DataMachine\Abilities
 * @since 0.32.0
 * @see https://github.com/Extra-Chill/data-machine/issues/348
 */

namespace DataMachine\Abilities;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\FilesRepository\DailyMemory;
use DataMachine\Core\FilesRepository\DailyMemoryStorage;
use DataMachine\Core\PluginSettings;

defined( 'ABSPATH' ) || exit;

class DailyMemoryAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbilities();
		self::$registered = true;
	}

	/**
	 * Resolve the daily memory storage backend for a given context.
	 *
	 * Returns the default DailyMemory unless a plugin provides an
	 * alternative via the `datamachine_daily_memory_storage` filter.
	 * DailyMemory itself writes through the canonical Agents API memory store resolver; the
	 * daily-specific filter is only for replacing the whole ability backend.
	 *
	 * @since 0.47.0
	 *
	 * @param int $user_id  WordPress user ID.
	 * @param int $agent_id Agent ID.
	 * @return DailyMemoryStorage
	 */
	private static function resolveStorage( int $user_id, int $agent_id ): DailyMemoryStorage {
		$default = new DailyMemory( $user_id, $agent_id );

		/**
		 * Filters the daily memory storage backend.
		 *
		 * Return any object implementing DailyMemoryStorage to completely
		 * replace the default DailyMemory backend for these abilities. All
		 * daily memory ability operations (read, write, append, list, search,
		 * delete) will use the returned backend.
		 *
		 * This filter is narrower than `wp_agent_memory_store`: it bypasses
		 * the default DailyMemory implementation rather than swapping the
		 * underlying whole-memory persistence store.
		 *
		 * @since 0.47.0
		 *
		 * @param DailyMemoryStorage $storage  Default filesystem implementation.
		 * @param int                $user_id  WordPress user ID.
		 * @param int                $agent_id Agent ID.
		 */
		/** @var mixed $storage */
		$storage = apply_filters( 'datamachine_daily_memory_storage', $default, $user_id, $agent_id );

		// Safety: if the filter returns something that doesn't implement the interface, fall back.
		if ( ! ( $storage instanceof DailyMemoryStorage ) ) {
			return $default;
		}

		return $storage;
	}

	/**
	 * Resolve daily-memory storage for the caller's real scope.
	 *
	 * Mirrors AgentMemoryAbilities::resolveMemory(): when an execution
	 * principal is present, the scope comes from the principal (acting user
	 * and effective agent), not from caller input. A caller-supplied
	 * user_id/agent_id that differs from the principal is cross-scope access
	 * and is denied unless the caller can manage Data Machine. With no
	 * principal, only operators (CLI, cron, admin sessions) may name a scope;
	 * everyone else is denied.
	 *
	 * @param array  $input        Ability input.
	 * @param string $minimum_role Minimum agent access role for a named agent.
	 * @return DailyMemoryStorage|\WP_Error
	 */
	private static function resolveScopedStorage( array $input, string $minimum_role = 'viewer' ): DailyMemoryStorage|\WP_Error {
		$scope = self::resolveScope( $input, $minimum_role );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		return self::resolveStorage( $scope['user_id'], $scope['agent_id'] );
	}

	/**
	 * Resolve the daily-memory scope for the current caller.
	 *
	 * Operators may name any scope. Other managers may only name themselves and
	 * agents they can access with the required role.
	 *
	 * @param array  $input        Ability input.
	 * @param string $minimum_role Minimum agent access role for a named agent.
	 * @return array{user_id: int, agent_id: int}|\WP_Error
	 */
	public static function resolveScope( array $input, string $minimum_role = 'viewer' ): array|\WP_Error {
		$requested_user  = (int) ( $input['user_id'] ?? 0 );
		$requested_agent = (int) ( $input['agent_id'] ?? 0 );
		$principal       = PermissionHelper::get_execution_principal();

		if ( null === $principal ) {
			// Without a principal nothing establishes whose memory this is,
			// so only operators may name a scope directly.
			if ( ! PermissionHelper::can_manage() ) {
				return new \WP_Error(
					'daily_memory_principal_required',
					'Daily memory requires an acting agent session or Data Machine management permission.',
					array( 'status' => 403 )
				);
			}

			if ( ! MemoryScopeAccess::is_operator() ) {
				if ( ! MemoryScopeAccess::can_access( $requested_user, $requested_agent, $minimum_role ) ) {
					return self::scopeDenied();
				}

				$requested_user = PermissionHelper::acting_user_id();
			}

			return array(
				'user_id'  => $requested_user,
				'agent_id' => $requested_agent,
			);
		}

		$user_id  = (int) $principal->acting_user_id;
		$agent_id = AgentMemoryAbilities::resolvePrincipalAgentId( (string) $principal->effective_agent_id );

		$cross_user  = $requested_user > 0 && $requested_user !== $user_id;
		$cross_agent = $requested_agent > 0 && $requested_agent !== $agent_id;

		if ( $cross_user || $cross_agent ) {
			if (
				! PermissionHelper::can_manage()
				|| ! MemoryScopeAccess::can_access( $cross_user ? $requested_user : 0, $cross_agent ? $requested_agent : 0, $minimum_role )
			) {
				return self::scopeDenied();
			}

			return array(
				'user_id'  => $cross_user ? $requested_user : $user_id,
				'agent_id' => $cross_agent ? $requested_agent : $agent_id,
			);
		}

		return array(
			'user_id'  => $user_id,
			'agent_id' => $agent_id,
		);
	}

	/** Standard refusal for a daily-memory scope the caller may not address. */
	private static function scopeDenied(): \WP_Error {
		return new \WP_Error(
			'daily_memory_scope_denied',
			'Daily memory can only be accessed for the acting user and agent.',
			array( 'status' => 403 )
		);
	}

	/**
	 * Deny destructive daily-memory operations to non-operators.
	 *
	 * Replacing a day's file (mode=write) or deleting it stays operator-only
	 * no matter how the ability's permission gate evolves.
	 *
	 * @param string $operation Operation label for the error message.
	 * @return \WP_Error|null Error when denied, null when allowed.
	 */
	private static function requireOperatorFor( string $operation ): ?\WP_Error {
		if ( PermissionHelper::can_manage() ) {
			return null;
		}

		return new \WP_Error(
			'daily_memory_operator_only',
			sprintf( 'Daily memory %s requires Data Machine management permission.', $operation ),
			array( 'status' => 403 )
		);
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/daily-memory-read',
				array(
					'label'               => 'Read Daily Memory',
					'description'         => 'Read a daily memory file by date. Defaults to today if no date provided.',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'user_id' => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
							'date'    => array(
								'type'        => 'string',
								'description' => 'Date in YYYY-MM-DD format. Defaults to today.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'date'    => array( 'type' => 'string' ),
							'content' => array( 'type' => 'string' ),
							'message' => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'readDaily' ),
					'permission_callback' => fn() => PermissionHelper::can( 'daily_memory' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
						'annotations'          => array( 'readonly' => true ),
					),
				)
			);

			wp_register_ability(
				'datamachine/daily-memory-write',
				array(
					'label'               => 'Write Daily Memory',
					'description'         => 'Write or append to a daily memory file. Use mode "append" to add without replacing.',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'user_id' => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
							'content' => array(
								'type'        => 'string',
								'description' => 'Content to write.',
							),
							'date'    => array(
								'type'        => 'string',
								'description' => 'Date in YYYY-MM-DD format. Defaults to today.',
							),
							'mode'    => array(
								'type'        => 'string',
								'enum'        => array( 'write', 'append' ),
								'description' => 'Write mode: "write" replaces the file, "append" adds to end. Defaults to "append".',
							),
						),
						'required'   => array( 'content' ),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'message' => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'writeDaily' ),
					'permission_callback' => fn() => PermissionHelper::can( 'daily_memory' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			wp_register_ability(
				'datamachine/daily-memory-list',
				array(
					'label'               => 'List Daily Memory Files',
					'description'         => 'List all daily memory files grouped by month',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'user_id' => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'months'  => array(
								'type'        => 'object',
								'description' => 'Object with month keys (YYYY/MM) mapping to arrays of day strings',
							),
						),
					),
					'execute_callback'    => array( self::class, 'listDaily' ),
					'permission_callback' => fn() => PermissionHelper::can( 'daily_memory' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
						'annotations'          => array( 'readonly' => true ),
					),
				)
			);

			wp_register_ability(
				'datamachine/search-daily-memory',
				array(
					'label'               => 'Search Daily Memory',
					'description'         => 'Search across daily memory files with optional date range. Returns matching lines with context.',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'query' ),
						'properties' => array(
							'user_id' => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
							'query'   => array(
								'type'        => 'string',
								'description' => 'Search term (case-insensitive substring match).',
							),
							'from'    => array(
								'type'        => 'string',
								'description' => 'Start date (YYYY-MM-DD, inclusive). Omit for no lower bound.',
							),
							'to'      => array(
								'type'        => 'string',
								'description' => 'End date (YYYY-MM-DD, inclusive). Omit for no upper bound.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'     => array( 'type' => 'boolean' ),
							'query'       => array( 'type' => 'string' ),
							'match_count' => array( 'type' => 'integer' ),
							'matches'     => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'date'    => array( 'type' => 'string' ),
										'line'    => array( 'type' => 'integer' ),
										'content' => array( 'type' => 'string' ),
										'context' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
					'execute_callback'    => array( self::class, 'searchDaily' ),
					'permission_callback' => fn() => PermissionHelper::can( 'daily_memory' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
						'annotations'          => array( 'readonly' => true ),
					),
				)
			);

			wp_register_ability(
				'datamachine/daily-memory-delete',
				array(
					'label'               => 'Delete Daily Memory',
					'description'         => 'Delete a daily memory file by date.',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'user_id' => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
							'date'    => array(
								'type'        => 'string',
								'description' => 'Date in YYYY-MM-DD format. Defaults to today.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'message' => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'deleteDaily' ),
					'permission_callback' => fn() => PermissionHelper::can_manage(),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Read a daily memory file.
	 *
	 * @param array $input Input parameters.
	 * @return array Result.
	 */
	public static function readDaily( array $input ): array|\WP_Error {
		$date = $input['date'] ?? gmdate( 'Y-m-d' );

		$parts = DailyMemory::parse_date( $date );
		if ( ! $parts ) {
			return new \WP_Error(
				'invalid_memory_date',
				sprintf( 'Invalid date format: %s. Use YYYY-MM-DD.', $date ),
				array(
					'status' => 400,
					'date'   => $date,
				)
			);
		}

		$storage = self::resolveScopedStorage( $input );
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}

		return self::dailyResult( $storage->read( $parts['year'], $parts['month'], $parts['day'] ), 'daily_memory_read_failed', $date );
	}

	/**
	 * Write or append to a daily memory file.
	 *
	 * @param array $input Input parameters.
	 * @return array Result.
	 */
	public static function writeDaily( array $input ): array|\WP_Error {
		if ( ! PluginSettings::get( 'daily_memory_enabled', false ) ) {
			return new \WP_Error( 'daily_memory_disabled', 'Daily memory is disabled. Enable it in Agent > Configuration.', array( 'status' => 403 ) );
		}

		$date    = $input['date'] ?? gmdate( 'Y-m-d' );
		$content = $input['content'];
		$mode    = $input['mode'] ?? 'append';

		if ( 'write' === $mode ) {
			$denied = self::requireOperatorFor( 'overwrite' );
			if ( null !== $denied ) {
				return $denied;
			}
		}

		$parts = DailyMemory::parse_date( $date );
		if ( ! $parts ) {
			return new \WP_Error(
				'invalid_memory_date',
				sprintf( 'Invalid date format: %s. Use YYYY-MM-DD.', $date ),
				array(
					'status' => 400,
					'date'   => $date,
				)
			);
		}

		$storage = self::resolveScopedStorage( $input, 'operator' );
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}

		if ( 'write' === $mode ) {
			return self::dailyResult( $storage->write( $parts['year'], $parts['month'], $parts['day'], $content ), 'daily_memory_write_failed', $date );
		}

		return self::dailyResult( $storage->append( $parts['year'], $parts['month'], $parts['day'], $content ), 'daily_memory_write_failed', $date );
	}

	/**
	 * List all daily memory files.
	 *
	 * @param array $input Input parameters.
	 * @return array Result.
	 */
	public static function listDaily( array $input ): array|\WP_Error {
		$storage = self::resolveScopedStorage( $input );
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}

		return self::dailyResult( $storage->list_all(), 'daily_memory_list_failed' );
	}

	/**
	 * Search across daily memory files.
	 *
	 * @param array $input Input parameters with 'query', optional 'from' and 'to'.
	 * @return array Search results.
	 */
	public static function searchDaily( array $input ): array|\WP_Error {
		$storage = self::resolveScopedStorage( $input );
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}

		$query = $input['query'];
		$from  = $input['from'] ?? null;
		$to    = $input['to'] ?? null;

		return self::dailyResult( $storage->search( $query, $from, $to ), 'daily_memory_search_failed' );
	}

	/**
	 * Delete a daily memory file.
	 *
	 * Respects the daily_memory_enabled setting.
	 *
	 * @param array $input Input parameters.
	 * @return array Result.
	 */
	public static function deleteDaily( array $input ): array|\WP_Error {
		if ( ! PluginSettings::get( 'daily_memory_enabled', false ) ) {
			return new \WP_Error( 'daily_memory_disabled', 'Daily memory is disabled. Enable it in Agent > Configuration.', array( 'status' => 403 ) );
		}

		$denied = self::requireOperatorFor( 'delete' );
		if ( null !== $denied ) {
			return $denied;
		}

		$date = $input['date'] ?? gmdate( 'Y-m-d' );

		$parts = DailyMemory::parse_date( $date );
		if ( ! $parts ) {
			return new \WP_Error(
				'invalid_memory_date',
				sprintf( 'Invalid date format: %s. Use YYYY-MM-DD.', $date ),
				array(
					'status' => 400,
					'date'   => $date,
				)
			);
		}

		$storage = self::resolveScopedStorage( $input, 'operator' );
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}

		return self::dailyResult( $storage->delete( $parts['year'], $parts['month'], $parts['day'] ), 'daily_memory_delete_failed', $date );
	}

	/** Convert the legacy daily-memory service result at the registered callback boundary. */
	private static function dailyResult( array $result, string $code, string $date = '' ): array|\WP_Error {
		if ( ! empty( $result['success'] ) ) {
			return $result;
		}

		$message = (string) ( $result['message'] ?? 'Daily memory operation failed.' );
		$status  = str_contains( strtolower( $message ), 'no daily memory' ) ? 404 : 500;

		$data = array_merge( $result, array( 'status' => $status ) );
		if ( '' !== $date ) {
			$data['date'] = $date;
		}
		return new \WP_Error( $code, $message, $data );
	}
}
