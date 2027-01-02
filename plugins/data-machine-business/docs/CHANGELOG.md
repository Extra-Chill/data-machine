# Changelog

All notable changes to this project will be documented in this file.

Homeboy maintains this file from conventional commits at release time —
do not edit by hand.

## [0.50.0] - 2027-01-02

### Added
- use ability metadata for Data Machine site discovery

## [0.49.1] - 2026-12-30

### Fixed
- keep the sites of a network apart unless they belong together

## [0.49.0] - 2026-12-30

### Changed
- unify Google and Microsoft calendar abilities

## [0.48.0] - 2026-12-30

### Added
- fill private Word templates from media attachments

## [0.47.0] - 2026-12-30

### Added
- connect Gmail and Google Calendar

## [0.46.0] - 2026-12-30

### Added
- save unsent drafts and manage mailbox labels

## [0.45.0] - 2026-12-30

### Added
- post human-approved QuickBooks entries

## [0.44.0] - 2026-12-30

### Added
- add Microsoft Outlook mail and calendar connections

## [0.43.0] - 2026-12-30

### Added
- list connected companies by name

## [0.42.0] - 2026-12-30

### Added
- add read-only access to multiple companies

## [0.41.0] - 2026-12-30

### Added
- honor a person's choice to approve an agent's actions

## [0.40.1] - 2026-12-27

### Fixed
- let read-only analytics users run the Google Analytics ability

## [0.40.0] - 2026-12-23

### Changed
- use the Agents API approval store and resolver

## [0.39.0] - 2026-12-20

### Added
- recurring Mediavine revenue-ledger refresh

## [0.38.3] - 2026-12-20

### Fixed
- separate Mediavine page breakdowns from totals

## [0.38.2] - 2026-12-12

### Fixed
- prevent silent GA and GSC date series truncation

## [0.38.1] - 2026-12-10

### Fixed
- bootstrap translated handlers on init

## [0.38.0] - 2026-12-07

### Added
- core web search ability with provider seam (Exa default)

## [0.37.0] - 2026-12-04

### Changed
- remove 8 unconsumed hooks from business, events and socials

## [0.36.0] - 2026-12-02

### Changed
- remaining abilities return WP_Error on failure

## [0.35.0] - 2026-12-02

### Changed
- abilities return a payload or WP_Error

## [0.34.0] - 2026-12-02

### Changed
- prune zero-consumer and test-only datamachine hooks

## [0.33.0] - 2026-12-01

### Changed
- retire datamachine/v1 execute, analytics and users routes

## [0.32.0] - 2026-11-28

### Added
- GitHub files fetch handler

## [0.31.1] - 2026-11-28

### Fixed
- translate or reject generic CLI flags for aggregate_report

## [0.31.0] - 2026-11-26

### Added
- add daily impact_revenue_refresh system task

## [0.30.0] - 2026-11-25

### Added
- Impact affiliate reader feeding the revenue ledger

## [0.29.0] - 2026-11-24

### Added
- offset pagination for datamachine/revenue-query rows

## [0.28.0] - 2026-11-24

### Added
- add generic revenue ledger with revenue-ingest/revenue-query

## [0.27.0] - 2026-11-23

### Added
- add send and schedule campaign ability

## [0.26.1] - 2026-11-23

### Changed
- remove Amazon Associates revenue reporting

## [0.26.0] - 2026-11-23

### Added
- Amazon Associates affiliate revenue reporting

## [0.25.0] - 2026-11-17

### Changed
- remove chat from Data Machine; agents-api owns chat

## [0.24.0] - 2026-11-16

### Added
- add Exa web search ability and tool

## [0.23.0] - 2026-11-14

### Added
- add read-only Hetzner Cloud integration

## [0.22.0] - 2026-11-06

### Added
- add datamachine/google-search with a clear not-configured error

## [0.21.0] - 2026-11-02

