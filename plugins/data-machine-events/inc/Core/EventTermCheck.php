<?php
/**
 * Checks a plugin runs on the terms of an event taxonomy it owns.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Called by the daily lineup check and the lineup repair.
 *
 * Register an object with the `data_machine_events_term_checks` filter. The
 * daily check uses one object for a whole run, so it may cache what it reads.
 * If any check throws, the event keeps its terms and its lineup.
 */
interface EventTermCheck {

	/** Slug of the taxonomy. The performer taxonomy is not accepted. */
	public function taxonomy(): string;

	/**
	 * Terms that are certainly wrong. Changes nothing.
	 *
	 * @param int[] $event_ids Event post IDs.
	 * @return array<int, array[]> Rows for apply() by event ID. Their content is up to the check.
	 */
	public function removable( array $event_ids ): array;

	/**
	 * Remove the terms, recording them first so the plugin can put them back.
	 *
	 * @param array[] $rows Rows of one event from removable().
	 * @return array{removed:int, failed:int[]} Terms removed, and event IDs that failed.
	 */
	public function apply( array $rows ): array;

	/**
	 * Terms that look wrong but are only reported. Changes nothing.
	 *
	 * @param int     $event_id  Event post ID.
	 * @param array[] $removable The event's rows from removable(). Leave their terms out.
	 * @return array<int, string> Reason by term ID.
	 */
	public function suspicious( int $event_id, array $removable ): array;

	/**
	 * Whether the event's lineup is merged on purpose and must be left alone.
	 *
	 * A term that removable() returns must not protect the lineup.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function protects_lineup( int $event_id ): bool;
}
