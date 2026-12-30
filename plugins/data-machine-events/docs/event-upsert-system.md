# EventUpsert System

Comprehensive event upsert architecture that intelligently creates or updates event posts based on event identity. Searches for existing events by (title, venue, startDate) and updates if found, creates if new, or skips if data unchanged.

## Overview

The EventUpsert system replaces traditional Publisher logic with smarter create/update operations. It provides field-by-field change detection, taxonomy management, and comprehensive event data handling while maintaining data integrity and preventing duplicates.

## Location

`inc/Steps/Upsert/Events/EventUpsert.php`

## Key Features

### Intelligent Event Matching

Finds existing events using title + venue + start date combination for accurate deduplication.

### Change Detection

Compares existing and incoming event data to determine if updates are needed.

### Taxonomy Management

Handles venue and promoter taxonomy assignment with custom handlers. Billed
performers are assigned to the taxonomy returned by
`data_machine_events_performer_taxonomy` (none by default); see
[Performer filters](integration-api.md#performer-filters).

### Engine Data Integration

Merges engine snapshot data with AI-provided parameters, prioritizing engine data.

## Architecture Components

### Core Classes

- **EventUpsert**: Main handler extending `UpsertHandler`
- **Venue**: Venue taxonomy assignment utilities
- **Promoter**: Promoter taxonomy assignment utilities
- **EventSchemaProvider**: Schema.org data generation
- **VenueParameterProvider**: Venue data extraction

### Key Workflows

1. **Identity Resolution**: Extract title, venue, startDate for matching
2. **Existence Check**: Query for existing events using identity fields
3. **Change Detection**: Compare current vs incoming data
4. **Create/Update/Skip**: Execute appropriate action based on findings
5. **Taxonomy Assignment**: Handle venue and promoter relationships
6. **Image Processing**: Download and attach featured images
7. **Metadata Sync**: Ensure datetime meta stays current

## Key Methods

### `executeUpdate(array $parameters, array $handler_config): array`

Main entry point for event upsert operations.

**Parameters:**
- `$parameters`: AI-provided event data (title, venue, startDate, etc.)
- `$handler_config`: Handler configuration (post status, taxonomy settings, etc.)

**Performer fields:** Send `performers` (an array of names, top-billed first) in import payloads and in the `event` object for `data-machine-events/upsert-event`. Keep `performer` as the separate schema.org display string. An ordered bill is assigned to the existing `artist` taxonomy. A nonempty source bill leads when both the importer and the upsert parameters supply `performers`. Queued and stored payloads can still use `lineup` or `headliner`, and callers can still use `artist` (a billing string or an array) as a deprecated alias. The payload shape change can cause one new source revision for previously imported listings; it does not change their source identity.

**Returns:** Success response with action type and post data

**Actions:**
- `'created'`: New event post created
- `'updated'`: Existing event updated
- `'no_change'`: Event exists with identical data

**Redundant joined billing:** Before creating artist terms, upsert drops a joined name when it can be reconstructed entirely from two or more acts already on the incoming bill. Existing artist pages alone are not evidence that an act is billed. Recorded aliases, explicit term IDs, the order of the remaining acts, and the separate display billing are preserved. This does not remove existing artist terms.

**Recorded performer aliases:** Upsert checks the configured performer taxonomy's [Data Machine term aliases](../../data-machine/docs/core-system/abilities-api.md#term-aliases) before splitting a legacy billing string and before normalizing individual names. An alias affects taxonomy assignment only. The display billing is unchanged, and if more than one billed name resolves to the same term, that term keeps its first position in the lineup.

**Performer spelling variants:** After aliases, exact names and slugs, upsert reuses an existing performer term when the names differ only by `&`, `+` or `and` between words, or by apostrophe or dash style, and exactly one term matches. Names that differ by a leading "The", initials or dots still get separate terms.

### `findExistingEvent(string $title, string $venue, string $startDate): ?int`

Locates existing events by identity criteria.

**Matching Logic:**
1. Query by exact title match
2. Filter by start date (LIKE comparison)
3. Verify venue match if venue specified
4. Return post ID or null

### `hasDataChanged(array $existing, array $incoming): bool`

Performs field-by-field comparison of event data.

**Compared Fields:**
- Date/time fields (startDate, endDate, startTime, endTime)
- Location fields (venue, address)
- Commerce fields (price, ticketUrl)
- Schema.org fields (performer, organizer, eventStatus)
- Content fields (description)

### `createEventPost(array $parameters, array $handler_config, EngineData $engine, array $engine_parameters): int|WP_Error`

Creates new event posts with full data population.

**Process:**
1. Resolve post status and author from settings
2. Build merged event data (engine + AI parameters)
3. Generate Event Details block content
4. Create post with block content
5. Process featured images
6. Assign venue and promoter taxonomies
7. Update engine data with post information

### `updateEventPost(int $post_id, array $parameters, array $handler_config, EngineData $engine, array $engine_parameters): void`

Updates existing event posts with changed data.

**Process:**
1. Build merged event data
2. Update post title and content
3. Process featured images
4. Reassign taxonomies
5. Maintain existing relationships

## Source Identity and Multi-Event Items

A stable source identity (`source` + `source_id`) claims an event before
venue/date duplicate detection runs, so later revisions of a listing follow
corrected titles, dates, and times.

- An explicit `source_id` from a direct caller is used verbatim.
- When the fetched item is one event, the job's `item_identifier` is the source ID.
- When the item may list several events (an email, article, or file), the
  source ID is `item_identifier` plus a hash of that event's title, start, and
  venue. Each event gets its own claim and its own duplicate detection, and
  replaying the item resolves to the same posts. If a revised item changes an
  event's title, start, or venue, only duplicate detection links it to the
  earlier post.

An item counts as one event when its engine data has a `startDate` or a
`submission`, or when its `source_type` is a registered `event_import` handler.
A source can state it directly by setting the boolean `item_is_event` in the
packet's `_engine_data`; that value wins over the other checks.

A job's `post_id` engine value is ignored for multi-event items, because an
earlier call for a different event may have written it.

**Secondary mentions.** A multi-event item only mentions each show; it is not
the show's own listing. When one of its events matches an existing event,
whoever created that event, the upsert runs **fill-only** (see the rules under
Human-Owned Events). That includes events an earlier run of the same item
created. The item's image is not added to a matched event, because it may belong
to another show. Importers whose item is one event keep full-update semantics.

**Same headliner, different time.** If ordinary duplicate detection finds
nothing, a multi-event item's show matches the only event at the same resolved
venue and date with the same headliner (from the title or the lead artist),
whatever its start time. The stored start is kept, and the item's end time is
not filled in next to a start it does not belong to.

**Early and late sets.** When the item lists several shows by one act at that
venue and date, the model passes the other start times in `otherShowTimes`.
The start time then decides again, so the sets stay separate events in any call
order. The parameter is only offered for multi-event items. The start the item
gave for each matched event is kept in `_datamachine_event_item_show`, so a
replay is not mistaken for a second set. If the model omits `otherShowTimes`,
a second set more than two hours away is still kept apart from an event the
item already resolved to, but the result then depends on call order.

## Placeholder Midnight Starts

Some sources publish a 00:00 start with a real end when they do not know the
start time. When exactly one stored event has the same normalized title, venue
term, and start date, a midnight start is treated as unknown if the timed show
starts before the midnight listing ends. The two then match in either import
order:

| Midnight listing | Timed show | Result |
|---|---|---|
| 00:00 to 23:00 | 16:00 to 23:00 | One event at 16:00 |
| 00:00 to 02:00 next day | 21:00 to 02:00 next day | One event at 21:00 |
| 00:00 to 05:00 | 23:30 to 05:00 next day | Two events: the midnight set is over before the late show starts |

An event that already has a known start keeps its start and end when a midnight
listing matches it. Two known, non-midnight starts still need to be within two
hours of each other.

## Source Titles

The content hash does not cover the title, so the upsert remembers the last
title the source sent in `_datamachine_event_source_title` and compares the
next one with it:

| Remembered title | Result for an existing event |
|---|---|
| Same as incoming | The post keeps its current title, including a hand correction, even when other details change. |
| Different | The incoming title is written, the action is `updated`, and the new title is remembered. |
| None yet | The title follows the content hash: it is written only if something else changed. The incoming title is remembered. |

- The compared title is the source's own (`title` in engine data), not the AI
  step's wording, which can vary between runs. The title that gets written is
  still the AI step's wording when there is one.
- Both sides are entity-decoded, sanitized, and cleaned as for saving, so `&`
  and `&amp;` are the same title.
- Only the event's primary source identity may change or remember the title. A
  second source linked to the event never changes it.
- When the pre-AI duplicate gate skips an unchanged item, it remembers the
  title for an event that has none yet, because the upsert does not run.
- Nothing is remembered on a fill-only import, on a failed write, or when the
  import has no source identity or no source title (for example raw HTML
  sections and flyers, where only the AI step names the event).
- A source whose item ID is derived from the title gets a new identity when it
  renames a show, so that rename counts as a second source.

## Lineup Repair

`wp data-machine-events repair-lineups --events=<ids>` removes artists that a
false duplicate match added. It is a dry run by default and needs explicit event
IDs. An artist is removed only when both are true:

- The event does not name it in its title, content, performer field, or the
  source lineup stored by the import that created it (while that job exists).
- A different published event, at another venue on an overlapping date, has the
  artist and names it. An event that also names this event's headliner does not
  count, because it may be the same show under another venue name or the same
  tour. The artist is then `unclear` with the reason `same_show`.

The creating job is looked up in the event's own flow first, then among up to
1,000 jobs of any flow that started near the event's creation
(`datamachine_events_creating_job_scan_limit`). If it is not found and more jobs
could hold it, the source lineup is unknown. Artists the event does not name are
then `unclear` with the reason `source_unknown`, and the event does not count as
one that leaves an artist unnamed. The same applies to an event without a
publish date, because its creation time is unknown.

The headliner is the first artist in the title, else the first artist the event
names, else the first in the list.

`--shared-strays` adds a second rule for artists that leaked through an import
batch (#3962) and have no show of their own on that date. It removes an artist,
with the reason `shared_stray`, only when all of these are true:

- The event's title names its headliner, and the event does not name the artist.
- At least three other published events of the same source flow
  (`_datamachine_post_flow_id`) also list the artist without naming it. Each has
  its own headliner in its title and is at a different venue from this event.
  Human-owned events and events whose lineup a
  [term check](lineup-check.md#checking-other-taxonomies) protects do not count.
- No event of that flow at the same venue and date names the artist.
- No published event names both the artist and this event's headliner.

House bands and resident DJs who repeat at one venue therefore stay, and so do
nights whose title names no artist. The rule cannot recognize every club night,
so leave those out of `--events` and read the dry run first. `evidence_event` is
one of the events that share the stray. At most 50 events are read per artist
and lookup; when that is not enough to decide, the artist stays.

Any other artist stays, reported as `keep` or `unclear`. An event always keeps
at least one artist. Human-owned events and events whose lineup a term check
protects are skipped.
`--apply` changes only performer terms and stores the previous ordered list in
`_datamachine_event_lineup_repair`; `--restore` puts it back. Restore leaves an
event alone if its artists changed after the repair, unless `--force` is given.

A daily task applies the certain part of this repair to changed events; see
[Lineup check](lineup-check.md).

## Extension Points

Another plugin can match events and contribute terms without the upsert knowing
its taxonomy. This plugin has no rules for festivals, series or tours: without
another plugin, "Festival at Venue" is an ordinary event at a venue of that name.

| Extension point | Purpose |
|---|---|
| `datamachine_duplicate_strategies` filter | Register a duplicate strategy. Lower priorities run first; use one below 5 to run before the built-in event strategy, which includes ticket URL matching. |
| `EventDuplicateStrategy::venueContext( array $context )` | The incoming venue: `term`, `match_status` and `authoritative`. Do not match when the status is `ambiguous` or `conflict`. |
| `EventDuplicateStrategy::candidatePagesByDate( string $date, ?int $venue_term_id )` | Pages of events on a date, optionally at one venue. |
| `EventDuplicateStrategy::duplicateResult( int $post_id, string $strategy )` | Logs the match and builds the result to return. |
| `data_machine_events_parse_venue_name` filter `( array $parsed, string $name, array $venue_data )` | Clean a venue name and read terms out of it. Return `array( 'venue' => string, 'terms' => array( taxonomy => string[] ) )`. |
| `data_machine_events_multi_valued_taxonomies` filter `( string[] $taxonomies )` | Taxonomies whose terms accumulate across imports and that upcoming counts accept. The performer taxonomy is always included. |
| `data_machine_events_term_checks` filter `( EventTermCheck[] $checks )` | Find and remove wrong terms of a taxonomy in the daily check, and protect lineups merged on purpose. See [Lineup check](lineup-check.md#checking-other-taxonomies). |

A malformed filter return is ignored and the unfiltered value is used.

**Terms-only merge.** A match normally gets an ordinary update. With
`merge_mode` set to `append_terms`, the upsert adds the terms in `append_terms`
and the incoming performers, billed after the existing ones. It writes no other
incoming field, source identity, or ticket data. Unregistered taxonomies and
`venue` are ignored.

```php
use DataMachineEvents\Core\DuplicateDetection\EventDuplicateStrategy;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;

add_filter( 'datamachine_duplicate_strategies', function ( array $strategies ): array {
	$strategies[] = array(
		'id'        => 'example_series',
		'post_type' => 'data_machine_events',
		'priority'  => 1,
		'callback'  => function ( array $input ): ?array {
			$venue = EventDuplicateStrategy::venueContext( $input['context'] );
			if ( ! $venue['term'] || ! str_contains( $input['title'], 'Example Series' ) ) {
				return null;
			}
			$date = substr( $input['context']['startDate'] ?? '', 0, 10 );
			foreach ( EventDuplicateStrategy::candidatePagesByDate( $date, $venue['term']->term_id ) as $events ) {
				foreach ( $events as $event ) {
					if ( has_term( 'Example Series', 'series', $event ) ) {
						$result = EventDuplicateStrategy::duplicateResult( $event->ID, 'example_series' );

						$result['match']['merge_mode']   = EventIdentity::MERGE_APPEND_TERMS;
						$result['match']['append_terms'] = array( 'series' => array( 'Example Series' ) );
						return $result;
					}
				}
			}
			return null;
		},
	);
	return $strategies;
} );
```

**Venue names.** Terms read from a venue name are assigned like terms sent in the
import, so the flow's selection for that taxonomy applies. Terms for `venue`,
the performer taxonomy, or an unregistered taxonomy are ignored, and terms from
the `explicit_terms` setting win over parsed ones. A callback may resolve
venues itself: while a name is being parsed, only a shorter one is filtered
again, so parsing always ends.

**Explicit terms.** The handler config setting `explicit_terms`, a map of
taxonomy => term names, assigns those terms to every event it imports, whatever
the flow's selection. They are appended on updates. A malformed map, an
unregistered taxonomy, and taxonomies with their own rules (venue, promoter,
location, event type, performers) are ignored.

**Incoming terms.** Every taxonomy in `data_machine_events_multi_valued_taxonomies`,
except the performer taxonomy, also gets:

- An entry named after the taxonomy in the context a duplicate strategy receives,
  such as `$context['example_series']`. It is a string or an array of strings,
  and `''` when the import has none. It holds the terms the upsert would assign,
  including parsed and explicit ones. The check before the AI step passes the
  terms known by then. A core context field of the same name wins.
- An optional input of that name on the `data-machine-events/upsert-event`
  ability, passed on as `explicit_terms`. Inputs are built when the ability is
  registered, so add the filter on `plugins_loaded`. Taxonomies with their own
  input or rules get none.

## Merging Duplicate Events

`EventMergeHelper::merge()` keeps one event (the winner) and trashes the other.
The `merge-event-posts` ability, merged-bill review, and
`wp data-machine-events check clean-duplicates` all use it. The winner receives:

- The trashed event's URL history and source identities.
- Its ticket URL, when the winner has none.
- Its artists, added after the winner's own. An artist is added only when either
  event names it in its title, content, performer field, or stored source
  lineup, so stray artists do not spread. A human-owned winner keeps its lineup.

If the merge fails, all of this is undone. The result and the ability's log entry
list the added artists in `added_artist_ids`. The `clean-duplicates` dry run shows
them in `add_artists`, and a candidate ID goes stale if they change.

## Human-Owned Events

Imports must not overwrite events a person created or edited. When an import
matches a **human-owned** event, the upsert runs **fill-only**:

- Title, post content, and featured image are kept. Empty `event-details`
  attributes are filled from the import, and a description is added only when
  the event has none.
- Venue, promoter, location, and event-type terms are set only when the event
  has none; every other taxonomy (such as artists) is append-only.
- Status is never changed. A person's draft or pending event is not published,
  and a trashed one is not restored.
- No import provenance is written: no content hash, `_datamachine_event_source*`
  fields, or submission meta.

An event is human-owned when:

1. `_datamachine_event_ownership` is `human`. This is set when a logged-in
   user saves the event in the block editor or REST API, the classic editor,
   or quick edit, or changes it through `data-machine-events/update-event`.
   It is never set during an import, by source-owned updates, or in cron,
   WP-CLI, agent, system, or pre-authenticated contexts.
2. Or it carries submission provenance (`_datamachine_submitted_by`,
   `_datamachine_submitter_email`, `_datamachine_submitter_name`), unless
   `_datamachine_event_ownership` is `import`.

Public helpers:
`data_machine_events_is_human_owned_event()` and
`data_machine_events_mark_event_human_owned()`.

A submitter's own resubmission still updates the event as before. This is an
upsert with submission context that resolves through the event's primary
source identity.

**Matching.** A fill-only import records its source identity as a secondary
link in the multi-valued `_datamachine_event_linked_source_identity` meta and
leaves the primary `_datamachine_event_source_identity` untouched. Source
matching reads both keys, so re-imports keep resolving to the same post
without creating duplicates and without the importer claiming it.

**Operators.** `wp data-machine-events event-ownership <id>` shows ownership.
Add `--set=import` to hand an event back to the importer, `--set=human` to
protect it, or `--set=auto` to clear the explicit state. The ability is
`data-machine-events/event-ownership`.

## Taxonomy Handlers

### Venue Taxonomy Handler

- Custom handler registered for `venue` taxonomy
- Extracts venue data from parameters and engine context
- Creates/finds venue terms with metadata
- Assigns venue relationships to events

### Promoter Taxonomy Handler

- Custom handler for `promoter` taxonomy
- Maps Schema.org "organizer" field to promoter terms
- **Default Handling**: If no promoter configuration is provided in the handler settings, the system defaults to `skip`, ensuring no unintended promoter terms are attached.
- Supports configurable assignment modes (AI-decided, term-specific, skip)
- Handles promoter metadata (URL, type)

### Global Event Filtering

- **"Closed" Event Skipping**: All events with "closed" in the title (case-insensitive) are automatically skipped by the import handlers. This prevents venue closure notices from being created as event posts.

## Data Merging Logic

### Engine Data Priority

Engine parameters take precedence over AI-provided values since AI tool parameters are filtered at definition time to exclude already-known data.

### Parameter Resolution Order

1. Engine snapshot data (highest priority)
2. AI-provided parameters
3. Handler configuration overrides
4. System defaults (lowest priority)

## Featured Image Processing

### Engine-Based Images

- Retrieves image paths from engine data
- Downloads and attaches images using `WordPressPublishHelper`
- Respects handler `include_images` setting

### Configuration-Based Images

- Falls back to handler `eventImage` setting
- Supports both URLs and file paths

## Block Content Generation

### Event Details Block

Generates complete Event Details block content with all attributes:

```php
[
    'startDate', 'endDate', 'startTime', 'endTime',
    'venue', 'address', 'price', 'ticketUrl',
    'performer', 'performerType', 'organizer', 'organizerType',
    'eventStatus', 'priceCurrency', 'offerAvailability'
]
```

### Inner Block Processing

Converts HTML descriptions to paragraph blocks for rich content support.

## Error Handling

- Validates required parameters (title)
- Handles post creation failures
- Logs taxonomy assignment issues
- Provides detailed error responses

## Integration Points

- **Data Machine Engine**: Receives engine snapshots and merges data
- **WordPress Taxonomy System**: Manages venue and promoter relationships
- **Event Details Block**: Generates block content for frontend display
- **Schema.org**: Provides structured data through block attributes
- **Meta Storage**: Ensures datetime metadata stays synchronized

## Configuration Options

### Post Settings

- `post_status`: Draft, pending, or publish
- `post_author`: Default author fallback

### Taxonomy Settings

- `taxonomy_venue_selection`: Venue assignment mode
- `taxonomy_promoter_selection`: Promoter assignment mode (ai_decides, term_id, skip)

### Image Settings

- `include_images`: Enable/disable image processing
- `eventImage`: Fallback image URL/path

## Performance Considerations

- Efficient existence queries using post meta indexes
- Minimal database operations for unchanged events
- Batch taxonomy operations where possible
- Memory-efficient block parsing and generation

## Logging and Monitoring

- Debug logging for identity resolution
- Info logging for create/update operations
- Error logging for failed operations
- Context-rich log messages for troubleshooting

## Migration from Publisher

The EventUpsert system replaces the legacy Publisher with:

- Smarter duplicate detection
- Change-based update logic
- Better taxonomy handling
- Enhanced error reporting
- Improved data merging logic