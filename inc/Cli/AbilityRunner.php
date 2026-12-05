<?php
/**
 * Shared WP-CLI helper for executing registered abilities.
 *
 * @package DataMachine\Cli
 */

namespace DataMachine\Cli;

defined( 'ABSPATH' ) || exit;

/**
 * Executes abilities through the Abilities API boundary for CLI commands.
 */
class AbilityRunner {

	/**
	 * Execute a registered ability.
	 *
	 * @param string $ability_name Ability slug, e.g. datamachine/get-jobs.
	 * @param array  $input        Ability input.
	 * @return mixed Success payload or WP_Error.
	 */
	public static function execute( string $ability_name, array $input = array() ): mixed {
		$ability = wp_get_ability( $ability_name );
		if ( ! $ability || ! is_callable( array( $ability, 'execute' ) ) ) {
			return new \WP_Error( 'ability_not_registered', sprintf( 'Ability not registered: %s', $ability_name ), array( 'status' => 404 ) );
		}

		return $ability->execute( $input );
	}
}
