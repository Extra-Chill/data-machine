<?php
/**
 * PendingAction handler registration for bundle upgrades.
 *
 * @package DataMachine\Engine\Bundle
 */

namespace DataMachine\Engine\Bundle;

use DataMachine\Engine\AI\Actions\PendingActionHandler;

defined( 'ABSPATH' ) || exit;

add_filter(
	'wp_agent_pending_action_handlers',
	static function ( array $handlers ): array {
		$handlers[ AgentBundleUpgradePendingAction::KIND ] = new PendingActionHandler(
			array( AgentBundleUpgradePendingAction::class, 'apply' ),
			static fn(): bool => current_user_can( 'manage_options' )
		);

		return $handlers;
	}
);

add_filter(
	'datamachine_agent_bundle_apply_artifact',
	static function ( $result, array $artifact, array $agent, array $context ) {
		if ( null !== $result ) {
			return $result;
		}

		return AgentBundleCoreArtifactApply::apply( $artifact, $agent, $context );
	},
	10,
	4
);
