<?php
/**
 * Pipeline AI concurrency limiter.
 *
 * @package DataMachine\Engine\AI
 */

namespace DataMachine\Engine\AI;

use DataMachine\Core\OptionLeaseStore;
use DataMachine\Core\PluginSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates provider transport pressure across concurrent pipeline AI jobs.
 */
class PipelineAIConcurrencyLimiter {

	private const DEFAULT_THROTTLE_DELAY = 10;
	private const DEFAULT_TTL            = 600;
	private const OPTION_PREFIX          = 'datamachine_pipeline_ai_lease_';
	private const EXECUTE_STEP_HOOK      = 'datamachine_execute_step';
	private const ACTION_SCHEDULER_GROUP = 'data-machine';

	/**
	 * Attempt to acquire pipeline AI capacity.
	 *
	 * @param string $provider Provider slug.
	 * @param array  $context  Execution context for filters/logging.
	 * @return array{acquired:bool,lease?:PipelineAIConcurrencyLease,reason?:string,limit:int,active:int,delay:int,provider:string}
	 */
	public static function acquire( string $provider, array $context = array() ): array {
		$provider = sanitize_key( $provider );
		$token    = self::token();
		$scopes   = self::resolveScopes( $provider );
		$acquired = array();

		foreach ( $scopes as $scope ) {
			$result = self::acquireScope( $scope['name'], $scope['limit'], $token, $provider, $context );
			if ( ! $result['acquired'] ) {
				( new PipelineAIConcurrencyLease( $acquired, $token ) )->release();

				return array(
					'acquired' => false,
					'reason'   => 'ai_concurrency_limit',
					'limit'    => $result['limit'],
					'active'   => $result['active'],
					'delay'    => self::throttleDelay(),
					'provider' => $provider,
				);
			}

			$acquired[] = $result['option_name'];
		}

		return array(
			'acquired' => true,
			'lease'    => new PipelineAIConcurrencyLease( $acquired, $token ),
			'limit'    => $scopes[0]['limit'],
			'active'   => count( $acquired ),
			'delay'    => self::throttleDelay(),
			'provider' => $provider,
		);
	}

