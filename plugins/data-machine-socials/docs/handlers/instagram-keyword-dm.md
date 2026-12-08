# Instagram comment-keyword DMs

When someone comments a keyword (default `LINK`) on one of the connected account's Instagram posts, the account sends that person a DM with the post's destination link. Meta calls this DM a *private reply*. This is a native replacement for "Comment LINK to read" tools.

The DM is always a fixed template that the team writes. Nothing in this path generates text with AI.

## Abilities

| Ability | Purpose |
| --- | --- |
| `datamachine/instagram-private-reply` | Sends a DM addressed to a comment (`POST /{page_id}/messages` with `recipient: { comment_id }`). Meta allows one private reply per comment, within 7 days of the comment. The window is checked locally: older comments fail with `instagram_private_reply_window_closed` and Graph is never called. If you don't pass `comment_timestamp`, the ability looks it up from Graph. |
| `datamachine/instagram-keyword-dm-process` | Processes one comment (`comment_id`, `media_id`, `text`, `from_id`, `from_username`, `timestamp`, optional `dry_run`). It matches the keyword, resolves the link, renders the template, sends the private reply, records dedupe and writes a log entry. |
| `datamachine/instagram-keyword-dm-poll` | Polling fallback. Scans comments from the last 7 days on recent media, using the same process ability for each comment. |
| `datamachine/instagram-keyword-dm-settings` | Gets or updates the site defaults, or one post's overrides when you pass `post_id`. |

The private reply is a separate ability, not a new option on `datamachine/instagram-message-send`. Message send only works inside an existing conversation and has a 24-hour window. A private reply needs no conversation, has a 7-day window and is limited to one per comment.

### Keyword matching

Matching is case-insensitive. A keyword matches when it is the whole comment or a standalone word or phrase inside it. Punctuation and emoji next to it don't matter.

- Match: `link`, `LINK!`, `send me the link`, `#link`, `link 🙏`
- No match: `linkedin`, `blink`, `links`, `link2`

### Result statuses and skip reasons

Every outcome is logged through `datamachine_log`. The process ability returns `status` = `sent`, `skipped` (with a `reason`) or `would_send` (dry run). A failed send returns a `WP_Error`.

| Reason | Meaning |
| --- | --- |
| `own_account` | The comment came from the connected account (matched by user ID or username). |
| `no_keyword` | No configured keyword was found. |
| `unmapped_media` | The media ID isn't linked to any WordPress post. |
| `disabled` | Keyword DMs are turned off for this post. |
| `window_expired` | The comment is more than 7 days old. |
| `duplicate` | This commenter already received a DM about this post, or one is being sent right now. |

## Link resolution (media ID → post)

The media-to-post mapping uses the existing `SocialShareTracker` share history (`_datamachine_social_shares` post meta). Publishing to Instagram through Data Machine records the `media_id` there. The destination link is chosen in this order:

1. The per-post override `destination_url` (in `_datamachine_keyword_dm` post meta).
2. A `destination_url` passed in the share record's `extra` when the share was recorded.
3. The post permalink.

`{title}` is filled with the post title. For media published outside Data Machine, the `datamachine_socials_keyword_dm_destination` filter can return `array( 'post_id' => …, 'url' => …, 'title' => … )`.

## Settings

Site defaults are stored in the `datamachine_socials_keyword_dm_settings` option. Per-post overrides are stored in the `_datamachine_keyword_dm` post meta. Each post override replaces the matching default. Clear an override by setting it to `null` or `""`.

| Setting | Default | Scope |
| --- | --- | --- |
| `enabled` | `true` | default + per post |
| `keywords` | `["LINK"]` | default + per post |
| `template` | `Here is the link you asked for: {url}` (placeholder wording) | default + per post |
| `public_reply` | `false` (**off by default**) | default + per post |
| `public_reply_text` | `Sent! Check your DMs.` | default + per post |
| `destination_url` | (post permalink) | per post |
| `poll_enabled` | `false` | default |
| `poll_interval` | `15` minutes (minimum 5) | default |
| `poll_media_limit` | `10` | default |

