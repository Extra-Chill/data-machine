<?php
/**
 * Calendar Empty-State Fallback
 *
 * Resolves what the calendar shows when the requested query returns zero
 * events (#4307):
 *
 * 1. Scope ladder: a narrowed time scope (tonight / today / this-week /
 *    this-weekend) is re-run with the next wider window while every other
 *    constraint (taxonomy filters, archive context, geo, search, scope
 *    token) is held. The first non-empty window wins.
 * 2. Consumer extension point: when no ladder applies or every rung is
 *    empty, the `data_machine_events_calendar_empty_fallback` filter may
 *    supply fallback HTML.
 *
 * The requested query's count is never replaced: callers keep reporting
 * `result_count` for the requested query and add `fallback_shown` /
 * `fallback_count` alongside it.
 *
 * Both the block render path and the REST controller use this class, and
 * both re-run the ladder through `CalendarAbilities::executeGetCalendarPage()`
 * so there is exactly one query path.
 *
 * @package DataMachineEvents\Blocks\Calendar\Query
 */

namespace DataMachineEvents\Blocks\Calendar\Query;

use DataMachineEvents\Blocks\Calendar\Template_Loader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Empty-state fallback resolver.
 */
final class EmptyStateFallback {

	/**
	 * Scope ladder: requested scope => ordered wider windows to try.
	 *
	 * @var array<string,string[]>
	 */
	const LADDER = array(
		'tonight'      => array( 'this-weekend', 'next-30-days' ),
		'today'        => array( 'this-weekend', 'next-30-days' ),
		'this-week'    => array( 'next-30-days' ),
		'this-weekend' => array( 'next-30-days' ),
	);

	/**
	 * Wider scopes to try for a requested query, in order.
	 *
	 * The ladder only applies to a plain upcoming list view narrowed by a
	 * named scope. Explicit date ranges, month-grid months, and past views
	 * are user-chosen windows, so they never widen automatically.
	 *
	 * @param array $ability_args Requested CalendarAbilities args.
	 * @return string[]
	 */
	public static function ladder_for( array $ability_args ): array {
		$scope = sanitize_key( (string) ( $ability_args['scope'] ?? '' ) );
		if ( ! isset( self::LADDER[ $scope ] ) ) {
			return array();
		}
		if ( ! empty( $ability_args['date_start'] ) || ! empty( $ability_args['date_end'] ) ) {
			return array();
		}
		if ( ! empty( $ability_args['month'] ) || ! empty( $ability_args['past'] ) ) {
			return array();
		}
		return self::LADDER[ $scope ];
	}

	/**
	 * Resolve the fallback for an empty requested query.
	 *
	 * @param array    $ability_args    Requested CalendarAbilities args.
	 * @param int      $requested_count Total events for the requested query.
	 * @param callable $run             Executes CalendarAbilities args and returns the ability result.
	 * @param array    $archive_context Archive context (taxonomy, term_id, term_name).
	 * @return array{shown:bool,count:int,requested_scope:string,scope:string,result:array|null,html:string}
	 */
	public static function resolve( array $ability_args, int $requested_count, callable $run, array $archive_context = array() ): array {
		$requested_scope = sanitize_key( (string) ( $ability_args['scope'] ?? '' ) );
		$fallback        = array(
			'shown'           => false,
			'count'           => 0,
			'requested_scope' => $requested_scope,
			'scope'           => '',
			'result'          => null,
			'html'            => '',
		);

		if ( $requested_count > 0 ) {
			return $fallback;
		}

		foreach ( self::ladder_for( $ability_args ) as $wider_scope ) {
			$wider_args                = $ability_args;
			$wider_args['scope']       = $wider_scope;
			$wider_args['paged']       = 1;
			$wider_args['progressive'] = false;

			$wider_result = $run( $wider_args );
			$wider_count  = is_array( $wider_result ) ? (int) ( $wider_result['total_event_count'] ?? 0 ) : 0;
			if ( $wider_count > 0 ) {
				$fallback['shown']  = true;
				$fallback['count']  = $wider_count;
				$fallback['scope']  = $wider_scope;
				$fallback['result'] = $wider_result;
				return $fallback;
			}
		}

		/**
		 * Filter the content shown when the calendar is empty.
		 *
		 * Fires after the scope ladder found nothing (or when no ladder
		 * applies, e.g. an archive with zero upcoming events). Return
		 * `html` to render inside the empty-state container (sanitized with
		 * wp_kses_post()) and `count`, the number of events or items the
		 * fallback shows. Fires on both the block render and REST paths;
		 * REST responses are cached, so output must be deterministic for a
		 * given context.
		 *
		 * @since 0.111.0
		 *
		 * @param array $fallback { html: string, count: int }.
		 * @param array $context  {
		 *     @type array  $archive_context Archive taxonomy, term_id, term_name.
		 *     @type array  $query_args      Requested CalendarAbilities args.
		 *     @type string $scope           Requested scope slug ('' when unscoped).
		 * }
		 */
		$filtered = apply_filters(
			'data_machine_events_calendar_empty_fallback',
			array(
				'html'  => '',
				'count' => 0,
			),
			array(
				'archive_context' => $archive_context,
				'query_args'      => $ability_args,
				'scope'           => $requested_scope,
			)
		);

		return self::apply_filter_result( $fallback, $filtered );
	}

