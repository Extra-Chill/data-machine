# Instagram messaging webhook

Data Machine Socials registers a `meta` preset on core's `datamachine_webhook_auth_presets` filter. With it, Meta can deliver Instagram messaging webhooks straight to a standard flow trigger (`/wp-json/datamachine/v1/trigger/<flow_id>`). No custom receiver is needed.

The receiver path is read-only. Nothing in this setup sends, replies to, marks read, or changes Instagram messages or conversations.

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
   wp datamachine flows webhook enable <flow_id> --preset=meta --secret=<instagram_app_secret>
   ```

   Don't use `--generate-secret`. Meta signs with its own app secret, so a generated value will never match.
3. **Set the verify token.** Choose a random string and store it as the flow's challenge token (`scheduling_config['webhook_challenge_token']`), using the webhook CLI or ability options added by #4183. Enter the same string in the Meta dashboard.
4. **Configure Meta.** In the Meta App Dashboard, open the Instagram product's Webhooks settings:
   - Callback URL: `https://<site>/wp-json/datamachine/v1/trigger/<flow_id>`
   - Verify token: the token from step 3
   - Subscribe to the `messages` field.

   Meta sends `GET ?hub.mode=subscribe&hub.verify_token=<token>&hub.challenge=<value>`. The trigger echoes back the challenge value, and Meta then starts POSTing signed events.

During OAuth, the Instagram connection attempts to subscribe the connected Facebook Page to `messages`, `messaging_postbacks`, `message_reads` (read receipts), and `message_reactions`. This Page subscription is separate from the app-level callback URL, verify token, and field subscription configured above.

OAuth can succeed even if the Page subscription fails. If `wp datamachine-socials instagram status` shows `Subscribed: No` for an existing connection, reconnect Instagram to retry the subscription, then check the status again.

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
