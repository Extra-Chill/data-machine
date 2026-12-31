# Data Machine Business

Business and enterprise integrations for [Data Machine](https://github.com/Extra-Chill/data-machine).

Data Machine Business connects WordPress automation, agents, and pipelines to analytics, search intelligence, productivity, messaging, email marketing, affiliate commerce, and media-maintenance services. Features are exposed through the WordPress Abilities API, Data Machine AI tools, pipeline handlers, REST endpoints, and WP-CLI as appropriate for each integration.

## Requirements

- WordPress 6.9+
- PHP 8.2+
- Data Machine core plugin, installed and active

## Installation

1. Install and activate Data Machine.
2. Install and activate Data Machine Business.
3. Configure only the integrations you intend to use in Data Machine settings.
4. Connect OAuth providers or add service credentials as described below.

## Feature Overview

| Integration | What it provides | Primary surfaces |
|---|---|---|
| Google Analytics 4 | Page, acquisition, audience, engagement, realtime, comparison, and cross-site journey reports | Ability, AI tool, WP-CLI |
| Google Search Console | Search analytics, URL inspection, sitemap management, and ranked SEO opportunities | Abilities, AI tool, REST, WP-CLI |
| Bing Webmaster Tools | Query, traffic, page, and crawl analytics | Ability, AI tool, WP-CLI |
| PageSpeed Insights | Lighthouse audits, Core Web Vitals, and optimization opportunities | Ability, AI tool, REST, WP-CLI |
| Google Search | Google Programmable Search results for agents and pipelines | AI tool |
| Google Sheets | Read worksheets and append structured rows | Abilities, fetch/publish handlers |
| Google Drive | List folders, export native Google files, download binaries, and feed files into pipelines | Abilities, fetch handler |
| Slack | Fetch channel messages and publish messages or thread replies | Abilities, fetch/publish handlers |
| Discord | Fetch channel messages and publish text or embeds | Abilities, fetch/publish handlers |
| GitHub | Fetch repository files, deduplicated by blob SHA, with removal tracking | Fetch handler (`github`) |
| Amazon Associates | Search products and generate Creators API affiliate links | AI tool |
| Sendy | Subscribe users, create or update campaigns, and read email-funnel metrics | Abilities |
| Mediavine | Fetch page, aggregate, device, country, normalized-source, and ad-unit publisher revenue reports | Ability, WP-CLI |
| [QuickBooks Online](docs/quickbooks.md) | Bookkeeping reads, reports, and human-approved entries with separate company grants | Ability |
| [Microsoft 365](docs/microsoft.md) | Outlook mail through the existing email abilities, plus read-only calendar and availability | OAuth + Abilities |
| [Gmail and Google Calendar](docs/google-mail-calendar.md) | Gmail through the existing email abilities, plus read-only calendar and availability | OAuth + Abilities |
| [Stripe](docs/stripe.md) | Read-only subscriptions, MRR, renewals, past-due invoices/subscriptions, charges, and payouts | Ability, WP-CLI |
| [Stripe Payment Links](docs/stripe-payment-links.md) | One-time or recurring Payment Links, created only after human approval and capped by hard limits | Ability, WP-CLI |
| Content analytics | Category-level engagement audits, editorial triage flags, and GSC opportunity ranking | Abilities |
| Media hygiene | Detect and safely remove orphan files and unreferenced attachments | Ability, WP-CLI |
| Cloudflare Turnstile | List and inspect Turnstile widgets; add/remove allowed hostnames with a dry-run-by-default, read-modify-write update | Abilities, WP-CLI |
| Hetzner Cloud | Read-only servers, backup freshness (stale/disabled detection), volumes, and server metrics; backup status feeds system health and the wake briefing | Abilities, WP-CLI |
| Agent context | Generate concise intent-based `AGENTS.md` routing for business integrations | Data Machine memory composition |

## Abilities

The plugin registers the following WordPress abilities. Management-oriented abilities use Data Machine's management permission gate unless noted otherwise.

### Analytics And Search

| Ability | Purpose |
|---|---|
| `datamachine/google-analytics` | Run GA4 reports, realtime analytics, period comparisons, network-density reports, and ordered cross-host funnel reports |
| `datamachine/google-search-console` | Query search performance, inspect URLs, and list, inspect, or submit sitemaps |
| `datamachine/gsc-opportunity` | Rank snippet/CTR gaps, page-two demand, and SERP-captured queries using GSC data |
| `datamachine/bing-webmaster` | Query Bing search, traffic, page, and crawl statistics |
| `datamachine/pagespeed` | Run full, performance-focused, or opportunity-focused PageSpeed audits |
| `datamachine/mediavine-reports` | Fetch page reports, aggregate summaries, multi-period backfills, and bounded device/country/source/ad-unit reports with source provenance |
| `datamachine/stripe-reports` | Bounded read-only Stripe billing and revenue reports with restricted-key authentication and source provenance |
| `datamachine/impact-reports` | Read-only Impact (impact.com) affiliate commissions aggregated by UTC day and campaign; opt-in ingest into the revenue ledger |
| `datamachine/revenue-ingest` | The only write path into the generic revenue ledger. It idempotently replaces rows by source/account/kind/window and supports dry_run |
| `datamachine/revenue-query` | Ledger totals by source/kind/currency, never converted, with coverage and gaps derived from stored periods |
| `datamachine/stripe-stage-payment-link` | Stage a capped, one-time or recurring Stripe Payment Link for human approval; nothing is created in Stripe until approved |
| `datamachine/content-performance` | Rank posts within a category by GA4 engagement while accounting for traffic and sample size |
| `datamachine/content-flags` | Produce an outcome-based editorial triage screen with confidence and query-intent caveats |

### Google Workspace

| Ability | Purpose |
|---|---|
| `datamachine/fetch-googlesheets` | Fetch raw values from a spreadsheet worksheet |
| `datamachine/publish-googlesheets` | Append rows to a spreadsheet worksheet |
| `datamachine/fetch-googledrive` | Fetch a folder for pipeline use, export native files, and optionally materialize binaries in a flow-scoped directory |
| `datamachine/list-googledrive-files` | Recursively or non-recursively list Drive file metadata with optional MIME and modification filters |
| `datamachine/read-googledrive-doc` | Export Docs, Sheets, or Slides as Markdown, text, or CSV |
| `datamachine/download-googledrive` | Download a non-Google binary file into the WordPress uploads tree or another allowed destination |

### Messaging And Email

| Ability | Purpose |
|---|---|
| `datamachine/post-message-slack` | Post Slack text or Block Kit content, including thread replies and link-unfurl controls |
| `datamachine/fetch-messages-slack` | Fetch and filter Slack channel history |
| `datamachine/post-message-discord` | Post a Discord message or embed |
| `datamachine/fetch-messages-discord` | Fetch Discord channel history with before/after pagination |
| `datamachine/sendy-subscribe` | Subscribe an email address to a Sendy list; intentionally supports public callers |
| `datamachine/sendy-push-campaign` | Create or update a Sendy campaign |
| `datamachine/sendy-send-campaign` | Send or schedule a new campaign to lists or segments |
| `datamachine/sendy-list-campaigns` | List Sendy campaigns with status and engagement summaries |
| `datamachine/sendy-get-campaign` | Get one Sendy campaign |
| `datamachine/sendy-delete-campaign` | Delete a draft Sendy campaign |
| `datamachine/sendy-metrics` | Read subscriber, campaign, or combined funnel metrics from Sendy |

### WordPress Operations

| Ability | Purpose |
|---|---|
| `datamachine/media-hygiene` | Diagnose, list, preview deletion, or delete orphan files and unused attachments |

### Cloudflare

| Ability | Purpose |
|---|---|
| `datamachine/cloudflare-turnstile-list-widgets` | List every Turnstile widget on the configured account |
| `datamachine/cloudflare-turnstile-get-widget` | Get one Turnstile widget by sitekey |
| `datamachine/cloudflare-turnstile-update-widget-domains` | Add/remove hostnames from a widget's allowed domains via read-modify-write; dry-run by default |

### Hetzner Cloud

Read-only. See [docs/hetzner.md](docs/hetzner.md) for setup (read-only project token in the `datamachine_hetzner_config` network option).

| Ability | Purpose |
|---|---|
| `datamachine/hetzner-list-servers` | List servers (status, type, location, backup window, protection), or get one by ID |
| `datamachine/hetzner-backup-status` | Per-server last backup time, age, stale flag (> 26h, filterable), count, and backups-disabled detection |
| `datamachine/hetzner-list-volumes` | List volumes (size, server attachment, location) |
| `datamachine/hetzner-server-metrics` | CPU / disk / network metrics for a time window with per-series summaries |

## AI Tools

Data Machine Business contributes these tools to Data Machine chat and pipeline AI contexts:

| Tool | Purpose |
|---|---|
| `google_search` | Search Google Programmable Search, optionally restricted to a domain |
| `google_analytics` | Run GA4 analytics actions |
| `google_search_console` | Run Search Console analytics and inspection actions |
| `bing_webmaster` | Query Bing Webmaster Tools |
| `pagespeed` | Run PageSpeed Insights audits |
| `amazon_affiliate_link` | Search Amazon products and return an affiliate URL, title, thumbnail, and ASIN |

## Pipeline Handlers

The plugin adds these handlers to Data Machine's flow builder:

| Handler | Step type | Behavior |
|---|---|---|
| `googlesheets_fetch` | Fetch | Read a worksheet by row, by column, or as a complete spreadsheet |
| `googlesheets_publish` | Publish | Append mapped pipeline data to spreadsheet columns |
| `google_drive_fetch` | Fetch | Emit one unprocessed Drive file at a time, exporting native files and streaming binaries |
| `slack_fetch` | Fetch | Read channel history with count and timestamp filters and per-message deduplication |
| `slack_publish` | Publish | Send messages, append source URLs, reply in threads, and control link unfurling |
| `discord_fetch` | Fetch | Read channel history with message-ID pagination and per-message deduplication |
| `discord_publish` | Publish | Send plain messages or embeds and optionally append source URLs |

## WP-CLI

Every business-owned command uses a positional action. Run `wp help <command>` for the complete option reference.

### Google Analytics

```bash
wp datamachine analytics ga <action>
```

Actions:

- `page_stats`
- `traffic_sources`
- `date_stats`
- `realtime`
- `top_events`
- `user_demographics`
- `landing_pages`
- `landing_page_acquisition`
- `page_acquisition`
- `page_audience`
- `engagement`
- `new_vs_returning`
- `network_density`
- `path_sequence`
- `aggregate_report`

Common options include `--start-date`, `--end-date`, `--limit`, `--page-filter`, `--hostname`, `--sort-by`, `--order`, `--compare`, and `--format`. `aggregate_report` accepts bounded JSON flags: `--date-range`, `--comparison-date-range`, `--dimensions`, `--metrics`, `--filters`, and `--order-by`.

```bash
wp datamachine analytics ga page_stats --hostname=example.com --compare
wp datamachine analytics ga landing_page_acquisition --hostname=example.com
wp datamachine analytics ga page_acquisition --page-filter=/blog/
wp datamachine analytics ga path_sequence --format=json
```

### Google Search Console

```bash
wp datamachine analytics gsc <action>
```

Actions:

- `query_stats`
- `page_stats`
- `query_page_stats`
- `date_stats`
- `inspect_url`
- `list_sitemaps`
- `get_sitemap`
- `submit_sitemap`

```bash
wp datamachine analytics gsc query_stats --limit=50
wp datamachine analytics gsc inspect_url --inspect-url=https://example.com/page/
wp datamachine analytics gsc submit_sitemap --sitemap-url=https://example.com/sitemap.xml
```

### Bing Webmaster Tools

```bash
wp datamachine analytics bing <action>
```

Actions: `query_stats`, `traffic_stats`, `page_stats`, and `crawl_stats`.

```bash
wp datamachine analytics bing traffic_stats --days=30
```

### Mediavine

```bash
wp datamachine analytics mediavine <action>
```

Actions: `devices`, `countries`, `sources`, and `ad_units`.

Common options are `--site-id`, `--start-date`, `--end-date`, `--period`, and `--format=table|json|csv`. JSON preserves the complete typed ability response, including provenance. Table and CSV output use stable action-specific columns.

```bash
wp datamachine analytics mediavine devices
wp datamachine analytics mediavine countries --start-date=2026-07-01 --end-date=2026-07-07
wp datamachine analytics mediavine sources --format=json
wp datamachine analytics mediavine ad_units --format=csv
```

See [Mediavine Reports](docs/mediavine.md) for exact report grains, fields, and attribution caveats.

### PageSpeed Insights

```bash
wp datamachine analytics pagespeed <action>
```

Actions: `analyze`, `performance`, and `opportunities`.

```bash
wp datamachine analytics pagespeed analyze --page-url=https://example.com --strategy=mobile
wp datamachine analytics pagespeed opportunities --page-url=https://example.com --format=json
```

### Media Hygiene

```bash
wp datamachine media <action>
```

Actions:

- `diagnose` - summarize all detected dead weight
- `orphan-files` - list files with no attachment record
- `unused` - list attachments with no detected content reference
- `delete-orphans` - preview or delete orphan files
- `delete-unused` - preview or delete unused attachments

Delete actions are dry runs unless `--apply` is provided. Use `--all-sites` to scan an entire multisite network.

```bash
wp datamachine media diagnose --all-sites
wp datamachine media delete-unused --limit=50
wp datamachine media delete-unused --limit=50 --apply
```

### Cloudflare Turnstile

```bash
wp datamachine cloudflare turnstile list-widgets
wp datamachine cloudflare turnstile get-widget <sitekey>
wp datamachine cloudflare turnstile update-domains <sitekey> --add=<hostnames> --remove=<hostnames> --apply
```

### Hetzner Cloud

```bash
wp datamachine hetzner list-servers [<server_id>]
wp datamachine hetzner backup-status [<server_id>] [--stale-hours=<hours>]
wp datamachine hetzner list-volumes
wp datamachine hetzner server-metrics <server_id> [--type=cpu,disk,network] [--hours=<n>]
```

`update-domains` is a dry run unless `--apply` is provided. `--add` and `--remove` accept comma-separated hostnames. See [Cloudflare Turnstile](docs/cloudflare-turnstile.md).

```bash
wp datamachine cloudflare turnstile update-domains 0x4AAAAAAAExampleSiteKey --add=example.net --apply
```

## REST

The plugin registers no `datamachine/v1` REST controllers. Analytics integrations (PageSpeed, Search Console, Google Analytics, Bing Webmaster) are abilities consumed by AI tools and the `wp datamachine analytics <provider>` CLI commands; they are not exposed over REST.

## Agent Context

Data Machine Business registers its own section with Data Machine's composable `AGENTS.md` memory system. The section provides stable intent-based routes while delegating mutable actions and options to the live WP-CLI help contract.

## Configuration

### Unified Google OAuth: Sheets And Drive

Google Sheets and Google Drive share one `google` OAuth provider. Enable the Google Sheets API and Google Drive API in the same Google Cloud project, create OAuth 2.0 web credentials, and configure the client ID and secret in Data Machine settings.

The provider requests the Sheets scope plus the read-only Drive scopes required by the Drive handlers. Tokens created before Drive support was enabled must be disconnected and reconnected so Google can grant the additional scopes.

### Google Analytics 4

1. Enable the Google Analytics Data API in Google Cloud.
2. Create a service account and JSON key.
3. Grant the service account access to the GA4 property.
4. Configure the service account JSON and numeric property ID in Data Machine settings.

The integration supports both the stable Data API and the alpha funnel-report API used by `path_sequence`. See [Google Analytics](docs/google-analytics.md) for details.

### Google Search Console

1. Enable the Search Console API and URL Inspection API.
2. Create a service account and JSON key.
3. Add the service account email to the Search Console property.
4. Configure the JSON key and property URL in Data Machine settings.

Search analytics accepts both URL-prefix and `sc-domain:` properties. See [Google Search Console](docs/ai-tools/google-search-console.md).

### Google Search

Enable the Custom Search JSON API, create an API key, and create a Programmable Search Engine. Save the API key and Search Engine ID in the `google_search` tool settings.

### PageSpeed Insights

PageSpeed works without credentials but may be rate-limited. An optional Google API key can be added to the `pagespeed` tool settings for higher quotas.

### Slack

Create a Slack app with a bot token and grant the scopes needed by your flows:

- `chat:write` for publishing
- `channels:history` for public-channel history
- `groups:history` for private-channel history
- `channels:read` and `groups:read` when channel listing is needed

Add the bot to each channel it should access, then configure its `xoxb-...` token in Data Machine settings.

### GitHub

A token is optional for public repositories. For private repositories, add a fine-grained token with read access to contents in the GitHub auth settings. See [docs/github.md](docs/github.md).

### Discord

Create a Discord application and bot, grant it Send Messages and Read Message History in the target channels, and configure the bot token in Data Machine settings.

### Bing Webmaster Tools

Configure the Bing Webmaster API key and site URL in Data Machine settings. Existing values stored under the original Data Machine option are adopted automatically. See [Bing Webmaster Tools](docs/bing-webmaster.md).

### PageSpeed Insights

Audits run without credentials at the public quota. To use a higher quota, store a Google PageSpeed Insights API key as `api_key` in the `datamachine_pagespeed_config` network option.

### Amazon Associates

Join Amazon Associates, create Amazon Creators API credentials, and configure the credential ID, credential secret, partner tag, and marketplace in the `amazon_affiliate_link` tool settings. See [Amazon Affiliate Link](docs/amazon-affiliate-link.md).

### Sendy

`datamachine/sendy-send-campaign` sends a **new** campaign; it cannot send an existing draft. It accepts the push content/sender fields, optional `title`, target ID arrays and scheduling fields. It uses the same configuration and management permission as push, is destructive/non-idempotent, and is not exposed in REST. See [Sendy sending and scheduling](docs/sendy.md) for the contract.

Campaign abilities resolve credentials from the DMB-owned `datamachine_sendy_config` network option. Configure `api_key` and `sendy_url` for campaign create/update, plus a `db` array containing `host`, `user`, `pass`, `name`, and optional `port` for list/get/delete. List and get need read access; delete also needs permission to delete draft rows. Credentials are never accepted or returned by the campaign abilities; consumers supply only campaign content, sender identity, IDs, and filters. Consumer-specific list and brand IDs remain consumer policy.

`datamachine_sendy_config` is the single source of truth for Sendy credentials. Every Sendy ability, including `sendy-subscribe` and `sendy-metrics`, resolves it internally; no ability accepts a `config` input, and a supplied one is ignored. Like the other DMB integrations, the connection is set with the network option, e.g. `wp site option patch insert datamachine_sendy_config api_key <key>`.

The older subscribe and metrics abilities retain their config input for existing public subscription and analytics consumers. Their migration to integration-owned configuration is separate from the credential-free campaign surface.

### Mediavine

Store the publisher account email and password in the `datamachine_mediavine_config` option. Reports use the publisher GraphQL API and cache a short-lived access token. Keep fetches low-frequency, such as monthly imports and one-time backfills.

Mediavine page reports expose paths but not hostnames. Results therefore include explicit provenance and report `host_attribution.available=false`; multisite consumers must resolve path ownership without guessing a host.

Dimensional reports are source-native Mediavine aggregates. In particular, `sources.source` is Mediavine's normalized acquisition bucket rather than a raw referrer or GA4 source/medium, countries stop at country grain, and ad-unit output explicitly distinguishes parent rows from child rows broken down by `deviceType`. See [Mediavine Reports](docs/mediavine.md).

### Cloudflare Turnstile

Create an API token scoped to **Account -> Turnstile -> Edit** and store it, plus the account ID, in the `datamachine_cloudflare_config` network option. Reads work immediately; the domain-update ability writes only when called with `apply=true` (CLI: `--apply`) and is scoped no wider than Turnstile widget configuration. See [Cloudflare Turnstile](docs/cloudflare-turnstile.md).

## Content Analytics Notes

`datamachine/content-performance` and `datamachine/content-flags` compare posts only within a category and require GA4 engagement data. A hostname must be supplied as the `hostname` input.

The flags ability is a triage screen, not a quality score. It flags strong-demand pages with dwell far below their category median, reports sample confidence, and treats structural observations only as advisory notes. Query intent and editorial judgment remain outside the metric.

`datamachine/gsc-opportunity` builds on the Search Console ability to identify recoverable CTR gaps, ranking opportunities, and likely SERP-captured queries. It reuses the configured Search Console authentication and does not own a separate transport.

## Media Safety

Media-hygiene scan actions are read-only. Delete actions enforce a bounded batch limit and return a preview unless explicitly called with `apply=true` or `--apply`. Review previews before deleting media, especially on multisite installations.

## Compatibility

Several integrations were moved from Data Machine core into this plugin. Existing Google Analytics, Search Console, PageSpeed, Bing, Google Search, and Amazon settings continue to use their established option keys so activation does not require credential migration.

## License

GPL v2 or later

## Author

Chris Huber - [chubes.net](https://chubes.net)
