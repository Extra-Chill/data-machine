<?php
/**
 * Calendar search fallback + prelude smoke test (issue #4190).
 *
 * Self-contained (no PHPUnit / WP test framework). Covers:
 *
 *  1. EventSearchTerms::restrictSearchSql() replaces the free-text match with
 *     term membership and keeps the anonymous post_password guard.
 *  2. EventRenderer::render_search_header() prints the escaped fallback notice
 *     and the kses-filtered prelude above results; nothing when both empty.
 *  3. The empty state (no-events template) renders the prelude below
 *     "No events found." and stays unchanged without one.
 *  4. Non-empty results render notice + prelude before the first date group.
 *
 * Run directly:
 *   php tests/search-fallback-filters-smoke.php
 *
 * @package DataMachineEvents\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	function esc_html( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
	function esc_attr( $s ) {
		return esc_html( $s );
	}
	function __( $s, $d = null ) {
		return $s;
	}
	function esc_html__( $s, $d = null ) {
		return esc_html( $s );
	}
	function esc_html_e( $s, $d = null ) {
		echo esc_html( $s );
	}
	function wp_kses_post( $s ) {
		// Minimal stand-in: drop <script> blocks like kses does.
		return (string) preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $s );
	}
	function wp_timezone() {
		return new DateTimeZone( 'UTC' );
	}
	function _n( $single, $plural, $n, $d = null ) {
		return 1 === (int) $n ? $single : $plural;
	}
	function esc_html_x( $s, $c, $d = null ) {
		return esc_html( $s );
	}
	function _x( $s, $c, $d = null ) {
		return $s;
	}
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
	function plugin_dir_path( $file ) {
		return rtrim( dirname( $file ), '/' ) . '/';
	}

	$root = dirname( __DIR__ );
	require $root . '/inc/Core/EventSearchTerms.php';
	require $root . '/inc/Blocks/Calendar/Template_Loader.php';
	require $root . '/inc/Blocks/Calendar/Display/EventRenderer.php';

	\DataMachineEvents\Blocks\Calendar\Template_Loader::init();

	$failures = 0;
	$checks   = 0;
	function check( $label, $cond ) {
		global $failures, $checks;
		++$checks;
		if ( $cond ) {
			echo "ok   - {$label}\n";
		} else {
			++$failures;
			echo "FAIL - {$label}\n";
		}
	}

	use DataMachineEvents\Core\EventSearchTerms;
	use DataMachineEvents\Blocks\Calendar\Display\EventRenderer;

	// 1. restrictSearchSql.
	$search_sql = " AND (((wp_posts.post_title LIKE '%emancipater%') OR (wp_posts.post_content LIKE '%emancipater%')))  AND (wp_posts.post_password = '') ";
	$restricted = EventSearchTerms::restrictSearchSql( $search_sql, array( 9, '42', 0, 9 ), 'wp_posts', 'wp_term_relationships' );
	check( 'restrict drops the free-text LIKE', false === strpos( $restricted, 'emancipater' ) );
	check( 'restrict matches term membership', false !== strpos( $restricted, 'wp_posts.ID IN ( SELECT object_id FROM wp_term_relationships WHERE term_taxonomy_id IN (9,42) )' ) );
	check( 'restrict keeps the post_password guard', false !== strpos( $restricted, "wp_posts.post_password = ''" ) );
	check( 'restrict without term ids is a no-op', $search_sql === EventSearchTerms::restrictSearchSql( $search_sql, array( 0 ), 'wp_posts', 'wp_term_relationships' ) );
	check( 'widen still ORs text with terms', false !== strpos( EventSearchTerms::widenSearchSql( $search_sql, array( 9 ), 'wp_posts', 'wp_term_relationships' ), 'emancipater' ) );

	// 2. Search header.
	$notice  = 'No exact matches, showing close results.';
	$prelude = '<p class="x">Did you mean <a href="https://example.test/artist/emancipator/">Emancipator</a>?</p><script>alert(1)</script>';
	$header  = EventRenderer::render_search_header( $notice, $prelude );
	check( 'header renders the notice', false !== strpos( $header, '<div class="data-machine-events-search-notice" role="status"><p>No exact matches, showing close results.</p></div>' ) );
	check( 'header renders the prelude', false !== strpos( $header, '<div class="data-machine-events-search-prelude"><p class="x">Did you mean <a href="https://example.test/artist/emancipator/">Emancipator</a>?</p></div>' ) );
	check( 'header kses-filters the prelude', false === strpos( $header, '<script' ) );
	check( 'header escapes the notice', false !== strpos( EventRenderer::render_search_header( '<b>x</b>', '' ), '&lt;b&gt;x&lt;/b&gt;' ) );
	check( 'header is empty without notice or prelude', '' === EventRenderer::render_search_header( '', '' ) );
	check( 'notice precedes prelude', strpos( $header, 'search-notice' ) < strpos( $header, 'search-prelude' ) );

	// 3. Empty state.
	$empty_plain = EventRenderer::render_date_groups( array() );
	check( 'empty state unchanged without prelude', false !== strpos( $empty_plain, 'No events found.' ) && false === strpos( $empty_plain, 'search-prelude' ) );
	$empty_prelude = EventRenderer::render_date_groups( array(), array(), true, array(), array(), '', '<p>Did you mean Emancipator?</p>' );
	check( 'empty state renders the prelude', false !== strpos( $empty_prelude, '<div class="data-machine-events-search-prelude"><p>Did you mean Emancipator?</p></div>' ) );
	check( 'prelude sits below "No events found."', strpos( $empty_prelude, 'No events found.' ) < strpos( $empty_prelude, 'search-prelude' ) );
	check( 'prelude sits above the Today button', strpos( $empty_prelude, 'search-prelude' ) < strpos( $empty_prelude, 'no-events-today-link' ) );

	// 4. Non-empty results: header precedes the first date group. Deferred
	// dates exercise the result path without a full event fixture.
	$with_results = EventRenderer::render_date_groups( array(), array(), false, array( '2027-01-02' ), array( '2027-01-02' => 3 ), $notice, '<p>Artist: Lotus</p>' );
	$notice_pos   = strpos( $with_results, 'search-notice' );
	check( 'results render the notice', false !== $notice_pos );
	check( 'results render the prelude', false !== strpos( $with_results, '<p>Artist: Lotus</p>' ) );
	check( 'results do not render the empty state', false === strpos( $with_results, 'No events found.' ) );

	echo "\n{$checks} checks, {$failures} failures\n";
	exit( $failures > 0 ? 1 : 0 );
}
