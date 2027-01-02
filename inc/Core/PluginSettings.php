<?php
/**
 * Plugin Settings Accessor
 *
 * Centralized access point for datamachine_settings option (per-site).
 * Provides caching, type-safe getters, and a resolve() cascade that
 * falls back to NetworkSettings for network-level keys.
 *
 * @package DataMachine\Core
 * @since 0.2.10
 */

namespace DataMachine\Core;

use DataMachine\Core\Database\Agents\Agents;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PluginSettings {

	public const DEFAULT_MAX_TURNS                     = 25;
	public const DEFAULT_PIPELINE_AI_CONCURRENCY_LIMIT = 3;
	public const DEFAULT_PIPELINE_AI_THROTTLE_DELAY    = 10;
	public const MAX_PIPELINE_AI_CONCURRENCY_LIMIT     = 50;
	public const MAX_PIPELINE_AI_THROTTLE_DELAY        = 300;
	public const MAX_QUEUE_CONCURRENT_BATCHES          = 50;
	public const MAX_QUEUE_BATCH_SIZE                  = 500;
	public const MAX_QUEUE_TIME_LIMIT                  = 300;
	public const MAX_QUEUE_CHUNK_SIZE                  = 500;
	public const MAX_QUEUE_CHUNK_DELAY                 = 300;
	public const MAX_QUEUE_MAX_ACTIVE_JOBS             = 100000;
	public const DEFAULT_WP_AI_CLIENT_CONNECT_TIMEOUT  = 15.0;
	public const DEFAULT_WP_AI_CLIENT_REQUEST_TIMEOUT  = 300.0;
	public const MAX_WP_AI_CLIENT_CONNECT_TIMEOUT      = 300.0;
	public const MAX_WP_AI_CLIENT_REQUEST_TIMEOUT      = 900.0;

	private static ?array $cache            = null;
	private static array $agent_model_cache = array();

	/**
	 * Get default queue tuning values.
	 *
	 * Six knobs across three layers:
	 *
	 *   Admission side (RunFlowAbility — whether DM admits a new flow job):
	 *     - max_active_jobs: ceiling on in-flight (pending + processing) jobs
	 *                        before scheduler-triggered runs are deferred.
	 *                        0 disables admission throttling.
	 *
	 *   Producer side (BatchScheduler — how DM creates child jobs):
	 *     - chunk_size:  child jobs created per scheduling cycle
	 *     - chunk_delay: seconds between scheduling cycles
	 *
	 *   Consumer side (Action Scheduler — how it drains them):
	 *     - concurrent_batches: parallel AS batches
	 *     - batch_size:         actions claimed per AS batch
	 *     - time_limit:         seconds per AS batch
	 *
	 * @return array{max_active_jobs:int,concurrent_batches:int,batch_size:int,time_limit:int,chunk_size:int,chunk_delay:int}
	 */
	public static function getDefaultQueueTuning(): array {
		return array(
			'max_active_jobs'    => \DataMachine\Abilities\Engine\RunFlowAbility::DEFAULT_MAX_ACTIVE_JOBS,
			'concurrent_batches' => 3,
			'batch_size'         => 25,
			'time_limit'         => 60,
			'chunk_size'         => 10,
			'chunk_delay'        => 30,
		);
	}

	/**
	 * Get centralized plugin defaults used by backend and admin UI.
	 *
	 * @return array<string,mixed> Default settings.
	 */
	public static function getDefaults(): array {
		return array(
			'default_agent'                           => '',
			'max_turns'                               => self::DEFAULT_MAX_TURNS,
			'pipeline_ai_concurrency_limit'           => self::DEFAULT_PIPELINE_AI_CONCURRENCY_LIMIT,
			'pipeline_ai_throttle_delay'              => self::DEFAULT_PIPELINE_AI_THROTTLE_DELAY,
			'pipeline_ai_provider_concurrency_limits' => array(),
			'wp_ai_client_connect_timeout'            => self::DEFAULT_WP_AI_CLIENT_CONNECT_TIMEOUT,
			'wp_ai_client_request_timeout'            => self::DEFAULT_WP_AI_CLIENT_REQUEST_TIMEOUT,
			'queue_tuning'                            => self::getDefaultQueueTuning(),
		);
	}

	/**
	 * Get all plugin settings (per-site only, no cascade).
	 *
	 * @return array
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			self::$cache = get_option( 'datamachine_settings', array() );
		}
		return self::$cache;
	}

	/**
	 * Redact secret-bearing settings recursively for presentation.
	 *
	 * Stored values are never changed. Secret keys use bounded credential-name
	 * patterns while arrays and objects retain their serializable structure.
	 *
	 * @param string $key    Setting key.
	 * @param mixed  $value  Setting value.
	 * @param bool   $reveal Whether to reveal raw values.
	 * @return mixed Redacted or raw value.
	 */
	public static function redactForDisplay( string $key, mixed $value, bool $reveal = false ): mixed {
		if ( $reveal ) {
			return $value;
		}

		return self::redactForDisplayRecursive( $key, $value, new \SplObjectStorage(), 0 );
	}

	/**
	 * Recursively redact settings with cycle and depth protection.
	 */
	private static function redactForDisplayRecursive( string $key, mixed $value, \SplObjectStorage $seen, int $depth ): mixed {
		if ( self::isSecretKey( $key ) ) {
			return self::redactedValue( $value );
		}

		if ( $depth >= 32 ) {
			return '[redacted]';
		}

		if ( is_array( $value ) ) {
			$redacted = array();
			foreach ( $value as $nested_key => $nested_value ) {
				$redacted[ $nested_key ] = self::redactForDisplayRecursive(
					(string) $nested_key,
					$nested_value,
					$seen,
					$depth + 1
				);
			}
			return $redacted;
		}

		if ( is_object( $value ) ) {
			if ( $seen->contains( $value ) ) {
				return '[redacted]';
			}

			$seen->attach( $value );
			$redacted = new \stdClass();
			foreach ( get_object_vars( $value ) as $nested_key => $nested_value ) {
				$redacted->{$nested_key} = self::redactForDisplayRecursive(
					(string) $nested_key,
					$nested_value,
					$seen,
					$depth + 1
				);
			}
			$seen->detach( $value );
			return $redacted;
		}

		return $value;
	}

	/**
	 * Determine whether a setting key conventionally contains a credential.
	 */
	private static function isSecretKey( string $key ): bool {
		$normalized = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', trim( $key ) ) ?? $key;
		$normalized = strtolower( $normalized );
		$normalized = trim( preg_replace( '/[^a-z0-9]+/', '_', $normalized ) ?? $normalized, '_' );

		if ( 1 === preg_match( '/^(?:access_|refresh_)?tokens?_(?:expires_at|expires|expiry|expiration|ttl|type)$/', $normalized ) ) {
			return false;
		}

		if ( 1 === preg_match( '/^credential_(?:id|label|mode|profile_id)$/', $normalized ) ) {
			return false;
		}

		if ( 1 === preg_match( '/^(?:[a-z0-9]+_)*credential_profiles$/', $normalized ) ) {
			return false;
		}

		if ( 'key' === $normalized || str_ends_with( $normalized, '_key' ) ) {
			return true;
		}

		return 1 === preg_match(
			'/(?:^|_)(?:auth|authentication|authorization|oauth|api_?key|private_key|signing_key|secret_key|access_key|bearer|cookie|passwd|password|passphrase|pat|secret|tokens?|credentials?)(?:_|$)/',
			$normalized
		);
	}

	/**
	 * Collapse a recognized secret value so container keys cannot leak.
	 */
	private static function redactedValue( mixed $value ): mixed {
		if ( null === $value || '' === $value || array() === $value ) {
			return $value;
		}

		if ( is_object( $value ) && array() === get_object_vars( $value ) ) {
			return new \stdClass();
		}

		return '[redacted]';
	}

	/**
	 * Get a specific per-site setting value (no cascade).
	 *
	 * @param string $key     Setting key
	 * @param mixed  $default_value Default value if key not found
	 * @return mixed
	 */
	public static function get( string $key, mixed $default_value = null ): mixed {
		$settings = self::all();
		return $settings[ $key ] ?? $default_value;
	}

	/**
	 * Merge settings into the per-site plugin settings option.
	 *
	 * Callers remain responsible for sanitizing values before writing.
	 *
	 * @param array<string,mixed> $patch Settings to merge.
	 * @return bool Whether the option value changed.
	 */
	public static function update( array $patch ): bool {
		$settings = array_merge( self::all(), $patch );
		$updated  = update_option( 'datamachine_settings', $settings );

		self::clearCache();

		return $updated;
	}

	/**
	 * Resolve a setting with network fallback.
	 *
	 * Resolution order for network-eligible keys:
	 * 1. Per-site value (if non-empty)
	 * 2. Network default (if non-empty)
	 * 3. Provided default
	 *
	 * For non-network keys, behaves identically to get().
	 *
	 * @since 0.32.0
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default_value Default value if neither site nor network has it.
	 * @return mixed
	 */
	public static function resolve( string $key, mixed $default_value = null ): mixed {
		// Check per-site first.
		$site_value = self::get( $key );

		if ( self::isNonEmpty( $site_value ) ) {
			return $site_value;
		}

		// Fall back to network for eligible keys.
		if ( NetworkSettings::isNetworkKey( $key ) ) {
			$network_value = NetworkSettings::get( $key );

			if ( self::isNonEmpty( $network_value ) ) {
				return $network_value;
			}
		}

		return $default_value;
	}

	/**
	 * Get provider and model for a specific execution mode.
	 *
	 * Resolution order:
	 * 1. Per-site mode-specific override from mode_models setting
	 * 2. Network mode-specific override from network mode_models
	 * 3. Per-site global default_provider / default_model
	 * 4. Network global default_provider / default_model
	 * 5. Host default, see withHostDefault()
	 * 6. Empty strings
	 *
	 * @param string $mode Execution mode: 'agent', 'pipeline', 'system'.
	 * @return array{ provider: string, model: string }
	 */
	public static function getModelForMode( string $mode ): array {
		return self::withHostDefault( self::getConfiguredModelForMode( $mode ), $mode );
	}

	/**
	 * Take the host's default when no provider or model was chosen.
	 *
	 * Resolvers that try several modes apply it last, so it never hides a model
	 * chosen for a later mode.
	 *
	 * @param array{ provider: string, model: string } $configured Resolved provider and model.
	 * @param string                                   $mode       Execution mode.
	 * @return array{ provider: string, model: string }
	 */
	private static function withHostDefault( array $configured, string $mode ): array {
		if ( ! empty( $configured['provider'] ) || ! empty( $configured['model'] ) ) {
			return $configured;
		}

		/**
		 * Filters the model used when neither the agent, the site nor the network chose one.
		 *
		 * @param array{ provider: string, model: string } $default Empty strings for no default.
		 * @param string                                   $mode    Execution mode.
		 */
		$default = (array) apply_filters( 'datamachine_default_model', $configured, $mode );
		if ( empty( $default['provider'] ) || empty( $default['model'] ) ) {
			return $configured;
		}

		return array(
			'provider' => sanitize_text_field( $default['provider'] ),
			'model'    => sanitize_text_field( $default['model'] ),
		);
	}

	/**
	 * Get the provider and model chosen in site or network settings for a mode.
	 *
	 * Use this when saving the result, so a host default is not stored as a choice.
	 *
	 * @param string $mode Execution mode.
	 * @return array{ provider: string, model: string }
	 */
	public static function getConfiguredModelForMode( string $mode ): array {
		// Step 1: Check per-site mode-specific override.
		$site_mode_models = self::get( 'mode_models', array() );
		$site_mode_config = $site_mode_models[ $mode ] ?? array();

		$provider = ! empty( $site_mode_config['provider'] ) ? $site_mode_config['provider'] : '';
		$model    = ! empty( $site_mode_config['model'] ) ? $site_mode_config['model'] : '';

		// Step 2: Fall back to network mode-specific override.
		if ( empty( $provider ) || empty( $model ) ) {
			$network_mode_models = NetworkSettings::get( 'mode_models', array() );
			$network_mode_config = $network_mode_models[ $mode ] ?? array();

			if ( empty( $provider ) && ! empty( $network_mode_config['provider'] ) ) {
				$provider = $network_mode_config['provider'];
			}
			if ( empty( $model ) && ! empty( $network_mode_config['model'] ) ) {
				$model = $network_mode_config['model'];
			}
		}

		// Step 3-4: Fall back to global defaults (site → network).
		if ( empty( $provider ) ) {
			$provider = self::resolve( 'default_provider', '' );
		}
		if ( empty( $model ) ) {
			$model = self::resolve( 'default_model', '' );
		}

		return array(
			'provider' => $provider,
			'model'    => $model,
		);
	}

	/**
	 * Resolve provider/model for an agent within an execution mode.
	 *
	 * Resolution order:
	 * 1. agent_config.mode_models[mode]
	 * 2. agent_config.default_provider/default_model
	 * 3. site/network mode-specific overrides
	 * 4. site/network global defaults
	 * 5. host default, see withHostDefault()
	 *
	 * @param int|null $agent_id Agent ID or null/0 for no agent-specific override.
	 * @param string   $mode     Execution mode.
	 * @return array{ provider: string, model: string }
	 */
	public static function resolveModelForAgentMode( ?int $agent_id, string $mode ): array {
		return self::withHostDefault( self::resolveConfiguredModelForAgentMode( $agent_id, $mode ), $mode );
	}

	/**
	 * Resolve the provider/model chosen for an agent within an execution mode.
	 *
	 * @param int|null $agent_id Agent ID or null/0 for no agent-specific override.
	 * @param string   $mode     Execution mode.
	 * @return array{ provider: string, model: string }
	 */
	private static function resolveConfiguredModelForAgentMode( ?int $agent_id, string $mode ): array {
		$agent_id  = (int) $agent_id;
		$cache_key = $agent_id . ':' . $mode;

		if ( isset( self::$agent_model_cache[ $cache_key ] ) ) {
			return self::$agent_model_cache[ $cache_key ];
		}

		if ( $agent_id > 0 ) {
			$agents_repo = new Agents();
			$agent       = $agents_repo->get_agent( $agent_id );
			$config      = is_array( $agent['agent_config'] ?? null ) ? $agent['agent_config'] : array();

			$mode_models = is_array( $config['mode_models'] ?? null ) ? $config['mode_models'] : array();
			$mode_config = is_array( $mode_models[ $mode ] ?? null ) ? $mode_models[ $mode ] : array();

			$provider = sanitize_text_field( $mode_config['provider'] ?? '' );
			$model    = sanitize_text_field( $mode_config['model'] ?? '' );

			if ( empty( $provider ) ) {
				$provider = sanitize_text_field( $config['default_provider'] ?? '' );
			}

			if ( empty( $model ) ) {
				$model = sanitize_text_field( $config['default_model'] ?? '' );
			}

			if ( ! empty( $provider ) && ! empty( $model ) ) {
				self::$agent_model_cache[ $cache_key ] = array(
					'provider' => $provider,
					'model'    => $model,
				);

				return self::$agent_model_cache[ $cache_key ];
			}
		}

		self::$agent_model_cache[ $cache_key ] = self::getConfiguredModelForMode( $mode );

		return self::$agent_model_cache[ $cache_key ];
	}

	/**
	 * Resolve provider/model for the first complete mode in an ordered mode set.
	 *
	 * Behavioral modes can intentionally omit model configuration and compose with
	 * an execution surface mode such as agent, pipeline, or system. Treat provider/model as
	 * an atomic pair so a provider from one mode is never combined with a model
	 * from another mode.
	 *
	 * @param int|null       $agent_id      Agent ID or null/0 for no agent-specific override.
	 * @param array<int,string> $modes      Ordered mode slugs.
	 * @param string|null    $fallback_mode Optional execution-surface fallback mode.
	 * @return array{ provider: string, model: string }
	 */
	public static function resolveModelForAgentModes( ?int $agent_id, array $modes, ?string $fallback_mode = null ): array {
		$fallback = array(
			'provider' => '',
			'model'    => '',
		);

		foreach ( $modes as $mode ) {
			$mode   = sanitize_key( (string) $mode );
			$config = self::resolveConfiguredModelForAgentMode( $agent_id, $mode );

			if ( '' !== $config['provider'] && '' !== $config['model'] ) {
				return $config;
			}

			if ( '' === $fallback['provider'] && '' === $fallback['model'] ) {
				$fallback = $config;
			}
		}

		$fallback_mode = null === $fallback_mode ? '' : sanitize_key( $fallback_mode );
		if ( '' !== $fallback_mode && ! in_array( $fallback_mode, array_map( 'sanitize_key', $modes ), true ) ) {
			$config = self::resolveConfiguredModelForAgentMode( $agent_id, $fallback_mode );
			if ( '' !== $config['provider'] && '' !== $config['model'] ) {
				return $config;
			}

			if ( '' === $fallback['provider'] && '' === $fallback['model'] ) {
				$fallback = $config;
			}
		}

		if ( '' === $fallback_mode && ! empty( $modes ) ) {
			$fallback_mode = sanitize_key( (string) end( $modes ) );
		}

		return self::withHostDefault( $fallback, $fallback_mode );
	}

	/**
	 * Get the list of known execution modes.
	 *
	 * Delegates to AgentModeRegistry which provides the canonical list of
	 * registered modes. Core modes register in bootstrap.php;
	 * extensions register via the `datamachine_agent_modes` action.
	 *
	 * @since 0.68.0 Renamed from getContexts(). Delegates to AgentModeRegistry.
	 *
	 * @return array Array of mode definitions with id, label, and description.
	 */
	public static function getAgentModes(): array {
		return \DataMachine\Engine\AI\AgentModeRegistry::get_for_settings();
	}

	/**
	 * Clear the settings cache.
	 *
	 * @return void
	 */
	public static function clearCache(): void {
		self::$cache             = null;
		self::$agent_model_cache = array();
	}

	/**
	 * Check if a value is considered "non-empty" for cascade purposes.
	 *
	 * Empty strings and empty arrays are treated as "not set", allowing
	 * the cascade to continue to the next level.
	 *
	 * @since 0.32.0
	 *
	 * @param mixed $value Value to check.
	 * @return bool
	 */
	private static function isNonEmpty( mixed $value ): bool {
		if ( null === $value ) {
			return false;
		}
		if ( '' === $value ) {
			return false;
		}
		if ( is_array( $value ) && empty( $value ) ) {
			return false;
		}
		return true;
	}
}
