<?php
/**
 * Standalone Microsoft behavior smoke; no Microsoft account or network required.
 *
 * @package DataMachineBusiness\Tests
 */

use DataMachine\Abilities\PermissionHelper;
use DataMachineBusiness\Bootstrap\ProviderModules;
use DataMachine\Abilities\Email\EmailAbilities;
use DataMachine\Abilities\Email\MailboxAbilities;
use DataMachine\Abilities\Fetch\FetchEmailAbility;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

$core = dirname( __DIR__, 2 ) . '/data-machine';
require $core . '/tests/smoke-bootstrap.php';
$business = dirname( __DIR__ ) . '/inc';
require $business . '/Bootstrap/ProviderModule.php';
require $business . '/Bootstrap/ProviderModules.php';
spl_autoload_register( static function ( string $class ) use ( $business ): void {
	$prefix = 'DataMachineBusiness\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = $business . '/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
} );

// Standalone WordPress host shims. Do not replace Data Machine classes.
class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ): string { return $text; }
function absint( $value ): int { return abs( (int) $value ); }
function get_current_user_id(): int { return $GLOBALS['user_id'] ?? 1; }
function is_user_logged_in(): bool { return true; }
function user_can( $id, $cap ): bool { return ( 1 === $id && 'manage_options' === $cap ) || ( 2 === $id && 'datamachine_use_tools' === $cap ); }
function current_user_can( $cap ): bool { return user_can( get_current_user_id(), $cap ); }
function wp_doing_cron(): bool { return false; }
function is_multisite(): bool { return false; }
function get_current_blog_id(): int { return 1; }
function wp_cache_delete( ...$args ): bool { return true; }
function site_url( $path = '' ): string { return 'https://example.test' . $path; }
function home_url(): string { return site_url(); }
function wp_salt( $scheme = 'auth' ): string { return 'microsoft-smoke-salt-' . $scheme; }
function wp_unslash( $value ): string { return stripslashes( $value ); }
function sanitize_text_field( $value ): string { return trim( $value ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
function maybe_serialize( $value ): string { return serialize( $value ); }
function add_query_arg( $args, $url ): string { return $url . '?' . http_build_query( $args ); }
function wp_parse_url( $url ) { return parse_url( $url ); }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function wp_generate_uuid4(): string { return bin2hex( random_bytes( 16 ) ); }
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
		return in_array( $query, array( array( 'wp_datamachine_agents', 7 ), array( 'wp_datamachine_agents', 8 ) ), true ) ? array( 'agent_id' => $query[1], 'owner_id' => 1 ) : null;
	}
};

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// Fake provider HTTP responses; use actual auth, storage and abilities.
function wp_remote_post( $url, $args ): array { return wp_remote_request( $url, $args + array( 'method' => 'POST' ) ); }
function wp_remote_retrieve_body( $response ): string { return $response['body']; }
function wp_remote_retrieve_response_code( $response ): int { return $response['response']['code']; }
function response( int $status, array $body = array() ): array {
	return array( 'response' => array( 'code' => $status ), 'body' => 204 === $status || 202 === $status ? '' : wp_json_encode( $body ) );
}
function wp_remote_request( $url, $args ): array {
	$GLOBALS['requests'][] = $url;
	check( 0 === $args['redirection'], 'No redirects with credentials' );
	if ( 'https://login.microsoftonline.com/organizations/oauth2/v2.0/token' === $url ) {
		$form = $args['body'];
		check( 'POST' === $args['method'] && 'client' === $form['client_id'] && 'secret' === $form['client_secret'], 'Confidential client POST' );
		if ( 'authorization_code' === $form['grant_type'] ) {
			check( ! empty( $form['code_verifier'] ) && 'https://example.test/datamachine-auth/microsoft/' === $form['redirect_uri'], 'Exchange with PKCE and callback URI' );
			check( 'offline_access Mail.ReadWrite Mail.Send MailboxSettings.ReadWrite' . ( 'first' === $form['code'] ? ' Calendars.ReadBasic' : '' ) === $form['scope'], 'Redeem only the originally requested scopes' );
			$first = 'first' === $form['code'];
			return response( 200, array( 'access_token' => $first ? 'expired-first' : 'access-second', 'refresh_token' => $first ? 'refresh-first' : 'refresh-second', 'expires_in' => $first ? 1 : 3600, 'scope' => $first ? 'Mail.ReadWrite Mail.Send Calendars.ReadBasic' : 'Mail.ReadWrite Mail.Send' ) );
		}
		if ( 'refresh-rotated' === $form['refresh_token'] ) {
			return response( 400, array( 'error' => 'invalid_grant', 'error_description' => 'Never return refresh-rotated' ) );
		}
		check( 'refresh_token' === $form['grant_type'] && 'refresh-first' === $form['refresh_token'], 'Refresh only the owning connection' );
		$before = count( $GLOBALS['requests'] );
		$competing = run_ability( 'fetch-email', array( 'auth_ref' => 'email_imap:first' ) );
		check( is_wp_error( $competing ) && 'named_auth_busy' === $competing->get_error_code() && $before === count( $GLOBALS['requests'] ), 'A competing read cannot exchange the same refresh token' );
		return response( 200, array( 'access_token' => 'access-rotated', 'refresh_token' => 'refresh-rotated', 'expires_in' => 3600, 'scope' => 'Mail.ReadWrite Mail.Send Calendars.ReadBasic' ) );
	}
	if ( str_starts_with( $url, 'https://www.googleapis.com/calendar/v3/' ) ) {
		check( 'Bearer google-access' === $args['headers']['Authorization'], 'Google reads use only the selected Google token' );
		if ( str_starts_with( $url, 'https://www.googleapis.com/calendar/v3/calendars/primary/events?' ) ) {
			return response( 200, array( 'items' => array( array( 'id' => 'google-event', 'summary' => 'Google event', 'start' => array( 'dateTime' => '2026-03-12T17:00:00Z' ), 'end' => array( 'dateTime' => '2026-03-12T18:00:00Z' ) ) ) ) );
		}
		check( 'https://www.googleapis.com/calendar/v3/freeBusy' === $url, 'Google availability uses the freeBusy endpoint' );
		return response( 200, array( 'calendars' => array( 'primary' => array( 'busy' => array( array( 'start' => '2026-03-12T17:00:00Z', 'end' => '2026-03-12T18:00:00Z' ) ) ) ) ) );
	}
	check( str_starts_with( $url, 'https://graph.microsoft.com/v1.0/me/' ), 'Restricted Graph host' );
	check( 'Bearer access-rotated' === $args['headers']['Authorization'], 'Graph uses rotated token for the granted owner' );
	$path = parse_url( $url, PHP_URL_PATH );
	parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
	$row = array( 'id' => 'AbC+xyz/01=', 'internetMessageId' => '<original@example.test>', 'subject' => 'Travel invoice', 'from' => array( 'emailAddress' => array( 'address' => 'vendor@example.test' ) ), 'isRead' => false, 'body' => array( 'content' => 'Here is your invoice.' ) );
	switch ( $path ) {
		case '/v1.0/me/mailFolders/inbox/messages':
			check( 'GET' === $args['method'], 'Reads inbox collection' );
			$GLOBALS['mail_query'] = isset( $query['$skiptoken'] ) ? $GLOBALS['mail_query'] : $query;
			if ( isset( $query['$skiptoken'] ) ) {
				return response( 200, array( 'value' => array( $row ) ) );
			}
			return response( 200, array( 'value' => array( array_replace( $row, array( 'from' => array(), 'subject' => 'Noise' ) ) ), '@odata.nextLink' => empty( $GLOBALS['bad_page'] ) ? 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages?$skiptoken=page' : 'https://example.test/steal' ) );
		case '/v1.0/me/messages/AbC%2Bxyz%2F01%3D':
			check( 'GET' === $args['method'] && str_contains( $query['$select'], 'body' ), 'Opaque ID is encoded as one segment' );
			return response( 200, $row );
		case '/v1.0/me/messages':
			check( "internetMessageId eq '<original@example.test>'" === $query['$filter'], 'Resolve RFC Message-ID in the selected mailbox' );
			return response( 200, array( 'value' => array( array( 'id' => $row['id'] ) ) ) );
		case '/v1.0/me/messages/AbC%2Bxyz%2F01%3D/reply':
			$message = json_decode( $args['body'], true )['message'];
			check( 'POST' === $args['method'] && 'Thank you' === $message['body']['content'] && 'vendor@example.test' === $message['toRecipients'][0]['emailAddress']['address'], 'Threads reply with Graph reply action' );
			return response( 202 );
		case '/v1.0/me/calendarView':
			if ( ! empty( $GLOBALS['denied_graph'] ) ) {
				return response( 401, array( 'error' => array( 'message' => 'Never return access-rotated' ) ) );
			}
			check( 'GET' === $args['method'] && '2026-03-11T00:00:00-04:00' === $query['startDateTime'] && '2026-03-14T00:00:00-04:00' === $query['endDateTime'], 'Calendar view covers all-day events around the range' );
			$event = static fn( string $start, string $end, string $show ) => array( 'id' => $start, 'subject' => 'Standup', 'type' => 'occurrence', 'showAs' => $show, 'start' => array( 'dateTime' => $start ), 'end' => array( 'dateTime' => $end ) );
			if ( ! empty( $GLOBALS['day_off'] ) ) {
				return response( 200, array( 'value' => array( array( 'isAllDay' => true ) + $event( $GLOBALS['day_off'] . 'T00:00:00.0000000', gmdate( 'Y-m-d', strtotime( $GLOBALS['day_off'] . ' +1 day' ) ) . 'T00:00:00.0000000', 'oof' ) ) ) );
			}
			return response( 200, array( 'value' => array( $event( '2026-03-12T13:00:00.0000000', '2026-03-12T14:00:00.0000000', 'busy' ), $event( '2026-03-12T13:30:00', '2026-03-12T14:30:00', 'tentative' ), $event( '2026-03-12T16:00:00', '2026-03-12T17:00:00', 'free' ) ) ) );
	}
	throw new RuntimeException( 'Unexpected Microsoft request' );
}

function run_ability( string $slug, array $input ): array|WP_Error {
	$ability = $GLOBALS['abilities'][ 'datamachine/' . $slug ];
	return $ability['permission_callback']( $input ) ? $ability['execute_callback']( $input ) : new WP_Error( 'forbidden', 'Ability refused the caller.' );
}

add_filter( 'datamachine_auth_providers', static fn( array $providers ) => $providers + array( 'email_imap' => new EmailAuth() ) );
new EmailAbilities();
new FetchEmailAbility();
new MailboxAbilities();
foreach ( ProviderModules::all() as $module ) {
	if ( in_array( $module->id(), array( 'calendar', 'microsoft', 'google-mail-calendar' ), true ) ) {
		check( array() === $module->missing_prerequisites(), $module->id() . ' module is available' );
		$module->register();
	}
}
do_action( 'wp_abilities_api_init' );
foreach ( array( 'google', 'microsoft' ) as $provider ) {
	check( isset( $GLOBALS['abilities'][ "datamachine/$provider-connect" ] ), 'Connecting remains provider-specific' );
	foreach ( array( 'events', 'availability', 'grant' ) as $operation ) {
		check( ! isset( $GLOBALS['abilities'][ "datamachine/$provider-calendar-$operation" ] ), 'No provider-specific calendar ability or alias' );
	}
}
$providers = apply_filters( 'datamachine_auth_providers', array() );
$auth = $providers['microsoft'];
check( $auth->save_config( array( 'client_id' => 'client', 'client_secret' => 'secret', 'tenant' => 'organizations' ) ), 'App settings are saved' );
$GLOBALS['requests'] = array();
foreach ( array( 1 => 'first', 2 => 'second' ) as $id => $name ) {
	$GLOBALS['user_id'] = $id;
	$features = 1 === $id ? array( 'mail', 'calendar' ) : array( 'mail' );
	$start = run_ability( 'microsoft-connect', array( 'connection' => $name, 'features' => $features, 'email' => $name . '@example.test' ) );
	check( ! is_wp_error( $start ) && str_starts_with( $start['oauth_url'], 'https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize?' ), 'Microsoft v2 sign-in URL' );
	parse_str( parse_url( $start['oauth_url'], PHP_URL_QUERY ), $params );
	check( 'offline_access Mail.ReadWrite Mail.Send MailboxSettings.ReadWrite' . ( 1 === $id ? ' Calendars.ReadBasic' : '' ) === $params['scope'], 'Only selected scopes requested' );
	$_GET = array( 'code' => $name, 'state' => $params['state'] );
	$GLOBALS['user_id'] = 3 - $id;
	check( is_wp_error( $auth->handle_oauth_callback( false ) ), 'A different WordPress user cannot finish the sign-in' );
	$GLOBALS['user_id'] = $id;
	check( true === $auth->handle_oauth_callback( false ), 'The initiating user owns the connection' );
	check( is_wp_error( $auth->handle_oauth_callback( false ) ), 'OAuth state cannot be replayed' );
}
$_GET = array();
$range = array( 'connection' => 'second', 'start' => '2026-03-12', 'end' => '2026-03-13', 'time_zone' => 'America/New_York' );
$before = count( $GLOBALS['requests'] );
$error = run_ability( 'calendar-events', $range );
check( is_wp_error( $error ) && 'microsoft_permission_missing' === $error->get_error_code() && str_contains( $error->get_error_message(), 'Reconnect' ) && $before === count( $GLOBALS['requests'] ), 'Mail-only owner must reconnect to use calendar' );
$GLOBALS['user_id'] = 1;
check( ! is_wp_error( run_ability( 'email-mailbox-grant', array( 'name' => 'first', 'agent_id' => 7, 'operations' => array( 'search', 'read', 'reply' ) ) ) ), 'Owner grants mailbox operations' );
$grant = array( 'connection' => 'first', 'agent_id' => 7, 'grant' => true );
check( array( 'granted' => true ) === run_ability( 'calendar-grant', $grant ), 'Owner grants read-only calendar access without a provider for a unique name' );

// Seed an existing Google calendar with the same name; Google consent is exercised in its own smoke.
$google = $providers['google'];
check( $google->save_config( array( 'client_id' => 'google-client', 'client_secret' => 'google-secret' ) ), 'Google app settings are saved' );
check( $google->save_named_account( 'first', array( 'scopes' => array( 'https://www.googleapis.com/auth/gmail.modify' ) ), 'user', 1 ), 'Store a mail-only Google connection with the existing Microsoft name' );
check( ! is_wp_error( run_ability( 'calendar-events', array_replace( $range, array( 'connection' => 'first' ) ) ) ), 'A mail-only connection does not compete with a calendar of the same name' );
$before = count( $GLOBALS['requests'] );
check( $google->save_named_account( 'first', array(
	'access_token'     => 'google-access',
	'token_expires_at' => time() + 3600,
	'app'              => hash( 'sha256', 'google-client' ),
	'scopes'           => array( 'https://www.googleapis.com/auth/calendar.events.owned.readonly', 'https://www.googleapis.com/auth/calendar.freebusy' ),
), 'user', 1 ), 'Store a Google calendar with the existing Microsoft name' );
$range['connection'] = 'first';
foreach ( array( 'calendar-events' => $range, 'calendar-availability' => $range, 'calendar-grant' => $grant ) as $slug => $input ) {
	$error = run_ability( $slug, $input );
	check( is_wp_error( $error ) && 'calendar_connection_ambiguous' === $error->get_error_code() && str_contains( $error->get_error_message(), 'google' ) && str_contains( $error->get_error_message(), 'microsoft' ), 'An owner-visible collision names both providers for each shared ability' );
}
check( $before === count( $GLOBALS['requests'] ), 'Ambiguous lookups do not refresh tokens or read calendars' );
PermissionHelper::set_agent_context( 8, 1 );
foreach ( array( 'calendar-events', 'calendar-availability' ) as $slug ) {
	$missing = run_ability( $slug, array_replace( $range, array( 'connection' => 'absent' ) ) );
	foreach ( array( array(), array( 'provider' => 'google' ), array( 'provider' => 'microsoft' ) ) as $selection ) {
		$hidden = run_ability( $slug, $range + $selection );
		check( is_wp_error( $missing ) && 'calendar_connection_forbidden' === $missing->get_error_code() && is_wp_error( $hidden ) && $missing->get_error_code() === $hidden->get_error_code() && $missing->get_error_message() === $hidden->get_error_message(), 'An ungranted calendar is indistinguishable from a missing one' );
	}
}
$denied_grant = run_ability( 'calendar-grant', array_replace( $grant, array( 'provider' => 'google', 'agent_id' => 8 ) ) );
check( is_wp_error( $denied_grant ) && 'forbidden' === $denied_grant->get_error_code() && $before === count( $GLOBALS['requests'] ), 'An agent cannot grant itself access or trigger HTTP without a grant' );
PermissionHelper::set_agent_context( 7, 1 );
check( is_wp_error( run_ability( 'fetch-email', array( 'auth_ref' => 'email_imap:second' ) ) ) && $before === count( $GLOBALS['requests'] ), 'An ungranted mailbox is refused without HTTP' );
$search = array( 'auth_ref' => 'email_imap:first', 'search_criteria' => 'UNSEEN FROM "vendor@example.test"', 'search' => 'invoice', 'headers_only' => true );
$found = run_ability( 'fetch-email', $search );
check( ! is_wp_error( $found ) && 1 === $found['data']['count'] && 'AbC+xyz/01=' === $found['data']['items'][0]['metadata']['uid'], 'Agent finds one message across Graph pages' );
check( '"("invoice") AND ((from:"vendor@example.test"))"' === str_replace( '\\"', '"', $GLOBALS['mail_query']['$search'] ) && ! isset( $GLOBALS['mail_query']['$orderby'], $GLOBALS['mail_query']['$filter'] ), 'Outlook searches the whole mailbox for the text' );
run_ability( 'fetch-email', array( 'auth_ref' => 'email_imap:first', 'search_criteria' => 'UNSEEN SINCE 1-Mar-2026' ) );
check( 'receivedDateTime ge 2026-03-01T00:00:00Z and isRead eq false' === $GLOBALS['mail_query']['$filter'], 'Outlook filters by date and unread state' );
$read = run_ability( 'fetch-email', array( 'auth_ref' => 'email_imap:first', 'uid' => $found['data']['items'][0]['metadata']['uid'] ) );
check( ! is_wp_error( $read ) && 'Here is your invoice.' === $read['data']['items'][0]['content'], 'Agent reads message contents' );
$reply = run_ability( 'email-reply', array( 'auth_ref' => 'email_imap:first', 'in_reply_to' => $read['data']['items'][0]['metadata']['message_id'], 'to' => 'vendor@example.test', 'subject' => 'Re: Travel invoice', 'body' => 'Thank you' ) );
check( ! is_wp_error( $reply ) && $reply['success'], 'Agent replies through the existing email ability' );
$events = run_ability( 'calendar-events', $range );
check( ! is_wp_error( $events ) && 'occurrence' === $events['events'][0]['type'], 'Event listing returns expanded occurrences' );
$availability = run_ability( 'calendar-availability', $range );
check( ! is_wp_error( $availability ) && array( array( 'start' => '2026-03-12T09:00:00-04:00', 'end' => '2026-03-12T10:30:00-04:00' ) ) === $availability['busy'] && 2 === count( $availability['free'] ), 'Free time excludes merged busy intervals but not free events' );
foreach ( array( '2026-03-12' => 0, '2026-03-13' => 1 ) as $day_off => $free ) {
	$GLOBALS['day_off'] = $day_off;
	$availability       = run_ability( 'calendar-availability', $range );
	check( ! is_wp_error( $availability ) && $free === count( $availability['free'] ) && 1 - $free === count( $availability['busy'] ), 'An all-day event takes exactly its own local day' );
}
$GLOBALS['day_off'] = '';
$GLOBALS['bad_page'] = true;
$before = count( $GLOBALS['requests'] );
$bad = run_ability( 'fetch-email', $search );
check( is_wp_error( $bad ) && 'microsoft_graph_url' === $bad->get_error_code() && $before + 1 === count( $GLOBALS['requests'] ), 'Foreign Graph paging link never dispatched' );
$GLOBALS['denied_graph'] = true;
$denied = run_ability( 'calendar-availability', $range );
check( is_wp_error( $denied ) && 'microsoft_reconnect' === $denied->get_error_code() && ! str_contains( $denied->get_error_message(), 'access-rotated' ), 'Graph authorization failure asks to reconnect without exposing the token' );
$GLOBALS['denied_graph'] = false;
PermissionHelper::clear_agent_context();
check( array( 'granted' => true ) === run_ability( 'calendar-grant', $grant + array( 'provider' => 'google' ) ), 'Explicit provider grants access to the Google calendar' );
PermissionHelper::set_agent_context( 7, 1 );
$ambiguous = run_ability( 'calendar-events', $range );
check( is_wp_error( $ambiguous ) && 'calendar_connection_ambiguous' === $ambiguous->get_error_code(), 'An agent with both grants must select a provider' );
foreach ( array( 'google' => 'Google event', 'microsoft' => 'Standup' ) as $provider => $subject ) {
	$selected = $range + array( 'provider' => $provider );
	$events   = run_ability( 'calendar-events', $selected );
	$slots    = run_ability( 'calendar-availability', $selected );
	check( ! is_wp_error( $events ) && $subject === $events['events'][0]['subject'], 'The selected provider supplies events' );
	check( ! is_wp_error( $slots ) && ( 'google' === $provider ? '13:00' : '09:00' ) === substr( $slots['busy'][0]['start'], 11, 5 ), 'The selected provider supplies availability' );
}
PermissionHelper::clear_agent_context();
check( array( 'granted' => false ) === run_ability( 'calendar-grant', array_replace( $grant, array( 'provider' => 'google', 'grant' => false ) ) ), 'Explicit provider revokes only the selected calendar grant' );
PermissionHelper::set_agent_context( 7, 1 );
check( is_wp_error( run_ability( 'calendar-events', $range + array( 'provider' => 'google' ) ) ) && ! is_wp_error( run_ability( 'calendar-events', $range ) ), 'Revoked Google access neither falls back nor interferes with Microsoft access' );
PermissionHelper::clear_agent_context();
$account = $auth->get_named_account( 'first', 'user', 1 );
check( 'refresh-rotated' === $account['refresh_token'] && 'refresh-second' === $auth->get_named_account( 'second', 'user', 2 )['refresh_token'], 'Only owning connection stores rotated refresh token' );
$account['token_expires_at'] = time() - 1;
check( $auth->save_named_account( 'first', $account, 'user', 1 ), 'Expire local access token before testing revoked refresh token' );
$error = run_ability( 'calendar-events', $range + array( 'provider' => 'microsoft' ) );
check( is_wp_error( $error ) && 'microsoft_reconnect' === $error->get_error_code() && str_contains( $error->get_error_message(), 'Reconnect' ) && ! str_contains( $error->get_error_message(), 'refresh-rotated' ), 'Revoked consent returns only a reconnect error' );
echo "Microsoft mail/calendar smoke passed.\n";
