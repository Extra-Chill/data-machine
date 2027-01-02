# Changelog

All notable changes to Data Machine Events will be documented in this file.

## [0.125.1] - 2027-01-02

### Fixed
- read the year of a show from its weekday

## [0.125.0] - 2027-01-01

### Added
- find groups of artists leaked from unrelated events

## [0.124.1] - 2027-01-01

### Fixed
- stop re-imports piling up wrong artists on events

## [0.124.0] - 2026-12-31

### Added
- event reminders as scheduled dispatch_message flows

## [0.123.0] - 2026-12-31

### Added
- per-site private calendar setting

## [0.122.1] - 2026-12-31

### Fixed
- private events on calendar readers, isolated caches

## [0.122.0] - 2026-12-31

### Added
- support private post status in event abilities

## [0.121.2] - 2026-12-30

### Fixed
- reconcile placeholder midnight imports

## [0.121.1] - 2026-12-30

### Fixed
- keep performer names containing "<3" whole

## [0.121.0] - 2026-12-30

### Added
- maintain performer terms in the daily lineup check

### Fixed
- split semicolon-separated performer bills

## [0.120.3] - 2026-12-29

### Fixed
- skip redundant joined artist terms on import

## [0.120.2] - 2026-12-29

### Fixed
- reuse performer terms that differ only by connector, apostrophe or dash

## [0.120.1] - 2026-12-29

### Fixed
- separate performer credits from artist names

## [0.120.0] - 2026-12-28

### Added
- merge duplicate terms with an explicit apply step

## [0.119.1] - 2026-12-27

### Fixed
- drop the country suffix from venue cities

## [0.119.0] - 2026-12-27

### Added
- support curated term aliases

## [0.118.0] - 2026-12-27

### Added
- allow room edits through update-event

## [0.117.4] - 2026-12-27

### Fixed
- match venues by non-US street address

## [0.117.3] - 2026-12-25

### Fixed
- report failed venue overlap queries instead of an open date

## [0.117.2] - 2026-12-24

### Fixed
- let pinned venue replace page title venue guesses

## [0.117.1] - 2026-12-24

### Changed
- remove festival rules from the plugin

## [0.117.0] - 2026-12-24

### Added
- import Dice event list widget events in the universal scraper

## [0.116.1] - 2026-12-24

### Fixed
- stop the daily lineup check falling behind on slow job lookups

## [0.116.0] - 2026-12-23

### Changed
- use the Agents API approval store and resolver

## [0.115.7] - 2026-12-23

### Fixed
- keep source revisions stable across payload renames

## [0.115.6] - 2026-12-23

### Changed
- let other plugins add term checks to the daily lineup check

## [0.115.5] - 2026-12-23

### Changed
- add extension points for outside duplicate and venue-name rules

## [0.115.4] - 2026-12-23

### Fixed
- stop unknown input crashing the venue-stats ability

## [0.115.3] - 2026-12-22

### Changed
- data-machine-events: automatic checks for wrong artists and false festivals on imported events

## [0.115.2] - 2026-12-22

### Fixed
- apply title-only source changes and keep corrected titles

## [0.115.1] - 2026-12-22

### Fixed
- keep the losing event's artists when merging duplicates

## [0.115.0] - 2026-12-22

### Added
- remove shared stray artists and guard same-show evidence

### Fixed
- review queued merged-bill pairs automatically

## [0.114.19] - 2026-12-22

### Fixed
- remove artists added by false festival matches

## [0.114.18] - 2026-12-22

### Fixed
- use renamed performer helpers in item show matching

## [0.114.17] - 2026-12-22

### Changed
- make performer taxonomy configurable instead of hardcoding artist

### Fixed
- fill only missing fields when a multi-event item matches an existing event

## [0.114.16] - 2026-12-22

### Fixed
- require real festival evidence before merging lineups

## [0.114.15] - 2026-12-22

### Fixed
- give each event in a multi-event item its own source identity

## [0.114.14] - 2026-12-21

### Changed
- expose prose and AI field filters

## [0.114.13] - 2026-12-21

### Fixed
- load EventPerformers in event identity smoke test

## [0.114.12] - 2026-12-21

### Fixed
- suppress import revisions and repair cleanup snapshots

## [0.114.11] - 2026-12-20

### Fixed
- ignore stale stored ends on reimport

## [0.114.10] - 2026-12-20

### Fixed
- protect pinned venue identity on flow settings saves

## [0.114.9] - 2026-12-20

### Fixed
- keep RHP shows at their listed venues

## [0.114.8] - 2026-12-20

### Fixed
- skip policy-blocked fetches without connection errors

## [0.114.7] - 2026-12-20

### Fixed
- back off after AXS 403s without failing scheduled jobs

## [0.114.6] - 2026-12-18

### Fixed
- support identity-backed post upserts and late-night calendar SQL

## [0.114.5] - 2026-12-17

### Fixed
- use SQLite-compatible joins for calendar counts

## [0.114.4] - 2026-12-17

### Changed
- Harden core plugin permissions, file handling, and agent authentication

## [0.114.3] - 2026-12-15

### Fixed
- keep date-only events on their calendar date

## [0.114.2] - 2026-12-13

### Fixed
- convert event descriptions with the bundled Blocks Engine

## [0.114.1] - 2026-12-13

### Fixed
- support the promoters flag in update-event CLI

## [0.114.0] - 2026-12-13

### Added
- add streaming and social links to artist and venue terms

## [0.113.2] - 2026-12-13

### Fixed
- store venue country and US state canonically at write time

## [0.113.1] - 2026-12-12

### Fixed
- don't split a known venue when the city carries a state suffix or the pin matches

## [0.113.0] - 2026-12-11

### Added
- let hosts correct zero-result calendar searches with a full re-search

## [0.112.3] - 2026-12-11

### Changed
- delegate calendar search corrections to hosts

## [0.112.2] - 2026-12-10

### Fixed
- detect and repair out-of-region venue pins

## [0.112.1] - 2026-12-09

### Fixed
- link no-JS ticket fallback to plain ticket URL instead of permalink

## [0.112.0] - 2026-12-09

### Added
- extract TicketWeb Event Discovery plugin venues (date format + AJAX calendar)

## [0.111.2] - 2026-12-08

### Fixed
- cache WP REST discovery per site across scraper calls
- extract First Avenue show-card grid

## [0.111.1] - 2026-12-07

### Fixed
- bounded probe mode for test-event-scraper

## [0.111.0] - 2026-12-06

### Added
- TicketWeb WordPress plugin extractor

### Fixed
- align calendar empty_fallback assignment for phpcs

## [0.110.6] - 2026-12-06

### Fixed
- render date-only events without a midnight time

## [0.110.5] - 2026-12-05

### Fixed
- match listing venue name variants and same-address rooms

## [0.110.4] - 2026-12-05

### Fixed
- publish calendar generation once per import batch, not per child job

## [0.110.3] - 2026-12-05

### Fixed
- run ticket URL key migration on Action Scheduler

## [0.110.2] - 2026-12-04

### Fixed
- update-event exposes all updatable fields with ignored-field warnings; self-scoped memory writes resolve the agent

## [0.110.1] - 2026-12-04

### Fixed
- keep ticket URL identity params and require venue+date for ticket-URL dedup

## [0.110.0] - 2026-12-04

### Added
- instagram-post-image slide "all", update-event gallery, artist alias matching

## [0.109.1] - 2026-12-04

### Fixed
- remove emojis from frontend UI

## [0.109.0] - 2026-12-04

### Changed
- remove 8 unconsumed hooks from business, events and socials

## [0.108.2] - 2026-12-04

### Changed
- load classes only through each plugin's Composer autoloader

### Fixed
- one schemaText() helper for schema.org Text-or-Thing values

## [0.108.1] - 2026-12-03

### Fixed
- isolate committed test fixtures and clear lint errors

## [0.108.0] - 2026-12-02

### Added
- event rooms and merge-venue-as-room

## [0.107.0] - 2026-12-02

### Changed
- remaining abilities return WP_Error on failure

## [0.106.1] - 2026-12-02

### Fixed
- prioritize used terms in typo search pool

## [0.106.0] - 2026-12-02

### Changed
- abilities return a payload or WP_Error

## [0.105.0] - 2026-12-02

### Changed
- prune zero-consumer and test-only datamachine hooks

## [0.104.0] - 2026-12-02

### Added
- rank exact artist/venue matches first in calendar search

## [0.103.5] - 2026-12-02

### Fixed
- recover calendar searches from term-name typos

## [0.103.4] - 2026-12-02

### Fixed
- deduplicate renamed listings by performer and exact start

## [0.103.3] - 2026-12-02

### Fixed
- include co-located venues in calendar search

## [0.103.2] - 2026-12-02

### Changed
- 1.0 audit: delete zero-caller abilities, classes, methods and settings

## [0.103.1] - 2026-12-02

### Fixed
- keep month calendar views in ascending order

## [0.103.0] - 2026-12-02

### Changed
- delete PostIdentityIndex and drop the datamachine_post_identity table

## [0.102.0] - 2026-12-02

### Added
- add search fallback and prelude filters to the calendar

## [0.101.0] - 2026-12-02

### Added
- instagram-post-image ability returns viewable post images

## [0.100.0] - 2026-12-02

### Added
- host-overridable calendar search radius

## [0.99.3] - 2026-12-02

### Fixed
- gate find-duplicate-event on read capability

## [0.99.2] - 2026-12-02

### Fixed
- stack Also showing under date, hide own start date, drop empty price cell

## [0.99.1] - 2026-12-02

### Fixed
- reduce schema.org Thing address values to text in scrapers

## [0.99.0] - 2026-12-01

### Added
- authenticated residential proxy egress for blocked event sources

## [0.98.1] - 2026-12-01

### Fixed
- parse See Tickets entity-encoded JSON-LD and relative event URLs

## [0.98.0] - 2026-12-01

### Added
- add See Tickets UK/EU listing import handler

## [0.97.0] - 2026-12-01

### Added
- tiered fetch with headless render and proxy escalation

## [0.96.0] - 2026-12-01

### Changed
- v2-only batch worklists and token-only processed-item claims

## [0.95.0] - 2026-12-01

### Added
- add AXS event import handler
- add Songkick listing import handler
- add Resident Advisor GraphQL event import handler

## [0.94.3] - 2026-11-30

### Changed
- skip venue resolution in fetch-phase source identity lookup

## [0.94.2] - 2026-11-29

### Fixed
- pin leaflet.markercluster to 1.x to restore the frontend build
- paginate Dice.fm imports and window Ticketmaster geo queries

## [0.94.1] - 2026-11-28

### Fixed
- prevent Ticketmaster revision re-import flood

## [0.94.0] - 2026-11-28

### Added
- expose original listings in calendar data

## [0.93.0] - 2026-11-28

### Added
- report applied query changes and initial results

## [0.92.2] - 2026-11-28

### Fixed
- render frontend updates from structured REST data

## [0.92.1] - 2026-11-26

### Fixed
- preserve event import handler errors

## [0.92.0] - 2026-11-25

### Added
- universal_web_scraper is the catch-all URL claim

## [0.91.5] - 2026-11-23

### Changed
- bound proximity candidates and reject address mismatches early

## [0.91.4] - 2026-11-23

### Fixed
- let fetch handlers report a failed fetch

## [0.91.3] - 2026-11-23

### Changed
- narrow venue address lookup candidates in SQL

## [0.91.2] - 2026-11-23

### Fixed
- rank same-name venue candidates by location evidence

## [0.91.1] - 2026-11-22

### Changed
- check venue proximity distance before geographic conflict

## [0.91.0] - 2026-11-22

### Added
- stable source item identity for web scraper imports

## [0.90.0] - 2026-11-22

### Added
- stable source item identity for imports

## [0.89.0] - 2026-11-22

### Added
- declare venue_term_id on the upsert-event ability contract

## [0.88.9] - 2026-11-22

### Fixed
- merge hands source identity and reservations to the winner

## [0.88.8] - 2026-11-22

### Changed
- canonical EventIdentity::resolve seam for venue and duplicate identity

## [0.88.7] - 2026-11-21

### Fixed
- stop nesting block-level HTML in description paragraphs

## [0.88.6] - 2026-11-20

### Changed
- index upcoming eligibility and cache scoped calendar counts

## [0.88.5] - 2026-11-18

### Fixed
- serialize event taxonomies as data, not badge policy

## [0.88.4] - 2026-11-18

### Fixed
- persist lineup billing order via core term_order

## [0.88.3] - 2026-11-18

### Fixed
- decode Canva Sites for the universal web scraper

## [0.88.2] - 2026-11-18

### Fixed
- gate read-only diagnostics with AbilityPermissions::canRead()

## [0.88.1] - 2026-11-18

### Fixed
- explicit event.festival on upsert-event; keep separators inside venue names

## [0.88.0] - 2026-11-17

### Added
- explicit allow_past_create opt-in for upsert-event backfills

## [0.87.0] - 2026-11-17

### Changed
- remove chat from Data Machine; agents-api owns chat

## [0.86.5] - 2026-11-17

### Changed
- delegate test-event-scraper to datamachine/test-handler

## [0.86.4] - 2026-11-15

### Fixed
- tag every lineup artist on event upsert

## [0.86.3] - 2026-11-15

### Fixed
- match listing duplicates by headliner and venue identity

## [0.86.2] - 2026-11-15

### Fixed
- make AI directives implement DirectiveInterface so they run

## [0.86.1] - 2026-11-15

### Fixed
- tell AI steps a pinned venue's location is settled

## [0.86.0] - 2026-11-14

### Added
- extract venue gig lists under month headings

## [0.85.0] - 2026-11-14

### Added
- add PatronManager (Salesforce PatronTicket) extractor

## [0.84.3] - 2026-11-14

### Changed
- fix stale dates and privacy-page ID collision in upsert tests

## [0.84.2] - 2026-11-11

### Fixed
- emit bounded Cache-Control expiry for calendar pages instead of DONOTCACHEPAGE

## [0.84.1] - 2026-11-10

### Fixed
- cancel already-imported events when the source reports cancellation
- protect cancelled events from re-import in delete-event

## [0.84.0] - 2026-11-06

### Added
- let sites override ticket offers in event schema and calendar cards

## [0.83.5] - 2026-11-06

### Fixed
- protect human-owned events from import overwrites

## [0.83.4] - 2026-11-05

### Changed
- repair stale tests hidden by the #3901 hang

## [0.83.3] - 2026-11-05

### Changed
- flush event-dates cache after out-of-band index write

## [0.83.2] - 2026-11-05

### Changed
- cross FilterAbilities chunk boundary without seeding 1000+ events

## [0.83.1] - 2026-11-05

### Fixed
- match venues on street + postal code across city labels

## [0.83.0] - 2026-11-04

### Added
- follow linked event pages with Event JSON-LD

## [0.82.0] - 2026-11-04

### Added
- update-event supports title, featuredImage, and artists

### Fixed
- match "<Venue> at <Place>" to the existing venue

## [0.81.2] - 2026-11-02

### Fixed
- give event-import AI today's date and the year-inference rule
- widen scraper detail follow to more venues

## [0.81.1] - 2026-11-02

### Fixed
- tag every act on the bill, not just the headliner

## [0.81.0] - 2026-11-01

### Changed
- remove public show ratings and reviews

## [0.80.2] - 2026-11-01

### Fixed
- keep imports inside the configured radius

## [0.80.1] - 2026-11-01

### Fixed
- follow detail pages for HTML-section cards, split index sections, skip chrome and non-flyer images

## [0.80.0] - 2026-11-01

### Added
- source-health check for dark, blocked, and broken import flows

## [0.79.0] - 2026-10-31

### Added
- REST-visible get-event by ID for native clients

## [0.78.4] - 2026-10-31

### Changed
- cache EventDatesTable::get and gate the merged-bill schedule check

## [0.78.3] - 2026-10-31

### Changed
- scope past-archive cache invalidation and bound staleness hourly
- drive bounded event windows through date indexes

## [0.78.2] - 2026-10-31

### Fixed
- shard artist queries before bounded fan-out

## [0.78.1] - 2026-10-31

### Changed
- Internal improvements

## [0.78.0] - 2026-10-30

### Added
- store normalized Instagram handles

## [0.77.0] - 2026-10-30

### Added
- extract plain server-rendered gig-list rows

### Fixed
- extract Bandzoogle Bandsintown tour lists
- match festival listings re-imported from another source to the festival event

## [0.76.0] - 2026-10-30

### Added
- per-flow title venue prefixes for multi-room calendars

## [0.75.2] - 2026-10-30

### Fixed
- keep existing artist and festival terms when re-importing an event

## [0.75.1] - 2026-10-30

### Fixed
- resolve '& Friends' billings to the existing base artist term

## [0.75.0] - 2026-10-29

### Added
- Bandsintown widget extractor for artist tour pages

## [0.74.8] - 2026-10-29

### Fixed
- artist sets at a festival join the festival listing

## [0.74.7] - 2026-10-29

### Fixed
- match date-only re-imports to timed events; read Squarespace show times

## [0.74.6] - 2026-10-29

### Fixed
- resolve Wix HtmlComponent embeds for all extractors

## [0.74.5] - 2026-10-28

### Fixed
- retire superseded listings by stored source identity in StaleListingReconciler

## [0.74.4] - 2026-10-27

### Fixed
- detect Prekindle API-callback organizer embeds

## [0.74.3] - 2026-10-27

### Fixed
- fail fetches when HTTP retries are exhausted

## [0.74.2] - 2026-10-27

### Fixed
- don't demote published events from draft-configured flows

## [0.74.1] - 2026-10-26

### Fixed
- catch contained-title same-start duplicates; reuse nearby venues
- refuse to create events that already happened

## [0.74.0] - 2026-10-26

### Added
- accept generic fetch handlers in event_import steps

## [0.73.8] - 2026-10-24

### Fixed
- skip sorting taxonomy archive existence queries

## [0.73.7] - 2026-10-24

### Fixed
- bound get_batch_term_counts fallback memory

## [0.73.6] - 2026-10-23

### Fixed
- title the follow-up form "Add a comment" after rating

## [0.73.5] - 2026-10-23

### Fixed
- title first-review form Rate this show
- strip periods/floor suffixes and add street-type fallback query

## [0.73.4] - 2026-10-23

### Fixed
- optional review text and Post Rating label on first review

## [0.73.3] - 2026-10-23

### Fixed
- word-bound unit strip and numeric street ordinals

## [0.73.2] - 2026-10-23

### Fixed
- Saint/St. and New York City spellings are one city

## [0.73.1] - 2026-10-23

### Fixed
- AI-guessed location fields are not venue identity evidence

## [0.73.0] - 2026-10-23

### Added
- listing badges, in-place unlock, batch read of own ratings

## [0.72.0] - 2026-10-23

### Added
- find-ticketmaster-attractions ability

## [0.71.1] - 2026-10-22

### Fixed
- placeholder stored addresses, plus-sign names, and support-act titles no longer split shows

## [0.71.0] - 2026-10-22

### Added
- show ratings and reviews for past events

## [0.70.0] - 2026-10-22

### Added
- follow artists via attraction_ids

## [0.69.2] - 2026-10-22

### Fixed
- match cross-source shows and venue name variants

## [0.69.1] - 2026-10-22

### Fixed
- store AI title and dedupe venue-phrase titles at a confirmed venue

## [0.69.0] - 2026-10-21

### Added
- match venue, artist and location names in calendar search

## [0.68.2] - 2026-10-21

### Fixed
- recover the local show time from Seated's UTC start instant

## [0.68.1] - 2026-10-16

### Fixed
- restore Forte, Fermentory and Cannon Distillery imports

## [0.68.0] - 2026-10-16

### Added
- venue_tier query filter accepts a list of tiers

## [0.67.4] - 2026-10-15

### Fixed
- keep merged duplicate events trashed on re-import

## [0.67.3] - 2026-10-15

### Fixed
- stop splitting non-US venues on region granularity
- let duplicate cleanup pair punctuation-only title variants

## [0.67.2] - 2026-10-15

