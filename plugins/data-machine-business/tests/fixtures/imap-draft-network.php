<?php
/** IMAP transport peer for the standalone mailbox behavior smoke. */

namespace DataMachine\Core\Email;

function imap_open( string $mailbox, string $user, string $password ): object {
	\check( in_array( $mailbox, array( '{imap.example.test:993/imap/ssl/validate-cert}INBOX', '{imap.example.test:993/imap/ssl/validate-cert}Drafts' ), true ) && 'inbox@example.test' === $user, 'Select the authorized IMAP folder' );
	return (object) array( 'mailbox' => $mailbox );
}

function imap_close( object $connection ): bool { return true; }
function imap_ping( object $connection ): bool { return true; }

function imap_status( object $connection, string $folder, int $options ): object {
	\check( $connection->mailbox === $folder && ( SA_UIDNEXT | SA_UIDVALIDITY ) === $options, 'Read the Drafts UID status' );
	return (object) array( 'uidnext' => empty( $GLOBALS['appended_draft'] ) ? 40 : 42, 'uidvalidity' => 1 );
}

function imap_append( object $connection, string $folder, string $mime, string $flags ): bool {
	\check( $connection->mailbox === $folder && str_ends_with( $folder, '}Drafts' ) && '\\Draft' === $flags, 'Append only to Drafts with the Draft flag' );
	\check( str_contains( $mime, 'In-Reply-To: <original@example.test>' ) && str_contains( $mime, 'References: <parent@example.test> <original@example.test>' ), 'Keep the reply thread in the MIME message' );
	\check( str_contains( $mime, 'Bcc: review@example.test' ) && str_contains( $mime, 'aW52b2ljZQ==' ), 'Keep Bcc and attachment bytes in the private draft' );
	preg_match( '/^Message-ID: (.+)\r$/m', $mime, $match );
	\check( ! empty( $match[1] ), 'Draft MIME has a unique Message-ID' );
	$GLOBALS['appended_draft'] = $match[1];
	return true;
}

function imap_fetch_overview( object $connection, string $sequence, int $options ): array {
	\check( '40:41' === $sequence && FT_UID === $options, 'Only inspect newly assigned UIDs' );
	return array( (object) array( 'message_id' => $GLOBALS['appended_draft'], 'uid' => 40 ), (object) array( 'message_id' => '<concurrent@example.test>', 'uid' => 41 ) );
}
function imap_errors(): false { return false; }
function imap_msgno( object $connection, int $uid ): int { return 7 === $uid ? 2 : 0; }

function imap_search( object $connection, string $criteria, int $flags ): array|false {
	\check( SE_UID === $flags, 'Search by IMAP UID' );
	return match ( $criteria ) {
		'ALL'            => array( 6, 7 ),
		'UNSEEN'         => false,
		'KEYWORD Review' => $GLOBALS['keyword_uids'] ?: false,
		default          => throw new \RuntimeException( 'Unexpected IMAP search' ),
	};
}

function imap_setflag_full( object $connection, string $sequence, string $flag, int $options ): bool {
	\check( '7' === $sequence && 'Review' === $flag && ST_UID === $options, 'Store the keyword on the requested UID' );
	if ( empty( $GLOBALS['ignore_keyword_store'] ) ) {
		$GLOBALS['keyword_uids'] = array( 7 );
	}
	return true;
}

function imap_clearflag_full( object $connection, string $sequence, string $flag, int $options ): bool {
	\check( '7' === $sequence && 'Review' === $flag && ST_UID === $options, 'Clear only the keyword on the bounded search result' );
	$GLOBALS['keyword_uids'] = array();
	return true;
}
