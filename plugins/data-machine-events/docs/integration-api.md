# Public Integration API

Stable function and action surface for downstream plugins and themes that
consume Data Machine Events. **Consumers should target this contract — not
internal classes — for forward-compatibility.**

## Stability promise

Everything in this document is part of the supported public API. Breaking
changes are governed by semver and called out in `docs/CHANGELOG.md`.

Anything **not** in this document is internal. That includes (non-exhaustive):

- Every PHP class under `DataMachineEvents\…` (e.g. `Blocks\Calendar\…`,
  `Core\…`, `Steps\…`, `Abilities\…`).
- File paths under `inc/` and `inc/Blocks/Calendar/`.
- Block-render template files under `inc/Blocks/Calendar/templates/`.

Internal classes may be renamed, moved across namespaces, or refactored at
any time. **Do not gate consumer code on `class_exists()` against an internal
class name.** That pattern has produced repeated silent breakage in
downstream plugins (renames early-return guards without a fatal, so the
integration just stops working without any visible signal).

## How to consume the API

### 1. Gate on the loaded action, not on classes

```php
// Bad — couples to an internal class name. Renames break this silently.
if ( class_exists( '\DataMachineEvents\Blocks\Calendar\Taxonomy\Badges' ) ) {
    add_filter( 'data_machine_events_badge_classes', 'my_callback', 10, 4 );
}

// Good — gates on the documented public action.
add_action( 'data_machine_events_loaded', function () {
    add_filter( 'data_machine_events_badge_classes', 'my_callback', 10, 4 );
} );

// Also good — for code that runs after init priority 30 you can use:
if ( data_machine_events_is_loaded() ) {
    echo data_machine_events_render_taxonomy_badges( $post_id );
}
```

### 2. Call public functions, not internal classes

```php
// Bad — couples to an internal class.
$data = \DataMachineEvents\Blocks\Calendar\Data\EventHydrator::parse_event_data( $post );

// Good — uses the public function.
$data = data_machine_events_parse_event_data( $post );
```

## Public actions

### `data_machine_events_loaded`

Fired once at `init` priority 30, after post types (0), blocks (15),
taxonomies (20), and Data Machine integration (25) have registered. Consumers
should hook here to register filters or perform any setup that depends on
events infrastructure being available.

```php
add_action( 'data_machine_events_loaded', function () {
    add_filter( 'data_machine_events_badge_classes', 'my_callback', 10, 4 );
    add_filter( 'data_machine_events_excluded_taxonomies', 'my_exclude', 10, 2 );
} );
```

`did_action( 'data_machine_events_loaded' )` returns truthy from any code
running after `init` priority 30.

## Public filters

These filters are part of the supported API surface. Their names and
signatures are stable.

### Calendar block filters

