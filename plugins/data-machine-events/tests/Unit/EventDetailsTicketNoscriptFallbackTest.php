<?php
/**
 * Event Details no-JS ticket fallback tests (issue #4360).
 *
 * The affiliate-gated "Get Tickets" anchor has no href; ticket-link-gate.js
 * builds the first-party `/go` href on a real click. The `<noscript>`
 * fallback used to link back to the event permalink, looping no-JS visitors
 * to where they started. It must now link to the PLAIN, non-affiliate
 * ticket URL (same resolution as extrachill-seo's `offers.url`), and must
 * never emit an affiliate host/ID or a static `/go` href.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\Event_Post_Type;
use WP_UnitTestCase;

use function DataMachineEvents\Core\data_machine_events_affiliate_ticket_hosts;
use function DataMachineEvents\Core\data_machine_events_ticket_wrapper_config;

class EventDetailsTicketNoscriptFallbackTest extends WP_UnitTestCase {

	private const PLAIN_URL = 'https://www.ticketweb.com/event/x';

	private const WRAPPED_URL = 'https://ticketmaster.evyy.net/c/1191134/264167/4272?u=https%3A%2F%2Fwww.ticketweb.com%2Fevent%2Fx&utm_medium=affiliate';

	private const GATE_SCRIPT = 'data-machine-events-ticket-link-gate';

	/**
	 * Post-loop globals the renderer reads (or setup_postdata() would write).
	 * Snapshotted in set_up() and restored in tear_down() so no state leaks
	 * into later test classes (e.g. TaxonomyArchive404GuardTest).
	 */
	private const POST_GLOBALS = array( 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages', 'wp_query', 'wp_the_query' );

	/** @var array<string, array{0: bool, 1: mixed}> */
	private array $saved_globals = array();

	private bool $gate_script_was_enqueued = false;

	/** @var int[] */
	private array $created_post_ids = array();

	public function set_up(): void {
		parent::set_up();

		foreach ( self::POST_GLOBALS as $name ) {
			$this->saved_globals[ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}

		$this->gate_script_was_enqueued = wp_script_is( self::GATE_SCRIPT, 'enqueued' );

		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			// Same idempotent bootstrap every event test uses. Deliberately not
			// unregistered in tear_down(): unregister_post_type() would also
			// detach the event taxonomies (venue, ...) that later tests rely on.
			// Hooks register() adds are restored by the base class.
			Event_Post_Type::register();
		}
	}

	public function tear_down(): void {
		remove_filter( 'data_machine_events_show_ticket_button', '__return_true' );

		if ( ! $this->gate_script_was_enqueued ) {
			wp_dequeue_script( self::GATE_SCRIPT );
		}

		foreach ( $this->created_post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
			clean_post_cache( $post_id );
		}
		$this->created_post_ids = array();

		foreach ( $this->saved_globals as $name => list( $existed, $value ) ) {
			if ( $existed ) {
				$GLOBALS[ $name ] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the snapshot taken in set_up().
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
		$this->saved_globals = array();

		parent::tear_down();
	}

	public function ticket_url_provider(): array {
		return array(
			'stored impact wrapper' => array( self::WRAPPED_URL ),
			'canonical ticketweb'   => array( self::PLAIN_URL ),
		);
	}

	/**
	 * @dataProvider ticket_url_provider
	 */
	public function test_noscript_fallback_links_plain_ticket_url( string $ticket_url ): void {
		list( $html, $post_id ) = $this->render_event_details( $ticket_url );

		$this->assertNoAffiliateLeak( $html );

		// Gated anchor is unchanged: data-ticket-ref, no href.
		$this->assertMatchesRegularExpression(
			'/<a class="[^"]*ticket-button[^"]*" data-ticket-ref="' . $post_id . '"[^>]*>/',
			$html
		);
		preg_match( '/<a [^>]*data-ticket-ref="[^"]*"[^>]*>/', $html, $gated );
		$this->assertNotEmpty( $gated );
		$this->assertStringNotContainsString( 'href=', $gated[0] );

		// Noscript anchor points at the plain URL, not the permalink.
		$this->assertSame( 1, preg_match( '/<noscript>\s*<a ([^>]*)>/', $html, $noscript ) );
		$this->assertStringContainsString( 'ticket-button--noscript', $noscript[1] );
		$this->assertSame( 1, preg_match( '/href="([^"]*)"/', $noscript[1], $href ) );
		$this->assertSame( self::PLAIN_URL, html_entity_decode( $href[1] ) );
		$this->assertNotSame( get_permalink( $post_id ), html_entity_decode( $href[1] ) );
		$this->assertStringContainsString( 'target="_blank"', $noscript[1] );
		$this->assertStringContainsString( 'rel="nofollow noopener"', $noscript[1] );
	}

	public function test_unparseable_wrapper_renders_no_noscript_anchor(): void {
		$broken = 'https://ticketmaster.evyy.net/c/1191134/264167/4272?u=not-a-url&utm_medium=affiliate';

		$this->assertSame( '', \data_machine_events_plain_ticket_url( $broken ) );

		list( $html, $post_id ) = $this->render_event_details( $broken );

		$this->assertNoAffiliateLeak( $html );
		$this->assertStringNotContainsString( '<noscript>', $html );
		$this->assertStringNotContainsString( 'ticket-button--noscript', $html );
		$this->assertStringContainsString( 'data-ticket-ref="' . $post_id . '"', $html );
	}

	public function test_helper_resolves_plain_urls(): void {
		$this->assertSame( self::PLAIN_URL, \data_machine_events_plain_ticket_url( self::PLAIN_URL ) );
		$this->assertSame( self::PLAIN_URL, \data_machine_events_plain_ticket_url( self::WRAPPED_URL ) );
		$this->assertSame( self::PLAIN_URL, \data_machine_events_plain_ticket_url( str_replace( '&', '&amp;', self::WRAPPED_URL ) ) );
		$this->assertSame( '', \data_machine_events_plain_ticket_url( '' ) );

		// A wrapper nesting another affiliate wrapper never yields an affiliate URL.
		$double = 'https://ticketmaster.evyy.net/c/1/2/3?u=' . rawurlencode( 'https://www.anrdoezrs.net/click?url=https%3A%2F%2Fexample.com' );
		$this->assertSame( '', \data_machine_events_plain_ticket_url( $double ) );
	}

	private function assertNoAffiliateLeak( string $html ): void {
		foreach ( data_machine_events_affiliate_ticket_hosts() as $host ) {
			$this->assertStringNotContainsString( $host, $html, "Affiliate host {$host} leaked into HTML." );
		}

		$config = data_machine_events_ticket_wrapper_config();
		$this->assertStringNotContainsString( (string) $config['affiliate_id'], $html, 'Affiliate ID leaked into HTML.' );
		$this->assertStringNotContainsString(
			'/c/' . $config['affiliate_id'] . '/' . $config['campaign_id'] . '/' . $config['ad_id'],
			$html
		);

		$this->assertStringNotContainsString( 'extrachill/v1/events/tickets', $html );
		$this->assertDoesNotMatchRegularExpression( '#href="[^"]*/go"#', $html );
	}

	/**
	 * @return array{0: string, 1: int} Rendered HTML and post ID.
	 */
	private function render_event_details( string $ticket_url ): array {
		$post_id                  = self::factory()->post->create(
			array(
				'post_type'   => Event_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$this->created_post_ids[] = $post_id;

		$attributes = array(
			'startDate' => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
			'startTime' => '20:00',
			'price'     => '$25',
			'ticketUrl' => $ticket_url,
		);
		$content    = '';
		$block      = null;

		// The renderer reads the current post via get_the_ID(). Point the
		// global at the fixture only for the duration of the render and put
		// the previous value back immediately (no setup_postdata(), whose
		// side effects wp_reset_postdata() cannot undo without a main-query
		// post).
		$previous_post = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Scoped fixture context, restored in finally.

		// The fixture post has no event-dates row, so timing resolves to
		// 'past', which hides the ticket button by default. Force it on.
		add_filter( 'data_machine_events_show_ticket_button', '__return_true' );
		$level = ob_get_level();
		try {
			ob_start();
			require DATA_MACHINE_EVENTS_PLUGIN_DIR . 'inc/Blocks/EventDetails/render.php';
			$html = (string) ob_get_clean();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			remove_filter( 'data_machine_events_show_ticket_button', '__return_true' );
			if ( ! $this->gate_script_was_enqueued ) {
				wp_dequeue_script( self::GATE_SCRIPT );
			}
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the pre-render value.
		}

		$this->assertStringContainsString( 'ticket-button', $html, 'Ticket button must render for an upcoming event.' );

		return array( $html, $post_id );
	}
}
