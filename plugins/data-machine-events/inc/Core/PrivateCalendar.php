<?php
/**
 * Private Calendar
 *
 * Site-level switch for a calendar that is not for the public. One event
 * post type serves both kinds of site; the native `private` post status
 * still enforces privacy per event. This setting decides the defaults and
 * the public surfaces:
 *
 * - events created by agents and imports default to `private`, and a
 *   resolved `publish` is stored as `private`;
 * - the event post type registers non-public (no front-end queries, no
 *   archive, out of search and sitemaps);
 * - the calendar blocks render nothing, and the public REST endpoints
 *   refuse, for anyone who cannot read private events.
 *
 * A multisite runs a public events subsite with this off and an internal
 * subsite with it on.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-site private calendar setting.
 */
class PrivateCalendar {

	/** Settings option holding the `private_calendar` key. */
	const OPTION_KEY = 'data_machine_events_settings';

	/** Settings key. */
	const SETTING = 'private_calendar';

	/**
	 * Register hooks that keep derived state in step with the setting.
	 */
	public static function register(): void {
		add_action( 'update_option_' . self::OPTION_KEY, array( __CLASS__, 'on_settings_updated' ), 10, 2 );
		add_action( 'add_option_' . self::OPTION_KEY, array( __CLASS__, 'on_settings_added' ), 10, 2 );
	}

	/**
	 * Whether this site's calendar is private.
	 */
	public static function is_enabled(): bool {
		$settings = get_option( self::OPTION_KEY, array() );
		$enabled  = is_array( $settings ) && ! empty( $settings[ self::SETTING ] );

		/**
		 * Filters whether this site's event calendar is private.
		 *
		 * @param bool $enabled Value of the `private_calendar` setting.
		 */
		return (bool) apply_filters( 'data_machine_events_private_calendar', $enabled );
	}

	/**
	 * Status for an event created without an explicit status.
	 */
	public static function default_create_status(): string {
		return self::is_enabled() ? 'private' : 'publish';
	}

	/**
	 * Store a resolved `publish` as `private` on a private calendar.
	 *
	 * Drafts, pending and private statuses pass through unchanged.
	 *
	 * @param string $status Resolved post status.
	 */
	public static function constrain_status( string $status ): string {
		return ( 'publish' === $status && self::is_enabled() ) ? 'private' : $status;
	}

	/**
	 * Whether the current visitor may see the calendar's public surfaces.
	 *
	 * Always true on a public calendar. On a private calendar, only users
	 * who can read private events get the blocks, REST endpoints and ICS.
	 */
	public static function current_user_can_view(): bool {
		if ( ! self::is_enabled() ) {
			return true;
		}

		return in_array( 'private', EventVisibility::readable_statuses(), true );
	}

	/**
	 * REST permission callback for public calendar endpoints.
	 *
	 * @return true|\WP_Error
	 */
	public static function rest_permission() {
		if ( self::current_user_can_view() ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'This calendar is private.', 'data-machine-events' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Registration overrides for the event post type on a private calendar.
	 *
	 * The admin UI and authenticated REST stay on; front-end routing,
	 * archives, search and sitemaps go away.
	 *
	 * @param array $args register_post_type() arguments.
	 * @return array
	 */
	public static function post_type_args( array $args ): array {
		if ( ! self::is_enabled() ) {
			return $args;
		}

		return array_merge(
			$args,
			array(
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'has_archive'         => false,
				'show_in_nav_menus'   => false,
				'query_var'           => false,
				'rewrite'             => false,
			)
		);
	}

	/**
	 * Rebuild rewrite rules and calendar caches when the setting flips.
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $new_value New option value.
	 */
	public static function on_settings_updated( $old_value, $new_value ): void {
		$was = is_array( $old_value ) && ! empty( $old_value[ self::SETTING ] );
		$is  = is_array( $new_value ) && ! empty( $new_value[ self::SETTING ] );

		if ( $was !== $is ) {
			self::settings_flipped();
		}
	}

	/**
	 * Treat a first save that enables the setting as a flip.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Option value.
	 */
	public static function on_settings_added( $option, $value ): void {
		unset( $option );
		if ( is_array( $value ) && ! empty( $value[ self::SETTING ] ) ) {
			self::settings_flipped();
		}
	}

	/**
	 * The post type registered for this request used the old args, so
	 * drop the stored rules and let the next request rebuild them.
	 */
	private static function settings_flipped(): void {
		delete_option( 'rewrite_rules' );
		if ( class_exists( \DataMachineEvents\Blocks\Calendar\Cache\CalendarCache::class ) ) {
			\DataMachineEvents\Blocks\Calendar\Cache\CalendarCache::invalidate();
		}
	}
}
