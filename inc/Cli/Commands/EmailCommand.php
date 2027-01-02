<?php
/**
 * Email CLI Command
 *
 * WP-CLI commands for email operations: send, fetch, reply, delete, move, flag, test.
 * All commands delegate to registered abilities.
 *
 * @package DataMachine\Cli\Commands
 */

namespace DataMachine\Cli\Commands;

use DataMachine\Cli\AbilityRunner;
use DataMachine\Cli\BaseCommand;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

class EmailCommand extends BaseCommand {
	/**
	 * List accessible named inboxes for the current user or agent.
	 *
	 * Prints the ability result as JSON with non-secret connection metadata.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 datamachine email mailboxes
	 *
	 * @subcommand mailboxes
	 */
	public function mailboxes( array $args, array $flags ): void {
		$this->mailboxAbility( 'email-mailboxes', array() );
	}

	/**
	 * Connect or update a user-owned IMAP/SMTP inbox using a private JSON file.
	 *
	 * ## OPTIONS
	 * <name>
	 * : Stable mailbox name, e.g. work or personal.
	 * --input-file=<path>
	 * : JSON credentials file. Passwords are encrypted; the output contains no credentials.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 datamachine email mailbox-connect work --input-file=/tmp/work-mailbox.json
	 *
	 * @subcommand mailbox-connect
	 */
	public function mailbox_connect( array $args, array $flags ): void {
		$file = $flags['input-file'];
		if ( ! is_file( $file ) || ! is_readable( $file ) || filesize( $file ) > 16384 ) {
			WP_CLI::error( 'Provide a readable credentials JSON file of at most 16 KiB.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Operator-supplied local credential file, never an HTTP URL.
		$raw = file_get_contents( $file );
		if ( false === $raw ) {
			WP_CLI::error( 'Could not read mailbox credentials file.' );
			return;
		}
		$credentials = json_decode( $raw, true );
		if ( ! is_array( $credentials ) ) {
			WP_CLI::error( 'Credentials file must contain a JSON object.' );
		}
		$this->mailboxAbility( 'email-mailbox-connect', array(
			'name'        => $args[0],
			'credentials' => $credentials,
		) );
	}

	/**
	 * Delegate explicit operations on one owned inbox to an agent.
	 *
	 * ## OPTIONS
	 * <name>
	 * : Mailbox name.
	 * <agent-id>
	 * : Existing target agent ID.
	 * --operations=<operations>
	 * : Comma-separated read,search,send,reply,organize,delete,draft,unsubscribe permissions.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 datamachine email mailbox-grant work 7 --operations=read,search
	 *
	 * @subcommand mailbox-grant
	 */
	public function mailbox_grant( array $args, array $flags ): void {
		$this->mailboxAbility( 'email-mailbox-grant', array(
			'name'       => $args[0],
			'agent_id'   => (int) $args[1],
			'operations' => explode( ',', $flags['operations'] ),
		) );
	}

	/**
	 * Forward one original email with its attachments from a connected inbox.
	 *
	 * ## OPTIONS
	 * <uid>
	 * : Source message UID.
	 * --mailbox=<name>
	 * : Authorized source mailbox name.
	 * --to=<emails>
	 * : Comma-separated recipients.
	 * [--folder=<folder>]
	 * : Source folder, defaults to INBOX.
	 * [--body=<text>]
	 * : Optional note above the original message.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email forward 12345 --mailbox=work --to=team@example.com --body="FYI"
	 *
	 * @subcommand forward
	 */
	public function forward( array $args, array $flags ): void {
		$this->mailboxAbility( 'email-forward', array(
			'auth_ref' => $this->mailboxRef( $flags, false ),
			'uid'      => self::messageUid( $args[0] ),
			'to'       => $flags['to'],
			'folder'   => $flags['folder'] ?? 'INBOX',
			'body'     => $flags['body'] ?? '',
		) );
	}

	private function mailboxAbility( string $name, array $input ): void {
		$result = $this->runAbility( $name, $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		WP_CLI::log( (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
	}

	/** Keep legacy numeric UIDs while allowing opaque provider identifiers. */
	private static function messageUid( string $uid ): int|string {
		$numeric = (int) $uid;
		return (string) $numeric === $uid && $numeric >= 0 ? $numeric : $uid;
	}

	/** Execute a datamachine email ability without reshaping its result. */
	private function runAbility( string $name, array $input ): array|\WP_Error {
		return AbilityRunner::execute( 'datamachine/' . $name, $input );
	}

	/** Report an ability result using the default success message when needed. */
	private function report( array|\WP_Error $result, string $ok ): void {
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		WP_CLI::success( $result['message'] ?? $ok );
	}

	/**
	 * Send an email.
	 *
	 * ## OPTIONS
	 *
	 * [--on-behalf-of=<user>]
	 * : WordPress user ID whose approval is required before sending.
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref. Required for non-management callers.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * --to=<emails>
	 * : Comma-separated recipient email addresses.
	 *
	 * --subject=<subject>
	 * : Email subject. Supports {month}, {year}, {site_name}, {date} placeholders.
	 *
	 * [--body=<body>]
	 * : Email body content (HTML or plain text). Required unless a registered template id is supplied.
	 *
	 * [--template=<id>]
	 * : Registered template id, or `none` to skip the site default and send the supplied body.
	 *
	 * [--cc=<emails>]
	 * : Comma-separated CC addresses.
	 *
	 * [--bcc=<emails>]
	 * : Comma-separated BCC addresses.
	 *
	 * [--from-name=<name>]
	 * : Sender name. Defaults to site name.
	 *
	 * [--from-email=<email>]
	 * : Sender email. Defaults to admin email.
	 *
	 * [--reply-to=<email>]
	 * : Reply-to address.
	 *
	 * [--content-type=<type>]
	 * : Content type: text/html or text/plain.
	 * ---
	 * default: text/html
	 * ---
	 *
	 * [--attachments=<paths>]
	 * : Comma-separated file paths to attach. Files named here may come from
	 * any directory for this immediate send; queued and staged sends only read
	 * the uploads and Data Machine files directories.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email send --to=user@example.com --subject="Report" --body="<p>Hello</p>"
	 *     wp datamachine email send --to=a@x.com,b@x.com --subject="Monthly {month}" --body="Report" --attachments=/tmp/report.csv
	 *
	 * @subcommand send
	 */
	public function send( array $args, array $assoc_args ): void {
		$input = array(
			'auth_ref'     => $this->mailboxRef( $assoc_args, false ),
			'to'           => $assoc_args['to'],
			'subject'      => $assoc_args['subject'],
			'body'         => $assoc_args['body'] ?? '',
			'template'     => $assoc_args['template'] ?? '',
			'cc'           => $assoc_args['cc'] ?? '',
			'bcc'          => $assoc_args['bcc'] ?? '',
			'from_name'    => $assoc_args['from-name'] ?? '',
			'from_email'   => $assoc_args['from-email'] ?? '',
			'reply_to'     => $assoc_args['reply-to'] ?? '',
			'content_type' => $assoc_args['content-type'] ?? 'text/html',
			'attachments'  => array(),
		);

		if ( isset( $assoc_args['on-behalf-of'] ) ) {
			$input['on_behalf_of'] = (int) $assoc_args['on-behalf-of'];
		}

		if ( ! empty( $assoc_args['attachments'] ) ) {
			$input['attachments'] = array_map( 'trim', explode( ',', $assoc_args['attachments'] ) );
		}

		// The operator named these files on the command line: allow their
		// directories for this call only.
		$operator_dirs = array();
		foreach ( $input['attachments'] as $attachment ) {
			$real = realpath( $attachment );
			if ( false !== $real && is_file( $real ) ) {
				$operator_dirs[] = dirname( $real );
			}
		}
		$allow_operator_dirs = static function ( $directories ) use ( $operator_dirs ) {
			return array_merge( (array) $directories, $operator_dirs );
		};
		add_filter( 'datamachine_email_attachment_allowed_directories', $allow_operator_dirs );
		try {
			$result = $this->runAbility( 'send-email', $input );
		} finally {
			remove_filter( 'datamachine_email_attachment_allowed_directories', $allow_operator_dirs );
		}

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		} elseif ( ! empty( $result['staged'] ) ) {
			WP_CLI::success( sprintf( 'Email staged for approval (action_id=%s)', $result['action_id'] ) );
		} else {
			WP_CLI::success( $result['message'] ?? 'Email sent.' );
		}
	}

	/**
	 * Queue an email for delivery via Action Scheduler.
	 *
	 * Mirrors `wp datamachine email send` and adds `--send-at` plus
	 * `--priority`. The actual delivery runs in the queue worker, which
	 * invokes `datamachine/send-email` under the hood.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref. Required for non-management callers.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * --to=<emails>
	 * : Comma-separated recipient email addresses.
	 *
	 * --subject=<subject>
	 * : Email subject. Supports {month}, {year}, {site_name}, {date} placeholders.
	 *
	 * [--body=<body>]
	 * : Email body content (HTML or plain text). Required unless a registered template id is supplied.
	 *
	 * [--template=<id>]
	 * : Registered template id resolved at worker run time, or `none` to skip the site default.
	 *
	 * [--template-context=<json>]
	 * : JSON-encoded context object passed to the template callable.
	 *
	 * [--mail-site-id=<int>]
	 * : Multisite blog id used to wrap wp_mail() in switch_to_blog().
	 *
	 * [--cc=<emails>]
	 * : Comma-separated CC addresses.
	 *
	 * [--bcc=<emails>]
	 * : Comma-separated BCC addresses.
	 *
	 * [--from-name=<name>]
	 * : Sender name. Defaults to site name.
	 *
	 * [--from-email=<email>]
	 * : Sender email. Defaults to admin email.
	 *
	 * [--reply-to=<email>]
	 * : Reply-to address.
	 *
	 * [--content-type=<type>]
	 * : Content type: text/html or text/plain.
	 * ---
	 * default: text/html
	 * ---
	 *
	 * [--attachments=<paths>]
	 * : Comma-separated file paths to attach.
	 *
	 * [--send-at=<when>]
	 * : When to send. Accepts ISO 8601 (e.g. 2026-04-01T09:00:00Z) or a unix timestamp. Omit for "send now (async)".
	 *
	 * [--priority=<int>]
	 * : Reserved priority hint.
	 * ---
	 * default: 10
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email send-queued --to=user@example.com --subject="Report" --body="<p>Hello</p>"
	 *     wp datamachine email send-queued --to=a@x.com --subject="Digest" --template=weekly-digest --template-context='{"week":"2026-W14"}'
	 *     wp datamachine email send-queued --to=a@x.com --subject="Later" --body="..." --send-at=2026-04-01T09:00:00Z
	 *
	 * @subcommand send-queued
	 */
	public function send_queued( array $args, array $assoc_args ): void {
		$input = array(
			'auth_ref'     => $this->mailboxRef( $assoc_args, false ),
			'to'           => $assoc_args['to'],
			'subject'      => $assoc_args['subject'],
			'body'         => $assoc_args['body'] ?? '',
			'template'     => $assoc_args['template'] ?? '',
			'cc'           => $assoc_args['cc'] ?? '',
			'bcc'          => $assoc_args['bcc'] ?? '',
			'from_name'    => $assoc_args['from-name'] ?? '',
			'from_email'   => $assoc_args['from-email'] ?? '',
			'reply_to'     => $assoc_args['reply-to'] ?? '',
			'content_type' => $assoc_args['content-type'] ?? 'text/html',
			'mail_site_id' => isset( $assoc_args['mail-site-id'] ) ? (int) $assoc_args['mail-site-id'] : 0,
			'attachments'  => array(),
			'send_at'      => $assoc_args['send-at'] ?? '',
			'priority'     => isset( $assoc_args['priority'] ) ? (int) $assoc_args['priority'] : 10,
		);

		if ( ! empty( $assoc_args['attachments'] ) ) {
			$input['attachments'] = array_map( 'trim', explode( ',', $assoc_args['attachments'] ) );
		}

		if ( ! empty( $assoc_args['template-context'] ) ) {
			$decoded = json_decode( (string) $assoc_args['template-context'], true );
			if ( ! is_array( $decoded ) ) {
				WP_CLI::error( '--template-context must be a JSON-encoded object.' );
			}
			$input['context'] = $decoded;
		}

		$result = $this->runAbility( 'send-email-queued', $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		$action_id     = (int) ( $result['action_id'] ?? 0 );
		$scheduled_for = (int) ( $result['scheduled_for'] ?? 0 );
		$when          = $scheduled_for > 0 ? gmdate( 'c', $scheduled_for ) : 'now';

		WP_CLI::success( sprintf( 'Email queued (action_id=%d, scheduled_for=%s)', $action_id, $when ) );
	}

	/**
	 * Fetch emails from IMAP inbox.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * [--folder=<folder>]
	 * : Mail folder to fetch from.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * [--search=<criteria>]
	 * : IMAP search criteria (UNSEEN, ALL, FROM "x", SINCE "1-Mar-2026").
	 * ---
	 * default: UNSEEN
	 * ---
	 *
	 * [--max=<count>]
	 * : Maximum number of messages to retrieve.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--offset=<offset>]
	 * : Number of messages to skip (for pagination).
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--headers-only]
	 * : Fast mode — fetch headers only, skip body parsing.
	 *
	 * [--mark-read]
	 * : Mark fetched messages as read.
	 *
	 * [--download-attachments]
	 * : Download email attachments. The stored path of every attachment is
	 * reported in the `files` field, which is added to the output automatically.
	 *
	 * [--save-to=<dir>]
	 * : Copy downloaded attachments into this local directory (implies
	 * --download-attachments). The `files` field then reports the copied paths.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - ids
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated list of fields to display. Available: uid, from,
	 * from_name, to, subject, date, seen, flagged, size, attachments, files,
	 * message_id, in_reply_to. Defaults to uid,from,subject,date, plus files
	 * when attachments are downloaded.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email fetch
	 *     wp datamachine email fetch --search=ALL --max=50 --headers-only
	 *     wp datamachine email fetch --search='FROM "boss@company.com"' --max=5
	 *     wp datamachine email fetch --search=ALL --max=20 --offset=20
	 *     wp datamachine email fetch --search='UID 1234' --save-to=/tmp/mail
	 *
	 * @subcommand fetch
	 */
	public function fetch( array $args, array $assoc_args ): void {
		$save_to  = isset( $assoc_args['save-to'] ) ? (string) $assoc_args['save-to'] : '';
		$download = isset( $assoc_args['download-attachments'] ) || '' !== $save_to;

		if ( '' !== $save_to && isset( $assoc_args['headers-only'] ) ) {
			WP_CLI::error( '--save-to cannot be combined with --headers-only; headers-only mode does not read attachments.' );
			return;
		}

		if ( '' !== $save_to && ! is_dir( $save_to ) && ! wp_mkdir_p( $save_to ) ) {
			WP_CLI::error( sprintf( 'Could not create --save-to directory: %s', $save_to ) );
			return;
		}

		$input = array(
			'auth_ref'             => $this->mailboxRef( $assoc_args ),
			'folder'               => $assoc_args['folder'] ?? 'INBOX',
			'search_criteria'      => $assoc_args['search'] ?? 'UNSEEN',
			'max_messages'         => (int) ( $assoc_args['max'] ?? 10 ),
			'offset'               => (int) ( $assoc_args['offset'] ?? 0 ),
			'headers_only'         => isset( $assoc_args['headers-only'] ),
			'download_attachments' => $download,
		);

		$result = $this->runAbility( 'fetch-email', $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		$data  = $result['data'] ?? array();
		$items = $data['items'] ?? array();

		if ( empty( $items ) ) {
			WP_CLI::success( 'No messages found.' );
			return;
		}

		foreach ( isset( $assoc_args['mark-read'] ) ? $items : array() as $item ) {
			$flagged = $this->runAbility( 'email-flag', array(
				'auth_ref' => $input['auth_ref'],
				'folder'   => $input['folder'],
				'uid'      => $item['metadata']['uid'],
				'flag'     => 'Seen',
				'action'   => 'set',
			) );
			if ( is_wp_error( $flagged ) ) {
				WP_CLI::warning( $flagged->get_error_message() );
				break;
			}
		}

		// Flatten items for table display.
		$rows = array();
		foreach ( $items as $item ) {
			$meta   = $item['metadata'] ?? array();
			$files  = self::attachmentPaths( $meta, $save_to );
			$rows[] = array(
				'uid'         => $meta['uid'] ?? '',
				'from'        => $meta['from'] ?? '',
				'from_name'   => $meta['from_name'] ?? '',
				'to'          => $meta['to'] ?? '',
				'subject'     => $item['title'] ?? '',
				'date'        => $meta['date'] ?? '',
				'seen'        => ( $meta['seen'] ?? false ) ? 'Y' : 'N',
				'flagged'     => ( $meta['flagged'] ?? false ) ? '*' : '',
				'size'        => $meta['size'] ?? '',
				'attachments' => $meta['attachment_count'] ?? '',
				'files'       => implode( ', ', $files ),
				'message_id'  => $meta['message_id'] ?? '',
				'in_reply_to' => $meta['in_reply_to'] ?? '',
			);
		}

		$fields = explode( ',', $assoc_args['fields'] ?? ( $download ? 'uid,from,subject,date,files' : 'uid,from,subject,date' ) );
		$this->format_items( $rows, $fields, $assoc_args );

		// Pagination info.
		$total    = $data['total_matches'] ?? 0;
		$offset   = $data['offset'] ?? 0;
		$has_more = $data['has_more'] ?? false;
		$format   = $assoc_args['format'] ?? 'table';

		if ( 'table' === $format && $total > 0 ) {
			$showing_end = $offset + count( $items );
			WP_CLI::line( '' );
			WP_CLI::line( sprintf(
				'Showing %d–%d of %d matches.%s',
				$offset + 1,
				$showing_end,
				$total,
				$has_more ? ' Use --offset=' . $showing_end . ' for next page.' : ''
			) );
		}
	}

	/**
	 * Resolve the attachment paths for one fetched message.
	 *
	 * The fetch ability stores attachments in Data Machine storage and reports
	 * them under metadata.files (metadata.file_info holds the first one for
	 * older callers). When $save_to is set, each file is copied there and the
	 * copied local path is returned instead.
	 *
	 * @param array  $meta    Message metadata from the fetch-email ability.
	 * @param string $save_to Optional local directory to copy attachments into.
	 * @return string[] Attachment paths.
	 */
	public static function attachmentPaths( array $meta, string $save_to = '' ): array {
		$files = $meta['files'] ?? array();
		if ( empty( $files ) && ! empty( $meta['file_info'] ) ) {
			$files = array( $meta['file_info'] );
		}

		$paths = array();
		foreach ( $files as $file ) {
			$source = is_array( $file ) ? (string) ( $file['file_path'] ?? '' ) : '';
			if ( '' === $source ) {
				continue;
			}

			if ( '' === $save_to ) {
				$paths[] = $source;
				continue;
			}

			$dir    = rtrim( $save_to, '/' );
			$name   = sanitize_file_name( (string) ( $file['filename'] ?? basename( $source ) ) );
			$target = $dir . '/' . wp_unique_filename( $dir, $name );
			if ( @copy( $source, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is reported below.
				$paths[] = $target;
			} else {
				WP_CLI::warning( sprintf( 'Could not copy attachment %s to %s', $source, $target ) );
				$paths[] = $source;
			}
		}

		return $paths;
	}

	/**
	 * Read a single email by UID.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * <uid>
	 * : Message UID to read.
	 *
	 * [--folder=<folder>]
	 * : Mail folder.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email read 12345
	 *     wp datamachine email read 12345 --format=json
	 *
	 * @subcommand read
	 */
	public function read( array $args, array $assoc_args ): void {
		$uid = self::messageUid( $args[0] );
		if ( 0 === $uid || '' === $uid ) {
			WP_CLI::error( 'Invalid message UID.' );
		}

		$result = $this->runAbility( 'fetch-email', array(
			'auth_ref' => $this->mailboxRef( $assoc_args ),
			'folder'   => $assoc_args['folder'] ?? 'INBOX',
			'uid'      => $uid,
		) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		$item = $result['data']['items'][0] ?? null;
		if ( ! $item ) {
			WP_CLI::error( 'Message not found.' );
		}

		$format = $assoc_args['format'] ?? 'text';
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $item, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		// Human-readable text output.
		$meta = $item['metadata'] ?? array();
		WP_CLI::line( str_repeat( '─', 60 ) );
		WP_CLI::line( 'From:    ' . ( $meta['from_name'] ? $meta['from_name'] . ' <' . $meta['from'] . '>' : $meta['from'] ) );
		WP_CLI::line( 'To:      ' . ( $meta['to'] ?? '' ) );
		WP_CLI::line( 'Date:    ' . ( $meta['date'] ?? '' ) );
		WP_CLI::line( 'Subject: ' . ( $item['title'] ?? '' ) );

		if ( ! empty( $meta['in_reply_to'] ) ) {
			WP_CLI::line( 'Reply-To: ' . $meta['in_reply_to'] );
		}
		if ( ! empty( $meta['attachment_count'] ) && $meta['attachment_count'] > 0 ) {
			WP_CLI::line( 'Attachments: ' . $meta['attachment_count'] );
		}

		WP_CLI::line( str_repeat( '─', 60 ) );
		WP_CLI::line( '' );
		WP_CLI::line( $item['content'] ?? '' );
	}

	/**
	 * Reply to an email.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * --to=<email>
	 * : Recipient email address.
	 *
	 * --subject=<subject>
	 * : Reply subject (typically starts with Re:).
	 *
	 * --body=<body>
	 * : Reply body content.
	 *
	 * --in-reply-to=<message_id>
	 * : Message-ID of the email being replied to.
	 *
	 * [--references=<refs>]
	 * : References header chain for threading.
	 *
	 * [--cc=<emails>]
	 * : Comma-separated CC addresses.
	 *
	 * [--content-type=<type>]
	 * : Content type.
	 * ---
	 * default: text/html
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email reply --to=sender@x.com --subject="Re: Hello" --body="Thanks!" --in-reply-to="<msgid@x.com>"
	 *
	 * @subcommand reply
	 */
	public function reply( array $args, array $assoc_args ): void {
		$input = array(
			'auth_ref'     => $this->mailboxRef( $assoc_args ),
			'to'           => $assoc_args['to'],
			'subject'      => $assoc_args['subject'],
			'body'         => $assoc_args['body'],
			'in_reply_to'  => $assoc_args['in-reply-to'],
			'references'   => $assoc_args['references'] ?? '',
			'cc'           => $assoc_args['cc'] ?? '',
			'content_type' => $assoc_args['content-type'] ?? 'text/html',
		);

		$this->report( $this->runAbility( 'email-reply', $input ), 'Reply sent.' );
	}

	/**
	 * Delete an email from the server.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * <uid>
	 * : Message UID to delete.
	 *
	 * [--folder=<folder>]
	 * : Mail folder.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email delete 12345
	 *     wp datamachine email delete 12345 --folder=Trash --yes
	 *
	 * @subcommand delete
	 */
	public function delete( array $args, array $assoc_args ): void {
		$uid = self::messageUid( $args[0] );
		if ( 0 === $uid || '' === $uid ) {
			WP_CLI::error( 'Invalid message UID.' );
		}

		if ( ! isset( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( "Delete message UID {$uid}?" );
		}

		$result = $this->runAbility( 'email-delete', array(
			'auth_ref' => $this->mailboxRef( $assoc_args ),
			'uid'      => $uid,
			'folder'   => $assoc_args['folder'] ?? 'INBOX',
		) );

		$this->report( $result, 'Message deleted.' );
	}

	/**
	 * Move an email to a different folder.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * <uid>
	 * : Message UID to move.
	 *
	 * <destination>
	 * : Target folder name.
	 *
	 * [--folder=<folder>]
	 * : Source folder.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email move 12345 Archive
	 *     wp datamachine email move 12345 "[Gmail]/Trash" --folder=INBOX
	 *
	 * @subcommand move
	 */
	public function move( array $args, array $assoc_args ): void {
		$uid         = self::messageUid( $args[0] );
		$destination = $args[1] ?? '';

		if ( 0 === $uid || '' === $uid || empty( $destination ) ) {
			WP_CLI::error( 'Usage: wp datamachine email move <uid> <destination>' );
		}

		$result = $this->runAbility( 'email-move', array(
			'auth_ref'    => $this->mailboxRef( $assoc_args ),
			'uid'         => $uid,
			'destination' => $destination,
			'folder'      => $assoc_args['folder'] ?? 'INBOX',
		) );

		$this->report( $result, 'Message moved.' );
	}

	/**
	 * Set or clear a flag on an email.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * <uid>
	 * : Message UID.
	 *
	 * <flag>
	 * : Flag to set: Seen, Flagged, Answered, Deleted, Draft.
	 *
	 * [--action=<action>]
	 * : set or clear the flag.
	 * ---
	 * default: set
	 * options:
	 *   - set
	 *   - clear
	 * ---
	 *
	 * [--folder=<folder>]
	 * : Mail folder.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email flag 12345 Flagged
	 *     wp datamachine email flag 12345 Seen --action=clear
	 *
	 * @subcommand flag
	 */
	public function flag( array $args, array $assoc_args ): void {
		$uid  = self::messageUid( $args[0] );
		$flag = $args[1] ?? '';

		if ( 0 === $uid || '' === $uid || empty( $flag ) ) {
			WP_CLI::error( 'Usage: wp datamachine email flag <uid> <flag>' );
		}

		$result = $this->runAbility( 'email-flag', array(
			'auth_ref' => $this->mailboxRef( $assoc_args ),
			'uid'      => $uid,
			'flag'     => $flag,
			'action'   => $assoc_args['action'] ?? 'set',
			'folder'   => $assoc_args['folder'] ?? 'INBOX',
		) );

		$this->report( $result, 'Flag updated.' );
	}

	/**
	 * Move all emails matching a search to a folder.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * --search=<criteria>
	 * : IMAP search criteria (e.g., FROM "github.com", SUBJECT "newsletter").
	 *
	 * --destination=<folder>
	 * : Target folder (e.g., Archive, [Gmail]/GitHub, [Gmail]/Spam).
	 *
	 * [--folder=<folder>]
	 * : Source folder.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * [--max=<count>]
	 * : Maximum messages to move (safety limit).
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email batch-move --search='FROM "github.com"' --destination="[Gmail]/GitHub"
	 *     wp datamachine email batch-move --search='FROM "linkedin.com"' --destination="[Gmail]/Trash" --yes
	 *     wp datamachine email batch-move --search='SUBJECT "newsletter"' --destination=Newsletters --max=100
	 *
	 * @subcommand batch-move
	 */
	public function batch_move( array $args, array $assoc_args ): void {
		$search      = $assoc_args['search'] ?? '';
		$destination = $assoc_args['destination'] ?? '';

		if ( empty( $search ) || empty( $destination ) ) {
			WP_CLI::error( 'Both --search and --destination are required.' );
		}

		if ( ! isset( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( "Move all messages matching '{$search}' to '{$destination}'?" );
		}

		$result = $this->runAbility( 'email-batch-move', array(
			'auth_ref'    => $this->mailboxRef( $assoc_args ),
			'search'      => $search,
			'destination' => $destination,
			'folder'      => $assoc_args['folder'] ?? 'INBOX',
			'max'         => (int) ( $assoc_args['max'] ?? 500 ),
		) );

		$this->report( $result, 'Batch move complete.' );
	}

	/**
	 * Set or clear a flag on all emails matching a search.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * --search=<criteria>
	 * : IMAP search criteria.
	 *
	 * <flag>
	 * : Flag: Seen, Flagged, Answered, Deleted, Draft.
	 *
	 * [--action=<action>]
	 * : set or clear the flag.
	 * ---
	 * default: set
	 * options:
	 *   - set
	 *   - clear
	 * ---
	 *
	 * [--folder=<folder>]
	 * : Mail folder.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * [--max=<count>]
	 * : Maximum messages to flag (safety limit).
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email batch-flag --search='FROM "linkedin.com"' Seen
	 *     wp datamachine email batch-flag --search='FROM "github.com"' Seen --action=clear
	 *     wp datamachine email batch-flag --search=UNSEEN Flagged --max=10
	 *
	 * @subcommand batch-flag
	 */
	public function batch_flag( array $args, array $assoc_args ): void {
		$search = $assoc_args['search'] ?? '';
		$flag   = $args[0] ?? '';
		$action = $assoc_args['action'] ?? 'set';

		if ( empty( $search ) || empty( $flag ) ) {
			WP_CLI::error( 'Both --search and a flag argument are required.' );
		}

		if ( ! isset( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( "{$action} flag '{$flag}' on all messages matching '{$search}'?" );
		}

		$result = $this->runAbility( 'email-batch-flag', array(
			'auth_ref' => $this->mailboxRef( $assoc_args ),
			'search'   => $search,
			'flag'     => $flag,
			'action'   => $action,
			'folder'   => $assoc_args['folder'] ?? 'INBOX',
			'max'      => (int) ( $assoc_args['max'] ?? 500 ),
		) );

		$this->report( $result, 'Batch flag complete.' );
	}

	/**
	 * Delete all emails matching a search.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * --search=<criteria>
	 * : IMAP search criteria.
	 *
	 * [--folder=<folder>]
	 * : Mail folder.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * [--max=<count>]
	 * : Maximum messages to delete (safety limit).
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email batch-delete --search='FROM "spam@example.com"'
	 *     wp datamachine email batch-delete --search='SUBJECT "unsubscribe" BEFORE "1-Jan-2025"' --max=200 --yes
	 *
	 * @subcommand batch-delete
	 */
	public function batch_delete( array $args, array $assoc_args ): void {
		$search = $assoc_args['search'] ?? '';
		if ( empty( $search ) ) {
			WP_CLI::error( '--search is required.' );
		}

		if ( ! isset( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( "DELETE all messages matching '{$search}'? This cannot be undone." );
		}

		$result = $this->runAbility( 'email-batch-delete', array(
			'auth_ref' => $this->mailboxRef( $assoc_args ),
			'search'   => $search,
			'folder'   => $assoc_args['folder'] ?? 'INBOX',
			'max'      => (int) ( $assoc_args['max'] ?? 100 ),
		) );

		$this->report( $result, 'Batch delete complete.' );
	}

	/**
	 * Unsubscribe from a mailing list.
	 *
	 * Parses the List-Unsubscribe header from the email and executes
	 * the unsubscribe via One-Click POST, URL GET, or mailto.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * <uid>
	 * : Message UID to unsubscribe from.
	 *
	 * [--folder=<folder>]
	 * : Mail folder.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email unsubscribe 83012
	 *
	 * @subcommand unsubscribe
	 */
	public function unsubscribe( array $args, array $assoc_args ): void {
		$uid = self::messageUid( $args[0] );
		if ( 0 === $uid || '' === $uid ) {
			WP_CLI::error( 'Invalid message UID.' );
		}

		$result = $this->runAbility( 'email-unsubscribe', array(
			'auth_ref' => $this->mailboxRef( $assoc_args ),
			'uid'      => $uid,
			'folder'   => $assoc_args['folder'] ?? 'INBOX',
		) );

		$this->report( $result, 'Unsubscribed.' );
	}

	/**
	 * Unsubscribe from all mailing lists matching a search.
	 *
	 * Deduplicates by sender — processes one unsubscribe per unique
	 * From address using the most recent message's headers.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * --search=<criteria>
	 * : IMAP search criteria.
	 *
	 * [--folder=<folder>]
	 * : Mail folder.
	 * ---
	 * default: INBOX
	 * ---
	 *
	 * [--max=<count>]
	 * : Maximum unique senders to unsubscribe from.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email batch-unsubscribe --search='FROM "linkedin.com"'
	 *     wp datamachine email batch-unsubscribe --search='FROM "dominos.com"' --yes
	 *     wp datamachine email batch-unsubscribe --search='SUBJECT "newsletter"' --max=10
	 *
	 * @subcommand batch-unsubscribe
	 */
	public function batch_unsubscribe( array $args, array $assoc_args ): void {
		$search = $assoc_args['search'] ?? '';
		if ( empty( $search ) ) {
			WP_CLI::error( '--search is required.' );
		}

		if ( ! isset( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( "Unsubscribe from all mailing lists matching '{$search}'?" );
		}

		$result = $this->runAbility( 'email-batch-unsubscribe', array(
			'auth_ref' => $this->mailboxRef( $assoc_args ),
			'search'   => $search,
			'folder'   => $assoc_args['folder'] ?? 'INBOX',
			'max'      => (int) ( $assoc_args['max'] ?? 20 ),
		) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		// Show results per sender.
		$results = $result['results'] ?? array();
		if ( ! empty( $results ) ) {
			foreach ( $results as $r ) {
				$status = ( $r['success'] ?? false )
					? WP_CLI::colorize( '%G✓%n ' . ( $r['method'] ?? '' ) )
					: WP_CLI::colorize( '%R✗%n ' . ( $r['reason'] ?? 'failed' ) );
				WP_CLI::line( sprintf( '  %-40s %s', $r['sender'] ?? '', $status ) );
			}
			WP_CLI::line( '' );
		}

		WP_CLI::success( $result['message'] ?? 'Batch unsubscribe complete.' );
	}

	/**
	 * Test the IMAP connection.
	 *
	 * ## OPTIONS
	 *
	 * [--auth-ref=<ref>]
	 * : Authorized mailbox ref.
	 *
	 * [--mailbox=<name>]
	 * : Mailbox name shorthand for email_imap:<name>.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine email test-connection
	 *
	 * @subcommand test-connection
	 */
	public function test_connection( array $args, array $assoc_args ): void {
		$result = $this->runAbility( 'email-test-connection', array( 'auth_ref' => $this->mailboxRef( $assoc_args ) ) );

		if ( ! is_wp_error( $result ) ) {
			WP_CLI::success( $result['message'] ?? 'Connection OK.' );

			$info = $result['mailbox_info'] ?? array();
			if ( ! empty( $info['folders'] ) ) {
				WP_CLI::line( '' );
				WP_CLI::line( 'Available folders:' );
				foreach ( $info['folders'] as $folder ) {
					WP_CLI::line( '  - ' . $folder );
				}
			}
		} else {
			WP_CLI::error( $result->get_error_message() );
		}
	}

	private function mailboxRef( array $assoc_args, bool $use_default = true ): string {
		$ref = trim( (string) ( $assoc_args['auth-ref'] ?? '' ) );
		if ( '' === $ref && ! empty( $assoc_args['mailbox'] ) ) {
			$ref = 'email_imap:' . trim( (string) $assoc_args['mailbox'] );
		}
		return '' !== $ref ? $ref : ( $use_default ? 'email_imap:default' : '' );
	}
}