	/**
	 * Refuse capacity to a step when every free site slot awaits a woken step.
	 *
	 * Each lease release wakes the longest-waiting step; without this check any
	 * step that runs before the woken action would take its slot. Best-effort:
	 * any failure lets the step compete for a slot as usual.
	 *
	 * Not applied with per-provider limits, where a woken step waiting on a
	 * full provider would block steps of other providers.
	 *
	 * @param string $provider     Provider slug.
	 * @param mixed  $ownership    Resume ownership state of the asking step.
	 * @param string $flow_step_id Flow step asking for a slot.
	 * @param int    $now          Current Unix timestamp; 0 for the current time.
	 * @return array{acquired:bool,reason:string,limit:int,active:int,delay:int,provider:string,held_for_woken:int}|null Denied result, or null when the step may acquire.
	 */
	public static function holdForWoken( string $provider, $ownership, string $flow_step_id, int $now = 0 ): ?array {
		try {
			if ( AIConcurrencyBackpressure::isWokenGeneration( $ownership, $flow_step_id ) || self::hasProviderLimits() ) {
				return null;
			}

			$now   = $now > 0 ? $now : time();
			$woken = AIConcurrencyBackpressure::pendingWokenCount( $now );
			if ( $woken <= 0 ) {
				return null;
			}

			$limit = self::siteLimit();
			$held  = self::liveSiteSlots( $limit, $now );
			if ( $limit - $held > $woken ) {
				return null;
			}

			return array(
				'acquired'       => false,
				'reason'         => 'ai_concurrency_limit',
				'limit'          => $limit,
				'active'         => $held,
				'delay'          => self::throttleDelay(),
				'provider'       => sanitize_key( $provider ),
				'held_for_woken' => $woken,
			);
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** Whether any provider has its own concurrency limit. */
	private static function hasProviderLimits(): bool {
		$limits = PluginSettings::resolve( 'pipeline_ai_provider_concurrency_limits', array() );
		foreach ( is_array( $limits ) ? $limits : array() as $limit ) {
			if ( (int) $limit > 0 ) {
				return true;
			}
		}

		return false;
	}

	/** Count unexpired site leases, bypassing option values cached by a long-running worker. */
	private static function liveSiteSlots( int $limit, int $now ): int {
		$held = 0;
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'notoptions', 'options' );
		}
		for ( $slot = 1; $slot <= $limit; ++$slot ) {
			$option_name = OptionLeaseStore::slotOptionName( self::OPTION_PREFIX, 'site', $slot );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option_name, 'options' );
			}
			if ( 'held' === OptionLeaseStore::snapshot( $option_name, self::DEFAULT_TTL, $now )['status'] ) {
				++$held;
			}
		}

		return $held;
	}

	/**
	 * Resolve site and optional provider scopes.
	 *
	 * @return array<int,array{name:string,limit:int}>
	 */
	private static function resolveScopes( string $provider ): array {
		$scopes = array(
			array(
				'name'  => 'site',
				'limit' => self::siteLimit(),
			),
		);

		$provider_limits = PluginSettings::resolve( 'pipeline_ai_provider_concurrency_limits', array() );
		$provider_limit  = is_array( $provider_limits ) ? (int) ( $provider_limits[ $provider ] ?? 0 ) : 0;

		if ( $provider_limit > 0 ) {
			$scopes[] = array(
				'name'  => 'provider_' . $provider,
				'limit' => $provider_limit,
			);
		}

		return $scopes;
	}

	/**
	 * Resolve the site-wide pipeline AI concurrency limit.
	 */
	private static function siteLimit(): int {
		return max( 1, (int) PluginSettings::resolve( 'pipeline_ai_concurrency_limit', PluginSettings::DEFAULT_PIPELINE_AI_CONCURRENCY_LIMIT ) );
	}

	/**
	 * Report lease utilization across the configured concurrency scopes.
	 *
	 * Read-only operator telemetry for `wp datamachine worker status`. Held
	 * counts include expired leases not yet reclaimed by an acquire attempt —
	 * they still occupy their slot row until takeover.
	 *
	 * @param array $context Execution context.
	 * @return array{site:array{limit:int,held:int},providers:array<string,array{limit:int,held:int}>}
	 */
	public static function utilization( array $context = array() ): array {
		unset( $context );
		$now        = time();
		$site_limit = self::siteLimit();

		$provider_limits = PluginSettings::resolve( 'pipeline_ai_provider_concurrency_limits', array() );
		$providers       = array();
		foreach ( is_array( $provider_limits ) ? $provider_limits : array() as $provider => $configured_limit ) {
			$provider         = sanitize_key( (string) $provider );
			$configured_limit = (int) $configured_limit;
			if ( '' === $provider || $configured_limit <= 0 ) {
				continue;
			}

			$limit = $configured_limit;

			$providers[ $provider ] = array(
				'limit' => $limit,
				'held'  => self::heldSlots( 'provider_' . $provider, $limit, $now ),
			);
		}

		return array(
			'site'      => array(
				'limit' => $site_limit,
				'held'  => self::heldSlots( 'site', $site_limit, $now ),
			),
			'providers' => $providers,
		);
	}

	/**
	 * Count occupied slot rows in one scope.
	 *
	 * @param string $scope Lease scope.
	 * @param int    $limit Maximum slots in scope.
	 * @param int    $now   Current timestamp (unused; rows count regardless of expiry).
	 */
	private static function heldSlots( string $scope, int $limit, int $now ): int {
		unset( $now );

		$held  = 0;
		$limit = max( 1, $limit );
		for ( $slot = 1; $slot <= $limit; ++$slot ) {
			$payload = OptionLeaseStore::stored( OptionLeaseStore::slotOptionName( self::OPTION_PREFIX, $scope, $slot ) );
			if ( is_array( $payload ) && ! empty( $payload ) ) {
				++$held;
			}
		}

		return $held;
	}

	/**
	 * Acquire one slot in a scope.
	 *
	 * @return array{acquired:bool,limit:int,active:int,option_name?:string}
	 */
	private static function acquireScope( string $scope, int $limit, string $token, string $provider, array $context ): array {
		$now   = time();
		$ttl   = self::DEFAULT_TTL;
		$lease = array(
			'token'        => $token,
			'provider'     => $provider,
			'created_at'   => $now,
			'expires_at'   => $now + $ttl,
			'job_id'       => (int) ( $context['job_id'] ?? 0 ),
			'flow_step_id' => (string) ( $context['flow_step_id'] ?? '' ),
		);

		return OptionLeaseStore::acquireSlot(
			self::OPTION_PREFIX,
			$scope,
			$limit,
			$lease,
			$ttl,
			$now,
			static fn( array $existing ): bool => self::isAdvancedOwnerLease( $existing )
		);
	}

	/**
	 * Resolve throttle delay.
	 */
	private static function throttleDelay(): int {
		return max( 1, (int) PluginSettings::resolve( 'pipeline_ai_throttle_delay', self::DEFAULT_THROTTLE_DELAY ) );
	}

	/**
	 * Check whether a lease owner has already moved to another scheduled step.
	 *
	 * @param array $lease Existing lease option value.
	 */
	private static function isAdvancedOwnerLease( array $lease ): bool {
		$job_id       = (int) ( $lease['job_id'] ?? 0 );
		$flow_step_id = (string) ( $lease['flow_step_id'] ?? '' );

		if ( $job_id <= 0 || '' === $flow_step_id || ! function_exists( 'as_get_scheduled_actions' ) || ! self::isActionSchedulerReady() ) {
			return false;
		}

		$actions = as_get_scheduled_actions(
			array(
				'hook'     => self::EXECUTE_STEP_HOOK,
				'group'    => self::ACTION_SCHEDULER_GROUP,
				'status'   => 'pending',
				'orderby'  => 'date',
				'order'    => 'ASC',
				'per_page' => 250,
			),
			'OBJECT'
		);

		foreach ( $actions as $action ) {
			$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? $action->get_args() : array();
			if ( (int) ( $args['job_id'] ?? 0 ) === $job_id && (string) ( $args['flow_step_id'] ?? '' ) !== $flow_step_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether Action Scheduler can safely answer scheduled-action queries.
	 */
	private static function isActionSchedulerReady(): bool {
		if ( function_exists( 'did_action' ) && 0 === did_action( 'action_scheduler_init' ) ) {
			return false;
		}

		if ( ! class_exists( '\ActionScheduler' ) || ! method_exists( '\ActionScheduler', 'is_initialized' ) ) {
			return true;
		}

		return \ActionScheduler::is_initialized();
	}

	/**
	 * Build a per-request lease token.
	 */
	private static function token(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable ) {
			return md5( uniqid( 'datamachine_ai_lease_', true ) );
		}
	}
}
