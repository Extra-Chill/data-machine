# Resident Advisor Handler

The Resident Advisor handler (`inc/Steps/EventImport/Handlers/ResidentAdvisor/ResidentAdvisor.php`, `ResidentAdvisorSettings`) imports electronic and club events for one RA area. Its slug is `resident_advisor`, and it needs no credentials.

## Source contract

RA has no official public API, feed or partner programme. The handler calls the same GraphQL endpoint that RA's own listing pages call:

- **Endpoint:** `POST https://ra.co/graphql` with a JSON body (`query`, `variables`). No login, cookie or API key is needed.
- **Listings query:** `eventListings(filters, sort, page, pageSize)` with `filters.areas.eq = <area id>` and `filters.listingDate.gte/lte`, sorted by `listingDate` ascending. Each run must send a date window. Without one, RA returns listings from 1997 onward.
- **Area lookup:** `areas(searchTerm, limit)` resolves a name such as "London" to an area ID. The result is cached in a transient for a week.
- **HTML pages** (`https://ra.co/events/...`) sit behind DataDome. A plain request gets HTTP 403 and an `var dd={...}` / `captcha-delivery.com` challenge page, so the handler never scrapes HTML. When this handler was added (2026-12-01), the GraphQL endpoint returned 200 for both a browser User-Agent and a `DataMachine/x.y` User-Agent.

Area IDs used by Extra Chill: London `13`, New York City `8`.

## Configuration

- **RA Area** (`area`, required): A numeric area ID or an area name.
- **Country Code** (`country`): An RA country code (`UK`, `US`, ...) that picks the right area when a name matches several.
- **Max Events Per Run** (`max_items`): Defaults to 100, with the nearest dates first.
- **Horizon (days)** (`horizon_days`): The listing window from today. Defaults to 60.
- **Include / Exclude Keywords** (`search`, `exclude_keywords`).

## Rate limits and blocking

RA publishes no rate limit. The handler keeps its traffic low:

- It pauses 1 second between requests (`REQUEST_DELAY_SECONDS`).
- It requests 100 listings per page, for at most 20 pages per run (`MAX_PAGES`). If it reaches the cap, it logs `Query exceeds pagination cap`.
- On **HTTP 429**, it waits for `Retry-After` (or 5s, then 10s, capped at 30s) and retries up to twice (`RATE_LIMIT_MAX_RETRIES`).
- On **HTTP 403**, it stops at once. A response with the DataDome header or challenge body is reported as `datadome_challenge`. Any other 403 is reported as `http_403`.

When a run is blocked, the handler stops making requests. It records `source_block` (`status_code`, `reason`, `retry_after`) and a `diagnostic_reason` in the fetch step's run metrics. If the first page is blocked, the fetch returns a `resident_advisor_blocked` WP_Error whose message contains `HTTP 403` or `HTTP 429`, and the job fails instead of ending as `completed_no_items`. If a later page is blocked, the handler keeps the events from earlier pages. The handler does not solve CAPTCHAs, rotate proxies or spoof browser fingerprints. If RA puts the GraphQL endpoint behind DataDome, the run stops with `datadome_challenge`.

## Data mapping

- **Identity:** The RA event ID is `source_item_id`. Through `EventSourceIdentity`, it becomes the stable `item_identifier`. An edited event (new title, price or time) keeps the same item identity and updates the same post. An event listed on several dates (multi-day or all-weekender listings) is collapsed by event ID into one item.
- **Occurrences:** RA gives venue-local wall-clock times (`startTime` and `endTime` with no offset). They are combined with the area's `ianaTimeZone` through `DateTimeParser::parseLocal`, so occurrences carry their timezone.
- **Source URL:** `https://ra.co/events/<id>`. It is used as both `source_url` and `ticketUrl`.
- **Venue geography:** Venue name and address come from the event. City and country come from the RA area (`United States of America` is normalized to `United States`). Coordinates are kept only at three or more decimal places, because RA rounds some venues (for example `41,-74`). Points that coarse would mislead venue matching, so geocoding fills them from the address instead.
- **Lineup and price:** Artist names are joined into `artist`, and RA's free-text `cost` becomes `price`.
- **Cancellation:** RA has no cancellation field. Its `status` enum is only `PENDING`/`LIVE`. Promoters retitle cancelled events instead, so a prefix such as `CANCELLED:`, `[POSTPONED]` or `CANCELLED ` sets `eventStatus` (`EventCancelled`, `EventPostponed` or `EventRescheduled`) and is stripped from the title. Stripping the prefix lets the cancelled event resolve to the original post. A name like "Cancelled Plans Club" is left alone.

## Overlap with other sources

Many RA events are also sold through Dice or listed through Ticketmaster or the venue itself. Each source keeps its own provider ID, so duplicates across sources are collapsed by content identity (`EventIdentifierGenerator`: normalized title, timezone-aware start and venue) and by the upsert duplicate detection. An RA event and a Dice event with the same title, start time and venue produce the same event identifier.

## Testing and rollout

- Headless dry run through the core test primitive: `wp datamachine test resident_advisor --config='{"area":"13"}' --limit=5`.
- Fixture tests: `tests/Unit/ResidentAdvisorHandlerTest.php`, with a real response in `tests/Fixtures/resident-advisor/`. They cover pagination, the page cap, multi-day duplicates, processed-item reruns, updates, cancellation, duplicates across sources, 429 back-off, DataDome 403 and area resolution.
- New flows stay manual. Scheduling belongs to the rollout issue.
