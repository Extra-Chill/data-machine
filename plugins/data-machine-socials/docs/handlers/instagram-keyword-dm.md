# Instagram keyword DMs

When someone comments a configured keyword on an Instagram post that has keyword DMs turned on, the account sends that person a DM with the post's destination link. Meta calls this DM a *private reply*. This is a native replacement for "comment a word to get the link" tools.

The DM is always a fixed template that the team writes. Nothing in this path generates text with AI.

**Keyword DMs are opt-in per post or story.** Nothing is sent for a media item until it is explicitly enabled, either when it is published (`keyword_dm` publish option) or afterwards (`keyword-dm enable`). There is no account-wide "all posts" switch.

**The plugin has no built-in keyword or template.** Keywords and the DM template are always operator-configured, either on the media/post itself or as site defaults. The site defaults start empty. Enabling a post without keywords or a template fails with `keyword_dm_not_configured` (the error names what is missing) unless the matching site default has been set. If a media/post ends up with no keywords or no template at processing time (for example, the site defaults it relied on were cleared), nothing is sent and the comment is logged as skipped with reason `not_configured`.

Keywords can be words or emoji (for example `GUIDE`, `🥶`, or a mix of both).

### Setting site defaults (optional)

Site defaults are fallbacks for posts that don't set their own keywords, template or public reply text. Set them through `datamachine/instagram-keyword-dm-settings` or the CLI:

```bash
wp datamachine-socials instagram keyword-dm settings --keyword="GUIDE,🥶" --template="Here is the guide: {url}"
# or, as a JSON patch
wp datamachine-socials instagram keyword-dm settings --set='{"keywords":["GUIDE","🥶"],"template":"Here is the guide: {url}"}'
```

## Turning it on

### When publishing

`datamachine/instagram-publish` takes a `keyword_dm` object in the same call:

```json
{
  "content": "New feature is up. Comment GUIDE and I'll DM it to you.",
  "image_urls": ["https://example.com/cover.jpg"],
  "post_id": 42,
  "keyword_dm": {
    "enabled": true,
    "keywords": ["GUIDE"],
    "template": "Here you go: {url}",
    "destination_url": "https://example.com/feature"
  }
}
```

- `keywords` can be a string (comma-separated) or an array. It is required unless site default keywords are set.
- `template` is required unless a site default template is set. If either is missing, the call fails with `keyword_dm_not_configured` before anything is published.
- `destination_url` falls back to the permalink of `post_id` (the WordPress post the media comes from), then to `source_url`. If none of these gives a valid URL, the call fails with `invalid_keyword_dm` before anything is published.
- `title`, `public_reply` and `public_reply_text` are optional.
- With `media_kind: "story"`, `keyword_dm` listens for direct replies to that story instead of comments. Public reply settings are ignored.

After a successful publish, the config is saved under the returned `media_id` and the result includes `keyword_dm: { enabled, config }`. A failure to save the config does not undo the publish. It shows up in `keyword_dm.error` and in the log.

The same option is available from:

