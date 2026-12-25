<?php
/**
 * The registered event term checks, called safely.
 *
 * Filters:
 *
 *  - `data_machine_events_term_checks` ( EventTermCheck[] $checks = array() )
 *    — checks for event taxonomies. Other entries are dropped. Each taxonomy
 *    has one check; a later entry replaces an earlier one. A check for the
 *    performer taxonomy is dropped, because only the lineup rules may remove
 *    performers.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Logs and counts a check that throws, so callers can leave the event alone.
 */
final class EventTermChecks {

	/** @var array<string, EventTermCheck> Checks by taxonomy. */
	private array $checks = array();

	private int $failures = 0;

	/** Checks registered through the filter. */
	public static function registered(): self {
		$checks  = new self();
		$entries = apply_filters( 'data_machine_events_term_checks', array() );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( ! $entry instanceof EventTermCheck ) {
				continue;
			}
			$taxonomy = (string) $checks->guard( get_class( $entry ), array(), static fn(): string => $entry->taxonomy() );
			if ( '' !== $taxonomy && ! EventPerformers::isTaxonomy( $taxonomy ) ) {
				$checks->checks[ $taxonomy ] = $entry;
			}
		}
		return $checks;
	}

	/** @return string[] Taxonomies that have a check. */
	public function taxonomies(): array {
		return array_keys( $this->checks );
	}

	/**
	 * Certain removals of the given events.
	 *
	 * @param int[] $event_ids Event post IDs.
	 * @return array<string, array<int, array[]>>|null Rows by taxonomy and event ID, or null when a check failed.
	 */
	public function removable( array $event_ids ): ?array {
		return $this->collect(
			$event_ids,
			// Malformed rows count as a failed check too.
			static fn( EventTermCheck $check ): array => array_map( static fn( array $rows ): array => $rows, $check->removable( $event_ids ) )
		);
	}

	/**
	 * Remove certain terms of one event.
	 *
	 * @param string  $taxonomy Taxonomy.
	 * @param int     $event_id Event post ID.
	 * @param array[] $rows     The event's rows from removable().
	 * @return array{removed:int, failed:int[]}|null Null when the check failed.
	 */
	public function apply( string $taxonomy, int $event_id, array $rows ): ?array {
		return $this->guard( $taxonomy, array( $event_id ), fn(): array => $this->checks[ $taxonomy ]->apply( $rows ) );
	}

	/**
	 * Suspicious terms of one event.
	 *
	 * @param int                    $event_id  Event post ID.
	 * @param array<string, array[]> $removable The event's rows from removable() by taxonomy.
	 * @return array<string, array<int, string>>|null Reason by taxonomy and term ID, or null when a check failed.
	 */
	public function suspicious( int $event_id, array $removable ): ?array {
		return $this->collect(
			array( $event_id ),
			static fn( EventTermCheck $check, string $taxonomy ): array => $check->suspicious( $event_id, $removable[ $taxonomy ] ?? array() )
		);
	}

	/**
	 * Taxonomies whose check says the lineup must be left alone.
	 *
	 * @param int $event_id Event post ID.
	 * @return string[]|null Null when a check failed.
	 */
	public function protecting( int $event_id ): ?array {
		$protects = $this->collect( array( $event_id ), static fn( EventTermCheck $check ): bool => $check->protects_lineup( $event_id ) );
		return null === $protects ? null : array_keys( $protects );
	}

	/** Number of checks that threw since the last call. */
	public function take_failures(): int {
		$failures       = $this->failures;
		$this->failures = 0;
		return $failures;
	}

	/**
	 * Ask every check, stopping at the first that throws.
	 *
	 * @param int[]    $event_ids Event post IDs, for the log.
	 * @param callable $ask       Receives the check and its taxonomy.
	 * @return array<string, mixed>|null Non-empty answers by taxonomy, or null when a check failed.
	 */
	private function collect( array $event_ids, callable $ask ): ?array {
		$answers = array();
		foreach ( $this->checks as $taxonomy => $check ) {
			$answer = $this->guard( $taxonomy, $event_ids, static fn() => $ask( $check, $taxonomy ) );
			if ( null === $answer ) {
				return null;
			}
			if ( $answer ) {
				$answers[ $taxonomy ] = $answer;
			}
		}
		return $answers;
	}

	/**
	 * Call a check. One that throws is logged and counted.
	 *
	 * @param string   $check     Taxonomy or class of the check, for the log.
	 * @param int[]    $event_ids Event post IDs, for the log.
	 * @param callable $call      The call.
	 * @return mixed Result, or null when it threw.
	 */
	private function guard( string $check, array $event_ids, callable $call ) {
		try {
			return $call();
		} catch ( \Throwable $throwable ) {
			++$this->failures;
			do_action(
				'datamachine_log',
				'error',
				'An event term check failed. The events were left unchanged.',
				array(
					'check'     => $check,
					'event_ids' => $event_ids,
					'error'     => $throwable->getMessage(),
				)
			);
			return null;
		}
	}
}
