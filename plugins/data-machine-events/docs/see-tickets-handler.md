# See Tickets Handler (UK/EU)

Handler slug: `see_tickets` — `inc/Steps/EventImport/Handlers/SeeTickets/`

Imports public See Tickets listings for London, the rest of the UK, and See
Tickets' EU markets, so flows pick up small venues that only sell through
See Tickets.

## Source contract

- **Surface:** public seetickets.com listing pages (venue, promoter, tour, and
  location-search pages), including regional paths (`/nl/`, `/fr/`, `/es/`,
  `/be/`, `/de/`, `/it/`).
- **Payload:** the schema.org `Event`/`MusicEvent` JSON-LD those pages embed
  (single node, list, `@graph`, or `ItemList` with `ListItem.item`). Rendered
  HTML is not scraped.
- **Credentials:** none. See Tickets has no open partner API. Its affiliate
  product feeds (via Awin) need a separate affiliate agreement and are not
  used.
- **Allowed hosts:** `https://www.seetickets.com` and `https://seetickets.com`
  only. Other hosts are dropped at settings save and at fetch time.
  `seetickets.us` (now Eventim US) is out of scope. US venue widgets are
  handled by the Universal Web Scraper's embedded-calendar selectors.

## Settings

| Field | Notes |
|-------|-------|
| `listing_urls` | One URL per line, up to 25 per flow. Duplicates are dropped. |
| `country` | Optional venue-country filter (name or ISO code). |
| `timezone` | Optional IANA override. By default the zone comes from the venue country. |
| `max_items` | Default 100. Nearest dates fill the fan-out first. |
| `horizon_days` | 0 means no limit. Date-sorted listings stop paging once a whole page is past the horizon. |
| `search`, `exclude_keywords` | Same keyword filters as the other handlers. |

Flows run on a schedule. Pilot flows are provisioned through the declarative
bundle and activated separately.

## Pagination and windowing

Page 1 is the configured URL. Later pages use `?page=N` while the page links
to the next page (`rel="next"` or an `href` containing `page=N`). Paging
stops at a page with no new events, at the horizon, or at the
`MAX_PAGES` (20) cap, which logs a warning. Events are deduped by See Tickets
event ID across pages and listing URLs.

## Rate limits and blocking

See Tickets puts an anti-bot interstitial ("Unusual Traffic Detected") in
front of its pages. Datacenter IPs commonly get it, with HTTP 403. The
handler never tries to get around it:

- It sends ordinary browser headers (`browser_mode`) and waits
  `REQUEST_DELAY_SECONDS` (3s) between requests in a run. You can change the
  delay with the `data_machine_events_see_tickets_request_delay` filter.
- A block is HTTP 403, 429, or 503, or a body that is the interstitial,
  including when it comes back with a 200. On a block the handler stops the
  whole run and starts a shared cool-down. The cool-down is stored in the
  `data_machine_events_see_tickets_backoff` option. It starts at 1 hour,
  doubles on each consecutive block, and is capped at 24 hours. A longer
  `Retry-After` overrides it. Every See Tickets flow skips its run until the
  cool-down expires. A run with no block clears the strikes.

## Normalization

- **Identity:** `source_item_id` is the numeric See Tickets event ID from
  `/event/{slug}/{venue}/{id}`, so title and time edits update the same item.
  Cross-source dedupe with Ticketmaster, Dice, and direct venue events uses the
  shared title, date, and venue identity in `EventSourceIdentity` and upsert.
- **Ticket URL:** the canonical event URL (scheme, host, and path).
  Affiliate and tracking query strings are stripped.
- **Dates:** values with an offset or `Z` are converted to venue-local time.
  Naive values are treated as venue-local already.
- **Country and timezone:** ISO codes and names map to display names
  (`GB` → `United Kingdom`) and a market zone (`Europe/London`,
  `Europe/Amsterdam`, …). If `addressCountry` is missing, the market comes
  from the regional path of the listing URL, and UK is the default.
- **Status:** `EventCancelled`, `EventPostponed`, and `EventRescheduled` pass
  through as `eventStatus`, so upsert can handle cancellations and updates.
- **Price:** the min and max of `price`, `lowPrice`, and `highPrice` across
  the offers, using the offer currency. If there is none, the default is GBP
  for the UK and EUR elsewhere.

## Tests

`tests/Unit/SeeTicketsHandlerTest.php` uses the fixtures in
`tests/Fixtures/see-tickets/`. One of them is the real interstitial that See
Tickets served, with the IP and reference scrubbed.
