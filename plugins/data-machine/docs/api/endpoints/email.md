# Email Abilities

**Implementation**: `inc/Abilities/Email/EmailAbilities.php`, `inc/Abilities/Fetch/FetchEmailAbility.php`, `inc/Abilities/Publish/SendEmailAbility.php`, `inc/Abilities/Publish/SendEmailQueuedAbility.php`

The `datamachine/v1/email` REST routes were retired in #3456. Email operations are exposed through the REST-visible Data Machine abilities, executed through WordPress core's ability runner:

```
POST /wp-json/wp-abilities/v1/abilities/datamachine/<slug>/run
Content-Type: application/json

{ "input": { ... } }
```

## Authentication

Each ability's permission callback requires Data Machine manage permission (`PermissionHelper::can( 'use_tools' )` or `PermissionHelper::can_manage()`, meaning `manage_flows`, `manage_settings`, or `manage_agents`; administrators pass through the `manage_options` fallback). Agent tokens are additionally scoped per ability and category by the global `wp_ability_permission_result` filter. The core ability runner also requires `show_in_rest` and a valid REST nonce for cookie-authenticated callers.

Inbox operations use the `email_imap` auth namespace for both IMAP/SMTP and plugin-backed mailboxes. Ownership and operation grants are checked before the mailbox implementation is resolved.

## Response Envelope

The ability runner returns the ability's output directly (no `{success, data}` wrapper). Errors return standard REST error objects (`code`, `message`, `data.status`).

## Email Abilities

Message operations take `auth_ref`, a non-secret mailbox handle such as `email_imap:work` or `email_imap:personal`. Legacy operations default to `email_imap:default`; forwarding requires an explicit authorized inbox. Mailbox management operates on the current user/agent rather than accepting an arbitrary owner ID. Pass `metadata.uid` from the fetch result back as `uid`: IMAP UIDs are numeric, and other implementations can return opaque strings. This is separate from the RFC Message-ID used for reply threading (`in_reply_to`).

