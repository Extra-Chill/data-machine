# Render a chart

`datamachine/render-chart` turns category labels and numeric series into a PNG using the [stack image template](stack-image-template.md). It uses the same `render_images` permission as `datamachine/render-image-template` (`datamachine_render_images` or existing management access).

| Input | Meaning |
| --- | --- |
| `labels` | Category names or dates, in plotting order. `YYYY-MM-DD` dates are shown short, such as `Apr 1`. |
| `series` | One or more `{ label, values }` objects. Use a number, `null` for a gap, or `{ "value": 66, "estimated": true }` for an estimate. A lone unnamed series has no legend entry. |
| `type`, `stacked` | `bar` (default) or `line`; `stacked: true` stacks bars instead of grouping them. |
| `title`, `subtitle`, `note` | Optional heading, supporting line, and highlighted note. |
| `value_format`, `currency` | `number` (default), `currency` (whole amounts omit cents), `percent` (`0.25` displays as `25%`), or `compact` (`4500` displays as `4.5k`). Set `currency` to customize the prefix. |
| `table` | Add a table with the full labels and all values, including values not labeled on dense plots. |
| `theme`, `width` | `dark` (default) or `light`; width defaults to 1080 pixels (320–8192, subject to the Stack canvas limits). Height is automatic. |
| `output` | `files` (default) returns local `file_paths` and public `file_urls`; `private` returns only owner-readable temporary `file_paths`, publishes nothing, and leaves cleanup to the caller. |

Each series must have exactly one value per label. A chart needs at least one label and one finite number. Bar charts take up to 100 labels and 200 bars; line charts take up to 400 labels; both take up to five series. Crowded charts skip some dates and leave out the value labels; long category names may be shortened. Use `table: true` when readers need every exact label and number.

## Bot tool: `make_chart`

Use `datamachine/list-agent-tools` and `datamachine/run-agent-tool` with `tool: "make_chart"` in external runtimes. WordPress-hosted chat offers the same tool through the `datamachine/render-chart` declaration. Both respect the agent's tool policy. The tool accepts the chart inputs above except `width` and `output`, and returns `result.url` and `result.markdown`. Put the Markdown image line in the reply; use only numbers you actually have and summarize the takeaway rather than repeating the table.

The tool does not create posts or Media Library items and does not require approval. It publishes the PNG to the existing file repository with an unguessable filename. That URL is **not private**. The tool is enabled only on sites with WordPress environment type `local` by default. Opt in on a non-local site only if its chart data may be shared by URL:

```php
add_filter( 'datamachine_make_chart_enabled', '__return_true' );
```

## Example

![Visitor activity: grouped bars and a table show reservations and walk-ins over seven days. The latest reservation count is estimated.](examples/stack/visitor-activity.png)

Exact `make_chart` parameters (invented data):

```json
{
  "labels": ["2026-04-01", "2026-04-02", "2026-04-03", "2026-04-04", "2026-04-05", "2026-04-06", "2026-04-07"],
  "series": [
    { "label": "Reservations", "values": [42, 71, 53, 82, 64, 46, { "value": 66, "estimated": true }] },
    { "label": "Walk-ins", "values": [15, 28, null, 29, 17, 30, 18] }
  ],
  "type": "bar",
  "title": "Visitor activity",
  "subtitle": "Reservations and walk-ins at the visitor center",
  "note": "Partial data: latest reservation count is estimated",
  "theme": "dark",
  "table": true
}
```
