<?php
/**
 * Recurring polling fallback for comment-keyword DMs.
 *
 * When `poll_enabled` is on in the keyword-DM defaults, a recurring Action
 * Scheduler action (WP-Cron fallback when Action Scheduler is unavailable)
 * runs datamachine/instagram-keyword-dm-poll every `poll_interval` minutes.
 * The schedule is reconciled on init and whenever defaults change.
 *
 * @package    DataMachineSocials
 * @subpackage KeywordDm
 */

namespace DataMachineSocials\KeywordDm;

use DataMachineSocials\Abilities\Instagram\InstagramKeywordDmAbility;

defined( 'ABSPATH' ) || exit;

final class KeywordDmPollScheduler {

	public const HOOK  = 'datamachine_socials_instagram_keyword_dm_poll';
	public const GROUP = 'data-machine-socials';

	/** Interval option tracking what is currently scheduled. */
	private const SCHEDULED_OPTION = 'datamachine_socials_keyword_dm_poll_scheduled';

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'sync' ), 30 );
		add_action( 'datamachine_socials_keyword_dm_settings_updated', array( self::class, 'sync' ) );
		add_filter( 'cron_schedules', array( self::class, 'cronSchedules' ) ); // phpcs:ignore WordPress.WP.CronInterval -- Interval is operator-configured with a 5-minute floor.
	}

	/** Reconcile the recurring action with current settings. */
	public static function sync(): void {
		$settings = KeywordDmSettings::get_defaults();
		$wanted   = ! empty( $settings['poll_enabled'] ) ? (int) $settings['poll_interval'] : 0;
		$current  = (int) get_option( self::SCHEDULED_OPTION, 0 );

		if ( $wanted === $current && ( 0 === $wanted || self::isScheduled() ) ) {
			return;
		}

		self::unschedule();
		if ( $wanted > 0 ) {
			if ( function_exists( 'as_schedule_recurring_action' ) ) {
				as_schedule_recurring_action( time() + 60, $wanted * MINUTE_IN_SECONDS, self::HOOK, array(), self::GROUP );
			} else {
				wp_schedule_event( time() + 60, 'datamachine_keyword_dm_poll', self::HOOK );
			}
		}
		update_option( self::SCHEDULED_OPTION, $wanted, false );
	}

	/** Run one poll. */
	public static function run(): void {
		$settings = KeywordDmSettings::get_defaults();
		if ( empty( $settings['poll_enabled'] ) ) {
			return;
		}

		// Keep the legacy site scan for per-post overrides and destination filters.
		$accounts = array( '' => true );
		foreach ( MediaKeywordDmConfig::all() as $config ) {
			if ( ! empty( $config['enabled'] ) && is_string( $config['account'] ?? null ) ) {
				$accounts[ $config['account'] ] = true;
			}
		}
		$ability = new InstagramKeywordDmAbility();
		foreach ( array_keys( $accounts ) as $account ) {
			self::logResult( $account, $ability->pollConfiguredAccount( $account ) );
		}
	}

	private static function logResult( string $account, array|\WP_Error $result ): void {
		if ( is_wp_error( $result ) ) {
			do_action( 'datamachine_log', 'error', 'Instagram keyword DM poll failed', array(
				'account' => $account,
				'error'   => $result->get_error_message(),
			) );
			return;
		}

		do_action(
			'datamachine_log',
			'info',
			'Instagram keyword DM poll completed',
			array( 'account' => $account ) + array_intersect_key( $result['data'], array_flip( array( 'media_scanned', 'comments_scanned', 'sent', 'skipped', 'errors' ) ) )
		);
	}

	/**
	 * Add the WP-Cron fallback interval.
	 *
	 * @param array $schedules Cron schedules.
	 * @return array
	 */
	public static function cronSchedules( $schedules ): array {
		$minutes = (int) KeywordDmSettings::get_defaults()['poll_interval'];

		$schedules['datamachine_keyword_dm_poll'] = array(
			'interval' => $minutes * MINUTE_IN_SECONDS,
			'display'  => 'Data Machine keyword DM poll',
		);

		return $schedules;
	}

	private static function isScheduled(): bool {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return as_has_scheduled_action( self::HOOK, array(), self::GROUP );
		}

		return false !== wp_next_scheduled( self::HOOK );
	}

	private static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}
}
