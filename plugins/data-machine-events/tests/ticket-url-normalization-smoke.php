<?php
/**
 * Ticket URL dedup-key normalization smoke (#4264).
 *
 * Self-contained: no WordPress runtime, database, PHPUnit, or Codebox.
 * Guards the bug where `datamachine_normalize_ticket_url()` dropped every
 * query param except `u`/`e`, so all Wholly Ticket `payment.php?event_id=N`
 * events (and Showare `?evt=N`, PatronManager, ...) shared one dedup key.
 *
 * Run directly:
 *   php tests/ticket-url-normalization-smoke.php
 *
 * @package DataMachineEvents\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	function add_action(): void {}
	function apply_filters( string $hook, $value ) {
		unset( $hook );
		return $value;
	}
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
	function esc_url_raw( string $url ): string {
		return $url;
	}
	function wp_specialchars_decode( string $text, $quote_style = ENT_NOQUOTES ): string {
		return htmlspecialchars_decode( $text, ENT_QUOTES );
	}

	require dirname( __DIR__ ) . '/inc/Core/affiliate-links.php';
	require dirname( __DIR__ ) . '/inc/Core/event-dates-sync.php';
}

namespace DataMachineEvents\Tests {
	use function DataMachineEvents\Core\datamachine_extract_ticket_identity;
	use function DataMachineEvents\Core\datamachine_normalize_ticket_url;

	$failures   = 0;
	$assertions = 0;
	$assert     = static function ( bool $condition, string $message ) use ( &$failures, &$assertions ): void {
		++$assertions;
		if ( $condition ) {
			echo "  PASS: {$message}\n";
			return;
		}
		++$failures;
		echo "  FAIL: {$message}\n";
	};
	$same       = static function ( string $expected, string $actual, string $message ) use ( $assert ): void {
		$assert( $expected === $actual, $message . ( $expected === $actual ? '' : " (expected '{$expected}', got '{$actual}')" ) );
	};

	echo "Identity query params survive (#4264)\n";
	$susto_1217 = datamachine_normalize_ticket_url( 'https://whollyticket.com/paymentpage/payment.php?event_id=85262' );
	$susto_0218 = datamachine_normalize_ticket_url( 'https://whollyticket.com/paymentpage/payment.php?event_id=85212' );
	$same( 'https://whollyticket.com/paymentpage/payment.php?event_id=85262', $susto_1217, 'Wholly Ticket event_id is kept' );
	$assert( $susto_1217 !== $susto_0218, 'different Wholly Ticket event_ids normalize to different keys' );
	$assert( 'https://whollyticket.com/paymentpage/payment.php' !== $susto_1217, 'key is not the collapsed legacy key' );
	$assert(
		datamachine_normalize_ticket_url( 'https://tickets.knuckleheadskc.com/eventperformances.asp?evt=101' )
			!== datamachine_normalize_ticket_url( 'https://tickets.knuckleheadskc.com/eventperformances.asp?evt=102' ),
		'Showare evt ids stay distinct'
	);
	$assert(
		datamachine_normalize_ticket_url( 'https://passim.my.salesforce-sites.com/ticket?id=a0F1' )
			!== datamachine_normalize_ticket_url( 'https://passim.my.salesforce-sites.com/ticket?id=a0F2' ),
		'PatronManager ids stay distinct'
	);

	echo "\nTracking params are dropped, order is stable\n";
	$same(
		datamachine_normalize_ticket_url( 'https://example.com/e?evt=1' ),
		datamachine_normalize_ticket_url( 'https://example.com/e?evt=1&utm_source=x' ),
		'?evt=1&utm_source=x equals ?evt=1'
	);
	$same(
		'https://example.com/e?evt=1',
		datamachine_normalize_ticket_url( 'https://example.com/e?utm_medium=a&fbclid=b&gclid=c&msclkid=d&mc_cid=e&mc_eid=f&ref=g&_ga=h&aff=i&affiliate_id=j&evt=1&UTM_CAMPAIGN=k' ),
		'all known tracking params are removed'
	);
	$same(
		datamachine_normalize_ticket_url( 'https://example.com/e?b=2&a=1' ),
		datamachine_normalize_ticket_url( 'https://example.com/e?a=1&b=2' ),
		'parameter order does not change the key'
	);
	$same( 'https://example.com/e?a=1&b=2', datamachine_normalize_ticket_url( 'https://example.com/e/?b=2&a=1#seats' ), 'trailing slash and fragment are ignored' );
	$same(
		datamachine_normalize_ticket_url( 'https://example.com/e?a=1&b=2' ),
		datamachine_normalize_ticket_url( 'https://example.com/e?a=1&amp;b=2' ),
		'&amp; storage artifacts do not change the key'
	);
	$same( 'https://example.com/e', datamachine_normalize_ticket_url( 'https://example.com/e?utm_source=only' ), 'tracking-only query reduces to the bare path' );
	$key = datamachine_normalize_ticket_url( 'https://example.com/e?name=a b&x=%2F' );
	$same( $key, datamachine_normalize_ticket_url( $key ), 'normalization is idempotent' );

	echo "\nAffiliate behavior is unchanged\n";
	$tm_inner = 'https://www.ticketmaster.com/event/Z7r9jZ1A7JFo-';
	$wrapper  = 'https://ticketmaster.evyy.net/c/1191134/264167/4272?u=' . rawurlencode( $tm_inner ) . '&utm_medium=affiliate&subId1=abc&sharedid=xyz';
	$same(
		'https://ticketmaster.evyy.net/c/1191134/264167/4272?u=' . rawurlencode( $tm_inner ),
		datamachine_normalize_ticket_url( $wrapper ),
		'affiliate wrapper keeps only u (sub-IDs do not split the key)'
	);
	$same( 'https://do512.com/events/1?e=77', datamachine_normalize_ticket_url( 'https://do512.com/events/1?e=77&utm_source=x' ), 'DoStuff e param is kept' );
	$same(
		datamachine_extract_ticket_identity( $tm_inner ),
		datamachine_extract_ticket_identity( $wrapper ),
		'wrapped and direct Ticketmaster URLs share one identity'
	);
	$same( 'ticketmaster:event:z7r9jz1a7jfo-', datamachine_extract_ticket_identity( $wrapper ), 'Ticketmaster identity is the event id' );

	echo "\nCanonical identity keeps query identity too\n";
	$assert(
		datamachine_extract_ticket_identity( 'https://whollyticket.com/paymentpage/payment.php?event_id=85262' )
			!== datamachine_extract_ticket_identity( 'https://whollyticket.com/paymentpage/payment.php?event_id=85212' ),
		'Wholly Ticket identities differ by event_id'
	);
	$assert(
		datamachine_extract_ticket_identity( 'https://whollyticket.com/paymentpage/payment.php' )
			!== datamachine_extract_ticket_identity( 'https://whollyticket.com/paymentpage/payment.php?event_id=85262' ),
		'a legacy collapsed key does not match a real event identity'
	);
	$same(
		datamachine_extract_ticket_identity( 'https://example.com/e?evt=1' ),
		datamachine_extract_ticket_identity( 'https://example.com/e?utm_source=x&evt=1' ),
		'identity ignores tracking params'
	);

	echo "\n{$assertions} assertions, {$failures} failures\n";
	exit( $failures > 0 ? 1 : 0 );
}