### Fixed
- dedup short headliner titles at the same venue and start time
- strip schedule and price noise from imported event titles

## [0.67.1] - 2026-10-14

### Fixed
- resolve typo'd venue names to an existing venue in the same city

## [0.67.0] - 2026-10-14

### Added
- honor an explicit venue_term_id in upsert and expose venue city/state on wp/v2/venue

### Fixed
- read flyer show time as start, not doors-to-show as start/end

## [0.66.10] - 2026-10-14

### Fixed
- skip the taxonomy-archive 404 rewrite on singular requests

## [0.66.9] - 2026-10-14

### Changed
- cover the description_first filter default via an explicit false return

## [0.66.8] - 2026-10-13

### Fixed
- never silently drop the submission publish email

## [0.66.7] - 2026-10-13

### Changed
- run PHPUnit on wp-codebox mdi-native instead of external MySQL

## [0.66.6] - 2026-10-12

### Fixed
- render event info and action buttons before the description

## [0.66.5] - 2026-10-11

### Changed
- drop Homeboy review audit and its baseline

## [0.66.4] - 2026-10-11

### Fixed
- route UTC-converting extractors through EventTimeLocalizer

## [0.66.3] - 2026-10-10

### Fixed
- localize ISO-offset event times to venue time centrally

## [0.66.2] - 2026-10-10

### Fixed
- URL-encode Nominatim queries; keep location on failed forced re-geocode

## [0.66.1] - 2026-10-10

### Fixed
- reject geocode results outside the venue's country/state

## [0.66.0] - 2026-10-09

### Added
- audit and repair venue timezones that contradict location

### Fixed
- derive venue timezone from location, not import data

## [0.65.7] - 2026-10-09

### Fixed
- never store raw UTC offsets as venue timezones

## [0.65.6] - 2026-10-03

### Fixed
- process the job's own image instead of the next file in the shared bucket

## [0.65.5] - 2026-10-03

### Fixed
- use a date-neutral calendar icon instead of the JUL 17 emoji

## [0.65.4] - 2026-10-03

### Fixed
- Fix ISO file modification dates in flyer image selection

## [0.65.3] - 2026-10-02

### Fixed
- match on the upsert's resolved venue term so re-imports stop creating duplicates

## [0.65.2] - 2026-10-01

### Fixed
- stop storing box-office lines as the venue phone

## [0.65.1] - 2026-10-01

### Fixed
- let a site-level owner suppress block Event JSON-LD; emit offset-qualified dates

## [0.65.0] - 2026-10-01

### Added
- render derivable prose sections on event pages

## [0.64.10] - 2026-10-01

### Fixed
- honor curated venue source aliases so corrections survive re-imports

## [0.64.9] - 2026-09-30

### Fixed
- send plain-text titles and venues to calendar apps

## [0.64.8] - 2026-09-26

### Fixed
- guard null Event Details attrs; repair 132 events with corrupted block JSON

## [0.64.7] - 2026-09-24

### Fixed
- render an event's end time and multi-day end date on the single-event page

## [0.64.6] - 2026-09-24

### Fixed
- discard unreconstructable corrupted affiliate redirects at write time

## [0.64.5] - 2026-09-24

### Fixed
- split comparison vs. redirect affiliate-URL decode; harden dedup meta key

## [0.64.4] - 2026-09-24

### Fixed
- make wrong-disposition-id assertion meaningful under single-claim inference

## [0.64.3] - 2026-09-23

### Fixed
- never emit affiliate ticket URL in event JSON-LD offers.url

## [0.64.2] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.64.1] - 2026-09-22

### Fixed
- derive update-event CLI flags from the ability's input schema

## [0.64.0] - 2026-09-22

### Added
- simplify event OG card and make branding a pluggable logo token

## [0.63.6] - 2026-09-21

### Fixed
- stop venue/city text clipping the OG card brand strip

## [0.63.5] - 2026-09-21

### Fixed
- stop destroying array-typed schema fields with a blanket string cast

## [0.63.4] - 2026-09-21

### Fixed
- normalise non-array occurrenceDates before count() to stop HTTP 500s

## [0.63.3] - 2026-09-21

### Fixed
- honour organizer fields on upsert-event promoter assignment

## [0.63.2] - 2026-09-21

### Fixed
- catch title-contract + venue + datetime collisions in fallback dedupe

## [0.63.1] - 2026-09-21

### Changed
- add continuous release pipeline

### Fixed
- decode HTML entities in event ingestion text before storage

## [0.63.0] - 2026-09-19

### Added
- skip term classification for events that already happened

## [0.62.1] - 2026-09-18

### Fixed
- stop writing fabricated series-range ends onto single event occurrences
- resolve calendar multi-day span policy and merge continuations into their date groups

## [0.62.0] - 2026-09-18

### Added
- store canonical ticket URLs, assemble affiliate wrapper at resolve time
- JS-gate affiliate ticket links for Ticketmaster compliance

