<?php
/**
 * What an agent may do to automations by itself, and what a person approves first.
 *
 * Automations are flows and their pipelines. They run later, unattended, so an agent that uses one
 * of their abilities as a tool only proposes the change. This applies to agents: people, WP-CLI and
 * code that execute the abilities are not asked.
 *
 * The abilities themselves are not annotated, because WordPress picks the HTTP method of an
 * ability's REST route from its annotations.
 *
 * @package DataMachine\Engine\AI\Tools
 */

namespace DataMachine\Engine\AI\Tools;

use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use DataMachine\Abilities\HandlerAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\Automations\AutomationBuilder;
use DataMachine\Engine\Scheduling\FlowRoutines;

defined( 'ABSPATH' ) || exit;

final class AutomationToolPolicy {

	/** Everything in these needs approval unless it only reads, so a new ability does too. */
	private const CATEGORIES = array( 'datamachine-flow', 'datamachine-pipeline' );

	/** Abilities of other categories that start an automation. */
	private const RUNS = array( 'datamachine/run-flow', 'datamachine/schedule-flow', 'datamachine/execute-workflow' );

	private const READS = array(
		'datamachine/get-automation-options',
		'datamachine/get-flow-steps',
		'datamachine/get-flows',
		'datamachine/get-handler-config-fields',
		'datamachine/get-handler-detail',
		'datamachine/get-handlers',
		'datamachine/get-pipeline-steps',
		'datamachine/get-pipelines',
		'datamachine/get-step-types',
		'datamachine/list-automations',
		'datamachine/queue-list',
		'datamachine/validate-handler',
		'datamachine/validate-step-type',
	);

	/** Created for the agent that proposed it, unless that names another. */
	private const CREATES = array( 'datamachine/create-automation', 'datamachine/create-flow', 'datamachine/create-pipeline' );

	/** Whether an ability about automations changes nothing, which its REST method keeps it from saying itself. */
	public static function only_reads( string $ability ): bool {
		return in_array( $ability, self::READS, true );
	}

	public static function register(): void {
		add_filter( 'wp_agent_pending_action_handlers', array( self::class, 'handlers' ) );
	}

	/**
	 * What to add to the tool that runs an ability.
	 *
	 * @param string $ability  Ability name.
	 * @param string $category Ability category.
	 * @return array<string,mixed> Tool declaration fields.
	 */
	public static function declaration( string $ability, string $category ): array {
		if ( self::only_reads( $ability ) ) {
			return array( 'annotations' => array( 'readonly' => true ) );
		}
		if ( ! self::needsApproval( $ability, $category ) ) {
			return array();
		}
		return array(
			'action_policy'        => 'preview',
			'action_kind'          => self::kind( $ability ),
			'build_action_summary' => static fn( array $input ): string => self::summary( $ability, $input ),
		);
	}

