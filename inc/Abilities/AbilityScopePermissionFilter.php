<?php
/**
 * Data Machine ability-scope permission lifecycle filter.
 *
 * @package DataMachine\Abilities
 */

namespace DataMachine\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Applies Data Machine agent-token ability scopes to direct WP_Ability execution.
 */
final class AbilityScopePermissionFilter {

	/** First WordPress version that applies `wp_ability_permission_result`. */
	private const NATIVE_FILTER_VERSION = '7.1-alpha';

	/**
	 * Register scope enforcement for direct ability execution.
	 *
	 * WordPress 7.1 filters every permission result. Older versions do not, so
	 * there the permission callback is wrapped while the ability registers. Only
	 * one of the two is active on any given site.
	 */
	public static function register(): void {
		if ( self::has_native_filter() ) {
			add_filter( 'wp_ability_permission_result', array( self::class, 'filter_permission_result' ), 10, 4 );
			return;
		}

		add_filter( 'wp_register_ability_args', array( self::class, 'wrap_permission_callback' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Whether core applies the permission-result filter.
	 */
	private static function has_native_filter(): bool {
		$version = $GLOBALS['wp_version'] ?? '';
		return is_string( $version ) && version_compare( $version, self::NATIVE_FILTER_VERSION, '>=' );
	}

	/**
	 * Apply the token ability scope inside an ability's permission callback.
	 *
	 * @param mixed  $args         Ability registration arguments.
	 * @param string $ability_name Ability slug.
	 * @return mixed Registration arguments.
	 */
	public static function wrap_permission_callback( $args, string $ability_name ) {
		if ( ! is_array( $args ) || ! str_starts_with( $ability_name, 'datamachine/' ) || ! is_callable( $args['permission_callback'] ?? null ) ) {
			return $args;
		}

		$callback = $args['permission_callback'];
		$category = is_string( $args['category'] ?? null ) ? $args['category'] : '';

		$args['permission_callback'] = static fn( ...$input ) => self::apply_scope( $callback( ...$input ), $ability_name, $category );

		return $args;
	}

	/**
	 * Deny direct ability execution when the active agent-token scope excludes it.
	 *
	 * @param bool|\WP_Error $permission   Permission result returned by the ability.
	 * @param string         $ability_name Ability slug.
	 * @param mixed          $input        Input passed to the ability permission check.
	 * @param object         $ability      Ability instance.
	 * @return bool|\WP_Error Permission result.
	 */
	public static function filter_permission_result( $permission, string $ability_name, $input, $ability ) {
		unset( $input );

		$category = is_object( $ability ) && method_exists( $ability, 'get_category' ) ? (string) $ability->get_category() : '';
		return self::apply_scope( $permission, $ability_name, $category );
	}

	/**
	 * Narrow a granted permission to the active agent-token ability scope.
	 *
	 * @param mixed  $permission   Permission result returned by the ability.
	 * @param string $ability_name Ability slug.
	 * @param string $category     Ability category.
	 * @return mixed Permission result.
	 */
	private static function apply_scope( $permission, string $ability_name, string $category ) {
		if ( is_wp_error( $permission ) || true !== $permission ) {
			return $permission;
		}

		if ( ! str_starts_with( $ability_name, 'datamachine/' ) ) {
			return $permission;
		}

		if ( PermissionHelper::can_use_ability( $ability_name, $category ) ) {
			return $permission;
		}

		return new \WP_Error(
			'datamachine_ability_scope_denied',
			__( 'The active agent token is not allowed to execute this Data Machine ability.', 'data-machine' ),
			array(
				'ability' => $ability_name,
				'status'  => 403,
			)
		);
	}
}
