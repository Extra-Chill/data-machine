# Instagram messaging webhook

Data Machine Socials registers a `meta` preset on core's `datamachine_webhook_auth_presets` filter. With it, Meta can deliver Instagram messaging webhooks straight to a standard flow trigger (`/wp-json/datamachine/v1/trigger/<flow_id>`). No custom receiver is needed.

The receiver and the flyer-import setup below are read-only. Adding the optional keyword-DM task lets a shared flow respond to opted-in comments and story replies.

## Preset

| Key | Value |
| --- | --- |
| `mode` | `hmac` |
| `algo` | `sha256` |
| `signed_template` | `{body}` (the raw request body) |
| `signature_source` | header `x-hub-signature-256`, `prefix` extract `sha256=`, `hex` encoding |
| timestamp | none (Meta does not sign a timestamp) |
| `challenge` | `hub.mode` = `subscribe`, `hub.verify_token`, `hub.challenge` |

Meta signs each POST with `X-Hub-Signature-256: sha256=<hex>`. The value is an HMAC-SHA256 of the raw body, keyed with the **Instagram app secret**. The preset holds no secrets. The app secret is stored per flow as a webhook secret (`webhook_secrets`) when you enable the trigger.

The `challenge` block contains only the parameter names for Meta's GET subscription-verification handshake. The verify token is a per-flow secret stored by core in `scheduling_config['webhook_challenge_token']`. The HMAC verifier ignores the `challenge` key. The GET handshake on the trigger route is provided by core's webhook handshake support (Extra-Chill/data-machine#4183).

Run `wp datamachine flows webhook presets` to confirm that the preset is registered.

## Setup

1. **Create the flow.** Its first step uses the `webhook_payload` fetch handler. The next step is an `event_import` step that uses the `event_flyer` handler from Data Machine Events. `webhook_payload` downloads each shared post's image into the flow's file bucket, and `event_flyer` reads the flyer from that bucket.
2. **Enable the trigger** with the `meta` preset and the Instagram app secret (Meta App Dashboard > App settings > Basic > App secret):

   ```bash
   wp datamachine flows webhook enable <flow_id> --preset=meta --secret=<app_secret> --challenge-token=<token>
   ```

   Choose a random challenge token. Don't use `--generate-secret`: Meta signs with its own app secret.
3. **Subscribe through Graph and check status**:

   ```bash
   wp datamachine-socials instagram webhook subscribe --flow=<flow_id> --fields=messages
   wp datamachine-socials instagram webhook status
   ```

   The subscribe command wires the connected Page to the app and sets the app's Instagram callback using the flow's stored challenge token. Meta sends `GET ?hub.mode=subscribe&hub.verify_token=<token>&hub.challenge=<value>` during the request. The trigger echoes the challenge value, and Meta can then POST signed events.

## Sharing the callback with keyword DMs

Meta allows **one callback URL per app and object**. Instagram `messages` and `comments` share the `instagram` object. Do not register a second flow URL for the same app: Meta would move delivery away from the existing flow.

To receive both fields, use one agent-owned flow. Put a `system_task` step with `task_type` set to `instagram_keyword_dm` **before** the `webhook_payload` fetch and `event_flyer` steps. In the system task settings set `params` to `{"forward_to_messaging":true}`. The task handles comment changes and text replies to opted-in stories, then finishes the run unless the same payload contains a messaging attachment URL. The downstream fetch uses the mapping below and ignores comment changes. A mixed delivery can send keyword DMs and import flyers independently. See [story reply setup](instagram-keyword-dm.md#story-replies).

On flows with this task, Socials uses `datamachine_engine_snapshot` to reduce `webhook_trigger.payload` **after** signature verification and **before** core saves the job. Comment changes are unchanged. For enabled stories, only reply text, story ID, sender ID and message ID are kept. With `forward_to_messaging`, the documented first-attachment URL, title, type, sender ID and message ID are kept for flyer imports. Ordinary DM text, echoes and unused messaging fields are dropped; other flows are unaffected. Shared flows using a custom mapping should use these retained fields.

Enable the Meta trigger on the shared flow, then run `wp datamachine-socials instagram webhook subscribe --flow=<flow_id> --fields=comments,messages`. The command preserves existing app fields and refuses to change the callback URL by default. If migrating from a different URL, add `--replace-callback` **after** the shared flow is ready: it moves all current Instagram fields to that flow.

## Example mapping

Meta delivers `entry[].messaging[]` events. A shared post or reel arrives as a message attachment with `payload.url` pointing to the media.

```json
{
  "items_path": "entry.*.messaging.*",
  "image_url_path": "message.attachments.0.payload.url",
  "content_path": "message.attachments.0.payload.title",
  "metadata": {
    "sender_id": "sender.id",
    "attachment_type": "message.attachments.0.type"
  },
  "item_identifier_template": "instagram_dm:{message.mid}",
  "ignore_missing_paths": true
}
```

- `items_path` fans out one item per messaging event. `image_url_path` downloads the attachment image into the flow bucket. Both come from core's webhook payload fan-out support (Extra-Chill/data-machine#4184). Other paths are relative to each item.
- `message.mid` is the stable Instagram message ID, so redeliveries dedupe through processed items.
- `ignore_missing_paths` skips events without an attachment (text messages, reactions, read receipts) instead of failing the run.

Attachment `type` values for shared content:

| Type | Meaning |
| --- | --- |
| `ig_post` | Shared feed post |
| `ig_reel` | Shared reel |
| `reel` | Reel (older payload naming) |
| `share` | Legacy share type. Deprecated by Meta after February 2026; expect `ig_post` / `ig_reel` instead. |

`payload.url` is a short-lived Meta CDN URL. The fetch step downloads it during the run instead of storing the link.

## Related

- [Instagram messages](instagram-messages.md): polling fetch handler that reads recent DMs through the Graph API without webhooks.
