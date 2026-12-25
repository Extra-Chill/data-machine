<?php
/**
 * Look up and decide pending actions where they are stored.
 *
 * @package DataMachine\Engine\AI\Actions
 */

namespace DataMachine\Engine\AI\Actions;

use DataMachine\Core\Database\Migrations\LegacyPendingActionsMigration;

use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;

defined( 'ABSPATH' ) || exit;

/**
 * Prepares the two Agents API abilities that address one action by ID.
 *
 * - An action still waiting in the retired table is imported first.
 * - A decision that names another site of the network runs on that site, once
 *   the action stored there confirms it belongs to it.
 */
final class PendingActionOrigin {

	public static function register(): void {
		add_filter( 'wp_register_ability_args', array( self::class, 'wrap_ability' ), 10, 2 );
	}

	/**
	 * Filter callback for `wp_register_ability_args`.
	 *
	 * @param mixed  $args         Ability registration arguments.
	 * @param string $ability_name Ability name.
	 * @return mixed Registration arguments.
	 */
	public static function wrap_ability( mixed $args, string $ability_name ): mixed {
		if ( ! is_array( $args ) || ! is_callable( $args['execute_callback'] ?? null )
			|| ! in_array( $ability_name, array( 'agents/get-pending-action', 'agents/resolve-pending-action' ), true ) ) {
			return $args;
		}

		$callback                 = $args['execute_callback'];
		$args['execute_callback'] = static function ( $input = array() ) use ( $callback, $ability_name ) {
			$input = is_array( $input ) ? $input : array();
			return 'agents/resolve-pending-action' === $ability_name
				? self::at_origin( $input, $callback )
				: self::imported( $input, $callback );
		};

		return $args;
	}

	/**
	 * @param array<string,mixed> $input    Ability input.
	 * @param callable            $callback Ability callback.
	 */
	private static function imported( array $input, callable $callback ): mixed {
		LegacyPendingActionsMigration::import_one( self::action_id( $input ) );
		return $callback( $input );
	}

	/**
	 * Decide an action on the site named by the WordPress blog ID in the context.
	 *
	 * The caller's site ID only says where to look. The stored action has to
	 * carry the same ID, and permissions are checked on that site.
	 *
	 * @param array<string,mixed> $input    Ability input.
	 * @param callable            $callback Ability callback.
	 */
	private static function at_origin( array $input, callable $callback ): mixed {
		$context = is_array( $input['context'] ?? null ) ? $input['context'] : array();
		$blog_id = is_array( $context['wordpress'] ?? null ) ? absint( $context['wordpress']['blog_id'] ?? 0 ) : 0;
		if ( 0 === $blog_id ) {
			return self::imported( $input, $callback );
		}

		$switch = get_current_blog_id() !== $blog_id;
		if ( $switch && ( ! is_multisite() || ! get_site( $blog_id ) ) ) {
			return self::unverified();
		}
		if ( $switch ) {
			switch_to_blog( $blog_id );
		}

		try {
			LegacyPendingActionsMigration::import_one( self::action_id( $input ) );
			$action = agents_get_pending_action_store()?->get( self::action_id( $input ), true );
			$stored = null === $action ? array() : ( PendingActionHelper::context( $action )['wordpress'] ?? array() );
			if ( null !== $action && ( ! is_array( $stored ) || absint( $stored['blog_id'] ?? 0 ) !== $blog_id ) ) {
				return self::unverified();
			}

			return $callback( $input );
		} finally {
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * @param array<string,mixed> $input Ability input.
	 */
	private static function action_id( array $input ): string {
		return is_scalar( $input['action_id'] ?? null ) ? trim( (string) $input['action_id'] ) : '';
	}

	private static function unverified(): \WP_Error {
		return new \WP_Error( 'datamachine_pending_action_origin_unverified', 'Pending action origin could not be verified.', array( 'status' => 400 ) );
	}
}
