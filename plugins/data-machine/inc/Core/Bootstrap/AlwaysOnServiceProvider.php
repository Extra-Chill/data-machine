<?php
/**
 * Always-on WordPress host service provider.
 *
 * @package DataMachine\Core\Bootstrap
 */

namespace DataMachine\Core\Bootstrap;

defined( 'ABSPATH' ) || exit;

/**
 * Registers host integrations required even when the full runtime is gated off.
 */
final class AlwaysOnServiceProvider {

	/**
	 * Load Action Scheduler and register lightweight WordPress hooks.
	 */
	public static function register_scheduler(): void {
		$plugin_root = dirname( __DIR__, 3 );

		if ( ! class_exists( 'ActionScheduler' ) ) {
			require_once $plugin_root . '/vendor/woocommerce/action-scheduler/action-scheduler.php';
		}

		add_action(
			'action_scheduler_init',
			array( \DataMachine\Core\ActionScheduler\GroupRegistrar::class, 'ensureDataMachineGroupIfStale' ),
			0
		);

		// Bounded data migrations run only from this background action (and
		// WP-CLI); requests just enqueue it while work remains.
		\DataMachine\Core\Database\Migrations\MigrationRunner::register();

		if ( function_exists( 'wp_installing' ) && wp_installing() ) {
			add_action( 'wp_loaded', array( self::class, 'skip_action_scheduler_migration_during_install' ), 0 );
		}
	}

	/**
	 * Register lightweight WordPress host hooks.
	 */
	public static function register_wordpress_hooks(): void {
		add_action( 'transition_post_status', array( \DataMachine\Core\WordPress\EmailSourcePublicationReply::class, 'onTransition' ), 10, 3 );
		add_filter( 'upload_mimes', array( self::class, 'allow_json_upload' ) );
		// Proactive OAuth refresh events need their provider listeners built before cron runs.
		\DataMachine\Core\OAuth\ProactiveRefreshCron::register();
		add_action( 'update_option_datamachine_settings', array( \DataMachine\Core\PluginSettings::class, 'clearCache' ) );
		// Front-end requests skip the full runtime; fill empty image alt from attachment meta at render.
		add_filter( 'render_block_core/image', array( \DataMachine\Abilities\Media\AltTextContentSync::class, 'filterImageBlock' ), 10, 2 );
	}

	/**
	 * Prevent Action Scheduler migration during WordPress test installation.
	 */
	public static function skip_action_scheduler_migration_during_install(): void {
		if ( ! class_exists( '\Action_Scheduler\Migration\Controller' ) ) {
			return;
		}

		remove_action( 'wp_loaded', array( \Action_Scheduler\Migration\Controller::instance(), 'schedule_migration' ) );
	}

	/**
	 * Permit JSON uploads used by Data Machine import surfaces.
	 *
	 * @param array<string, string> $mimes Allowed MIME types.
	 * @return array<string, string>
	 */
	public static function allow_json_upload( array $mimes ): array {
		$mimes['json'] = 'application/json';
		return $mimes;
	}
}
