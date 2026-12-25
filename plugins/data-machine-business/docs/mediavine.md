# Mediavine Reports

Data Machine Business exposes bounded, read-only publisher reports through the `datamachine/mediavine-reports` ability. It calls Mediavine's source GraphQL operations directly and does not join responses to GA4 or model revenue attribution. Responses are not persisted unless `store: true` is passed for the `pages` or `backfill` actions. In that case, page rows (kind `ad_revenue`, `url` = page slug, other report fields in `metrics`) go through `datamachine/revenue-ingest` into the generic revenue ledger. `dry_run: true` previews the write. Currency defaults to USD unless the config sets `currency`.

## Page breakdowns and revenue totals

`pages` and each `backfill` period fetch numbered batches until the number of distinct page paths matches Mediavine's `totalCount`. If completeness cannot be verified, `pages` returns an error and `backfill` records an error for that period without returning or storing its partial rows. Other complete backfill periods can still succeed.

A complete page report is still a URL breakdown, not a site total. The revenue query excludes Mediavine `ad_revenue` rows with a URL (including legacy imports) from both grouped and currency totals. They remain available through `wp datamachine analytics revenue query --source=mediavine --format=json --rows`. Revenue coverage reports `page_breakdown` separately from `totals`: complete breakdown coverage does not imply site-total coverage. Use the `summary` action for whole-site earnings; page storage does not ingest a site total.

## Report Matrix

| Ability action | GraphQL operation | Input type | Public grain | WP-CLI |
|---|---|---|---|---|
| `pages` | `pagesSummary` | `GetPagesSummaryInput!` | URL path | Ability only |
| `summary` | `metricsSummary` | `GetMetricsSummaryInput!` | Site total | Ability only |
| `backfill` | `pagesSummary` | `GetPagesSummaryInput!` | URL path across requested periods | Ability only |
| `devices` | `devicesMetricsSummary` | `GetDevicesMetricsSummaryInput!` | Device label | `wp datamachine analytics mediavine devices` |
| `countries` | `countriesReport` | `GetCountriesReportInput!` | Country | `wp datamachine analytics mediavine countries` |
| `sources` | `sourceReports` | `GetSourceReportsInput!` | Mediavine normalized source | `wp datamachine analytics mediavine sources` |
| `ad_units` | `adunitsMetrics` | `GetAdunitsMetricsInput!` | Parent ad unit or child ad unit x device | `wp datamachine analytics mediavine ad_units` |

The dimensional CLI accepts `--site-id`, `--start-date`, `--end-date`, `--period`, and `--format=table|json|csv`. JSON emits the complete ability envelope. Table and CSV emit stable action-specific row columns.

## Recurring Page Revenue Refresh

On the network main site, Data Machine schedules `mediavine_revenue_refresh` when `datamachine_mediavine_config` contains `email`, `password`, and `site_id`. The daily run refreshes the current UTC month through yesterday (skipping the first day of the month); the run on the 3rd refreshes the entire previous UTC month. To refresh both windows on demand, use `wp datamachine system run mediavine_revenue_refresh` (add `--dry-run` to preview).

Each run replaces the existing Mediavine page rows for the same account and reporting window, so re-running it does not add duplicates. Page reports request up to 1,000 rows per page and only replace a ledger window after all pages reconcile with Mediavine's reported count. Repeated paths, inconsistent counts, or failed page requests stop writes for the affected window. These are per-URL breakdowns, not site revenue totals.

## Dimensional Fields

`devices` preserves `label`, pageview/session counts and RPM, revenue, monetizable counts, and monetizable RPM.

`countries` preserves `country`, pageview/session counts and percentages, net/page revenue, impressions, paid impressions, CPM, fill rate, viewability, pageview/session RPM, monetizable counts and percentages, and monetizable RPM.
Mediavine returns country `netRevenue` in 1/10,000 dollar units; the ability normalizes it to dollars so it matches the source report's public `netRevenue` semantics.

`sources` preserves `source`, revenue/net revenue, pageviews, sessions, impressions, pageview/session RPM, monetizable counts/RPM, and impression-per-pageview/session metrics. `source` is Mediavine's normalized acquisition bucket. It is not a raw referrer URL/domain and is not GA4 source/medium.

`ad_units` flattens the two source collections without losing their meaning:

- Parent rows have `grain=parent` and `deviceType=null`.
- Child rows have `grain=child` and preserve `deviceType`.
- Both retain ad-unit name, revenue, paid impressions, viewability, fill rate, session/pageview RPM, monetizable session/pageview RPM, and CPM.

Unknown string literals from Mediavine are preserved. An absent dimension remains JSON `null`, which is distinct from a literal `Unknown` bucket.

## Integrity Diagnostics

Dimensional results include an additive `diagnostics` block with `status`, `warning_count`, and machine-readable `warnings`. For device, country, and source rows, the ability checks only the source fields with established subset semantics:

- `monetizablePageviews <= pageviews`
- `monetizableSessions <= sessions`

Each warning identifies the zero-based row index and source dimension, the violated invariant, both observed field/value pairs, and `source_semantics=unknown_upstream`. The normalized source row remains unchanged. Zero counts, null dimensions, and literal unknown buckets are not warnings unless the counts themselves violate one of these relationships.

Mediavine's GraphQL schema exposes these ordinary and monetizable counts as separate scalar fields but does not document alternate semantics for unclassified buckets. A live `devicesMetricsSummary` report has returned an `other` bucket that violates both relationships while named device rows remain coherent. The dashboard/API evidence does not establish whether this is special unclassified-bucket behavior or an upstream defect, so anomalous rows must not support causal or economic conclusions until Mediavine explains them.

Table and CSV commands print visible warnings before their rows. JSON remains machine-readable and preserves the complete diagnostics envelope.

## Provenance

Every result includes:

- The requested and normalized Mediavine site identifiers.
- Requested dates and canonical upstream report dates.
- The ability action and GraphQL operation identity.
- The returned row count.
- `host_attribution.available=false` with a source-specific reason.

Country is the finest geography exposed here. These reports do not expose page x source/device/country/ad-unit combinations or row-level host attribution.

## Security

Publisher credentials remain in the server-side `datamachine_mediavine_config` option. Access tokens are cached transiently and are never part of ability output, CLI output, fixtures, or error payloads. The integration selects bounded report fields and does not log authenticated response bodies.
