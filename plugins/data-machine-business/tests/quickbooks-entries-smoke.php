<?php
/**
 * Exercise QuickBooks proposals and the real approval resolver without Intuit access.
 *
 * @package DataMachineBusiness\Tests
 */

use DataMachine\Abilities\PermissionHelper;
use DataMachineBusiness\Bootstrap\ProviderModules;

$core = dirname( __DIR__, 2 ) . '/data-machine';
require $core . '/tests/agents-api-loader.php';
$fixtures = dirname( datamachine_tests_agents_api_bootstrap_path() ) . '/tests';
require $fixtures . '/agents-api-smoke-helpers.php';
require $fixtures . '/fixtures/conversation-sqlite.php';
require $core . '/tests/smoke-bootstrap.php';

define( 'WPINC', 'wp-includes' );
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'DataMachineBusiness\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$path = dirname( __DIR__ ) . '/inc/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $path ) ) {
			require $path;
		}
	}
} );

// Standalone WordPress host shims; pending actions run against the real table store in SQLite.
function get_current_user_id(): int { return $GLOBALS['current_user_id'] ?? 1; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function user_can( $id, $cap ): bool { return 1 === $id && 'manage_options' === $cap; }
function current_user_can( $cap ): bool { return user_can( get_current_user_id(), $cap ); }
function wp_is_serving_rest_request(): bool { return true; }
function rest_get_authenticated_app_password(): ?string { return null; }
function wp_doing_cron(): bool { return false; }
function is_multisite(): bool { return false; }
function get_current_blog_id(): int { return 1; }
function wp_cache_delete( ...$args ): bool { return true; }
function site_url( $path = '' ): string { return 'https://example.test' . $path; }
function home_url(): string { return site_url(); }
function untrailingslashit( $value ): string { return rtrim( $value, '/\\' ); }
function wp_salt( $scheme = 'auth' ): string { return 'quickbooks-entries-smoke-' . $scheme; }
function wp_unslash( $value ): string { return stripslashes( $value ); }
function sanitize_text_field( $value ): string { return trim( $value ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
function absint( $value ): int { return abs( (int) $value ); }
function wp_strip_all_tags( $value ): string { return strip_tags( $value ); }
function wp_check_invalid_utf8( $value ): string { return preg_match( '//u', $value ) ? $value : ''; }
function maybe_serialize( $value ): string { return serialize( $value ); }
function add_query_arg( $args, $url ): string { return $url . '?' . http_build_query( $args ); }
function set_transient( $name, $value, $ttl ): bool { return update_option( $name, $value ); }
function get_transient( $name ) { return get_option( $name ); }
function delete_transient( $name ): bool { return delete_option( $name ); }
function get_site_option( $name, $default = false ) { return get_option( $name, $default ); }
function update_site_option( $name, $value ): bool { return update_option( $name, $value ); }
function add_option( $name, $value ): bool { return false === get_option( $name ) && update_option( $name, $value ); }
function wp_generate_uuid4(): string { return vsprintf( '%s%s-%s-4%s-8%s-%s%s%s', str_split( bin2hex( random_bytes( 16 ) ), 4 ) ); }
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['abilities'][ $name ] ); }
function wp_register_ability( $name, $definition ): void { $GLOBALS['abilities'][ $name ] = $definition; }

$GLOBALS['wp_rest_auth_cookie'] = true;
$GLOBALS['wpdb'] = new class() extends wpdb {
	public string $base_prefix = 'wp_';
	public function get_row( string $sql, string $format ): ?array { return $this->get_results( $sql, $format )[0] ?? null; }
};
$GLOBALS['wpdb']->query( 'CREATE TABLE wp_datamachine_agents (agent_id INTEGER, owner_id INTEGER)' );
$GLOBALS['wpdb']->insert( 'wp_datamachine_agents', array( 'agent_id' => 7, 'owner_id' => 1 ) );

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function run_ability( string $name, array $input ): mixed {
	$ability = $GLOBALS['abilities'][ $name ];
	$allowed = $ability['permission_callback']( $input );
	return true === $allowed ? $ability['execute_callback']( $input ) : new WP_Error( 'ability_forbidden', 'Permission denied.' );
}

// Stub HTTP only below HttpClient. Intuit commits the journal before its response times out.
function wp_remote_get( $url, $args ): array|WP_Error { return wp_remote_request( $url, $args + array( 'method' => 'GET' ) ); }
function wp_remote_retrieve_body( $response ): string { return $response['body']; }
function wp_remote_retrieve_response_code( $response ): int { return $response['response']['code']; }
function wp_remote_retrieve_headers( $response ): array { return array(); }
function wp_remote_request( $url, $args ): array|WP_Error {
	$GLOBALS['requests'][] = array( $url, $args );
	check( 0 === $args['redirection'], 'HTTP must not follow redirects' );
	if ( 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer' === $url ) {
		$data = array( 'access_token' => 'token', 'refresh_token' => 'refresh', 'expires_in' => 3600 );
	} else {
		$base = 'https://sandbox-quickbooks.api.intuit.com/v3/company/12345/';
		check( str_starts_with( $url, $base ) && 'Bearer token' === $args['headers']['Authorization'], 'correct company, host and token' );
		$route = substr( $url, strlen( $base ) );
		if ( 'GET' === $args['method'] ) {
			$data = match ( $route ) {
				'companyinfo/12345' => array( 'CompanyInfo' => array( 'CompanyName' => 'Smoke Company' ) ),
				'preferences'      => array( 'Preferences' => array( 'AccountingInfoPrefs' => array( 'BookCloseDate' => '2026-02-28' ) ) ),
				'purchase/42'      => array( 'Purchase' => $GLOBALS['purchase'] ),
				'query?' . http_build_query( array( 'query' => "SELECT * FROM Account WHERE Id IN ('20', '30', '80', '81') STARTPOSITION 1 MAXRESULTS 4" ), '', '&', PHP_QUERY_RFC3986 ) => array( 'QueryResponse' => array( 'Account' => $GLOBALS['accounts'] ) ),
				'purchase/43'      => array( 'Purchase' => $GLOBALS['changed'] ),
				default            => throw new RuntimeException( "Unexpected read: $route" ),
			};
		} else {
			check( 'POST' === $args['method'] && 'application/json' === $args['headers']['Content-Type'], 'approved writes use JSON POST' );
			parse_str( parse_url( $url, PHP_URL_QUERY ), $params );
			$id = $params['requestid'] ?? '';
			check( '' !== $id && strlen( $id ) <= 50, 'one valid Intuit request ID per entry' );
			$GLOBALS['posts'][] = array( $url, $args['body'] );
			if ( str_starts_with( $route, 'journalentry?' ) ) {
				check( array( 'requestid' ) === array_keys( $params ), 'journal endpoint creates without an operation flag' );
				if ( ! isset( $GLOBALS['journals'][ $id ] ) ) {
					$GLOBALS['journals'][ $id ] = '501';
					return array( 'response' => array( 'code' => 504 ), 'body' => '' );
				}
				$data = array( 'JournalEntry' => array( 'Id' => $GLOBALS['journals'][ $id ] ) );
			} else {
				check( str_starts_with( $route, 'purchase?' ) && 'update' === $params['operation'], 'purchase uses the update endpoint' );
				$data = array( 'Purchase' => array( 'Id' => '42' ) );
			}
		}
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $data ) );
}

