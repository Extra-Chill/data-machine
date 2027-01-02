# Stack image template

For a standalone chart, use [`datamachine/render-chart` or the `make_chart` bot tool](render-chart.md). For a custom layout, use `datamachine/render-image-template` with `template_id: "stack"`, or:

```sh
wp datamachine image render --template_id=stack --preset=print_pocket_flyer --data='{"background":"#182028","blocks":[{"type":"text","text":"Get involved","font":"heading","size":80,"fit":true},{"type":"qr","url":"https://example.org/join","size":0.45,"gap_before":24},{"type":"list","items":["Scan the code","Choose a project","Invite a friend"],"style":"numbered","size":36,"gap_before":24}]}'
```

Platform presets supply the default output dimensions and DPI. Set `data.width`
(and optionally numeric `data.height`) to override the output size in pixels.
Use `data.height: "auto"` to fit measured content plus top and bottom padding,
without inserting spare space or stretching flex spacers. Output dimensions are
limited to 8,192 pixels per side and 20 million pixels total. Block dimensions
and padding scale from a 1080px-wide base.
Top-level fields are `background` (hex or brand color token, default
`background_dark`), `padding` (64), `align` (`center` or `left`), and ordered
`blocks`. Colors accept hex or brand color keys; fonts accept `heading`, `body`,
`display`, or `brand`. When a brand font isn't configured, GD uses bundled
Liberation Sans (regular and bold), with no system font dependency.

Every block accepts `gap_before` in base pixels:

| Type | Fields |
| --- | --- |
| `text` | `text`, `font`, `color`, `size` (32), `fit`, `max_size`, `wrap` (true), `line_height` (1.2), `align` |
| `image` | `path` or `attachment_id`, `width` (fraction <=1 or base pixels), `max_height` |
| `qr` | `url`, `size` (content-width fraction, default .5), `card_color` (white), `quiet_modules` (1–4), `logo` (optional attachment ID or URL) |
| `row` | `items` (text/image blocks), `gap` (16); one line, vertically centered by default. `justify: "between"` sends the first and last items to opposite edges when they fit; `valign: "baseline"` aligns text baselines. |
| `list` | string `items`, `style` (`numbered`, `bullets`, `plain`), `marker_color`, `font`, `color`, `size`, `line_height` |
| `divider` | `width` (fraction or base pixels), `thickness` (2), `color` |
| `spacer` | `height`, `flex` |
| `card` | `blocks`, `padding` (28), `background`, `border_color`, `radius` (18), `align` (left). Defaults to a lighter panel with a thin border. |
| `columns` | `columns`: array of `{ blocks, align? }` groups. Groups have equal widths, start at the top, and are separated by `gap` (24). The tallest group determines the block height. |
| `share_bar` | `segments`: array of `{ label, value, color? }`; `height` (18), `track_color`. |
| `table` | `columns`, `rows` or `segments`, `total`, `bold_column`, `size` (18), `row_height` (36), `format`, `currency`, `color`, `muted_color`, `rule_color`. |
| `chart` | `kind` (`bar` or `line`), `stacked` (bars only), `labels`, `series`, `height` (235 before the legend), `size` (15), `format`, `currency`, `decimals`, `color`, `muted_color`, `rule_color`. |

`fit` text shrinks to fit its width; with wrapping enabled it fits the longest
word, and with `wrap: false` it fits the entire line. `max_size` optionally
sets a larger starting size. If the stack is too tall, fit-enabled text and
lists shrink proportionally, down to 1px, before reporting overflow. Fixed
images, QR codes, spacers and non-fitting text retain their dimensions. No
blocks are removed to resolve overflow.

Flex spacers share spare height; without flex spacers, spare height is spread
between blocks. QR quiet-zone cards are included in layout bounds and use
nearest-neighbor scaling. A QR provider must answer the existing
`datamachine/image_generation/qr_image_path` filter; it receives the final QR
pixel size and returns a temporary image that the template deletes. The
filter's 4th argument is the block's optional `logo` (media attachment ID or
URL, `null` when unset). Data Machine passes it through untouched; providers
decide whether and how to render a center logo. Existing 3-argument providers
keep working.

Ability results include `warnings` for unresolved overflow, unavailable assets
and unsupported blocks. `dropped_fields` identifies skipped asset/block paths;
height overflow itself does not mark blocks as dropped. The CLI prints warnings.

## Report data

- **Share bar:** widths are calculated from nonnegative values. Missing or negative
  values are ignored with a warning, and an all-zero bar shows its empty track.
  Pass the same `segments` array to a table to show the same categories, colors,
  values, and shares without maintaining a separate set of numbers.
- **Table:** define columns as `{ key, label?, align?, weight?, bold?, format?,
  currency?, decimals?, share_of? }`. Each row is an object keyed by column key;
  `color` on a row adds a dot. With `segments`, the input keys are `label` and
  `value`, with optional `color`. Numeric columns are right-aligned by default;
  `align` can be `left`, `center`, or `right`. `weight` apportions width (default
  1), after every column has room for its text; text is shortened only when the
  whole table is too narrow. Use `bold: true` or `bold_column: "<key>"` for emphasis. `total: true` adds
  a total row (or pass a string to set its label); reserve the first column for
  the label. A column with `share_of: "value"` computes each row's fraction of
  the raw sum of `value`. Zero denominators and missing numbers display `—`.
- **Chart:** pass `labels` and `series: [{ label, values, color? }]`. Each
  `values` array follows label order; entries are numbers, `null`, or objects
  such as `{ "value": 75, "estimated": true }`. Missing entries leave gaps.
  Bars are grouped by default; stacks grow separately above and below zero,
  with net totals as value labels. A single line point gets a marker. Estimated
  bars and line markers are striped and keyed in the legend. Axes use rounded
  intervals; when labels are crowded, dates
  and other numbered labels are skipped at even intervals, and names are shortened. Value labels shrink to
  fit, and are all left out when they cannot. Set `wrap_labels: true` to give long category names a
  second line when space allows. An empty series `label` leaves the
  series out of the legend. Series
  without a color use a palette chosen for the nearest panel/background.
- **Number formatting:** table and chart use `number` (default), `currency`
  (`$45,000.00`), `percent` (a fraction such as `0.25` becomes `25%`), or
  `compact` (`$45k`). `currency` sets the symbol or prefix for `currency` and
  `compact` (default `$`; use `""` for unitless compact numbers). `decimals`
  controls displayed precision. Display rounding never changes the underlying
  totals, shares, or chart geometry.

The former Socials `template_id: "chart"` is removed. For bar and line charts,
use `template_id: "stack"` with a `chart` block instead. For a part-to-whole
view, use `share_bar` (or pair it with a `table`); there is no pie mode.

## Examples

Run the following from the repository root with PHP and GD/FreeType. Each
command writes its PNG beside the input JSON. The same JSON objects can be
passed as the render ability's `data`.

```sh
php plugins/data-machine/docs/api/examples/stack/render.php weekly
php plugins/data-machine/docs/api/examples/stack/render.php cumulative
```

**Weekly chart pair** · [Stack payload](examples/stack/weekly.json)

![Weekly activity dashboard: Requests and Completions cards compare seven weeks by channel, with striped estimates and seven-week totals.](examples/stack/weekly.png)

**Cumulative card** · [Stack payload](examples/stack/cumulative.json)

![Cumulative revenue dashboard: a $45,000 KPI, a rounded two-segment share bar, and a table of raw amounts and computed shares.](examples/stack/cumulative.png)
