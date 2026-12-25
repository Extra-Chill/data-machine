# Songkick Handler

The Songkick handler (`inc/Steps/EventImport/Handlers/Songkick/`, slug `songkick`) imports upcoming events from Songkick's public listing pages. It adds independent-venue and artist-tour coverage alongside Ticketmaster and Dice. New flows stay manual. Don't schedule them until the scale SLO gate passes.

## Integration decision (Extra-Chill/data-machine#3831)

**Go, partially: metro-area calendars work, but artist and venue calendars are limited by Songkick's CDN.**

Evidence collected on 2026-12-01 from a server network, in the order of preference the owner set:

1. **Official API.** `https://api.songkick.com/api/3.0/artists/{id}/calendar.json` answers `401 {"resultsPage":{"status":"error","error":{"message":"Invalid or missing apikey"}}}`. Songkick doesn't issue API keys to new applicants, so the handler doesn't depend on one.
2. **Frontend JSON/XHR.** The listing pages are server-rendered Rails pages and load no JSON calendar endpoint. `/artists/{id}/calendar.json` and `.ics` variants return `406`.
3. **Embedded data in public HTML.** Each listing row embeds a schema.org `MusicEvent` JSON-LD block. Those blocks hold the canonical concert URL, performers, venue name, street address, locality, region, postcode, country, geo coordinates, venue-local `startDate`, `endDate` and `eventStatus`. The handler uses this surface. A live parse of London page 1, London page 2 and New York page 1 mapped 150 of 150 events, with timezones resolved to `Europe/London` and `America/New_York`.
4. **Headless render.** The codebase has no browser-rendering primitive, and one wouldn't help (see below).

### Blocking mechanism

Songkick sits behind Fastly. Responses served **from the edge cache** (`x-cache: HIT`, `cache-control: public, s-maxage=21600`) return `200` for any client, even with a `curl/8` user agent. Requests that **miss the cache** get an empty `406` (`content-length: 0`, `cache-control: no-store`, `x-cache: MISS`). This happened even with a full Chrome header set (User-Agent, Accept, Accept-Language, Referer, `Sec-Fetch-*`, `sec-ch-ua*`) and a cookie jar. So the filter runs before the origin and judges the client itself (network reputation or TLS fingerprint), not its headers. It isn't a CAPTCHA or JS challenge, so a headless render wouldn't get past it without fingerprint spoofing or proxy rotation, which are out of scope.

What this meant in practice from our network:

| URL | Result |
|-----|--------|
| `/metro-areas/24426-uk-london` (pages 1–3) | 200, cache HIT, 50 events per page |
| `/metro-areas/7644-us-new-york-nyc` | 200, cache HIT |
| `/metro-areas/24426-uk-london?page=10`, `?page=40` | 406, cache MISS |
| `/metro-areas/7644-us-new-york-nyc?page=1` | 406 (`?page=1` is a different cache key from the bare URL) |
| `/artists/{id}-{slug}`, `/artists/{id}-{slug}/calendar` | 406 |
| `/venues/{id}-{slug}`, `/venues/{id}-{slug}/calendar` | 406 |
| `/concerts/{id}-{slug}`, `/festivals/...`, `/search`, `/sitemap.xml`, `/robots.txt` | 406 |

The handler accepts artist and venue calendar URLs because they use the same JSON-LD and pagination markup, and production egress may be treated differently. From the network we tested, expect them to record `cdn_bot_filter_406_empty_body` until the edge has them cached. The near pages of busy metro areas are the reliable surface. Those are also the dates readers care about most.

## Configuration

- **Songkick Listing URL** (`source_url`, required): A metro-area, artist or venue URL. Locale prefixes, queries and fragments are removed. Artist and venue URLs are rewritten to their `/calendar` view.
- **Max Events Per Run** (`max_items`): New events sent downstream per run, nearest dates first. Default 50.
- **Max Pages Per Run** (`max_pages`): Default 5, hard cap `Songkick::MAX_PAGES` (20). About 50 events per page.
- **Delay Between Pages** (`request_delay_ms`): Default 2000 ms, minimum 1000 ms.
- **Horizon (days)** (`horizon_days`): Ignore events further out. Pagination stops at the first page with nothing inside the horizon.
- **Include / Exclude Keywords** (`search`, `exclude_keywords`): Matched against the title and lineup.

