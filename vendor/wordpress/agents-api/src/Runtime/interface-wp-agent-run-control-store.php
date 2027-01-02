<?php
/**
 * Generic run-control store contract.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Persists addressable run-control state.
 */
interface WP_Agent_Run_Control_Store {

	/**
	 * Read the state for a store key.
	 *
	 * @param string $store_key Store key.
	 * @return array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>}
	 * @throws WP_Agent_Run_Control_Store_Exception When storage is temporarily unavailable.
	 */
	public function get_state( string $store_key ): array;

	/**
	 * Save the state for a store key.
	 *
	 * @param string $store_key Store key.
	 * @param array{runs:array<string,array<string,mixed>>,queues:array<string,array<int,array<string,mixed>>>,events:array<string,array<int,array<string,mixed>>>,waits?:array<string,array<string,mixed>>} $state State envelope.
	 * @throws WP_Agent_Run_Control_Store_Exception When storage is temporarily unavailable.
	 */
	public function save_state( string $store_key, array $state ): void;
}
