# AXS Handler

The AXS handler (`inc/Steps/EventImport/Handlers/Axs/Axs.php`, `AxsSettings`) imports public AXS listings (AEG venues such as Bluebird Theater, Mission Ballroom, Brooklyn Steel, Webster Hall, Royal Albert Hall, OVO Arena Wembley) for venues that Ticketmaster and Dice don't cover. Handler slug: `axs`. It needs no account credentials.

## Decision record (Extra-Chill/data-machine#3834)

**Decision: go.** We read from the AXS events API that the axs.com frontend and AEG venue sites already use. We don't scrape axs.com pages.

Probe evidence (2026-12-01, server-side curl with a desktop Chrome User-Agent):

| Surface | Result |
| --- | --- |
| `https://www.axs.com/` and `/venues/<id>/<slug>` | HTTP 403 "AXS Access Info" page. It is a Cloudflare **managed challenge** (`window._cf_chl_opt`, `cType: 'managed'`). Passing it needs JavaScript and Turnstile. This is out of scope (no challenge solving), so HTML and headless rendering of axs.com are not used. |
| `https://www.axs.com/robots.txt` | 200. `Crawl-delay: 2`, events and venues allowed. Lists sitemaps on `www.static.discovery-prod.axs.com` (S3/CloudFront, 200). The sitemaps contain only event, venue and performer URLs, with no dates or venues for events, so they can't be used as a feed. |
| `https://api.axs.com/v1/events` without a token | 401 `OAuth2 authentication required` (the old partner API). |
| `https://api.axs.com/v1/events?access_token=<public token>` | 400 `Invalid Site ID`. With `siteId=1` it returns 200 JSON `{meta:{total,page,rows},events:[...]}`. |

The access token (`4f2be33d835e7197e245c54ff00e5fb4`) is the public token the axs.com frontend embeds in every page, including the challenge page (`api.axs.com/proxy/v2/users/country?access_token=...`). It isn't an account credential. If the API starts rejecting it (HTTP 401), the handler fetches the axs.com homepage once, reads the current token from the body (even when the homepage returns the 403 challenge), caches it for a day (`data_machine_events_axs_access_token` transient), and retries. You can also override the token with the `data_machine_events_axs_access_token` filter.

Observed API behaviour:

- `siteId=1` serves both US and UK venues (`siteId=2..10` returned nothing for the venues we tested).
- Query by `venueId=<id>` or by `lat`, `long` and `radius`. The `majorCategoryId`, `city`, `startDate`/`endDate` and `q` parameters are ignored, so the handler filters by category and date itself.
- `page` and `rows` paginate. The API sometimes returns fewer than `rows` events on a full page, so the handler stops at `meta.total`, not at the first short page.
- `ticketPriceLow` and `ticketPriceHigh` are strings and usually `"$0"`/`"£0"`. The handler treats zero as unknown, not free.
- `ticketing.statusId` values seen: 1 (Buy Tickets / Coming Soon), 2 (Cancelled), 5 (Postponed), 7 (Sold Out), plus 32 ("Go").
- The event payload is the same shape as the AEG blob feeds already parsed by `WebScraper/Extractors/AegAxsExtractor`.

AXS-wrapper venue failures such as Bluebird Theater: the venue site's widgets read the same API. The `axs.com` entry in `web-fetch-guard.php` still blocks the AI `web_fetch` tool from hitting axs.com pages, which is correct because those pages return the challenge. This handler talks to `api.axs.com` with API headers, so the guard doesn't apply to it.

## Configuration

- **AXS Venue IDs** (`venue_ids`): Comma-separated IDs or full `axs.com/venues/<id>/...` URLs. Each venue is a separate query shard. Capped at `Axs::MAX_VENUES` (25).
- **Location** (`location`) and **Radius** (`radius`): A `lat,lng` geo search, used when no venue IDs are set.
- **Include non-music events** (`include_non_music`): Off by default, so only AXS "Music" events are imported (no theatre, sports or family shows).
- **Max Events Per Run** (`max_items`): Defaults to 100, nearest dates first.
- **Horizon (days)** (`horizon_days`): Skips events past the horizon and stops paging once a whole page is past it.
- **Include Keywords** (`search`) and **Exclude Keywords** (`exclude_keywords`).

