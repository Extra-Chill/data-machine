<?php
/** Graph HTTP peer and connector setup for the core mailbox behavior smoke. */

use DataMachineBusiness\Bootstrap\ProviderModules;

function connect_draft_mailbox(): string {
	$business = dirname( __DIR__, 2 ) . '/inc';
	spl_autoload_register( static function ( string $class ) use ( $business ): void {
		$prefix = 'DataMachineBusiness\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $business . '/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	} );
	foreach ( ProviderModules::all() as $module ) {
		if ( 'microsoft' === $module->id() ) {
			$module->register();
		}
	}
	do_action( 'wp_abilities_api_init' );
	$auth = apply_filters( 'datamachine_auth_providers', array() )['microsoft'];
	check( $auth->save_config( array( 'client_id' => 'client', 'client_secret' => 'secret', 'tenant' => 'organizations' ) ), 'Save app credentials' );
	$start = run_ability( 'microsoft-connect', array( 'connection' => 'work', 'features' => array( 'mail' ), 'email' => 'work@example.test' ) );
	check( ! is_wp_error( $start ), 'Start connector consent' );
	parse_str( parse_url( $start['oauth_url'], PHP_URL_QUERY ), $params );
	$_GET = array( 'state' => $params['state'], 'code' => 'consent' );
	check( true === $auth->handle_oauth_callback( false ), 'Complete connector consent' );
	$_GET = array();
	return 'email_imap:work';
}

function wp_remote_post( $url, $args ): array { return wp_remote_request( $url, $args + array( 'method' => 'POST' ) ); }
function wp_remote_retrieve_body( $response ): string { return $response['body']; }
function wp_remote_retrieve_response_code( $response ): int { return $response['response']['code']; }
function draft_response( int $status, array $body = array() ): array {
	return array( 'response' => array( 'code' => $status ), 'body' => wp_json_encode( $body ) );
}
function wp_remote_request( $url, $args ): array {
	$GLOBALS['requests'][] = $url;
	check( 0 === $args['redirection'], 'Never follow redirects with credentials' );
	if ( 'https://login.microsoftonline.com/organizations/oauth2/v2.0/token' === $url ) {
		check( 'POST' === $args['method'] && 'offline_access Mail.ReadWrite Mail.Send MailboxSettings.ReadWrite' === $args['body']['scope'], 'Consent requests the documented delegated category scope' );
		return draft_response( 200, array( 'access_token' => 'token', 'refresh_token' => 'refresh', 'expires_in' => 3600, 'scope' => 'Mail.ReadWrite Mail.Send MailboxSettings.ReadWrite' ) );
	}
	check( str_starts_with( $url, 'https://graph.microsoft.com/v1.0/me/' ) && 'Bearer token' === $args['headers']['Authorization'], 'Use only the authorized Graph mailbox' );
	$route = $args['method'] . ' ' . substr( parse_url( $url, PHP_URL_PATH ), strlen( '/v1.0' ) );
	parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
	$body = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
	switch ( $route ) {
		case 'GET /me/messages':
			check( array( '$filter' => "internetMessageId eq '<original@example.test>'", '$select' => 'id', '$top' => '1' ) === $query, 'Find the original by its RFC Message-ID' );
			return draft_response( 200, array( 'value' => array( array( 'id' => 'original/1' ) ) ) );
		case 'POST /me/messages/original%2F1/createReply':
			check( null === $body, 'Create a threaded draft, not a reply send' );
			return draft_response( 201, array( 'id' => 'draft/1', 'isDraft' => true ) );
		case 'PATCH /me/messages/draft%2F1':
			check( 'Re: Invoice' === $body['subject'] && 'Please review.' === $body['body']['content'] && 'vendor@example.test' === $body['toRecipients'][0]['emailAddress']['address'], 'Update the saved reply draft content' );
			return draft_response( 200 );
		case 'POST /me/messages':
			check( 'Invoice' === $body['subject'], 'Save a new message directly in Drafts' );
			return draft_response( 201, array( 'id' => 'draft/2', 'isDraft' => true ) );
		case 'POST /me/messages/draft%2F1/attachments':
		case 'POST /me/messages/draft%2F2/attachments':
			check( '#microsoft.graph.fileAttachment' === $body['@odata.type'] && 'invoice.txt' === $body['name'] && 'aW52b2ljZQ==' === $body['contentBytes'], 'Upload the actual draft attachment bytes' );
			$GLOBALS['draft_attachments'][] = $route;
			return draft_response( 201 );
		case 'POST /me/outlook/masterCategories':
			check( array( 'displayName' => 'Review', 'color' => 'none' ) === $body, 'Create the master category' );
			$GLOBALS['master_labels'][] = $body;
			return draft_response( 201, $body );
		case 'GET /me/outlook/masterCategories':
			return draft_response( 200, array( 'value' => $GLOBALS['master_labels'] ) );
		case 'GET /me/mailFolders/inbox/messages':
			return draft_response( 200, array( 'value' => array( array( 'id' => 'original/1' ), array( 'id' => 'untouched' ) ) ) );
		case 'GET /me/messages/original%2F1':
			check( array( '$select' => 'categories' ) === $query, 'Read existing labels before updating' );
			return draft_response( 200, array( 'categories' => $GLOBALS['message_labels'] ) );
		case 'PATCH /me/messages/original%2F1':
			check( array( 'categories' ) === array_keys( $body ), 'Only update categories' );
			$GLOBALS['message_labels'] = $body['categories'];
			return draft_response( 200 );
	}
	// In particular, sendMail, reply, forward, and send are never valid here.
	throw new RuntimeException( 'Unexpected outgoing request: ' . $route );
}
