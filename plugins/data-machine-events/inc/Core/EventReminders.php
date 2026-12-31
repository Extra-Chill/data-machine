<?php
/**
 * Event reminders as scheduled Data Machine flows.
 *
 * An event can carry reminder specs: `{offset_minutes, connector, recipient}`.
 * Each spec becomes one one-time flow on a shared "Event reminders" pipeline.
 * The flow is a single `message` step that sends through a connector, scheduled
 * through `datamachine/schedule-flow` at the event start minus the offset.
 *
 * The event is the source of truth. `sync()` reconciles the flows tracked on
 * the event against what its current specs, start time, title, venue and
 * status ask for, so every write path converges and repeating it is a no-op:
 * - a create schedules one flow per spec;
 * - a move, retitle or venue change replaces the affected flows;
 * - a trash, unpublish, removed start time or permanent delete cancels them;
 * - re-running an upsert with the same specs changes nothing.
 *
 * Flows delete themselves after their run (`datamachine_job_complete`).
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\Pipelines\Pipelines;

defined( 'ABSPATH' ) || exit;

final class EventReminders {

	/** Normalized reminder specs for an event. */
	public const SPEC_META = '_dme_reminders';

	/** Flows scheduled for an event, keyed by reminder fingerprint. */
	public const STATE_META = '_dme_reminder_flows';

	/** One row per live reminder flow, for flow → event lookup. */
	public const FLOW_META = '_dme_reminder_flow_id';

	/** Shared pipeline that holds every reminder flow on the site. */
	public const PIPELINE_OPTION = 'data_machine_events_reminder_pipeline_id';

	/** Statuses whose events are real enough to remind anyone about. */
	public const ACTIVE_STATUSES = array( 'publish', 'private', 'future' );

	public const MAX_REMINDERS = 10;

	/** Sixty days, in minutes. */
	public const MAX_OFFSET_MINUTES = 86400;

	private const STEP_TYPE = 'message';

	/**
	 * Post IDs whose flows are being changed, to ignore our own meta writes.
	 *
	 * @var array<int, true>
	 */
	private static array $syncing = array();

	/**
	 * Wire the reconcile and cleanup hooks.
	 */
	public static function register(): void {
		// After event-dates-sync (priority 10) has written the start time.
		add_action( 'save_post', array( self::class, 'on_save_post' ), 20, 2 );
		add_action( 'datamachine_event_dates_updated', array( self::class, 'sync' ), 20, 1 );
		add_action( 'before_delete_post', array( self::class, 'on_before_delete_post' ), 10, 2 );
		add_action( 'datamachine_job_complete', array( self::class, 'on_job_complete' ), 10, 1 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'on_meta_change' ), 10, 3 );
		}
	}

	/**
	 * Replace an event's reminder specs and reconcile its flows.
	 *
	 * @param int   $post_id   Event post ID.
	 * @param array $reminders Raw reminder specs.
	 * @return array|\WP_Error Normalized specs, or a validation error.
	 */
	public static function set( int $post_id, array $reminders ): array|\WP_Error {
		$normalized = self::normalize( $reminders );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		self::$syncing[ $post_id ] = true;
		try {
			if ( array() === $normalized ) {
				delete_post_meta( $post_id, self::SPEC_META );
			} else {
				update_post_meta( $post_id, self::SPEC_META, $normalized );
			}
		} finally {
			unset( self::$syncing[ $post_id ] );
		}

		self::sync( $post_id );
		return $normalized;
	}

	/**
	 * The event's stored reminder specs.
	 *
	 * @param int $post_id Event post ID.
	 * @return array<int, array{offset_minutes: int, connector: string, recipient: string}>
	 */
	public static function get( int $post_id ): array {
		$stored = get_post_meta( $post_id, self::SPEC_META, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$normalized = self::normalize( $stored );
		return is_wp_error( $normalized ) ? array() : $normalized;
	}

	/**
	 * Flows currently tracked on an event.
	 *
	 * @param int $post_id Event post ID.
	 * @return array<string, array> Entries keyed by reminder fingerprint.
	 */
	public static function scheduled( int $post_id ): array {
		$state = get_post_meta( $post_id, self::STATE_META, true );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Validate and canonicalize reminder specs.
	 *
	 * @param array $reminders Raw reminder specs.
	 * @return array|\WP_Error Specs sorted by offset with duplicates removed.
	 */
	public static function normalize( array $reminders ): array|\WP_Error {
		if ( count( $reminders ) > self::MAX_REMINDERS ) {
			return new \WP_Error( 'too_many_reminders', sprintf( 'An event can carry at most %d reminders.', self::MAX_REMINDERS ), array( 'status' => 400 ) );
		}

		$normalized = array();
		foreach ( array_values( $reminders ) as $index => $reminder ) {
			if ( ! is_array( $reminder ) ) {
				return new \WP_Error( 'invalid_reminder', sprintf( 'reminders[%d] must be an object.', $index ), array( 'status' => 400 ) );
			}

			$offset    = $reminder['offset_minutes'] ?? null;
			$connector = sanitize_key( (string) ( $reminder['connector'] ?? '' ) );
			$recipient = trim( sanitize_text_field( (string) ( $reminder['recipient'] ?? '' ) ) );

			if ( ! is_int( $offset ) && ! ( is_string( $offset ) && ctype_digit( $offset ) ) ) {
				return new \WP_Error( 'invalid_reminder', sprintf( 'reminders[%d].offset_minutes must be a whole number of minutes before the start.', $index ), array( 'status' => 400 ) );
			}
			$offset = (int) $offset;
			if ( $offset < 0 || $offset > self::MAX_OFFSET_MINUTES ) {
				return new \WP_Error( 'invalid_reminder', sprintf( 'reminders[%d].offset_minutes must be between 0 and %d.', $index, self::MAX_OFFSET_MINUTES ), array( 'status' => 400 ) );
			}
			if ( '' === $connector || '' === $recipient ) {
				return new \WP_Error( 'invalid_reminder', sprintf( 'reminders[%d] needs a connector and a recipient.', $index ), array( 'status' => 400 ) );
			}

			$spec = array(
				'offset_minutes' => $offset,
				'connector'      => $connector,
				'recipient'      => $recipient,
			);

			$normalized[ wp_json_encode( $spec ) ] = $spec;
		}

		$normalized = array_values( $normalized );
		usort(
			$normalized,
			static fn( array $a, array $b ): int => array( $b['offset_minutes'], $a['connector'], $a['recipient'] ) <=> array( $a['offset_minutes'], $b['connector'], $b['recipient'] )
		);

		return $normalized;
	}

	/**
	 * Whether the current user may send the messages these reminders ask for.
	 *
	 * Reminders go out later with the permissions of the agent that owns their
	 * flow, so whoever sets one needs to be allowed to send it themselves.
	 * Being able to edit events is not enough. Removing reminders is.
	 *
	 * @param array $reminders Normalized reminder specs.
	 * @return true|\WP_Error
	 */
	public static function authorize( array $reminders ): true|\WP_Error {
		if ( array() === $reminders || PermissionHelper::is_trusted_runtime() ) {
			return true;
		}

		$ability = wp_get_ability( 'agents/dispatch-message' );
		foreach ( $reminders as $reminder ) {
			$allowed = $ability ? $ability->check_permissions(
				array(
					'connector' => $reminder['connector'],
					'recipient' => $reminder['recipient'],
					'message'   => __( 'Event reminder', 'data-machine-events' ),
				)
			) : false;
			if ( true !== $allowed ) {
				return new \WP_Error( 'reminder_forbidden', 'You may not send messages to this recipient, so you cannot set a reminder for it.', array( 'status' => 403 ) );
			}
		}

		return true;
	}

	/**
	 * Reconcile an event's reminder flows with what it should have now.
	 *
	 * Idempotent: flows whose reminder still matches are left alone, so a
	 * re-save never reschedules or duplicates anything. A tracked flow whose
	 * fire time has passed but still matches is also left alone, so a save
	 * moments after the fire time never cancels a reminder that is about to run.
	 *
	 * @param int  $post_id Event post ID.
	 * @param bool $cancel  Cancel every reminder (the event is going away).
	 */
	public static function sync( $post_id, bool $cancel = false ): void {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || Event_Post_Type::POST_TYPE !== $post->post_type ) {
			return;
		}

		$state = self::scheduled( $post_id );
		if ( array() === $state && ( $cancel || array() === self::get( $post_id ) ) ) {
			return;
		}

		$desired = $cancel ? array() : self::desired( $post );
		$now     = time();
		$flows   = new Flows();
		$changed = false;

		foreach ( $state as $key => $entry ) {
			$flow_id = (int) ( $entry['flow_id'] ?? 0 );
			if ( isset( $desired[ $key ] ) && $flow_id > 0 && null !== $flows->get_flow( $flow_id ) ) {
				continue;
			}

			if ( $flow_id > 0 ) {
				self::delete_flow( $flow_id );
			}
			unset( $state[ $key ] );
			$changed = true;
		}

		foreach ( $desired as $key => $entry ) {
			if ( isset( $state[ $key ] ) || $entry['fire_at'] <= $now ) {
				continue;
			}

			$flow_id = self::schedule_flow( $post, $entry );
			if ( is_wp_error( $flow_id ) ) {
				do_action(
					'datamachine_log',
					'error',
					'Event reminder could not be scheduled',
					array(
						'post_id' => $post_id,
						'error'   => $flow_id->get_error_message(),
						'code'    => $flow_id->get_error_code(),
					)
				);
				continue;
			}

			$state[ $key ] = array_merge( $entry, array( 'flow_id' => $flow_id ) );
			$changed       = true;
		}

		if ( $changed ) {
			self::write_state( $post_id, $state );
		}
	}

	/**
	 * Reminders the event should have right now, keyed by fingerprint.
	 *
	 * The fingerprint covers everything the flow bakes in (fire time, connector,
	 * recipient, message), so any change to those replaces the flow.
	 *
	 * @param \WP_Post $post Event post.
	 * @return array<string, array>
	 */
	public static function desired( \WP_Post $post ): array {
		if ( ! in_array( $post->post_status, self::ACTIVE_STATUSES, true ) ) {
			return array();
		}

		$specs = self::get( $post->ID );
		$start = self::start( $post->ID );
		if ( array() === $specs || null === $start ) {
			return array();
		}

		$message = self::message( $post, $start );
		$desired = array();
		foreach ( $specs as $spec ) {
			$entry = array_merge(
				$spec,
				array(
					'fire_at' => $start->getTimestamp() - ( $spec['offset_minutes'] * MINUTE_IN_SECONDS ),
					'message' => $message,
				)
			);

			$desired[ substr( hash( 'sha256', (string) wp_json_encode( $entry ) ), 0, 16 ) ] = $entry;
		}

		return $desired;
	}

	/**
	 * The event's start as an absolute time.
	 *
	 * Stored start times are wall-clock times in the venue's timezone, or the
	 * site's when the venue has none, matching the .ics export. Resolving them
	 * through that zone keeps reminders right across DST changes.
	 *
	 * @param int $post_id Event post ID.
	 */
	public static function start( int $post_id ): ?\DateTimeImmutable {
		$dates = EventDatesTable::get( $post_id );
		$start = $dates ? (string) $dates->start_datetime : '';
		if ( '' === $start ) {
			return null;
		}

		try {
			return new \DateTimeImmutable( $start, self::timezone( $post_id ) );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Timezone the event's wall-clock times are in.
	 *
	 * @param int $post_id Event post ID.
	 */
	public static function timezone( int $post_id ): \DateTimeZone {
		$venues = wp_get_object_terms( $post_id, 'venue', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $venues ) && ! empty( $venues ) ) {
			$name = (string) get_term_meta( (int) $venues[0], '_venue_timezone', true );
			if ( '' !== $name ) {
				try {
					return new \DateTimeZone( $name );
				} catch ( \Exception $e ) {
					// Invalid venue timezone, fall back to the site's.
					unset( $e );
				}
			}
		}

		return wp_timezone();
	}

	/**
	 * Reminder text: title, local start time and venue.
	 *
	 * @param \WP_Post           $post  Event post.
	 * @param \DateTimeImmutable $start Event start.
	 */
	public static function message( \WP_Post $post, \DateTimeImmutable $start ): string {
		$title = '' !== trim( $post->post_title ) ? wp_strip_all_tags( $post->post_title ) : __( 'Untitled event', 'data-machine-events' );
		$when  = $start->format( 'D, M j \a\t g:i A T' );

		$venues = wp_get_object_terms( $post->ID, 'venue', array( 'fields' => 'names' ) );
		$venue  = ! is_wp_error( $venues ) && ! empty( $venues ) ? (string) $venues[0] : '';

		return '' === $venue
			/* translators: 1: event title, 2: local start time. */
			? sprintf( __( 'Reminder: %1$s, %2$s', 'data-machine-events' ), $title, $when )
			/* translators: 1: event title, 2: local start time, 3: venue name. */
			: sprintf( __( 'Reminder: %1$s, %2$s at %3$s', 'data-machine-events' ), $title, $when, $venue );
	}

	/**
	 * Upcoming reminders across the site, soonest first.
	 *
	 * @param int $post_id Limit to one event (0 for every event).
	 * @param int $limit   Maximum entries.
	 * @return array<int, array>
	 */
	public static function upcoming( int $post_id = 0, int $limit = 50 ): array {
		$ids = $post_id > 0
			? array( $post_id )
			: get_posts(
				array(
					'post_type'        => Event_Post_Type::POST_TYPE,
					'post_status'      => 'any',
					'fields'           => 'ids',
					'posts_per_page'   => -1,
					'no_found_rows'    => true,
					'suppress_filters' => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only events with live reminder flows carry this key.
					'meta_key'         => self::STATE_META,
				)
			);

		$entries = array();
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof \WP_Post || Event_Post_Type::POST_TYPE !== $post->post_type ) {
				continue;
			}

			foreach ( self::scheduled( $post->ID ) as $entry ) {
				$entries[] = array(
					'event_id'       => $post->ID,
					'event_title'    => $post->post_title,
					'flow_id'        => (int) ( $entry['flow_id'] ?? 0 ),
					'fire_at'        => gmdate( 'c', (int) ( $entry['fire_at'] ?? 0 ) ),
					'fire_at_unix'   => (int) ( $entry['fire_at'] ?? 0 ),
					'offset_minutes' => (int) ( $entry['offset_minutes'] ?? 0 ),
					'connector'      => (string) ( $entry['connector'] ?? '' ),
					'recipient'      => (string) ( $entry['recipient'] ?? '' ),
					'message'        => (string) ( $entry['message'] ?? '' ),
				);
			}
		}

		usort( $entries, static fn( array $a, array $b ): int => array( $a['fire_at_unix'], $a['event_id'] ) <=> array( $b['fire_at_unix'], $b['event_id'] ) );

		return array_slice( $entries, 0, max( 1, $limit ) );
	}

	/**
	 * Reconcile after a save (status, title, venue or start may have changed).
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $post    Post object.
	 */
	public static function on_save_post( $post_id, $post ): void {
		if ( $post instanceof \WP_Post && Event_Post_Type::POST_TYPE === $post->post_type && ! wp_is_post_revision( $post ) ) {
			self::sync( (int) $post_id );
		}
	}

	/**
	 * Cancel every reminder before an event is permanently deleted.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post object.
	 */
	public static function on_before_delete_post( $post_id, $post = null ): void {
		$post = $post instanceof \WP_Post ? $post : get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && Event_Post_Type::POST_TYPE === $post->post_type ) {
			self::sync( (int) $post_id, true );
		}
	}

	/**
	 * Reconcile when reminder specs are edited outside set().
	 *
	 * @param int|array $meta_id  Meta ID(s).
	 * @param int       $post_id  Post ID.
	 * @param string    $meta_key Meta key.
	 */
	public static function on_meta_change( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id );
		$post_id = (int) $post_id;
		if ( self::SPEC_META === $meta_key && ! isset( self::$syncing[ $post_id ] ) ) {
			self::sync( $post_id );
		}
	}

	/**
	 * Delete a reminder flow once its run is over.
	 *
	 * The flow is one-shot, so whatever the outcome it never runs again; the
	 * job record keeps the result. Child jobs are skipped so the flow outlives
	 * the parent job's execution.
	 *
	 * @param int $job_id Terminal job ID.
	 */
	public static function on_job_complete( $job_id ): void {
		$job = ( new Jobs() )->get_job( (int) $job_id );
		if ( ! is_array( $job ) || ! empty( $job['parent_job_id'] ) ) {
			return;
		}

		$flow_id = is_numeric( $job['flow_id'] ?? null ) ? (int) $job['flow_id'] : 0;
		if ( $flow_id <= 0 ) {
			return;
		}

		$post_ids = get_posts(
			array(
				'post_type'        => Event_Post_Type::POST_TYPE,
				'post_status'      => 'any',
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Indexed flow → event lookup, runs once per finished job.
				'meta_key'         => self::FLOW_META,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
				'meta_value'       => (string) $flow_id,
			)
		);
		if ( empty( $post_ids ) ) {
			return;
		}

		$post_id = (int) $post_ids[0];
		$state   = self::scheduled( $post_id );
		foreach ( $state as $key => $entry ) {
			if ( (int) ( $entry['flow_id'] ?? 0 ) === $flow_id ) {
				unset( $state[ $key ] );
			}
		}

		self::delete_flow( $flow_id );
		self::write_state( $post_id, $state );
	}

	/**
	 * Create and schedule one reminder flow.
	 *
	 * @param \WP_Post $post  Event post.
	 * @param array    $entry Desired reminder entry.
	 * @return int|\WP_Error Flow ID.
	 */
	private static function schedule_flow( \WP_Post $post, array $entry ): int|\WP_Error {
		$owner    = function_exists( 'datamachine_resolve_system_agent_context' ) ? datamachine_resolve_system_agent_context() : array();
		$agent_id = (int) ( $owner['agent_id'] ?? 0 );
		if ( $agent_id <= 0 ) {
			return new \WP_Error( 'reminder_owner_unavailable', 'Event reminders need a Data Machine system agent to own their flows.' );
		}

		$create   = wp_get_ability( 'datamachine/create-flow' );
		$schedule = wp_get_ability( 'datamachine/schedule-flow' );
		if ( ! $create || ! $schedule ) {
			return new \WP_Error( 'reminder_abilities_unavailable', 'Data Machine flow abilities are not available.' );
		}

		$pipeline_id = self::pipeline_id( $agent_id );
		if ( is_wp_error( $pipeline_id ) ) {
			return $pipeline_id;
		}

		$created = self::run_as_agent(
			$agent_id,
			static fn() => $create->execute(
				array(
					'pipeline_id'       => $pipeline_id,
					'agent_id'          => $agent_id,
					'flow_name'         => sprintf( 'Reminder: %s (%d min before)', $post->post_title, $entry['offset_minutes'] ),
					'scheduling_config' => array( 'interval' => 'manual' ),
					'step_configs'      => array(
						self::STEP_TYPE => array(
							'handler_config' => array(
								'connector' => $entry['connector'],
								'recipient' => $entry['recipient'],
								'message'   => $entry['message'],
							),
						),
					),
				)
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$flow_id = (int) ( $created['flow_id'] ?? 0 );
		if ( $flow_id <= 0 || empty( $created['success'] ) || ! empty( $created['config_errors'] ) ) {
			if ( $flow_id > 0 ) {
				self::delete_flow( $flow_id );
			}
			return new \WP_Error( 'reminder_flow_create_failed', (string) ( $created['error'] ?? 'The reminder flow could not be created.' ) );
		}

		$scheduled = self::run_as_agent(
			$agent_id,
			static fn() => $schedule->execute(
				array(
					'flow_id'               => $flow_id,
					'interval_or_timestamp' => (int) $entry['fire_at'],
				)
			)
		);
		if ( is_wp_error( $scheduled ) || empty( $scheduled['success'] ) ) {
			self::delete_flow( $flow_id );
			return is_wp_error( $scheduled )
				? $scheduled
				: new \WP_Error( 'reminder_schedule_failed', (string) ( $scheduled['error'] ?? 'The reminder could not be scheduled.' ) );
		}

		return $flow_id;
	}

	/**
	 * The shared reminder pipeline, created on first use.
	 *
	 * @param int $agent_id Owning agent.
	 * @return int|\WP_Error Pipeline ID.
	 */
	private static function pipeline_id( int $agent_id ): int|\WP_Error {
		$pipeline_id = (int) get_option( self::PIPELINE_OPTION, 0 );
		if ( $pipeline_id > 0 && null !== ( new Pipelines() )->get_pipeline( $pipeline_id ) ) {
			return $pipeline_id;
		}

		$ability = wp_get_ability( 'datamachine/create-pipeline' );
		if ( ! $ability ) {
			return new \WP_Error( 'reminder_abilities_unavailable', 'Data Machine pipeline abilities are not available.' );
		}

		$created     = self::run_as_agent(
			$agent_id,
			static fn() => $ability->execute(
				array(
					'pipeline_name' => 'Event reminders',
					'agent_id'      => $agent_id,
					'steps'         => array(
						array(
							'step_type' => self::STEP_TYPE,
							'label'     => 'Send event reminder',
						),
					),
				)
			)
		);
		$pipeline_id = is_array( $created ) ? (int) ( $created['pipeline_id'] ?? 0 ) : 0;
		if ( $pipeline_id <= 0 ) {
			return is_wp_error( $created ) ? $created : new \WP_Error( 'reminder_pipeline_create_failed', 'The event reminders pipeline could not be created.' );
		}

		update_option( self::PIPELINE_OPTION, $pipeline_id, false );
		return $pipeline_id;
	}

	/**
	 * Delete a reminder flow and its pending run.
	 *
	 * @param int $flow_id Flow ID.
	 */
	private static function delete_flow( int $flow_id ): void {
		$ability = wp_get_ability( 'datamachine/delete-flow' );
		if ( ! $ability ) {
			return;
		}

		// The flow's own agent, which may no longer be the site's system agent.
		$flow = ( new Flows() )->get_flow( $flow_id );
		if ( null === $flow ) {
			return;
		}

		$deleted = self::run_as_agent( (int) ( $flow['agent_id'] ?? 0 ), static fn() => $ability->execute( array( 'flow_id' => $flow_id ) ) );
		if ( is_wp_error( $deleted ) ) {
			do_action(
				'datamachine_log',
				'error',
				'Event reminder flow could not be deleted',
				array(
					'flow_id' => $flow_id,
					'error'   => $deleted->get_error_message(),
					'code'    => $deleted->get_error_code(),
				)
			);
		}
	}

	/**
	 * Manage reminder flows with the permissions of the agent that owns them.
	 *
	 * Reminders are also saved by imports and background jobs, which have no
	 * logged-in user. The agent's owner can manage its flows on any network,
	 * including one whose sites are kept apart.
	 *
	 * @param int      $agent_id Agent that owns the flow.
	 * @param callable $callback Work to run.
	 * @return mixed Callback return value.
	 */
	private static function run_as_agent( int $agent_id, callable $callback ) {
		$agent    = $agent_id > 0 ? ( new Agents() )->get_agent( $agent_id ) : null;
		$owner_id = (int) ( $agent['owner_id'] ?? 0 );
		if ( $owner_id <= 0 ) {
			return PermissionHelper::run_as_system( $callback );
		}

		return PermissionHelper::run_as_agent_context( $agent_id, $owner_id, $callback, WP_Agent_Execution_Principal::REQUEST_CONTEXT_RUNTIME );
	}

	/**
	 * Persist the tracked flows and the flow → event lookup rows.
	 *
	 * @param int   $post_id Event post ID.
	 * @param array $state   Entries keyed by reminder fingerprint.
	 */
	private static function write_state( int $post_id, array $state ): void {
		self::$syncing[ $post_id ] = true;
		try {
			delete_post_meta( $post_id, self::FLOW_META );
			if ( array() === $state ) {
				delete_post_meta( $post_id, self::STATE_META );
				return;
			}

			update_post_meta( $post_id, self::STATE_META, $state );
			foreach ( $state as $entry ) {
				add_post_meta( $post_id, self::FLOW_META, (string) (int) $entry['flow_id'] );
			}
		} finally {
			unset( self::$syncing[ $post_id ] );
		}
	}
}