- the cross-post REST endpoint (`keyword_dm` in the JSON body; it only applies to the Instagram target, and the request's `post_id` is used as the post fallback),
- the Instagram publish handler: either the flow's handler settings (`keyword_dm_enabled`, `keyword_dm_keywords`, `keyword_dm_template`, `keyword_dm_destination_url`) or a `keyword_dm` tool parameter. The source URL is the fallback destination, and when it is a local post, that post is linked,
- the CLI: `wp datamachine-socials instagram publish "…" --image=… --keyword-dm=GUIDE --keyword-dm-template="Here is the guide: {url}" --keyword-dm-url=https://example.com/feature` (also works with `publish-reel`).

In the handler settings, `keyword_dm_keywords` and `keyword_dm_template` follow the same rule: leave them empty only when the site defaults are set.

The durable `datamachine/enqueue-social-publish` contract does not take `keyword_dm` yet. For those posts, enable keyword DMs afterwards with `keyword-dm enable`.

### On a post that is already live

This works for any media on the connected account, including posts that weren't published through Data Machine and aren't linked to a WordPress post:

```bash
wp datamachine-socials instagram keyword-dm enable --media-id=18125124394961514 --url=https://example.com/story --keyword=GUIDE --template="Read it: {url}" [--title="Great Show"]
wp datamachine-socials instagram keyword-dm enable --permalink=https://www.instagram.com/p/DgrF9tYjEjf/ --url=https://example.com/story --keyword="🥶" --template="Stay warm: {url}"
wp datamachine-socials instagram keyword-dm disable --media-id=18125124394961514
wp datamachine-socials instagram keyword-dm list [--enabled-only]
```

`--keyword` and `--template` can be left out only when the matching site default is set.

`--permalink` is turned into a media ID by checking stored configs first. If there's no match, it reads the account's recent media through `datamachine/instagram-read` (`list`, up to 5 pages of 100) and compares the `/p/`, `/reel/` or `/tv/` shortcode. If the post is older than that, pass `--media-id`. `disable` keeps the config so you can turn it back on later.

### Different links on one Instagram post

Pass an ordered `rules` list instead of the flat keyword DM fields. For example, use this object as `keyword_dm` when publishing, or pass its `rules` alongside `media_id` (or `permalink`) to the enable ability:

```json
{
  "rules": [
    { "id": "event", "keywords": ["CBTM"], "destination_url": "https://example.com/event", "template": "Event details: {url}" },
    { "id": "tip", "keywords": ["❤️"], "destination_url": "https://venmo.com/example", "template": "Tip the artists: {url}" }
  ]
}
```

- Every rule needs its own keywords (a comma-separated string or list of strings). Site defaults can supply the template and public reply settings, but not rule keywords. `destination_url` falls back to the linked WordPress post permalink; publish can also use `source_url`. `title` falls back to the linked post title.
- Each rule has a unique lowercase slug `id`. If omitted, it is generated from the normalized keywords, independent of rule order. Use explicit IDs for rules with identical keywords. Keep the same ID when editing a rule if it should keep its send history; in particular, keep its generated ID when changing keywords.
- Sending `rules` replaces the full list in the supplied order. It also converts a flat media config, discarding its flat rule fields. Do not mix `rules` with any flat rule fields, or patch a media rule list using flat fields; those requests return a 400. `post_id` is media-level and can accompany either shape. Re-enable an existing list without changes by omitting both shapes.
- The Instagram tool's `keyword_dm` parameter and the cross-post REST endpoint accept the same list. CLI: use `keyword-dm enable --rules='<JSON array>'`, or `publish` / `publish-reel --keyword-dm-rules='<JSON array>'`. The rules flag opts in on its own; don't combine it with the flat keyword DM flags. `keyword-dm list` shows the stored rules and their IDs in order.
- Per-post overrides, the destination filter and the flow handler settings remain single-rule. Existing flat media configs need no option migration.

When a comment matches multiple rules, the plugin joins the unsent rule messages in rule order with a blank line between them. It sends **one private reply per comment**. The text must fit in **1,000 UTF-8 bytes**, not characters. A rule that doesn't fit is logged and left unclaimed; later rules can still fit, and a new comment can trigger an omitted rule. Links aren't truncated. At most one public reply is posted, using the first included rule that enables it and supplies text.

## Abilities

| Ability | Purpose |
| --- | --- |
| `datamachine/instagram-private-reply` | Sends a DM addressed to a comment (`POST /{page_id}/messages` with `recipient: { comment_id }`). Meta allows one private reply per comment, within 7 days of the comment. Text over 1,000 UTF-8 bytes is rejected, not truncated. The window is checked locally: older comments fail with `instagram_private_reply_window_closed` and Graph is never called. If you don't pass `comment_timestamp`, the ability looks it up from Graph. |
| `datamachine/instagram-keyword-dm-process` | Processes one comment (`comment_id`, `media_id`, `text`, `from_id`, `from_username`, `timestamp`, optional `dry_run`). It evaluates matching rules, renders the combined private reply, records dedupe and writes a log entry. |
| `datamachine/instagram-keyword-dm-poll` | Polling fallback. Scans comments from the last 7 days on recent media, using the same process ability for each comment. |
| `datamachine/instagram-keyword-dm-settings` | Gets or updates the site defaults (fallbacks only; empty until set), or one post's overrides when you pass `post_id`. Enabling a post requires keywords and a template (its own or the site defaults). |
| `datamachine/instagram-keyword-dm-enable` | Turns on keyword DMs for one media item (`media_id` or `permalink`) with an ordered `rules` list or flat fields (`destination_url`, `keywords`, `template`, `title`, `public_reply`, `public_reply_text`). An optional `post_id` provides a fallback destination. No WordPress post is needed if destinations are supplied. |
| `datamachine/instagram-keyword-dm-disable` | Turns off one media item (`media_id` or `permalink`) and keeps its config. |
| `datamachine/instagram-keyword-dm-list` | Lists media-keyed configs (`enabled_only` optional). |

The private reply is a separate ability, not a new option on `datamachine/instagram-message-send`. Message send only works inside an existing conversation and has a 24-hour window. A private reply needs no conversation, has a 7-day window and is limited to one per comment.

### Keyword matching

Matching is case-insensitive. A keyword matches when it is the whole comment or a standalone word or phrase inside it. Punctuation and emoji next to it don't matter. Emoji keywords work the same way, and emoji variation selectors are ignored.

With the keyword `GUIDE`:

- Match: `guide`, `GUIDE!`, `send me the guide`, `#guide`, `guide 🙏`
- No match: `guidelines`, `guides`, `guide2`

With the keyword `🥶`:

- Match: `🥶`, `🥶🥶🥶`, `so cold 🥶`, `🥶️`
- No match: `😎`

### Result statuses and skip reasons

Every outcome is logged through `datamachine_log`. The process ability returns `status` = `sent`, `skipped` (with a `reason`) or `would_send` (dry run). A failed send returns a `WP_Error`. Results include `matched_rules` and `sent_rules` (ordered rule IDs, `""` for a flat config) when there are eligible matches. Dry runs also report `would_send_rules`. When sending several rules, `keyword` and `url` describe the first included rule and `message` is the combined text.

| Reason | Meaning |
| --- | --- |
| `own_account` | The comment came from the connected account (matched by user ID or username). |
| `not_configured` | The media/post is mapped but its effective config (own values, then site defaults) has no keywords or no template. The result lists what is `missing`. Nothing is sent. |
| `no_keyword` | No configured keyword was found. |
| `unmapped_media` | The media has no media-keyed config, no shared post and no filter result. |
| `disabled` | The media/post is known but keyword DMs aren't enabled for it. This is the default for every post. |
| `window_expired` | The comment is more than 7 days old (based on the comment's timestamp, not the post's). |
| `duplicate` | This comment already received a reply (or has a send in progress), or there are no unclaimed matching rules for the commenter on this media item. |
| `message_too_long` | No unclaimed matching rule message fits in the 1,000-byte limit. |

## Story replies

To offer a link, put a prompt such as “Reply LINK” in the story itself. Configure the destination you want to send (for example, an article or tickets URL); the short-lived Meta CDN URL in the webhook is not a destination.

```bash
# Publish an image story and opt in at publish time.
wp datamachine-socials instagram publish-story --image=https://example.com/story.jpg --keyword-dm=LINK --keyword-dm-url=https://example.com/guide --keyword-dm-template='Here you go: {url}'

# List live stories (datamachine/instagram-read, action: stories).
wp datamachine-socials instagram stories

# Enable an existing story by Graph media ID or story URL.
wp datamachine-socials instagram keyword-dm enable --story --media-id=<id> --url=https://example.com/guide --keyword=LINK --template='Here you go: {url}'
wp datamachine-socials instagram keyword-dm enable --permalink=https://www.instagram.com/stories/extrachill/<id>/ --url=https://example.com/guide --keyword=LINK --template='Here you go: {url}'
```

For the enable ability, pass `is_story: true` with a story `media_id`, or pass a story URL as `permalink`. The target must be present in the connected account's paginated `/stories` list. The saved config is marked `is_story` and keyed by the Graph media ID. Story replies require that explicit config; share-tracker overrides do not opt in stories. Polling never fetches comments for a marked story.

Use the [shared Meta callback](instagram-messaging-webhook.md#sharing-the-callback-with-keyword-dms) with `comments,messages`. Only inbound text replies carrying `message.reply_to.story.id` are eligible; ordinary DMs, inline replies and echoes do not trigger a send. Story replies use `datamachine/instagram-message-send` inside Meta's 24-hour messaging window, not the 7-day comment private-reply window.

As with comments, a person can receive each rule's link once per media item. If several unsent rules match, they are combined in order into one DM, at most 1,000 UTF-8 bytes. Rules that do not fit are left available for a later reply; links are never truncated. Failed sends release claims. Redelivery of an answered message is deduped using a fixed-length key derived from its message ID, without migrating existing comment dedupe rows.

Verify in live testing that `reply_to.story.id` equals the media ID from both publishing and the `/stories` list. Test from an Instagram account without a Meta app role.

## Link resolution (media ID → config)

Each comment's media ID is resolved in this order. The first match decides:

1. **Media-keyed config.** Saved at publish time or with `keyword-dm enable`. It sends only if its `enabled` is true. Destination: the config's `destination_url`, then the linked post's permalink. `{title}`: the config's `title`, then the linked post's title.
2. **Share tracker + per-post overrides.** Media published from a WordPress post through Data Machine is recorded in `SocialShareTracker` (`_datamachine_social_shares` post meta). It sends only if the post's override (`_datamachine_keyword_dm` meta) sets `enabled: true`. Destination: the per-post `destination_url`, then a `destination_url` in the share record, then the post permalink.
3. **The `datamachine_socials_keyword_dm_destination` filter.** It can return `array( 'url' => …, 'post_id' => …, 'title' => …, 'enabled' => true )`. Without `'enabled' => true`, the linked post's override decides. Since the site default is off, a bare URL sends nothing.

A media item that matches none of these, or that matches without being enabled, gets no DM.

### Where media configs are stored

Media configs are saved in one non-autoloaded option, `datamachine_socials_keyword_dm_media`, as a map of `media_id` to config. Each config has media-level fields (`enabled`, `is_story`, `post_id`, `permalink`, `source`, `created_at`, `updated_at`) and either an ordered `rules` list or the legacy flat rule fields (`destination_url`, `keywords`, `template`, `public_reply`, `public_reply_text`, `title`).

An option fits here because configs are only created deliberately, by an operator or a publish call. That keeps the set small (dozens to a few hundred entries). Reading it on every comment is a single cached `get_option()`, and there's no table schema to install or migrate. The dedupe/send log grows with comment traffic, so it keeps its own table (below).

Emoji keywords and templates are stored as-is. Sanitization (`sanitize_text_field` / `sanitize_textarea_field`) keeps 4-byte characters such as `🥶`, and the options, post meta and dedupe tables use the site charset (`utf8mb4` on current WordPress; the dedupe table is created with `$wpdb->get_charset_collate()`).

## The 7-day window

Meta allows a private reply within 7 days of the **comment**. How old the post is doesn't matter: a fresh comment on a post from months ago still gets a DM. Every path uses the comment's own timestamp:

- **Webhook:** the change value's `timestamp`/`created_time` when Meta sends one, otherwise the entry `time` (when the comment event happened).
- **Poll:** each comment's `timestamp`. Media age is never used to skip media. Media is only skipped when it has no comments or no enabled config.
- **Private reply ability:** the `comment_timestamp` you pass in. If you don't pass one, it looks up `GET /{comment_id}?fields=timestamp`.

## Settings

Site defaults are stored in the `datamachine_socials_keyword_dm_settings` option. They start empty, are fallbacks only and never turn on a post. Per-post overrides are stored in the `_datamachine_keyword_dm` post meta, and media configs in `datamachine_socials_keyword_dm_media`. Each post override or media config value replaces the matching default. Clear a post override by setting it to `null` or `""`.

| Setting | Default | Scope |
| --- | --- | --- |
| `enabled` | `false`. The site default is always off and can't be turned on. | per post / per media |
| `keywords` | empty; required (per post/media or as a site default) | default + per post / per media |
| `template` | empty; required (per post/media or as a site default) | default + per post / per media |
| `public_reply` | `false` (**off by default**) | default + per post / per media |
| `public_reply_text` | empty; no public reply is posted without text | default + per post / per media |
| `destination_url` | (post permalink) | per post / per media |
| `poll_enabled` | `false` | default |
| `poll_interval` | `15` minutes (minimum 5) | default |
| `poll_media_limit` | `10` | default |

Template placeholders:

- `{url}`: the destination link. If the template has no `{url}`, the link is added to the end.
- `{title}`: the post title, optional. When there's no title, the placeholder and any quotes or separator around it are removed.

Dedupe: the `{prefix}datamachine_keyword_dm_sends` table tracks each `(platform, media_id, commenter, rule_key)`. The process ability atomically reserves the comment ID before claiming rules, so webhook retries and polling can't reply to the same comment twice. If sending fails, it releases the rule claims and the comment reservation so a later delivery can retry. The table upgrade keeps existing send rows with the empty rule key and replaces the old unique index. After splitting a flat config into rules, new comments can trigger the new rules, but previously answered comments are still blocked.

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

1. **Create an agent-owned flow.** Use a pipeline with one `system_task` step. The task reads the verified `webhook_trigger.payload` and sends each `comments` change through `datamachine/instagram-keyword-dm-process`.

   ```bash
   wp datamachine flows create --pipeline_id=<pipeline_id> --name="Instagram keyword DMs" --agent=<slug> --step_configs='{"system_task":{"handler_config":{"task_type":"instagram_keyword_dm"}}}'
   ```

2. **Enable the trigger** with the Meta preset, the stored Instagram app secret, and a random verify token:

   ```bash
   wp datamachine flows webhook enable <flow_id> --preset=meta --secret=<app_secret> --challenge-token=<token>
   ```

   Don't use `--generate-secret`: Meta signs requests with the app secret. The verify token is separate and is used for the callback handshake.
3. **Subscribe and check live status**. The CLI uses the connected app and Page credentials and the flow's stored challenge token. Meta verifies the public callback during the app subscription request; no dashboard changes are needed.

   ```bash
   wp datamachine-socials instagram webhook subscribe --flow=<flow_id> --fields=comments
   wp datamachine-socials instagram webhook status
   ```

   The underlying abilities are `datamachine/instagram-webhook-subscribe` (`flow_id`, optional `fields` array defaulting to `['comments']`, optional `replace_callback`) and `datamachine/instagram-webhook-status` (no input). They require an administrator (a network administrator on multisite) or WP-CLI. Status reads both live Graph edges. If app verification fails after the Page subscription succeeds, fix the trigger or public reachability and retry.

**One callback per app and object:** Meta delivers both `comments` and `messages` for the `instagram` object to the same URL. Subscribe preserves fields already on that object and refuses to change the URL unless you explicitly pass `--replace-callback`, which moves *all* existing Instagram fields. If you already receive Instagram DMs, [configure a shared flow](instagram-messaging-webhook.md#sharing-the-callback-with-keyword-dms) before updating the subscription.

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
        "text": "GUIDE please",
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

Each run scans every media item with an enabled media config, plus any enabled recent media (`poll_media_limit`), and processes their comments from the last 7 days. Every comment goes through the same process ability, so dedupe stops a comment that was already handled by the webhook from getting a second DM.

## CLI

These commands are thin wrappers around the abilities above:

```bash
# Opt a live post in or out (no WordPress post needed)
wp datamachine-socials instagram keyword-dm enable --media-id=<id> --url=https://example.com/story --keyword=GUIDE --template="Here is the guide: {url}" [--title="…"]
wp datamachine-socials instagram keyword-dm enable --permalink=https://www.instagram.com/p/<shortcode>/ --url=https://example.com/story --keyword="🥶" --template="Stay warm: {url}"
wp datamachine-socials instagram keyword-dm disable --media-id=<id>
wp datamachine-socials instagram keyword-dm list

# Publish and opt in, in one step
wp datamachine-socials instagram publish "Comment GUIDE for the story" --image=https://example.com/cover.jpg --keyword-dm=GUIDE --keyword-dm-template="Here is the guide: {url}" --keyword-dm-url=https://example.com/story

# Send a private reply by hand
wp datamachine-socials instagram private-reply <comment_id> "Here is the link: https://example.com/post"

# Process one comment (dry run shows the rendered DM without sending)
wp datamachine-socials instagram keyword-dm process --comment-id=<id> --media-id=<id> --text="GUIDE please" --from-username=someone --dry-run

# Run one polling pass
wp datamachine-socials instagram keyword-dm poll --limit=5 [--media-id=<id>] [--dry-run]

# Site defaults (empty until set; enable calls may then omit --keyword/--template)
wp datamachine-socials instagram keyword-dm settings
wp datamachine-socials instagram keyword-dm settings --keyword="GUIDE,🥶" --template="Read \"{title}\": {url}"
wp datamachine-socials instagram keyword-dm settings --set='{"public_reply":true,"public_reply_text":"Sent! Check your DMs."}'

# Per-post overrides (enable a post published from WordPress through Data Machine)
wp datamachine-socials instagram keyword-dm settings --post-id=42 --set='{"enabled":true,"keywords":["GALLERY"],"template":"Photos: {url}","destination_url":"https://example.com/gallery"}'
```
