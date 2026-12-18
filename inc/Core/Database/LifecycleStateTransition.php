<?php
/**
 * Reusable lifecycle state transition helper.
 *
 * @package DataMachine\Core\Database
 */

namespace DataMachine\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared helpers for table-backed lifecycle state changes.
 */
class LifecycleStateTransition {

	/**
	 * Determine whether a wpdb error string represents a transient, retryable
	 * locking failure (InnoDB deadlock or lock-wait timeout).
	 *
	 * @param string $error The wpdb last_error string.
	 * @return bool True when the error is a deadlock or lock-wait timeout.
	 */
	public static function is_deadlock_error( string $error ): bool {
		if ( '' === $error ) {
			return false;
		}

		return false !== stripos( $error, 'Deadlock found' )
			|| false !== stripos( $error, 'Lock wait timeout exceeded' );
	}
}
