<?php
/**
 * Rename the persisted outbound dispatch transport parameter.
 *
 * @package DataMachine\Core\Database\Flows
 */

namespace DataMachine\Core\Database\Flows;

use DataMachine\Core\Database\Migrations\Migration;

defined( 'ABSPATH' ) || exit;

final class DispatchMessageConnectorMigration extends Migration {

	public const ID = 'flows.dispatch-message-connector';

	private const PAGE_SIZE = 100;

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Rename stored dispatch_message flow params from channel to connector.';
	}

	public function inspect(): array {
		$result = $this->scan( 0 );
		return array(
			'remaining' => $result['remaining'],
			'complete'  => $result['complete'],
			'status'    => ! $result['success'] ? 'error' : ( $result['complete'] ? 'complete' : 'migration_required' ),
			'error'     => $result['error'],
		);
	}

	public function isComplete(): bool {
		return $this->inspect()['complete'];
	}

	public function apply( int $limit ): array {
		return $this->scan( max( 0, $limit ) );
	}

	/**
	 * Count exact matches and optionally update up to $limit flows.
	 *
	 * @param int $limit Maximum number of writes to attempt; zero for inspection.
	 * @return array{success:bool,complete:bool,remaining:?int,migrated:int,progress:bool,error:string}
	 */
	private function scan( int $limit ): array {
		// Instantiate in the current blog context, like the runner's per-site options.
		$flows     = new Flows();
		$after_id  = 0;
		$remaining = 0;
		$migrated  = 0;
		$error     = '';

		do {
			$rows = $flows->get_flow_config_candidates( 'dispatch_message', $after_id, self::PAGE_SIZE );
			if ( null === $rows ) {
				$remaining = null;
				$error     = 'Could not read dispatch_message flow configs.';
				break;
			}

			$has_more = count( $rows ) === self::PAGE_SIZE;
			foreach ( $rows as $row ) {
				$after_id = (int) $row['flow_id'];
				$original = $row['flow_config'];
				// Decode objects as objects to preserve empty maps and numeric keys in other steps.
				$config = json_decode( $original );
				if ( ( ! is_array( $config ) && ! $config instanceof \stdClass ) || ! self::rename_params( $config ) ) {
					continue;
				}

				if ( $limit > 0 ) {
					--$limit;
					$replacement = wp_json_encode( $config );
					if ( false !== $replacement
						&& $flows->compare_and_swap_flow_config_json( $after_id, $original, $replacement )
						&& $flows->get_flow_config_json( $after_id ) === $replacement ) {
						++$migrated;
						do_action( 'datamachine_flow_changed', $after_id );
						continue;
					}
					$error = sprintf( 'Could not update or verify dispatch_message params for flow %d.', $after_id );
				}
				++$remaining;
			}
		} while ( $has_more );

		return array(
			'success'   => '' === $error,
			'complete'  => '' === $error && 0 === $remaining,
			'remaining' => $remaining,
			'migrated'  => $migrated,
			'progress'  => $migrated > 0,
			'error'     => $error,
		);
	}

	/**
	 * Rewrite only dispatch_message steps that still have the legacy key.
	 *
	 * @param array|\stdClass $config Decoded flow config.
	 */
	private static function rename_params( array|\stdClass $config ): bool {
		$changed = false;
		$steps   = $config instanceof \stdClass ? get_object_vars( $config ) : $config;
		foreach ( $steps as $step ) {
			$settings = $step->flow_step_settings ?? null;
			$params   = $settings->params ?? null;
			if ( 'dispatch_message' !== ( $settings->task_type ?? null ) || ! $params instanceof \stdClass || ! property_exists( $params, 'channel' ) ) {
				continue;
			}

			$params->connector = $params->channel;
			unset( $params->channel );
			$changed = true;
		}

		return $changed;
	}
}
