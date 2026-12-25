# Calendar REST schema

`GET /wp-json/datamachine/v1/events/calendar` returns structured JSON. No `format` parameter is needed; the old HTML envelope is no longer available. The PHP templates still render the initial block and its fallback links.

## Response (version 11)

| Field | Contract |
| --- | --- |
| `success` | `true` for successful requests. |
| `schema` | Schema identifier `calendar-data` and its version. |
| `events` | Event records, deduplicated by post ID. Each includes title, permalink, date/time, venue, organizer, source, ticket, performer, status, address, taxonomy assignments, and display styling. |
| `grouping` | `ordered_dates` (`YYYY-MM-DD`), `by_date` (date to ordered occurrence list), and `gaps` (date to number of days). Each occurrence references `post_id` and includes `display_context` and server-computed `display` values. |
| `pagination` | `current_page`, `total_pages`, `total_items`, and `page_items`. |
| `counter` | `showing_count`, `total_count`, `page_start_date`, and `page_end_date`. |
| `navigation` | `show_past`, `past_count`, `future_count`, `has_past`, and `has_future`. |
| `matched_terms` | Exact artist/venue names matching the trimmed search, ignoring case. Each entry has `taxonomy`, `term_id`, `name`, and `slug`; an empty array means no exact term matched. Use `tax_filter` with a term's taxonomy and ID to narrow a request. |
| `search` | `fallback` (boolean), `corrected_query` (string), `notice` (plain text), and `prelude` (HTML sanitized with `wp_kses_post()`). `fallback` is `true` when a zero-result search found events through a host-corrected query (`data_machine_events_search_corrected_query`, reported in `corrected_query`, otherwise empty) or the close-term fallback; `notice` is then the fallback notice, otherwise empty. `prelude` is the `data_machine_events_search_prelude` output for a non-empty search. |
| `empty_fallback` | `shown` (boolean), `count` (integer), `html` (consumer HTML sanitized with `wp_kses_post()`), and `ladder` (object or `null`). When a narrowed scope (`tonight`, `today`, `this-week`, `this-weekend`) returns zero events, the server re-runs the next wider window (tonight/today → `this-weekend` → `next-30-days`; this-week/this-weekend → `next-30-days`) with every other constraint held, and `ladder` carries `requested_scope`, `scope`, `header`, `action_label`, and that window's `events` and `grouping` in the same shapes as the top level. When no ladder applies or every window is empty, `html`/`count` come from the `data_machine_events_calendar_empty_fallback` filter. `pagination` and `counter` always describe the requested query. |

An empty result contains no events or ordered dates; the frontend renders the empty state (or `empty_fallback`: the wider window under its header with a widen button that applies `ladder.scope` as the active scope, or the consumer HTML inside the empty state) and decides whether to offer Today recovery based on the current view. The frontend renders `search.notice` above the results and `search.prelude` above the results, or inside the empty state below "No events found." when nothing matched. Each date occurrence has its own display values, so multi-day events can share one event record and still show different time labels on different days.

`events[].badges` contains `wrapper_classes` and an `items` array. Each item has `classes`, `taxonomy`, `term`, `label`, and `url` (empty when not linked). These values honor server-side badge class and exclusion filters. An empty array means no badges; the unfiltered `taxonomies` map is not a badge fallback. The frontend renders the labels as text. `button_classes` preserves the filtered More Info classes. An affiliate ticket has an empty `ticket.url` and `ticket.is_affiliate: true`; the existing gated flow uses the event ID.

`events[].source` is an attribution object for the original listing, not a ticket link. `source.url` points to the listing and `source.name` uses the organizer name, then the venue name, then the URL hostname. Both fields are empty when no public listing URL is available. Existing events are not backfilled automatically; a later upsert can supply the URL.

## Requests and caching

The same schema is used for list updates, date-range and taxonomy changes, Load More, deferred-day loading and month navigation. Pass `month=YYYY-MM` to scope to an entire month instead of using day-based pagination. Pass `date_start` and `date_end` with the same value to request one day's events. The block keeps shareable calendar URLs separate from the REST request URL.

For an exact artist or venue search, the flat `events` list puts term-tagged events first, then other search hits. Both groups sort by event start (newest first for past views), with post ID breaking ties. Ranked pagination uses 20 unique events per page instead of date windows. The `grouping` index remains chronological. Pass `rank_exact_search=false` to keep chronological date-window pagination; the calendar block does this so Load More agrees with the server-rendered page. Month-grid requests always retain chronological grouping and a single page. `matched_terms` is available in either mode.

The full-response cache is keyed by query scope and schema version. Version 7 replaces the legacy envelope and removes the `empty_html` and `badges_html` fields from the earlier data format. Version 9 adds the `search` block. Version 11 adds `empty_fallback`. TypeScript response types live in `inc/Blocks/Calendar/src/types.ts`.

## Calendar query-changed event

The calendar root dispatches a bubbling `data-machine-calendar-query-changed` `CustomEvent` after applying a successful user-initiated query. It also emits `initial` once when the server-rendered calendar is initialized, without making another request. To receive `initial`, register the listener before block initialization. Day loading, lazy rendering, history restoration, and failed or superseded requests do not emit this event. The existing content-updated event is unchanged.

| `detail` field | Contract |
| --- | --- |
| `trigger` | `search`, `date_range`, `scope`, `taxonomy_filter`, `clear`, `pagination`, `geo`, or `initial`. `clear` covers a filter reset or removal of a date range. `pagination` covers Load More and month navigation. |
| `query` | Snapshot of the calendar query: `scope`, `date_start` and `date_end` (`YYYY-MM-DD`), `has_search` (boolean), `event_search` (the search term), `tax_filter` (object mapping taxonomy slugs to arrays of numeric term IDs), `paged` (positive integer, default `1`), `month` (`YYYY-MM`), and `past` (boolean). Unset strings are empty; unset taxonomy filters are `{}`. |
| `archive` | `{ taxonomy, term_id }`, with a numeric term ID, or `null` outside an archive. |
| `result_count` | Total matches for this query, not the number added to the page. Uses the response counter total, falling back to the pagination total, then the response event count if neither total is available. The initial event uses the server-rendered total. Stays `0` when an empty-state fallback is shown. |
| `fallback_shown` | `true` when the scope ladder or the `data_machine_events_calendar_empty_fallback` filter rendered content for an empty query. |
| `fallback_count` | Number of events (ladder) or items (filter `count`) the fallback shows; `0` when none. |

The event includes the search term as entered for the query. Consumers should handle it as user input. The event does not expose coordinates or opaque scope tokens, and the block does not forward the event data anywhere.
