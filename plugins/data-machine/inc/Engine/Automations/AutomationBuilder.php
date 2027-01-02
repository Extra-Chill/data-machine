<?php
/**
 * Describes and adds automations the way people talk about them.
 *
 * An automation is a flow with its pipeline. It can start by reading what is new somewhere. Then
 * either an agent is asked something, or AI follows an instruction and the result goes to a
 * destination, such as a post.
 *
 * Everything here is about the site it runs on: its settings, its time zone and what it's connected
 * to. Agents reach it through the `create_automation` tool, which asks a person first, and people
 * through the `datamachine/create-automation` ability.
 *
 * @package DataMachine\Engine\Automations
 */

namespace DataMachine\Engine\Automations;

use DataMachine\Abilities\AuthAbilities;
use DataMachine\Abilities\HandlerAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\Database\TransactionScope;
use DataMachine\Core\Network\SiteRequest;
use DataMachine\Core\Steps\FlowStepConfig;
use DataMachine\Core\Steps\FlowStepConfigFactory;
use DataMachine\Core\Steps\StepTypeMetadata;
use DataMachine\Core\Steps\WorkflowConfigFactory;
use DataMachine\Engine\Scheduling\FlowRoutines;

defined( 'ABSPATH' ) || exit;

final class AutomationBuilder {

	/** New items one message holds when the agent doesn't say. */
	private const ITEMS_PER_MESSAGE = 20;

	/** Choices of one setting shown at once. A site can have thousands of tags. */
	private const CHOICES_SHOWN = 40;

	/**
	 * Check an automation for the site this runs on, whose time zone, settings and names it uses.
	 *
	 * @param array $parameters Tool parameters. A `site` means the conversation is on another one.
	 * @return array{input:array,summary:string}|\WP_Error What would be added, with every setting.
	 */
	public static function propose( array $parameters ): array|\WP_Error {
		$error = static fn( string $message ): \WP_Error => new \WP_Error( 'invalid_automation', $message );
		$input = array();
		foreach ( array( 'name', 'instruction', 'schedule' ) as $field ) {
			$input[ $field ] = is_string( $parameters[ $field ] ?? null ) ? trim( $parameters[ $field ] ) : '';
			if ( '' === $input[ $field ] ) {
				return $error( "The {$field} is missing." );
			}
		}
		if ( isset( $parameters['site'] ) ) {
			if ( empty( $parameters['destination'] ) ) {
				return $error( 'An automation on another site needs a destination there, because you answer only in this conversation.' );
			}
			$input['site'] = home_url();
		}
		$once = self::once( $input['schedule'] );
		if ( null !== $once && $once <= time() ) {
			return $error( sprintf( 'That time has passed. It is now %s.', wp_date( 'Y-m-d H:i' ) ) );
		}
		$first  = $once ?? FlowRoutines::next_cron_run( $input['schedule'], time() );
		$second = null === $first || null !== $once ? null : FlowRoutines::next_cron_run( $input['schedule'], $first );
		if ( null === $once && null === $second ) {
			return $error( 'The schedule is neither a cron expression that repeats nor a date and time such as "2027-01-04 09:00".' );
		}

		$chosen = array();
		foreach ( array( 'source', 'destination' ) as $role ) {
			if ( empty( $parameters[ $role ] ) ) {
				continue;
			}
			$place = is_array( $parameters[ $role ] ) ? $parameters[ $role ] : array();
			$type  = is_string( $place['type'] ?? null ) ? $place['type'] : '';
			$given = is_array( $place['settings'] ?? null ) ? $place['settings'] : array();
			if ( 'destination' === $role ) {
				$given += self::defaultsHere( $type );
			} elseif ( empty( $parameters['destination'] ) ) {
				$given += array_intersect_key( array( 'max_items' => self::ITEMS_PER_MESSAGE ), self::fields( $type ) );
			}
			$settings = self::settings( $role, $type, $given );
			if ( is_wp_error( $settings ) ) {
				return $settings;
			}
			$input[ $role ]  = array(
				'type'     => $type,
				'settings' => $settings,
			);
			$chosen[ $role ] = array_intersect_key( $settings, $given );
		}
		$input['start_from_now'] = ! empty( $parameters['start_from_now'] );
		$input['paused']         = ! empty( $parameters['paused'] );
		if ( $input['start_from_now'] && ! isset( $input['source'] ) ) {
			return $error( 'Starting from now needs a source.' );
		}
		if ( ! empty( $parameters['session_id'] ) && isset( $input['destination'] ) ) {
			return $error( 'Choose either a conversation or a destination.' );
		}
		return array(
			'input'   => $input,
			'summary' => self::summary( $input, $chosen, $first, $second ),
		);
	}