| Ability slug | Purpose |
| --- | --- |
| `datamachine/send-email` | Send an email (`to`, `subject`, `body` or `template`, optional `context`, `cc`, `bcc`, `from_name`, `from_email`, `reply_to`, `content_type`, `attachments`, `on_behalf_of`). Subject supports `{month}`, `{year}`, `{site_name}`, and `{date}` placeholders. |
| `datamachine/send-email-queued` | Queue an email for delivery via Action Scheduler (`send_at`, `priority`, optional `correlation`). See [Queued email result](#queued-email-result). |
| `datamachine/fetch-email` | Fetch messages (`folder`, `search_criteria`, `max_messages`, `offset`, `headers_only`, `mark_as_read`, `download_attachments`) or read one by `uid`. |
| `datamachine/email-reply` | Send a reply with threading headers (`in_reply_to`, optional `references`). |
| `datamachine/email-save-draft` | Save a new message or threaded reply in the mailbox's Drafts folder without sending. |
| `datamachine/email-list-labels` | List labels available for the mailbox or source `folder`. |
| `datamachine/email-create-label` | Create a named `label` without applying it to any message. |
| `datamachine/email-label` | `add` or `remove` a `label` on one message by `uid` and `folder`. |
| `datamachine/email-batch-label` | `add` or `remove` a `label` on messages matching `search` in `folder` (up to `max`, default and cap 100). |
| `datamachine/email-delete` | Delete one message by `uid`. |
| `datamachine/email-move` | Move one message to `destination` folder. |
| `datamachine/email-flag` | Set or clear an IMAP `flag` (`Seen`, `Flagged`, ...) with `action` `set`/`clear`. |
| `datamachine/email-batch-move` | Move messages matching an IMAP `search` (`destination`, `max`). |
| `datamachine/email-batch-flag` | Flag messages matching an IMAP `search` (`flag`, `action`, `max`). |
| `datamachine/email-batch-delete` | Delete messages matching an IMAP `search` (`max`). |
| `datamachine/email-unsubscribe` | Unsubscribe from a list using one message's headers (`uid`). |
| `datamachine/email-batch-unsubscribe` | Unsubscribe from lists matching an IMAP `search` (`max`). |
| `datamachine/email-test-connection` | Test stored IMAP credentials for the mailbox. |
| `datamachine/email-mailboxes` | List accessible named inboxes and non-secret connection metadata. |
| `datamachine/email-mailbox-connect` | Connect or update one inbox (`name`, `credentials`) owned by the current principal. |
| `datamachine/email-mailbox-grant` | Delegate explicit `operations` on an owned inbox to `agent_id`. |
| `datamachine/email-forward` | Forward an original message by `uid` from `auth_ref` to `to`, with optional `folder` and introductory `body`. Includes every attachment and an `original.eml` copy. |

## Drafts and labels

Call `email-save-draft` with `auth_ref`, `to`, `subject`, and `body`. Optional inputs include `cc`, `bcc`, `content_type` (`text/html` by default, or `text/plain`), and `attachments` (allowed local paths, as with sending). For a threaded reply, pass the original's `metadata.message_id` as `in_reply_to` and, if available, its `references` header chain. The response includes `uid` and `folder`. Review, edit, and send the draft from your normal mail app. If saving reports a partial draft or an unknown UID, check Drafts before retrying.

For IMAP, the default discovery checks for `Drafts`, `INBOX.Drafts`, and `INBOX/Drafts`. Set the mailbox credential `drafts_folder` to the exact folder your mail app uses when it differs. IMAP labels are folder-scoped keywords. Use a letter or digit first and up to 63 ASCII letters, digits, dots, underscores, or hyphens. IMAP has no standalone keyword creation command: Data Machine lists names created or applied through these abilities, including unused names. It writes the keyword to the server when applied to a message; keywords managed only in another client are not discovered. Changes require a server and folder that accept writable keywords; unsupported changes return an error. Batch updates can stop after a provider error, leaving earlier changes in place.

For delegated inboxes, saving uses the existing `draft` grant, listing uses `read`, and creating or changing labels uses `organize` (plus `search` for a batch). In the agent's existing tool allowlist, allow `datamachine/email-save-draft` and the label abilities it needs. To keep delivery human-only, leave out `datamachine/send-email`, `datamachine/send-email-queued`, `datamachine/email-reply`, `datamachine/email-forward`, and the unsubscribe abilities, which can also generate mail. A tool allowlist does not change the mailbox grants or direct API token scopes.

## Sending as the site

Both send abilities accept an authorized mailbox `auth_ref`. To omit it, callers must be managers, run in trusted system context, or hold `datamachine_send_site_email` in addition to the usual tool permission. No role receives the new capability by default. Integrators can grant it through a role or `user_has_cap`; scoped agent tokens must also allow `datamachine_send_site_email` when the caller relies on it. Queued sends recheck the issuer's access at delivery time.

Non-managers using this capability cannot override `from_email` or `from_name`. They can set a valid `reply_to`. Managers and system calls retain From overrides when sending without a mailbox ref.

The site sender defaults to the site name and `wordpress@` plus the WordPress network home host (without `www.`), with the address passed through `wp_mail_from`. Use `datamachine_email_site_sender` to filter the `['name' => ..., 'email' => ...]` defaults. The `admin_email` option is no longer a From fallback; the `{admin_email}` message placeholder still works.

## Email body formatting and templates

Both send abilities default to `text/html`. A supplied body without HTML tags is passed through `wpautop()` for HTML delivery: blank lines separate paragraphs and single newlines become line breaks. Existing HTML and `text/plain` bodies are not auto-formatted. A body containing a document root (`<!doctype` or `<html`, case-insensitive) skips both `wpautop()` and the default wrapper. Subject and body placeholders are still resolved after template rendering.

To set a site default, register a callable under an ID in `datamachine_email_templates`, then return that ID from `datamachine_email_default_template`. The default filter is called with `''` (no default) and an input context array containing `has_auth_ref` (bool), `content_type` (the effective content type), and `is_system` (bool, false for eligible sends). Non-string returns are treated as no default.

The filter runs only for user or agent sends with no explicit `template`, no `auth_ref`, an effective type of `text/html`, and a non-blank `body` without a document root. Direct sends in system context and system-issued queued sends skip the filter: trusted server code can select a template explicitly. For eligible queued sends, the worker resolves the default at delivery time based on the verified issuer, not the worker's ambient context.

The default renderer receives the caller's `context` array, with these keys filled only if absent:

| Key | Value |
| --- | --- |
| `body_html` | The formatted body, before placeholder replacement. |
| `subject` | The raw subject, before placeholder replacement. |
| `subject_html` | The raw subject escaped with `esc_html()`. |

An unknown default ID logs a warning and sends the formatted body without a wrapper. An explicit registered ID takes precedence and its renderer receives only the caller's `context`. An unknown explicit ID still fails the send.

Pass `"template": "none"` to either send ability, or `--template=none` to `wp datamachine email send` or `send-queued`, to skip the default template. The opt-out still requires a body and does not disable auto-formatting for HTML delivery.

## Approval before sending

Pass `on_behalf_of` as an existing positive WordPress user ID to `datamachine/send-email` to stage, rather than send, the email. The result is the canonical `approval_required` envelope with top-level `staged: true` and `action_id`. No mail is sent while staging.

Only that user may accept or reject the `send_email` pending action through the pending-action resolver (`action_id`, `decision: accepted` or `rejected`). Other users, including administrators requesting operator-wide access, cannot resolve it. Acceptance consumes the one-time authorization receipt and replays the original send with `on_behalf_of` removed, preventing re-staging. Normal mailbox/sender authorization is checked again as the approving user; approval does not delegate mailbox access. Rejection sends nothing.

```sh
wp datamachine email send --to=recipient@example.com --subject="Review" --body="Message" --on-behalf-of=42
```

The CLI prints the staged action ID. Omitting `on_behalf_of` preserves immediate delivery and the existing result shape.

## Multiple inboxes per user

Data Machine core owns IMAP/SMTP connections. Each inbox is a separate encrypted named account under its user or agent principal. Connecting a second inbox preserves the first. Names are installation-unique; use a distinct name if another principal already owns the desired handle. User credentials do not automatically become available to the user's agent: grant each inbox separately.

For each inbox, create a private JSON file outside Git:

```json
{
  "imap_host": "imap.gmail.com",
  "imap_port": 993,
  "imap_encryption": "ssl",
  "imap_user": "your-address@example.com",
  "imap_password": "YOUR_IMAP_APP_PASSWORD",
  "smtp_host": "smtp.gmail.com",
  "smtp_port": 587,
  "smtp_encryption": "tls",
  "smtp_user": "your-address@example.com",
  "smtp_password": "YOUR_SMTP_APP_PASSWORD",
  "display_name": "Your Name",
  "sent_folder": "[Gmail]/Sent Mail"
}
```

Use your provider's server settings. SMTP is optional for read-only inboxes and required for authenticated forwarding. Both passwords are encrypted at rest. Native PHP IMAP, OpenSSL, and WordPress's PHPMailer are runtime prerequisites. Connections are explicitly TLS/SSL; no certificate validation is disabled.

```sh
wp --user=USER_ID datamachine email mailbox-connect work --input-file=/private/work.json
wp --user=USER_ID datamachine email mailbox-connect personal --input-file=/private/personal.json
wp --user=USER_ID datamachine email mailboxes
wp --user=USER_ID datamachine email test-connection --mailbox=work
wp --user=USER_ID datamachine email fetch --mailbox=personal --search='FROM "vendor.example"'
wp --user=USER_ID datamachine email forward MESSAGE_UID --mailbox=personal --to=receipts@example.com
```

For an agent that needs to find and forward invoices:

```sh
wp --user=USER_ID datamachine email mailbox-grant work AGENT_ID --operations=read,search,send
wp --user=USER_ID datamachine email mailbox-grant personal AGENT_ID --operations=read,search,send
```

An agent's permission to read does not imply permission to send; forwarding requires both. Deleting or replacing a sibling inbox is not part of connection setup. Existing send, queued-send, and reply abilities use the selected inbox's SMTP configuration when present, while legacy site mail behavior is preserved for existing configurations.

Forwarding traverses nested MIME parts, preserves HTML and inline images, sends attachments as their original bytes, and attaches the original email. It reads with IMAP PEEK and fails before sending if any part cannot be extracted. Successful sends are deduplicated by source content, inbox owner, and recipients. An interrupted or uncertain SMTP send remains blocked for inspection rather than being retried automatically. `delivery: accepted_by_smtp` establishes SMTP acceptance, not downstream application processing. `sent_copy_saved` reports the optional IMAP Sent-folder append separately.

SMTP delivery uses a fresh PHPMailer instance, avoiding cross-inbox credential leakage through WordPress's global mailer.

Verification: `WORDPRESS_PATH=/path/to/wordpress php tests/email-multi-inbox-forward-smoke.php` exercises two inboxes, actual credential encryption, principal/delegation boundaries, recursive attachments, actual PHPMailer MIME serialization, sender-specific SMTP authentication, and duplicate suppression against deterministic peers.

## Registering a mailbox provider

Use the `datamachine_email_mailbox_providers` filter to add factories keyed by a provider slug. The selected factory receives the authorized mailbox envelope (`ref`, `owner` with `type` and `id`, and the stored account under `credentials`). It must return a `DataMachine\Core\Email\MailboxProvider` scoped to that account, or a `WP_Error`. Factories are not invoked by permission checks or mailbox discovery. If the selected factory is unavailable, the operation fails with `email_mailbox_provider_unavailable` rather than falling back to IMAP or site mail.

```php
add_filter( 'datamachine_email_mailbox_providers', static function ( array $factories ): array {
    $factories['my-connector'] = static function ( array $mailbox ) {
        return MyMailbox::from_connection( $mailbox['credentials']['connection_id'], $mailbox['owner'] );
    };
    return $factories;
} );
```

The connector plugin handles sign-in and checks ownership of its connection when provisioning the mailbox. From trusted server code, call `EmailAuth::save_named_account( $name, $account, $owner_type, $owner_id )` using `DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth`. Use the existing named-mailbox rules and store `mailbox_provider` (the factory key), `email` (the mailbox identity), optional `display_name`, and a non-secret reference such as `connection_id` to the plugin's connected account. Keep connection secrets in the connector's own credential storage. The resulting selector is still `email_imap:<name>` and uses the existing `email-mailbox-grant` ability. `email-mailbox-connect` remains the IMAP/SMTP setup path; existing accounts without a `mailbox_provider` need no changes.

Implementations receive the existing operation inputs and return their usual success payload or `WP_Error`. For `fetch`, `uid: 0` means list/search mode; otherwise return the requested message. Respect `headers_only`, `mark_as_read` and `download_attachments`, and return pagination in `data` with `items`, `count`, `total_matches`, `offset` and `has_more`. For batch-capable mutations, the explicit `$batch` argument selects `search` and `max` instead of `uid`; do not infer the mode from extra input keys. Use only the documented flags and treat `Deleted` as the delete operation. `send` receives validated local attachment paths and delivery options (`content_type`, `cc`, `bcc`, `headers`); `reply` receives the same threading headers as the ability and a `save_sent_copy` hint. Both must send as the connected account, not an input-supplied sender. `saveDraft` receives composed message fields, validated attachments, and optional threading headers, writes only to Drafts, and returns `success`, `uid`, and `folder`. Label methods return `labels` (names), `label` (created name), or `labeled_count` (processed messages), respectively, alongside `success`; return a descriptive `WP_Error` if the operation is unsupported. `forward` is responsible for preserving attachments and the original message and preventing duplicate delivery. Implementations should keep provider secrets out of all returned data and errors.

## Search Strings

IMAP search strings follow the IMAP SEARCH syntax, for example `ALL`, `UNSEEN`, `FROM "github.com"`, or `SINCE "1-Mar-2026"`.

## Example

List unread message headers through the ability runner:

```bash
curl -X POST https://example.com/wp-json/wp-abilities/v1/abilities/datamachine/fetch-email/run \
  -H "Content-Type: application/json" \
  -u username:application_password \
  -d '{"input":{"search_criteria":"UNSEEN","headers_only":true,"max_messages":20}}'
```

## Queued email result

`datamachine/send-email-queued` accepts an optional `correlation` object of non-secret scalar key/value pairs (string, integer or boolean; at most 20 keys, keys matching `[A-Za-z0-9_.:-]` up to 64 characters, string values up to 255 bytes). Other entries are dropped. The correlation rides inside the encrypted queued payload. It is stripped before `datamachine/send-email` runs and is never logged.

When the correlation is non-empty, the worker fires one action after the terminal outcome:

```php
do_action( 'datamachine_queued_email_result', 'sent', $correlation, array( 'attempt' => 1, 'action_id' => 123 ) );
do_action( 'datamachine_queued_email_result', 'failed', $correlation, array( 'attempt' => 3, 'action_id' => 456, 'error' => 'email_send_failed' ) );
```

`failed` fires after the last attempt (3 in total), or on a terminal failure: `email_queue_authorization_denied`, `email_queue_send_ability_missing`, `email_queue_retry_encryption_failed` or `email_queue_retry_scheduling_failed`. `error` holds a non-secret error code. Intermediate retries fire nothing. `action_id` is the Action Scheduler action that reached the outcome, or `0` if the worker ran outside Action Scheduler.
