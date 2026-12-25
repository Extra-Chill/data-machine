<?php
/**
 * Run-scoped probe limits for bounded scraper diagnostics.
 *
 * `data-machine-events/test-event-scraper` is used as a qualification probe
 * ("does this URL have scrapable events?"). A probe does not need a full
 * production fetch cycle, so callers may bound it with:
 *
 *   - max_pages          — caps UniversalWebScraper pagination (default MAX_PAGES).
 *   - max_detail_follows — caps DetailPageEnricher / LinkedEventPages follows
 *                          (default their own per-run budgets); 0 disables them.
 *   - deadline           — absolute unix timestamp. Once passed, pagination,
 *                          detail follows, tier escalation and TieredFetcher
 *                          pacing sleeps stop and the run returns what it has.
 *
 * The scraper runs through core's generic `datamachine/test-handler`, which
 * only forwards handler config keys declared by the handler settings, so the
 * limits are carried as an ambient scope around that single execution
 * instead of config keys. Nothing is active outside run(), so production
 * flows are unaffected.
 *
 * @package DataMachineEvents\Core\Fetch
 */

namespace DataMachineEvents\Core\Fetch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ProbeLimits {

	/**
	 * Active limit scopes, innermost last.
	 *
	 * @var array<int, array{max_pages: ?int, max_detail_follows: ?int, deadline: ?float}>
	 */
	private static array $stack = array();

	/**
	 * Normalize caller input into a limits array.
	 *
	 * Invalid or absent values become null (no limit).
	 *
	 * @param array $input Caller input (max_pages, max_detail_follows, deadline).
	 * @return array{max_pages: ?int, max_detail_follows: ?int, deadline: ?float}
	 */
	public static function normalize( array $input ): array {
		$limits = array(
			'max_pages'          => null,
			'max_detail_follows' => null,
			'deadline'           => null,
		);

		if ( isset( $input['max_pages'] ) && is_numeric( $input['max_pages'] ) && (int) $input['max_pages'] >= 1 ) {
			$limits['max_pages'] = (int) $input['max_pages'];
		}
		if ( isset( $input['max_detail_follows'] ) && is_numeric( $input['max_detail_follows'] ) && (int) $input['max_detail_follows'] >= 0 ) {
			$limits['max_detail_follows'] = (int) $input['max_detail_follows'];
		}
		if ( isset( $input['deadline'] ) && is_numeric( $input['deadline'] ) && (float) $input['deadline'] > 0 ) {
			$limits['deadline'] = (float) $input['deadline'];
		}

		return $limits;
	}

	/**
	 * Whether a normalized limits array bounds anything.
	 *
	 * @param array $limits Normalized limits.
	 */
	public static function isEmpty( array $limits ): bool {
		return null === ( $limits['max_pages'] ?? null )
			&& null === ( $limits['max_detail_follows'] ?? null )
			&& null === ( $limits['deadline'] ?? null );
	}

	/**
	 * Run a callback with the given limits active.
	 *
	 * @param array    $limits   Limits (normalized or raw input).
	 * @param callable $callback Callback to run.
	 * @return mixed Callback result.
	 */
	public static function run( array $limits, callable $callback ) {
		self::$stack[] = self::normalize( $limits );
		try {
			return $callback();
		} finally {
			array_pop( self::$stack );
		}
	}

	/**
	 * Currently active limits (all null when no probe scope is active).
	 *
	 * @return array{max_pages: ?int, max_detail_follows: ?int, deadline: ?float}
	 */
	public static function current(): array {
		$current = end( self::$stack );
		return false === $current ? self::normalize( array() ) : $current;
	}

	public static function maxPages(): ?int {
		return self::current()['max_pages'];
	}

	public static function maxDetailFollows(): ?int {
		return self::current()['max_detail_follows'];
	}

	public static function deadline(): ?float {
		return self::current()['deadline'];
	}

	/**
	 * Seconds left before the deadline (null when no deadline is active).
	 *
	 * @param float|null $now Current unix time (defaults to microtime).
	 */
	public static function remaining( ?float $now = null ): ?float {
		$deadline = self::deadline();
		if ( null === $deadline ) {
			return null;
		}

		return max( 0.0, $deadline - ( $now ?? microtime( true ) ) );
	}

	/**
	 * Whether an active deadline has passed.
	 *
	 * @param float|null $now Current unix time (defaults to microtime).
	 */
	public static function deadlinePassed( ?float $now = null ): bool {
		$deadline = self::deadline();
		return null !== $deadline && ( $now ?? microtime( true ) ) >= $deadline;
	}
}
