<?php
/**
 * EventDetails "Also showing" smoke test (issue #4175).
 *
 * Self-contained (no PHPUnit / WP test framework). Covers:
 *
 *  1. OccurrenceDisplay::filter() excludes the event's own start date and
 *     past dates, a self-only list yields nothing, and has_more is derived
 *     from the filtered set.
 *  2. A full render of the EventDetails block (WP functions and collaborator
 *     classes stubbed) for the live repro — startDate 2026-12-02 with
 *     occurrenceDates ["2026-12-02"] — emits no .occurrence-dates block and
 *     no empty .event-price wrapper.
 *  3. A multi-occurrence render nests .occurrence-dates inside the date
 *     .text span, and a price render still emits .event-price.
 *
 * Run directly:
 *   php tests/event-details-also-showing-smoke.php
 *
 * @package DataMachineEvents\Tests
 */

namespace DataMachineEvents\Core {
	class PrivateCalendar {
		public static function current_user_can_view(): bool {
			return true;
		}
	}
	class Event_Post_Type {
		public static function venue_display_name( $post_id, $venue ) {
			return $venue;
		}
	}
	class Venue_Taxonomy {
		public static function get_venue_data( $id ) {
			return array( 'name' => 'Burgundy' );
		}
		public static function get_formatted_address( $id, $data ) {
			return '123 Main St';
		}
	}
	class Promoter_Taxonomy {
		public static function get_promoter_data( $id ) {
			return array();
		}
	}
	class EventSchemaProvider {
		public static function generateSchemaOrg( ...$args ) {
			return null;
		}
	}
	class EventDateOnly {
		public static function is_date_only( int $post_id ): bool {
			return false;
		}
		public static function attrs_are_date_only( array $attrs ): bool {
			return '' !== trim( (string) ( $attrs['startDate'] ?? '' ) ) && '' === trim( (string) ( $attrs['startTime'] ?? '' ) );
		}
	}
	function data_machine_events_is_gated_ticket_url( $url ) {
		return false;
	}
}

namespace DataMachineEvents\Blocks\Calendar\Display {
	class DisplayVars {
		public static function format_time_range( ...$args ) {
			return '8:00 – 11:00 pm';
		}
	}
}

namespace DataMachineEvents\Blocks\Calendar\Grouping {
	class MultiDayResolver {
		public static function is_multi_day( $attributes ) {
			return false;
		}
	}
}