datamachine_tests_require_agents_api();
foreach ( ProviderModules::all() as $module ) {
	if ( 'quickbooks' === $module->id() ) {
		$module->register();
	}
}
do_action( 'wp_abilities_api_init' );
$auth = apply_filters( 'datamachine_auth_providers', array() )['quickbooks'];
check( $auth->save_config( array( 'client_id' => 'client', 'client_secret' => 'secret', 'environment' => 'sandbox' ) ), 'save config' );
parse_str( parse_url( $auth->get_authorization_url(), PHP_URL_QUERY ), $params );
$_GET = array( 'code' => 'consent', 'realmId' => '12345', 'state' => $params['state'] );
check( true === $auth->handle_oauth_callback( false ), 'connect company' );
$_GET = array();

$line = array(
	'Id'                            => '1',
	'Amount'                        => 12.34,
	'Description'                   => 'Printer paper',
	'DetailType'                    => 'AccountBasedExpenseLineDetail',
	'AccountBasedExpenseLineDetail' => array( 'AccountRef' => array( 'value' => '80' ), 'BillableStatus' => 'NotBillable' ),
);
$other_line = array_replace( $line, array( 'Id' => '2', 'Amount' => 5, 'Description' => 'Unchanged line' ) );
$GLOBALS['purchase'] = array( 'Id' => '42', 'SyncToken' => '0', 'TxnDate' => '2026-03-01', 'PrivateNote' => 'Receipt', 'PaymentType' => 'CreditCard', 'AccountRef' => array( 'value' => '41' ), 'Line' => array( $line, $other_line ) );
$GLOBALS['changed']  = array( 'Id' => '43', 'SyncToken' => '0' ) + $GLOBALS['purchase'];
$grant = array( 'company' => '12345', 'agent_id' => 7, 'grant' => true );
check( ! is_wp_error( run_ability( 'datamachine/quickbooks-grant', $grant ) ), 'grant read' );
PermissionHelper::set_agent_context( 7, 1 );
$read = static fn( string $id ): array => run_ability( 'datamachine/quickbooks-read', array( 'company' => '12345', 'action' => 'entity', 'entity' => 'Purchase', 'id' => $id ) )['data']['Purchase'];
$snapshot = static fn( array $txn ): array => array(
	'type'       => 'recategorize',
	'entity'     => 'Purchase',
	'id'         => $txn['Id'],
	'sync_token' => $txn['SyncToken'],
	'date'       => $txn['TxnDate'],
	'memo'       => $txn['PrivateNote'],
	'lines'      => $txn['Line'],
	'line_id'    => '1',
	'account_id' => '81',
);
$journal = array(
	'type'  => 'journal',
	'date'  => '2026-03-01',
	'memo'  => 'March accrual',
	'lines' => array(
		array( 'account_id' => '20', 'amount_cents' => 2500, 'side' => 'Debit' ),
		array( 'account_id' => '30', 'amount_cents' => 2500, 'side' => 'Credit' ),
	),
);
$input = array( 'company' => '12345', 'entries' => array( $journal, $snapshot( $read( '42' ) ), $snapshot( $read( '43' ) ), array_replace( $journal, array( 'date' => '2026-02-28' ) ) ) );
$propose = static fn( string $company = '12345' ): mixed => run_ability( 'datamachine/quickbooks-propose-entries', array( 'company' => $company ) + $input );
check( is_wp_error( $propose( '99999' ) ), 'an agent cannot propose for a company it has no access to' );
$before  = count( $GLOBALS['requests'] );
$GLOBALS['accounts'] = array( array( 'Id' => '20', 'Name' => 'Rent' ), array( 'Id' => '30', 'Name' => 'Accrued' ), array( 'Id' => '80', 'Name' => 'Uncategorized Expense' ) );
check( 'quickbooks_account_unavailable' === $propose()->get_error_code(), 'an unknown target account is refused' );
$GLOBALS['accounts'][] = array( 'Id' => '81', 'Name' => 'Supplies', 'FullyQualifiedName' => 'Office:Supplies' );
$staged  = $propose();
check( ! is_wp_error( $staged ) && ! empty( $staged['staged'] ), 'stage using the registered proposal ability' );
check( empty( $GLOBALS['posts'] ), 'nothing is written during proposal' );
$before = count( $GLOBALS['requests'] );
$preview = $staged['payload']['preview'];
check( 'Smoke Company' === $preview['name'] && 5000 === $preview['journal_totals_cents']['Debit'], 'preview identifies company and journal totals' );
check( 'Uncategorized Expense' === $preview['entries'][1]['before']['account_name'] && 'Office:Supplies' === $preview['entries'][1]['after']['account_name'] && 'Rent' === $preview['entries'][0]['lines'][0]['account_name'], 'preview names the accounts' );
$resolve = static fn(): mixed => run_ability( 'agents/resolve-pending-action', array( 'action_id' => $staged['action_id'], 'decision' => 'accepted', 'payload' => array( 'entries' => array() ) ) );
check( is_wp_error( $resolve() ) && $before === count( $GLOBALS['requests'] ), 'the proposing agent cannot approve' );
PermissionHelper::clear_agent_context();
$GLOBALS['changed']['SyncToken'] = '1';
$accepted = $resolve();
check( ! is_wp_error( $accepted ), is_wp_error( $accepted ) ? $accepted->get_error_message() : 'human can approve' );
$result = $accepted['result'];
check( 'user:1' === $result['approved_by'] && array( '501', '42' ) === array_column( $result['posted'], 'id' ), 'result reports approver and QuickBooks IDs' );
check( array( 'quickbooks_transaction_changed', 'quickbooks_closed_period' ) === array_column( $result['failed'], 'code' ) && '43' === $result['failed'][0]['id'], 'stale and closed items are refused individually' );
$posts = $GLOBALS['posts'];
check( 3 === count( $posts ) && $posts[0] === $posts[1] && 1 === count( $GLOBALS['journals'] ), 'timeout repeats identical request and creates no duplicate' );
check( array(
	'TxnDate'     => '2026-03-01',
	'PrivateNote' => 'March accrual',
	'Line'        => array_map( static fn( array $line ): array => array(
		'Amount'                 => 25,
		'DetailType'             => 'JournalEntryLineDetail',
		'Description'            => 'March accrual',
		'JournalEntryLineDetail' => array( 'PostingType' => $line['side'], 'AccountRef' => array( 'value' => $line['account_id'] ) ),
	), $journal['lines'] ),
) === json_decode( $posts[0][1], true ), 'journal was posted unchanged' );
$line['AccountBasedExpenseLineDetail']['AccountRef']['value'] = '81';
check( array( 'sparse' => false, 'Line' => array( $line, $other_line ) ) + $GLOBALS['purchase'] == json_decode( $posts[2][1], true ), 'recategorization sends the whole transaction with only the approved account changed' );
check( is_wp_error( $resolve() ) && $posts === $GLOBALS['posts'], 'repeat approval posts nothing' );
PermissionHelper::set_agent_context( 7, 1 );
$pending = $propose();
check( ! empty( $pending['staged'] ), 'stage another batch before revoking access' );
PermissionHelper::clear_agent_context();
check( ! is_wp_error( run_ability( 'datamachine/quickbooks-grant', array_replace( $grant, array( 'grant' => false ) ) ) ), 'revoke access' );
$before = count( $GLOBALS['requests'] );
$revoked = run_ability( 'agents/resolve-pending-action', array( 'action_id' => $pending['action_id'], 'decision' => 'accepted' ) );
check( array( 'quickbooks_access_changed' ) === array_values( array_unique( array_column( $revoked['result']['failed'], 'code' ) ) ) && $before === count( $GLOBALS['requests'] ), 'revoked access stops posting even after staging' );
$GLOBALS['current_user_id'] = 2;
check( is_wp_error( $propose() ), 'a signed-in non-administrator cannot propose without an agent' );
$GLOBALS['current_user_id'] = 0;
check( is_wp_error( $propose() ), 'an anonymous caller cannot propose' );
unset( $GLOBALS['current_user_id'] );
check( is_wp_error( $propose( '99999' ) ), 'even an administrator needs a connected company' );
$admin = $propose();
check( ! empty( $admin['staged'] ) && $posts === $GLOBALS['posts'], 'an administrator without an agent stages a proposal without posting' );
$action = \DataMachine\Engine\AI\Actions\PendingActionHelper::store()->get( $admin['action_id'] );
check( null === $action->get_agent() && 'user:1' === $action->get_creator(), 'the admin proposal belongs to the human, not an agent' );
$approved = run_ability( 'agents/resolve-pending-action', array( 'action_id' => $admin['action_id'], 'decision' => 'accepted' ) );
check( 2 === count( $approved['result']['posted'] ?? array() ), 'the existing approval handler posts the admin proposal' );
echo "QuickBooks entries smoke passed.\n";