| Filter | Signature | Purpose |
|---|---|---|
| `data_machine_events_badge_wrapper_classes` | `(array $classes, int $post_id)` | Modify wrapper `<div>` classes on the badge container. |
| `data_machine_events_badge_classes` | `(array $classes, string $taxonomy, WP_Term $term, int $post_id)` | Modify per-badge CSS classes. |
| `data_machine_events_excluded_taxonomies` | `(array $excluded, string $context)` | Exclude taxonomies from badge / modal display. `$context` is `'badge'` or `'modal'`. |
| `data_machine_events_more_info_button_classes` | `(array $classes)` | Modify CSS classes on the calendar card "More Info" link. |
| `data_machine_events_modal_button_classes` | `(array $classes, string $variant)` | Modify CSS classes on filter modal buttons. `$variant` is `'primary'` or `'secondary'`. |
| `data_machine_events_calendar_request_args` | `(array $query_args, array $context)` | Add contextual calendar defaults immediately before `CalendarRequest` parsing. Request and block values are already assembled, so consumers should add only missing keys; all returned values are sanitized by `CalendarRequest`. Context contains `attributes`, resolved `display_mode`, and `archive_term` (`WP_Term|null`). Parsed taxonomy and geo values automatically reach the initial query, rendered state, controls, and existing frontend REST round-trips. |
| `data_machine_events_calendar_query_args` | `(array $args, array $params)` | Modify the WP_Query args used by the calendar block. |
| `data_machine_events_calendar_map_sync_id` | `(string $sync_id, array $context)` | Target this calendar at the Events Map with the same stable sync ID. Required when a page contains multiple maps; a single map is paired automatically. |
| `data_machine_events_search_exact_term_ids` | `(array $tt_ids, string $search, array $context)` | Filter the exact artist/venue `term_taxonomy_id`s before calendar search or fallback. Defaults to trimmed, case-insensitive name matches in the searchable performer (see `data_machine_events_performer_taxonomy`) and `venue` event taxonomies. Uses the same query context as the fallback filter. Return deterministic IDs for cached calendar requests. Terms widen the regular text search and appear in `matched_terms`; data-only calendar abilities (`include_html: false`) also return a `ranked_events` list with those term-tagged events first unless ranking is disabled or a month is requested. |
| `data_machine_events_search_corrected_query` | `(string $corrected, string $search, array $context)` | Replace a zero-result calendar search with a corrected query (for example a host spelling correction). Called once per calendar request, only when `event_search` is non-empty and the normal query returned no events, before `data_machine_events_search_fallback_term_ids`. Default `''`. Return a different non-empty string to re-run the full search (titles, content, exact and matching terms) once with it, every other filter unchanged; an empty or unchanged string keeps the default behavior. When the corrected search finds events the result is marked `fallback`, the notice renders, `corrected_query` reports the string (ability result `corrected_query`, REST `search.corrected_query`), and the term-ID fallback is skipped; otherwise the term-ID fallback runs for the typed search. `$context` matches the fallback filter. Return deterministic values because calendar responses are cached. |
| `data_machine_events_search_fallback_term_ids` | `(array $tt_ids, string $search, array $context)` | Supply corrected terms for a zero-result calendar search. Defaults to an empty array. Called once per calendar request, only when `event_search` is non-empty and the normal query returned no events. Return `term_taxonomy_id`s, or an empty array to disable the fallback; the calendar re-runs the query once matching events in those terms instead of the free text, with every other filter unchanged. When the fallback finds events the result is marked `fallback` (ability result `fallback`, REST `search.fallback`) and a notice renders above the results. `$context` keys: `scope` (string), `past` (bool), `date_start`, `date_end` (effective `Y-m-d` bounds, may be empty), `month` (`YYYY-MM` or empty), `tax_filters` (`[taxonomy => term_ids]`), `venue_tier` (string), `archive_taxonomy` (string), `archive_term_id` (int), `geo` (`[lat, lng, radius, unit]` or empty array), `scope_token` (opaque string). Return values must be deterministic for a given search and context because calendar responses are cached. |
| `data_machine_events_search_fallback_notice` | `(string $notice, string $search, array $context)` | Override the plain-text notice shown above fallback results. Default: `No exact matches, showing close results.` (translatable). Output is escaped; HTML is not allowed. Rendered as `<div class="data-machine-events-search-notice" role="status"><p>…</p></div>`. `$context` is the fallback context plus `total`, `fallback`, and `corrected_query`. |
| `data_machine_events_search_prelude` | `(string $html, string $search, array $context)` | Add HTML for every non-empty calendar search, such as exact-name entity links or "Did you mean" suggestions. `$context` is the fallback context plus `total` (int, final event count), `fallback` (bool), and `corrected_query` (string, empty unless a corrected query answered the search). Output is sanitized with `wp_kses_post()` and rendered in `<div class="data-machine-events-search-prelude">` above the results, or inside the empty state below "No events found." when `total` is zero. Fires on the initial server render and the REST response (`search.prelude`). |
| `data_machine_events_calendar_empty_fallback` | `(array $fallback, array $context)` | Supply content when the calendar is empty. Fires only when the requested query returned zero events and the scope ladder found nothing (or no ladder applies, e.g. an archive with zero upcoming events). `$fallback` defaults to `array( 'html' => '', 'count' => 0 )`; return `html` (sanitized with `wp_kses_post()`, rendered in `<div class="data-machine-events-empty-fallback">` inside the empty state) and `count`, the number of events or items it shows. `$context` keys: `archive_context` (`taxonomy`, `term_id`, `term_name`), `query_args` (requested calendar ability args), `scope` (requested scope slug). Fires on the initial server render and the REST response (`empty_fallback`); return deterministic output because REST responses are cached. Non-empty `html` reports `fallback_shown: true` and `fallback_count: count` in the query-changed event. |