Template placeholders:

- `{url}`: the destination link. If the template has no `{url}`, the link is added to the end.
- `{title}`: the post title, optional. When there's no title, the placeholder and any quotes or separator around it are removed.

Dedupe: each `(platform, media_id, commenter)` gets one row in the `{prefix}datamachine_keyword_dm_sends` table, protected by a unique key. Before sending, the process ability claims that row with an atomic insert. This means a webhook delivery, a Meta retry and a polling pass can't send the same commenter two DMs. If a send fails, the claim is released so a later delivery can try again.

## Required Meta permissions

The connected Instagram professional account (linked to a Facebook Page) needs:

- `instagram_manage_messages`: to send private replies.
- `instagram_manage_comments`: to read comments and receive comment webhooks. Also needed for the optional public reply.
- `instagram_basic`: to read media and the account profile.
- `pages_manage_metadata`: to subscribe the app to the Page's webhooks.
- `pages_show_list` / `pages_messaging` (these come with the existing Instagram connection): used for Page token access to the messaging endpoints.

Private replies are sent with the Page access token that is stored when Instagram is connected. If the account was connected before Page tokens were stored, reconnect it.

## Trigger 1: Meta `comments` webhook (recommended)

This builds on the `meta` webhook auth preset. See [Instagram messaging webhook](instagram-messaging-webhook.md) for how the preset and handshake work.

1. **Create a flow** with one `system_task` step whose `task_type` is `instagram_keyword_dm`. The task reads the verified webhook body (`webhook_trigger.payload`), pulls out every `comments` change and sends each one through `datamachine/instagram-keyword-dm-process`.
2. **Enable the trigger** with the Meta preset and the Instagram app secret:

   ```bash
   wp datamachine flows webhook enable <flow_id> --preset=meta --secret=<instagram_app_secret>
   ```

   Don't use `--generate-secret`. Meta signs requests with its own app secret, so a generated value will never match.
3. **Set the verify token** as the flow's challenge token, and enter the same value in the Meta dashboard.
4. **In the Meta App Dashboard → Instagram → Webhooks**, set the callback URL to `https://<site>/wp-json/datamachine/v1/trigger/<flow_id>` and enter the verify token. Then **subscribe to the `comments` field**.

The payload the task expects:

```json
{
  "object": "instagram",
  "entry": [ {
    "id": "<ig-user-id>",
    "time": 1700000000,
    "changes": [ {
      "field": "comments",
      "value": {
        "id": "<comment-id>",
        "text": "LINK",
        "from": { "id": "<igsid>", "username": "someone" },
        "media": { "id": "<media-id>", "media_product_type": "FEED" }
      }
    } ]
  } ]
}
```

## Trigger 2: polling fallback

Turn on the recurring poll. It uses Action Scheduler, or WP-Cron when Action Scheduler isn't available:

```bash
wp datamachine-socials instagram keyword-dm settings --set='{"poll_enabled":true,"poll_interval":15}'
```

Each run scans recent media (`poll_media_limit`) and their comments from the last 7 days. Every comment goes through the same process ability, so dedupe stops a comment that was already handled by the webhook from getting a second DM.

## CLI

These commands are thin wrappers around the abilities above:

```bash
# Send a private reply by hand
wp datamachine-socials instagram private-reply <comment_id> "Here is the link: https://example.com/post"

# Process one comment (dry run shows the rendered DM without sending)
wp datamachine-socials instagram keyword-dm process --comment-id=<id> --media-id=<id> --text="LINK" --from-username=someone --dry-run

# Run one polling pass
wp datamachine-socials instagram keyword-dm poll --limit=5 [--media-id=<id>] [--dry-run]

# Site defaults
wp datamachine-socials instagram keyword-dm settings
wp datamachine-socials instagram keyword-dm settings --set='{"keywords":["LINK"],"template":"Read \"{title}\": {url}"}'

# Per-post overrides
wp datamachine-socials instagram keyword-dm settings --post-id=42 --set='{"destination_url":"https://example.com/gallery","public_reply":true}'
```
