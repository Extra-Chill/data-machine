# Gmail and Google Calendar

Connect a Gmail or Google Workspace account to use the existing email abilities or read the primary Google Calendar. A connection is owned by the WordPress user who completes sign-in. The owner chooses `mail`, `calendar`, or both in one sign-in.

## Set up and connect

1. In Google Cloud, enable the Gmail API and/or Google Calendar API, depending on what you plan to connect. Configure the consent screen and create a **Web application** OAuth client. Register the site's exact callback URL, typically `https://example.com/datamachine-auth/google/`.
2. As a site administrator, save the client ID and secret in Data Machine's Google authentication settings. Use the same client already configured if the site uses Sheets or Drive.
3. As the WordPress user who will own the connection, invoke `datamachine/google-connect` with a unique `connection` name and `features`, e.g. `{"connection":"work","features":["mail","calendar"]}`. Open the returned `oauth_url` while signed in to WordPress as that same user and complete consent. An optional `email` is only a login hint; Gmail supplies the actual mailbox address.

Mail requests `gmail.modify`, which covers reading messages and attachments, composing and sending, and managing labels without permission for permanent deletion. Calendar requests `calendar.events.owned.readonly` and `calendar.freebusy` for the primary calendar. A mail-only or calendar-only sign-in requests no scopes for the other feature. Google may require Gmail scope verification or Workspace administrator approval, depending on how the OAuth app is published.

The named connection does not replace the existing Sheets/Drive site credential or the Analytics and Search Console credentials. If authorization expires or is revoked, reconnect with the same name and the desired features. Reconnecting replaces the previous consent and clears agent grants; grant access again only after verifying the account.

## Mail and agent grants

Use `auth_ref: "email_imap:work"` with the existing email abilities; no IMAP or SMTP settings are needed. The owner can grant an agent access with `datamachine/email-mailbox-grant`. Use the existing operation grants and tool policy to allow `email-save-draft` without enabling sending or replying. Saving a draft does not deliver it; the owner can review and send it in Gmail. For a threaded draft or reply, pass the original `message_id` as `in_reply_to`. Gmail uses the original subject to keep it in the thread.

`fetch-email` supports Gmail message search with `ALL`, `SEEN`, `UNSEEN`, `FLAGGED`, `UNFLAGGED`, `FROM`, `TO`, `SUBJECT`, `TEXT`, `SINCE`, `BEFORE`, and `ON`. Pass an array for alternatives, or use `search` and `exclude_keywords` for local subject/body keyword filtering. A folder name selects a Gmail label (`INBOX` by default; `*` searches across labels). Attachment downloads go to Data Machine's private file storage. `email-list-labels`, `email-create-label`, `email-label`, and `email-batch-label` work with Gmail labels. Deleting moves a message to Trash; it does not permanently delete it.

## Calendar and agent grants

The owner can grant or revoke an existing agent's access with `datamachine/google-calendar-grant` (`connection`, `agent_id`, `grant`). Mailbox grants do not grant calendar access. Use `datamachine/google-calendar-events` to list occurrences, or `datamachine/google-calendar-availability` for busy intervals and the remaining free intervals:

```json
{"connection":"work","start":"2026-03-12","end":"2026-03-13","time_zone":"America/New_York"}
```

Both abilities use the same range and result shapes as the Microsoft calendar abilities. Dates or ISO 8601 date/times describe an inclusive start and exclusive end, at most 366 days apart; local inputs and results use the given IANA time zone.

Run `php plugins/data-machine-business/tests/google-mail-calendar-smoke.php` from the repository root. No WordPress installation or live Google account is needed. For draft serialization, the smoke uses real PHPMailer from `HOMEBOY_WORDPRESS_CORE_ROOT` or `WORDPRESS_PATH` if provided, otherwise it uses the checked-in [PHPMailer 7.0.2 sources from WordPress 7.0](https://github.com/WordPress/WordPress/tree/7.0/wp-includes/PHPMailer) under `tests/fixtures/vendor/wordpress-phpmailer`.

Google references: [OAuth for web server applications](https://developers.google.com/identity/protocols/oauth2/web-server), [Gmail REST reference](https://developers.google.com/workspace/gmail/api/reference/rest), [Gmail threading](https://developers.google.com/workspace/gmail/api/guides/threads), [Calendar events.list](https://developers.google.com/workspace/calendar/api/v3/reference/events/list), and [Calendar freebusy.query](https://developers.google.com/workspace/calendar/api/v3/reference/freebusy/query).