### Performer filters

Data Machine Events assumes no performer taxonomy. A vertical (for example
extrachill-events, which registers `artist`) opts in with these filters;
`DataMachineEvents\Core\EventPerformers` is the single accessor.

| Filter | Signature | Purpose |
|---|---|---|
| `data_machine_events_performer_taxonomy` | `(string $taxonomy = '')` | Taxonomy slug billed performers are assigned to. Empty (the default), unregistered, or not attached to `data_machine_events` means performers are assigned to no taxonomy; they still feed schema.org `performer` and duplicate detection, and performer reads (ordering, term links, exact search, upcoming counts) return empty results. The flow selection key follows `taxonomy_{slug}_selection`, so `artist` keeps reading `taxonomy_artist_selection`. |
| `data_machine_events_split_performers` | `(array $names, string $raw)` | Split a raw billing string into names. `$names` defaults to `$raw` split on `,` and `|`, trimmed, empties dropped. Return `string[]`; results are trimmed and de-duplicated case-insensitively. Music separators (` / `, ` w/ `, `feat.`, ` + `) belong to the vertical. |
| `data_machine_events_normalize_performer_name` | `(string $name, string $taxonomy)` | Normalize one performer name before term lookup. Default identity. Billing-suffix aliasing ("X & Friends" → existing "X") belongs to the vertical. |

### Event Details block filters

| Filter | Signature | Purpose |
|---|---|---|
| `data_machine_events_ticket_button_classes` | `(array $classes, int $post_id, string $timing)` | Modify CSS classes on the ticket button. `$post_id` and `$timing` (`'upcoming'`\|`'ongoing'`\|`'past'`) added in 0.46.0; existing callbacks accepting one arg keep working. On past events the block also appends a `ticket-button--past` modifier class after this filter runs. |
| `data_machine_events_add_to_calendar_button_classes` | `(array $classes, int $post_id)` | Modify the style classes on the Add-to-Calendar toggle. Mirrors the ticket-button filter so consumers can route the toggle through their own button system (e.g. theme `button-*` classes). Base classes `dm-events-action-btn dm-events-add-to-calendar-toggle` are always present; default style class is `ticket-button`. |
| `data_machine_events_show_ticket_button` | `(bool $show, int $post_id, string $timing)` | Whether to render the block's own ticket / event-link button. Defaults to `false` on `past` timing (a finished show's buy-tickets CTA is dead) and `true` otherwise. Override to force it on/off regardless of tense. Calendar cards (server-rendered, lazy placeholders, and the REST calendar `display.show_ticket_link`) apply the same filter, with the card's own `showTicketLink` as the default; when it returns `false` the card carries no ticket URL or gated ref. |
| `data_machine_events_offer_schema` | `(array $offers, int $post_id, array $event_data)` | Filter the Event JSON-LD `offers`. Runs for every event; `$offers` is the built Offer or `array()` when the event has no ticket fields. Return an Offer with `@type` to emit it, or `array()` to omit `offers`. Lets a site that sells an event's tickets itself advertise its own URL, price and availability. |
| `data_machine_events_show_add_to_calendar` | `(bool $show, int $post_id, string $timing)` | Whether to render the Add-to-Calendar button. Defaults to `false` on `past` timing and `true` otherwise. |
| `data_machine_events_max_occurrence_display` | `(int $max)` | Cap on multi-occurrence display rows. |
| `data_machine_events_non_ticket_price_patterns` | `(array $patterns)` | Strings that suppress the ticket button. |
| `data_machine_events_prose_sections` | `(array $sections, int $post_id, array $context)` | Filter an ordered map of section keys to escaped HTML. The only built-in key is `venue`, present when there is venue context to render. Callbacks may add, remove, or reorder sections; an empty string emits nothing. Context includes `venue_term_id` (int, `0` if none), `venue_data` (array), `start_date` (`Y-m-d` or `''`), and `cache_generation` (string). The final HTML is cached by event and calendar cache generation, so callbacks must not vary output by visitor. |

