# Webhook Payload Fetch Handler

The `webhook_payload` fetch handler turns the payload of the webhook delivery that triggered the job (`webhook_trigger.payload` engine data, stored by the webhook trigger endpoint) into fetch items using explicitly configured dot paths. It never calls a remote API: the delivery is the source.

## Configuration

| Setting | Description |
| --- | --- |
| `source_type` | Value written to packet `metadata.source_type`. Default `webhook_payload`. |
| `items_path` | Optional. Dot path to the list of items inside the payload. See [Fan-out](#fan-out). |
| `title_path` | Dot path to the item title. |
| `content_path` | Dot path to the item content. At least one of `title_path` / `content_path` is required. |
| `metadata` | Map of metadata key => dot path (JSON object in the settings form). |
| `item_identifier_template` | Template for processed-item dedup, e.g. `{repository.full_name}#{pull_request.number}`. Placeholders are dot paths. |
| `image_url_path` | Optional. Dot path to an image URL. See [Image download](#image-download). |
| `ignore_missing_paths` | When a mapped path is missing, skip instead of failing the job. |
| `max_items` | Items per delivery. Defaults to `0` (unlimited) for this handler, because a delivery is consumed once: items cut by a cap are never fetched again. |

Dot paths use numeric segments for list indexes, e.g. `message.attachments.0.payload.url`. Scalar values are kept as-is; arrays are JSON-encoded when used as title, content, or identifier text.

## Single item (default)

Without `items_path` the whole payload maps to exactly one item. A missing mapped path fails the job, or skips the delivery when `ignore_missing_paths` is on.

## Fan-out

When `items_path` is set, every element found at that path becomes its own item:

- Segments are dot-separated. A `*` segment iterates every value at that level and flattens nested lists, e.g. `entry.*.messaging.*`.
- A path that ends at a list (no trailing `*`) expands that list; a path that ends at an object yields that single object.
- `title_path`, `content_path`, `metadata`, `item_identifier_template`, and `image_url_path` resolve **relative to the element**. Prefix a path with `$root.` to read from the whole payload instead, e.g. `{$root.object}:{message.id}`.
- `ignore_missing_paths` applies per element: elements missing a mapped path (status events, receipts, items without the mapped field) are skipped and the rest still come through. If no element survives, or `items_path` itself is missing, the fetch returns no items without failing.
- Each item carries its own `item_identifier`, so the base `FetchHandler` dedup/claim logic and per-item child jobs work as for any multi-item handler.

Example settings for a batched delivery shaped like `{"entry":[{"messaging":[{"sender":{"id":"…"},"message":{"mid":"…","attachments":[{"payload":{"url":"https://…"}}]}}]}]}`:

```json
{
  "items_path": "entry.*.messaging.*",
  "title_path": "sender.id",
  "content_path": "message.attachments.0.payload.url",
  "metadata": { "message_id": "message.mid" },
  "item_identifier_template": "message:{message.mid}",
  "image_url_path": "message.attachments.0.payload.url",
  "ignore_missing_paths": true
}
```

## Image download

When `image_url_path` resolves to an `http(s)` URL, the file is downloaded with `ExecutionContext::downloadFile()` into the flow file bucket (the same mechanism the RSS handler uses). On success the item gets:

- `file_info` with `file_path`, `file_name`, `file_size`, and `mime_type` (when detectable). Extensionless downloads detected as images are renamed to carry a matching extension.
- `metadata._engine_data.image_file_path`, which the batch scheduler seeds into the item's job engine data, so downstream steps that read the job image (`EngineData::getImagePath()`, AI vision input, publish handlers) receive it.

A missing path or non-http(s) value leaves the item without an image. A failed download logs a warning and keeps the item without an image. A downloaded file that is not an image is attached as `file_info` but not exposed as the job image.
