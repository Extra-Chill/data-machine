<?php
/**
 * Job execution authority.
 *
 * A job runs later, without the credential that queued it. When that credential
 * was narrower than its owner (a scoped agent token), the narrowing is stored
 * on the job so queued steps and child jobs stay inside it.
 *
 * Authority is null when nothing narrows the job. Otherwise it is an array of:
 * - allowed_capabilities: capability allow-list, or null for no allow-list.
 * - denied_capabilities:  capability deny-list.
 * - scopes:               ability scopes that must all permit an ability.
 *
 * @package DataMachine\Core\Auth
 */

namespace DataMachine\Core\Auth;

use DataMachine\Core\Database\Agents\AgentTokens;

defined( 'ABSPATH' ) || exit;

final class JobAuthority {

	/** @var int[] Jobs whose work is running, innermost last. */
	private static array $running_jobs = array();

	/**
	 * Normalize a stored or in-memory authority.
	 *
	 * @param mixed $authority Array, JSON string, or null.
	 * @return array{allowed_capabilities:?array,denied_capabilities:array,scopes:array}|null
	 */
	public static function normalize( mixed $authority ): ?array {
		if ( null === $authority ) {
			return null;
		}

		if ( is_string( $authority ) ) {
			$authority = json_decode( $authority, true );
		}

		// A value that is present but unreadable must not widen the job.
		if ( ! is_array( $authority ) || ! array_key_exists( 'allowed_capabilities', $authority ) ) {
			return array(
				'allowed_capabilities' => array(),
				'denied_capabilities'  => array(),
				'scopes'               => array(),
			);
		}

		$allowed = is_array( $authority['allowed_capabilities'] ) ? self::strings( $authority['allowed_capabilities'] ) : null;
		if ( null === $allowed && null !== $authority['allowed_capabilities'] ) {
			$allowed = array();
		}
		$denied = self::strings( $authority['denied_capabilities'] ?? array() );
		$scopes = array();
		foreach ( (array) ( $authority['scopes'] ?? array() ) as $scope ) {
			$scope = is_array( $scope ) ? AgentTokens::normalize_capability_payload( $scope )['stored_payload'] : null;
			if ( null !== $scope && ! in_array( $scope, $scopes, true ) ) {
				$scopes[] = $scope;
			}
		}

		if ( null === $allowed && array() === $denied && array() === $scopes ) {
			return null;
		}

		return array(
			'allowed_capabilities' => $allowed,
			'denied_capabilities'  => $denied,
			'scopes'               => $scopes,
		);
	}

	/**
	 * Combine authorities so the result permits only what every one permits.
	 *
	 * @param array|null ...$authorities Authorities; null adds no restriction.
	 * @return array|null
	 */
	public static function intersect( ?array ...$authorities ): ?array {
		$result = null;
		foreach ( $authorities as $authority ) {
			$authority = self::normalize( $authority );
			if ( null === $authority ) {
				continue;
			}
			if ( null === $result ) {
				$result = $authority;
				continue;
			}

			if ( null === $result['allowed_capabilities'] ) {
				$result['allowed_capabilities'] = $authority['allowed_capabilities'];
			} elseif ( null !== $authority['allowed_capabilities'] ) {
				$result['allowed_capabilities'] = array_values( array_intersect( $result['allowed_capabilities'], $authority['allowed_capabilities'] ) );
			}
			$result['denied_capabilities'] = array_values( array_unique( array_merge( $result['denied_capabilities'], $authority['denied_capabilities'] ) ) );
			$result['scopes']              = array_merge( $result['scopes'], $authority['scopes'] );
		}

		return self::normalize( $result );
	}

	/**
	 * Run a job's work so jobs it creates inherit the job's authority.
	 *
	 * @param int      $job_id   Running job.
	 * @param callable $callback Work to run.
	 * @return mixed Callback result.
	 */
	public static function while_running( int $job_id, callable $callback ): mixed {
		self::$running_jobs[] = $job_id;
		try {
			return $callback();
		} finally {
			array_pop( self::$running_jobs );
		}
	}

	/** Innermost running job, or 0 outside job execution. */
	public static function running_job_id(): int {
		return array() === self::$running_jobs ? 0 : (int) end( self::$running_jobs );
	}

	/** @return string[] */
	private static function strings( mixed $values ): array {
		$values = array_filter( (array) $values, static fn( $value ) => is_string( $value ) && '' !== trim( $value ) );
		return array_values( array_unique( $values ) );
	}
}
