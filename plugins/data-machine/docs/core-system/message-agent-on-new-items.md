# Message an Agent When Something New Arrives

A flow can watch a source and message an agent about each new item, such as a form response or an email. It needs two steps: a source and a message.

```json
{
  "pipeline_name": "New form responses",
  "workflow": {
    "steps": [
      {
        "step_type": "fetch",
        "handler_slugs": ["wordpress_posts"],
        "handler_configs": {
          "wordpress_posts": {
            "post_type": "form_response",
            "post_status": "publish",
            "max_items": 0
          }
        }
      },
      {
        "step_type": "message",
        "flow_step_settings": {
          "agent": "intake",
          "message": "New response {{metadata.original_id}}. Read it and draft a reply."
        }
      }
    ]
  },
  "flow_config": {
    "flow_name": "New form responses",
    "scheduling_config": { "interval": "every_5_minutes" }
  }
}
```

Pass this to `datamachine/create-pipeline`. Replace `form_response` with the post type your form plugin saves responses in. Use the status it gives real responses, so spam is left out.

- **Each item is sent once.** An item whose run fails is sent again on the next run.
- **`max_items`** is how many new items one run takes. The default is `1`; `0` takes all that the source returned.
- **Existing items count as new** the first time the flow runs. To skip them, mark them with `datamachine/mark-items-processed` first.
- **Placeholders** in the message are `{{title}}`, `{{content}}` and `{{metadata.<name>}}`. With one, each item gets its own message. Without one, a single message carries every item.

## Let the agent read the item

Send the item's ID and let the agent read the rest with an ability of the plugin that owns it. Allow that ability in the agent's tool policy. The agent's normal permissions and approvals apply.

## Email

Use the `email` source with the mailbox's `auth_ref`, and grant the agent `read` and `search` on that mailbox:

```json
{
  "step_type": "fetch",
  "handler_slugs": ["email"],
  "handler_configs": { "email": { "auth_ref": "email_imap:work", "max_items": 0 } }
}
```

`{{metadata.uid}}` identifies the message for the [email abilities](../api/endpoints/email.md). To let the agent prepare replies without sending them, also grant `draft` and allow `datamachine/email-save-draft`, but no sending ability.

## Start right away

A schedule can wait up to its interval. A service that can call a URL can start the flow itself: see [Webhook Trigger Endpoint](../api/endpoints/webhook-triggers.md).