### Added
- approval-gated Stripe Payment Links (#3888 phase 3)

## [0.20.0] - 2026-11-02

### Added
- payment_url renders a pay button (HTTPS only)
- read-only Stripe reports ability (#3888 phase 1)

## [0.19.1] - 2026-10-31

### Changed
- Internal improvements

## [0.19.0] - 2026-10-29

### Added
- branded HTML email invoices via datamachine_email_templates

## [0.18.6] - 2026-10-15

### Fixed
- push campaigns against stock Sendy

## [0.18.5] - 2026-10-15

### Changed
- one config contract for every Sendy ability

## [0.18.4] - 2026-10-11

### Changed
- drop Homeboy review audit

## [0.18.3] - 2026-10-01

### Fixed
- accept multi-dimension totals and reject filters on fixed actions

## [0.18.2] - 2026-10-01

### Changed
- add Homeboy PR workflow (audit, lint, test)

## [0.18.1] - 2026-09-26

### Fixed
- register Cloudflare Turnstile abilities under core datamachine-system category

## [0.18.0] - 2026-09-26

### Added
- Cloudflare Turnstile provider — list/get widgets, read-modify-write domain updates

## [0.17.10] - 2026-09-22

### Fixed
- aggregate_report totals-row bug, named validator failures, GA country cohort scoping
- require BaseTool explicitly in the GA tool-schema WordPress smoke test

## [0.17.9] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.17.8] - 2026-09-22

### Fixed
- aggregate Sendy campaign clicks and opens from real subscriber logs

## [0.17.7] - 2026-09-22

### Fixed
- align sendy-list-campaigns status enum with its own unfiltered semantics

## [0.17.6] - 2026-09-21

### Changed
- adopt the shared Homeboy release train

## [0.17.5] - 2026-09-20

### Fixed
- phrase media-deletion AGENTS.md safety as the dry-run default

## [0.17.4] - 2026-09-08

### Changed
- restore the PHPUnit gate and align smokes with the flattened GA schema

## [0.17.3] - 2026-09-08

### Changed
- cover configured property_id / site_url resolution
- pay down phpstan baseline 48 -> 1

## [0.17.2] - 2026-09-07

### Fixed
- drop redundant array_values on action enum
- flatten google_analytics AI tool schema to a single object

## [0.17.1] - 2026-09-07

### Changed
- migrate Google service account auth to the shared provider

### Fixed
- cache GA service-account token network-wide

## [0.17.0] - 2026-08-19

### Added
- add bounded GA4 aggregate reports
- own image diagnostics and optimization
- own IndexNow provider integration
- expose credential-free Sendy campaign abilities

### Changed
- isolate business provider bootstrap failures

### Fixed
- Fix release quality gates for v0.17.0
- protect appended media derivatives from orphan scans

## [0.16.3] - 2026-07-27

### Changed
- make business agent guidance intent-based

## [0.16.2] - 2026-07-18

### Fixed
- query GA path directions independently

## [0.16.1] - 2026-07-17

### Fixed
- disclose GA landing attribution gaps
- surface Mediavine integrity warnings

## [0.16.0] - 2026-07-17

### Added
- expose Mediavine dimensional reports

## [0.15.0] - 2026-07-16

### Added
- expose GA page acquisition reports
- expose GSC audience segmentation

## [0.14.1] - 2026-07-16

### Changed
- make Mediavine provenance schema gates dependency-free

### Fixed
- aggregate canonical GSC page opportunities
- reconcile GA comparison rows by dimensions

## [0.14.0] - 2026-07-13

### Added
- preserve Mediavine report provenance for downstream attribution

## [0.13.4] - 2026-07-13

### Changed
- centralize business ability registration

## [0.13.3] - 2026-07-12

### Fixed
- restore GSC row click initialization

## [0.13.2] - 2026-07-12

### Fixed
- update Mediavine reporting API contract (#66)
- preserve SERP-captured GSC visibility

## [0.13.1] - 2026-07-11

### Fixed
- discount SERP-captured definition-box queries in GSC opportunity scorer
- enumerate flat __invoke command actions in AGENTS.md section

## [0.13.0] - 2026-07-03

### Added
- auto-scope GSC ability to subsite when on a genuine subdomain

### Fixed
- constrain GSC site_url to the verified property and clarify 403s

## [0.12.0] - 2026-06-28

### Added
- repoint GSC and PageSpeed analytics routes to view_analytics cap

### Changed
- remove hardcoded Extra Chill knowledge from Analytics abilities

## [0.11.1] - 2026-06-27

### Fixed
- allow public/anonymous use of sendy-subscribe ability

## [0.11.0] - 2026-06-21

### Added
- generic Sendy integration (API + read-only metrics)
- GSC opportunity auditor
- mediavine-reports ability (direct GraphQL+CSV fetch)

## [0.10.0] - 2026-06-21

### Added
- content-flags confidence guards (low-sample + query-intent caveat)

## [0.9.0] - 2026-06-21

### Added
- content red-flag detector ability (deterministic triage signatures)

### Changed
- make content-flags outcome-first per empirical validation

## [0.8.0] - 2026-06-21

### Added
- add content-performance ability for within-category engagement audit

### Changed
- align assignment operators in content-performance ability (phpcbf)

## [0.7.0] - 2026-06-16

### Added
- own the google-analytics CLI command in business

### Changed
- reflect DMB AGENTS.md CLI surface via shared introspector

## [0.6.1] - 2026-06-14

### Fixed
- filter network_density GA report to in-network referrers server-side (closes #36)

## [0.6.0] - 2026-06-13

### Added
- add GA4 path_sequence action for true ordered cross-host journeys

## [0.5.0] - 2026-05-30

### Added
- expose hostName in GA4 page_stats + add network_density action
- add Media Hygiene ability + wp datamachine media CLI

## [0.4.1] - 2026-05-23

### Fixed
- register GoogleDrive abilities under datamachine-fetch category

## [0.4.0] - 2026-05-23

### Added
- add pagespeed integration
- feat(google-drive): add download-googledrive ability
- feat(google-drive): add read-googledrive-doc ability
- feat(google-drive): add list-googledrive-files ability

### Changed
- refactor(google-drive): extract Drive client into shared helper

### Fixed
- preserve scope on Google token refresh (closes data-machine#2167)

## [0.3.0] - 2026-05-21

### Added
- add search console integration
- register GA4 tooling
- add Bing Webmaster integration
- add Amazon affiliate link tool
- add Google Search tool
- feat(google-drive): prefer markdown export for Docs and surface file fields top-level
- feat(google-drive): add Drive fetch handler + rename Google auth (closes #7)

### Changed
- Add Discord integration with ability-first architecture
- Add Slack integration and refactor to ability-first architecture
- Add README with setup instructions
- Initial commit: Extract Google Sheets from data-machine core

### Fixed
- migrate Slack/Discord/Google* abilities to semantic categories
- defer Data Machine core check to plugins_loaded