	/**
	 * Merge a raw empty-fallback filter result into the fallback payload.
	 *
	 * @param array $fallback Default fallback payload.
	 * @param mixed $filtered Raw filter return; third-party callbacks may return anything.
	 * @return array
	 *
	 * @phpstan-param array{shown:bool,count:int,requested_scope:string,scope:string,result:array|null,html:string} $fallback
	 * @phpstan-return array{shown:bool,count:int,requested_scope:string,scope:string,result:array|null,html:string}
	 */
	private static function apply_filter_result( array $fallback, $filtered ): array {
		if ( ! is_array( $filtered ) ) {
			return $fallback;
		}

		$html = trim( wp_kses_post( (string) ( $filtered['html'] ?? '' ) ) );
		if ( '' !== $html ) {
			$fallback['shown'] = true;
			$fallback['html']  = $html;
			$fallback['count'] = max( 0, (int) ( $filtered['count'] ?? 0 ) );
		}

		return $fallback;
	}

	/**
	 * Header copy for a scope-ladder fallback.
	 *
	 * @param string $requested_scope Requested scope slug.
	 * @param string $scope           Wider scope slug that has events.
	 * @param int    $count           Events in the wider scope.
	 * @return string Plain text (escape on output).
	 */
	public static function header_text( string $requested_scope, string $scope, int $count ): string {
		return sprintf(
			/* translators: 1: requested window (e.g. "tonight"), 2: wider window (e.g. "this weekend"), 3: event count phrase. */
			__( 'Nothing %1$s. Here\'s %2$s (%3$s).', 'data-machine-events' ),
			ScopeResolver::phrase( $requested_scope ),
			ScopeResolver::phrase( $scope ),
			sprintf(
				/* translators: %d: number of events. */
				_n( '%d event', '%d events', $count, 'data-machine-events' ),
				$count
			)
		);
	}

	/**
	 * Label for the one-click widen action.
	 *
	 * @param string $scope Wider scope slug.
	 * @return string Plain text (escape on output).
	 */
	public static function action_label( string $scope ): string {
		return sprintf(
			/* translators: %s: wider window (e.g. "this weekend"). */
			__( 'Show %s', 'data-machine-events' ),
			ScopeResolver::phrase( $scope )
		);
	}

	/**
	 * Data-only representation for the REST envelope.
	 *
	 * @param array $fallback Output of resolve().
	 * @param array $events   Serialized fallback events (REST shape).
	 * @param array $grouping Serialized fallback grouping (REST shape).
	 * @return array<string,mixed>
	 */
	public static function to_response( array $fallback, array $events = array(), array $grouping = array() ): array {
		$ladder = null;
		if ( $fallback['shown'] && '' !== $fallback['scope'] ) {
			$ladder = array(
				'requested_scope' => $fallback['requested_scope'],
				'scope'           => $fallback['scope'],
				'header'          => self::header_text( $fallback['requested_scope'], $fallback['scope'], (int) $fallback['count'] ),
				'action_label'    => self::action_label( $fallback['scope'] ),
				'events'          => $events,
				'grouping'        => $grouping,
			);
		}

		return array(
			'shown'  => (bool) $fallback['shown'],
			'count'  => (int) $fallback['count'],
			'html'   => (string) $fallback['html'],
			'ladder' => $ladder,
		);
	}

	/**
	 * Render the empty-state HTML for the block render path.
	 *
	 * @param array  $fallback       Output of resolve().
	 * @param string $search_prelude Sanitized search prelude HTML.
	 * @return string
	 */
	public static function render_html( array $fallback, string $search_prelude = '' ): string {
		$scope_fallback = null;
		if ( $fallback['shown'] && '' !== $fallback['scope'] ) {
			$scope_fallback = array(
				'scope'        => $fallback['scope'],
				'header'       => self::header_text( $fallback['requested_scope'], $fallback['scope'], (int) $fallback['count'] ),
				'action_label' => self::action_label( $fallback['scope'] ),
				'events_html'  => (string) ( $fallback['result']['html']['events'] ?? '' ),
			);
		}

		Template_Loader::init();
		ob_start();
		Template_Loader::include_template(
			'no-events',
			array(
				'search_prelude' => $search_prelude,
				'fallback_html'  => (string) $fallback['html'],
				'scope_fallback' => $scope_fallback,
			)
		);
		$html = ob_get_clean();
		return is_string( $html ) ? $html : '';
	}
}
