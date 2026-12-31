<?php
/**
 * Event reminder abilities.
 *
 * - `data-machine-events/set-event-reminders` replaces an event's reminders
 *   and schedules, reschedules or cancels their flows.
 * - `data-machine-events/list-event-reminders` lists scheduled reminders,
 *   soonest first.
 *
 * @package DataMachineEvents\Abilities
 */

namespace DataMachineEvents\Abilities;

use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventReminders;

defined( 'ABSPATH' ) || exit;

class EventReminderAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		add_action( 'wp_abilities_api_init', array( $this, 'registerAbilities' ) );
		self::$registered = true;
	}

	/**
	 * JSON schema for one reminder spec, shared with the upsert ability.
	 */
	public static function reminderSchema(): array {
		return array(
			'type'        => 'array',
			'maxItems'    => EventReminders::MAX_REMINDERS,
			'description' => __( 'Reminders sent before the event starts through an agents/dispatch-message connector. Each becomes a scheduled one-time flow; moving, cancelling or deleting the event keeps them in step. Pass an empty array to remove all reminders.', 'data-machine-events' ),
			'items'       => array(
				'type'       => 'object',
				'required'   => array( 'offset_minutes', 'connector', 'recipient' ),
				'properties' => array(
					'offset_minutes' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'maximum'     => EventReminders::MAX_OFFSET_MINUTES,
						'description' => __( 'Minutes before the start to send the reminder (60 = one hour before).', 'data-machine-events' ),
					),
					'connector'      => array(
						'type'        => 'string',
						'description' => __( 'Registered dispatch-message connector ID.', 'data-machine-events' ),
					),
					'recipient'      => array(
						'type'        => 'string',
						'description' => __( 'Connector-specific recipient, e.g. a thread or channel ID.', 'data-machine-events' ),
					),
				),
			),
		);
	}

	/**
	 * Register both abilities.
	 */
	public function registerAbilities(): void {
		$entry = array(
			'type'       => 'object',
			'properties' => array(
				'event_id'       => array( 'type' => 'integer' ),
				'event_title'    => array( 'type' => 'string' ),
				'flow_id'        => array( 'type' => 'integer' ),
				'fire_at'        => array( 'type' => 'string' ),
				'fire_at_unix'   => array( 'type' => 'integer' ),
				'offset_minutes' => array( 'type' => 'integer' ),
				'connector'      => array( 'type' => 'string' ),
				'recipient'      => array( 'type' => 'string' ),
				'message'        => array( 'type' => 'string' ),
			),
		);

		wp_register_ability(
			'data-machine-events/set-event-reminders',
			array(
				'label'               => __( 'Set Event Reminders', 'data-machine-events' ),
				'description'         => __( 'Replace the reminders on an event. Each reminder is sent offset_minutes before the start through a dispatch-message connector, at the right local time including DST. Calling it again with the same reminders changes nothing.', 'data-machine-events' ),
				'category'            => AbilityCategories::EVENTS,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'event_id', 'reminders' ),
					'properties' => array(
						'event_id'  => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'data-machine-events' ),
						),
						'reminders' => self::reminderSchema(),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'   => array( 'type' => 'boolean' ),
						'event_id'  => array( 'type' => 'integer' ),
						'reminders' => array( 'type' => 'array' ),
						'scheduled' => array(
							'type'  => 'array',
							'items' => $entry,
						),
					),
				),
				'execute_callback'    => array( $this, 'executeSet' ),
				'permission_callback' => AbilityPermissions::canWrite(),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'data-machine-events/list-event-reminders',
			array(
				'label'               => __( 'List Event Reminders', 'data-machine-events' ),
				'description'         => __( 'List scheduled event reminders, soonest first, optionally for one event.', 'data-machine-events' ),
				'category'            => AbilityCategories::EVENTS,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Only this event.', 'data-machine-events' ),
						),
						'limit'    => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 200,
							'default' => 50,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'reminders' => array(
							'type'  => 'array',
							'items' => $entry,
						),
					),
				),
				'execute_callback'    => array( $this, 'executeList' ),
				// Reminders name their recipients, so listing them is a write-level read.
				'permission_callback' => AbilityPermissions::canWrite(),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Replace an event's reminders.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function executeSet( array $input ): array|\WP_Error {
		$event_id = (int) ( $input['event_id'] ?? 0 );
		$post     = $event_id > 0 ? get_post( $event_id ) : null;
		if ( ! $post instanceof \WP_Post || Event_Post_Type::POST_TYPE !== $post->post_type ) {
			return new \WP_Error( 'event_not_found', 'Event not found.', array( 'status' => 404 ) );
		}

		$reminders = EventReminders::normalize( is_array( $input['reminders'] ?? null ) ? $input['reminders'] : array() );
		if ( is_wp_error( $reminders ) ) {
			return $reminders;
		}
		$allowed = EventReminders::authorize( $reminders );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$reminders = EventReminders::set( $event_id, $reminders );
		if ( is_wp_error( $reminders ) ) {
			return $reminders;
		}

		return array(
			'success'   => true,
			'event_id'  => $event_id,
			'reminders' => $reminders,
			'scheduled' => EventReminders::upcoming( $event_id, EventReminders::MAX_REMINDERS ),
		);
	}

	/**
	 * List scheduled reminders.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public function executeList( array $input ): array {
		return array(
			'reminders' => EventReminders::upcoming( (int) ( $input['event_id'] ?? 0 ), (int) ( $input['limit'] ?? 50 ) ),
		);
	}
}
