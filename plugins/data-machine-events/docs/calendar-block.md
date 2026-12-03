# Calendar Block

The Calendar block renders a Carousel List of events with progressive enhancement powered by REST routes and modular templates. It pairs server-rendered HTML with scoped JavaScript so filtering, pagination, and navigation stay fast and accessible.

## Carousel List Display

- **Day grouping**: Events are grouped by date using `date-group.php` so each brochure of upcoming or past days remains obvious.
- **Time gap separators**: `time-gap-separator.php` inserts visual dividers when there are large gaps between event start times.
- **Horizontal scroll**: CSS delivers native touch/trackpad scrolling with chevrons, dots, and active state indicators handled by the carousel module.
- **Compact cards**: `event-item.php` renders each event summary with taxonomy badges, time, and CTA buttons linked to more details.

## Server Templates & Helpers

- `event-item.php`, `date-group.php`, `navigation.php`, `pagination.php`, `results-counter.php`, `no-events.php`, `filter-bar.php`, `time-gap-separator.php`, and `modal/taxonomy-filter.php` live under `inc/Blocks/Calendar/templates` and are orchestrated by `inc/Blocks/Calendar/Template_Loader.php`.
- `inc/Blocks/Calendar/Taxonomy_Helper.php` builds hierarchical term data and counts for each template, while `Taxonomy_Badges` renders badge markup that respects `data_machine_events_badge_wrapper_classes`, `data_machine_events_badge_classes`, and `data_machine_events_more_info_button_classes` filters.
- The filter modal uses taxonomy helpers to surface dynamic dependencies, counts, and active state indicators before handing control to the filter modal module.

## Search

Alongside post text and taxonomy names, a venue name match can find events listed under other venue terms at the same location. The venues must share a normalized address and city or have valid coordinates within 25 meters. This widens search results without changing venue assignments or bypassing calendar filters.

### Search Fallback & Prelude

Calendar search tries normal WordPress text search and exact or prefix term-name matching first. Only if that finds no events under the active filters does it look for close venue, artist, and other event term names. For normalized searches of 5–64 characters, it allows one edit (two from 8 characters), including a single adjacent swap or a `light`/`lite` spelling variant. It compares whole words or adjacent word groups; event title matching is unchanged.

The fallback shares a cache of up to 5,000 used terms across searches, keyed by the searched taxonomies and the WordPress terms cache generation. The taxonomy budget is split evenly, taking lower term taxonomy IDs first. Terms beyond each share are still searchable by normal search, but not by typo fallback. Each fallback uses at most 200 term matches, capped by closeness and then usage; events still appear in calendar order.

The initial server render and REST response use the same extension points:

- `data_machine_events_search_fallback_term_ids` receives the built-in close `term_taxonomy_id`s and can replace them or return an empty array to disable fallback. The query re-runs once matching events in those terms instead of the free text (other filters unchanged). When that finds events, the result is marked `fallback` and `data-machine-events-search-notice` renders above the results with "No exact matches, showing close results." (override with `data_machine_events_search_fallback_notice`).
- `data_machine_events_search_prelude` adds sanitized HTML for every non-empty search, rendered as `data-machine-events-search-prelude` above the results, or inside `data-machine-events-no-events` below "No events found." when nothing matched.

See the [integration API](integration-api.md#calendar-block-filters) for signatures and `$context` keys.

## REST API Support

- `GET /wp-json/datamachine/v1/events/calendar`: Returns [structured calendar data](calendar-data-schema.md) for frontend rendering. It accepts `event_search`, `date_start`, `date_end`, `tax_filter` (object), `archive_taxonomy`, `archive_term_id`, `paged`, `past`, and `month`.
- `GET /wp-json/datamachine/v1/events/filters`: Filters controller lists taxonomy terms with counts, dependency hints, and hierarchy metadata; accepts `active`, `context`, `date_start`, `date_end`, and `past` so the modal shows accurate controls that respect the current date logic.
- Progressive enhancement: server-rendered HTML works without JavaScript; when scripts run they fetch these routes for instant filtering while preserving their shareable URL state.

## JavaScript Modules

- `inc/Blocks/Calendar/src/frontend.ts` bootstraps each `.data-machine-events-calendar`, wiring the following modules:
  - `modules/api-client.ts` handles REST requests and swaps fragments.
  - `modules/carousel.ts` detects overflow, updates dots, and powers chevrons (with click-and-hold support).
  - `modules/date-picker.ts` integrates Flatpickr for date range filters.
  - `modules/day-loader.ts` loads events for a specific date, used by the carousel for on-demand day rendering.
  - `modules/filter-modal.ts` keeps the taxonomy modal accessible and debounced when filters change.
  - `modules/filter-state.ts` centralizes filter state management across URL params, localStorage, and DOM with regex support for both indexed (`tax_filter[taxonomy][0]`) and non-indexed (`tax_filter[taxonomy][]`) array syntax.
  - `modules/geo-sync.ts` handles browser geolocation for nearest-event sorting and the blue dot indicator.
  - `modules/lazy-render.ts` defers calendar rendering until the block scrolls into view.
  - `modules/navigation.ts` powers past/upcoming toggles, calendar navigation, and pagination link handling.

## Filter Modal & Taxonomy Helpers

The modal is populated via `Taxonomy_Helper`, which computes term hierarchies, counts, and `data_machine_events_excluded_taxonomies` filters, ensuring the modal only shows the taxonomies the block exposes. When filters change, the modal calls the API client to refresh fragments without reloading the page.

## Pagination

- Day-based pagination lives in `inc/Blocks/Calendar/Pagination.php` and produces five full days per page.
- Filters `data_machine_events_pagination_wrapper_classes` and `data_machine_events_pagination_args` allow theme or plugin code to modify wrapper classes or pass additional `paginate_links` arguments.
- Pagination fragments come from the REST calendar response so the JavaScript can replace controls while keeping server-rendered markup for non-JS contexts.

## Progressive Enhancement

Calendar rendering works without any JavaScript; templates are server-rendered during the initial request, making the block SEO-friendly and accessible. JavaScript hooks into the REST API for smoother filtering, search debouncing (500ms), history support, and full control over pagination without forcing reloads.
