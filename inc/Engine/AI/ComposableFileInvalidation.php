<?php
/**
 * Composable File Invalidation
 *
 * Rebuilds on-disk composable files (AGENTS.md and any others registered via
 * MemoryFileRegistry as `composable => true`) when the underlying state
 * changes. Plugin (de)activation is handled by default because it adds or
 * removes SectionRegistry entries. Plugins whose sections read live state
 * register their own state-change hooks via the
 * `datamachine_composable_invalidation_hooks` filter so files stay in sync
 * without manual `wp datamachine memory compose` runs.
 *
 * Regeneration is debounced to one run per 60 seconds so frequent-fire hooks
 * (e.g. save_post) are safe to register.
 *
 * @package DataMachine\Engine\AI
 * @since   0.75.0
 */

namespace DataMachine\Engine\AI;

defined( 'ABSPATH' ) || exit;

class ComposableFileInvalidation {

	/**
	 * Transient key guarding the 60-second debounce window.
	 */
	private const DEBOUNCE_TRANSIENT = 'datamachine_composable_regenerating';

	/**
	 * Cron event that regenerates files after an update.
	 */
	private const UPDATE_EVENT = 'datamachine_composable_regenerate_after_update';

	/**
	 * Regenerate every registered composable file, debounced.
	 *
	 * @return void
	 */
	public static function regenerate(): void {
		if ( get_transient( self::DEBOUNCE_TRANSIENT ) ) {
			return;
		}
		set_transient( self::DEBOUNCE_TRANSIENT, 1, 60 );

		if ( ! class_exists( '\DataMachine\Engine\AI\ComposableFileGenerator' ) ) {
			return;
		}

		ComposableFileGenerator::regenerate_all();
	}

	/**
	 * Wire the regeneration callback to plugin-lifecycle and plugin-declared hooks.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		$callback = array( self::class, 'regenerate' );

		add_action( 'activated_plugin', $callback );
		add_action( 'deactivated_plugin', $callback );
		add_action( 'upgrader_process_complete', array( self::class, 'queue_after_update' ) );
		add_action( self::UPDATE_EVENT, $callback );

		if ( is_multisite() ) {
			// File owners may register on init, after these hooks are wired.
			add_action( 'wp_loaded', array( self::class, 'queue_missing_snapshots' ) );
		}

		/**
		 * WordPress hook names that should trigger composable file regeneration.
		 *
		 * Plugins contributing live state to SectionRegistry callbacks register
		 * the action/filter names they fire on change. The regeneration is
		 * debounced to one run per 60 seconds.
		 *
		 * @since 0.75.0
		 *
		 * @param string[] $hooks Hook names to watch.
		 */
		$extra_hooks = apply_filters( 'datamachine_composable_invalidation_hooks', array() );
		if ( ! is_array( $extra_hooks ) ) {
			return;
		}

		foreach ( $extra_hooks as $hook ) {
			if ( is_string( $hook ) && '' !== $hook ) {
				add_action( $hook, $callback );
			}
		}
	}

	/**
	 * Regenerate in a later request, once every class comes from the updated files.
	 *
	 * The updating request still has the old version's classes in memory. Loading the new
	 * version's files next to them can stop the update with a fatal error.
	 */
	public static function queue_after_update(): void {
		if ( ! wp_next_scheduled( self::UPDATE_EVENT ) ) {
			wp_schedule_single_event( time(), self::UPDATE_EVENT );
		}
	}

	/** Queue regeneration if a convention file needs this site's first snapshot. */
	public static function queue_missing_snapshots(): void {
		foreach ( MemoryFileRegistry::get_composable() as $filename => $meta ) {
			if ( null !== MemoryFileRegistry::convention_filepath( $meta ) && ! MultisiteSectionAggregator::has_current_snapshot( $filename ) ) {
				// Run after the complete site-local plugin set has registered its
				// sections. Incomplete network aggregation leaves the root untouched.
				add_action( 'shutdown', array( self::class, 'regenerate' ) );
				break;
			}
		}
	}
}