### AI event schema filters

| Filter | Signature | Purpose |
|---|---|---|
| `data_machine_events_schema_fields` | `(array $fields)` | Filter the field definitions keyed by parameter name before they are converted to tool parameters. Integrations can override `description` to supply domain-specific guidance. The filter applies to both core and enrichment parameters. |

### Events Map block filters

| Filter | Signature | Purpose |
|---|---|---|
| `data_machine_events_map_center` | `(array $center, array $context)` | Override the map's initial center coordinates. |
| `data_machine_events_map_user_location` | `(?array $location, array $context)` | Provide a default user location override. |
| `data_machine_events_map_sync_id` | `(string $sync_id, array $context)` | Set the map's stable generic synchronization ID. Defaults to the generated map ID. Use the same value with `data_machine_events_calendar_map_sync_id` for multi-map pages. |
| `data_machine_events_map_show_location_search` | `(bool $show, array $context)` | Toggle the location search input. |
| `data_machine_events_map_summary` | `(string $html, array $venues, array $context)` | Inject custom summary HTML above the map. |
| `data_machine_events_map_query_args` | `(array $query_args, array $params)` | Modify the resolved venue-map query args before the database query runs. `$query_args['include_ids']` is the candidate venue term ID set (null = unrestricted, empty array = zero results, array of ints = intersected with existing filters). Mirrors `data_machine_events_calendar_query_args`. |
| `data_machine_events_map_venues` | `(array $venues, array $params)` | Modify the final venue array before it is returned to the caller. Runs after sort + cap. Consumers may mutate per-venue fields, inject `upcoming_events_at_venue` payloads from custom sources (when the built-in `include_events` + taxonomy/term gating does not apply), re-order, or remove venues. Cannot expand beyond `MAX_VENUES`. |

### Map synchronization events

`data-machine-map-recenter` accepts `{ syncId, lat, lng, zoom?, authority? }`. `syncId` targets one map; an omitted target is accepted only when exactly one map exists for backward compatibility. `authority` may be `external` or `user-location` and defaults to `external`.

`data-machine-map-bounds-changed` emits `{ syncId, generation, authority, bounds, center, zoom }`. Calendar instances ignore events for other sync IDs, unknown authorities, and malformed generations. Layout-only movement never emits this event.

### Event Details / button-row actions

| Action | Signature | Purpose |
|---|---|---|
| `data_machine_events_after_price_display` | `(int $post_id, string $price, string $timing)` | Render extra UI after the price line. `$timing` (`'upcoming'`\|`'ongoing'`\|`'past'`) added in 0.46.0; callbacks accepting fewer args keep working. |
| `data_machine_events_action_buttons` | `(int $post_id, string $ticket_url, string $timing)` | Add buttons to the event action row (alongside the ticket button). `$timing` (`'upcoming'`\|`'ongoing'`\|`'past'`) added in 0.46.0 so consumers can compose tense-aware UI without re-deriving it; callbacks accepting two args keep working. |
| `data_machine_events_map_after_summary` | `(array $venues, array $context)` | Render extra UI after the map summary block. |

## Public functions

All functions are global (no namespace) and idempotently declared with
`function_exists()` guards.

### `data_machine_events_is_loaded(): bool`

Returns true once the `data_machine_events_loaded` action has fired.
Convenience wrapper around `did_action()`.

### `data_machine_events_parse_event_data( WP_Post $post ): ?array`

