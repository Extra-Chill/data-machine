<?php
/**
 * Email fetch filters: shared keyword filters, timeframe mapping, and OR'd
 * sender/recipient/subject searches, against a deterministic in-memory IMAP mailbox.
 *
 * @package DataMachine\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['filters']  = array();
	$GLOBALS['logged']   = array();

	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		foreach ( $GLOBALS['filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
	function add_filter( string $hook, callable $callback ): void {
		$GLOBALS['filters'][ $hook ][] = $callback;
	}
	function do_action( string $hook, mixed ...$args ): void {
		$GLOBALS['logged'][] = array( $hook, $args );
	}
	class WP_Error {
		public function __construct( private string $code, private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
	}
	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}
	function is_email( mixed $value ): bool {
		return is_string( $value ) && false !== filter_var( $value, FILTER_VALIDATE_EMAIL );
	}
	function __( string $text, string $domain = '' ): string {
		return $text;
	}

	// Same contract as the shared filter in inc/Engine/Filters/Handlers.php.
	add_filter(
		'datamachine_timeframe_limit',
		static function ( $default_value, $timeframe ) {
			$map = array(
				'24_hours' => '-24 hours',
				'72_hours' => '-72 hours',
				'7_days'   => '-7 days',
				'30_days'  => '-30 days',
			);
			return isset( $map[ $timeframe ] ) ? strtotime( $map[ $timeframe ] ) : null;
		}
	);

}

namespace DataMachine\Core\Steps {
	trait HandlerRegistrationTrait {
	}
}

namespace DataMachine\Core\Steps\Fetch\Handlers {
	class FetchHandler {
	}
}

namespace {
	$root = dirname( __DIR__ );
	require_once __DIR__ . '/fixtures/in-memory-imap.php';
	require_once $root . '/inc/Abilities/Fetch/Traits/HasApplyKeywordSearch.php';
	require_once $root . '/inc/Abilities/Fetch/Traits/HasApplyKeywordExclusion.php';
	require_once $root . '/inc/Abilities/Email/EmailMailboxPermission.php';
	require_once $root . '/inc/Abilities/Fetch/FetchEmailAbility.php';
	require_once $root . '/inc/Core/Steps/Fetch/Handlers/Email/Email.php';
	require_once $root . '/inc/Core/Steps/Settings/SettingsHandler.php';
	require_once $root . '/inc/Core/Steps/Fetch/Handlers/FetchHandlerSettings.php';
	require_once $root . '/inc/Core/Steps/Fetch/Handlers/Email/EmailFetchSettings.php';

	$server = InMemoryImap::install();
	$mail   = static fn( string $subject, string $body, string $from ): string => "From: {$from}\r\nSubject: {$subject}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{$body}\r\n";

	$server->messages = array(
		101 => $mail( 'Album out today', 'New single from a band', 'pr@label.test' ),
		102 => $mail( 'High Water Fest Announces 2027 Lineup', 'Jack Johnson and Mt. Joy headline', 'sue@thesyn.test' ),
		103 => $mail( 'WordCamp US Lineup Keeps Growing', 'Speakers announced', 'noreply@wordpress.test' ),
		104 => $mail( 'Press release', 'Rooster Walk festival lineup drops Oct 20', 'info@roosterwalk.test' ),
		105 => $mail( 'Invoice 55', 'Pay by Friday', 'billing@vendor.test' ),
		106 => $mail( 'Big Ears Festival Expands 2027 Lineup', 'The Roots join the bill', 'chad@pitchperfect.test' ),
	);

	// The mailbox the private helpers below work on.
	$mailbox = DataMachine\Core\Email\ImapMailbox::with( array(), 'INBOX', static fn( $open ) => $open );

	$failures = array();
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		echo ( $condition ? 'PASS: ' : 'FAIL: ' ) . $message . "\n";
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};

	$ability   = ( new ReflectionClass( DataMachine\Abilities\Fetch\FetchEmailAbility::class ) )->newInstanceWithoutConstructor();
	$handler   = ( new ReflectionClass( DataMachine\Core\Steps\Fetch\Handlers\Email\Email::class ) )->newInstanceWithoutConstructor();
	$call      = static function ( object $target, string $method, mixed ...$args ): mixed {
		$reflection = new ReflectionMethod( $target, $method );
		return $reflection->invokeArgs( $target, $args );
	};
	$select    = static function ( array $config, int $offset, int $max, array $uids = array( 106, 105, 104, 103, 102, 101 ) ) use ( $ability, $server, $mailbox ): array {
		$server->log = array();
		$logs        = array();
		$reflection  = new ReflectionMethod( $ability, 'selectUids' );
		$result         = $reflection->invokeArgs( $ability, array( $mailbox, $uids, $config, $offset, $max, &$logs ) );
		$result['logs'] = $logs;
		return $result;
	};
	$count_ops = static fn( string $op ): int => $server->count( $op );

	// No keywords: plain pagination, nothing fetched during selection.
	$plain = $select( array(
		'search'           => '',
		'exclude_keywords' => '',
	), 0, 2 );
	$assert( array( 106, 105 ) === $plain['uids'], 'without keywords the newest page is selected' );
	$assert( 6 === $plain['total_matches'] && true === $plain['has_more'], 'without keywords totals and has_more are exact' );
	$assert( 0 === $count_ops( 'headers' ) && 0 === $count_ops( 'body' ), 'without keywords selection fetches no headers or bodies' );

	// Include keywords: subject or body matches, filtered before the cap.
	$lineup = $select( array(
		'search'           => 'lineup',
		'exclude_keywords' => '',
	), 0, 10 );
	$assert( array( 106, 104, 103, 102 ) === $lineup['uids'], 'include keywords match subject or body text' );
	$assert( 3 === $count_ops( 'body' ), 'bodies are only read when the subject does not match' );

	// Exclude keywords on top of include keywords.
	$festivals = $select( array(
		'search'           => 'lineup, festival',
		'exclude_keywords' => 'WordCamp',
	), 0, 10 );
	$assert( array( 106, 104, 102 ) === $festivals['uids'], 'exclude keywords drop matching messages' );

	$no_invoices = $select( array(
		'search'           => '',
		'exclude_keywords' => 'Friday',
	), 0, 10 );
	$assert( ! in_array( 105, $no_invoices['uids'], true ), 'exclude keywords also check body text' );

	// Matches are not starved by the cap: one match per page, newest first.
	$page_one = $select( array(
		'search'           => 'lineup',
		'exclude_keywords' => '',
	), 0, 1 );
	$assert( array( 106 ) === $page_one['uids'] && true === $page_one['has_more'], 'page one returns the newest match' );
	$assert( 1 === $count_ops( 'headers' ), 'scan stops as soon as the page is filled' );
	$page_two = $select( array(
		'search'           => 'lineup',
		'exclude_keywords' => '',
	), 1, 1 );
	$assert( array( 104 ) === $page_two['uids'], 'offset skips earlier matches, not earlier messages' );

	// Scan limit is bounded and logged.
	for ( $uid = 1000; $uid <= 1500; ++$uid ) {
		$server->messages[ $uid ] = $mail( 'Unrelated subject', 'Unrelated body', 'sender@example.test' );
	}
	$limited = $select( array(
		'search'           => 'no such message',
		'exclude_keywords' => '',
	), 0, 5, range( 1000, 1500 ) );
	$assert( array() === $limited['uids'] && true === $limited['has_more'], 'scan limit stops early and reports has_more' );
	$assert( 500 === $count_ops( 'headers' ), 'scan limit caps candidates read' );
	$assert( 1 === count( $limited['logs'] ) && 'warning' === $limited['logs'][0]['level'], 'hitting the scan limit logs a warning' );

	// Multiple criteria: merged, deduped, newest first.
	$server->searches = array(
		'FLAGGED'                       => array( 101, 104 ),
		'BODY festival'                 => array( 104, 106, 102 ),
		'UNSEEN BODY nothing'           => array(),
		'SUBJECT "say \\"hi\\"" SINCE 1-Dec-2026' => array( 105 ),
	);
	$merged           = $call( $ability, 'searchUids', $mailbox, array( 'FLAGGED', 'BODY "festival"', 'UNSEEN BODY "nothing"' ) );
	$assert( array( 106, 104, 102, 101 ) === $merged, 'OR searches merge, dedupe and sort newest first' );
	$assert( array( 104, 101 ) === $call( $ability, 'searchUids', $mailbox, 'FLAGGED' ), 'a single criteria string still works' );
	$assert( array( 105 ) === $call( $ability, 'searchUids', $mailbox, 'SUBJECT "say \"hi\"" SINCE "1-Dec-2026"' ), 'quoted text and dates reach the server' );
	foreach ( array( 'BOGUS', 'FROM', 'SINCE yesterday' ) as $invalid ) {
		$result = DataMachine\Core\Email\ImapMailbox::with( array(), 'INBOX', static fn( $open ) => $open->search( $invalid ) );
		$assert( is_wp_error( $result ) && 'email_search_invalid' === $result->get_error_code(), "an invalid search is an error, not an empty mailbox: {$invalid}" );
	}

	$fields = DataMachine\Core\Steps\Fetch\Handlers\Email\EmailFetchSettings::get_fields();
	$assert( 'text' === ( $fields['to_filter']['type'] ?? null ), 'recipient filter is exposed as a text setting' );

	// Handler criteria building.
	$criteria = $call( $handler, 'buildSearchCriteria', array() );
	$assert( 'UNSEEN' === $criteria, 'no filters keep the default criteria as a single string' );

	$criteria = $call(
		$handler,
		'buildSearchCriteria',
		array(
			'search_criteria' => 'FLAGGED',
			'from_filter'     => ' , ',
			'to_filter'       => '',
		)
	);
	$assert( 'FLAGGED' === $criteria, 'blank address filters keep the custom base as a single string' );

	$criteria = $call( $handler, 'buildSearchCriteria', array(
		'search_criteria' => 'ALL',
		'timeframe_limit' => 'all_time',
	) );
	$assert( 'ALL' === $criteria, 'all_time adds no SINCE' );

	$criteria = $call( $handler, 'buildSearchCriteria', array(
		'search_criteria' => 'ALL',
		'timeframe_limit' => '72_hours',
	) );
	$assert( 'ALL SINCE "' . gmdate( 'j-M-Y', strtotime( '-72 hours' ) ) . '"' === $criteria, '72_hours maps to a SINCE date through the shared filter' );

	$GLOBALS['logged'] = array();
	$criteria          = $call( $handler, 'buildSearchCriteria', array(
		'search_criteria' => 'ALL',
		'timeframe_limit' => '90_days',
	) );
	$assert( 'ALL' === $criteria, 'unknown timeframe adds no SINCE' );
	$assert( 1 === count( $GLOBALS['logged'] ) && 'warning' === $GLOBALS['logged'][0][1][0], 'unknown timeframe logs a warning' );

	$criteria = $call(
		$handler,
		'buildSearchCriteria',
		array( 'to_filter' => ' press@example.test, , news@example.test ' )
	);
	$assert(
		array(
			'UNSEEN TO "press@example.test"',
			'UNSEEN TO "news@example.test"',
			'UNSEEN CC "press@example.test"',
			'UNSEEN CC "news@example.test"',
		) === $criteria,
		'recipient filters trim values and make independent TO and CC searches'
	);

	$criteria = $call( $handler, 'buildSearchCriteria', array( 'from_filter' => 'sue@thesyn.test, chad@pitchperfect.test' ) );
	$assert(
		array( 'UNSEEN FROM "sue@thesyn.test"', 'UNSEEN FROM "chad@pitchperfect.test"' ) === $criteria,
		'sender-only filters keep one search per address'
	);
	$criteria = $call( $handler, 'buildSearchCriteria', array( 'from_filter' => 'sue@thesyn.test' ) );
	$assert( 'UNSEEN FROM "sue@thesyn.test"' === $criteria, 'one sender still returns a single string' );

	$criteria = $call(
		$handler,
		'buildSearchCriteria',
		array(
			'from_filter' => 'sue@thesyn.test',
			'to_filter'   => 'press@example.test',
		)
	);
	$assert(
		array( 'UNSEEN FROM "sue@thesyn.test"', 'UNSEEN TO "press@example.test"', 'UNSEEN CC "press@example.test"' ) === $criteria,
		'sender and recipient criteria are alternatives, not ANDed'
	);
	$server->searches = array(
		'UNSEEN FROM sue@thesyn.test'  => array( 102 ),
		'UNSEEN TO press@example.test' => array( 101, 104 ),
		'UNSEEN CC press@example.test' => array( 104, 106 ),
	);
	$merged           = $call( $ability, 'searchUids', $mailbox, $criteria );
	$assert( array( 106, 104, 102, 101 ) === $merged, 'sender, To and Cc matches form a deduplicated union' );

	$criteria = $call(
		$handler,
		'buildSearchCriteria',
		array(
			'search_criteria' => 'ALL',
			'from_filter'     => 'sue@thesyn.test',
			'to_filter'       => 'press@example.test',
			'subject_filter'  => 'lineup,festival',
			'timeframe_limit' => '7_days',
		)
	);
	$since    = ' SINCE "' . gmdate( 'j-M-Y', strtotime( '-7 days' ) ) . '"';
	$assert(
		array(
			'ALL FROM "sue@thesyn.test" SUBJECT "lineup"' . $since,
			'ALL FROM "sue@thesyn.test" SUBJECT "festival"' . $since,
			'ALL TO "press@example.test" SUBJECT "lineup"' . $since,
			'ALL TO "press@example.test" SUBJECT "festival"' . $since,
			'ALL CC "press@example.test" SUBJECT "lineup"' . $since,
			'ALL CC "press@example.test" SUBJECT "festival"' . $since,
		) === $criteria,
		'every address alternative gets all subject combinations and the same SINCE date'
	);

	$criteria = $call( $handler, 'buildSearchCriteria', array(
		'search_criteria' => 'UNSEEN',
		'subject_filter'  => 'say "hi"',
	) );
	$assert( 'UNSEEN SUBJECT "say \"hi\""' === $criteria, 'single subject stays a string and quotes are escaped' );

	if ( $failures ) {
		fwrite( STDERR, count( $failures ) . " failure(s)\n" );
		exit( 1 );
	}
	echo "All email fetch filter checks passed.\n";
}