namespace DataMachineEvents\Blocks\EventDetails {
	class ProseSections {
		public static function render( ...$args ) {
			return '';
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['ass_actions'] = array();

	function get_the_ID() {
		return 42;
	}
	function get_the_terms( $id, $tax ) {
		return 'venue' === $tax ? array( (object) array( 'term_id' => 7 ) ) : false;
	}
	function is_wp_error( $v ) {
		return false;
	}
	function wp_timezone() {
		return new DateTimeZone( 'UTC' );
	}
	function get_option( $k ) {
		return 'date_format' === $k ? 'F j, Y' : 'g:i a';
	}
	function date_i18n( $fmt, $ts ) {
		return gmdate( $fmt, $ts );
	}
	function current_time( $fmt ) {
		return '2026-11-01';
	}
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
	function do_action( $hook, ...$args ) {
		if ( isset( $GLOBALS['ass_actions'][ $hook ] ) ) {
			echo $GLOBALS['ass_actions'][ $hook ];
		}
	}
	function __( $s, $d = null ) {
		return $s;
	}
	function esc_html_e( $s, $d = null ) {
		echo htmlspecialchars( $s );
	}
	function esc_html__( $s, $d = null ) {
		return htmlspecialchars( $s );
	}
	function esc_html( $s ) {
		return htmlspecialchars( (string) $s );
	}
	function esc_attr( $s ) {
		return htmlspecialchars( (string) $s );
	}
	function esc_url( $s ) {
		return (string) $s;
	}
	function wp_strip_all_tags( $s ) {
		return strip_tags( $s );
	}
	function wp_json_encode( $v, $f = 0 ) {
		return json_encode( $v, $f );
	}
	function wp_enqueue_script( $h ) {
	}
	function get_permalink( $id ) {
		return 'https://example.test/?p=' . $id;
	}

	require_once dirname( __DIR__ ) . '/inc/Blocks/EventDetails/OccurrenceDisplay.php';

	use DataMachineEvents\Blocks\EventDetails\OccurrenceDisplay;

	$failures = array();

	function ass_assert( bool $ok, string $label ): void {
		global $failures;
		echo ( $ok ? 'PASS' : 'FAIL' ) . ": {$label}\n";
		if ( ! $ok ) {
			$failures[] = $label;
		}
	}

	function ass_render( array $attributes ): string {
		$content = '';
		$block   = null;
		ob_start();
		include dirname( __DIR__ ) . '/inc/Blocks/EventDetails/render.php';
		return (string) ob_get_clean();
	}

	// --- 1. Pure helper -------------------------------------------------------
	$today = '2026-11-01';

	$r = OccurrenceDisplay::filter( array( '2026-12-02' ), '2026-12-02', $today, 5 );
	ass_assert( array() === $r['dates'], 'self-only occurrence list yields no dates' );
	ass_assert( false === $r['has_more'], 'self-only occurrence list has no "more"' );

	$r = OccurrenceDisplay::filter( array( '2026-10-01', '2026-12-02', '2026-12-09' ), '2026-12-02', $today, 5 );
	ass_assert( array( '2026-12-09' ) === $r['dates'], 'own start date and past dates are excluded' );
	ass_assert( false === $r['has_more'], 'no "more" when filtered set fits the limit' );

	$r = OccurrenceDisplay::filter( array( '2026-12-02', '2026-12-09', '2026-12-16' ), '2026-12-02T20:00:00', $today, 2 );
	ass_assert( array( '2026-12-09', '2026-12-16' ) === $r['dates'], 'start date with time component still excluded' );
	ass_assert( false === $r['has_more'], 'start date does not count toward "more" (exactly at limit)' );

	$r = OccurrenceDisplay::filter( array( '2026-10-01', '2026-12-02', '2026-12-09', '2026-12-16', '2026-12-23' ), '2026-12-02', $today, 2 );
	ass_assert( array( '2026-12-09', '2026-12-16' ) === $r['dates'], 'list is capped at the display limit' );
	ass_assert( true === $r['has_more'], '"more" is true when future non-start dates exceed the limit' );

	$r = OccurrenceDisplay::filter( array( '2026-11-01' ), '2026-12-02', $today, 5 );
	ass_assert( array( '2026-11-01' ) === $r['dates'], 'today counts as upcoming' );

	// --- 2. Live repro render -------------------------------------------------
	$html = ass_render(
		array(
			'startDate'       => '2026-12-02',
			'startTime'       => '20:00',
			'endTime'         => '23:00',
			'occurrenceDates' => array( '2026-12-02' ),
		)
	);
	ass_assert( false !== strpos( $html, 'December 2, 2026' ), 'repro render shows the start date' );
	ass_assert( false === strpos( $html, 'occurrence-dates' ), 'repro render emits no .occurrence-dates block' );
	ass_assert( false === strpos( $html, 'Also showing' ), 'repro render does not say "Also showing"' );
	ass_assert( false === strpos( $html, 'event-price' ), 'no empty .event-price wrapper is emitted' );

	// --- 3. Multi-occurrence + price render -----------------------------------
	$html = ass_render(
		array(
			'startDate'       => '2026-12-02',
			'startTime'       => '20:00',
			'price'           => '$10',
			'occurrenceDates' => array( '2026-12-02', '2026-12-09' ),
		)
	);
	ass_assert( 1 === substr_count( $html, 'December 2, 2026' ), 'own start date is not repeated in "Also showing"' );
	ass_assert( false !== strpos( $html, 'December 9, 2026' ), 'other future occurrence is listed' );
	ass_assert( false === strpos( $html, '<ul' ) && false === strpos( $html, '<div class="occurrence-dates"' ), 'occurrence list uses phrasing elements' );
	ass_assert(
		1 === preg_match( '#<span class="text">(?:(?!</span>\s*</div>).)*class="occurrence-dates".*?</span>\s*</div>#s', $html ),
		'.occurrence-dates is nested inside the date .text span'
	);
	ass_assert( false !== strpos( $html, '<div class="event-price">' ), '.event-price wrapper is emitted when a price exists' );

	// Hook-only content (no price) still gets a wrapper.
	$GLOBALS['ass_actions']['data_machine_events_after_price_display'] = '<span class="badge">Members free</span>';
	$html = ass_render( array( 'startDate' => '2026-12-02' ) );
	ass_assert( false !== strpos( $html, '<div class="event-price"><span class="badge">' ), '.event-price wrapper is emitted for hook-only content' );
	$GLOBALS['ass_actions'] = array();

	if ( $failures ) {
		echo count( $failures ) . " failure(s).\n";
		exit( 1 );
	}
	echo "All EventDetails also-showing checks passed.\n";
}
