<?php
/**
 * Turn stored `agent_message` steps and `dispatch_message` tasks into `message` steps.
 *
 * @package DataMachine\Core\Database\Flows
 */

namespace DataMachine\Core\Database\Flows;

use DataMachine\Core\Database\Migrations\Migration;
use DataMachine\Core\Database\Pipelines\Pipelines;

defined( 'ABSPATH' ) || exit;

final class MessageStepMigration extends Migration {

	public const ID = 'flows.message-step';

	private const PAGE_SIZE = 100;

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Turn agent_message steps and dispatch_message tasks into message steps.';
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
	 * Count the pipelines and flows with old steps and optionally rewrite up to $limit of them.
	 *
	 * @param int $limit Maximum number of writes to attempt; zero for inspection.
	 * @return array{success:bool,complete:bool,remaining:?int,migrated:int,progress:bool,error:string}
	 */
	private function scan( int $limit ): array {
		// Instantiate in the current blog context, like the runner's per-site options.
		$flows     = new Flows();
		$pipelines = new Pipelines();
		$remaining = 0;
		$migrated  = 0;
		$error     = '';

		foreach ( array( 'pipeline', 'flow' ) as $kind ) {
			$after_id = 0;
			do {
				$rows = self::read_page( $kind, ( 'flow' === $kind ? $flows : $pipelines )->get_table_name(), $after_id );
				if ( null === $rows ) {
					return array(
						'success'   => false,
						'complete'  => false,
						'remaining' => null,
						'migrated'  => $migrated,
						'progress'  => $migrated > 0,
						'error'     => "Could not read {$kind} configurations.",
					);
				}

				$has_more = count( $rows ) === self::PAGE_SIZE;
				foreach ( $rows as $row ) {
					$after_id = (int) $row['id'];
					// Decode objects as objects to preserve empty maps and numeric keys in other steps.
					$config = json_decode( $row['config'] );
					$steps  = self::rewrite( $config );
					if ( array() === $steps ) {
						continue;
					}
					if ( $limit > 0 ) {
						--$limit;
						$saved = 'flow' === $kind
							? self::rewrite_pipeline_of_flow( $pipelines, $flows, (int) $row['pipeline_id'], $steps )
								&& $flows->compare_and_swap_flow_config_json( $after_id, $row['config'], (string) wp_json_encode( $config ) )
							: $pipelines->compare_and_swap_pipeline_config( $after_id, $row['config'], (array) $config );
						if ( $saved ) {
							++$migrated;
							if ( 'flow' === $kind ) {
								do_action( 'datamachine_flow_changed', $after_id );
							}
							continue;
						}
						$error = sprintf( 'Could not update the message steps of %s %d.', $kind, $after_id );
					}
					++$remaining;
				}
			} while ( $has_more );
		}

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
	 * Read the next pipelines or flows that mention an old name; the decoded steps decide.
	 *
	 * @return list<array{id:string,pipeline_id:string,config:string}>|null Rows, or null on database error.
	 */
	private static function read_page( string $kind, string $table, int $after_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration reads must see current data.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT %i AS id, pipeline_id, %i AS config FROM %i WHERE %i > %d AND ( INSTR( %i, %s ) > 0 OR INSTR( %i, %s ) > 0 ) ORDER BY %i ASC LIMIT %d',
				$kind . '_id',
				$kind . '_config',
				$table,
				$kind . '_id',
				$after_id,
				$kind . '_config',
				'"agent_message"',
				$kind . '_config',
				'"dispatch_message"',
				$kind . '_id',
				self::PAGE_SIZE
			),
			ARRAY_A
		);
		/** @var list<array{id:string,pipeline_id:string,config:string}>|null $rows */
		return is_array( $rows ) && '' === $wpdb->last_error ? $rows : null;
	}

	/**
	 * Rewrite the old steps of a decoded configuration in place.
	 *
	 * @param mixed $config Decoded flow or pipeline configuration.
	 * @return list<string> Pipeline step IDs of the rewritten steps.
	 */
	private static function rewrite( mixed $config ): array {
		$ids   = array();
		$steps = $config instanceof \stdClass ? get_object_vars( $config ) : $config;
		foreach ( is_array( $steps ) ? $steps : array() as $key => $step ) {
			if ( ! $step instanceof \stdClass || ! self::is_old( $step ) ) {
				continue;
			}
			if ( 'system_task' === $step->step_type ) {
				if ( isset( $step->flow_step_settings ) ) {
					$step->flow_step_settings = self::settings_from_task( $step->flow_step_settings->params ?? null );
				}
				unset( $step->handler_config );
			}
			$step->step_type = 'message';
			$ids[]           = (string) ( $step->pipeline_step_id ?? $key );
		}
		return $ids;
	}

	private static function is_old( \stdClass $step ): bool {
		$type = $step->step_type ?? '';
		$task = $step->flow_step_settings->task_type ?? $step->handler_config->task ?? '';
		return 'agent_message' === $type || ( 'system_task' === $type && 'dispatch_message' === $task );
	}

	/** Fields the step doesn't name itself go to the connector as options. */
	private static function settings_from_task( mixed $params ): \stdClass {
		$settings = new \stdClass();
		$options  = array();
		foreach ( $params instanceof \stdClass ? get_object_vars( $params ) : array() as $name => $value ) {
			$name = array(
				'channel'         => 'connector',
				'conversation_id' => 'session_id',
			)[ $name ] ?? $name;
			if ( in_array( $name, array( 'connector', 'recipient', 'message', 'session_id' ), true ) ) {
				$settings->$name = $value;
			} else {
				$options[ $name ] = $value;
			}
		}
		if ( array() !== $options ) {
			$settings->options = $options;
		}
		return $settings;
	}

	/**
	 * Give the pipeline's own copy of these steps the new type, unless another flow runs a different task in one.
	 *
	 * The pipeline doesn't always say which task a step runs, so its flows decide.
	 *
	 * @param list<string> $step_ids Pipeline step IDs.
	 */
	private static function rewrite_pipeline_of_flow( Pipelines $pipelines, Flows $flows, int $pipeline_id, array $step_ids ): bool {
		$json   = $pipelines->get_pipeline_config_json( $pipeline_id );
		$config = null === $json ? null : json_decode( $json );
		$steps  = $config instanceof \stdClass ? get_object_vars( $config ) : $config;
		$stale  = array();
		foreach ( is_array( $steps ) ? $steps : array() as $key => $step ) {
			$id = (string) ( $step->pipeline_step_id ?? $key );
			if ( $step instanceof \stdClass && 'system_task' === ( $step->step_type ?? '' ) && in_array( $id, $step_ids, true ) ) {
				$stale[ $id ] = $step;
			}
		}
		if ( array() === $stale ) {
			return true;
		}

		foreach ( $flows->get_flows_for_pipeline( $pipeline_id ) as $flow ) {
			foreach ( $flow['flow_config'] as $step ) {
				if ( 'system_task' === ( $step['step_type'] ?? '' ) && 'dispatch_message' !== ( $step['flow_step_settings']['task_type'] ?? '' ) ) {
					unset( $stale[ $step['pipeline_step_id'] ?? '' ] );
				}
			}
		}
		foreach ( $stale as $step ) {
			$step->step_type = 'message';
		}
		return array() === $stale || $pipelines->compare_and_swap_pipeline_config( $pipeline_id, (string) $json, (array) $config );
	}
}