Parse and hydrate event data for a given event post. Returns the event's
block-attribute payload (start/end dates and times, venue, promoter,
performer, ticket URL, price, etc.) hydrated from the authoritative storage
layer. Returns `null` if the post has no parseable Event Details block.

```php
$data = data_machine_events_parse_event_data( $post );
if ( $data ) {
    echo esc_html( $data['startDate'] );
    echo esc_html( $data['venue'] ?? '' );
}
```

### `data_machine_events_render_taxonomy_badges( int $post_id ): string`

Render the calendar block's taxonomy badge markup for an event post. Returns
HTML; empty string when no taxonomies apply. Honors all badge filters above.

### `data_machine_events_group_by_date( array $paged_events, bool $show_past = false, string $date_start = '', string $date_end = '' ): array`

Group a list of events by date. Wraps the calendar block's date grouper so
callers can produce calendar-shaped output without importing the internal
class.

### `data_machine_events_query_events( array $params ): array`

Convenience wrapper around `EventDateQueryAbilities::executeQueryEvents()`
for callers that need a list of event posts filtered by scope, taxonomy
filters, and date range.

Pass-through parameters mirror the underlying ability:

| Param | Type | Notes |
|---|---|---|
| `scope` | string | e.g. `'upcoming'`, `'past'`. |
| `tax_filters` | array | `[ taxonomy_slug => [ term_id, … ] ]`. |
| `exclude` | int[] | Post IDs to exclude. |
| `per_page` | int | |
| `order` | string | `'ASC'` \| `'DESC'`. |
| `date_start` | string | ISO date. |
| `date_end` | string | ISO date. |

Returns `[ 'posts' => WP_Post[], 'total' => int, … ]`.

### `data_machine_events_get_venue_data( int $term_id ): ?array`

Return the structured venue data array stored against a `venue` term —
address fields, lat/lng, website, etc. Returns `null` when the term does
not exist or has no venue data. Use this instead of calling
`Venue_Taxonomy::get_venue_data()` directly.

### `data_machine_events_get_venue_address( int $term_id, ?array $venue_data = null ): string`

Return the formatted single-line address for a venue term. Pass
`$venue_data` if you already have it to avoid an extra meta read. Use this
instead of `Venue_Taxonomy::get_formatted_address()`.

### `data_machine_events_get_venue_profile( int $term_id ): array|WP_Error`

Return the bounded editable venue profile: `name`, `description`, `address`,
`city`, `state`, `zip`, `country`, `phone`, `website`, and `capacity`, plus an
opaque `revision`. Consumers own authorization and must not infer permissions
from this storage contract.

### `data_machine_events_update_venue_profile( int $term_id, array $changes, string $expected_revision ): array|WP_Error`

Update only the bounded editable fields. Pass the exact opaque revision from
`data_machine_events_get_venue_profile()`. A stale revision returns
`venue_revision_conflict`; callers should read again before offering a retry.
Address changes atomically invalidate and, when providers are available,
rederive owner-managed coordinates and timezone. Slug, taxonomy identity,
coordinates, timezone, and unrelated term metadata are never caller-editable.

Venue mutations must begin outside an existing SQL transaction. The owner
contract acquires the site-and-term advisory lock before opening its own
transaction; unsafe lock-order inversion returns `venue_transaction_unsupported`.
Shared terms and recursive same-venue mutations fail closed with
`venue_shared_term_unsupported` and `venue_mutation_reentrant`. An uncertain
commit or rollback closes the old `wpdb` server session before reconnecting and
returns `venue_commit_uncertain` or `venue_rollback_uncertain`; callers must
read the venue again before retrying.

### `data_machine_events_get_promoter_data( int $term_id ): ?array`

Return the structured promoter data array stored against a `promoter` term.
Use this instead of `Promoter_Taxonomy::get_promoter_data()`.

### `data_machine_events_get_event_datetime( int $post_id ): string`