No credentials are needed.

## Fetching and politeness

- Page 1 is fetched from the bare listing URL, which is the cached variant. Later pages use `?page=N`. Pagination follows Songkick's `rel="next"` / `next_page` link and stops on the last page, an empty page, the horizon or the page cap.
- Requests send a desktop-browser User-Agent, `Accept`, `Accept-Language` and a `Referer` (the Songkick home page, then the previous page).
- **403, 406 and 503** stop the run, keep the events from earlier pages and set a 30-minute backoff on that listing.
- **429** stops the run and sets a backoff for every Songkick flow (host-wide). It honours `Retry-After` between 60 seconds and 1 day, and defaults to 1 hour.
- While a backoff is active, the handler makes no request and returns `songkick_backoff`. A block on page 1 returns `songkick_blocked`.
- Each run records a `songkick` entry on the fetch step result through `RunMetrics::recordStepResult()`. It includes `pages_fetched`, `raw_events`, `unmappable_events`, `duplicate_events`, `past_events`, `beyond_horizon`, `stop_reason` (`last_page`, `page_cap`, `horizon`, `empty_page`, `blocked` or `http_error`), `blocked`, `block_status` and `block_reason` (for example `cdn_bot_filter_406_empty_body via cache-iad-…`).

## Data mapping

- **Identity:** `source_item_id` is the Songkick event ID: the `/concerts/{id}` ID, or for festival instances the `/id/{id}` ID. It's resolved through `EventSourceIdentity`, so renames and time changes keep the same `item_identifier` and update the same post. Already-processed and claimed items are filtered by the standard `FetchHandler` processed-item and claim flow.
- **Title:** Songkick's ` @ {venue}` suffix is stripped so the content identity matches the same show from Ticketmaster or Dice for cross-source dedupe. Whitespace is collapsed.
- **Source URL:** The canonical `https://www.songkick.com/...` URL with `utm_*` tracking and locale prefixes removed. `ticketUrl` is left empty because Songkick isn't the ticket vendor.
- **Performers:** `performer[]` becomes `performers`, ordered by billing with the top-billed name first.
- **Venue:** Name, street, locality, region, postcode, ISO country (`UK` becomes `GB`), website (`sameAs`, except Songkick's own URLs) and coordinates. Missing, non-numeric, out-of-range or `0,0` coordinates are dropped instead of stored. Events without a venue name (online-only or malformed) are counted as `unmappable_events` and skipped.
- **Time:** Songkick emits venue-local wall-clock times. The venue's IANA timezone is resolved offline with `VenueTimezoneResolver::resolveOffline()` from coordinates, country and region. `endDate` is only set for multi-day events.
- **Status:** `EventCancelled`, `EventPostponed` and `EventRescheduled` are passed through as `eventStatus`, so the upsert updates existing posts and never creates a cancelled one.
- **Past events:** Events whose last day is before today are skipped. Ongoing multi-day festivals are kept.

## Testing

```bash
wp data-machine-events test-songkick --url=https://www.songkick.com/metro-areas/24426-uk-london
wp data-machine-events test-songkick --url=https://www.songkick.com/artists/12345-artist --page=2 --limit=10
```

The `data-machine-events/test-songkick` ability (and CLI command) fetches one listing page. It reports `ok`, `warning`, `blocked` (with `block_reason`) or `error`, along with the mapped events.

Fixture tests are in `tests/Unit/SongkickHandlerTest.php` with fixtures in `tests/Fixtures/songkick/`. They cover pagination and politeness, the page cap and horizon, duplicates across pages, processed-item dedupe, updates to the same post, cancellations, malformed geography, cross-source title identity, block backoff and `Retry-After`.
