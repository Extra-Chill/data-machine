<?php
/**
 * Standalone Google behavior smoke; no Google account or network required.
 *
 * @package DataMachineBusiness\Tests
 */

use DataMachine\Abilities\PermissionHelper;
use DataMachineBusiness\Bootstrap\ProviderModules;
use DataMachine\Abilities\Email\EmailAbilities;
use DataMachine\Abilities\Email\MailboxAbilities;
use DataMachine\Abilities\Fetch\FetchEmailAbility;
use DataMachine\Abilities\Publish\SendEmailAbility;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;

// The direct smoke command has no WordPress installation. Use the same real
// PHPMailer sources in a minimal WordPress layout when no core root is supplied.
$wp_root = getenv( 'HOMEBOY_WORDPRESS_CORE_ROOT' ) ?: getenv( 'WORDPRESS_PATH' );
if ( ! $wp_root || ! is_file( $wp_root . '/wp-includes/PHPMailer/PHPMailer.php' ) ) {
	$wp_root = __DIR__ . '/fixtures/vendor/wordpress-phpmailer';
}
define( 'ABSPATH', rtrim( $wp_root, '/' ) . '/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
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
function wp_salt( $scheme = 'auth' ): string { return 'google-smoke-salt-' . $scheme; }
function wp_unslash( $value ): string { return stripslashes( $value ); }
function sanitize_text_field( $value ): string { return trim( $value ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
function maybe_serialize( $value ): string { return serialize( $value ); }
function add_query_arg( $args, $url ): string { return $url . '?' . http_build_query( $args ); }
function wp_upload_dir( ...$args ): array { return array( 'basedir' => ABSPATH . 'wp-content/uploads', 'baseurl' => site_url( '/wp-content/uploads' ) ); }
function wp_mkdir_p( $path ): bool { return is_dir( $path ) || mkdir( $path, 0775, true ); }
function sanitize_file_name( $name ): string { return basename( $name ); }
function wp_unique_filename( $path, $name ): string { return $name; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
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
		return array( 'wp_datamachine_agents', 7 ) === $query ? array( 'agent_id' => 7, 'owner_id' => 1 ) : null;
	}
};

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function wp_remote_post( $url, $args ): array { return wp_remote_request( $url, $args + array( 'method' => 'POST' ) ); }
function wp_remote_retrieve_body( $response ): string { return $response['body']; }
function wp_remote_retrieve_response_code( $response ): int { return $response['response']['code']; }
function response( int $status, array $body = array() ): array {
	return array( 'response' => array( 'code' => $status ), 'body' => 204 === $status || 202 === $status ? '' : wp_json_encode( $body ) );
}
function run_ability( string $slug, array $input ): array|WP_Error {
	$ability = $GLOBALS['abilities'][ 'datamachine/' . $slug ];
	return $ability['permission_callback']( $input ) ? $ability['execute_callback']( $input ) : new WP_Error( 'forbidden', 'Ability refused the caller.' );
}

add_filter( 'datamachine_auth_providers', static fn( array $providers ) => $providers + array( 'email_imap' => new EmailAuth() ) );
new EmailAbilities();
new FetchEmailAbility();
new SendEmailAbility();
new MailboxAbilities();
foreach ( ProviderModules::all() as $module ) {
	if ( 'google-mail-calendar' === $module->id() ) {
		check( array() === $module->missing_prerequisites(), 'Google mail/calendar module is available' );
		$module->register();
	}
}
do_action( 'wp_abilities_api_init' );
$auth = apply_filters( 'datamachine_auth_providers', array() )['google'];
check( $auth->save_config( array( 'client_id' => 'client', 'client_secret' => 'secret' ) ), 'App settings are saved' );
$GLOBALS['requests'] = array();

const GMAIL_SCOPE = 'https://www.googleapis.com/auth/gmail.modify';
const CALENDAR_SCOPES = 'https://www.googleapis.com/auth/calendar.events.owned.readonly https://www.googleapis.com/auth/calendar.freebusy';

// All service calls go through the real adapters. Only the remote peer is simulated.
function wp_remote_request( $url, $args ): array {
	$GLOBALS['requests'][] = $url;
	check( 0 === $args['redirection'], 'Credentials cannot follow redirects' );
	if ( 'https://oauth2.googleapis.com/token' === $url ) {
		$form = $args['body'];
		check( 'POST' === $args['method'] && 'client' === $form['client_id'] && 'secret' === $form['client_secret'] && ! isset( $form['scope'] ), 'Google token form' );
		if ( 'authorization_code' === $form['grant_type'] ) {
			check( ! empty( $form['code_verifier'] ) && site_url( '/datamachine-auth/google/' ) === $form['redirect_uri'], 'Code exchange is bound to PKCE and the same callback' );
			$name = $form['code'];
			return response( 200, array( 'access_token' => 'access-' . $name, 'refresh_token' => 'refresh-' . $name, 'scope' => $GLOBALS['requested'][ $name ], 'expires_in' => 'calendar' === $name ? 1 : 3600 ) );
		}
		check( 'refresh_token' === $form['grant_type'] && 'refresh-calendar' === $form['refresh_token'], 'Refresh only the owning calendar' );
		return empty( $GLOBALS['revoked'] ) ? response( 200, array( 'access_token' => 'access-fresh', 'expires_in' => 3600 ) ) : response( 400, array( 'error' => 'invalid_grant', 'error_description' => 'Do not return refresh-calendar' ) );
	}
	$method = $args['method'];
	$path = parse_url( $url, PHP_URL_PATH );
	parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
	$body = isset( $args['body'] ) ? json_decode( $args['body'], true ) : array();
	$token = $args['headers']['Authorization'];
	$mail = '/gmail/v1/users/me';
	if ( str_starts_with( $path, $mail ) ) {
		check( 'gmail.googleapis.com' === parse_url( $url, PHP_URL_HOST ) && in_array( $token, array( 'Bearer access-mail', 'Bearer access-both' ), true ), 'Mail uses only its authorized connection' );
	}
	switch ( "$method $path" ) {
		case "GET $mail/profile":
			return response( 200, array( 'emailAddress' => 'inbox@example.test' ) );
		case "GET $mail/messages":
			if ( 'rfc822msgid:original@example.test' !== ( $query['q'] ?? '' ) ) {
				check( 'INBOX' === $query['labelIds'] && 'is:unread from:"vendor@example.test"' === $query['q'], 'Scoped Gmail search' );
				if ( ! isset( $query['pageToken'] ) ) {
					return response( 200, array( 'nextPageToken' => 'next&not-a-url' ) );
				}
				check( 'next&not-a-url' === $query['pageToken'], 'Gmail page token is opaque' );
			}
			return response( 200, array( 'messages' => array( array( 'id' => 'message/1' ) ) ) );
		case "GET $mail/messages/message%2F1":
			if ( 'metadata' === $query['format'] ) {
				check( str_contains( $url, 'metadataHeaders=Message-ID&metadataHeaders=Subject&metadataHeaders=References&metadataHeaders=In-Reply-To' ), 'Request the original RFC headers for threading' );
			} else {
				check( 'full' === $query['format'], 'Full detail includes the MIME parts' );
			}
			$headers = array();
			foreach ( array( 'Message-ID' => '<original@example.test>', 'Subject' => 'Travel invoice', 'From' => 'Vendor <vendor@example.test>', 'References' => '<earlier@example.test>' ) as $name => $value ) {
				$headers[] = compact( 'name', 'value' );
			}
			return response( 200, array( 'id' => 'message/1', 'threadId' => 'thread-1', 'labelIds' => array( 'UNREAD' ), 'payload' => array(
				'headers' => $headers,
				'parts' => array(
					array( 'mimeType' => 'text/plain', 'body' => array( 'data' => 'SGVyZSBpcyB5b3VyIGludm9pY2Uu' ) ),
					array( 'mimeType' => 'text/plain', 'filename' => 'invoice.txt', 'body' => array( 'attachmentId' => 'part+1', 'size' => 7 ) ),
				),
			) ) );
		case "GET $mail/messages/message%2F1/attachments/part%2B1":
			return response( 200, array( 'data' => 'aW52b2ljZQ', 'size' => 7 ) );
		case "POST $mail/drafts":
			$mime = base64_decode( strtr( $body['message']['raw'], '-_', '+/' ), true );
			check( 'thread-1' === $body['message']['threadId'] && str_contains( $mime, 'In-Reply-To: <original@example.test>' ) && str_contains( $mime, 'References: <earlier@example.test> <original@example.test>' ) && str_contains( $mime, 'Subject: Travel invoice' ) && str_contains( $mime, 'inbox@example.test' ) && str_contains( $mime, 'invoice.txt' ), 'Draft has matching subject, verified sender, threading headers and attachment' );
			return response( 200, array( 'id' => 'draft-1' ) );
		case "POST $mail/labels":
			check( 'To review' === $body['name'], 'Create the requested label' );
			$GLOBALS['label_created'] = true;
			return response( 200, array( 'id' => 'Label_1', 'name' => 'To review' ) );
		case "GET $mail/labels":
			return response( 200, array( 'labels' => empty( $GLOBALS['label_created'] ) ? array() : array( array( 'id' => 'Label_1', 'name' => 'To review' ) ) ) );
		case "POST $mail/messages/message%2F1/modify":
			$add = ! empty( $body['addLabelIds'] );
			check( array( 'Label_1' ) === $body[ $add ? 'addLabelIds' : 'removeLabelIds' ], 'Modify by label ID rather than display name' );
			$GLOBALS['labeled'] = $add;
			return response( 200 );
		case 'GET /calendar/v3/calendars/primary/events':
			check( 'www.googleapis.com' === parse_url( $url, PHP_URL_HOST ) && 'Bearer access-fresh' === $token && 'true' === $query['singleEvents'] && 'startTime' === $query['orderBy'], 'List expanded primary calendar occurrences with refreshed token' );
			check( '2026-03-12T00:00:00-04:00' === $query['timeMin'] && '2026-03-13T00:00:00-04:00' === $query['timeMax'] && 'America/New_York' === $query['timeZone'], 'Inclusive/exclusive date range and requested timezone' );
			return response( 200, array( 'items' => array( array( 'id' => 'evt', 'summary' => 'Standup', 'recurringEventId' => 'series', 'start' => array( 'dateTime' => '2026-03-12T13:00:00Z' ), 'end' => array( 'dateTime' => '2026-03-12T14:00:00Z' ) ) ) ) );
		case 'POST /calendar/v3/freeBusy':
			check( 'www.googleapis.com' === parse_url( $url, PHP_URL_HOST ) && 'Bearer access-fresh' === $token && array( array( 'id' => 'primary' ) ) === $body['items'] && '2026-03-12T00:00:00-04:00' === $body['timeMin'], 'FreeBusy request targets the same primary calendar' );
			return response( 200, array( 'calendars' => array( 'inbox@example.test' => array( 'busy' => array(
				array( 'start' => '2026-03-12T13:00:00Z', 'end' => '2026-03-12T14:00:00Z' ),
				array( 'start' => '2026-03-12T13:30:00Z', 'end' => '2026-03-12T14:30:00Z' ),
			) ) ) ) );
	}
	throw new RuntimeException( 'Unexpected Google request: ' . $method . ' ' . $path );
}

$legacy_scopes = 'https://www.googleapis.com/auth/spreadsheets https://www.googleapis.com/auth/drive.readonly https://www.googleapis.com/auth/drive.metadata.readonly';
$legacy = array( 'access_token' => 'legacy-access', 'refresh_token' => 'legacy-refresh', 'expires_at' => time() + 3600, 'scope' => $legacy_scopes );
add_filter( 'datamachine_google_oauth_scopes', static fn( array $scopes ): array => array_merge( $scopes, \DataMachineBusiness\Handlers\GoogleDrive\GoogleDriveSettings::required_scopes() ) );
check( $auth->save_account( $legacy ), 'Seed the existing Sheets/Drive site credential' );
parse_str( parse_url( $auth->get_authorization_url(), PHP_URL_QUERY ), $legacy_params );
check( $legacy_scopes === $legacy_params['scope'] && $auth->can_handle_user_scoped_oauth_callback( array() ), 'Legacy site consent still uses the Sheets/Drive scopes and is available to administrators' );
$GLOBALS['user_id'] = 2;
check( ! $auth->can_handle_user_scoped_oauth_callback( array() ), 'Legacy site consent is not available to non-administrators' );
foreach ( array( 'mail' => array( 1, array( 'mail' ), GMAIL_SCOPE ), 'calendar' => array( 2, array( 'calendar' ), CALENDAR_SCOPES ), 'both' => array( 1, array( 'mail', 'calendar' ), GMAIL_SCOPE . ' ' . CALENDAR_SCOPES ) ) as $name => [ $owner, $features, $scopes ] ) {
	$GLOBALS['user_id'] = $owner;
	$start = run_ability( 'google-connect', array( 'connection' => $name, 'features' => $features ) );
	check( ! is_wp_error( $start ) && str_starts_with( $start['oauth_url'], 'https://accounts.google.com/o/oauth2/v2/auth?' ), 'Google authorization endpoint' );
	parse_str( parse_url( $start['oauth_url'], PHP_URL_QUERY ), $params );
	check( $scopes === $params['scope'] && 'offline' === $params['access_type'] && 'false' === $params['include_granted_scopes'] && 'S256' === $params['code_challenge_method'], 'Request exactly the selected scopes and offline access' );
	$GLOBALS['requested'][ $name ] = $scopes;
	$_GET = array( 'code' => $name, 'state' => $params['state'] );
	$GLOBALS['user_id'] = 3 - $owner;
	check( is_wp_error( $auth->handle_oauth_callback( false ) ), 'Another user cannot complete consent' );
	$GLOBALS['user_id'] = $owner;
	check( true === $auth->handle_oauth_callback( false ), 'The initiating user can complete consent' );
	check( is_wp_error( $auth->handle_oauth_callback( false ) ), 'Consent state cannot be replayed' );
}
$_GET = array();
check( 'legacy-access' === $auth->get_service() && $legacy === $auth->get_account(), 'New connections leave existing site credentials intact' );
check( null === ( new EmailAuth() )->get_named_account( 'calendar', 'user', 2 ), 'Calendar-only consent does not expose a mailbox' );
$range = array( 'connection' => 'calendar', 'start' => '2026-03-12', 'end' => '2026-03-13', 'time_zone' => 'America/New_York' );
$before = count( $GLOBALS['requests'] );
$error = run_ability( 'google-calendar-events', array_replace( $range, array( 'connection' => 'mail' ) ) );
check( is_wp_error( $error ) && 'google_permission_missing' === $error->get_error_code() && $before === count( $GLOBALS['requests'] ), 'Mail-only consent cannot access calendar' );
PermissionHelper::set_agent_context( 7, 1 );
check( is_wp_error( run_ability( 'fetch-email', array( 'auth_ref' => 'email_imap:mail' ) ) ) && is_wp_error( run_ability( 'google-calendar-events', $range ) ) && $before === count( $GLOBALS['requests'] ), 'Agent without grants is refused before HTTP' );
PermissionHelper::clear_agent_context();
check( ! is_wp_error( run_ability( 'email-mailbox-grant', array( 'name' => 'mail', 'agent_id' => 7, 'operations' => array( 'search', 'read', 'draft', 'organize' ) ) ) ), 'Owner grants the existing mailbox operations, not send or reply' );
$GLOBALS['user_id'] = 2;
check( ! is_wp_error( run_ability( 'google-calendar-grant', array( 'connection' => 'calendar', 'agent_id' => 7, 'grant' => true ) ) ), 'Calendar owner can grant read access' );
$GLOBALS['user_id'] = 1;
PermissionHelper::set_agent_context( 7, 1 );

$directory = sys_get_temp_dir() . '/datamachine-gmail-smoke-' . wp_generate_uuid4();
define( 'DATAMACHINE_PRIVATE_FILES_DIR', $directory );
$search = array( 'auth_ref' => 'email_imap:mail', 'search_criteria' => 'UNSEEN FROM "vendor@example.test"', 'search' => 'invoice' );
$label = array( 'auth_ref' => 'email_imap:mail', 'label' => 'To review' );
try {
	$found = run_ability( 'fetch-email', $search + array( 'download_attachments' => true ) );
	check( ! is_wp_error( $found ) && 1 === $found['data']['count'], is_wp_error( $found ) ? $found->get_error_message() : 'Gmail search finds one message' );
	$item = $found['data']['items'][0];
	$file = $item['file_info']['file_path'];
	check( 'Here is your invoice.' === $item['content'] && 'invoice' === file_get_contents( $file ), 'Read message body and download real file bytes to private storage' );
	$reply = array( 'auth_ref' => 'email_imap:mail', 'in_reply_to' => $item['metadata']['message_id'], 'to' => 'vendor@example.test', 'subject' => 'Re: Travel invoice', 'body' => 'Thank you' );
	$draft = run_ability( 'email-save-draft', $reply + array( 'attachments' => array( $file ) ) );
	check( 'draft-1' === ( $draft['uid'] ?? null ) && 'DRAFT' === $draft['folder'], 'Save a threaded draft and return its ID (any send request would fail this smoke)' );
	check( is_wp_error( run_ability( 'email-reply', $reply ) ) && is_wp_error( run_ability( 'send-email', array_diff_key( $reply, array( 'in_reply_to' => true ) ) ) ), 'A draft grant does not authorize either delivery ability' );
	check( 'To review' === run_ability( 'email-create-label', $label )['label'], 'Create a Gmail label' );
	check( array( 'To review' ) === run_ability( 'email-list-labels', array( 'auth_ref' => 'email_imap:mail' ) )['labels'], 'List Gmail label names' );
	check( 1 === run_ability( 'email-label', $label + array( 'uid' => 'message/1', 'action' => 'add' ) )['labeled_count'] && $GLOBALS['labeled'], 'Add a label to a message' );
	check( 1 === run_ability( 'email-batch-label', $label + array( 'search' => $search['search_criteria'], 'max' => 1, 'action' => 'remove' ) )['labeled_count'] && ! $GLOBALS['labeled'], 'Remove a label from a bounded batch' );
} finally {
	if ( is_dir( $directory ) ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
			$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
		}
		rmdir( $directory );
	}
}
$events = run_ability( 'google-calendar-events', $range );
check( ! is_wp_error( $events ) && 'occurrence' === $events['events'][0]['type'] && 'Standup' === $events['events'][0]['subject'] && '2026-03-12T09:00:00-04:00' === $events['events'][0]['start'], 'List events in the shared calendar shape' );
$availability = run_ability( 'google-calendar-availability', $range );
check( ! is_wp_error( $availability ) && array( array( 'start' => '2026-03-12T09:00:00-04:00', 'end' => '2026-03-12T10:30:00-04:00' ) ) === $availability['busy'] && 2 === count( $availability['free'] ), 'Merge Google busy times and report free intervals' );
PermissionHelper::clear_agent_context();
$account = $auth->get_named_account( 'calendar', 'user', 2 );
check( 'refresh-calendar' === $account['refresh_token'] && explode( ' ', CALENDAR_SCOPES ) === $account['scopes'], 'A refresh without new scope or refresh token preserves both' );
$account['token_expires_at'] = time() - 1;
check( $auth->save_named_account( 'calendar', $account, 'user', 2 ), 'Expire the local copy of the token' );
$GLOBALS['revoked'] = true;
$GLOBALS['user_id'] = 2;
$error = run_ability( 'google-calendar-events', $range );
check( is_wp_error( $error ) && 'google_reconnect' === $error->get_error_code() && str_contains( $error->get_error_message(), 'Reconnect' ) && ! str_contains( $error->get_error_message(), 'refresh-calendar' ), 'Report revoked consent without exposing credentials' );
echo "Google mail/calendar smoke passed.\n";
