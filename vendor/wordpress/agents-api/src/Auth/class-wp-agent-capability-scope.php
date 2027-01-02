<?php
/**
 * Scoped capability ceiling for in-process execution.
 *
 * @package AgentsAPI
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_Agent_Capability_Scope' ) ) {
	/**
	 * Bounds WordPress capability checks to a ceiling while a callback runs.
	 *
	 * Each run registers its own callbacks, so nested scopes intersect: an inner
	 * scope can narrow the outer one but never widen it.
	 */
	final class WP_Agent_Capability_Scope {

		/**
		 * Run a callback with capability checks bounded by a ceiling.
		 *
		 * The ceiling applies to checks for the current user and for the ceiling's
		 * own user. Checks about other users are unaffected.
		 *
		 * @template T
		 * @param WP_Agent_Capability_Ceiling|null $ceiling  Ceiling, or null to run unchanged.
		 * @param callable():T                     $callback Work to run inside the scope.
		 * @return T Callback result.
		 */
		public static function run( ?WP_Agent_Capability_Ceiling $ceiling, callable $callback ) {
			if ( null === $ceiling || ( ! $ceiling->has_capability_restrictions() && ! $ceiling->has_denied_capabilities() ) ) {
				return $callback();
			}

			$user_has_cap = static function ( $allcaps, $caps = array(), $args = array() ) use ( $ceiling ) {
				$allcaps   = is_array( $allcaps ) ? $allcaps : array();
				$requested = is_array( $args ) && is_string( $args[0] ?? null ) ? $args[0] : '';
				$user_id   = is_array( $args ) && is_numeric( $args[1] ?? null ) ? (int) $args[1] : 0;
				if ( ! self::applies_to( $ceiling, $user_id ) ) {
					return $allcaps;
				}

				foreach ( self::refused( $ceiling, $requested, is_array( $caps ) ? $caps : array() ) as $capability ) {
					$allcaps[ $capability ] = false;
				}
				return $allcaps;
			};

			// Multisite super admins skip user_has_cap, so refuse them while mapping.
			$map_meta_cap = static function ( $caps, $requested = '', $user_id = 0 ) use ( $ceiling ) {
				$caps    = is_array( $caps ) ? $caps : array();
				$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;
				if (
					function_exists( 'is_multisite' ) && is_multisite() && is_super_admin( $user_id )
					&& self::applies_to( $ceiling, $user_id )
					&& array() !== self::refused( $ceiling, is_string( $requested ) ? $requested : '', $caps )
				) {
					$caps[] = 'do_not_allow';
				}
				return $caps;
			};

			add_filter( 'user_has_cap', $user_has_cap, PHP_INT_MAX, 3 );
			add_filter( 'map_meta_cap', $map_meta_cap, PHP_INT_MAX, 3 );
			try {
				return $callback();
			} finally {
				remove_filter( 'map_meta_cap', $map_meta_cap, PHP_INT_MAX );
				remove_filter( 'user_has_cap', $user_has_cap, PHP_INT_MAX );
			}
		}

		/**
		 * Whether a capability check for a user falls under the ceiling.
		 *
		 * @param WP_Agent_Capability_Ceiling $ceiling Active ceiling.
		 * @param int                         $user_id User being checked.
		 */
		private static function applies_to( WP_Agent_Capability_Ceiling $ceiling, int $user_id ): bool {
			return $user_id === $ceiling->user_id
				|| ( function_exists( 'get_current_user_id' ) && get_current_user_id() === $user_id );
		}

		/**
		 * Required primitive capabilities the ceiling refuses for one check.
		 *
		 * An allow-list may name the requested capability itself (for example the
		 * meta capability `edit_post`) or the primitives it maps to. A denied
		 * capability is refused in either position.
		 *
		 * @param WP_Agent_Capability_Ceiling $ceiling   Active ceiling.
		 * @param string                      $requested Requested capability.
		 * @param array<mixed>                $caps      Primitive capabilities the check requires.
		 * @return string[] Refused primitive capabilities.
		 */
		private static function refused( WP_Agent_Capability_Ceiling $ceiling, string $requested, array $caps ): array {
			$caps   = array_values( array_filter( $caps, 'is_string' ) );
			$denied = $ceiling->denied_capabilities ?? array();
			if ( in_array( $requested, $denied, true ) ) {
				return array() === $caps ? array( $requested ) : $caps;
			}

			$requested_allowed = $ceiling->allows_capability( $requested );
			return array_values(
				array_filter(
					$caps,
					static fn( string $capability ): bool => 'exist' !== $capability
						&& ( in_array( $capability, $denied, true ) || ( ! $requested_allowed && ! $ceiling->allows_capability( $capability ) ) )
				)
			);
		}
	}
}
