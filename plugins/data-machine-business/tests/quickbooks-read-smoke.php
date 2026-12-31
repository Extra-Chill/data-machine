<?php
/**
 * Standalone QuickBooks behavior smoke; no Intuit account or network required.
 *
 * @package DataMachineBusiness\Tests
 */

use DataMachine\Abilities\PermissionHelper;
use DataMachineBusiness\Bootstrap\ProviderModules;
use DataMachineBusiness\QuickBooks\ReadClient;

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );

$core = dirname( __DIR__, 2 ) . '/data-machine';
require $core . '/tests/smoke-bootstrap.php';
$business = dirname( __DIR__ ) . '/inc';
require $business . '/Bootstrap/ProviderModule.php';
require $business . '/Bootstrap/ProviderModules.php';
require $business . '/OAuth/Providers/QuickBooksAuth.php';
require $business . '/Abilities/QuickBooks/QuickBooksAbilities.php';
require $business . '/Abilities/QuickBooks/QuickBooksEntries.php';
require $business . '/QuickBooks/ReadClient.php';
require $business . '/QuickBooks/EntryBatch.php';

// Standalone WordPress host shims. Do not replace Data Machine classes.
class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ): string { return $text; }
function absint( $value ): int { return abs( (int) $value ); }
function get_current_user_id(): int { return 1; }
function is_user_logged_in(): bool { return true; }
function user_can( $id, $cap ): bool { return 1 === $id && 'manage_options' === $cap; }
function current_user_can( $cap ): bool { return user_can( get_current_user_id(), $cap ); }
function wp_doing_cron(): bool { return false; }
function is_multisite(): bool { return false; }
function get_current_blog_id(): int { return 1; }
function wp_cache_delete( ...$args ): bool { return true; }
function site_url( $path = '' ): string { return 'https://example.test' . $path; }
function home_url(): string { return site_url(); }
function wp_salt( $scheme = 'auth' ): string { return 'quickbooks-smoke-salt-' . $scheme; }
function wp_unslash( $value ): string { return stripslashes( $value ); }
function sanitize_text_field( $value ): string { return trim( $value ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
function maybe_serialize( $value ): string { return serialize( $value ); }
function add_query_arg( $args, $url ): string { return $url . '?' . http_build_query( $args ); }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function set_transient( $name, $value, $ttl ): bool { return update_option( $name, $value ); }
function get_transient( $name ) { return get_option( $name ); }
function delete_transient( $name ): bool { return delete_option( $name ); }
function get_site_option( $name, $default = false ) { return get_option( $name, $default ); }
function update_site_option( $name, $value ): bool { return update_option( $name, $value ); }
function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function add_option( $name, $value ): bool {
	return ! isset( $GLOBALS['options'][ $name ] ) && update_option( $name, $value );
}
function update_option( $name, $value ): bool {
	if ( isset( $GLOBALS['options'][ $name ] ) && $GLOBALS['options'][ $name ] === $value ) {
		return false;
	}
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function delete_option( $name ): bool { unset( $GLOBALS['options'][ $name ] ); return true; }
function add_filter( $name, $callback ): void { $GLOBALS['hooks'][ $name ][] = $callback; }
function apply_filters( $name, $value, ...$args ) {
	foreach ( $GLOBALS['hooks'][ $name ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function add_action( $name, $callback ): void { add_filter( $name, $callback ); }
function do_action( $name, ...$args ): void {
	foreach ( $GLOBALS['hooks'][ $name ] ?? array() as $callback ) {
		$callback( ...$args );
	}
}
function doing_action( $name ): bool { return false; }
function did_action( $name ): int { return 0; }
function wp_register_ability( $name, $definition ): void { $GLOBALS['abilities'][ $name ] = $definition; }

$GLOBALS['wpdb'] = new class() {
	public string $base_prefix = 'wp_';
	public function prepare( $sql, ...$args ): array { return $args; }
	public function get_row( $query, $format ): ?array {
		return array( 'wp_datamachine_agents', 7 ) === $query ? array( 'agent_id' => 7, 'owner_id' => 1 ) : null;
	}
};

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// Fake only the external HTTP behavior beneath the real HttpClient.
function wp_remote_get( $url, $args ): array { return wp_remote_request( $url, $args + array( 'method' => 'GET' ) ); }
function wp_remote_retrieve_body( $response ): string { return $response['body']; }
function wp_remote_retrieve_response_code( $response ): int { return $response['response']['code']; }
function wp_remote_retrieve_headers( $response ): array { return array(); }
function wp_remote_request( $url, $args ): array {
	$GLOBALS['requests'][] = array( $url, $args );
	check( 0 === $args['redirection'], 'Intuit requests do not follow redirects' );
	if ( 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer' === $url ) {
		check( 'POST' === $args['method'] && 'Basic Y2xpZW50OnNlY3JldA==' === $args['headers']['Authorization'], 'token endpoint uses POST with Basic client credentials' );
		$body = $args['body'];
		if ( 'authorization_code' === $body['grant_type'] ) {
			$company = array( 'consent-first' => '12345', 'consent-second' => '67890', 'consent-production' => '11111' )[ $body['code'] ] ?? '';
			check( '' !== $company && ! isset( $body['realmId'] ), 'exchanges the code, not the company ID' );
			$data = array( 'access_token' => "token-$company", 'refresh_token' => "refresh-$company", 'expires_in' => '12345' === $company ? 1 : 3600 );
		} else {
			check( 'refresh_token' === $body['grant_type'] && 'refresh-12345' === $body['refresh_token'], 'refresh uses the requested company token' );
			$before = count( $GLOBALS['requests'] );
			$blocked = $GLOBALS['client']->request( '12345', 'GET', 'query', array( 'entity' => 'Invoice' ) );
			check( is_wp_error( $blocked ) && 'named_auth_busy' === $blocked->get_error_code() && $before === count( $GLOBALS['requests'] ), 'a competing job cannot reuse the in-flight refresh token' );
			$data = array( 'access_token' => 'rotated-access', 'refresh_token' => 'rotated-refresh', 'expires_in' => 3600 );
		}
	} elseif ( preg_match( '#/v3/company/(\d+)/companyinfo/\1$#', $url, $matches ) ) {
		$company = $matches[1];
		$host    = '11111' === $company ? 'https://quickbooks.api.intuit.com' : 'https://sandbox-quickbooks.api.intuit.com';
		check( $host . "/v3/company/$company/companyinfo/$company" === $url, 'company info uses the correct environment and realm' );
		check( 'GET' === $args['method'] && "Bearer token-$company" === $args['headers']['Authorization'], 'company info uses the requested company token' );
		if ( '11111' === $company && empty( $GLOBALS['production_name_available'] ) ) {
			return array( 'response' => array( 'code' => 503 ), 'body' => '' );
		}
		$names = array( '12345' => 'First Company', '67890' => 'Second Company', '11111' => 'Production Company' );
		$data  = array( 'CompanyInfo' => array( 'Id' => $company, 'CompanyName' => $names[ $company ] ) );
	} else {
		check( 'GET' === $args['method'] && 'Bearer rotated-access' === $args['headers']['Authorization'], 'uses the rotated access token for reads' );
		check( str_starts_with( $url, 'https://sandbox-quickbooks.api.intuit.com/v3/company/12345/' ), 'read is pinned to granted sandbox company' );
		parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
		if ( str_ends_with( parse_url( $url, PHP_URL_PATH ), '/query' ) ) {
			check( str_contains( $query['query'], "FROM Account WHERE Name IN ('Uncategorized Income', 'Uncategorized Expense', 'Uncategorized Asset')" ), 'looks up uncategorized accounts' );
			$data = array( 'QueryResponse' => array( 'Account' => array( array( 'Id' => '80' ) ) ) );
		} else {
			check( str_ends_with( parse_url( $url, PHP_URL_PATH ), '/reports/GeneralLedger' ) && '80' === $query['account'], 'reads only the uncategorized account ledger' );
			$data = array( 'Rows' => array( 'Row' => array( array( 'ColData' => array( array( 'value' => '2026-03-01' ) ) ) ) ) );
		}
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $data ) );
}

foreach ( ProviderModules::all() as $module ) {
	if ( 'quickbooks' === $module->id() ) {
		check( array() === $module->missing_prerequisites(), 'QuickBooks module is available' );
		check( in_array( 'datamachine/quickbooks-companies', $module->capabilities(), true ), 'QuickBooks module declares company discovery' );
		$module->register();
	}
}
do_action( 'wp_abilities_api_init' );
$auth = apply_filters( 'datamachine_auth_providers', array() )['quickbooks'];
$auth->save_config( array( 'client_id' => 'client', 'client_secret' => 'secret', 'environment' => 'sandbox' ) );
$GLOBALS['requests'] = array();
$GLOBALS['client'] = new ReadClient( $auth );

foreach ( array( 'consent-first' => '12345', 'consent-second' => '67890' ) as $code => $company ) {
	$url = $auth->get_authorization_url();
	check( str_starts_with( $url, 'https://appcenter.intuit.com/connect/oauth2?' ), 'uses Intuit consent endpoint' );
	parse_str( parse_url( $url, PHP_URL_QUERY ), $params );
	check( 'com.intuit.quickbooks.accounting' === $params['scope'], 'requests the accounting scope' );
	$_GET = array( 'code' => $code, 'realmId' => $company, 'state' => $params['state'] );
	check( true === $auth->handle_oauth_callback( false ), 'OAuth callback connects each realm' );
}
$_GET = array();
$grant     = $GLOBALS['abilities']['datamachine/quickbooks-grant'];
$read      = $GLOBALS['abilities']['datamachine/quickbooks-read'];
$companies = $GLOBALS['abilities']['datamachine/quickbooks-companies'];
$list      = $companies['execute_callback'];
check( $grant['permission_callback'](), 'administrator may manage grants' );
$granted = $grant['execute_callback']( array( 'company' => '12345', 'agent_id' => 7, 'grant' => true ) );
check( ! is_wp_error( $granted ) && true === $granted['granted'], 'grant is stored for one company' );

parse_str( parse_url( $auth->get_authorization_url(), PHP_URL_QUERY ), $params );
$_GET = array( 'code' => 'consent-first', 'realmId' => '12345', 'state' => $params['state'] );
check( true === $auth->handle_oauth_callback( false ), 'reconnect succeeds after granting access' );
$_GET = array();

$first  = array( 'company' => '12345', 'name' => 'First Company', 'environment' => 'sandbox' );
$second = array( 'company' => '67890', 'name' => 'Second Company', 'environment' => 'sandbox' );
$before = count( $GLOBALS['requests'] );
$stored = get_site_option( 'datamachine_auth_data' );
check( $companies['permission_callback'](), 'administrator can list companies' );
check( array( 'companies' => array( $first + array( 'agent_ids' => array( 7 ) ), $second + array( 'agent_ids' => array() ) ) ) === $list(), 'administrator sees both names, the preserved grant and no credentials' );
PermissionHelper::set_agent_context( 7, 1 );
check( $companies['permission_callback'](), 'agent can list companies' );
check( array( 'companies' => array( $first ) ) === $list(), 'agent sees only the granted company by name, without grant details or credentials' );
check( $before === count( $GLOBALS['requests'] ) && $stored === get_site_option( 'datamachine_auth_data' ), 'listing neither calls Intuit (even for a near-expiry token) nor writes account data' );
check( ! $grant['permission_callback'](), 'agent cannot grant itself access, even with an admin owner' );
$input = array( 'company' => '12345', 'action' => 'uncategorized_transactions' );
check( $read['permission_callback']( $input ), 'granted company passes permission check' );
$before = count( $GLOBALS['requests'] );
$denied = array_replace( $input, array( 'company' => '67890' ) );
check( ! $read['permission_callback']( $denied ) && is_wp_error( $read['execute_callback']( $denied ) ), 'other connected company is refused at preflight and execution' );
check( is_wp_error( $read['execute_callback']( array( 'action' => 'company_info' ) ) ), 'missing company does not fall back' );
foreach ( array( array( 'POST', 'invoice', array() ), array( 'GET', 'invoice/42?operation=delete', array() ), array( 'GET', 'query', array( 'query' => 'DELETE FROM Invoice' ) ) ) as [ $method, $path, $params ] ) {
	$refused = $GLOBALS['client']->request( '12345', $method, $path, $params );
	check( is_wp_error( $refused ) && 'quickbooks_read_only' === $refused->get_error_code(), 'write refused by client' );
}
check( $before === count( $GLOBALS['requests'] ), 'denied reads and writes never reach the network, not even to refresh' );

$result = $read['execute_callback']( $input );
check( ! is_wp_error( $result ) && '12345' === $result['company'] && isset( $result['data']['Rows']['Row'][0] ), 'agent receives the granted company uncategorized transactions' );
check( 'rotated-refresh' === $auth->get_named_account( '12345' )['refresh_token'], 'refresh rotates and persists the new refresh token' );
check( 'refresh-67890' === $auth->get_named_account( '67890' )['refresh_token'], 'rotation leaves the other company unchanged' );
check( $before + 3 === count( $GLOBALS['requests'] ), 'only one refresh and the two expected reads were sent' );
check( ! is_wp_error( $read['execute_callback']( $input ) ) && $before + 5 === count( $GLOBALS['requests'] ), 'next job reads using the stored rotated access token without refreshing again' );
PermissionHelper::clear_agent_context();
$revoked = $grant['execute_callback']( array( 'company' => '12345', 'agent_id' => 7, 'grant' => false ) );
check( ! is_wp_error( $revoked ) && false === $revoked['granted'], 'admin can revoke read access' );
PermissionHelper::set_agent_context( 7, 1 );
check( ! $read['permission_callback']( $input ) && is_wp_error( $read['execute_callback']( $input ) ) && $before + 5 === count( $GLOBALS['requests'] ), 'revocation takes effect without a network call' );
check( array( 'companies' => array() ) === $list(), 'revoked company is no longer listed for the agent' );
PermissionHelper::clear_agent_context();

$before = count( $GLOBALS['requests'] );
parse_str( parse_url( $auth->get_authorization_url(), PHP_URL_QUERY ), $params );
$_GET = array( 'code' => 'consent-first', 'state' => $params['state'] );
$error = $auth->handle_oauth_callback( false );
check( is_wp_error( $error ) && 'quickbooks_realm_invalid' === $error->get_error_code() && $before === count( $GLOBALS['requests'] ), 'a missing realmId cannot exchange or save a token' );

$auth->save_config( array( 'client_id' => 'client', 'client_secret' => 'secret', 'environment' => 'production' ) );
check( is_wp_error( $read['execute_callback']( $input ) ) && $before === count( $GLOBALS['requests'] ), 'a sandbox connection is not reused after a switch to production' );
parse_str( parse_url( $auth->get_authorization_url(), PHP_URL_QUERY ), $params );
$_GET = array( 'code' => 'consent-production', 'realmId' => '11111', 'state' => $params['state'] );
check( true === $auth->handle_oauth_callback( false ), 'production company connects even if the name lookup fails' );
check( $before + 2 === count( $GLOBALS['requests'] ), 'connection attempted one company info lookup after exchange' );
$_GET       = array();
$production = array( 'company' => '11111', 'name' => '11111', 'environment' => 'production', 'agent_ids' => array() );
check( array( 'companies' => array( $production ) ) === $list(), 'unknown name falls back to the company ID and stale sandbox companies are excluded' );
check( $before + 2 === count( $GLOBALS['requests'] ), 'listing does not retry the failed lookup' );

$granted = $grant['execute_callback']( array( 'company' => '11111', 'agent_id' => 7, 'grant' => true ) );
check( ! is_wp_error( $granted ) && true === $granted['granted'], 'a company with a missing name can still be granted' );
$GLOBALS['production_name_available'] = true;
PermissionHelper::set_agent_context( 7, 1 );
$result = $read['execute_callback']( array( 'company' => '11111', 'action' => 'company_info' ) );
PermissionHelper::clear_agent_context();
check( ! is_wp_error( $result ) && '11111' === $result['data']['CompanyInfo']['Id'], 'read works against an explicit production company' );
$production['name']      = 'Production Company';
$production['agent_ids'] = array( 7 );
check( array( 'companies' => array( $production ) ) === $list(), 'the successful company info read backfills the stored name and preserves grants' );
check( 'refresh-11111' === $auth->get_named_account( '11111' )['refresh_token'], 'backfill preserves credentials' );
echo "QuickBooks read smoke passed.\n";