New flows stay manual. Schedule them only after the rollout SLOs pass.

## Politeness and blocking

- 100 rows per request, at most `Axs::MAX_PAGES` (20) pages per shard, and at most 25 venue shards per run.
- A 1 s pause between requests. Change it with the `data_machine_events_axs_request_delay_ms` filter.
- On HTTP 429 or 403 the run sends no more requests. Events fetched before the block are kept. The block is recorded in the step result through `RunMetrics::recordStepResult()`:
  - `diagnostic_reason`, for example `axs_rate_limited: HTTP 429`.
  - `source_block`, with `status_code`, `reason` (`rate_limited`, `forbidden` or `access_token_rejected`), `challenge` (`cloudflare_managed_challenge` when the body is a Cloudflare challenge), `retry_after`, `page` and `events_fetched`.
- An HTTP 403 starts a 24-hour cooldown per flow step on the current WordPress site. Runs without importable data end as `completed_no_items` with reason `axs_forbidden_backoff`, not a failed job. Runs during the cooldown send no AXS requests and do not repeat the warning. Source health reports `blocked` from `source_block`, which includes the next allowed attempt (`retry_at`, Unix timestamp).
- A 401 that survives the token refresh or a 429 with no data still returns `axs_source_blocked`; neither starts the 403 cooldown.
- A 403 does not prove the public API changed. Verify the configured request from the WordPress host before changing the endpoint, authentication, or headers. The AI Web Fetch guard is not a fallback for the structured API. If the host continues to receive 403s, pause the affected flows using the flow pause control and verify city coverage from the Ticketmaster Discovery and DICE handlers before resuming. Those sources do not guarantee coverage of AXS-exclusive events.

## Mapping, identity and updates

- **Identity**: The AXS `eventId` is the stable `source_item_id` and `item_identifier`, resolved through `EventSourceIdentity::resolve()`. Occurrences in `additionalDates` get `<eventId>@<local start>`. Venues carry `venueSourceIdentity` = `axs:<venueId>` for venue source aliases.
- **Dates**: `eventDateTime` is local time in `eventDateTimeZone`. It is parsed with the venue timezone. `dateOnly` and `hideEventTime` clear the start time.
- **Fields**: The title is `eventTitleText`. The lineup is the headliner plus support acts from `supportingText`. The organizer is `presentedByText`. Venue fields include address, coordinates, website, ISO country code and timezone. `ticketUrl` and `source_url` are the canonical `https://www.axs.com/events/<id>/<slug>` URL with no query string.
- **Cancellations**: Cancelled, postponed and rescheduled shows map to `eventStatus` (`EventCancelled`, `EventPostponed`, `EventRescheduled`), which `EventEngineData` passes to the upsert.
- **Updates**: Each emitted item stores a content revision in `TrackedItems` (namespace `event_import:axs:<flow_step_id>`). On later runs, a processed event whose revision changed (new time, status, price or venue) passes core dedup again through the `datamachine_should_reprocess_item` filter. It keeps the same stable identity, so the upsert updates the existing post. Unchanged processed events are skipped. Revisions are written only for items the run emits, so an item cut by `max_items` keeps its old revision. The revision input is the explicit `Axs::REVISION_FIELDS` list, whose hashed names and order are frozen. When a payload key is renamed, update only the key it reads from. `Axs::legacyRevisions()` rebuilds the older `artist` and `lineup` shape, so rows stored with it still count as unchanged.
- **Duplicates**: An event returned by two shards, such as overlapping venues, is emitted once per run. Cross-source duplicates of the same show from Ticketmaster, Dice or a venue scraper go through the existing pre-AI dedup gate and `EventIdentity` title, date and venue matching in the upsert.

## Status and testing surfaces

- Source inventory capabilities: `stable_ids`, `supports_query_shards`, page pagination, `max_pages` and `tracks_revisions`.
- `source_block` and `diagnostic_reason` appear in the job's step results. Fetch logs report the counts of raw, eligible and skipped events (by reason).
- Tests: `tests/Unit/AxsHandlerTest.php` uses a trimmed recording of real API responses (`tests/Fixtures/axs/events-page.json`). It covers mapping, pagination, the page cap, `max_items`, duplicate shards, revision updates and cancellations, 429/403 backoff, and token refresh.