	/**
	 * The options of the site this runs on.
	 *
	 * @param array $parameters Tool parameters. A `site` means it was asked from another one.
	 */
	public static function options( array $parameters ): array|\WP_Error {
		$type = is_string( $parameters['type'] ?? null ) ? trim( $parameters['type'] ) : '';
		if ( '' === $type ) {
			$listed = array();
			foreach ( array( 'source', 'destination' ) as $role ) {
				$listed[ $role . 's' ] = array();
				foreach ( self::places( $role ) as $slug => $handler ) {
					$ready                   = self::isConnected( $slug, $handler );
					$listed[ $role . 's' ][] = array(
						'type'        => $slug,
						'name'        => (string) ( $handler['label'] ?? $slug ),
						'description' => (string) ( $handler['description'] ?? '' ),
						'ready'       => $ready,
					) + ( $ready ? array() : array( 'needs' => 'An administrator has to connect an account in Data Machine first.' ) );
				}
			}
			// What other sites offer differs, so they're only named.
			$others = isset( $parameters['site'] ) ? array() : SiteRequest::sites();
			return $listed + ( $others ? array( 'other_sites' => array_values( $others ) ) : array() );
		}

		$handler = ( self::places( 'source' ) + self::places( 'destination' ) )[ $type ] ?? null;
		if ( ! $handler ) {
			return new \WP_Error( 'not_found', "There is no source or destination \"{$type}\"." );
		}
		$search   = is_string( $parameters['search'] ?? null ) ? trim( $parameters['search'] ) : '';
		$settings = array();
		$defaults = self::defaults( $type );
		foreach ( self::fields( $type ) as $key => $field ) {
			$settings[ $key ] = array_filter(
				array(
					'name'        => (string) ( $field['label'] ?? $key ),
					'type'        => (string) ( $field['type'] ?? 'text' ),
					'description' => (string) ( $field['description'] ?? '' ),
					'required'    => ! empty( $field['required'] ),
				)
			);
			if ( ! in_array( $defaults[ $key ] ?? '', array( '', array() ), true ) ) {
				$settings[ $key ]['default'] = $defaults[ $key ];
			}
			$choices = self::choices( $field );
			if ( '' !== $search && count( $choices ) > self::CHOICES_SHOWN ) {
				$choices = array_filter( $choices, static fn( string $label ): bool => false !== mb_stripos( $label, $search ) );
			}
			if ( $choices ) {
				$settings[ $key ]['choices'] = (object) array_slice( $choices, 0, self::CHOICES_SHOWN, true );
			}
			if ( count( $choices ) > self::CHOICES_SHOWN ) {
				$settings[ $key ]['more'] = sprintf( '%d more. Use search to find one.', count( $choices ) - self::CHOICES_SHOWN );
			}
		}
		return array(
			'type'     => $type,
			'ready'    => self::isConnected( $type, $handler ),
			'settings' => (object) $settings,
		);
	}

	/** The time of a single run, on this site's clock, or null when the schedule isn't one. */
	private static function once( string $schedule ): ?int {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', str_replace( 'T', ' ', $schedule ), wp_timezone() );
		// PHP moves a day that doesn't exist to the next one.
		return $date && $date->format( 'Y-m-d H:i' ) === str_replace( 'T', ' ', $schedule ) ? $date->getTimestamp() : null;
	}

	/** Check access through the conversation's own permission and membership rules. */
	public static function canAccessSession( string $session_id ): bool {
		$conversation = wp_get_ability( 'agents/get-conversation-session' );
		return $conversation && ! is_wp_error( $conversation->execute( array(
			'session_id' => $session_id,
			'limit'      => 1,
		) ) );
	}