Return the start datetime string for an event, or empty string when no row
exists for the post in the `datamachine_event_dates` table. Equivalent to
calling the existing `datamachine_get_event_dates()` and reading
`start_datetime`.

### `data_machine_events_get_timing( int $post_id ): string`

Return the timing state of an event relative to now — `'upcoming'`,
`'ongoing'`, or `'past'` — derived from the event's start/end datetimes in the
authoritative `datamachine_event_dates` table:

- `upcoming` — start >= now
- `ongoing` — start < now AND end >= now
- `past` — start < now AND (end < now OR end is null)

Events with no parseable start datetime are treated as `'past'`. This is the
canonical way for a consumer to know an event's tense; call it instead of
re-querying the event-dates table yourself. Prefer this prefixed helper over
`datamachine_get_event_timing()` — both are stable and identical, but this name
matches the rest of the `data_machine_events_*` surface.

```php
if ( 'past' === data_machine_events_get_timing( $post_id ) ) {
    // Render a post-show layout instead of buy-tickets CTAs.
}
```

### `data_machine_events_is_affiliate_ticket_url( string $url ): bool`

Return whether a ticket URL is a known affiliate/redirect wrapper (e.g. the
Ticketmaster/Impact Radius `evyy.net` family). This is the single source of
truth for that question — filterable via `data_machine_events_affiliate_ticket_hosts`
(bare registrable domains, matched exact-or-subdomain, case-insensitively).

Consumers rendering anything derived from an event's ticket URL (structured
data, social previews, etc.) should call this instead of maintaining a second
copy of the affiliate host list, and should never render the raw affiliate
URL when it returns `true` — see
[issue #816](https://github.com/Extra-Chill/data-machine-events/issues/816).

```php
if ( data_machine_events_is_affiliate_ticket_url( $ticket_url ) ) {
    // Render a gated CTA instead of a plain <a href="$ticket_url">.
}
```

### Pre-existing helpers (kept stable)

These functions predate this document and remain part of the public API:

- `datamachine_get_event_dates( int $post_id ): ?object` — full event-dates
  row from the `datamachine_event_dates` table.
- `datamachine_get_event_timing( int $post_id ): string` — `'upcoming'` |
  `'ongoing'` | `'past'`. Equivalent to `data_machine_events_get_timing()`;
  the prefixed name is preferred for new code.

## Public constants

| Constant | Value | Use instead of |
|---|---|---|
| `DATA_MACHINE_EVENTS_POST_TYPE` | `'data_machine_events'` | `\DataMachineEvents\Core\Event_Post_Type::POST_TYPE` |
| `DATA_MACHINE_EVENTS_VENUE_TAXONOMY` | `'venue'` | Hardcoded `'venue'` strings or `Venue_Taxonomy::TAXONOMY` references |
| `DATA_MACHINE_EVENTS_PROMOTER_TAXONOMY` | `'promoter'` | Hardcoded `'promoter'` strings or `Promoter_Taxonomy::TAXONOMY` references |
| `DATA_MACHINE_EVENTS_VERSION` | semver string | Plugin version. |

## Migration guide

Replacing legacy `class_exists()` guards in a downstream consumer:

```php
// Before — couples to an internal class.
function my_plugin_init_calendar_integration() {
    if ( ! class_exists( '\DataMachineEvents\Blocks\Calendar\Taxonomy\Badges' ) ) {
        return;
    }

    add_filter( 'data_machine_events_badge_classes', 'my_callback', 10, 4 );
}
add_action( 'init', 'my_plugin_init_calendar_integration' );

// After — gates on the public action.
add_action( 'data_machine_events_loaded', function () {
    add_filter( 'data_machine_events_badge_classes', 'my_callback', 10, 4 );
} );
```

```php
// Before — direct internal-class call.
if ( class_exists( '\DataMachineEvents\Blocks\Calendar\Data\EventHydrator' ) ) {
    $event_data = \DataMachineEvents\Blocks\Calendar\Data\EventHydrator::parse_event_data( $post );
}

// After — public function.
$event_data = data_machine_events_parse_event_data( $post );
```