### Changed
- consolidate remaining event-details block-name literals onto Event_Post_Type::EVENT_DETAILS_BLOCK_NAME
- pay down phpstan lint baseline to zero (issue #767) — round 2

### Fixed
- set EventsMap data-initialized only after listeners attach; add data-machine-map-ready + dataset self-heal
- classify after-midnight same-night ends as single-day in the calendar
- detect and repair affiliate redirects with punctuation-stripped destinations
- stop embedding affiliate ticket URLs in add-to-calendar deeplinks and .ics exports

## [0.61.5] - 2026-09-09

### Fixed
- check venues --report must be optional; drop invalid empty default

## [0.61.4] - 2026-09-09

### Fixed
- align MusicItemExtractor minute guards with phpstan and phpcs
- null-coalesce for the trailing optional minutes group in MusicItemExtractor
- narrow the optional-minutes guard in MusicItemExtractor
- create a distinct venue on geographic conflict instead of dropping the term; conflicts report
- silence extractor notices in embedded-calendar and music-item parsing

## [0.61.3] - 2026-09-09

### Changed
- align assignment groups flagged by phpcs in check venues repair path

### Fixed
- normalize directionals/units/ordinals in address matching; add check venues --apply repair

## [0.61.2] - 2026-09-08

### Fixed
- resolve venue_name flows instead of requiring a pinned venue term
- partial incoming address is not a geographic conflict against a stored street address

## [0.61.1] - 2026-09-08

### Fixed
- let ICS RECURRENCE-ID overrides reach upsert instead of being skipped as duplicates
- select the external MySQL provider instead of Docker (homeboy#14426)

## [0.61.0] - 2026-09-08

### Added
- register closed-vocabulary venue tier term meta with calendar filter dimension

### Changed
- align venue tier constraint assignment

### Fixed
- exclude dead taxonomy_event_type_selection from handler settings

## [0.60.3] - 2026-09-08

### Changed
- pay down phpstan lint baseline (issue #767) — DOM scraper cluster first

### Fixed
- unclamp route fitBounds zoom; scope term-filtered venues API counts to the term
- title guidance describes what a title must do for a reader

## [0.60.2] - 2026-09-07

### Fixed
- keep venue city/country/timezone params exposed when the scraper found only a venue name

## [0.60.1] - 2026-09-07

### Fixed
- empty scraper venue fields no longer overwrite AI-supplied venue city/country

## [0.60.0] - 2026-09-07

### Added
- add Enrichers stage to fill missing start times from detail/ticket pages
- declare venue as a sanitizer-derived config key

## [0.59.0] - 2026-09-07

### Added
- add dry-run-first check stale-listings reconciliation command

### Fixed
- emit today's occurrence, map full venue config, support overnight end times
- sparse handler-config patches no longer wipe venue term meta
- derive timezone on first geocode pass and fall back offline when GeoNames is unavailable

## [0.58.0] - 2026-09-07

### Added
- add closed-vocabulary event_type taxonomy

### Fixed
- use per-event venue names and grace-window years on Bandzoogle artist tour pages

## [0.57.0] - 2026-09-07

### Added
- surface ICS UID and occurrence identity from IcsExtractor

### Fixed
- honor WP_Error contract in geocode search REST controller
- surface ICS CLASS, STATUS, and TRANSP from IcsExtractor

## [0.56.1] - 2026-08-26

### Changed
- bound archive filter inventory queries

## [0.56.0] - 2026-08-25

### Added
- adopt existing canonical event candidates

### Fixed
- honor no-op calendar query filters

## [0.55.18] - 2026-08-25

### Changed
- select hierarchical Calendar buckets efficiently
- prove crash-safe event source retries

## [0.55.17] - 2026-08-25

### Changed
- coalesce Calendar generation churn across imports

### Fixed
- atomically fence Calendar generation publication

## [0.55.16] - 2026-08-24

### Changed
- remove regressive archive count optimization

## [0.55.15] - 2026-08-24

### Changed
- bound hierarchical archive queries

## [0.55.14] - 2026-08-24

### Changed
- bound related event taxonomy candidates
- isolate taxonomy warmer shutdown coverage

## [0.55.13] - 2026-08-24

### Fixed
- register taxonomy warmer shutdown safely

## [0.55.12] - 2026-08-23

### Changed
- warm taxonomy inventories after invalidation

## [0.55.11] - 2026-08-23

### Fixed
- restore clean Events test baseline

## [0.55.10] - 2026-08-23

### Fixed
- keep event date status synchronized

## [0.55.9] - 2026-08-23

### Changed
- bound upcoming taxonomy counts
- bound calendar bucket aggregation

## [0.55.8] - 2026-08-23

### Changed
- declare event import source capabilities

### Fixed
- eliminate event boundary query full scans
- bound duplicate cleanup to reviewed exact matches

## [0.55.7] - 2026-08-21

### Fixed
- preserve explicit past calendar boundaries
- expire calendars at event boundaries
- converge repeated Ticketmaster imports

## [0.55.6] - 2026-08-21

### Fixed
- align upcoming term count semantics
- handle scraper CLI ability errors

## [0.55.5] - 2026-08-19

### Fixed
- attach Ticketmaster claim descriptors
- serve event map runtime locally

## [0.55.4] - 2026-08-14

### Fixed
- prevent early archive map toggle clicks

## [0.55.3] - 2026-08-14

### Fixed
- make REST coordinate sanitizers callback-safe

## [0.55.2] - 2026-08-14

### Fixed
- Fix Squarespace calendar block event discovery
- qualify server-rendered event listings

## [0.55.1] - 2026-08-12

### Fixed
- bound duplicate candidate date queries

## [0.55.0] - 2026-08-10

### Added
- add canonical venue logo contract

### Changed
- use stable Data Machine contracts
- restore managed PHPUnit baseline

### Fixed
- clear release lint findings
- add bounded batch action recovery
- wire calendar empty-state Today recovery

## [0.54.1] - 2026-08-04

### Fixed
- stack single-day calendar events vertically

## [0.54.0] - 2026-07-29

### Added
- expose canonical venue interval overlaps

### Fixed
- reject unrepresentable venue overlap times
- omit invalid Eventbrite end times
- persist canonical event offer fields

## [0.53.1] - 2026-07-28

### Fixed
- parse localized Webflow event listings
- support Eventbrite venue discovery
- use canonical origins for Wix event APIs
- resolve Squarespace summary event collections
- extract semantic WordPress event listings
- recover Tribe events from core REST fallback

## [0.53.0] - 2026-07-28

### Added
- add atomic source-owned event updates

### Fixed
- separate venue ticketing destinations
- wait for complete calendar date ranges

## [0.52.2] - 2026-07-27

### Changed
- make events agent guidance intent-based

### Fixed
- harden map geo synchronization
- guarantee unique calendar control IDs
- make calendar controls accessible
- require authority for map geo sync
- reconcile qualified venue aliases

## [0.52.1] - 2026-07-26

### Fixed
- reconcile stable ticket identity variants

## [0.52.0] - 2026-07-26

### Added
- own canonical venue profile mutations
- add canonical event persistence lifecycle
- allow scoped event upsert authorization

### Changed
- restore managed WordPress runtime parity
- align venue mutation coverage with MySQL
- refresh extractor contracts
- align calendar public contracts
- separate portable calendar contracts
- remove stale artist URL coverage

### Fixed
- preserve event URLs across cleanup
- align audit convention contracts
- restore managed PHPUnit baseline
- install shared ESLint config dependencies
- invalidate calendar caches by generation
- serialize native venue term edits
- preserve datetime parser timezone semantics
- classify nested ESLint dependencies
- recognize specific two-token event titles
- normalize venue mutation hook IDs
- clear Calendar source lint findings
- clear root asset JavaScript lint
- restore nested block ESLint compatibility
- clear EventsMap source lint baseline
- preserve event upsert ability failures
- clear EventDetails source lint findings
- rename reserved venue profile parameter
- align venue assignment formatting

## [0.51.1] - 2026-07-23

### Fixed
- make event source identities time-aware
- serialize canonical event upserts

## [0.51.0] - 2026-07-22

### Added
- expose canonical event upsert ability ([#510](https://github.com/Extra-Chill/data-machine-events/pull/510)) (by Chris Huber)
- publish canonical calendar occurrence contract ([#508](https://github.com/Extra-Chill/data-machine-events/pull/508)) (by Chris Huber)

### Changed
- satisfy release coding standards ([#523](https://github.com/Extra-Chill/data-machine-events/pull/523)) (by Chris Huber)

### Fixed
- make scraper qualification config-aware ([#517](https://github.com/Extra-Chill/data-machine-events/pull/517)) (by Chris Huber)
- preserve Ticketmaster update and retry semantics ([#506](https://github.com/Extra-Chill/data-machine-events/pull/506)) (by Chris Huber)

## [0.50.0] - 2026-07-21

### Added
- support local term IDs in events-by-term

### Changed
- align controller assignments

### Fixed
- harden public event query semantics
- include explicit center in route bounds
- prevent cross-city venue identity collisions
- dedupe Ticketmaster events before fan-out
- preserve event index integrity across mutations
- create calendar table before transactions
- align optimized upcoming boundaries
- avoid PHPUnit run method collision

## [0.49.4] - 2026-07-20

### Fixed
- clamp ongoing event boundaries

## [0.49.3] - 2026-07-20

### Fixed
- preserve scoped boundary parity
- keep filter options in query parity
- synchronize month-grid filter state
- synchronize filters and accessible controls

## [0.49.2] - 2026-07-15

### Changed
- remove consumer coupling from events

## [0.49.1] - 2026-07-14

### Fixed
- retain nightlife scopes after midnight
- correct past calendar date boundaries
- normalize overnight event end dates

## [0.49.0] - 2026-07-13

### Added
- add events-by-term result filter

### Fixed
- resolve remaining phpcs findings (SQL prep, escaping, nonces)

## [0.48.0] - 2026-07-12

### Added
- filter calendar request defaults before parsing

## [0.47.5] - 2026-07-11

### Fixed
- register abilities on wp_abilities_api_init instead of firing outside the action

## [0.47.4] - 2026-07-11

### Changed
- Revert "fix: network-register events-by-term so cross-site lookups resolve (#422) (#439)"

### Fixed
- stop 50mi metro sweep from tagging all events with one city term (#379)
- drop dangling phpunit.xml bootstrap attribute pointing at deleted tests/bootstrap.php
- reject malformed event dates before they coerce to 0000-00-00 + audit command (#395)
- network-register events-by-term so cross-site lookups resolve (#422)
- strip trailing address from venue name so find-or-create dedup works (#433)
- reject pre-selected artist name as a venue value (#434)

## [0.47.3] - 2026-07-10

### Changed
- generalize events-by-artist ability to events-by-term

## [0.47.2] - 2026-07-10

### Fixed
- scoped-count capability + single-day flat-list for location scope pages (#428)

## [0.47.1] - 2026-07-08

### Changed
- split EventUpsert god-class into focused collaborators (#425)
- collapse triple datetime store to block + table (#424)
- delete legacy meta_query dedup cascade — indexed strategy owns all duplicate detection (#423)

## [0.47.0] - 2026-07-06

### Added
- consolidate pre-publish event validation gate at upsert_event (#417)

## [0.46.4] - 2026-07-06

### Fixed
- default automation post author to the network bot account (#207)

## [0.46.3] - 2026-07-05

### Fixed
- drop Ticketmaster test/placeholder payloads (CCPER-*, Standalone Upsell) during import
- log and harden the empty-startDate rejection gate at event upsert (#415)

## [0.46.2] - 2026-07-05

### Changed
- use review audit command

### Fixed
- strip generic content-writing tools from events AI steps

## [0.46.1] - 2026-07-05

### Fixed
- cap scraped ICS recurrence horizon and per-scrape event count

## [0.46.0] - 2026-07-04

### Added
- add cross-site events-by-artist LIST ability
- make Event Details block tense-aware (expose timing + adapt past-event CTAs)
- add generic Seated tour-widget extractor + reusable bot-blocked-host guard helpers

### Changed
- remove artist-URL-import subsystem (moved to extrachill-events #200)
- scrub Extra Chill identity from executable code (layer purity)
- route event dates through a single validating chokepoint

## [0.45.0] - 2026-06-27

### Added
- add filter for Add-to-Calendar toggle classes + ticket-button token fallbacks

### Changed
- delete dead Taxonomy/Helper class and dead PageBoundary methods

## [0.44.1] - 2026-06-27

### Fixed
- guard MultiDayResolver against malformed placeholder dates
- downgrade dead-DNS scraper sources to a single warning signal
- make Ticketmaster HTTP 429 spike-arrest non-fatal with backoff

## [0.44.0] - 2026-06-20

### Added
- ancestor rollup mode for get-upcoming-counts

### Changed
- use pre-increment in rollup ancestor walk

## [0.43.0] - 2026-06-20

### Added
- feat(events-map): add opt-in collapsible/expandable capability (#376)

### Changed
- style(events-map): polish collapsed toggle with pin glyph and accent tint

### Fixed
- never geocode a context-free bare street as a fallback
- fix(events-map): clamp emoji pin size so markers can't balloon
- honor more-info button-class filter on load-more events
- honor badge-class filters on load-more events
- fall back instead of zeroing results when geo radius matches no venues

## [0.42.0] - 2026-06-19

### Added
- add optional in-block time-scope preset chips to the filter bar

## [0.41.0] - 2026-06-16

### Added
- register reflected AGENTS.md section for the events CLI surface

## [0.40.9] - 2026-06-13

### Fixed
- remove stale skip_item references; describe behavior not tool name
- broaden junk-title guard to dedup markers and control characters
- add check orphan-pipelines repair command for empty pipeline_config (#363)
- block AI web_fetch to bot-blocked ticketing domains (#362)
- stop hardcoding AI model in approved artist pipelines
- stop Load More from killing its own button on append

## [0.40.8] - 2026-06-06

### Fixed
- bind job_id context to upsert_event tool so event writes succeed (#2560)

## [0.40.7] - 2026-06-01

### Fixed
- tighten low-density calendar day layout so 1-2 event days stop looking puffy

## [0.40.6] - 2026-06-01

### Fixed
- add generic scope_token passthrough so consumer scoping survives REST

## [0.40.5] - 2026-06-01

### Fixed
- skip taxonomy 404 prevention on feed queries to avoid fields=ids fatal

## [0.40.4] - 2026-05-31

### Changed
- delegate name normalization to canonical core resolver

### Fixed
- refuse upserting events with a "Rejected:" title

## [0.40.3] - 2026-05-30

### Changed
- phpcbf auto-fix array/statement alignment (refs #332)

### Fixed
- serve 200 on all paginated event XML sitemap pages

## [0.40.2] - 2026-05-30

### Fixed
- re-hydrate Load More after dynamic content swaps

## [0.40.1] - 2026-05-27

### Fixed
- revert #309 chrome density pass, keep single-row + gap-chip (closes #329)

## [0.40.0] - 2026-05-27

### Added
- feat(events-map): add data_machine_events_map_venues filter on the final venue array
- apply data_machine_events_calendar_query_args filter in active code path
- feat(events-map): add data_machine_events_map_query_args filter hook
- feat(event-submission): URL-based artist tour import — auto-create artist-scoped pipeline
- replace pagination with Load More button (closes #314, Phase 2 of #298)
- feat(events-map): tour-route mode with chronological polyline (refs #310)
- month-grid display mode (closes #318)
- feat(event-details): add-to-calendar dropdown (Google / Outlook.com / .ics) (closes #312)
- scope UpcomingCountAbilities by a filter taxonomy/term pair
- add data-only REST response schema (phase 1 of #298)

### Changed
- consolidate Nominatim HTTP into NominatimClient helper
- tighten date-group + time-gap chrome on sparse archives

### Fixed
- fix(events-map): rename tourRouteMode → chronologicalRouteMode (closes #326)
- orphan-venues count_refreshed persists via direct wpdb update + cache invalidation
- tighten AS + jobs windows for high-volume events site
- harden REST swap endpoints so direct navigations never surface raw JSON
- past events button must build URL from clean baseline, not polluted window.location.search

## [0.39.1] - 2026-05-23

### Changed
- replace ec_is_team_member with filterable cap (closes #294)

## [0.39.0] - 2026-05-21

### Added
- feat(chat-tools): add delete_event tool for trashing wrong-venue duplicates
- feat(chat-tools): add move_event primitive with venue-change audit trail

### Changed
- adopt AbilityPermissions::canWrite() helper in move-event ability

### Fixed
- allow team-member contributors to use event/venue write abilities

## [0.38.0] - 2026-05-19

### Added
- audit + repair venue terms with missing addresses or orphan status

## [0.37.3] - 2026-05-18

### Fixed
- fix(venue-merge): require name similarity on address-based clusters

## [0.37.2] - 2026-05-18

### Fixed
- fix(venue-dedup): normalize ampersand/HTML-entity/apostrophe in names + strip suite suffixes from addresses + migration CLI

## [0.37.1] - 2026-05-18

### Fixed
- zero badge bottom-margin in low-density day groups for inline alignment

## [0.37.0] - 2026-05-18

### Added
- SquarespaceExtractor handles Summary/User-Items-List collection-ID deref + single-event-detail pages
- WordPressGenericExtractor for WP sites without The Events Calendar (Tribe) plugin

### Fixed
- sync block.json versions on release so style/script changes bust caches

## [0.36.0] - 2026-05-18

### Added
- collapse low-density day groups to a single-row card layout

## [0.35.3] - 2026-05-18

### Changed
- migrate submission notification to datamachine/send-email (closes #267)

## [0.35.2] - 2026-05-18

### Fixed
- show upcoming event count in map venue popups instead of lifetime total

## [0.35.1] - 2026-05-16

### Fixed
- fix(test-event-scraper): restore correct extraction count in qualify path

## [0.35.0] - 2026-05-16

### Added
- Bandzoogle handler for indie venues using Bandzoogle CMS

### Fixed
- JsonLdExtractor handles all schema.org Event shapes

## [0.34.0] - 2026-05-16

### Added
- detect + agent-resolve merged-bill duplicate events

## [0.33.0] - 2026-05-14

### Added
- expose event source inventory capabilities

### Fixed
- Squarespace timezone regex cannot match nested context JSON
- address-aware venue resolution in event dedup strategy

## [0.32.2] - 2026-05-10

### Changed
- skip geo-radius haversine when archive_taxonomy=venue (#247)
- cache calendar REST responses, aggressive TTL for past=1 (#246)

## [0.32.1] - 2026-05-10

### Fixed
- add venue/promoter accessor functions to public API

## [0.32.0] - 2026-05-10

### Added
- public API for downstream consumers

## [0.31.5] - 2026-05-09

### Changed
- calendar block file layout cleanup (#239)
- CalendarRequest value object dedups request shape (#236)
- single helper for calendar REST URL/param construction (#237)
- WeakMap instance guard + delegated pagination listener (#238)

### Fixed
- canonical JSON Schema for handler tool registrations

## [0.31.4] - 2026-05-09

### Changed
- use fresh candidate collector for event prefilters

### Fixed
- single-owner module lifecycle on calendar content swaps (#233)
- convert chat tools to canonical JSON Schema for DM 0.106.1

## [0.31.3] - 2026-05-04

### Fixed
- scope calendar progressive day-loader to caller date range

## [0.31.2] - 2026-05-04

### Fixed
- handle Eventbrite recurring/series events with nextAvailableSession

## [0.31.1] - 2026-05-02

### Fixed
- declare array items for upsert_event tool to satisfy OpenAI strict mode
- flatten category slugs for WP 7.0 compatibility

## [0.31.0] - 2026-04-25

### Added
- late-night cutoff for calendar bucketing

## [0.30.1] - 2026-04-25

### Changed
- collapse meta-write helpers onto MergeTermMetaAbility
- collapse find_or_create_promoter onto ResolveTermAbility::resolve()

### Fixed
- coerce findExistingEventViaAbility null to 0 for buildEventData

## [0.30.0] - 2026-04-25

### Added
- feat(og-card): register event OG card template with Data Machine

## [0.29.4] - 2026-04-25

### Changed
- GROUP BY dates + skip posts join in calendar/taxonomy counts

## [0.29.3] - 2026-04-23

### Changed
- delegate create/update/no_change to DM core upsert-post ability
- disable homeboy autofix

## [0.29.2] - 2026-04-20

### Fixed
- Fix event dedup falsely matching recurring series as duplicates

## [0.29.1] - 2026-04-19

### Changed
- rename executeUpdate() → executeUpsert() to match renamed base class

## [0.29.0] - 2026-04-19

### Added
- add multi-artist showcase pattern to WeeblyExtractor
- migrate from flat 'datamachine' category to semantic subcategories

### Changed
- align EventUpsert with renamed `upsert` step type

### Fixed
- cap unbounded calendar queries at 500 posts, enable progressive rendering in REST API

## [0.28.0] - 2026-04-12

### Added
- add WeeblyExtractor for repeating text block event listings
- add Wix Events API fallback when warmup data is empty

### Changed
- restrict homeboy to audit-only (no refactor/autofix)

## [0.27.2] - 2026-04-10

### Fixed
- Fix MetaSyncAbilities unbounded query and add query-events logging

## [0.27.1] - 2026-04-09

### Changed
- Ignore homeboy build metadata
- Add Sofar Sounds GraphQL extractor

### Fixed
- Fix multi-currency price formatting

## [0.27.0] - 2026-04-02

### Added
- add datamachine_get_event_timing() core primitive

## [0.26.3] - 2026-03-31

### Fixed
- Fix Wix HtmlComponent resolution to check all features URLs

## [0.26.2] - 2026-03-31

### Changed
- Add VenuePilot extractor for GraphQL-based event scraping
- Migrate ability callbacks to WP_Error, fix slug prefix inconsistency

## [0.26.1] - 2026-03-29

### Fixed
- Fix ICS timezone parsing for malformed feeds and add Dice.fm country filter

## [0.26.0] - 2026-03-29

### Changed
- Limit event post revisions to 2 to prevent table bloat
- Add GenericHtmlEventsExtractor for custom WordPress event listings
- Remove .homeboy-build/ from tracking, add to gitignore
- Remove copilot-instructions.md — CLAUDE.md is the agent guide
- Rename meta-storage.php → event-dates-sync.php, remove copilot instructions
- Add global datamachine_get_event_dates() alias

### Fixed
- Fix GenericHtmlEventsExtractor: container regex and canExtract
- add use statement for GenericHtmlEventsExtractor
- Fix SquarespaceExtractor: probe common event collection paths
- Fix NocodeflowExtractor: use display text for time, not data-date

## [0.25.0] - 2026-03-28

### Added
- add EventbriteExtractor for organizer page scraping

### Changed
- Add Nocodeflow and Showare extractors for new market coverage
- Reduce cluster aggressiveness: radius 40→25, disable at zoom 14 instead of 16
- Optimize map block: marker clustering, SQL bounds filtering, marker diffing, API limit
- Centralize event date queries into UpcomingFilter + eliminate SQL_CALC_FOUND_ROWS
- Prevent canonical redirect from stripping ?paged on taxonomy archives

### Fixed
- Fix Showare extractor cookie handling to use wp_remote_retrieve_cookies
- Fix JSON API paginator failing to advance past page 2
- Fix pagination 404 on discovery and taxonomy archive pages
- add datamachine_event_taxonomy_processed action after taxonomy assignment
- JsonLdExtractor and MicrodataExtractor now return ALL events

## [0.24.3] - 2026-03-26

### Fixed
- remove theme-specific breakout class from event details

## [0.24.2] - 2026-03-26

### Fixed
- use shared full-width breakout for event details

## [0.24.1] - 2026-03-25

### Changed
- standardize on item_identifier for processed item dedup key

## [0.24.0] - 2026-03-23

### Added
- pre-AI event dedup gate skips AI when event already exists

### Changed
- denormalize post_status into event_dates to eliminate posts table JOIN
- add concurrency group to cancel stale PR runs

## [0.23.0] - 2026-03-23

### Added
- add query-events ability as single event query primitive
- replace event datetime postmeta with dedicated event_dates table

### Changed
- cache get_lastpostmodified to avoid slow query on high-write sites
- remove CAST(AS DATETIME) and eliminate double postmeta JOINs
- blocks declare their own style dependencies via block.json

### Fixed
- stop flushing entire transient group on every event save
- enqueue root CSS from calendar render.php for archive pages

## [0.22.1] - 2026-03-23

### Fixed
- update calendar block version for CSS cache busting

## [0.22.0] - 2026-03-23

### Added
- add upcoming event counts ability for badge count optimization

### Fixed
- sync readme.txt stable tag to 0.21.0
- sync version constant to 0.21.0
- harden venue dedup with normalized name matching and unified creation path

## [0.21.0] - 2026-03-23

### Added
- progressive day-level calendar rendering: server renders first day only, subsequent days load via REST on scroll
- `day-loader.ts` client module: prefetches all deferred days immediately on page load, IntersectionObserver gates DOM injection
- progressive rendering spec at `docs/progressive-calendar-rendering.md`

### Changed
- `PageBoundary::compute_unique_event_dates()` uses `DATE()` in SQL and drops post IDs — cold query ~960ms → ~500ms with full multi-day expansion preserved
- `prevent_taxonomy_archive_404` reduced to `posts_per_page=1, fields=ids, no_found_rows=true` — results were never displayed
- `CalendarAbilities` accepts `progressive` param for partial hydration (first day only)
- homepage HTML payload reduced from 4,949 KB to 693 KB (86%), DOM nodes from 9,526 to 1,704

## [0.20.0] - 2026-03-22

### Added
- add month-heading schedule block selector for text-based venue calendars
- add HTML section selectors for div.show, div.event, show-details, show-card patterns

### Changed
- centralize upcoming/past date filter into DateFilter utility
- drop cron schedule — push to main covers release

### Fixed
- handle multi-element date patterns in WebflowExtractor (fixes #140)
- calendar query and taxonomy counts use start_datetime as primary
- stop fabricating identical end datetime when no real end time exists

## [0.19.0] - 2026-03-21

### Added
- add cron and manual dispatch triggers for automated releases
- migrate to homeboy-action v2 convention-driven CI

### Changed
- Notify submitters when their event is published

### Fixed
- resolve merge conflict with main

## [0.18.0] - 2026-03-20

### Added
- migrate to homeboy-action v2 convention-driven CI
- add ShowtimeExtractor for convention center CMS (Classic Center, Akins Ford Arena)

### Changed
- Replace postmeta LIKE scans with PostIdentityIndex for event dedup
- Attribute event submissions to the submitting user

### Fixed
- Fix taxonomy archive pagination 404 on shared taxonomies
- Fix duplicate method declarations in DuplicateDetectionAbilities
- advisory lock on upsert to prevent cross-flow duplicate events

## [0.17.2] - 2026-03-19

### Changed
- replace N+1 meta queries with single SQL join in date index

## [0.17.1] - 2026-03-18

### Changed
- skip full post hydration for single-day events in pagination

## [0.17.0] - 2026-03-18

### Added
- add Webflow CMS extractor for venue event pages

## [0.16.3] - 2026-03-18

### Fixed
- require startTime in upsert tool + revert sentinel time suppression

## [0.16.2] - 2026-03-18

### Fixed
- harden cross-source dedup + add clean-duplicates CLI

## [0.16.1] - 2026-03-18

### Fixed
- MusicItemExtractor::resolveUrl() visibility must match parent

## [0.16.0] - 2026-03-18

### Added
- default max_items to unlimited for event import handlers

## [0.15.2] - 2026-03-18

### Changed
- deduplicate shared utilities across web scraper extractors

### Fixed
- structured data extractors now paginate instead of returning on first page
- improve multi-day event display and sort order

## [0.15.1] - 2026-03-16

### Fixed
- harden low-confidence event dedupe

## [0.15.0] - 2026-03-16

### Added
- map Dice FM event prices

### Changed
- centralize free event price formatting

### Fixed
- correct homeboy.json — id is data-machine-events, fix version patterns
- sync readme.txt stable tag to 0.14.2

## [0.14.2] - 2026-03-09

### Fixed
- Update all 8 chat tool `registerTool()` calls for Data Machine 0.39.0 compatibility

## [0.14.1] - 2026-03-03

### Fixed
- Fix user location blue dot not appearing on Near Me page initial geolocation (race condition)

## [0.14.0] - 2026-03-03

### Changed
- Bump to 0.14.0 — batch fan-out handler migration is a breaking change, not a patch

## [0.13.4] - 2026-03-03

### Added
- batch multi-return + dedup_key migration for all event handlers
- migrate event handlers from storeEventContext to _engine_data metadata

### Changed
- migrate event handlers to dedup_key metadata convention
- convert all event handlers to raw array returns for batch fan-out

### Fixed
- remove stale nonce from public venue/geocode API requests
- mobile map scroll trap and border-radius
- ability output validation errors for calendar and venues
- Convert all event handlers to raw array returns for batch fan-out
- Migrate event handlers to dedup_key metadata and _engine_data for batch fan-out
- Listen for external content-updated event to re-init lazy render and carousel
- Fix ability output validation errors for calendar and venues
- Fix mobile map scroll trap and border-radius
- Fix stale nonce from public venue/geocode API requests

## [0.13.3] - 2026-03-01

- feat: re-init lazy render and carousel on external content-updated event for client-side scope switching

## [0.13.2] - 2026-03-01

### Fixed
- REST API namespace restored to `datamachine/v1` — the rename incorrectly changed it to `data-machine/v1` in the Calendar JS API client and taxonomy filter template
- Renamed CSS classes, block names, and post type from `datamachine-events` to `data-machine-events` across all source files

## [0.13.1] - 2026-02-28

### Fixed
- Multi-day event continuation display: shows "Feb 27 – Mar 1" date range instead of misleading "All Day through Mar 1"
- Removed confusing ↳ arrow pseudo-element on continuation event items
- WP_Error crash in health-check command when timezone or meta-sync abilities return errors

### Added
- `check-duration` CLI command for detecting events with abnormal date spans

## [0.13.0] - 2026-02-28

### Added
- Public venue REST endpoint (`GET /datamachine/v1/events/venues`) for map rendering with geo proximity and bounds filtering
- Events-map block rewritten as headless React/TypeScript component with Leaflet bundled via webpack
- Two map loading modes: static (server-rendered venues, zero REST calls) and dynamic (fetches on pan/zoom)
- Events-map block emits `datamachine-map-bounds-changed` custom events for inter-block communication
- Unicode dash normalization in dedup — en dash, em dash, and other variants now match ASCII hyphen
- Affiliate ticket URL unwrapping for dedup comparison (affiliate links preserved in storage)
- `datamachine_extract_ticket_identity()` and `datamachine_unwrap_affiliate_url()` utility functions
- Venue-agnostic fuzzy title+date matching as 4th dedup strategy
- Fuzzy venue name comparison and slug-based venue term lookup fallback in dedup

### Fixed
- Multi-day events showing past days on calendar (e.g. Feb 27 entry for ongoing Feb 27-Mar 1 festival)
- Multi-day events excluded from paginated calendar pages when start date precedes page boundary
- PSR-4 autoload fatal: `inc/blocks/` renamed to `inc/Blocks/` to match namespace casing on Linux
- Cross-source duplicate detection failing on venue name mismatches and missing venue-agnostic fallback
- Duplicate events from unicode dash variants in titles (e.g. `-` vs `–`)
- Duplicate events from affiliate vs direct ticket URLs for same Ticketmaster event

### Changed
- Calendar block frontend migrated from JavaScript to TypeScript
- Events-map block: vanilla JS IIFE replaced with React/TypeScript, Leaflet bundled instead of CDN
- Leaflet CDN assets only enqueued for event-details block (events-map bundles its own)

### Removed
- `assets/js/events-map.js` — replaced by React/TypeScript `frontend.tsx`
- `PostTrackingTrait` usage in EventUpsert — tracking now automatic in base handler
- Dead code: unused `state.ts` module, `NominatimResult` type

## [0.12.8] - 2026-02-13

### Fixed
- Fix CACHE_PREFIX not available in Cache_Invalidator due to PSR-4 autoloading not loading namespace constants across files — promote to class constant on Calendar_Query

## [0.12.7] - 2026-02-12

### Changed
- Rewrite README for accessibility, move technical details to AGENTS.md

### Fixed
- Fix CACHE_PREFIX double-definition warning in Calendar namespace

## [0.12.6] - 2026-02-03

### Fixed
- instruct AI to parse times from event title/description

## [0.12.5] - 2026-02-03

### Fixed
- Fix DuskFmExtractor timezone handling - treat times as local, not UTC

## [0.12.4] - 2026-02-03

### Added
- Add DuskFmExtractor for Dusk.fm/BeatGig venue calendars with embedded script detection

### Changed
- Internal improvements

### Fixed
- Fix timezone field not displaying in scraper test output

## [0.12.3] - 2026-02-03

### Fixed
- Fix 11:59 PM sentinel end time leaking into calendar display

## [0.12.2] - 2026-01-31

### Changed
- Sync block versions to 0.12.1

## [0.12.1] - 2026-01-31

### Fixed
- Fix carousel viewport class using CSS media query instead of timing-sensitive measurements

## [0.12.0] - 2026-01-30

### Added
- Add VisionExtractor as final fallback for Universal Web Scraper
- Add ImageCandidateFinder for scoring potential event flyer images
- Add VisionExtractionProcessor for AI vision API integration
- Support multi-event flyers in vision extraction
- Add SquareOnlineExtractor for Square Online sites (*.square.site) - parses __BOOTSTRAP_STATE__ JSON to find embedded images for vision extraction

### Changed
- Refactor VisionExtractionProcessor to align with Data Machine architecture - removes direct AI API calls, stores image to persistent storage, delegates AI processing to pipeline AI step

## [0.11.5] - 2026-01-29

### Changed
- Replace error_log calls with centralized Monolog integration

### Fixed
- Fix RHP Events extractor time parsing for The Grey Eagle

## [0.11.4] - 2026-01-28

### Added
- Add CLI test commands for Ticketmaster and Dice FM handlers

### Changed
- Remove dead show* attributes, always fire price hook

## [0.11.3] - 2026-01-28

### Changed
- Add meta sync detection and repair via Abilities API

## [0.11.2] - 2026-01-28

### Changed
- Refactor UniversalWebScraper pagination into dedicated classes

### Fixed
- Fix undefined CACHE_PREFIX constant in Cache_Invalidator

## [0.11.1] - 2026-01-27

### Changed
- Add JSON API pagination for WordPress REST event endpoints

### Fixed
- Fix lazy-loaded button classes not respecting filter hook

## [0.11.0] - 2026-01-27

### Added
- Calendar block transient caching for event queries with automatic invalidation on event/taxonomy changes
- Lazy rendering for horizontal scroll carousels - renders first 5 events, hydrates rest via IntersectionObserver
- Skeleton shimmer animation for placeholder event cards during lazy load

## [0.10.19] - 2026-01-27

### Changed
- Revert date filter to text input (reverts de37727)

## [0.10.18] - 2026-01-27

### Changed
- Replace date range text input with calendar icon button

## [0.10.17] - 2026-01-27

### Changed
- Consolidate `test-scraper` and `test-scraper-url` CLI commands into single `test-event-scraper` command

## [0.10.16] - 2026-01-27

- Add ticketUrl field to scraper test ability and CLI output

## [0.10.15] - 2026-01-27

- Fix JSON-LD extractor missing ticket URL from Eventbrite and other sources that store URL at event level

## [0.10.14] - 2026-01-27

### Fixed
- Fix double-cleaning bug in Universal Web Scraper

## [0.10.13] - 2026-01-27

### Changed
- Migrate chat tools to BaseTool architecture

## [0.10.12] - 2026-01-27

### Fixed
- fix scraper test CLI to show errors before exit

## [0.10.11] - 2026-01-26

### Fixed
- Fix ticket URL normalization to preserve affiliate identity params

## [0.10.10] - 2026-01-26

### Changed
- Integrate with unified system health check ability
- Add UTF-8 encoding fix and health check detection
- Update required WordPress version to 6.9 for Abilities API support

## [0.10.9] - 2026-01-26

### Changed
- Add centralized PriceFormatter utility and improve AI price guidance
- Display occurrence dates in Event Details block

### Fixed
- Fix lint alignment and Yoda conditions

## [0.10.8] - 2026-01-26

### Fixed
- Recurring event occurrence filtering now excludes past dates when show_past is false

## [0.10.7] - 2026-01-25

- Style tweak in event details block frontend CSS

## [0.10.6] - 2026-01-25

- Fixed hook placement for data_machine_events_after_price_display to render inside .event-price div

## [0.10.5] - 2026-01-25

### Changed
- Add defensive registration pattern to all Abilities for late-loading compatibility

## [0.10.4] - 2026-01-25

### Added
- Action hook after price display for extensibility (data_machine_events_after_price_display)

## [0.10.3] - 2026-01-24

### Fixed
- Fix ICS date-only events to leave time fields empty for agent parsing

## [0.10.2] - 2026-01-24

### Added
- Test coverage for EventIdentifierGenerator with title matching scenarios

### Fixed
- Duplicate event detection now uses rightmost delimiter for title extraction, fixing false negatives when titles contain multiple delimiters

## [0.10.1] - 2026-01-21

- Refactor calendar system to Abilities API: consolidate duplicated logic from render.php and REST controller into CalendarAbilities, migrate frontend from AJAX to URL navigation

## [0.10.0] - 2026-01-21

- Add occurrenceDates attribute for recurring events with specific display dates
- Add occurrenceDates support in AI tools (EventSchemaProvider, EventUpsert, EventUpdateAbilities)
- Add occurrenceDates to UpdateEvent CLI command
- Fix calendar pagination to filter occurrence dates to page boundaries

## [0.9.18] - 2026-01-21

- Calendar query improvements and Craftpeak extractor updates

## [0.9.17] - 2026-01-19

### Added
- Squarespace User Items List support in SquarespaceExtractor for sites using custom list blocks instead of native Events collection
- Centralized time parsing methods in BaseExtractor: `parseTimeString()` and `extractTimeFromText()`

### Changed
- Consolidated duplicate time parsing logic from BandzoogleExtractor, CraftpeakExtractor, TimelyExtractor, and SquarespaceExtractor into shared BaseExtractor methods

## [0.9.16] - 2026-01-19

- Fixed: ICS feed timezone parsing - events now display in correct local time instead of being offset by timezone difference
- Added: BatchTimeFixAbilities for batch correction of events with systematic timezone issues

## [0.9.15] - 2026-01-19

### Changed
- Refactor EventHealthCheck and UpdateEvent to Abilities pattern - CLI and chat tools now share business logic via EventHealthAbilities and EventUpdateAbilities

## [0.9.14] - 2026-01-19

### Added
- GetVenueEvents WP-CLI command wrapping EventQueryAbilities
- EventQueryAbilities for venue event queries with filtering

### Fixed
- Code style and escape-i18n fixes across 91 files

## [0.9.13] - 2026-01-19

- Fixed ICS parser dependency missing from production builds

## [0.9.12] - 2026-01-18

### Removed
- Removed deprecated ICS Calendar, Eventbrite, and DoStuff Media API handlers
- Removed migrate-handlers CLI command after completing all handler migrations

## [0.9.11] - 2026-01-18

### Fixed
- Fixed migrate-handlers command to use FlowAbilities API and correct database structure

## [0.9.9] - 2026-01-18

- Added: next_day_cutoff setting for multi-day event detection
- Added: TimezoneAbilities system with find/fix event timezone tools
- Merged: ICS Calendar handler into Universal Web Scraper
- Merged: DoStuff Media API into Universal Web Scraper
- Deprecated: Eventbrite handler (migrates to Universal Web Scraper via JsonLdExtractor)
- Fixed: migrateDoStuffMediaApi method call in MigrateHandlersCommand

## [0.9.8] - 2026-01-17

### Added
- ICS Calendar Migration to Universal Web Scraper
- WP-CLI Migration Tool for Handler Deprecation
- DoStuff Media API Extractor

Created DoStuffExtractor to parse DoStuff Media JSON feeds (Waterloo Records, Do512, etc.). Extracts complete event data including venue coordinates, pricing, artist information, and image URLs. Handles event_groups structure and normalizes all fields to standard event format.

Created MigrateHandlersCommand WP-CLI tool to migrate flows from deprecated handlers to their replacements. Supports ICS Calendar to Universal Web Scraper migration with dry-run mode for safe testing and automatic configuration field mapping.

Created IcsExtractor to parse raw ICS feed content, supporting Tockify, Google Calendar, Apple Calendar, and any standard ICS/iCal feed. Extractor handles timezone detection and venue data extraction from ICS location fields.

### Changed
- Universal Web Scraper Documentation Updates
- Repository Documentation Alignment
- MigrateHandlersCommand Expansion
- MigrateHandlersCommand Eventbrite Support

Expanded migration command to support Eventbrite handler migrations. Added migrateEventbrite() method with 1:1 configuration field mapping from organizer_url to source_url.

Expanded migration command to support DoStuff Media API handler migrations. Added migrateDoStuffMediaApi() method with 1:1 configuration field mapping from feed_url to source_url.

Updated universal-web-scraper-test-command.md with ICS feed support documentation. Added ICS Calendar Feed Support section with examples for Tockify, Google Calendar exports, and migration command usage.

### Deprecated
- ICS Calendar Handler Deprecation
- DoStuff Media API Handler Deprecation
- Eventbrite Handler Deprecation
- Add TimezoneAbilities system with find_broken_timezone_events and fix_event_timezone abilities. EventsHealthCheck now uses abilities as primitives for timezone checking.

Added deprecation notices to Eventbrite handler and settings classes. Existing flows using Eventbrite continue to work but should migrate to Universal Web Scraper using MigrateHandlersCommand. Note: Eventbrite is already handled by JsonLdExtractor in Universal Web Scraper - no new extractor code needed.

Added deprecation notices to DoStuffMediaApi handler and settings classes. Existing flows using DoStuff Media API continue to work but should migrate to Universal Web Scraper using MigrateHandlersCommand.

Added deprecation notices to IcsCalendar handler and settings classes. Existing flows using ICS Calendar continue to work but should migrate to Universal Web Scraper using MigrateHandlersCommand.

## [0.9.7] - 2026-01-16

- Add `next_day_cutoff` setting for multi-day event detection - events ending before this time (default 5:00 AM) on the following day are treated as single-day events.
- Add Calendar Display Settings section to admin settings page.
- Add `data-machine-events settings` WP-CLI command for managing plugin settings.

## [0.9.6] - 2026-01-15

- Add `late_night_time` and `suspicious_end_time` health check categories to `event_health_check` tool.

## [0.9.5] - 2026-01-15

- Calendar groups multi-day events across their full date range.
- Calendar UI adds multi-day labels and continuation styling.
- Event import stores core fields in engine data to prevent AI overrides.
- Venue address formatting reuses preloaded venue data.
- Remove Status_Detection admin file.
- Rename AGENTS.md to CLAUDE.md.

## [0.9.4] - 2026-01-15

- Add published_before/published_after filters to GetVenueEvents tool.
- Improve venue health checks with website detection.

### Fixed
- **Event Details Block Description** - Fixed InnerBlocks content being stripped when saving
  - Changed `save()` function from returning `null` to returning `<InnerBlocks.Content />` wrapped in block props
  - Description content with formatting (line breaks, headings, lists, etc.) now persists correctly through save/edit cycles
  - Expanded allowed blocks to include: paragraph, heading, image, list, quote, gallery, video, audio, embed, separator, spacer, columns, column, group, freeform, and html blocks

### Added
- **Documentation Alignment** - Comprehensive documentation updates for v0.3.5
  - Added Google Calendar integration documentation with calendar ID/URL utilities
  - Added ColorManager system documentation with CSS custom properties integration
  - Added EventIdentifierGenerator utility documentation with normalization examples
  - Updated file structure documentation to reflect current architecture

## [0.9.3] - 2026-01-08

### Added
- **Venue Health Check Website Detection**: Enhanced `VenueHealthCheck` AI tool to detect data quality issues related to venue websites.
  - Added detection for missing venue websites.
  - Implemented suspicious website detection that flags ticket platform URLs (Eventbrite, Ticketmaster, Dice, etc.) or event-specific paths (`/event/`, `/tickets/`) mistakenly stored in the venue website field.
  - Added sorting for missing and suspicious website categories by event count.
  - Updated tool metadata and response messages to surface these new health indicators to the AI.

## [0.9.2] - 2026-01-08

### Fixed
- **Universal Web Scraper HTML Fallback Logging**: Updated `DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper::extract_raw_html_section()` to log via `ExecutionContext` (and updated the call site), keeping scraper diagnostics consistent during AI HTML fallback extraction.

## [0.9.1] - 2026-01-08

### Fixed
- **Nullable Job Id Handling**: Updated `DataMachineEvents\Steps\EventImport\EventEngineData::storeVenueContext()` to accept a nullable `$job_id` (`?string`) so handler callers can pass null without triggering a PHP type error; value is still cast to int and ignored when invalid.

## [0.9.0] - 2026-01-08

### Changed
- **ExecutionContext Handler Refactor**: Updated Event Import handlers (`DiceFm`, `DoStuffMediaApi`, `Eventbrite`, `EventFlyer`, `IcsCalendar`, `SingleRecurring`, `Ticketmaster`) and the Universal Web Scraper (`UniversalWebScraper`, `StructuredDataProcessor`, `EventSectionFinder`) to use `ExecutionContext` for logging, processed item tracking, flow/pipeline ids, and engine data storage.
- **Engine Data Storage**: Replaced direct `datamachine_merge_engine_data()` calls with `ExecutionContext::storeEngineData()` in the Ticketmaster handler and structured scraper pipeline.
- **WP-CLI Scraper Flow Id**: Updated `Cli\UniversalWebScraperTestCommand` to use `'direct'` flow id when calling `get_fetch_data()`.

## [0.8.42] - 2026-01-07

### Changed
- **WP-CLI Scraper Test Command Simplification**: Updated `Cli\\UniversalWebScraperTestCommand` to run without job creation or upsert options, generating a `cli_test_*` flow step id internally and focusing output on a single packet’s extraction metadata, event payload shape (structured vs `raw_html`), venue/address coverage warnings, and captured `datamachine_log` warnings.

## [0.8.41] - 2026-01-07

### Added
- **Craftpeak/Arryved Extractor**: Added `Steps\\EventImport\\Handlers\\WebScraper\\Extractors\\CraftpeakExtractor` to extract events from Craftpeak/Arryved "Label" theme sites by parsing `/event/{slug}-{YYYY-MM-DD}/` style listings and normalizing title/date/time/image + page-level venue fields.

### Changed
- **Universal Web Scraper Priority**: Updated `UniversalWebScraper` extractor priority to include the Craftpeak/Arryved extractor in the structured extraction pipeline.
- **WP-CLI Scraper Diagnostics**: Enhanced `Cli\\UniversalWebScraperTestCommand` output to report venue/address field coverage (structured vs HTML fallback) and surface warnings when venue metadata is incomplete.

## [0.8.40] - 2026-01-07

### Changed
- **Remove Ticket URL Migration Notice**: Removed `DataMachineEvents\\Admin\\TicketUrlMigration` and its instantiation from `DATAMACHINE_Events::init()` now that the one-time backfill flow is no longer needed.
- **Schema Tool Guidance for Titles**: Updated the AI schema tool parameter description for `Core\\EventSchemaProvider` `title` to emphasize using `original_title` when it is clear, and to rewrite when the scraped title is low quality (ALL CAPS, emojis, dates, formatting).
- **Free Show Price Detection**: Expanded Event Details price CTA logic to treat "no cover" as a non-ticket price alongside "free" and "tbd".
- **Build Output Directory**: Updated `build.sh` to output the packaged plugin into `build/` instead of `dist/`.

## [0.8.39] - 2026-01-07

### Added
- **Ticket URL Indexing Migration**: Added `DataMachineEvents\Admin\TicketUrlMigration`, a one-time admin-triggered migration that backfills `_datamachine_ticket_url` post meta from `data-machine-events/event-details` block `ticketUrl` attributes for existing events.

### Changed
- **Ticket URL Meta Sync**: Event Details block saves now sync a normalized ticket URL into `_datamachine_ticket_url` (query params stripped; trailing slash trimmed) for consistent lookups.
- **Duplicate Detection via Ticket URLs**: `Steps\Upsert\Events\EventUpsert::findExistingEvent()` now checks for existing events by normalized ticket URL + date before falling back to fuzzy/exact title matching.

## [0.8.38] - 2026-01-06

### Changed
- **Music Item Extractor Targeting**: Updated `MusicItemExtractor` to use a strict class token match for `music__item` elements (prevents false positives where `music__item` is a substring of another class).

## [0.8.37] - 2026-01-06

### Added
- **Music Item Extractor**: Added `MusicItemExtractor` to the Universal Web Scraper to extract events from `.music__item` / `.music__artist` HTML patterns.

### Changed
- **Update Event Description Storage**: Updated the `UpdateEvent` AI chat tool to write `description` updates into `core/paragraph` InnerBlocks inside the `data-machine-events/event-details` block (instead of treating description as a block attribute).
- **Event Health Check Description Detection**: Updated the `EventHealthCheck` AI chat tool to derive the event description from the Event Details block InnerBlocks (paragraph content) rather than a non-existent `description` attribute.
- **Venue Address Parsing**: Enhanced `PageVenueExtractor::extractStreetAddress()` to better detect real street addresses (supports `610-A` / `123B` patterns and tighter fallback matching) while reducing false positives.
- **Universal Web Scraper Pipeline**: Added `MusicItemExtractor` to the extraction priority list.

## [0.8.36] - 2026-01-06

### Changed
- **Calendar Pagination Boundaries**: Updated calendar pagination so page boundaries respect both minimum day count and minimum event count.
  - `Calendar_Query::get_unique_event_dates()` now returns `events_per_date` and counts events per `Y-m-d` date while building the unique date list.
  - `Calendar_Query::get_date_boundaries_for_page()` now accepts `events_per_date` and constructs variable-length pages that include at least `DAYS_PER_PAGE` (5) dates and at least `MIN_EVENTS_FOR_PAGINATION` (20) events, without splitting a date across pages.
  - The REST calendar controller (`inc/Api/Controllers/Calendar.php`) and calendar block renderer (`inc/blocks/calendar/render.php`) now pass `events_per_date` into `get_date_boundaries_for_page()`.

## [0.8.35] - 2026-01-06

### Added
- **Skip Tool Item Context**: Added `EventEngineData::storeItemContext()` and invoked it from `EventImportHandler::markItemProcessed()` so Data Machine's `skip_item` tool can mark AI-skipped items as processed and prevent refetching on subsequent runs.

## [0.8.34] - 2026-01-05

### Changed
- **ICS Calendar Sorting**: Updated `IcsCalendar` handler to explicitly sort events chronologically using `sortEventsWithOrder` with `SORT_ASC` to ensure consistent data processing order.
- **WordPress Extractor Refinement**: Enhanced `WordPressExtractor` to more accurately detect Tribe Events content.
  - Implemented stricter regex matching for Tribe-specific container classes and IDs on content elements (div, section, article, main).
  - Added a `SKIP_DOMAINS` blacklist to prevent extraction from domains with non-functional or broken Tribe installations (e.g., `resoundpresents.com`).
  - Refined fallback endpoint construction to only trigger when actual Tribe container elements are present.

## [0.8.33] - 2026-01-05

### Added
- **AI Chat Tools for Events**: Added `EventHealthCheck` and `UpdateEvent` tools to the AI framework.
  - `EventHealthCheck`: Scans events for data quality issues like missing times, suspicious midnight starts, late night start (midnight-4am), suspicious 11:59pm end time, missing venues, or missing descriptions.
  - `UpdateEvent`: Allows AI-driven updates to event block attributes (dates, times, descriptions, ticket URLs) and venue assignments with flexible date parsing.

## [0.8.32] - 2026-01-05

### Added
- **Gigwell Extractor**: New specialized extractor for venues using the Gigwell booking platform (`<gigwell-gigstream>`). Fetches high-fidelity event data including artist details, local timezones, and ticket links via Gigwell's public API.
- **Improved HTML Fallback**: Added XPath support for `article` elements containing `time` tags, improving event detection for sites using Bricks builder and other modern CSS-in-JS frameworks.

### Changed
- **WordPress Extractor Optimization**: Refined `WordPressExtractor` to target Tribe Events specific indicators (`tribe-events`) only, preventing false positives on generic WordPress sites.
- **Universal Web Scraper Expansion**: Reordered extractor priority to include Gigwell and updated documentation to reflect 20 distinct extraction layers.

## [0.8.31] - 2026-01-05

### Added
- **Time Range Display**: Enhanced Calendar block and event items to display full time ranges (e.g., "7:00 PM - 10:00 PM") instead of just start times. Includes smart formatting to omit redundant AM/PM markers when periods match.
- **Dynamic Ticket Button**: Event Details block now automatically changes CTA text from "Get Tickets" to "Event Link" for free or TBD priced events.
- **Venue Timezone Propagation**: Integrated `venueTimezone` into `EventEngineData` to ensure timezone data flows through the Data Machine pipeline to EventUpsert.
- **Venue Description Support**: Added `description` field to `UpdateVenue` AI tool, allowing AI to update venue descriptions via REST API.

### Changed
- **Venue Management Cleanup**: Removed legacy Timezone Backfill UI and REST endpoints. Timezone detection is now fully automated via GeoNames during venue creation/update or provided by import handlers.
- **Improved Venue Logic**: Enhanced `Venue_Taxonomy` to automatically trigger timezone derivation when coordinates are added to an existing venue without them.
- **Sanitization Enhancements**: Added comprehensive query parameter sanitization to Calendar block navigation.

### Fixed
- **Venue Update AI Tool**: Standardized term update logic to use `wp_update_term` correctly for both name and description.
- **Coordinate Stale Data**: Explicitly clearing coordinates when address fields change to ensure re-geocoding uses fresh data.

## [0.8.30] - 2026-01-05

### Added
- **Get Venue Events AI Tool**: New tool to retrieve events for a specific venue, aiding in term investigation and data management.

### Fixed
- **Venue Update AI Tool**: Added check for empty strings in meta field updates to prevent accidental clearing of data when non-null but empty values are passed.

## [0.8.29] - 2026-01-05

### Added
- **Venue Health Check AI Tool**: Implemented automatic sorting of problematic venues by event count descending, prioritizing venues with the most events for data quality fixes.

## [0.8.28] - 2026-01-05

### Added
- **Venue Geocoding Optimization**: Added automatic coordinate clearing when address fields change, ensuring stale coordinates are removed before re-geocoding.

### Fixed
- **Venue Update AI Tool**: Refined meta data update logic to preserve empty strings when intentionally passed, while still filtering null values.
- **Address Change Detection**: Improved venue update logic to explicitly detect changes in any address component (address, city, state, zip, country) before triggering geocoding.

## [0.8.27] - 2026-01-05

### Added
- **BaseExtractor**: New abstract class to standardize Web Scraper Extractors
  - Centralizes date/time parsing, timezone handling, and HTML cleaning
  - Provides consistent sanitization and image resolution helpers
  - Implemented by all specialized extractors (18+ handlers)
- **Universal Web Scraper Test Command**: WP-CLI command to test extraction against a target URL
  - Registers `data-machine-events scrape-test` invokable
  - Supports `--upsert` flag to validate end-to-end venue/event creation
- **Venue Admin Enhancements**:
  - Added address autocomplete to venue term creation/edit screens
  - Integrated geocoding trigger on address updates in admin UI
  - Added event count column to Venue Health Check AI tool

### Changed
- **Calendar Pagination**: Added `MIN_EVENTS_FOR_PAGINATION` (20) threshold
  - Bypasses multi-page navigation when event count is low
  - Simplifies view for users with small event sets
- **Past Events Navigation**: Fixed "Upcoming Events" button URL to correctly remove `past` query parameter
- **Past Events Logic**: Improved date range handling for past events queries (swaps start/end boundaries for correct WP_Query range)
- **Squarespace Extractor**: Enhanced collection discovery and location object parsing
- **Results Counter**: Updated to show relative progress (e.g., "Viewing 1-5 of 120 Events")

## [0.8.26] - 2026-01-04

### Added
- **Elfsight Events Extractor**: New specialized extractor for Universal Web Scraper
  - Detects Elfsight Events Calendar widgets via `elfsight-sapp-{uuid}` class pattern
  - Fetches structured event data from Elfsight API (shy.elfsight.com)
  - Handles JSONP response parsing and widget settings extraction
  - Normalizes events with complete venue, date/time, image, and ticket URL data
  - Supports Shopify domain extraction for widget context
  - Resolves location data from event metadata with timezone handling
  - Extracted 233 lines to `ElfsightEventsExtractor.php`

### Changed
- **UniversalWebScraper**: Added ElfsightEventsExtractor to extraction pipeline at priority 11 (before JSON-LD extractors)
- **Extraction Documentation**: Updated priority list to include Elfsight Events Calendar API support

## [0.8.25] - 2026-01-05

### Added
- **AI Chat Tools**: New venue management tools for Data Machine's AI framework (`inc/Api/Chat/Tools/`):
  - `VenueHealthCheck`: Scans all venues for data quality issues (missing address, coordinates, timezone) and returns detailed counts and lists. Optional `limit` parameter controls results per category (default: 25).
  - `UpdateVenue`: Updates venue name and/or meta fields (address, city, state, zip, country, phone, website, capacity, coordinates, timezone). Accepts venue identifier (term ID, name, or slug) and any combination of fields. Address changes trigger automatic geocoding.
- **Tool Self-Registration**: Both tools use `ToolRegistrationTrait` for automatic registration with the Data Machine AI chat system.

### Changed
- **Plugin Bootstrap**: `load_data_machine_components()` now instantiates Chat tools for AI-driven venue management capabilities.

## [0.8.24] - 2026-01-04

### Added
- **Smart Fallback Mechanism**: Implemented automatic retry with standard headers in `UniversalWebScraper` when browser-mode requests encounter 403 errors or captcha challenges (SiteGround/Cloudflare).
- **Advanced Browser Spoofing**: Updated `HttpClient` with comprehensive browser headers (Sec-Fetch, Accept-Language, etc.) and support for HTTP 202 (Accepted) success codes.
- **Embedded Calendar Enhancements**: Added detection and decoding of Base64-encoded Google Calendar IDs in `EmbeddedCalendarExtractor`.
- **Squarespace Scraper Improvements**: Enhanced `SquarespaceExtractor` to search for events in "Summary Blocks" and hidden template data when main collections are empty.
- **Improved Venue Extraction**: Enhanced `PageVenueExtractor` to handle non-standard US address strings and Squarespace map widgets more effectively.
- **Sahara Lounge Support**: Added `brownbearsw.com` as a reliable source for Sahara Lounge events when the main domain is blocked.

## [0.8.23] - 2026-01-04

### Fixed
- **Google Calendar Detection**: Expanded embedded calendar detection pattern to match `google.com/calendar/embed` without requiring `calendar.` subdomain, improving flexibility for various Google Calendar embed implementations.
- **HTTP Client Configuration**: Added `browser_mode => true` to Google Calendar ICS fetch requests to improve compatibility with sites requiring browser-like behavior.

### Changed
- **EventUpsert Settings**: Excluded `category` and `post_tag` taxonomies from EventUpsert configuration to prevent invalid taxonomy assignments during event import and upsert operations.

## [0.8.22] - 2026-01-04

### Added
- **New Scraper Selectors**: Added XPath patterns for Brown Bear (Sahara Lounge) and Drupal Views/Node event listings in `EventSectionSelectors`.
- **Squarespace Map Block Extraction**: Integrated `extractFromSquarespaceMapBlock` into `PageVenueExtractor` for high-reliability venue data parsing from map widgets.

### Changed
- **UniversalWebScraper Fetch Configuration**: Switched `fetch_html` to use `browser_mode => true` by default to improve compatibility with JavaScript-rendered sites.
- **Improved Address Parsing**: Enhanced `extractCityStateZip` regex to handle comma-separated city/state/zip formats and added stricter US state/zip validation.
- **CLI Command Enhancement**: Updated `UniversalWebScraperTestCommand` to output the full raw HTML content when extraction fails, aiding in scraper debugging.

### Fixed
- **Scraper Title Detection**: Added `EventLink` class pattern to title extraction logic for improved link identification.

## [0.8.21] - 2026-01-04

### Added
- **Enhanced Page Venue Extraction**: Added multi-layered JSON-LD support to `PageVenueExtractor` for high-fidelity venue metadata parsing from site headers and footers.
- **Venue Entity Discovery**: Improved identification of `MusicVenue`, `EntertainmentBusiness`, and `NightClub` schema types in structured data.
- **RhpEvents Enhancement**: Integrated page-level venue data merging into the `RhpEventsExtractor` to fill missing address fields in event listings.

### Changed
- **Extraction Priority**: Refined `PageVenueExtractor` to prioritize JSON-LD structured data over page title parsing and footer scanning.
- **Address Detection**: Improved robust address detection with expanded support for Squarespace announcement bars and site-wide footers.

## [0.8.20] - 2026-01-04

### Added
- **WordPress API Discovery**: Added `attemptWordPressApiDiscovery` to `UniversalWebScraper` to automatically find event API endpoints when the main URL fetch fails.
- **Direct Structured Data Support**: Added direct support for `.ics` and WordPress Tribe Events API URLs in the Universal Web Scraper, bypassing HTML parsing when a direct data feed is provided.

### Changed
- **Scraper User Agent**: Standardized the scraper's User-Agent string to include the Data Machine version and site URL for better transparency.
- **Scraper HTTP Configuration**: Optimized `UniversalWebScraper` HTTP requests to use non-browser mode for faster direct data fetching while maintaining compatibility.

## [0.8.19] - 2026-01-04

### Added
- **Squarespace Extractor Enhancement**: Added JSON API support and HTML list view fallback parsing for better reliability on Squarespace sites.
- **Page Venue Extractor Improvements**: Enhanced with specific Squarespace site title extraction and robust address detection.
- **Universal Web Scraper Documentation**: Added `docs/universal-web-scraper-test-command.md` documenting WP-CLI test commands.

### Changed
- **Venue Detection**: Refined venue name extraction from page titles with expanded filter keywords and better separator support.
- **Address Extraction**: Improved extraction logic to handle Squarespace announcement bars and specific footer sections.

## [0.8.18] - 2026-01-04

### Added
- **Embedded Calendar Extractor**: New extractor for Universal Web Scraper to detect and parse events from embedded calendar widgets (Tockify, etc.).
- **Timely Extractor**: Specialized extractor for Time.ly All-in-One Event Calendar platform.
- **Page Venue Extractor**: Enhanced venue metadata extraction for Universal Web Scraper that parses parent page context for venue details when event listings are sparse.

### Changed
- **Handler Consolidation**: Removed standalone `GoogleCalendar` and `WordPressEventsAPI` handlers. Their logic is now consolidated into the `UniversalWebScraper` via specialized extractors (`EmbeddedCalendarExtractor` and `WordPressExtractor`).
- **Web Scraper Optimization**: Reorganized extractor priority for better detection accuracy and reduced external HTTP requests.
- **CLI Improvements**: Enhanced `UniversalWebScraperTestCommand` with improved venue ZIP code handling and display formatting.

## [0.8.17] - 2026-01-04

### Changed
- **GoDaddy Extractor Enhancement**: Added REST API detection to the `GoDaddyExtractor` in the Universal Web Scraper. This prevents the extractor from incorrectly identifying standard WordPress REST API endpoints (like those from The Events Calendar) as GoDaddy-specific JSON feeds.
- **Improved JSON Validation**: Added stricter array checks for JSON responses in the `GoDaddyExtractor` to handle malformed or unexpected data gracefully.

## [0.8.16] - 2026-01-04

### Added
- **GeoNames Integration**: Added automatic venue timezone detection based on coordinates using the GeoNames API.
- **Timezone Backfill System**: Added a batch-processing REST API and admin UI for updating timezones for existing venues.
- **Scraper Extractors**: Added `WordPressExtractor`, `GoDaddyExtractor`, and `BandzoogleExtractor` to the Universal Web Scraper.
- **WP-CLI Commands**: Added `test-scraper` and `test-scraper-url` commands for debugging web scrapers.
- **Settings**: Added `geonames_username` field to plugin settings for timezone detection.

### Changed
- **Firebase Extractor**: Enhanced script sniffing to automatically detect Firebase database URLs from external scripts.
- **Handler Consolidation**: Removed legacy standalone Bandzoogle, GoDaddy, and SpotHopper handlers in favor of Universal Web Scraper extractors.

### Technical Details
- Added `GeoNamesService` for timezone lookups.
- Added `Venues::batch_update_timezones()` REST endpoint.
- Added `assets/js/settings-backfill.js` for admin timezone processing.

## [0.8.15] - 2026-01-04

### Changed
- **Prekindle Integration**: Refactored the Prekindle handler into a specialized extractor within the `UniversalWebScraper`.
  - Added `PrekindleExtractor` with support for hybrid API/HTML data extraction.
  - Improved data accuracy by scraping `pk-times` HTML blocks for door and show times.
  - Removed legacy standalone `Prekindle` handler and settings classes.
- **Universal Web Scraper**: Integrated `PrekindleExtractor` into the extraction pipeline.
- **Documentation**: Updated `universal-web-scraper-handler.md` with technical details for Prekindle extraction support.

## [0.8.14] - 2026-01-04 

### Added 
- **Timezone Support**: Introduced centralized timezone handling for events and venues 
  - Added `DateTimeParser` utility for robust UTC, local, and ISO 8601 parsing 
  - Added `venueTimezone` metadata to `VenueParameterProvider` and `Venue_Taxonomy` 
  - Updated `Calendar_Query` to respect venue-specific timezones for date grouping and display 
- **Squarespace Extractor**: New extractor for the Universal Web Scraper 
  - Extracts events from `Static.SQUARESPACE_CONTEXT` JavaScript objects 
  - High-fidelity extraction of title, description, images, and ticket URLs 
- **SpotHopper Support**: Converted SpotHopper into a Universal Web Scraper extractor
  - Improved auto-detection of SpotHopper platform and spot_id extraction
  - Fetches structured event data directly from SpotHopper public API

### Changed
- **Handler Consolidation**: Migrated `DiceFm`, `Eventbrite`, `IcsCalendar`, and `Ticketmaster` to standardized FetchHandler patterns.
- **Universal Web Scraper**: Refactored to use structured data extractors instead of monolithic extraction logic. Consolidated legacy standalone `GoogleCalendar` and `WordPressEventsAPI` handlers into `EmbeddedCalendarExtractor` and `WordPressExtractor`.
- **EventImportHandler**: Changed several methods from protected to public (shouldSkipEventTitle, extractVenueMetadata, stripVenueMetadataFromEvent, isPastEvent) for better extensibility.
- **Documentation**: Completely rewrote universal-web-scraper-handler.md to document new extraction architecture

### Technical Details
- **Extraction Priority**: The handler now tries extractors in priority order, using first successful extraction method
- **Engine Data Integration**: Structured data stores venue and event fields in engine data before AI processing
- **Event Filtering**: Structured data processors apply keyword filtering, past event detection, and duplicate prevention uniformly

## [0.7.4] - 2025-12-24

### Fixed
- **Ticketbud OAuth Scope**: Added `scope` parameter with `public` value to authorization URL for proper OAuth 2.0 scope specification

## [0.7.3] - 2025-12-24

### Fixed
- **Ticketbud OAuth Parameter**: Corrected OAuth authorization URL parameter from `redirect_url` to `redirect_uri` to comply with OAuth 2.0 specification

## [0.7.2] - 2025-12-23

### Added
- **Ticketbud Event Import Handler**: New OAuth 2.0 authenticated handler for Ticketbud API
  - Full event data extraction: title, description, dates, times, venue, pricing
  - Venue metadata: name, address, city, state, zip, country, phone, website, coordinates
  - Keyword filtering: include/exclude keywords for selective event imports
  - Past/over event filtering: configurable option to include events marked as over
  - Single-item processing with EventIdentifierGenerator for duplicate prevention
  - OAuth 2.0 authentication with client ID/secret configuration
  - User profile integration: email, name, default subdomain

### Technical Details
- **Ticketbud API Integration**: Fetches from `https://api.ticketbud.com/events.json` with access token
- **Venue Metadata Extraction**: Complete location data mapping from Ticketbud event structure
- **Handler Registration**: Added to `load_event_import_handlers()` array in main plugin file

## [0.7.1] - 2025-12-22

### Added
- **Archive Taxonomy Context Support**: Calendar and filters REST endpoints now accept `archive_taxonomy` and `archive_term_id` parameters for proper filtering on taxonomy archive pages

### Changed
- **Enhanced Date Range Filtering**: Added `user_date_range` flag to detect when users specify custom date ranges, improving query logic for date boundary calculations and calendar rendering
- **API Route Extensions**: Extended calendar and filters endpoints with new parameters for archive-aware taxonomy filtering

### Technical Details
- **Calendar_Query Logic**: Modified date boundary handling to respect user-specified ranges while maintaining default pagination behavior
- **REST Parameter Sanitization**: Added proper sanitization for new archive context parameters in API controllers

## [0.7.0] - 2025-12-21

### Added
- **GoDaddy Calendar Handler**: New JSON-based import handler for GoDaddy Website Builder calendars using `events_url` with configurable venue fields and keyword filtering
- **Global Title Exclusion**: All import handlers now skip events whose title contains `closed` (case-insensitive) for universal event filtering
- **Enhanced Keyword Filtering**: Eventbrite and Google Calendar (via `EmbeddedCalendarExtractor`) handlers now support include/exclude keyword filtering via `search` and `exclude_keywords` settings
- **Handler Title Validation**: Centralized title exclusion logic in `EventImportHandler::shouldSkipEventTitle()` called by all handlers (DiceFm, DoStuffMediaApi, EventFlyer, Eventbrite, Universal Web Scraper, Ticketmaster)
- **EventbriteSettings**: Added `search` and `exclude_keywords` fields for improved event filtering

### Technical Details
- **Handler Base Class**: Added `getGlobalExcludedTitleKeywords()` and `shouldSkipEventTitle()` methods to support centralized title filtering
- **Documentation**: Created `docs/godaddy-calendar-handler.md` with full setup, configuration, and data mapping documentation

## [0.6.5] - 2025-12-20

### Fixed
- **Plugin Dependency Slug**: Corrected `Requires Plugins` header from `datamachine` to `data-machine` for proper WordPress plugin dependency detection

### Added
- **Ticketmaster Price Data Merging**: Price information from Ticketmaster imports now merges into engine data via `datamachine_merge_engine_data()` for improved AI processing context

### Changed
- **EventUpsert Field Support**: Added `price` field to resolved fields array in EventUpsert handler for complete price field handling during event updates
- **Build Dependencies**: Updated @wordpress/scripts and npm package configurations with build warning suppressions for cleaner development experience

## [0.6.4] - 2025-12-19

### Added
- **Event Excerpt Generation**: Automatic excerpt creation from Event Details block content when no manual excerpt is set
- **Archive Filter UX**: Hide taxonomy filter button on archive pages when no additional filter options are available

### Changed
- **Calendar Filter State**: Enhanced filter button visibility logic for archive contexts
- **Event Details Rendering**: Simplified block content output structure
- **Taxonomy Helper**: Added archive taxonomy query override support for accurate filtering
- **Filters API**: Updated to handle archive context for proper term count calculations

## [0.6.3] - 2025-12-17

### Changed
- **Universal Web Scraper Keyword Filtering**: Added include/exclude keyword filtering to improve event selection accuracy
- **Datetime Meta Synchronization**: Post meta now always overrides block attributes for datetime values, ensuring data consistency
- **Time Format Standardization**: Automatic seconds padding for time fields in meta storage
- **Documentation Field References**: Updated handler documentation to reflect 'search' field naming

### Technical Details
- **Calendar Query Hydration**: Modified `hydrate_datetime_fields()` to prioritize meta values over block attributes
- **Web Scraper Processing**: Enhanced to process multiple sections per page with keyword-based filtering
- **Meta Storage**: Improved time format handling with automatic HH:MM:SS conversion

## [0.6.3] - 2025-12-17

### Added
- **SingleRecurring Event Handler**: New handler for creating weekly recurring events like open mics, trivia nights, and regular gatherings
  - Configurable day of week, start/end times, and expiration dates
  - Full venue metadata support with address, city, state, zip, country fields
  - Single-item processing with EventIdentifierGenerator for deduplication
  - Keyword filtering (include/exclude) for selective event imports
  - Automatic next-occurrence calculation based on configured day of week
  - Uses existing venue taxonomy and metadata extraction patterns

## [0.6.2] - 2025-12-17

### Changed
- **Carousel Single Card Mode**: Enhanced carousel indicators to activate viewport dots only when displaying single cards on narrow screens, improving mobile responsiveness
- **Carousel Code Optimization**: Removed duplicate firstEventWidth calculation in chevron navigation logic

## [0.6.0] - 2025-12-16

### Added
- **Archive Context Support**: Calendar block automatically filters to current taxonomy term when viewing venue or promoter archive pages
- **Fuzzy Title Matching**: EventIdentifierGenerator now supports fuzzy title comparison for improved duplicate detection across import sources with varying title formats
- **Enhanced Event Finding**: EventUpsert uses fuzzy title matching when venue and date context are available for better cross-source duplicate detection

### Changed
- **Calendar REST API**: Added `archive_taxonomy` and `archive_term_id` parameters for archive page context
- **Calendar Query Builder**: Enhanced with archive context support and additional taxonomy imports
- **Frontend JavaScript**: Integrated archive context in filter state management system
- **API Client**: Updated to accept and forward archive context to REST endpoints

## [0.5.20] - 2025-12-16

### Changed
- **Import Handler Response Standardization**: Refactored all 12 import handlers to return DataPacket arrays directly instead of using wrapper methods (`emptyResponse()`/`successResponse()`)
- **EventImportStep Compatibility**: Updated to handle both legacy `processed_items` format and new direct DataPacket array format from FetchHandlers
- **Version Synchronization**: Updated composer.json version to match current release

## [0.5.19] - 2025-12-15

### Changed
- **Universal Web Scraper Enhancement**: Added XPath selector for "recspec-events--event" class pattern to improve website compatibility

### Documentation
- **Universal Web Scraper Handler**: Updated documentation to clarify Schema.org JSON-LD and microdata priority over AI processing
- **BandzoogleCalendar Handler**: Added comprehensive documentation for the Bandzoogle calendar import handler
- **Prekindle Handler**: Added complete documentation for the Prekindle widget import handler
- **CLAUDE.md**: Updated to include BandzoogleCalendar and Prekindle handlers
- **README.md**: Updated import pipeline section to reflect all 12 handlers

## [0.5.18] - 2025-12-15

### Added
- **BandzoogleCalendar Import Handler**: New event import handler for Bandzoogle-powered venue calendar pages, supporting forward month pagination, popup HTML extraction, keyword filtering, and venue metadata configuration.

## [0.5.17] - 2025-12-15

### Changed
- **Prekindle Handler Refactoring**: Improved time extraction reliability by switching from URL-based to title-based matching for event times, ensuring more consistent data extraction from Prekindle widget pages.

### Fixed
- **Prekindle Handler**: Added missing `normalizeTitleKey()` method to complete the title-based extraction refactoring.

## [0.5.16] - 2025-12-14

### Changed
- **Prekindle Handler Refactoring**: Updated to use org_id configuration instead of organizer_url for more reliable widget integration, breaking change for existing Prekindle handler configurations

## [0.5.15] - 2025-12-14

### Added
- **Prekindle Handler**: New event import handler for Prekindle organizer pages, combining JSON-LD data with HTML-extracted start times

### Changed
- **Build Process**: Enhanced production build script with colored output, error handling, and build information generation
- **Block Builds**: Updated to use @wordpress/scripts 30.19.0 and removed custom webpack configurations

### Fixed
- **Mobile Pagination**: Improved responsive CSS with 480px breakpoint and better flex wrapping for small screens
- **Web Scraper**: Continued refinements to EventSectionFinder and EventSectionSelectors classes

## [0.5.14] - 2025-12-12

### Changed
- **Universal Web Scraper Refactoring**: Improved code organization by extracting EventSectionFinder and EventSectionSelectors classes for better maintainability and separation of concerns

## [0.5.13] - 2025-12-09

### Changed
- **Carousel Navigation Improvements**: Enhanced mobile dot indicators with viewport-based overflow handling for better navigation with many events
- **CSS Optimization**: Simplified carousel indicators styling by removing class-based collapsed states
- **Documentation**: Renamed AGENTS.md to CLAUDE.md for consistency

## [0.5.12] - 2025-12-09

### Fixed
- **Carousel Indicators CSS**: Added width constraint and flex-start justification for improved collapsed mobile navigation display

## [0.5.11] - 2025-12-XX

### Fixed
- **Carousel Dot Indicators**: Enhanced sliding window functionality for collapsed mobile navigation states

## [0.5.10] - 2025-12-XX

### Fixed
- **Carousel Dot Indicators**: Improved collapsed state handling for better mobile navigation with sliding window functionality
- **Chevron Navigation**: Enhanced positioning and styling for carousel navigation arrows
- **Filter Bar Styling**: Refined CSS for search inputs, date filters, and responsive design consistency

## [0.5.9] - 2025-12-09

### Changed
- **Documentation Updates**: Comprehensive alignment of CLAUDE.md, calendar-block.md, event-details-block.md, ticketmaster-handler.md, and universal-web-scraper-handler.md for improved clarity and current architecture reflection
- **Carousel Enhancements**: Added collapsed dots functionality for mobile navigation with small/medium/active dot states and improved touch interaction
- **Filter Bar Styling**: Modernized search input and filter bar styles with improved focus states, transitions, and responsive design
- **Version Synchronization**: Corrected composer.json version from 0.5.7 to match current version

### Technical Details
- **Mobile UX**: Enhanced carousel dot navigation with MAX_MOBILE_DOTS limit and sliding window for better mobile experience
- **CSS Modernization**: Updated filter bar styles with CSS custom properties and improved accessibility

## [0.5.8] - 2025-12-05

### Fixed
- **Query Parameter Sanitization**: Improved nested array sanitization to properly handle multi-dimensional query parameters
  - New `data_machine_events_sanitize_query_params()` global function for recursive sanitization
  - Updated `Pagination::sanitize_query_params()` to use same recursive logic
  - Preserves array structure while sanitizing all scalar values
  - Fixes taxonomy filter parameters with indexed arrays (e.g., `tax_filter[genre][0]`)

### Changed
- **Event Details Block Description**: Now extracts plain text from block content for Schema.org `description` field
  - Uses `wp_strip_all_tags()` to preserve description data in schema without HTML markup
  - Improves structured data quality for search engines
  - Description flows from InnerBlocks content through to JSON-LD schema

- **Filter State Regex**: Enhanced filter parameter parsing to support both indexed and non-indexed array syntax
  - Regex pattern now matches `tax_filter[taxonomy][0]` and `tax_filter[taxonomy][]` formats
  - Better compatibility with different WordPress filter parameter conventions
  - Fixes filter restoration on pagination with indexed array parameters

- **Universal Web Scraper Table Support**: Improved table-based event pattern detection
  - Moved table XPath selectors to higher priority (before generic list patterns)
  - Added patterns for common table structures: `.calendar`, `.events`, `.schedule` classes
  - Prevents false matches from navigation lists when tables are present
  - Better support for venue websites using tabular event calendars

### Technical Details
- **Pagination Refactoring**: Removed scalar value iteration from `Pagination.php`, using recursive function instead
- **Navigation Template**: Updated to use global `data_machine_events_sanitize_query_params()` function
- **Code Quality**: Minor whitespace cleanup for consistency

### Changed
- **Universal Web Scraper Enhancement**: Added support for table-based event patterns
  - New XPath selectors for HTML table layouts commonly used in venue calendars
  - Added header row detection to skip table headers during event extraction
  - Improves event scraping accuracy for venue websites using tabular event listings

## [0.5.6] - 2025-12-05

### Added
- **Universal Web Scraper Pagination**: Automatic traversal of paginated event listings
  - Follows "next page" links using standard HTML5 `rel="next"`, SEO link elements, and common pagination patterns
  - `MAX_PAGES` constant (20) prevents infinite loops
  - Visited URL tracking prevents re-scraping same pages
  - Supports relative URLs, protocol-relative URLs, and same-domain validation
- **Ticketmaster API Pagination**: Automatic traversal through API result pages
  - `MAX_PAGE` constant (19) respects Ticketmaster API limits
  - Enhanced logging with page number context
  - Fetches next pages when all events on current page are already processed

### Changed
- **UniversalWebScraper Handler**: Refactored `get_fetch_data()` to loop through pages until finding an unprocessed event or reaching max pages
- **Ticketmaster Handler**: Refactored `fetch_events()` to return page metadata; `get_fetch_data()` now uses do-while pagination loop

## [0.5.5] - 2025-12-05

### Changed
- **Filter State Management Refactoring**: Centralized calendar filter state logic into dedicated `FilterStateManager` class
  - New `inc/Blocks/Calendar/src/modules/filter-state.js` module for unified state management
  - Improved separation of concerns between URL handling, localStorage persistence, and UI updates
  - Enhanced filter count badge accuracy and state restoration reliability
- **Frontend JavaScript Architecture**: Refactored calendar modules for better maintainability
  - Updated `frontend.js` to use new FilterStateManager instance pattern
  - Simplified `filter-modal.js` with cleaner state integration
  - Streamlined `state.js` by removing duplicated functionality
- **Documentation Expansion**: Added comprehensive documentation for core components
  - `docs/dynamic-tool-parameters-trait.md` - Dynamic AI tool parameter filtering
  - `docs/event-post-type.md` - Event post type architecture
  - `docs/event-upsert-system.md` - Event upsert handler documentation
  - `docs/meta-storage.md` - Meta field storage system
  - `docs/promoter-taxonomy.md` - Promoter taxonomy implementation
  - `docs/venue-service.md` - Venue service architecture

## [0.5.4] - 2025-12-04

### Changed
- **Filter Modal Enhancement**: Updated filter count logic to count URL parameters instead of checked checkboxes for more accurate badge display
- **Promoter Taxonomy UI**: Added promoter taxonomy to admin menu for better taxonomy management visibility
- **Web Scraper Enhancement**: Added XPath selectors for SeeTickets widget patterns to improve event scraping from additional venue websites

## [0.5.3] - 2025-12-04

### Changed
- **Event Upsert Promoter Handling**: Promoter taxonomy now respects handler configuration, only creating or assigning terms when `taxonomy_promoter_selection` is set to AI or a specific term; existing pipelines default to `skip` so no unintended promoter terms are attached.
- **Handler Documentation**: Streamlined Dice FM, DoStuff Media API, and Ticketmaster handler documentation for improved clarity and conciseness.

## [0.5.2] - 2025-12-04

### Added
- **Schema Meta Fallbacks**: EventSchemaProvider now always injects start/end timestamps using `_datamachine_event_datetime` meta so Google Search Console no longer flags missing `endDate`.
- **Event Upsert Hardening**: `buildEventData()` hydrates start/end dates and times from meta before generating block content, ensuring schema data stays consistent across imports and manual edits.
- **Filters API Controller**: New REST endpoint `/datamachine/v1/events/filters` for dynamic taxonomy filter options with active filter support, date context, and archive context support.

### Changed
- **Event Details Block**: Server-side render always emits Schema.org JSON-LD and relies on EventSchemaProvider's meta fallbacks for complete structured data.
- **Calendar Controller**: Enhanced pagination logic and parameter handling for better performance.
- **Results Counter**: Improved date formatting and event count display for better user experience.
- **Taxonomy Helper**: Enhanced taxonomy processing with filter support and date context filtering for more accurate taxonomy counts.
- **API Client**: Enhanced calendar API client with filter support and improved error handling.
- **Filter Modal**: Updated close button handling to support multiple close buttons and improved accessibility.
- **State Management**: Improved URL state management and query parameter building for better browser history support.
- **Calendar Styles**: Modern filter bar styling with improved search input and focus states.
- **Filter Bar Template**: Instance-specific IDs and enhanced UI for multi-calendar support.
- **Event Upsert Promoter Handling**: Promoter taxonomy now respects handler configuration, only creating or assigning terms when `taxonomy_promoter_selection` is set to AI or a specific term; existing pipelines default to `skip` so no unintended promoter terms are attached.
- **Documentation**: `docs/event-schema-provider.md` and `docs/event-details-block.md` now describe how datetime meta feeds schema fallbacks.

## [0.5.1] - 2025-12-03

### Changed
- **Documentation Updates**: Comprehensive documentation alignment across CLAUDE.md, README.md, and all docs/ files to reflect current architecture
- **Calendar Controller**: Enhanced pagination logic and parameter handling
- **Results Counter**: Improved date formatting and event count display for better user experience

## [0.5.0] - 2025-12-03

### Added
- **Day-Based Pagination**: `Calendar_Query` now exposes a `DAYS_PER_PAGE` constant and returns ordered date boundaries so the calendar API, pagination helpers, and templates always render whole days (5 per page) instead of arbitrary event counts.
- **Promoter Taxonomy & Schema Coverage**: New `Promoter_Taxonomy` registers promoter data, and the Event Details block plus EventSchemaProvider/renderer now surface promoter metadata as Schema.org organizer values.

### Changed
- **Calendar API & Templates**: The calendar controller now builds queries from date boundaries, clamps `paged` to the available pages, and renders pagination/counter output via the new date-aware helpers; documentation (`docs/pagination-system.md`, `docs/calendar-block.md`) was updated to describe the day-based workflow.
- **Event Upsert & Schema Integration**: EventUpsert registers the promoter taxonomy handler, merges organizer fields via engine data, and the schema generator now accepts organizer data before generating JSON-LD to keep event details, taxonomy, and schema outputs aligned.

## [0.4.18] - 2025-12-02

### Added
- **DynamicToolParametersTrait**: Centralized trait for engine-aware AI tool parameter filtering
  - Filters tool parameters at definition time based on engine data presence
  - If a parameter value exists in engine data, it's excluded from tool definition
  - AI only sees parameters it needs to provide, preventing conflicts

### Changed
- **EventSchemaProvider**: Refactored to use `DynamicToolParametersTrait`
  - `getCoreToolParameters()`, `getSchemaToolParameters()`, `getAllToolParameters()` now accept optional `$engine_data` parameter
  - Removed `engineOrTool()` method - filtering now happens at definition time, not execution time
- **VenueParameterProvider**: Refactored to use `DynamicToolParametersTrait`
  - Removed duplicate `filterByEngineData()` implementation
  - Maintains `hasVenueData()` early-exit optimization
- **EventUpsert**: Simplified parameter handling
  - Replaced `engineOrTool()` routing with simple `buildEventData()` merge
  - Engine parameters take precedence, AI fills in remaining fields
- **EventUpsertFilters**: Updated `getDynamicEventTool()` to pass `$engine_data` to all parameter methods

### Technical Details
- **Definition-Time Filtering**: Parameters are filtered when tool definition is built, not during execution
- **Single Responsibility**: Trait handles parameter filtering, providers define their parameters
- **Cleaner Execution**: No routing needed at execution time since AI only provided necessary parameters

## [0.4.17] - 2025-12-01

### Changed
- **HTTP Client Modernization**: Comprehensive refactoring to use DataMachine HttpClient across all import handlers and core components
  - Replaced `wp_remote_get()` with `DataMachine\Core\HttpClient::get()` for consistent HTTP handling
  - Updated error handling patterns from WordPress remote API functions to HttpClient response format
  - Added context parameters for improved logging and debugging capabilities
  - Affected components: Geocoding API, Venue Taxonomy, and all 8 import handlers (DiceFm, DoStuffMediaApi, Eventbrite, GoogleCalendar, SpotHopper, UniversalWebScraper, WordPressEventsAPI, Ticketmaster)
  - Improved code consistency and maintainability across the entire HTTP request layer

## [0.4.16] - 2025-12-01

### Added
- **DoStuffMediaApi Import Handler**: New handler for DoStuff Media JSON feeds with comprehensive venue metadata extraction
  - Supports venues like Waterloo Records using DoStuff Media platform
  - Extracts complete event data including venue coordinates, pricing, and artist information
  - Single-item processing with EventIdentifierGenerator for duplicate prevention
  - Keyword filtering (include/exclude) for selective event imports
- **Address-Based Venue Matching**: Enhanced Venue_Taxonomy with smart address normalization and duplicate prevention
  - Normalizes addresses for consistent matching (street abbreviations, case insensitivity)
  - Finds existing venues by address + city combination before name matching
  - Smart metadata merging when venues are matched by address
- **DiceFm Keyword Filtering**: Include/exclude keyword options for better event selection control
  - Filter events by keywords in title and description
  - Comma-separated keyword lists for flexible filtering

### Enhanced
- **Calendar Filter Reset**: Complete state clearing with localStorage and URL parameter reset
  - Clears localStorage calendar state and URL parameters
  - Resets filter count badge to zero for accurate visual feedback
  - Improved reliability of filter reset functionality
- **Venue Taxonomy**: Smart merging of venue metadata when matching by address
- **Handler Documentation**: Comprehensive docs for DoStuffMediaApi and updated DiceFm/Ticketmaster guides

### Changed
- **DiceFm Handler**: Simplified configuration with hardcoded API parameters for consistency
  - Hardcoded page_size: 100 and types: 'linkout,event' for reliable behavior
  - Removed configurable date_range and page_size parameters
- **Venue Processing**: Address-first matching strategy for improved venue deduplication

## [0.4.15] - 2025-11-30

### Enhanced
- **Calendar Filter Reset**: Complete state clearing when resetting filters
  - Clears localStorage calendar state and URL parameters
  - Resets filter count badge to zero for accurate visual feedback
  - Improved reliability of filter reset functionality

## [0.4.14] - 2025-11-30

### Fixed
- **Filter Modal Memory Leaks**: Added proper cleanup functions to prevent duplicate event listeners and memory leaks during calendar refreshes
- **State Storage Optimization**: Enhanced localStorage filtering to only persist taxonomy filters, preventing storage bloat from other URL parameters

### Changed
- **Dice FM Authentication**: Corrected authentication provider identifier from 'dice_fm_events' to 'dice_fm' for proper API integration
- **Web Scraper Selectors**: Added new XPath selector for better event content detection on various venue websites
- **EventUpsert Settings**: Removed redundant venue information field from handler configuration UI

## [0.4.13] - 2025-11-30

### Changed
- **Carousel Dot Styling** - Refined visual feedback for carousel navigation
  - Reduced dot size from 8px to 7px for cleaner appearance
  - Adjusted active dot scale from 1.2 to 1.08 for subtler interaction feedback
  - Improved visual hierarchy in carousel navigation

- **DiceFm Handler Simplification** - Streamlined configuration and processing
  - Removed configurable date_range, page_size, and event_types parameters
  - Hardcoded API parameters for consistent behavior (page_size: 100, types: 'linkout,event')
  - Eliminated client-side date range filtering to reduce complexity
  - Simplified settings interface and data sanitization

- **Ticketmaster Handler Simplification** - Enhanced reliability with fixed parameters
  - Removed configurable start_date parameter to prevent timezone issues
  - Hardcoded start time to +1 hour from current time for consistent API behavior
  - Simplified API parameter building and request handling

## [0.4.12] - 2025-11-30

### Added
- **Enhanced Interactive Styling** - Day-specific hover colors for event titles and "More Info" buttons
  - Event title links now use day-specific colors on hover matching the day's color scheme
  - "More Info" buttons display day-specific border colors on hover for visual consistency
  - Improved user feedback and interactive element visibility

### Changed
- **Carousel Dot Styling** - Simplified active dot color to use secondary text color
  - Removed complex day-specific carousel dot colors for cleaner visual hierarchy
  - Active dots now use consistent `--datamachine-text-secondary` color
  - Maintains clear visual feedback while reducing CSS complexity

- **Carousel Chevron Styling** - Removed day-specific chevron background colors
  - Simplified chevron styling for better visual consistency
  - Chevrons now use default styling without day-specific background colors
  - Cleaner appearance while maintaining functional navigation

## [0.4.11] - 2025-11-30

### Added
- **Enhanced Day-Specific Styling** - Comprehensive color theming for calendar navigation elements
  - Day-specific hover border colors for all 7 days of week
  - Day-specific carousel dot colors with inactive (rgba) and active (solid) states
  - Day-specific chevron background colors matching day color scheme
  - Improved visual hierarchy and user feedback for interactive elements

### Changed
- **Day Header Positioning** - Adjusted day header positioning from 12px to 14px for better visual alignment
- **Color Consistency** - All interactive calendar elements now use consistent day-specific theming

## [0.4.10] - 2025-11-30

### Added
- **Enhanced Carousel Navigation** - Advanced chevron controls with click and hold functionality
  - Click for single card navigation, hold for continuous scrolling
  - Touch-friendly with proper event handling for mobile devices
  - Smooth scroll behavior with visual feedback (hover/active states)
  - Improved active dot detection using scroll position calculation

- **Day-Specific Border Styling** - Visual date grouping with color-coded borders
  - Each day of week gets unique border color using existing design tokens
  - Sunday through Saturday border colors match day color scheme
  - Enhanced visual separation between different date groups

- **Handler Documentation** - Comprehensive documentation for 4 import handlers
  - `dice-fm-handler.md` - Complete Dice FM API integration guide
  - `ics-calendar-handler.md` - Generic ICS feed handler documentation  
  - `ticketmaster-handler.md` - Ticketmaster Discovery API reference
  - `universal-web-scraper-handler.md` - AI-powered web scraping guide

### Changed
- **Enhanced Carousel Dot Detection** - Improved active dot calculation algorithm
  - Desktop: Uses scroll position to determine visible card range instead of visibility percentage
  - More accurate dot highlighting based on actual scroll progress
  - Better handling of different screen sizes and card widths

- **Improved URL State Management** - Clean URL handling for empty filter states
  - Removes query string when all filters are cleared
  - Cleaner URLs with no trailing `?` characters
  - Better browser history management

- **ICS Calendar Handler Refactoring** - Improved parser integration and data mapping
  - Updated to use object property access instead of array notation for iCal parser
  - Added `filterDaysBefore` configuration to filter old events
  - Removed redundant debug logging for cleaner output
  - Better error handling and data type consistency

- **Taxonomy Helper Date Filtering** - Enhanced date context filtering accuracy
  - Now uses `EVENT_END_DATETIME_META_KEY` to match Calendar_Query behavior
  - More precise past/future event filtering using end datetime
  - Consistent date filtering across taxonomy and calendar queries

- **Flatpickr Theme Enhancement** - Improved weekday styling
  - Changed weekday text color from secondary to primary for better readability
  - More specific CSS selector (`span.flatpickr-weekday`) for targeted styling

- **Documentation Updates** - Comprehensive documentation alignment
  - Updated calendar-block.md with latest carousel navigation features
  - Enhanced event-details-block.md with current attribute documentation
  - Improved rest-api.md with endpoint usage examples
  - Updated venue-management.md with geocoding integration details

### Fixed
- **Carousel Chevron Interactivity** - Fixed chevron buttons being non-interactive
  - Changed from `pointer-events: none` to `pointer-events: auto`
  - Added proper cursor styling and user interaction feedback
  - Implemented hover and active states for better UX

- **ICS Parser Compatibility** - Fixed property access for updated iCal parser library
  - Changed from array access (`$ical_event['SUMMARY']`) to object access (`$ical_event->summary`)
  - Ensures compatibility with latest johngrogg/ics-parser version
  - More robust data extraction with proper null checking

## [0.4.9] - 2025-11-29

### Added
- **Date Context Filtering** - Enhanced Filters API with date parameter support
  - `/datamachine/v1/events/filters` endpoint now accepts `date_start`, `date_end`, and `past` parameters
  - Contextual taxonomy filtering based on selected date ranges
  - Improved filter accuracy with date-aware term counts

- **Local Storage State Persistence** - Calendar filter state is now saved and restored
  - Filter selections persist across page reloads using localStorage
  - Automatic state restoration when returning to clean URLs
  - Enhanced user experience with maintained filter context

- **Address Autocomplete CSS** - Extended venue autocomplete styles
  - Added `.address-autocomplete-container` class support
  - Consistent styling for address field autocomplete functionality

### Changed
- **Enhanced Carousel Dot Detection** - Improved active dot calculation for carousel navigation
  - Better detection of single-card vs multi-card display modes
  - More accurate dot highlighting based on visible event cards
  - Responsive behavior across different screen sizes

- **Date Picker Clear Button** - Added clear functionality to date range picker
  - Clear button appears when dates are selected
  - Improved date picker usability with easy reset option
  - Better visual feedback for date picker state

- **Taxonomy Helper Date Context** - Enhanced taxonomy processing with date filtering
  - `get_all_taxonomies_with_counts()` now accepts optional date context
  - Date-aware taxonomy term counts and filtering
  - More accurate filter options based on selected date ranges

## [0.4.8] - 2025-11-29

### Added
- **ICS Calendar Feed Handler** - New dedicated import handler for generic ICS/iCal feeds
  - Supports any ICS feed URL (Tockify, Outlook, Apple Calendar, etc.)
  - Automatic `webcal://` to `https://` protocol conversion
  - Venue name and address override options for consistent venue assignment
  - Include/exclude keyword filtering to filter out non-relevant events
  - Uses existing `johngrogg/ics-parser` library for reliable parsing
  - Single-item processing pattern with EventIdentifierGenerator for deduplication

- **Filters API Controller** - New REST endpoint for dynamic taxonomy filter options
  - `/datamachine/v1/events/filters` endpoint with active filter support
  - Taxonomy dependency handling for hierarchical filtering
  - Context-aware filter generation (modal vs other contexts)
  - Sanitized input handling with proper array validation

- **Geocoding API Controller** - Server-side proxy for OpenStreetMap Nominatim API
  - `/datamachine/v1/events/geocode/search` endpoint for address search
  - CORS-compliant server-side proxy to avoid browser restrictions
  - Proper user agent identification and error handling
  - Admin-only access with capability checks

- **Enhanced Filter Modal** - Dynamic filter loading with REST API integration
  - Real-time filter options loading via Filters API
  - Support for taxonomy dependencies and conditional filtering
  - Improved performance with on-demand filter data
  - Enhanced accessibility and keyboard navigation

- **Taxonomy Dependencies System** - Support for dependent taxonomy relationships
  - Child taxonomies only show terms relevant to parent selections
  - Configurable dependency mappings via `data_machine_events_taxonomy_dependencies` filter
  - Automatic dependency resolution in filter modal and API responses

- **Enhanced Taxonomy Helper** - Improved taxonomy data processing with filter support
  - `get_all_taxonomies_with_counts()` now accepts active filters and dependencies
  - Dependent term filtering for hierarchical taxonomy relationships
  - Better performance with selective term loading
  - Support for filtered taxonomy counts

### Changed
- **Filter Modal Architecture** - Migrated from static HTML to dynamic REST API loading
  - Removed static taxonomy rendering from template
  - Added `loadFilters()` function for dynamic content
  - Enhanced error handling and loading states
  - Improved accessibility with ARIA attributes

- **API Client Integration** - Enhanced calendar API client with filter support
  - Added `fetchFilters()` function for filter data retrieval
  - Improved error handling and response validation
  - Better integration with calendar state management

- **Taxonomy Helper Performance** - Optimized taxonomy queries with selective loading
  - Only load dependent terms when parent filters are active
  - Reduced database queries for large taxonomy sets
  - Better caching and query optimization

- **Google Calendar Handler** - Removed unused configuration options
  - Simplified settings interface for better usability
  - Streamlined handler configuration

## [0.4.7] - 2025-11-29

### Added
- **ICS Calendar Feed Handler** - New dedicated import handler for generic ICS/iCal feeds
  - Supports any ICS feed URL (Tockify, Outlook, Apple Calendar, etc.)
  - Automatic `webcal://` to `https://` protocol conversion
  - Venue name and address override options for consistent venue assignment
  - Include/exclude keyword filtering to filter out non-relevant events
  - Uses existing `johngrogg/ics-parser` library for reliable parsing
  - Single-item processing pattern with EventIdentifierGenerator deduplication

- **Comprehensive Documentation** - Added 4 new detailed documentation files:
  - `event-schema-provider.md` - Complete EventSchemaProvider API reference with examples
  - `geocoding-integration.md` - OpenStreetMap Nominatim geocoding implementation guide
  - `pipeline-components-js.md` - React field components for Data Machine pipeline modals
  - `venue-parameter-provider.md` - Dynamic venue parameter generation documentation

### Changed
- **VenueParameterProvider Enhancement** - Improved engine data integration
  - `getToolParameters()` now accepts engine data to avoid duplicate parameters
  - Added `hasVenueData()` method to check both handler config and engine data
  - Added `filterByEngineData()` to exclude parameters already present in engine data
  - Deprecated `hasStaticVenue()` in favor of more comprehensive `hasVenueData()`

- **EventUpsert Engine Data Precedence** - Engine data now takes priority over AI-provided values
  - Event identity extraction (title, venue, startDate) uses engine data first
  - Venue processing merges engine parameters with AI parameters (engine takes precedence)
  - Improved parameter consistency between engine and AI data sources

- **EventUpsertFilters Dynamic Tool Generation** - Enhanced AI tool registration
  - `registerAITools()` now receives engine data snapshot for dynamic filtering
  - Venue parameters are excluded from AI tool when already present in engine data
  - More efficient AI tool generation with reduced parameter redundancy

- **Admin Screen Detection Fix** - Corrected pipeline admin screen detection
  - Changed from `datamachine` to `datamachine-pipelines` for accurate script loading

## [0.4.6] - 2025-11-29

### Added
- **WordPress Events API Handler** - Import events from external WordPress sites running Tribe Events or similar plugins
- **WordPress Events API Settings** - Configuration for external WordPress API imports with venue override and keyword filtering
- **Enhanced Calendar CSS** - Modern filter bar styling with improved search input and focus states
- **Venue Override Feature** - Consolidate multiple venue stages under one venue name for better map display

### Changed
- **Event Import Handler Base Class** - Integrated VenueParameterProvider for cleaner venue metadata extraction
- **Eventbrite Handler** - Improved JSON-LD extraction from public organizer pages
- **Google Calendar Handler** - Enhanced .ics integration with better event parsing
- **SpotHopper API Integration** - Performance and reliability improvements
- **Universal Web Scraper** - Better Schema.org compliance and fallback handling
- **Event Upsert Architecture** - Refinements for better create/update logic
- **Event Post Type Registration** - Updates for improved admin interface

### Fixed
- Various handler stability improvements and edge case handling
- Calendar styling consistency across different themes

## [0.4.5] - 2025-11-28

### Added
- **EventSchemaProvider** - Centralized event schema provider for AI tools and Schema.org JSON-LD
  - Comprehensive field definitions for all event properties (core, offer, performer, organizer, status, type)
  - Smart parameter routing between engine data and AI tool parameters
  - Schema.org JSON-LD generation with venue integration
  - Single source of truth for event field schemas

- **VenueParameterProvider** - Dynamic venue parameter generation for AI tool definitions
  - Provides venue field parameters when no static venue is configured
  - Maps tool parameters to Venue_Taxonomy meta field keys
  - Extracts venue data from AI tool parameters and event data

- **Pipeline Components JavaScript** - Custom React field components for Data Machine pipeline modals
  - Venue autocomplete with OpenStreetMap Nominatim integration
  - Pipeline hooks for extending core React behavior
  - Native WordPress hooks pattern in JavaScript

- **Geocoding Integration** - Automatic venue coordinate lookup using OpenStreetMap Nominatim
  - Triggers on venue address updates
  - Stores latitude/longitude for map display
  - Uses proper user agent for API requests

### Changed
- **Event Upsert Architecture** - Refactored to use centralized schema and venue providers
  - EventUpsert.php now imports EventSchemaProvider and VenueParameterProvider
  - Cleaner separation between event data and venue data handling
  - Improved parameter routing with engineOrTool() method

- **Event Import Handler** - Simplified venue metadata extraction using VenueParameterProvider
  - Removed hardcoded venue field arrays
  - Uses VenueParameterProvider::extractFromEventData() and stripFromEventData()
  - More maintainable and consistent venue handling across all handlers

- **Event DateTime Storage** - Enhanced end datetime calculation and storage
  - Added EVENT_END_DATETIME_META_KEY constant
  - Calculates end datetime: explicit end date/time, or start + 3 hours default
  - Stores both start and end datetime meta for better event filtering

- **Calendar Query Logic** - Updated to use end datetime for accurate event filtering
  - Past/upcoming queries now use EVENT_END_DATETIME_META_KEY
  - Better handling of multi-day events and event duration
  - More accurate "show past events" and date range filtering

- **Venue Taxonomy** - Added smart geocoding on address updates
  - Automatically looks up coordinates when address fields are populated
  - Only geocodes when address components change
  - Integrates with existing venue creation/update workflow

### Removed
- **Legacy Schema Class** - Deleted Schema.php from Upsert/Events directory
  - Functionality replaced by comprehensive EventSchemaProvider
  - Removed engine_or_tool() method in favor of EventSchemaProvider::engineOrTool()
  - Cleaner architecture with single schema provider

### Technical Improvements
- **Code Deduplication** - Eliminated repeated venue field definitions
- **Better Separation of Concerns** - Schema, venue, and event logic properly separated
- **Enhanced AI Integration** - More sophisticated parameter routing for AI tools
- **Improved Event Filtering** - Better handling of event duration and end times

## [0.4.4] - 2025-11-28

### Added
- **Eventbrite Import Handler** - New handler for importing events from public Eventbrite organizer pages
  - Parses Schema.org JSON-LD structured data from Eventbrite HTML pages
  - Extracts venue metadata, ticket pricing, performer information
  - Supports date range filtering and EventIdentifierGenerator for deduplication
- **Event Flyer Import Handler** - New handler for AI-powered event extraction from promotional images
  - Processes flyer/poster images using vision model capabilities
  - "Fill OR AI extracts" pattern for configurable field handling
  - Integrates with Data Machine Files handler for image storage
- **WordPress Events API Handler** - New handler for importing events from external WordPress sites
  - Auto-detects API format (Tribe Events v1, Tribe WP REST, generic WordPress)
  - Full venue metadata extraction with venue name override support
  - Keyword search and exclude keywords filtering
- **Modal Button Styling** - Added consistent button sizing for taxonomy filter modal actions

### Changed
- **Handler Registration Architecture** - Migrated all import handlers to `HandlerRegistrationTrait` pattern
  - Eliminated 5 separate `*Filters.php` files (~246 lines removed)
  - Handler registration now embedded in handler constructors via `self::registerHandler()`
  - Affected handlers: Ticketmaster, DiceFm, GoogleCalendar, SpotHopper, UniversalWebScraper
- **Handler Loading** - Simplified `load_event_import_handlers()` to instantiate handler classes directly
  - Removed file-based Filters loading and WebScraper scrapers directory loading
  - Clean array-based handler instantiation with `class_exists()` check
- **Filter Modal JavaScript** - Updated close button handling to support multiple close buttons via `querySelectorAll()`
- **Modal Button Classes** - Changed from WordPress admin `button` classes to `datamachine-button` classes for frontend consistency
- **WordPressEventsAPI Settings** - Removed `api_format` select field (auto-detection handles format identification)
  - Simplified settings to: endpoint URL, venue override, pagination, categories, search, and exclude keywords
- **AI Description Prompt** - Simplified EventUpsert AI description generation prompt

### Removed
- **Handler Filter Files** (~246 lines total):
  - `inc/Steps/EventImport/Handlers/Ticketmaster/TicketmasterFilters.php` (50 lines)
  - `inc/Steps/EventImport/Handlers/DiceFm/DiceFmFilters.php` (50 lines)
  - `inc/Steps/EventImport/Handlers/GoogleCalendar/GoogleCalendarFilters.php` (50 lines)
  - `inc/Steps/EventImport/Handlers/SpotHopper/SpotHopperFilters.php` (44 lines)
  - `inc/Steps/EventImport/Handlers/WebScraper/UniversalWebScraperFilters.php` (52 lines)

## [0.4.3] - 2025-11-28

### Added
- **JavaScript Module Architecture** - Refactored 571-line monolithic `frontend.js` into 6 focused ES modules for improved maintainability:
  - `modules/api-client.js` (74 lines) - REST API communication and calendar DOM updates
  - `modules/carousel.js` (129 lines) - Carousel overflow detection, dot indicators, and chevron navigation
  - `modules/date-picker.js` (80 lines) - Flatpickr date range picker integration
  - `modules/filter-modal.js` (111 lines) - Taxonomy filter modal UI and accessibility
  - `modules/navigation.js` (51 lines) - Past/upcoming navigation and pagination link handling
  - `modules/state.js` (80 lines) - URL state management and query parameter building
- **Carousel Navigation UI** - Added dot indicators showing visible events and chevron buttons (`‹`/`›`) for horizontal scrolling
- **Flatpickr Theme CSS** - New `flatpickr-theme.css` (219 lines) with comprehensive design system integration and dark mode support
- **AI Description Formatting** - Enhanced EventUpsertFilters description prompt to request HTML formatting with multiple `<p>` tags, `<strong>` emphasis, and `<ul>/<li>` lists

### Changed
- **CSS Design System Migration** - Replaced ~40 hardcoded hex colors with CSS custom properties throughout:
  - `style.css`: Buttons (`--datamachine-text-accent`), pagination, filter active states
  - `frontend.css` (EventDetails): Text colors, backgrounds, borders, ticket button styles
- **Modal Layout Architecture** - Taxonomy filter modal refactored with flexbox and sticky footer:
  - Modal footer moved from `taxonomy-filter.php` to `filter-bar.php` for proper sticky positioning
  - Body section uses `flex: 1 1 auto` with `overflow-y: auto` for scrollable content while footer stays fixed
- **EventUpsert Block Generation** - `generate_block_content()` now properly wraps InnerBlocks in `<div class="wp-block-data-machine-events-event-details">` and generates separate paragraph blocks for multi-paragraph HTML descriptions via new `generate_description_blocks()` method
- **Compact Layout CSS** - Removed 44 lines of duplicated compact layout styles (now inherits from base `.event-info-grid` styles)
- **Dark Mode CSS** - Reduced EventDetails dark mode overrides from 18 lines to 4 lines (inherits from root.css CSS custom properties)

### Removed
- **Carousel List Separate CSS** - Deleted `DisplayStyles/CarouselList/carousel-list.css` (107 lines) - styles consolidated into main `style.css`
- **Flatpickr Inline Overrides** - Removed 36 lines of flatpickr CSS from `style.css` (moved to dedicated theme file imported by webpack)
- **Monolithic Frontend JavaScript** - Replaced 571-line IIFE with 93-line orchestration file + modular imports

## [0.4.2] - 2025-11-26

### Added
- **Carousel Overflow UI** - Added "More" indicator with gradient fade for overflowing content in Carousel List view.
- **Frontend Logic** - Added `initializeCarouselOverflow()` in `frontend.js` with `ResizeObserver` support to detect and style overflowing date groups.
- **SpotHopper Filtering** - Added keyword search and exclude keyword support to `SpotHopper` import handler.

### Changed
- **Carousel Styling** - Removed scroll snap behavior from `carousel-list.css` for smoother scrolling.
- **SpotHopper Handler** - Implemented `applyKeywordSearch` and `applyExcludeKeywords` in import logic.

## [0.4.1] - 2025-11-26

### Added
- **SpotHopper Event Import Handler**: New handler for venues using SpotHopper platform
  - Public JSON API integration (no authentication required)
  - Configuration: `spot_id` (required), `venue_name_override` (optional for sub-venues like "The Rickhouse")
  - Full venue metadata extraction including address, city, state, zip, coordinates for map display
  - Event image support from SpotHopper CDN
  - Single-item processing with EventIdentifierGenerator for deduplication

## [0.4.0] - 2025-11-26

### BREAKING CHANGES

**Circuit Grid Display Mode Removed**
- Calendar block now uses Carousel List as the only display style
- `calendar_display_type` setting removed from Settings Page
- Sites using Circuit Grid will automatically use Carousel List after update

**Removed Files** (~1,300 lines):
- `inc/Blocks/Calendar/DisplayStyles/CircuitGrid/` (entire directory)
  - `CircuitGridRenderer.js` (890 lines) - SVG border rendering, shape calculations
  - `BadgeRenderer.js` (266 lines) - Badge positioning for circuit grid
  - `circuit-grid.css` (~150 lines) - Circuit grid-specific styling
- `inc/Blocks/Calendar/DisplayStyles/ColorManager.js` (76 lines) - Color helper (only used by circuit grid)

### Removed
- **Circuit Grid Display Mode**: Experimental SVG-based display with dynamic borders
  - Complex shape generation (L-shaped cutouts, split groups, connectors)
  - JavaScript-based badge positioning
  - ResizeObserver-based responsive recalculation
  - Grid position calculations and shape generation algorithms
- **Display Type Setting**: `calendar_display_type` removed from admin settings and Settings_Page defaults
- **ColorManager**: CSS custom property helper (only used by Circuit Grid)
- **Display Renderer System**: `displayRenderers` Map and initialization logic in frontend.js

### Changed
- **Carousel List**: Now the single, default calendar display mode
  - CSS-only implementation (82 lines vs ~1,300 lines for Circuit Grid)
  - Horizontal scroll with native touch/trackpad support
  - No JavaScript required for display rendering
- **Simplified render.php**: Removed display type conditionals and SVG overlay element
- **Simplified frontend.js**: Removed ~100 lines of renderer initialization code

### Architectural Benefits
- **~1,300 lines removed**: Significant reduction in codebase complexity
- **Zero JavaScript display rendering**: Carousel List is pure CSS
- **Single source of truth**: One display path, no branching logic
- **Better maintainability**: Future changes only affect one display mode
- **Modern UX**: Horizontal scroll aligns with contemporary touch interfaces

- Add published_before/published_after filters to GetVenueEvents tool.
- Improve venue health checks with website detection.

### Fixed
- **Event Details Block Description** - Fixed InnerBlocks content being stripped when saving
  - Changed `save()` function from returning `null` to returning `<InnerBlocks.Content />` wrapped in block props
  - Description content with formatting (line breaks, headings, lists, etc.) now persists correctly through save/edit cycles
  - Expanded allowed blocks to include: paragraph, heading, image, list, quote, gallery, video, audio, embed, separator, spacer, columns, column, group, freeform, and html blocks

### Added
- **Documentation Alignment** - Comprehensive documentation updates for v0.3.5
  - Added Google Calendar integration documentation with calendar ID/URL utilities
  - Added ColorManager system documentation with CSS custom properties integration
  - Added EventIdentifierGenerator utility documentation with normalization examples
  - Updated file structure documentation to reflect current architecture
  - Fixed outdated class names and file paths throughout documentation
  - Added missing components like results-counter template and CarouselList display mode
  - Updated README.md with jQuery dependency elimination information

## [0.3.5] - 2025-11-25

### Removed
- **jQuery Dependency Elimination** - Completely removed all jQuery and AJAX references from the plugin
  - Deleted `assets/js/admin.js` (no-op jQuery wrapper)
  - Removed jQuery/wp-util script enqueue from `enqueue_admin_assets()`
  - Converted `venue-selector.js` from jQuery IIFE to vanilla JavaScript
  - Removed jQuery conditionals from `venue-map.js` and `venue-autocomplete.js`
- **CarouselListRenderer.js** - Deleted 386-line JavaScript renderer; Carousel List mode is now CSS-only
- **Unused CSS** - Removed ~200 lines of dead carousel card styles, responsive breakpoint variables, and unused grid medium/tablet/mobile variables from `style.css` and `root.css`

### Fixed
- **Calendar Pagination** - Fixed pagination not working on block pages (e.g., `?paged=2` showing page 1 content)
  - Now checks `$_GET['paged']` first for block pages where `get_query_var('paged')` doesn't work
  - Falls back to `get_query_var('paged')` for taxonomy archive pages

### Changed
- **Carousel List CSS** - Simplified from 249 lines to 82 lines with cleaner structure
- **Grid Variables** - Consolidated to single set of grid dimensions (removed tablet/medium/mobile variants)
  - `--datamachine-grid-cell-width: 316px`
  - `--datamachine-grid-cell-height: 222px`
  - `--datamachine-grid-gap: 1.5rem`

## [0.3.4] - 2025-11-25

### Changed
- **Grid Dimensions** - Adjusted grid cell dimensions and gap spacing
  - Cell width: 275px → 316px
  - Cell height: 193px → 222px  
  - Grid gap: 1.5625rem → 1.5rem
- **Block Version Sync** - Updated Calendar block.json version to match plugin version

## [0.3.3] - 2025-11-25

### Changed
- **Taxonomy Exclusion Filter Enhancement** - Added `$context` parameter to `data_machine_events_excluded_taxonomies` filter
  - Filter now passes context identifier: `'badge'` for taxonomy badges, `'modal'` for filter modal
  - Callbacks can exclude taxonomies from specific contexts or all contexts (no context check = exclude from all)
  - Removed hardcoded venue exclusion from `Taxonomy_Helper::get_all_taxonomies_with_counts()`
  - Centralized taxonomy visibility control through single filter for both badges and modal
- **Event Card Link Structure** - Refactored event item template for better accessibility and UX
  - Changed from full-card link wrapper to individual links for title and "More Info" button
  - Added `data_machine_events_more_info_button_classes` filter for button customization
  - Taxonomy badges now render as clickable links to term archive pages
- **EventUpsertSettings Cleanup** - Simplified user options retrieval using `WordPressSettingsHandler::get_user_options()`

## [0.3.2] - 2025-11-24

### Fixed
- **Compatibility with Data Machine v0.2.7** - Migrated to WordPressPublishHelper for image operations
  - Updated EventUpsert handler to use `WordPressPublishHelper::attachImageToPost()` instead of deprecated `EngineData::attachImageToPost()`
  - Refactored image processing to use static helper methods following platform-agnostic architecture

### Requirements
- **Requires Data Machine v0.2.7+** - Due to EngineData API changes and WordPressPublishHelper introduction

## [0.3.1] - 2025-11-23

### Fixed
- **Compatibility with Data Machine v0.2.7** - Removed dependency on WordPressSharedTrait (breaking change in core)
  - Migrated EventUpsert handler to direct EngineData instantiation pattern
  - Migrated to WordPressSettingsResolver for WordPress settings (post status, post author)
  - Added private helper methods for EngineData context resolution
  - Direct TaxonomyHandler usage for taxonomy processing

### Changed
- **EventUpsert Handler Architecture** - Refactored to use direct EngineData pattern for single source of truth data access
- **Code Deduplication** - Eliminated duplicated WordPress settings logic by using centralized WordPressSettingsResolver

### Requirements
- **Requires Data Machine v0.2.7+** - Due to WordPressSharedTrait removal and WordPressSettingsResolver introduction

## [0.3.0] - 2024-11-23

### BREAKING CHANGES

**Single Event Template Removed**
- Event posts now use theme's `single.php` template instead of custom plugin template
- Themes have full control over event presentation layout
- Event Details block remains self-contained and provides all event data rendering

**Removed Action Hooks** (previously in `templates/single-data_machine_events.php`):
- `data_machine_events_before_single_event` - Use theme's `single.php` or template parts
- `data_machine_events_after_single_event` - Use theme's `single.php` or template parts
- `data_machine_events_related_events` - Implement in theme's `single.php` for `data_machine_events` post type
- `data_machine_events_after_event_article` - Use theme's `single.php` or template parts

**Removed Filter Hook**:
- `data_machine_events_breadcrumbs` - Use theme's breadcrumb system (Yoast, Rank Math, custom theme breadcrumbs)

**Taxonomy_Badges Namespace Change**:
- Moved from `DataMachineEvents\Core\Taxonomy_Badges` to `DataMachineEvents\Blocks\Calendar\Taxonomy_Badges`
- Plugins/themes using `class_exists('DataMachineEvents\Core\Taxonomy_Badges')` must update to new namespace
- All filter hooks preserved and unchanged (`data_machine_events_badge_wrapper_classes`, `data_machine_events_badge_classes`, `data_machine_events_excluded_taxonomies`)

### Changed
- **Taxonomy_Badges**: Moved from `inc/Core/` to `inc/Blocks/Calendar/` for self-contained block architecture
  - Namespace changed from `DataMachineEvents\Core` to `DataMachineEvents\Blocks\Calendar`
  - All extensibility filter hooks preserved for theme/plugin compatibility
  - Used exclusively by Calendar block event-item template
  - Location: `inc/Blocks/Calendar/Taxonomy_Badges.php`

### Removed
- **Single Post Template**: Deleted `templates/single-data_machine_events.php` (93 lines)
  - Events now use theme's default `single.php` template
  - Allows themes full control over event presentation
  - Aligns with WordPress block-first architecture (blocks provide data, themes provide presentation)
  - Event Details block handles all event data rendering with structured data, venue maps, and action buttons
- **Breadcrumbs Class**: Deleted `inc/Core/Breadcrumbs.php` (69 lines)
  - Only used in removed single post template
  - Themes should use their own breadcrumb systems
  - Reduces plugin maintenance burden and complexity
- **Frontend Template Override**: Removed `template_include` filter and `load_event_templates()` method
  - Simplifies plugin by eliminating theme override logic
  - Removed `init_frontend()` method

### Architectural Benefits
- **Simplified Plugin**: 162 lines removed, cleaner separation of concerns
- **Self-Contained Calendar Block**: All taxonomy badge logic lives with the block that uses it
- **Theme Flexibility**: Full control over single event post layout and presentation
- **Extensibility**: Themes/plugins can build custom features on solid foundation
- **KISS Principle**: Each component has singular purpose with clear boundaries

### Added
- **EventUpsertSettings**: New dedicated settings class for Event Upsert handler
  - Includes comprehensive venue handling explanation in handler configuration UI
  - Informational field shows users which venue metadata fields are automatically populated (name, address, city, state, zip, country, phone, website, coordinates, capacity)
  - Makes automatic venue metadata population from import handlers (Ticketmaster, Dice FM, Web Scraper, Google Calendar) transparent to users

### Changed
- **Directory Structure**: Completed Publisher → Upsert migration
  - Moved `Schema.php` from `inc/Steps/Publish/Events/` to `inc/Steps/Upsert/Events/`
  - Moved `Venue.php` from `inc/Steps/Publish/Events/` to `inc/Steps/Upsert/Events/`
  - Updated all namespaces from `DataMachineEvents\Steps\Publish\Events` to `DataMachineEvents\Steps\Upsert\Events`
  - Updated imports in `EventUpsert.php` and `EventDetails/render.php` to use new Upsert namespace
- **EventUpsertFilters**: Now uses `EventUpsertSettings::class` instead of deprecated Publisher Settings

### Removed
- **Deprecated Publisher Directory**: Deleted entire `inc/Steps/Publish/` directory
  - Publisher handler was replaced by EventUpsert in v0.2.0 but directory structure lingered
  - All functionality properly migrated to Upsert directory

## [0.2.4] - 2025-11-23

### Fixed
- **Mobile Layout**: Reverted mobile padding changes to restore correct vertical spacing
  - Restored side padding (1rem) on mobile grid container
  - Restored max-width (400px) and auto margins on event cards
  - Maintained unified absolute badge positioning from 0.2.3

## [0.2.3] - 2025-11-23

### Fixed
- **Circuit Grid Badges**: Unified badge rendering logic for all viewports
  - Removed complex gap detection system; badges now sit on top of borders
  - Fixed mobile badge positioning to align with border (matching desktop behavior)
  - Removed extraneous side padding on mobile for better screen utilization
  - Simplified border path generation logic for better performance

## [0.2.2] - 2025-11-23

### Fixed
- **Circuit Grid Borders**: Fixed missing borders on mobile devices
  - Re-enabled SVG border overlay for mobile viewports
  - Implemented dynamic padding calculation to prevent border crossing on smaller screens
  - Ensures borders maintain safe distance (min 2px) regardless of grid gap size
  - Preserves exact desktop rendering while adapting to tablet and mobile constraints

## [0.2.1] - 2025-11-23

### Added
- **Mobile Optimization**: Enhanced Circuit Grid layout for mobile and tablet devices
  - Added tablet breakpoint (769px-1199px) for 2-3 events per row
  - Optimized mobile view (≤768px) for single column, full-width cards
  - Added responsive CSS variables for grid cell width and gap
- **Tablet Support**: Dedicated CSS variables and grid logic for tablet viewports

### Changed
- **Circuit Grid Renderer**: Intelligent viewport detection for layout adjustments
  - Simplified border rendering on mobile for better performance
  - Dynamic cell width calculation based on device type
- **Event Engine Data**: Improved venue context persistence
  - Uses `datamachine_merge_engine_data` for reliable data merging
  - Flattened venue metadata structure for better compatibility
- **Authentication Handlers**: Refactored Dice.fm and Ticketmaster to use `BaseAuthProvider`
  - Consistent authentication pattern across all handlers
  - Improved error handling for missing credentials
- **Event Upsert**: Enhanced engine context resolution and image processing
  - Better handling of featured images with engine data fallback
  - Improved venue taxonomy assignment logic

### Fixed
- **Timezone Handling**: Fixed timezone issues in Calendar block rendering
  - Explicitly uses `wp_timezone()` in DateTime constructors to ensure correct date calculations
- **CSS Variables**: Removed duplicated day color variables (centralized in root.css)

## [0.2.0] - 2025-11-22

### Added
- **EventUpsert Handler**: New intelligent create-or-update handler replacing Publisher
  - Searches for existing events by (title, venue, startDate) via WordPress queries
  - Updates existing events when data changes
  - Skips updates when data unchanged (preserves modified dates, reduces DB writes)
  - Returns action status: `created`, `updated`, or `no_change`
- **EventIdentifierGenerator Utility**: Shared normalization for consistent event identifiers
  - Normalizes text (lowercase, trim, collapse whitespace, remove articles)
  - Handles variations: "The Blue Note" vs "Blue Note" → same identifier
  - Used by all import handlers (Ticketmaster, DiceFm, GoogleCalendar, WebScraper)
- **Change Detection**: Field-by-field comparison prevents unnecessary updates
- **Two-Layer Architecture**: Clean separation between HTML processing (ProcessedItems) and event identity (EventUpsert)
- **REST API Refactoring**: Modular controller-based architecture with unified namespace
  - New `inc/Api/Routes.php` for centralized route registration (108 lines)
  - New `inc/Api/Controllers/Calendar.php` for calendar endpoint logic (364 lines)
  - New `inc/Api/Controllers/Venues.php` for venue operations (118 lines)
  - New `inc/Api/Controllers/Events.php` for event operations (11 lines)
  - Replaced monolithic 574-line `inc/core/rest-api.php` with modular system
- **ColorManager System**: Centralized color CSS custom properties helper
  - `getFillVar()` method returns CSS var references for RGBA fills
  - `getStrokeVar()` method returns CSS var references for solid strokes
  - `getComputedVar()` method resolves CSS custom property values
  - `applyToElement()` method applies fill/stroke to elements with var references
  - Integrates with CircuitGrid BadgeRenderer for consistent color management
- **Google Calendar Utilities**: New `GoogleCalendarUtils` class for calendar ID/URL handling
  - `is_calendar_url_like()` detects calendar URLs
  - `generate_ics_url_from_calendar_id()` generates public ICS URLs
  - `resolve_calendar_url()` resolves config calendar URLs from ID or URL
  - Supports both `calendar_id` and `calendar_url` configuration options
  - Auto-conversion between calendar URLs and IDs
- **EventUpsertFilters**: Handler registration and AI tool configuration system (249 lines)
- **Multi-Calendar Support**: Instance-specific IDs prevent conflicts when multiple calendar blocks exist on same page
  - Unique instance ID generation for each calendar block
  - Instance-specific selectors for filter system, search, date pickers, and modals
- **Design Token Expansion**: Added RGB and RGBA variables for all day colors in `inc/blocks/root.css`
  - RGB variables for each day (e.g., `--datamachine-day-sunday-rgb: 255, 107, 107`)
  - RGBA variables with 0.15 opacity for fills (e.g., `--datamachine-day-sunday-rgba`)
  - Supports ColorManager's var reference system

### Changed
- **Import Handlers**: All handlers now use EventIdentifierGenerator for consistent normalization
  - Ticketmaster, DiceFm, and GoogleCalendar updated
  - UniversalWebScraper continues using HTML hash (ProcessedItems handles HTML tracking)
- **Event Processing Flow**: AI tool changed from `create_event` to `upsert_event`
- **Version Bump**: Updated from 0.1.1 to 0.2.0 (minor version bump for new feature)
- **CircuitGrid BadgeRenderer**: Multi-group support with date-based aggregation (92 lines changed)
  - `detectDayGroups()` now aggregates badges by `data-date` attribute instead of day name
  - Prevents duplicate badges when multiple groups share same date
  - Deduplicates events and sorts chronologically
  - Uses ColorManager for badge styling with CSS var references
  - Changed from `dayName-index` keys to stable `dateKey` for badge tracking
- **Calendar Frontend JavaScript**: Enhanced with multiple improvements (216 lines changed)
  - Double-initialization prevention with `dmFiltersInitialized` flag
  - Unique element IDs using instance-specific selectors
  - Improved date range picker with server-injected initial dates
  - Enhanced modal accessibility (ARIA attributes, dialog role)
  - Fixed modal class names (`datamachine-modal-active` instead of `visible`)
  - Better keyboard navigation and focus management
- **Filter Bar Template**: Instance-specific IDs and enhanced UI (24 lines changed)
  - Instance-specific IDs for search, date range, and modal
  - Preserves search query value on render
  - Adds filter count badge to filter button
  - ARIA attributes for accessibility
  - Active filter state indicators
- **Calendar Render**: Improved architecture and sanitization (97 lines changed)
  - Added unique instance ID generation for multi-calendar support
  - Improved tax_filter sanitization (proper array handling with absint)
  - Moved results counter, pagination, and navigation outside grid container
  - Added filter count display and taxonomies_data to filter-bar template
  - CSS dependency chain improvements (root.css as dependency)
- **Google Calendar Handler**: Updated to support both calendar_id and calendar_url
  - Uses GoogleCalendarUtils for calendar URL resolution (25 lines changed)
  - Updated authentication for calendar ID/URL dual support (39 lines changed)
  - Added calendar_id field to settings UI (67 lines changed)
- **Design Tokens**: Updated Friday color from `#ff9ff3` to `#d63384` for better visual consistency
- **No Events Template**: Added "Show events from Today" reset button for better UX (5 lines added)
- **Main Plugin File**: Updated architecture and component loading (47 lines changed)
  - Changed from `load_publish_handlers()` to `load_upsert_handlers()`
  - Removed Publisher instantiation, added EventUpsert instantiation
  - Updated REST API loading to use modular Routes.php
  - Moved Settings_Page instantiation into admin init for proper hook timing
- **CircuitGrid CSS**: Updates to support ColorManager var references (14 lines changed)
- **CarouselList CSS**: Updates to support ColorManager var references (14 lines changed)
- **Calendar Block Styles**: Filter button active state styles and filter count badge positioning (20 lines changed)
- **Taxonomy Filter Modal**: Compatibility updates for new filter system (2 lines changed)

### Removed
- **Publisher Handler**: Completely removed in favor of EventUpsert
  - `inc/Steps/Publish/Events/Publisher.php` deleted (530 lines)
  - `inc/Steps/Publish/Events/Filters.php` deleted (419 lines)
  - `load_publish_handlers()` method removed from main plugin file
- **Monolithic REST API**: Deleted `inc/core/rest-api.php` (574 lines) in favor of modular controller architecture

### Fixed
- **Duplicate Events**: HTML changes no longer create duplicate posts
- **Event Updates**: Source event changes now update existing posts instead of creating duplicates
- **Fluid Calendar**: Events stay current with automatic updates from source data
- **Multi-Calendar Badge Conflicts**: Fixed badge rendering issues when multiple calendar blocks share same date
- **Filter State Persistence**: Search and date filters now preserve values across page refreshes
- **Modal Accessibility**: Added proper ARIA attributes, dialog role, and keyboard navigation
- **Double Initialization**: Prevented filter system from initializing multiple times on same calendar instance

## [0.1.1] - 2025-11-20

### Added
- **CHANGELOG.md**: Introduced changelog documentation for version tracking
- **Major OOP Refactoring**: Complete alignment with Data Machine core's new architecture patterns
- **New Base Classes**: PublishHandler, FetchHandler, Step, and EventImportHandler for standardized operations
- **WordPressSharedTrait Integration**: Shared WordPress utilities across all handlers
- **TaxonomyHandler Integration**: Centralized taxonomy management with custom venue handler support
- **Handler Discovery System**: Registry-based handler loading with automatic instantiation and execution
- **Dual Architecture Support**: Backward compatibility with legacy handlers while supporting new FetchHandler pattern
- **Version bump**: Updated from 0.1.0 to 0.1.1 to mark major architectural improvements

## [0.1.0] - 2025-11-XX

### Added
- **Initial Release**: Complete events management plugin with block-first architecture
- **Event Details Block**: Rich event data storage with 15+ attributes (dates, times, venue, pricing, performers, organizers)
- **Calendar Block**: Advanced event display with multiple templates and filtering
- **Venue Taxonomy**: Complete venue management with 9 meta fields and admin interface
- **AI Integration**: Data Machine pipeline support for automated event imports
- **REST API Endpoints**: Full REST API implementation under `datamachine/v1/events/*`
- **Import Handlers**: Ticketmaster, Dice FM, Google Calendar, and Universal Web Scraper integrations
- **Schema.org Support**: Google Event JSON-LD structured data generation
- **Map Integration**: Leaflet.js venue mapping with 5 free tile layer options
- **Admin Interface**: Comprehensive settings page with display preferences
- **Template System**: Modular calendar display with 7 specialized templates
- **Performance Optimization**: Background sync to meta fields for efficient queries