	/**
	 * Add an automation to the site this runs on, owned by the current user.
	 *
	 * @param array  $input      Approved input.
	 * @param int    $agent_id   Agent that proposed it.
	 * @param string $session_id Conversation it answers in, when it has no destination.
	 */
	public static function add( array $input, int $agent_id, string $session_id ): array|\WP_Error {
		if ( ! PermissionHelper::can_manage() ) {
			return new \WP_Error( 'forbidden', 'You may not manage automations on this site.', array( 'status' => 403 ) );
		}
		if ( ! isset( $input['destination'] ) && '' !== $session_id && ! self::canAccessSession( $session_id ) ) {
			return new \WP_Error( 'conversation_forbidden', 'You may not use that conversation for this automation.', array( 'status' => 403 ) );
		}
		$scheduling = self::scheduling( $input['schedule'] );
		if ( is_wp_error( $scheduling ) ) {
			return $scheduling;
		}
		if ( ! empty( $input['paused'] ) ) {
			$scheduling['enabled'] = false;
		}
		$agent = ( new Agents() )->get_agent( $agent_id );
		if ( ! $agent ) {
			return new \WP_Error( 'agent_not_found', 'The agent that proposed this is gone.', array( 'status' => 404 ) );
		}
		$steps = array();
		foreach ( array( 'source', 'destination' ) as $role ) {
			if ( ! isset( $input[ $role ] ) ) {
				continue;
			}
			$type    = $input[ $role ]['type'];
			$handler = self::places( $role )[ $type ] ?? null;
			if ( ! $handler ) {
				return new \WP_Error( 'handler_not_found', "The site no longer has the {$role} \"{$type}\".", array( 'status' => 404 ) );
			}
			$steps[ $role ] = array(
				'step_type'       => $handler['type'],
				'handler_slugs'   => array( $type ),
				'handler_configs' => array( $type => $input[ $role ]['settings'] ),
			);
		}
		$work = isset( $steps['destination'] )
			? array(
				'step_type'    => 'ai',
				'user_message' => $input['instruction'],
			)
			: array(
				'step_type'          => 'message',
				'flow_step_settings' => array(
					'message'    => $input['instruction'],
					'agent'      => $agent['agent_slug'],
					'session_id' => $session_id,
				),
			);

		// Read the source before inserting anything, and do not apply the per-run item cap.
		$seen = empty( $input['start_from_now'] ) ? array() : self::readSource( $input['source'] );
		if ( is_wp_error( $seen ) ) {
			return $seen;
		}
		if ( isset( $scheduling['timestamp'] ) && $scheduling['timestamp'] <= time() ) {
			return new \WP_Error( 'time_passed', 'The time it was meant to run has passed. Ask for it again.', array( 'status' => 409 ) );
		}

		global $wpdb;
		$scope = TransactionScope::begin( $wpdb );
		$error = new \WP_Error( 'create_automation_failed', 'The automation could not be added.', array( 'status' => 500 ) );
		if ( ! $scope ) {
			return $error;
		}

		$flows     = new Flows();
		$flow_id   = 0;
		$committed = false;
		try {
			// Manual runs are also possible on paused flows. Keep the new row uncommitted
			// until the processed-item baseline is installed, not just unscheduled.
			$added = wp_get_ability( 'datamachine/create-pipeline' )->execute(
				array(
					'pipeline_name' => wp_slash( $input['name'] ),
					'agent_id'      => (int) $agent['agent_id'],
					'workflow'      => array( 'steps' => array_values( array_filter( array( $steps['source'] ?? null, $work, $steps['destination'] ?? null ) ) ) ),
					'flow_config'   => array(
						'flow_name'         => wp_slash( $input['name'] ),
						'scheduling_config' => array(
							'interval' => 'manual',
							'enabled'  => false,
						),
					),
				)
			);
			if ( is_wp_error( $added ) ) {
				return $added;
			}
			$flow_id = (int) ( $added['flow_id'] ?? 0 );
			$flow    = $flow_id ? $flows->get_flow( $flow_id ) : null;
			if ( ! $flow || count( $flow['flow_config'] ) !== count( $steps ) + 1 || ! $flows->update_flow( $flow_id, array( 'user_id' => get_current_user_id() ) ) ) {
				return $error;
			}
			if ( $seen ) {
				$source_step = reset( $flow['flow_config'] );
				$result      = self::markSeen( $source_step['flow_step_id'], $seen );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			$result = FlowRoutines::sync( $flow_id, $scheduling );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$committed = $scope->commit();
			return $committed ? self::result( $flow_id ) : $error;
		} finally {
			if ( ! $committed ) {
				$scope->rollback();
				if ( $flow_id ) {
					FlowRoutines::unschedule( $flow_id );
				}
			}
			$flows->invalidate_flow_schedules_cache();
		}
	}

	/**
	 * Read existing identities with the same dry run used to test a handler.
	 *
	 * @param array $source    `type` and `settings`.
	 * @param bool  $need_each Whether an item that can't be told apart from others is an error.
	 */
	private static function readSource( array $source, bool $need_each = true ): array|\WP_Error {
		$test = wp_get_ability( 'datamachine/test-handler' )->execute(
			array(
				'handler_slug' => $source['type'],
				'config'       => array(
					'max_items'    => 0,
					'mark_as_read' => false,
				) + $source['settings'],
				'limit'        => 0,
			)
		);
		if ( is_wp_error( $test ) ) {
			return $test;
		}
		$seen = array();
		foreach ( $test['packets'] as $packet ) {
			$metadata = $packet['metadata'];
			// `handler` is the deduplication namespace; `source_type` can be display metadata.
			$type = $metadata['handler'] ?? $metadata['source_type'] ?? '';
			$id   = $metadata['item_identifier'] ?? '';
			if ( ! is_string( $type ) || '' === $type || ! is_scalar( $id ) || '' === (string) $id ) {
				if ( ! $need_each ) {
					continue;
				}
				return new \WP_Error( 'source_identity_missing', 'This source returned an item without a stable identity; it cannot start from now.', array( 'status' => 422 ) );
			}
			$seen[ $type ][] = (string) $id;
		}
		return $seen;
	}

	/**
	 * What is there now and isn't new to an automation that starts reading in another way. Items the
	 * same source already had for it, and that it hasn't sent yet, still are.
	 *
	 * @param array      $place    New `type` and `settings`.
	 * @param array|null $source   Source step it has now.
	 * @param array      $previous Settings of that step when its type stays the same.
	 */
	private static function seenInstead( array $place, ?array $source, array $previous ): array|\WP_Error {
		$seen = self::readSource( $place, false );
		if ( is_wp_error( $seen ) || ! $source || ! $previous ) {
			return $seen;
		}
		$required = array_filter( self::fields( $place['type'] ), static fn( array $field ): bool => ! empty( $field['required'] ) );
		if ( array_intersect_key( $previous, $required ) != array_intersect_key( $place['settings'], $required ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Settings can be stored as text.
			return $seen;
		}
		$before = self::readSource( array( 'settings' => $previous ) + $place, false );
		foreach ( is_wp_error( $before ) ? array() : $before as $source_type => $ids ) {
			foreach ( array_chunk( $ids, 100 ) as $batch ) {
				$unsent = wp_get_ability( 'datamachine/processed-items-find-never-processed' )->execute(
					array(
						'flow_step_id'          => $source['flow_step_id'],
						'source_type'           => (string) $source_type,
						'candidate_identifiers' => $batch,
					)
				);
				if ( is_wp_error( $unsent ) ) {
					return $unsent;
				}
				$seen[ $source_type ] = array_values( array_diff( $seen[ $source_type ] ?? array(), $unsent['never_processed'] ) );
			}
		}
		return array_filter( $seen );
	}

	/** Only add missing processed rows, without overwriting existing history. */
	private static function markSeen( string $step_id, array $seen ): true|\WP_Error {
		foreach ( $seen as $source_type => $ids ) {
			$scope = array(
				'flow_step_id' => $step_id,
				'source_type'  => (string) $source_type,
			);
			foreach ( array_chunk( $ids, 100 ) as $batch ) {
				$missing = wp_get_ability( 'datamachine/processed-items-find-never-processed' )->execute( $scope + array( 'candidate_identifiers' => $batch ) );
				if ( is_wp_error( $missing ) ) {
					return $missing;
				}
				if ( $missing['never_processed'] ) {
					$marked = wp_get_ability( 'datamachine/mark-items-processed' )->execute( $scope + array( 'item_identifiers' => $missing['never_processed'] ) );
					if ( is_wp_error( $marked ) ) {
						return $marked;
					}
				}
			}
		}
		return true;
	}

	private static function result( int $flow_id ): array {
		return array(
			'success'  => true,
			'flow_id'  => $flow_id,
			'next_run' => FlowRoutines::next_run( $flow_id ),
		);
	}

	/** Give the approval card a plain-language account of the submitted patch. */
	public static function updateSummary( array $input ): string {
		$flow_id = (int) ( $input['flow_id'] ?? 0 );
		$flow    = PermissionHelper::can_access_flow( $flow_id ) ? ( new Flows() )->get_flow( $flow_id ) : null;
		$parts   = array( sprintf( 'Change the automation “%s”.', $flow['flow_name'] ?? '#' . $flow_id ) );
		if ( isset( $input['name'] ) ) {
			$parts[] = sprintf( 'Rename it to “%s”.', $input['name'] );
		}
		if ( isset( $input['instruction'] ) ) {
			$parts[] = sprintf( 'Change its instruction to “%s”.', wp_trim_words( $input['instruction'], 40, '…' ) );
		}
		if ( isset( $input['schedule'] ) ) {
			$parts[] = sprintf( 'Change its schedule to “%s” (site time).', $input['schedule'] );
		}
		if ( array_key_exists( 'source', $input ) ) {
			$source  = $input['source'];
			$parts[] = null === $source ? 'Remove its source.' : 'Change its source to ' . self::describe( (string) ( $source['type'] ?? '' ), (array) ( $source['settings'] ?? array() ) ) . '.';
		}
		return implode( ' ', $parts );
	}

	/** Change only the supplied fields, in place. */
	public static function update( array $input ): array|\WP_Error {
		$flow_id = (int) $input['flow_id'];
		$flows   = new Flows();
		$flow    = $flows->get_flow( $flow_id );
		if ( ! $flow ) {
			return new \WP_Error( 'flow_not_found', 'The automation was not found.', array( 'status' => 404 ) );
		}
		if ( ! PermissionHelper::can_manage() || ! PermissionHelper::can_access_flow( $flow ) ) {
			return new \WP_Error( 'forbidden', 'You may not change this automation.', array( 'status' => 403 ) );
		}

		$changes = array();
		foreach ( array( 'name', 'instruction' ) as $key ) {
			if ( isset( $input[ $key ] ) && '' === trim( $input[ $key ] ) ) {
				return new \WP_Error( 'invalid_automation', "The {$key} may not be empty.", array( 'status' => 400 ) );
			}
		}
		if ( isset( $input['name'] ) ) {
			$changes['flow_name'] = trim( $input['name'] );
		}
		$old_schedule = $flow['scheduling_config'];
		$scheduling   = null;
		if ( isset( $input['schedule'] ) ) {
			$scheduling = self::scheduling( trim( $input['schedule'] ) );
			if ( is_wp_error( $scheduling ) ) {
				return $scheduling;
			}
			$scheduling += array_diff_key( FlowRoutines::portable_desired_config( $old_schedule ), array_flip( array( 'interval', 'timestamp', 'cron_expression' ) ) );
		}

		$config  = $flow['flow_config'];
		$work_id = '';
		$source  = null;
		foreach ( self::steps( $flow ) as $step ) {
			if ( '' === $work_id && in_array( $step['step_type'], array( 'ai', 'message' ), true ) ) {
				$work_id = $step['flow_step_id'];
			}
			if ( StepTypeMetadata::isSourceIngestion( $step['step_type'] ) ) {
				if ( $source && array_key_exists( 'source', $input ) ) {
					return new \WP_Error( 'ambiguous_source', 'This automation has more than one source step.', array( 'status' => 400 ) );
				}
				$source = $step;
			}
		}
		if ( isset( $input['instruction'] ) ) {
			if ( '' === $work_id ) {
				return new \WP_Error( 'instruction_not_supported', 'This automation has no instruction step.', array( 'status' => 400 ) );
			}
			$instruction = trim( $input['instruction'] );
			if ( 'message' === $config[ $work_id ]['step_type'] ) {
				$config[ $work_id ]['flow_step_settings']['message'] = $instruction;
			} else {
				$config[ $work_id ] = FlowStepConfigFactory::withUserMessage( $config[ $work_id ], $instruction );
			}
		}

		$pipeline_config = null;
		$seen            = array();
		if ( array_key_exists( 'source', $input ) ) {
			$place = $input['source'];
			if ( null !== $place ) {
				$slug     = $place['type'];
				$provided = $place['settings'] ?? array();
				$previous = $source && FlowStepConfig::getEffectiveSlug( $source ) === $slug ? FlowStepConfig::getPrimaryHandlerConfig( $source ) : array();
				$defaults = '' !== $work_id && 'message' === $config[ $work_id ]['step_type'] ? array_intersect_key( array( 'max_items' => self::ITEMS_PER_MESSAGE ), self::fields( $slug ) ) : array();
				$settings = self::settings( 'source', $slug, $provided + array_intersect_key( $previous, self::fields( $slug ) ) + $defaults );
				if ( is_wp_error( $settings ) ) {
					$settings->add_data( array( 'status' => 400 ) );
					return $settings;
				}
				// Existing settings take precedence over defaults unless explicitly patched.
				$place['settings']  = array_intersect_key( $settings, $provided ) + $previous + $settings;
				$place['step_type'] = self::places( 'source' )[ $slug ]['type'];
				if ( $place['settings'] !== $previous ) {
					$seen = self::seenInstead( $place, $source, $previous );
					if ( is_wp_error( $seen ) ) {
						return $seen;
					}
				}
			}
			if ( $place && $source && $place['step_type'] === $source['step_type'] ) {
				// The step ID and deduplication history stay put.
				$config[ $source['flow_step_id'] ] = FlowStepConfig::getEffectiveSlug( $source ) === $place['type']
					? FlowStepConfigFactory::withHandlerConfig( $source, $place['type'], $place['settings'], true )
					: FlowStepConfigFactory::withHandlerFields(
						$source,
						array(
							'handler_slugs'   => array( $place['type'] ),
							'handler_configs' => array( $place['type'] => $place['settings'] ),
						)
					);
			} elseif ( $source || $place ) {
				$pipeline_config = self::changeSourceStep( $flow, $config, $source, $place );
				if ( is_wp_error( $pipeline_config ) ) {
					return $pipeline_config;
				}
			}
		}
		if ( $config !== $flow['flow_config'] ) {
			$changes['flow_config'] = $config;
		}
		if ( ! $changes && null === $scheduling ) {
			return self::result( $flow_id );
		}
		return self::saveUpdate( $flow_id, (int) $flow['pipeline_id'], $changes, $pipeline_config, $scheduling, $seen );
	}

	/** Change the workflow shape without replacing this flow or its remaining steps. */
	private static function changeSourceStep( array $flow, array &$config, ?array $source, ?array $place ): array|\WP_Error {
		$pipeline_id = (int) $flow['pipeline_id'];
		$pipeline    = ( new Pipelines() )->get_pipeline( $pipeline_id );
		if ( ! $pipeline || ! PermissionHelper::can_access_pipeline( $pipeline ) ) {
			return new \WP_Error( 'forbidden', 'You may not change the steps of this pipeline.', array( 'status' => 403 ) );
		}
		if ( ( new Flows() )->count_flows_for_pipeline( $pipeline_id ) > 1 ) {
			return new \WP_Error( 'shared_pipeline', 'The source step is shared with other automations. You can change its settings, but not add, remove, or change its step type here.', array( 'status' => 409 ) );
		}
		$pipeline_config = $pipeline['pipeline_config'] ?? array();
		if ( $source ) {
			unset( $config[ $source['flow_step_id'] ], $pipeline_config[ $source['pipeline_step_id'] ] );
		}
		$ordered = self::steps( array( 'flow_config' => $config ) );
		if ( $place ) {
			$workflow        = array(
				'steps' => array(
					array(
						'step_type'       => $place['step_type'],
						'handler_slugs'   => array( $place['type'] ),
						'handler_configs' => array( $place['type'] => $place['settings'] ),
					),
				),
			);
			$new_steps       = WorkflowConfigFactory::buildPersistentPipelineConfig( $workflow, $pipeline_id );
			$new_config      = WorkflowConfigFactory::buildPersistentFlowConfig( $workflow, $pipeline_id, (int) $flow['flow_id'], $new_steps );
			$config          = $new_config + $config;
			$pipeline_config = $new_steps + $pipeline_config;
			array_unshift( $ordered, reset( $new_config ) );
		}
		// The new source starts at zero; retain relative order of the other steps.
		$order = 0;
		foreach ( $ordered as $step ) {
			$step_id                               = $step['flow_step_id'];
			$config[ $step_id ]['execution_order'] = $order;
			$pipeline_config[ $step['pipeline_step_id'] ]['execution_order'] = $order++;
		}
		return $pipeline_config;
	}

	/** Apply config, what is already seen and schedule together; restore the old runtime schedule on failure. */
	private static function saveUpdate( int $flow_id, int $pipeline_id, array $changes, ?array $pipeline_config, ?array $scheduling, array $seen ): array|\WP_Error {
		global $wpdb;
		$scope = TransactionScope::begin( $wpdb );
		$error = new \WP_Error( 'update_automation_failed', 'The automation could not be changed.', array( 'status' => 500 ) );
		if ( ! $scope ) {
			return $error;
		}
		$flows            = new Flows();
		$committed        = false;
		$schedule_changed = false;
		try {
			if ( null !== $pipeline_config && ! ( new Pipelines() )->update_pipeline( $pipeline_id, array( 'pipeline_config' => $pipeline_config ) ) ) {
				return $error;
			}
			if ( $changes && ! $flows->update_flow( $flow_id, $changes ) ) {
				return $error;
			}
			if ( $seen ) {
				foreach ( self::steps( $changes ) as $step ) {
					if ( StepTypeMetadata::isSourceIngestion( $step['step_type'] ) ) {
						$result = self::markSeen( $step['flow_step_id'], $seen );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
						break;
					}
				}
			}
			if ( null !== $scheduling ) {
				$schedule_changed = true;
				$result           = FlowRoutines::sync( $flow_id, $scheduling );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			$committed = $scope->commit();
			return $committed ? self::result( $flow_id ) : $error;
		} finally {
			if ( ! $committed ) {
				$scope->rollback();
				if ( $schedule_changed ) {
					FlowRoutines::restore_runtime( $flow_id );
				}
			}
			$flows->invalidate_flow_schedules_cache();
		}
	}

	/**
	 * Add another automation to the pipeline of one, so that they share its steps. It's a copy of that
	 * one, except for what is given, and runs as the current user.
	 *
	 * @param array $input `flow_id` of the one to copy and a `name`. Optionally an `instruction`, a
	 *                     `schedule`, and `source_settings` to change by key.
	 */
	public static function addAnother( array $input ): array|\WP_Error {
		$error = static fn( string $message ): \WP_Error => new \WP_Error( 'invalid_automation', $message, array( 'status' => 400 ) );
		$name  = trim( (string) $input['name'] );
		$flow  = ( new Flows() )->get_flow( (int) $input['flow_id'] );
		if ( ! $flow ) {
			return new \WP_Error( 'flow_not_found', 'The automation to copy is gone.', array( 'status' => 404 ) );
		}
		// It runs as the same agent.
		if ( ! PermissionHelper::can_manage() || ! PermissionHelper::can_access_flow( (int) $flow['flow_id'] ) ) {
			return new \WP_Error( 'forbidden', 'You may not copy this automation.', array( 'status' => 403 ) );
		}
		if ( '' === $name ) {
			return $error( 'The name is missing.' );
		}

		$scheduling = (array) ( $flow['scheduling_config'] ?? array() );
		if ( isset( $input['schedule'] ) ) {
			$scheduling = self::scheduling( $input['schedule'] );
			if ( is_wp_error( $scheduling ) ) {
				return $scheduling;
			}
		} elseif ( 'one_time' === ( $scheduling['interval'] ?? '' ) ) {
			return $error( 'It needs a schedule, because the other one runs once.' );
		}
		$scheduling = array_intersect_key( $scheduling, array_flip( array( 'interval', 'cron_expression', 'timezone', 'timestamp' ) ) );

		$changes = array();
		foreach ( self::steps( $flow ) as $order => $step ) {
			$is_message = 'message' === $step['step_type'];
			if ( ! isset( $changes['work'] ) && ( $is_message || 'ai' === $step['step_type'] ) ) {
				$instruction     = trim( (string) ( $input['instruction'] ?? '' ) );
				$changes['work'] = array( $order, '' === $instruction ? array() : ( $is_message ? array( 'flow_step_settings' => array( 'message' => $instruction ) ) : array( 'user_message' => $instruction ) ) );
				continue;
			}
			$slug = FlowStepConfig::getHandlerSlugs( $step )[0] ?? '';
			if ( isset( $changes['source'] ) || ! isset( self::places( 'source' )[ $slug ] ) ) {
				continue;
			}
			$settings = (array) ( $input['source_settings'] ?? array() );
			$fields   = self::fields( $slug );
			$unknown  = array_diff_key( $settings, $fields );
			if ( $unknown ) {
				return $error( "\"{$slug}\" has no setting " . implode( ', ', array_keys( $unknown ) ) . '.' );
			}
			foreach ( $settings as $key => $value ) {
				if ( ! empty( $fields[ $key ]['required'] ) && in_array( $value, array( '', array() ), true ) ) {
					return $error( "\"{$slug}\" needs the setting {$key}." );
				}
			}
			$changes['source'] = array(
				$order,
				$settings ? array(
					'handler_slug'   => $slug,
					'handler_config' => $settings,
				) : array(),
			);
		}
		foreach ( array(
			'work'   => 'instruction',
			'source' => 'source_settings',
		) as $part => $key ) {
			if ( ! empty( $input[ $key ] ) && ! isset( $changes[ $part ] ) ) {
				return $error( "The other automation has nothing that takes {$key}." );
			}
		}

		// It has no schedule until all of it is as asked.
		$added = wp_get_ability( 'datamachine/duplicate-flow' )->execute(
			array(
				'source_flow_id'    => (int) $flow['flow_id'],
				'flow_name'         => $name,
				'scheduling_config' => array( 'interval' => 'manual' ),
			)
		);
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		$flow_id = (int) $added['flow_id'];
		$steps   = self::steps( (array) ( new Flows() )->get_flow( $flow_id ) );
		$result  = ( new Flows() )->update_flow( $flow_id, array( 'user_id' => get_current_user_id() ) );
		foreach ( $changes as list( $order, $change ) ) {
			if ( $change && true === $result ) {
				$changed = wp_get_ability( 'datamachine/update-flow-step' )->execute( array( 'flow_step_id' => $steps[ $order ]['flow_step_id'] ) + $change );
				$result  = is_wp_error( $changed ) ? $changed : true;
			}
		}
		if ( true === $result ) {
			$result = FlowRoutines::sync( $flow_id, $scheduling );
		}
		if ( true !== $result ) {
			wp_get_ability( 'datamachine/delete-flow' )->execute( array( 'flow_id' => $flow_id ) );
			return is_wp_error( $result ) ? $result : new \WP_Error( 'create_automation_failed', 'The automation could not be added.', array( 'status' => 500 ) );
		}
		return array(
			'success'  => true,
			'flow_id'  => $flow_id,
			'next_run' => FlowRoutines::next_run( $flow_id ),
		);
	}

	/** What a schedule people give is to the flow: a cron expression, or the time of a single run. */
	private static function scheduling( string $schedule ): array|\WP_Error {
		$once = self::once( $schedule );
		if ( null !== $once ) {
			return $once > time() ? array(
				'interval'  => 'one_time',
				'timestamp' => $once,
			) : new \WP_Error( 'invalid_automation', sprintf( 'That time has passed. It is now %s.', wp_date( 'Y-m-d H:i' ) ), array( 'status' => 400 ) );
		}
		return FlowRoutines::is_valid_cron_expression( $schedule ) ? array(
			'interval'        => 'cron',
			'cron_expression' => $schedule,
		) : new \WP_Error( 'invalid_automation', 'The schedule is neither a cron expression nor a date and time such as "2027-01-04 09:00".', array( 'status' => 400 ) );
	}

	/** @return array<int,array<string,mixed>> A flow's steps by when they run, which is the same in all flows of a pipeline. */
	private static function steps( array $flow ): array {
		$steps = array_column( array_filter( (array) ( $flow['flow_config'] ?? array() ), 'is_array' ), null, 'execution_order' );
		ksort( $steps );
		return $steps;
	}

	/**
	 * Handlers that can be a source, or a destination.
	 *
	 * @return array<string,array<string,mixed>> Handler definitions by slug.
	 */
	private static function places( string $role ): array {
		$steps = apply_filters( 'datamachine_step_types', array() );
		return array_filter(
			( new HandlerAbilities() )->getAllHandlers(),
			static function ( $handler ) use ( $steps, $role ): bool {
				$step = is_array( $handler ) ? ( $steps[ $handler['type'] ?? '' ] ?? array() ) : array();
				return ! empty( $step['uses_handler'] ) && ( 'source' === $role ) === ! empty( $step['source_ingestion'] );
			}
		);
	}

	/** @return array<string,array<string,mixed>> Settings an agent may choose. Secrets stay with the site's administrators. */
	private static function fields( string $type ): array {
		return array_filter(
			( new HandlerAbilities() )->getConfigFields( $type ),
			static fn( $field ): bool => is_array( $field ) && ! in_array( $field['type'] ?? '', array( 'section', 'password' ), true )
		);
	}

	/** What an automation sets by itself. The site's own default can be to publish, which nobody here chose. */
	private static function defaultsHere( string $type ): array {
		return isset( self::places( 'destination' )[ $type ] ) ? array_intersect_key( array( 'post_status' => 'draft' ), self::fields( $type ) ) : array();
	}

	/** @return array<string,mixed> What the settings are when nobody chooses. */
	private static function defaults( string $type ): array {
		return self::defaultsHere( $type ) + ( new HandlerAbilities() )->applyDefaults( $type, array() );
	}

	/** @return array<int|string,string> The values a setting takes, with what people call them. */
	private static function choices( array $field ): array {
		$choices = is_array( $field['options'] ?? null ) ? $field['options'] : array();
		unset( $choices['separator'] );
		return array_map( static fn( $label ): string => html_entity_decode( (string) $label ), array_filter( $choices, 'is_scalar' ) );
	}

	private static function isConnected( string $slug, array $handler ): bool {
		if ( empty( $handler['requires_auth'] ) ) {
			return true;
		}
		$account = ( new AuthAbilities() )->getProvider( $handler['auth_provider_key'] ?? $slug );
		return $account && method_exists( $account, 'is_authenticated' ) && $account->is_authenticated();
	}

	/**
	 * Every setting a source or destination runs with, or what is wrong with the ones given.
	 *
	 * @param array $given Settings by key.
	 */
	private static function settings( string $role, string $type, array $given ): array|\WP_Error {
		$error   = static fn( string $message ): \WP_Error => new \WP_Error( 'invalid_settings', $message );
		$handler = self::places( $role )[ $type ] ?? null;
		if ( ! $handler ) {
			return $error( "There is no {$role} \"{$type}\"." );
		}
		if ( ! self::isConnected( $type, $handler ) ) {
			return $error( "The {$role} \"{$type}\" has no connected account. An administrator has to connect one first." );
		}
		$fields  = self::fields( $type );
		$unknown = array_diff_key( $given, $fields );
		if ( $unknown ) {
			return $error( "\"{$type}\" has no setting " . implode( ', ', array_keys( $unknown ) ) . '.' );
		}
		foreach ( $fields as $key => $field ) {
			$value = $given[ $key ] ?? '';
			if ( ! empty( $field['required'] ) && in_array( $value, array( '', array() ), true ) ) {
				return $error( "\"{$type}\" needs the setting {$key}." );
			}
			if ( 'select' === ( $field['type'] ?? '' ) && isset( $given[ $key ] ) && ( ! is_scalar( $value ) || ! isset( self::choices( $field )[ (string) $value ] ) ) ) {
				return $error( "The setting {$key} of \"{$type}\" doesn't take that value." );
			}
		}

		$abilities = new HandlerAbilities();
		$class     = $abilities->getSettingsClass( $type );
		if ( $class && method_exists( $class, 'sanitize' ) ) {
			try {
				$clean = $class->sanitize( $given );
			} catch ( \Exception $exception ) {
				return $error( $exception->getMessage() );
			}
			// It fills in what wasn't given, where the site's own defaults come first.
			$derived = method_exists( $class, 'derived_fields' ) ? array_flip( (array) call_user_func( array( $class, 'derived_fields' ) ) ) : array();
			$given   = array_intersect_key( $clean, $given + $derived );
		}
		return $abilities->applyDefaults( $type, $given );
	}

	/**
	 * Say what a person is asked to approve. The request itself holds every setting.
	 *
	 * @param array $input  What would be added.
	 * @param array $chosen The settings that were chosen rather than left as they are, by role.
	 */
	private static function summary( array $input, array $chosen, int $first, ?int $second ): string {
		// People can check dates, unlike a cron expression.
		$when  = static fn( int $time ): string => (string) wp_date( 'l, F j, Y \a\t g:i a', $time );
		$site  = isset( $input['site'] ) ? sprintf( ' to %1$s (%2$s)', html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ), (string) preg_replace( '#^https?://#', '', $input['site'] ) ) : '';
		$runs  = null === $second ? sprintf( 'once, on %s', $when( $first ) ) : sprintf( '%1$s, then %2$s, and so on', $when( $first ), $when( $second ) );
		$parts = array( sprintf( 'Add the automation “%1$s”%2$s. It runs %3$s.', $input['name'], $site, $runs ) );
		if ( isset( $input['source'] ) ) {
			$parts[] = 'It reads what is new from ' . self::describe( $input['source']['type'], $chosen['source'] ) . '.';
			$parts[] = $input['start_from_now'] ? 'It starts from now, skipping items already available when added.' : 'Its first run can include items that are already available.';
		}
		if ( $input['paused'] ) {
			$parts[] = 'It starts paused and will not run on its schedule until resumed.';
		}
		if ( isset( $input['destination'] ) ) {
			$parts[] = 'AI follows the instruction, and the result goes to ' . self::describe( $input['destination']['type'], array_diff_key( $chosen['destination'], array( 'post_status' => 1 ) ) ) . '.';
			$status  = $input['destination']['settings']['post_status'] ?? null;
			$parts[] = match ( $status ) {
				'draft', 'pending' => 'Someone has to publish each one: they are saved as ' . ( 'draft' === $status ? 'drafts.' : 'pending review.' ),
				'private'          => 'Each one is saved as private, without anyone reviewing it first.',
				default            => 'Each one goes out without anyone reviewing it first.',
			};
		}
		return implode( ' ', $parts );
	}

	/** A source or destination by name, with the settings that were chosen for it. */
	private static function describe( string $type, array $chosen ): string {
		$fields   = self::fields( $type );
		$settings = array();
		foreach ( $chosen as $key => $value ) {
			if ( ! isset( $fields[ $key ] ) || in_array( $value, array( '', array(), null ), true ) ) {
				continue;
			}
			$text       = is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : ( is_scalar( $value ) ? ( self::choices( $fields[ $key ] )[ (string) $value ] ?? (string) $value ) : (string) wp_json_encode( $value ) );
			$settings[] = ( $fields[ $key ]['label'] ?? $key ) . ': ' . $text;
		}
		$name = (string) ( ( new HandlerAbilities() )->getHandler( $type )['label'] ?? $type );
		return $name . ( $settings ? ' (' . implode( ', ', $settings ) . ')' : '' );
	}
}