	/** Handlers that run each ability with the input that was approved, as whoever approved it. */
	public static function handlers( array $handlers ): array {
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( ! self::needsApproval( $name, $ability->get_category() ) ) {
				continue;
			}
			$handlers[ self::kind( $name ) ] = new PendingActionHandler(
				static function ( array $input, WP_Agent_Pending_Action $action ) use ( $name ): mixed {
					$creates = in_array( $name, self::CREATES, true );
					if ( $creates && empty( $input['agent_id'] ) ) {
						$input['agent_id'] = (int) substr( (string) $action->get_agent(), strlen( 'agent:' ) );
					}
					$result = wp_get_ability( $name )->execute( $input );
					if ( $creates && is_array( $result ) ) {
						// One automation, or several made at once.
						foreach ( array_filter( array_column( array( $result, ...(array) ( $result['created'] ?? array() ) ), 'flow_id' ) ) as $flow_id ) {
							( new Flows() )->update_flow( (int) $flow_id, array( 'user_id' => get_current_user_id() ) );
						}
					}
					return $result;
				},
				array( self::class, 'canResolve' )
			);
		}
		return $handlers;
	}

	/** Whoever approves it owns it, so they need to manage flows and see the conversation it came from. */
	public static function canResolve( WP_Agent_Pending_Action $action ): bool {
		if ( ! PermissionHelper::can_manage() ) {
			return false;
		}
		$session = (string) $action->get_session_id();
		if ( '' === $session ) {
			return true;
		}
		return AutomationBuilder::canAccessSession( $session );
	}

	private static function needsApproval( string $ability, string $category ): bool {
		return str_starts_with( $ability, 'datamachine/' )
			&& ! self::only_reads( $ability )
			&& ( in_array( $category, self::CATEGORIES, true ) || in_array( $ability, self::RUNS, true ) );
	}

	private static function kind( string $ability ): string {
		return str_replace( '/', '_', $ability );
	}

	/**
	 * Says what a person is asked to approve: the change, which automation, and every setting.
	 *
	 * @param string $ability Ability name.
	 * @param array  $input   Its input.
	 */
	private static function summary( string $ability, array $input ): string {
		if ( 'datamachine/update-automation' === $ability ) {
			return AutomationBuilder::updateSummary( $input );
		}
		if ( 'datamachine/create-automation' === $ability ) {
			$proposal = AutomationBuilder::propose( $input );
			if ( ! is_wp_error( $proposal ) ) {
				return $proposal['summary'];
			}
		}
		$name = (string) ( $input['flow_config']['flow_name'] ?? $input['flow_name'] ?? $input['pipeline_name'] ?? $input['name'] ?? $input['new_name'] ?? '' );
		$what = array(
			'datamachine/add-another-automation' => 'Add the automation',
			'datamachine/create-automation'      => 'Add the automation',
			'datamachine/create-pipeline'        => 'Add the automation',
			'datamachine/create-flow'            => 'Add the automation',
			'datamachine/update-flow'            => 'Change the automation',
			'datamachine/update-flow-step'       => 'Change the automation',
			'datamachine/configure-flow-steps'   => 'Change automations',
			'datamachine/delete-flow'            => 'Delete the automation',
			'datamachine/pause-flow'             => 'Pause the automation',
			'datamachine/resume-flow'            => 'Resume the automation',
			'datamachine/run-flow'               => 'Run the automation now',
			'datamachine/schedule-flow'          => 'Schedule the automation',
			'datamachine/execute-workflow'       => 'Run these steps now',
		)[ $ability ] ?? wp_get_ability( $ability )->get_label();

		$known   = self::storedName( $input );
		$details = array();
		$steps   = $input['workflow']['steps'] ?? null;
		if ( is_array( $steps ) ) {
			$details[] = implode( ', then ', array_map( array( self::class, 'step' ), $steps ) );
			unset( $input['workflow']['steps'] );
		}
		foreach ( array( 'scheduling_config', 'flow_config' ) as $key ) {
			$schedule = 'flow_config' === $key ? ( $input[ $key ]['scheduling_config'] ?? null ) : ( $input[ $key ] ?? null );
			$when     = is_array( $schedule ) ? self::schedule( $schedule ) : '';
			if ( '' !== $when ) {
				$details[] = $when;
				if ( 'flow_config' === $key ) {
					unset( $input[ $key ]['scheduling_config']['interval'], $input[ $key ]['scheduling_config']['cron_expression'] );
				} else {
					unset( $input[ $key ]['interval'], $input[ $key ]['cron_expression'] );
				}
			}
		}
		if ( '' !== $known ) {
			unset( $input['flow_id'], $input['flow_step_id'], $input['pipeline_id'] );
			if ( $known !== $name && '' !== $name ) {
				$details[] = sprintf( 'new name “%s”', $name );
			}
		}
		unset( $input['flow_name'], $input['pipeline_name'], $input['new_name'], $input['flow_config']['flow_name'] );

		$title   = '' !== $known ? $known : $name;
		$details = array_filter( array( ...$details, self::settings( $input ) ) );
		return $what . ( '' !== $title ? " “{$title}”" : '' ) . ( $details ? ': ' . implode( '. ', $details ) : '' ) . '.';
	}

	/** The name people know an existing automation by. */
	private static function storedName( array $input ): string {
		$flow_id = (int) ( $input['flow_id'] ?? 0 );
		if ( ! $flow_id && isset( $input['flow_step_id'] ) ) {
			$flow_id = (int) substr( (string) strrchr( (string) $input['flow_step_id'], '_' ), 1 );
		}
		if ( $flow_id ) {
			return (string) ( ( new Flows() )->get_flow( $flow_id )['flow_name'] ?? '' );
		}
		return empty( $input['pipeline_id'] ) ? '' : (string) ( ( new Pipelines() )->get_pipeline( (int) $input['pipeline_id'] )['pipeline_name'] ?? '' );
	}

	/** One step: its handlers by name, and every setting. */
	private static function step( mixed $step ): string {
		if ( ! is_array( $step ) ) {
			return '?';
		}
		$handlers = new HandlerAbilities();
		$names    = array();
		foreach ( (array) ( $step['handler_slugs'] ?? $step['handler_slug'] ?? array() ) as $slug ) {
			$names[] = is_string( $slug ) ? (string) ( $handlers->getHandler( $slug )['label'] ?? $slug ) : '?';
		}
		$settings = self::settings( array_diff_key( $step, array_flip( array( 'step_type', 'handler_slug', 'handler_slugs' ) ) ) );
		return trim( (string) ( $step['step_type'] ?? '' ) . ' ' . implode( ' and ', $names ) ) . ( '' !== $settings ? " ({$settings})" : '' );
	}

	/** People can check dates, unlike a cron expression. */
	private static function schedule( array $schedule ): string {
		$interval   = (string) ( $schedule['interval'] ?? '' );
		$expression = 'cron' === $interval ? (string) ( $schedule['cron_expression'] ?? '' ) : $interval;
		if ( 'manual' === $interval ) {
			return 'Runs only when started';
		}
		if ( ! FlowRoutines::looks_like_cron_expression( $expression ) ) {
			return '';
		}
		$timezone = (string) ( $schedule['timezone'] ?? '' );
		$first    = FlowRoutines::next_cron_run( $expression, time(), $timezone );
		$second   = null === $first ? null : FlowRoutines::next_cron_run( $expression, $first, $timezone );
		$date     = static fn( int $time ): string => (string) wp_date( 'l, F j, Y \a\t g:i a', $time );
		return null === $second ? '' : sprintf( 'Runs %1$s, then %2$s, and so on', $date( $first ), $date( $second ) );
	}

	/** Every setting by name. Long text is cut, and says so; the approval's preview has all of it. */
	private static function settings( array $input ): string {
		$settings = array();
		foreach ( $input as $key => $value ) {
			if ( is_array( $value ) ) {
				$settings[] = self::settings( $value );
			} elseif ( null !== $value && '' !== $value ) {
				$text       = is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : wp_trim_words( (string) $value, 40, '…' );
				$settings[] = is_int( $key ) ? $text : str_replace( '_', ' ', $key ) . ': ' . $text;
			}
		}
		return implode( ', ', array_filter( $settings, static fn( string $setting ): bool => '' !== $setting ) );
	}
}
