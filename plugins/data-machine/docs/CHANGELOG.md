# Changelog

All notable changes to Data Machine will be documented in this file.

## [0.326.1] - 2027-01-02

### Changed
- Update wordpress/agents-api to 0.107.0
  - save a run's rename event as the conversation title
  - let a working agent take new messages before its run ends

### Fixed
- stop printing saved secrets

## [0.326.0] - 2027-01-02

### Added
- use ability metadata for Data Machine site discovery

### Changed
- Update wordpress/agents-api to 0.105.1
  - let people rename threads in native channels
- Update automattic/blocks-engine-php-transformer to 0.72.1

## [0.325.1] - 2027-01-02

### Changed
- Update automattic/blocks-engine-php-transformer to 0.72.0

## [0.325.0] - 2027-01-02

### Added
- add a simple chart ability and a make_chart tool for bots

### Changed
- Update automattic/blocks-engine-php-transformer to 0.70.2

## [0.324.3] - 2027-01-02

### Changed
- Update automattic/blocks-engine-php-transformer to 0.70.0

### Fixed
- keep dense chart labels readable and allow private renders

## [0.324.2] - 2027-01-02

### Changed
- Update wordpress/agents-api to 0.105.0
  - add per-agent site response defaults
- Update automattic/blocks-engine-php-transformer to 0.69.9

## [0.324.1] - 2027-01-02

### Changed
- Update automattic/blocks-engine-php-transformer to 0.69.7

### Fixed
- report chat lookup failures separately from access denials

## [0.324.0] - 2027-01-02

### Added
- render analytics dashboards with stack blocks

### Changed
- Update wordpress/agents-api to 0.104.0
  - let agents answer follow-ups without another mention
- Update automattic/blocks-engine-php-transformer to 0.69.6

## [0.323.0] - 2027-01-02

### Added
- update Agents API to 0.103.0

### Changed
- Update automattic/blocks-engine-php-transformer to 0.69.4

## [0.322.3] - 2027-01-02

### Changed
- Update wordpress/agents-api to 0.102.0
  - let agents show waits and activity
  - restrict tool details in shared transcripts
- Update automattic/blocks-engine-php-transformer to 0.69.2

## [0.322.2] - 2027-01-01

### Changed
- Internal improvements
- Update automattic/blocks-engine-php-transformer to 0.68.59

## [0.322.1] - 2027-01-01

### Changed
- render poster backgrounds at the smaller print size in the smoke test

## [0.322.0] - 2026-12-31

### Added
- add another automation like one there is

## [0.321.1] - 2026-12-31

### Changed
- Update wordpress/agents-api to 0.101.4
  - cap streams waiting for queued replies

## [0.321.0] - 2026-12-31

### Added
- add and edit automations with a form

## [0.320.1] - 2026-12-31

### Changed
- Internal improvements
- Update wordpress/agents-api to 0.101.3
  - list the changes in 0.101.2 in the changelog

## [0.320.0] - 2026-12-31

### Added
- add an Automations page that lists everything that runs by itself

## [0.319.2] - 2026-12-31

### Fixed
- let chat clients follow a message that waits for a busy agent

## [0.319.1] - 2026-12-30

### Fixed
- keep the sites of a network apart unless they belong together
- load site ability policy in standalone smoke test

## [0.319.0] - 2026-12-30

### Added
- find automations across a network from WP-CLI

## [0.318.0] - 2026-12-30

### Added
- let an agent propose a single run at a later time

## [0.317.0] - 2026-12-30

### Added
- list and change a network's automations from one site

## [0.316.0] - 2026-12-30

### Added
- name the turn when asking which tools an agent may use

## [0.315.0] - 2026-12-30

### Added
- name the tool on every action it holds for approval
- set an agent's approvals by person and by tool
- let an agent set up automations on other sites of a network

## [0.314.0] - 2026-12-30

### Added
- let agents on outside runtimes propose page edits
- scope agent tool runs to a person in WP-CLI

## [0.313.0] - 2026-12-30

### Added
- raise an action for the person who asked for it

## [0.312.0] - 2026-12-30

### Added
- let an agent propose any automation

## [0.311.0] - 2026-12-30

### Added
- let a site approve one agent's changes for everyone

## [0.310.0] - 2026-12-30

### Added
- ask a person before an agent changes automations
- fill private Word templates from media attachments

## [0.309.0] - 2026-12-30

### Added
- connect Gmail and Google Calendar

## [0.308.0] - 2026-12-30

### Added
- save unsent drafts and manage mailbox labels

### Fixed
- send an agent each source item once

## [0.307.0] - 2026-12-30

### Added
- post human-approved QuickBooks entries

## [0.306.0] - 2026-12-30

### Added
- add Microsoft Outlook mail and calendar connections

## [0.305.0] - 2026-12-30

### Added
- let a mailbox use a connected account
- add read-only access to multiple companies

## [0.304.0] - 2026-12-30

### Added
- let a site be an organization's home

## [0.303.2] - 2026-12-30

### Fixed
- expose agent skills to external runtimes

## [0.303.1] - 2026-12-30

### Fixed
- tell a bot its approval request shows in the conversation

## [0.303.0] - 2026-12-30

### Added
- record in a conversation what an agent sent elsewhere (agents-api 0.96.0)

## [0.302.0] - 2026-12-30

### Added
- wake a waiting bot when its question is answered

## [0.301.0] - 2026-12-30

### Added
- honor a person's choice to approve an agent's actions

## [0.300.0] - 2026-12-29

### Added
- change an agent's tool limits by themselves

## [0.299.0] - 2026-12-29

### Changed
- Internal improvements

## [0.298.0] - 2026-12-29

### Added
- let agents propose an automation in the conversation they answer

## [0.297.0] - 2026-12-29

### Added
- let bots read files sent in conversations, through Agents API 0.92.0

## [0.296.0] - 2026-12-29

### Added
- accept files in conversations, through Agents API 0.90.0

## [0.295.0] - 2026-12-29

### Added
- pause a flow when its owner leaves the site

## [0.294.0] - 2026-12-29

### Added
- let agents run outside WordPress send work to other channels and threads

## [0.293.1] - 2026-12-29

### Fixed
- remove deleted agents from conversations, through Agents API 0.86.1

## [0.293.0] - 2026-12-29

### Added
- list the flows that have a step of a given type

## [0.292.2] - 2026-12-29

### Fixed
- tell Agents API when an agent is deleted

## [0.292.1] - 2026-12-29

### Fixed
- reuse performer terms that differ only by connector, apostrophe or dash

## [0.292.0] - 2026-12-29

### Added
- list the site's other abilities an agent may use

## [0.291.1] - 2026-12-29

### Fixed
- call an agent back when the agents it called on just answer

## [0.291.0] - 2026-12-29

### Added
- update Agents API so an agent is called back once

## [0.290.0] - 2026-12-29

### Added
- say which tools an agent may use, through Agents API 0.85

## [0.289.2] - 2026-12-29

### Fixed
- let an agent change only its own memory files

## [0.289.1] - 2026-12-29

### Fixed
- refuse approved block edits when the block has changed

## [0.289.0] - 2026-12-29

### Added
- let several agents work in one conversation at the same time

## [0.288.0] - 2026-12-29

### Added
- show who is working in a conversation, through Agents API 0.84

## [0.287.0] - 2026-12-28

### Added
- show reply previews and participants in channel threads

## [0.286.0] - 2026-12-28

### Added
- add agent-owned skills and opt-in shared skills

## [0.285.0] - 2026-12-28

### Added
- merge duplicate terms with an explicit apply step

### Fixed
- fail the job when an email flow can't use its mailbox

## [0.284.0] - 2026-12-28

### Changed
- send every message with one step

## [0.283.0] - 2026-12-28

### Added
- let bots answer right in a channel, through Agents API 0.82
- let an outside runtime list and run an agent's tools as that agent
- let an agent's tool policy name any ability

## [0.282.0] - 2026-12-28

### Added
- let a flow's cron schedule have its own timezone

## [0.281.3] - 2026-12-28

### Fixed
- stop registering an agent for the default admin user

## [0.281.2] - 2026-12-28

### Fixed
- let flows read WordPress sites, media and files again

## [0.281.1] - 2026-12-28

### Fixed
- limit the hourly engine_data sweep to recent jobs

## [0.281.0] - 2026-12-28

### Added
- mark items as already processed by a flow step
- include links to found items in agent messages

### Fixed
- fail the run when its RSS feed can't be read

## [0.280.1] - 2026-12-28

### Fixed
- rebuild composed files after an update instead of during it

## [0.280.0] - 2026-12-28

### Added
- let a bot change how it answers when asked, through Agents API 0.81

## [0.279.0] - 2026-12-28

### Added
- list a person's mentions through Agents API 0.80

## [0.278.1] - 2026-12-28

### Fixed
- enforce the Action Scheduler row ceiling on SQLite

## [0.278.0] - 2026-12-28

### Added
- update Agents API to 0.79

## [0.277.0] - 2026-12-28

### Added
- require Agents API 0.77

## [0.276.0] - 2026-12-28

### Added
- require Agents API 0.75

## [0.275.0] - 2026-12-28

### Added
- require Agents API 0.74

## [0.274.1] - 2026-12-27

### Fixed
- redact webhook credentials from flow responses
- skip saved pipeline lookups for ephemeral steps

## [0.274.0] - 2026-12-27

### Added
- require Agents API 0.73

## [0.273.1] - 2026-12-27

### Fixed
- stop a deleted agent's scheduled flows

## [0.273.0] - 2026-12-27

### Added
- return an exported agent bundle inline

## [0.272.0] - 2026-12-27

### Added
- message an agent in a chat as a flow step

## [0.271.1] - 2026-12-27

### Fixed
- keep paused flows paused in agent bundles

## [0.271.0] - 2026-12-27

### Added
- export an agent with its memory to move it to another site

## [0.270.0] - 2026-12-27

### Added
- support curated term aliases

## [0.269.2] - 2026-12-27

### Fixed
- protect webhook credentials in flows and jobs

## [0.269.1] - 2026-12-27

### Fixed
- run cron flows on the site's clock with Agents API 0.68.0

## [0.269.0] - 2026-12-27

### Added
- let a host supply the default model when nothing is configured

## [0.268.2] - 2026-12-27

### Fixed
- name the post in approval requests

## [0.268.1] - 2026-12-27

### Fixed
- link approval requests to their conversation

## [0.268.0] - 2026-12-26

### Added
- write short conversation titles in the background

## [0.267.4] - 2026-12-26

### Fixed
- update Agents API to 0.65.0 and recover dead queue claims

## [0.267.3] - 2026-12-25

### Fixed
- update Agents API to 0.63.0

## [0.267.2] - 2026-12-25

### Fixed
- keep the default agent's saved name

## [0.267.1] - 2026-12-25

### Fixed
- update Agents API to 0.62.1

## [0.267.0] - 2026-12-24

### Added
- run existing abilities as an agent from a chat bridge

## [0.266.4] - 2026-12-24

### Fixed
- assign wordpress_publish taxonomies through TaxonomyHandler

## [0.266.3] - 2026-12-24

### Fixed
- let recurring jobs be turned off by setting and stay paused

## [0.266.2] - 2026-12-23

### Fixed
- release AI slots from the stored lease, not the cache

## [0.266.1] - 2026-12-23

### Fixed
- update Agents API to 0.60.0

## [0.266.0] - 2026-12-23

### Changed
- use the Agents API approval store and resolver

## [0.265.4] - 2026-12-23

### Changed
- retry waiting AI steps less often in long queues

## [0.265.3] - 2026-12-23

### Changed
- Internal improvements

## [0.265.2] - 2026-12-23

### Fixed
- give waiting AI steps slots in order

## [0.265.1] - 2026-12-23

### Fixed
- end agent access when someone leaves a site

## [0.265.0] - 2026-12-23

### Added
- update Agents API to 0.57.0

## [0.264.0] - 2026-12-23

### Added
- update Agents API to 0.56.0

## [0.263.0] - 2026-12-23

### Added
- update Agents API to 0.55.0

## [0.262.0] - 2026-12-22

### Added
- let people choose whether they can chat with an agent

## [0.261.0] - 2026-12-22

### Added
- update agents-api to 0.54.0

## [0.260.0] - 2026-12-22

### Added
- update agents-api to 0.52.0

## [0.259.4] - 2026-12-22

### Fixed
- require agents-api ^0.51.2

## [0.259.3] - 2026-12-22

### Fixed
- require agents-api ^0.51.0

## [0.259.2] - 2026-12-22

### Fixed
- delete an agent's files when they are stored in the database
- give the owner of an imported agent access to it

## [0.259.1] - 2026-12-22

### Fixed
- enforce record, token and tool scope consistently

## [0.259.0] - 2026-12-22

### Added
- list injectable files for an agent named by slug

## [0.258.3] - 2026-12-22

### Fixed
- require agents-api ^0.49.0

## [0.258.2] - 2026-12-22

### Fixed
- keep an agent's cron schedule when it moves to another site
- require agents-api ^0.48.0

## [0.258.1] - 2026-12-22

### Fixed
- migrate pre-identity-scope agents tables on upgrade

## [0.258.0] - 2026-12-22

### Added
- require Agents API 0.47.1

## [0.257.0] - 2026-12-22

### Added
- require Agents API 0.46.1

## [0.256.1] - 2026-12-22

### Fixed
- keep an owner's only agent active when they get another

## [0.256.0] - 2026-12-22

### Added
- list injectable files for an agent named by slug

## [0.255.1] - 2026-12-21

### Fixed
- require agents-api ^0.45.1

## [0.255.0] - 2026-12-21

### Added
- opt-in max_handler_calls for multiple handler calls per packet

## [0.254.0] - 2026-12-21

### Added
- require Agents API 0.43.0

## [0.253.0] - 2026-12-21

### Added
- require Agents API 0.42.1

## [0.252.1] - 2026-12-21

### Fixed
- shed successful job runtime data hourly

## [0.252.0] - 2026-12-21

### Added
- require Agents API 0.39

## [0.251.1] - 2026-12-21

### Fixed
- honor internal linking candidates for custom post types

## [0.251.0] - 2026-12-21

### Added
- require Agents API 0.36

## [0.250.0] - 2026-12-20

### Added
- fetch mail by recipient or approved sender

## [0.249.0] - 2026-12-20

### Added
- require Agents API 0.34

## [0.248.1] - 2026-12-20

### Fixed
- accept typed values for handler checkboxes

## [0.248.0] - 2026-12-20

### Added
- require Agents API 0.33

## [0.247.2] - 2026-12-20

### Changed
- Internal improvements

## [0.247.1] - 2026-12-20

### Fixed
- prevent implicit handler switches in flow updates

## [0.247.0] - 2026-12-20

### Added
- require Agents API 0.31

## [0.246.1] - 2026-12-20

### Fixed
- skip policy-blocked fetches without connection errors

## [0.246.0] - 2026-12-20

### Added
- resolve recording bridge agent tokens to agent slugs

## [0.245.0] - 2026-12-20

### Added
- supply Data Machine chat identity links to Agents API

## [0.244.1] - 2026-12-19

### Fixed
- let registrants own AGENTS.md

## [0.244.0] - 2026-12-19

### Changed
- rename dispatch-message channel param to connector

## [0.243.0] - 2026-12-19

### Added
- reply to email sources when WordPress posts publish

## [0.242.3] - 2026-12-18

### Fixed
- support identity-backed post upserts and late-night calendar SQL

## [0.242.2] - 2026-12-17

### Changed
- Harden core plugin permissions, file handling, and agent authentication

## [0.242.1] - 2026-12-17

### Fixed
- auto-resolve single system_task step in flows update --handler-config

## [0.242.0] - 2026-12-16

### Added
- autop plain-text bodies and a principal-scoped site default template

## [0.241.0] - 2026-12-16

### Added
- site-sender capability for non-manager tool users; replace admin_email From fallback

## [0.240.4] - 2026-12-14

### Fixed
- preserve Exa upstream status and classify quota errors

## [0.240.3] - 2026-12-14

### Fixed
- fence engine-data CAS on stored bytes and cap terminal-accounting replays

## [0.240.2] - 2026-12-14

### Fixed
- recognize completed timer runs between ticks

## [0.240.1] - 2026-12-14

### Fixed
- phrase agent guidance as positive instructions

## [0.240.0] - 2026-12-12

### Added
- list recurring agent tasks in AGENTS.md

## [0.239.3] - 2026-12-12

### Changed
- Report the agent's avatar URL with its injectable memory context

## [0.239.2] - 2026-12-12

### Fixed
- pin private files to a temporary directory in standalone smokes

## [0.239.1] - 2026-12-11

### Fixed
- preserve timeout recovery on SQLite

## [0.239.0] - 2026-12-11

### Added
- give persisted agents an avatar from config icon_url

## [0.238.0] - 2026-12-11

### Added
- require WordPress Agents API 0.24.0

## [0.237.1] - 2026-12-11

### Changed
- cache flow schedules and persisted agents for registry rebuilds

## [0.237.0] - 2026-12-11

### Added
- require WordPress Agents API 0.23.0

## [0.236.4] - 2026-12-11

### Changed
- Report the agent's model with its injectable memory files

## [0.236.3] - 2026-12-10

### Fixed
- migrate legacy credential envelopes

## [0.236.2] - 2026-12-09

### Changed
- cut the plugin down to the diff block and show-diff

## [0.236.1] - 2026-12-09

### Changed
- Bring data-machine-editor into the monorepo, with a client-side show-diff ability

## [0.236.0] - 2026-12-09

### Added
- require Agents API 0.22.0 for the opt-in table conversation store

## [0.235.1] - 2026-12-08

### Fixed
- gate post-blocks abilities by edit_post instead of operator caps

## [0.235.0] - 2026-12-08

### Added
- return iframe/frame embeds so agents can follow embedded widgets

## [0.234.0] - 2026-12-08

### Added
- portrait layout controls for content position, floor, safe area and title cap

## [0.233.1] - 2026-12-07

### Fixed
- record failure cause when stuck-job recovery fails a job

## [0.233.0] - 2026-12-07

### Added
- core web search ability with provider seam (Exa default)

## [0.232.1] - 2026-12-06

### Fixed
- route private-root writers through group-writable put_private_contents

## [0.232.0] - 2026-12-06

### Added
- list-injectable-memory-files returns the agent the files belong to

## [0.231.1] - 2026-12-06

### Fixed
- report attachment paths from email fetch and add --save-to

## [0.231.0] - 2026-12-06

### Added
- fire datamachine_queued_email_result with caller correlation for queued email

### Fixed
- settle in-flight action on deadline exit and gate claims by time budget
- reconcile children when stuck-job recovery terminalizes a parent

## [0.230.4] - 2026-12-06

### Fixed
- keep private files group-writable so CLI agent memory writes succeed

## [0.230.3] - 2026-12-06

### Fixed
- fail before the provider call when no prompt content hydrates

## [0.230.2] - 2026-12-06

### Changed
- List store-supplied memory files as injectable

## [0.230.1] - 2026-12-06

### Fixed
- count bookkeeping progress so the runner does not back off for an hour

## [0.230.0] - 2026-12-06

### Changed
- run the private files migration through the restored migrations API

## [0.229.2] - 2026-12-05

### Fixed
- never web-serve Data Machine private files on any host

## [0.229.1] - 2026-12-05

### Fixed
- move Data Machine private files out of public uploads

## [0.229.0] - 2026-12-05

### Changed
- delete the one-time flow-file attachment repair
- drop stored-config aliases, bundle-state reader fallbacks and dead agent-ping routes
- remove legacy engine, scheduler and job-runtime compat paths

## [0.228.0] - 2026-12-05

### Added
- pass optional qr logo through datamachine/image_generation/qr_image_path

## [0.227.1] - 2026-12-05

### Fixed
- classify packet persistence failures and preflight worker storage writability

## [0.227.0] - 2026-12-05

### Added
- flag absent worker heartbeat in wake briefing and system health

## [0.226.2] - 2026-12-04

### Fixed
- state facts, not WP-CLI commands, in SITE.md

## [0.226.1] - 2026-12-04

### Fixed
- update-event exposes all updatable fields with ignored-field warnings; self-scoped memory writes resolve the agent

## [0.226.0] - 2026-12-04

### Changed
- remove 8 unconsumed hooks from business, events and socials

## [0.225.0] - 2026-12-04

### Changed
- remove 25 unconsumed core filters and actions

### Fixed
- converge pending-actions retired columns from live table state

## [0.224.0] - 2026-12-04

### Changed
- remove 18 unconsumed retention and wake-briefing tuning filters

## [0.223.0] - 2026-12-04

### Changed
- drop PendingActionStore numeric principal columns

## [0.222.5] - 2026-12-04

### Changed
- Scope injectable-files to the caller's active agent by default

## [0.222.4] - 2026-12-04

### Changed
- load classes only through each plugin's Composer autoloader

## [0.222.3] - 2026-12-04

### Changed
- Return memory file contents from injectable-files in one call

### Fixed
- name the default admin agent after the site, not its owner

## [0.222.2] - 2026-12-03

### Changed
- read routine wakes through the Agents API backend contract

## [0.222.1] - 2026-12-03

### Changed
- pass system first-run anchors through the Agents API routine contract

## [0.222.0] - 2026-12-02

### Changed
- remaining abilities return WP_Error on failure

## [0.221.0] - 2026-12-02

### Changed
- abilities return a payload or WP_Error

## [0.220.0] - 2026-12-02

### Changed
- prune zero-consumer and test-only datamachine hooks

## [0.219.4] - 2026-12-02

### Changed
- retire job status repair and remove deprecated CLI spellings

## [0.219.3] - 2026-12-02

### Fixed
- let resolver grants bypass creator scope

## [0.219.2] - 2026-12-02

### Fixed
- replay incomplete terminal accounting on the job reaper schedule

## [0.219.1] - 2026-12-02

### Changed
- 1.0 audit: delete zero-caller abilities, classes, methods and settings

## [0.219.0] - 2026-12-02

### Changed
- remove dead runtime-tool async deferral and RuntimeToolRunStateStore
- delete PostIdentityIndex and drop the datamachine_post_identity table

## [0.218.0] - 2026-12-02

### Changed
- delete drained legacy migrations (chat sessions, mode_models, resume groups)

## [0.217.0] - 2026-12-02

### Added
- GET challenge handshake for flow webhook triggers

## [0.216.0] - 2026-12-02

### Added
- webhook_payload items_path fan-out and image download

## [0.215.4] - 2026-12-02

### Fixed
- let team seats manage terms and own user memory via object-level caps

## [0.215.3] - 2026-12-02

### Fixed
- resolve flow-file context from the Flows repository

## [0.215.2] - 2026-12-02

### Changed
- supply DM queue tuning via Agents API runner policy
- rebuild ScopedDrainService on the Agents API scoped drain

## [0.215.1] - 2026-12-02

### Fixed
- drop dead chat-retention unschedule from the version-bump pass

## [0.215.0] - 2026-12-02

### Changed
- fail closed on plaintext and fingerprint-less stored credentials

## [0.214.0] - 2026-12-01

### Changed
- v2-only batch worklists and token-only processed-item claims

## [0.213.0] - 2026-12-01

### Changed
- delete job-status normalization and legacy AI-concurrency reconciler
- delete legacy input-shape aliases for tools, bundles, schemas, and post identity

## [0.212.0] - 2026-12-01

### Changed
- delete agent schema-repair helpers and dead legacy helpers

## [0.211.0] - 2026-12-01

### Changed
- delete legacy default-mailbox marker and plaintext queued-email payloads
- delete legacy flow-schedule bridge and routine migration
- delete job migrations framework and `wp datamachine migrate`

## [0.210.2] - 2026-12-01

### Changed
- delete dead REST result-presentation helpers

## [0.210.1] - 2026-12-01

### Changed
- delete unused external-token REST routes
- remove duplicate datamachine/v1/actions REST routes in favor of abilities

## [0.210.0] - 2026-12-01

### Changed
- retire datamachine/v1 execute, analytics and users routes

## [0.209.5] - 2026-11-30

### Changed
- native WP-CLI subcommands for agents, chat-identity and external
- drop legacy array import path; reject unsupported bundle schema versions

## [0.209.4] - 2026-11-30

### Changed
- route content and system subcommands through AbilityRunner

## [0.209.3] - 2026-11-30

### Changed
- convert pipelines command family to native WP-CLI subcommand methods
- native WP-CLI subcommands for memory and email
- convert jobs/cycle commands to native WP-CLI subcommands

## [0.209.2] - 2026-11-30

### Fixed
- read actor links directly from usermeta

## [0.209.1] - 2026-11-30

### Changed
- convert flows, flows queue and flows webhook to native WP-CLI subcommands

## [0.209.0] - 2026-11-30

### Changed
- require tagged automattic/blocks-engine-php-transformer ^0.52.29 from Packagist

## [0.208.0] - 2026-11-30

### Changed
- retire datamachine/v1 auth, system, providers, tools and agent-bundles routes

## [0.207.6] - 2026-11-29

### Fixed
- honor dry-run when clearing processed items
- preserve local edits when adopting an agent bundle
- prevent projected agents from recreating deleted identities
- include Data Machine tables in site deletion
- warn when configured auth salts can fall back to the database

## [0.207.5] - 2026-11-29

### Changed
- adopt Agents API 0.18 actors and deferred bootstrap

## [0.207.4] - 2026-11-29

### Fixed
- keep published featured images out of flow storage

## [0.207.3] - 2026-11-28

### Fixed
- adopt Agents API 0.17 and remove the routine-lock workaround

## [0.207.2] - 2026-11-28

### Fixed
- gate email abilities on mailbox ownership, not just use_tools

## [0.207.1] - 2026-11-28

### Fixed
- honor shared keyword, timeframe and OR filters in email fetch

## [0.207.0] - 2026-11-25

### Added
- resolve source URLs to the fetch handler that claims them

## [0.206.0] - 2026-11-25

### Added
- handler-contributed AI guidance via meta['ai_guidance']

## [0.205.8] - 2026-11-24

### Fixed
- honor WP-CLI global --user for USER.md and principal memory

## [0.205.7] - 2026-11-24

### Fixed
- rely on autoloader for wp-ai-client cache classes to avoid redeclare fatals during deploy swaps

## [0.205.6] - 2026-11-23

### Fixed
- let fetch handlers report a failed fetch

## [0.205.5] - 2026-11-22

### Fixed
- merge hands source identity and reservations to the winner

## [0.205.4] - 2026-11-21

### Fixed
- allow read-scoped access to public content

## [0.205.3] - 2026-11-21

### Fixed
- let upload_files users run fetch-wordpress-media

## [0.205.2] - 2026-11-21

### Fixed
- return attachment url/path/mime from upload-media in media-library mode

## [0.205.1] - 2026-11-18

### Fixed
- carry live speaker roles per turn; stop scaffolding stale USER.md role
- gate web_fetch on edit_posts and make action capabilities filterable

## [0.205.0] - 2026-11-17

### Changed
- remove chat from Data Machine; agents-api owns chat

## [0.204.0] - 2026-11-17

### Added
- add wp datamachine tools list/config

## [0.203.2] - 2026-11-16

### Fixed
- make skipped prompt directives loud
- release sync-run claims and terminate job on bounded stop
- match source-rejected processed items by rejection evidence

## [0.203.1] - 2026-11-15

### Fixed
- stop the first packet's engine data leaking into batch children

## [0.203.0] - 2026-11-15

### Added
- mark inserted links with data-dm-link and keep a cumulative link record

## [0.202.3] - 2026-11-15

### Fixed
- add bounded cleanup for the DataPacket store
- purge tool-trace job artifacts in bounded batches

## [0.202.2] - 2026-11-15

### Fixed
- stop creating a unique Action Scheduler group per resume

## [0.202.1] - 2026-11-12

### Fixed
- enforce per-object post capabilities in upsert-post

## [0.202.0] - 2026-11-08

### Added
- resolve {{placeholders}} from the upstream DataPacket

## [0.201.0] - 2026-11-06

### Added
- add datamachine/web-fetch for public pages

## [0.200.6] - 2026-11-06

### Fixed
- let logged-in readers run local-search

## [0.200.5] - 2026-11-02

### Fixed
- keep a flow's recurring schedule when adding a delayed run

## [0.200.4] - 2026-10-31

### Changed
- skip per-request agent reconcile when definitions are unchanged

## [0.200.3] - 2026-10-31

### Changed
- skip per-request AS group and identity-schema probes when verified

## [0.200.2] - 2026-10-31

### Changed
- gate per-request schema convergence behind a stored fingerprint

## [0.200.1] - 2026-10-31

### Fixed
- remove prose Safety block from Data Machine section

## [0.200.0] - 2026-10-31

### Added
- stage on-behalf-of sends as principal-only pending actions

## [0.199.0] - 2026-10-30

### Added
- grantable datamachine_daily_memory cap for read/append

## [0.198.9] - 2026-10-30

### Fixed
- resolve user-session agent principal for authenticated human REST requests

## [0.198.8] - 2026-10-30

### Fixed
- scope daily-memory abilities to the execution principal

## [0.198.7] - 2026-10-30

### Fixed
- let upload_files holders import a URL into the Media Library

## [0.198.6] - 2026-10-26

### Changed
- Remove dead Markdown Database Integration persistence policies

## [0.198.5] - 2026-10-26

### Fixed
- resolve PHP 8.2 permission cache and font-dependent PHPUnit failures

## [0.198.4] - 2026-10-26

### Changed
- fix two smokes broken by combining the #3649 repair PRs

## [0.198.3] - 2026-10-26

### Changed
- repair email, queue, retention and docs contract smokes
- make host-dependent smokes hermetic and resolve toolchain from Homeboy
- derive bootstrap/runtime contract smokes from current service composition
- update workflow/flow smokes to the step_type workflow contract
- add missing WordPress stubs to shared smoke-wp-stubs
- load standalone smokes through composer autoload via shared smoke bootstrap

## [0.198.2] - 2026-10-25

### Fixed
- let operators resolve system-staged actions via --operator-wide

## [0.198.1] - 2026-10-24

### Changed
- Embed preset DPI in rendered images with optional overrides
- Support per-item color and font overrides in stack lists

## [0.198.0] - 2026-10-23

### Added
- composable stack image template

## [0.197.0] - 2026-10-23

### Added
- per-render brand token overrides for image templates

## [0.196.0] - 2026-10-22

### Added
- return public file_urls from render-image-template

## [0.195.5] - 2026-10-22

### Fixed
- release reservations when WordPress deletes the linked post

## [0.195.4] - 2026-10-22

### Fixed
- treat an unchanged compare-and-swap as success, not a conflict

## [0.195.3] - 2026-10-21

### Fixed
- read canonical handler_slugs for single-handler flow steps

## [0.195.2] - 2026-10-21

### Fixed
- bound taxonomy select options and memoize handler field schemas

## [0.195.1] - 2026-10-21

### Fixed
- don't read disposition_id from non-persisted direct claims

## [0.195.0] - 2026-10-21

### Added
- announce agent access and chat identity changes

## [0.194.2] - 2026-10-20

### Fixed
- move PSR-4 test doubles out of the case-colliding tests/Fixtures directory

## [0.194.1] - 2026-10-20

### Changed
- Allow multiple chat actor IDs per user on the same platform

## [0.194.0] - 2026-10-19

### Added
- expose image-template abilities to MCP clients via mcp.public

## [0.193.0] - 2026-10-17

### Added
- add dedicated render_images action for image-template abilities

## [0.192.2] - 2026-10-17

### Fixed
- replace inlined child envelopes with bounded per-child summaries

## [0.192.1] - 2026-10-17

### Fixed
- complete alt-text job as skipped when attachment was deleted before it ran

## [0.192.0] - 2026-10-17

### Added
- display font role for titles

## [0.191.0] - 2026-10-17

### Added
- tight hero QR card, outside label, numbered list, header co-brand logos

## [0.190.0] - 2026-10-17

### Added
- report poster fields dropped to fit the QR-hero layout

## [0.189.0] - 2026-10-17

### Added
- fill hero title width, balance hero spacing, add background_strength

## [0.188.0] - 2026-10-17

### Added
- poster background options (stripes, grid, dots, halftone, glow, image, …)

## [0.187.1] - 2026-10-17

### Changed
- restore default memory registrations after registry resets

## [0.187.0] - 2026-10-16

### Added
- poster QR-hero layout and 300dpi print presets

## [0.186.0] - 2026-10-16

### Added
- generic composable poster image template in core

## [0.185.2] - 2026-10-15

### Fixed
- chat-identity takes --target-user, since WP-CLI consumes --user

## [0.185.1] - 2026-10-15

### Fixed
- honor first_run anchors for recurring system schedules

## [0.185.0] - 2026-10-14

### Added
- return agent-layer memory for actorless non-turn events and expose convention_path

## [0.184.3] - 2026-10-14

### Fixed
- stabilize composed file output

## [0.184.2] - 2026-10-13

### Fixed
- forward messages whose MIME parts lack parameters

## [0.184.1] - 2026-10-12

### Fixed
- signed approval links preview on GET and resolve on confirmed POST; stop route shadowing

## [0.184.0] - 2026-10-11

### Added
- resolve a chat actor to a WordPress person for an agent

### Changed
- drop Homeboy review audit and refactor lint

## [0.183.1] - 2026-10-05

### Fixed
- keep SITE.md snapshot bytes stable

## [0.183.0] - 2026-10-04

### Added
- add pure video render planning

## [0.182.3] - 2026-10-03

### Changed
- Stop retrying provider quota exhaustion and emit a debounced operator signal

## [0.182.2] - 2026-10-01

### Fixed
- store standalone execution files in an isolated bucket

## [0.182.1] - 2026-10-01

### Fixed
- fill empty image alt in post content after generation

## [0.182.0] - 2026-10-01

### Added
- expose named inbox setup and authenticated forwarding

## [0.181.0] - 2026-09-30

### Added
- reclaim InnoDB table space after retention deletes

## [0.180.0] - 2026-09-29

### Added
- recurring job reaper system task, dry-run by default

## [0.179.5] - 2026-09-29

### Fixed
- keep failed step actions for live jobs until the job terminalizes

## [0.179.4] - 2026-09-29

### Changed
- move liveness classifier to Core with one batch scheduler evidence query

## [0.179.3] - 2026-09-29

### Fixed
- cover pending rows with no live Action Scheduler action

## [0.179.2] - 2026-09-29

### Fixed
- drop run_lifecycle.status mirror and fix >191-char live-action lookup

## [0.179.1] - 2026-09-29

### Fixed
- bump agents-api to v0.16.1 (retry transient InnoDB deadlocks in the run-control lock)

## [0.179.0] - 2026-09-29

### Added
- add PermissionHelper::run_as_system for trusted server-side work

## [0.178.4] - 2026-09-28

### Fixed
- bump agents-api to v0.16.0 (legacy workflow seams removed)

## [0.178.3] - 2026-09-28

### Changed
- one site-ownership rule for recurring schedules; behavioural transcript-retention test

## [0.178.2] - 2026-09-28

### Fixed
- sweep batch worklists orphaned by deleted parent jobs

## [0.178.1] - 2026-09-27

### Changed
- UpsertHandler returns a no-write preview in dry-run mode

## [0.178.0] - 2026-09-27

### Added
- datamachine_flow workflow step type that awaits its flow's terminal run-result

## [0.177.13] - 2026-09-27

### Fixed
- resolve the PHPStan findings hidden by smoke-harness shadowing and drop its baseline entries

## [0.177.12] - 2026-09-27

### Changed
- emit the canonical agents-api run result envelope

## [0.177.11] - 2026-09-27

### Fixed
- resolve system-task agent from an explicit system agent setting

## [0.177.10] - 2026-09-27

### Changed
- run Data Machine behind the canonical agents/run-workflow ability

## [0.177.9] - 2026-09-26

### Fixed
- bump agents-api to v0.12.1 (scoped workflow seams, cancellation fencing)

## [0.177.8] - 2026-09-26

### Fixed
- slash post text before wp_insert_post in upsert-post (block JSON with quotes was corrupted)

## [0.177.7] - 2026-09-25

### Fixed
- bump agents-api to v0.12.0 (bounded workflow stores)

## [0.177.6] - 2026-09-24

### Fixed
- sniff real image format before attaching to provider requests

## [0.177.5] - 2026-09-23

### Fixed
- don't let AI-step claimless residue block the disposition short-circuit

## [0.177.4] - 2026-09-23

### Fixed
- refuse a silent cross-filesystem tempnam() fallback in ComposableFileGenerator

## [0.177.3] - 2026-09-23

### Fixed
- bind packet-bound handler tools to sole claim and add model-facing disposition handles

## [0.177.2] - 2026-09-22

### Fixed
- normalize image-template cache file mode to group-writable after copy

## [0.177.1] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.177.0] - 2026-09-22

### Added
- resolve a logo brand token in BrandTokens, including the site icon fallback

### Fixed
- fall back to system font when a font lacks a glyph for a character

## [0.176.22] - 2026-09-20

### Changed
- stop init-time schema ALTER and chat converge

## [0.176.21] - 2026-09-20

### Fixed
- invalidate retired AGENTS.md sections across multisite snapshots
- scan the shared debug.log once at network scope, not per site

## [0.176.20] - 2026-09-20

### Fixed
- run jobs table backfills through an operator-only migrations API

## [0.176.19] - 2026-09-20

### Fixed
- preserve the publication date when upserting an existing post

## [0.176.18] - 2026-09-19

### Fixed
- skip ghost plugin entries and drop descriptions in SITE.md Active Plugins

## [0.176.17] - 2026-09-19

### Changed
- migrate release pipeline onto the reusable homeboy-action release workflow

## [0.176.16] - 2026-09-19

### Fixed
- batch parents stay processing after all children terminal — stale cache read + no durable recheck

## [0.176.15] - 2026-09-19

### Changed
- Keep job status bounded and store error detail separately
- wake-briefing: surface stored credentials that cannot be decrypted

### Fixed
- stop a root-run composition from stranding the service user

## [0.176.14] - 2026-09-17

### Changed
- fail closed when a stored credential cannot be decrypted

### Fixed
- scope compaction context to its authorized agent and user

## [0.176.13] - 2026-09-16

### Fixed
- wake deferred AI step on lease release, cap backoff at 120s, expose lease utilization

## [0.176.12] - 2026-09-13

### Changed
- remove HashGatedRoutineBackend; rely on idempotent agents-api bridge

## [0.176.11] - 2026-09-12

### Changed
- Internal improvements

## [0.176.10] - 2026-09-12

### Fixed
- lock flow schedule reconcile before boot(), not after

## [0.176.9] - 2026-09-12

### Fixed
- classify evidence-pruned jobs separately from no_scheduler_path
- read SectionRegistry inspection back from the agents-api context registry

## [0.176.8] - 2026-09-12

### Changed
- Accept proven transactional table backends for identity reservation
- cover global option collisions

### Fixed
- add Connect/Reconnect button to the Auth Providers settings panel

## [0.176.7] - 2026-09-09

### Changed
- converge flow and system-task scheduling on Agents API Routines
- tranche 4 — migrate Agents admin calls to /wp-abilities/v1 and delete Agents.php; access via agents-api abilities
- tranche 3b — migrate Jobs/Logs/Settings/StepTypes/Handlers/AgentFiles admin calls to /wp-abilities/v1 and delete wrapper routes
- tranche 3a — delete Email and InternalLinks wrapper routes

### Fixed
- prevent global-option registration warnings

## [0.176.6] - 2026-09-07

### Changed
- tranche 2 — migrate Flows admin calls to /wp-abilities/v1 and delete wrapper routes
- tranche 1 — migrate Pipelines admin calls to /wp-abilities/v1 and delete wrapper routes

### Fixed
- resolve next_run from the real scheduled action identity in flows list

## [0.176.5] - 2026-09-07

### Fixed
- preserve sanitizer-derived keys in handler config patches

## [0.176.4] - 2026-09-07

### Changed
- declare dev-only tracked files as intentional release exclusions

### Fixed
- inherit pipeline agent_id when no agent context resolves
- backpressure deferral tick is no longer dropped when queue is still saturated
- prepare WordPress.org release package

## [0.176.3] - 2026-09-07

### Changed
- prove sibling flow creation through REST

### Fixed
- route pipeline CSV imports through ability

## [0.176.2] - 2026-09-07

### Fixed
- drop settled-claim packets before explicit disposition routing

## [0.176.1] - 2026-09-07

### Fixed
- match near-identical short colon suffixes in SimilarityEngine

## [0.176.0] - 2026-09-04

### Added
- add BaseServiceAccountProvider for RFC 7523 JWT-bearer auth

## [0.175.29] - 2026-09-03

### Fixed
- open real transactions when no boundary exists
- avoid WP-CLI global option collisions
- Fix bounded idempotent batch retries

## [0.175.28] - 2026-08-27

### Fixed
- enforce the worker time limit at the process level

## [0.175.27] - 2026-08-26

### Changed
- align composable file assignments
- delete agent memory store factory
- fold provider request assembly into builder
- delete duplicate agent registry facade

### Fixed
- default composable file mode

## [0.175.26] - 2026-08-25

### Changed
- isolate explicit identity fallback query

### Fixed
- make response types explicit
- accept partial content responses

## [0.175.25] - 2026-08-25

### Fixed
- satisfy composition quality gates
- contain abandoned composition

## [0.175.24] - 2026-08-25

### Changed
- remove downstream Agents API scans
- make AgentBundler pass PHPStan

### Fixed
- complete identity reservation retries

## [0.175.23] - 2026-08-25

### Changed
- remove agent template metadata wrapper
- keep CLI registration contract concise
- collapse CLI command registry
- collapse runtime composition providers
- remove redundant ability bootstrap ceremony
- remove conversation result carrier
- stop duplicate step result writes
- centralize taxonomy ability slug
- keep taxonomy adapter net negative
- route taxonomy CLI through abilities

### Fixed
- propagate subagent export profile

## [0.175.22] - 2026-08-24

### Fixed
- mark Jobs permission request unused
- preserve Jobs delete REST error

## [0.175.21] - 2026-08-24

### Changed
- route jobs REST through abilities
- remove problem flows chat wrapper
- move image settings out of tool family
- expect missing ability notice
- preserve projection registration lifecycle
- collapse ability projection shells

### Fixed
- allow null taxonomy reassignment output

## [0.175.20] - 2026-08-24

### Changed
- remove redundant source-inspection appendices
- route processed items through ability
- align direct operation recovery assignments
- restore clean full-tree lint gate

### Fixed
- make Composer autoload safe outside WordPress

## [0.175.19] - 2026-08-24

### Fixed
- resolve engine data when reopening jobs
- make schema normalization converge

## [0.175.18] - 2026-08-23

### Changed
- remove leaking CLI permission case

### Fixed
- make transaction savepoints portable

## [0.175.17] - 2026-08-23

### Changed
- remove dead projected tool handlers
- drive source behavior from step metadata

### Fixed
- preserve refreshed OAuth account fields

## [0.175.16] - 2026-08-23

### Changed
- accept map-only ability tool projections
- remove duplicated source-inspection smokes
- remove dead pre-1.0 state guards

### Fixed
- allow engine data writes without MySQL packet limits
- parse owned JSX in repository ESLint
- restore canonical ability tool execution

## [0.175.15] - 2026-08-23

### Changed
- make canonical test gate fail closed

### Fixed
- schedule network-safe transcript retention

## [0.175.14] - 2026-08-23

### Changed
- remove zero-behavior compatibility wrappers
- remove downstream Intelligence knowledge
- simplify conversation runtime tool mediation

### Fixed
- bound chat migration convergence updates

## [0.175.13] - 2026-08-22

### Changed
- Make pipeline CSV flow export lossless

## [0.175.12] - 2026-08-22

### Changed
- Make Webhook Gate resume single-winner

### Fixed
- stop serializing source-derived block attributes

## [0.175.11] - 2026-08-22

### Fixed
- encrypt queued email payloads at rest

## [0.175.10] - 2026-08-22

### Changed
- Stop pipeline CSV exports from leaking handler secrets

### Fixed
- retry migration updates after deadlocks

## [0.175.9] - 2026-08-22

### Changed
- Preserve migrated email flow authorization
- Clear high-severity production npm advisories
- Establish final pre-1.0 runtime baseline

### Fixed
- preserve queued system authorization

## [0.175.8] - 2026-08-21

### Changed
- Include registered abilities in bundle capabilities

### Fixed
- preserve chat storage in totals
- surface InnoDB table bloat
- update vulnerable Composer dependencies
- enforce ESLint across admin sources

## [0.175.7] - 2026-08-21

### Changed
- complete native ability failure migration

### Fixed
- bound deferred item lifecycle
- enforce pending action authorization receipts
- unify handler config previews and updates
- restore one-time flow cleanup

## [0.175.6] - 2026-08-21

### Changed
- remove vendor names from generic layer
- add bounded job metadata reads

### Fixed
- allow trusted agent scaffold bootstrap
- recover exact stuck job within target limit
- initialize scheduler schema across multisite

## [0.175.5] - 2026-08-20

### Changed
- migrate content and fetch ability failures
- migrate engine and job ability failures
- Align direct ability permission test with WordPress
- add runtime-backed Pipeline Builder fuzz suite
- Add principal-scoped agent memory

### Fixed
- reconcile scheduled packet claims
- preserve scheduled batch state

## [0.175.4] - 2026-08-19

### Fixed
- avoid missing ability registration probe

## [0.175.3] - 2026-08-19

### Changed
- migrate agent auth and memory ability failures

### Fixed
- clear compact summary release lint
- compute compact stuck job count

## [0.175.2] - 2026-08-19

### Fixed
- adopt exact claims in scheduled fanout

## [0.175.1] - 2026-08-19

### Changed
- migrate flow and pipeline failures to WP_Error
- Enforce portable subagent bundle tool policies
- make canonical PHPUnit suite file-isolated

### Fixed
- propagate fanout disposition claims

## [0.175.0] - 2026-08-18

### Added
- support agent-scoped OAuth connections

### Changed
- skip known-red suite on main pushes

### Fixed
- control HTTP error body logging

## [0.174.3] - 2026-08-17

### Fixed
- prepare custom-table queries for Plugin Check

## [0.174.2] - 2026-08-16

### Fixed
- resolve Plugin Check slow-query findings
- resolve Plugin Check hook findings
- resolve packaged Plugin Check errors

## [0.174.1] - 2026-08-16

### Fixed
- recover orphaned pending AI deferrals

## [0.174.0] - 2026-08-16

### Added
- add reproducible agent exports

## [0.173.0] - 2026-08-16

### Added
- add principal-scoped named mailboxes

### Changed
- support packet cache checks in WordPress

## [0.172.31] - 2026-08-15

### Changed
- Avoid synthetic agents on fresh installs

### Fixed
- defer fetch acknowledgement until packet disposition
- preserve successful child scheduler ownership

## [0.172.30] - 2026-08-15

### Fixed
- honor pathless recovery policy in dry runs
- reconcile stale job scheduler ownership

## [0.172.29] - 2026-08-15

### Changed
- move media diagnostics out of core
- move IndexNow out of core

### Fixed
- Fix empty root bundle artifacts
- Fix empty agent bundle policies
- Fix empty subagent artifact maps

## [0.172.28] - 2026-08-13

### Changed
- thin bootstrap into service providers
- Add portable subagent bundle graphs
- Revert "ci: shard Data Machine tests"
- expose capability diagnostics

### Fixed
- paginate image optimization candidates

## [0.172.27] - 2026-08-13

### Fixed
- make artifact retries idempotent

## [0.172.26] - 2026-08-13

### Changed
- extract ability bootstrap provider

### Fixed
- remove all plugin tables on uninstall

## [0.172.25] - 2026-08-13

### Changed
- remove dead ability error adapter
- remove fourth source inspection tranche
- align flow factory fixture with tool recorders

### Fixed
- diagnose exhausted engine data contention

## [0.172.24] - 2026-08-13

### Changed
- remove another source inspection tranche
- use native errors for Jobs adapters
- use native pipeline REST errors

### Fixed
- separate runtime ability execution from registration

## [0.172.23] - 2026-08-13

### Changed
- remove more redundant source inspection smokes
- return native email ability errors
- use native errors for flow REST abilities
- return native chat ability errors
- remove legacy ability tool projections
- remove redundant source contract smokes

### Fixed
- bound engine data persistence

## [0.172.22] - 2026-08-12

### Changed
- keep directory imports canonical
- delegate CLI agent assignments to abilities
- Add partition policy for high-churn tables
- delegate taxonomy term core updates
- delegate taxonomy search queries
- delegate taxonomy term creation to ability
- use native errors for job queries
- keep bundle directories canonical in runner

### Fixed
- delegate chat scheduling validation

## [0.172.21] - 2026-08-12

### Fixed
- make scheduler insert failures recoverable

## [0.172.19] - 2026-08-12

### Changed
- declare canonical CLI aliases once
- remove ability registration facades

### Fixed
- prevent Action Scheduler lock-table exhaustion
- make artifact permissions cleanup-safe

## [0.172.18] - 2026-08-12

### Changed
- support WordPress smoke runtime
- remove duplicate jobs table slug

### Fixed
- select sparse status migration candidates
- allow operator jobs summary diagnostics

## [0.172.17] - 2026-08-12

### Fixed
- normalize persisted job status state

## [0.172.16] - 2026-08-12

### Fixed
- accept bounded claim index plans

## [0.172.15] - 2026-08-12

### Fixed
- align retention hook policy arrays

## [0.172.14] - 2026-08-11

### Fixed
- coalesce recurring schedule reconciliation
- bound pipeline batch action retention

## [0.172.13] - 2026-08-11

### Changed
- assert persistence behavior through hooks

### Fixed
- bound Action Scheduler log snapshots

## [0.172.12] - 2026-08-10

### Changed
- isolate claim migration database mode
- align autoloaded WP Error contract
- align WP Error smoke contract

### Fixed
- verify Action Scheduler claim query plan

## [0.172.11] - 2026-08-09

### Fixed
- bound action scheduler retention queries
- make direct workflow retry atomic

## [0.172.10] - 2026-08-09

### Fixed
- bound pathless batch action lookup

## [0.172.9] - 2026-08-09

### Fixed
- use REST-safe ability union schemas

## [0.172.8] - 2026-08-09

### Fixed
- atomically acquire missing option leases

## [0.172.7] - 2026-08-09

### Changed
- follow centralized file retention counter

### Fixed
- fence stale option lease takeover

## [0.172.6] - 2026-08-09

### Fixed
- make ability provider bootstrap idempotent

## [0.172.5] - 2026-08-09

### Fixed
- restore native Action Scheduler retention

## [0.172.4] - 2026-08-09

### Fixed
- make claim-index migration checks portable

## [0.172.3] - 2026-08-09

### Fixed
- gate Action Scheduler claim index migration

## [0.172.2] - 2026-08-09

### Fixed
- preserve pathless batch recovery semantics

## [0.172.1] - 2026-08-09

### Fixed
- restore high-volume batch queue liveness

## [0.172.0] - 2026-08-07

### Added
- expose safe pipeline configuration contracts
- expose run artifact read contract

### Fixed
- bound idempotent job insert recovery

## [0.171.4] - 2026-08-04

### Changed
- Install capabilities and settings defaults without an activation hook

## [0.171.3] - 2026-08-02

### Changed
- bound option lease concurrency proof

### Fixed
- avoid duplicate IMAP sent copies

## [0.171.2] - 2026-07-29

### Fixed
- make option lease CAS MySQL-safe

## [0.171.1] - 2026-07-29

### Fixed
- drop indexes through native SQLite driver

## [0.171.0] - 2026-07-28

### Added
- support definition-only agents

## [0.170.8] - 2026-07-28

### Fixed
- use portable agent index removal

## [0.170.7] - 2026-07-28

### Fixed
- make SQLite agent index migration idempotent

## [0.170.6] - 2026-07-28

### Changed
- isolate pure PHP ability fixture
- cover late abilities in WordPress runtime

### Fixed
- register abilities after lazy runtime activation

## [0.170.5] - 2026-07-28

### Changed
- Support bounded HTTP response bodies
- Redact HTTP request bodies in logs

### Fixed
- preserve full materialized agent identity scope
- Fix HTTP client CI coverage

## [0.170.4] - 2026-07-27

### Fixed
- recover missing direct job actions

## [0.170.3] - 2026-07-27

### Fixed
- make bulk config previews non-mutating

## [0.170.2] - 2026-07-27

### Fixed
- report persisted terminal transition state

## [0.170.1] - 2026-07-27

### Fixed
- defer task registry initialization

## [0.170.0] - 2026-07-27

### Added
- harden batch fan-out worklists

## [0.169.6] - 2026-07-27

### Fixed
- avoid CLI autoload during introspection

## [0.169.5] - 2026-07-27

### Fixed
- harden dispatcher health evidence

## [0.169.4] - 2026-07-26

### Fixed
- establish delegated owner context for system tasks

## [0.169.3] - 2026-07-26

### Changed
- use jobs table constant in delegated retention coverage

### Fixed
- redact delegated workflow exceptions

## [0.169.2] - 2026-07-26

### Changed
- remove delegated retry duplication

### Fixed
- make multisite root composition deterministic

## [0.169.1] - 2026-07-26

### Changed
- tighten delegated operation regressions

### Fixed
- expose scheduler dispatcher starvation health
- harden delegated operation lifecycle

## [0.169.0] - 2026-07-26

### Added
- add delegated operation contract

## [0.168.18] - 2026-07-26

### Fixed
- distinguish fetch suppression outcomes

## [0.168.17] - 2026-07-26

### Fixed
- preserve metadata for HTTP error responses

## [0.168.16] - 2026-07-25

### Fixed
- reconcile status during post upserts

## [0.168.15] - 2026-07-24

### Fixed
- report real job counts in worker status

## [0.168.14] - 2026-07-24

### Changed
- Refine Data Machine agent routing guidance

## [0.168.13] - 2026-07-24

### Fixed
- preserve meaningful colon title suffixes

## [0.168.12] - 2026-07-23

### Changed
- move generic AGENTS guidance ownership

## [0.168.11] - 2026-07-24

### Fixed
- align AI concurrency fallback with plugin defaults

## [0.168.10] - 2026-07-23

### Fixed
- recover AI continuation scheduling failures

## [0.168.9] - 2026-07-23

### Changed
- Make post identity reservations crash-safe

### Fixed
- defer disposition claims to terminal lifecycle

## [0.168.8] - 2026-07-23

### Fixed
- accept worker recovery negation flag

## [0.168.7] - 2026-07-23

### Fixed
- bootstrap canonical chat abilities

## [0.168.6] - 2026-07-23

### Fixed
- recover pathless child jobs safely

## [0.168.5] - 2026-07-23

### Fixed
- read normalized flow scheduling responses

## [0.168.4] - 2026-07-23

### Fixed
- serialize argument-bearing schedule updates

## [0.168.3] - 2026-07-22

### Fixed
- load job liveness classifier correctly ([#2962](https://github.com/Extra-Chill/data-machine/pull/2962)) (by Chris Huber)

## [0.168.2] - 2026-07-22

### Fixed
- keep AI concurrency contention non-failing ([#2958](https://github.com/Extra-Chill/data-machine/pull/2958)) (by Chris Huber)

## [0.168.1] - 2026-07-22

### Fixed
- replay terminal job accounting safely

## [0.167.0] - 2026-07-22

### Added
- add bulk source eligibility classification ([#2951](https://github.com/Extra-Chill/data-machine/pull/2951)) (by Chris Huber)

## [0.166.0] - 2026-07-22

### Added
- expose bounded raw test handler output ([#2948](https://github.com/Extra-Chill/data-machine/pull/2948)) (by Chris Huber)

### Fixed
- make cross-flow claims owner safe ([#2937](https://github.com/Extra-Chill/data-machine/pull/2937)) (by Chris Huber)

## [0.165.3] - 2026-07-22

### Changed
- enforce datamachine prefix policy ([#2941](https://github.com/Extra-Chill/data-machine/pull/2941)) (by Chris Huber)
- Require signed pending-action authorization receipts ([#2942](https://github.com/Extra-Chill/data-machine/pull/2942)) (by Chris Huber)

### Fixed
- redact nested settings credentials ([#2950](https://github.com/Extra-Chill/data-machine/pull/2950)) (by Chris Huber)

## [0.165.2] - 2026-07-21

### Fixed
- preserve transcript and approval origins
- preserve semantic flow config strings
- make flow creation validation atomic
- exclude runtime metadata from agent exports

## [0.165.1] - 2026-07-21

### Changed
- fix Homeboy workflow startup_failure from undeclared autofix inputs

### Fixed
- avoid duplicate artifact registration during inspection
- consume authoritative tool bindings
- preserve direct job ownership and idempotency

## [0.165.0] - 2026-07-20

### Added
- expose invocation input to action policies

## [0.164.3] - 2026-07-20

### Changed
- extract duplicate keyword filters into shared traits

### Fixed
- propagate acting caller to tool policy

## [0.164.2] - 2026-07-19

### Fixed
- reconcile missing recurring flow actions

## [0.164.1] - 2026-07-13

### Fixed
- flow_diagram pads to 16:9 at native size, never downscales

## [0.164.0] - 2026-07-13

### Added
- flow_diagram renders 16:9 by default, scales to fit

### Changed
- `flow_diagram` template now renders onto a fixed target canvas and centers the diagram within it, defaulting to a 16:9 card (twitter_card, 1200x675) that works as a blog featured image or social share. The diagram grid scales down uniformly to fit the canvas, and callers can override via `preset` or explicit `width`/`height`. Very wide flows still grow the canvas rather than clip.

## [0.163.1] - 2026-07-13

### Fixed
- reconcile recurring Action Scheduler actions safely

## [0.163.0] - 2026-07-13

### Added
- Core `flow_diagram` image template — a brand-agnostic, spec-driven flow diagram (nodes + edges) rendered server-side via GDRenderer. Composable through the existing `datamachine/render-image-template` ability surface (CLI, REST, MCP, PHP): `wp datamachine image render --template_id=flow_diagram --data='{"nodes":[...],"edges":[...]}'`. Core ships only generic structural templates; domain templates remain downstream.

### Changed
- fix image template smoke bootstrap

### Fixed
- `GDRenderer::draw_rounded_rect()` no longer fatals on PHP 8.0–8.3. It called `imagefilledroundedrectangle()` unconditionally, but that builtin is PHP 8.4+; added a manual rounded-rect fallback so rounded nodes render on all supported PHP versions.
- Remove a stray empty tracked `.eslintrc.js` under the Pipelines React assets. It was dev-only cruft with no runtime purpose, excluded from the production build, which caused the release packager's tracked-file parity check to fail.

## [0.162.3] - 2026-07-13

### Fixed
- store credential auth config fields byte-exact

## [0.162.2] - 2026-07-12

### Fixed
- downgrade empty-fetch log from ERROR to INFO (#2873)

## [0.162.1] - 2026-07-12

### Fixed
- decode encoded upload paths once in broken image audit

## [0.162.0] - 2026-07-12

### Added
- multisite-aware broken image reference diagnostic

## [0.161.5] - 2026-07-12

### Fixed
- preserve engine data during inline continuation

## [0.161.4] - 2026-07-12

### Fixed
- track normalized handler post results

## [0.161.3] - 2026-07-12

### Changed
- remove retired FormatBridge fallback

### Fixed
- use ability existence predicate in bundles

## [0.161.2] - 2026-07-11

### Fixed
- guard null source_url in WordPress publish dedup path
- fix(wake-briefing): add freshness stamp, staleness guard, and honest hourly wording

## [0.161.1] - 2026-07-10

### Fixed
- prevent pruned agent resurrection by clearing stale meta and guarding materialization/grants

## [0.161.0] - 2026-07-10

### Added
- agent bundle manifest reconciliation — slug-based diff, status drift, upgrade (#2860)

### Fixed
- stop system tasks from minting per-user agent rows; add agent prune

## [0.160.0] - 2026-07-09

### Added
- bridge wp_agent_can_access_agent into datamachine_can_access_agent

## [0.159.12] - 2026-07-08

### Fixed
- match compound failed statuses in jobs cleanup and retention

## [0.159.11] - 2026-07-06

### Fixed
- update Composer test script for Homeboy review
- Fix review audit and lint findings

## [0.159.10] - 2026-07-05

### Changed
- use review quality commands

### Fixed
- make generic content-publishing tools opt-in for pipeline AI steps

## [0.159.9] - 2026-07-03

### Changed
- Internal improvements

## [0.159.8] - 2026-07-03

### Fixed
- purge dm_ prefix remnants

## [0.159.7] - 2026-07-03

### Changed
- restore test to pull_request command set (#2840)

### Fixed
- harden agent authorize redirect URI matching

## [0.159.6] - 2026-07-03

### Changed
- stop broken upstream wp-codebox from blocking PRs (#2840)

### Fixed
- resolve default agent owner for system-triggered media/SEO task enqueues

## [0.159.5] - 2026-07-03

### Fixed
- carry tool_call/tool_result parts through live agents/chat reply

## [0.159.4] - 2026-07-02

### Fixed
- harden daily-memory no-op classification and make quiet days observable

## [0.159.3] - 2026-07-01

### Fixed
- use php://stdout|stderr streams in smoke tests so they run under the Playground SAPI

## [0.159.2] - 2026-07-01

### Fixed
- retry engine_data CAS on InnoDB deadlocks instead of dropping writes
- require canonical typed artifact outputs

## [0.159.1] - 2026-06-30

### Changed
- Full-migrate packet fan-out to the generic parallel-map contract (single path, hard dependency)

## [0.159.0] - 2026-06-30

### Added
- express packet fan-out as the generic parallel-map step contract

## [0.158.0] - 2026-06-30

### Added
- wire conversation compaction into the live chat loop

### Changed
- fold tool-call and nudge accumulators into turn state (#2803 slice 3)

### Fixed
- materialize bundle agent identity (SOUL.md) on upgrade (#2818)

## [0.157.1] - 2026-06-28

### Changed
- extract conversation-result normalizer with named status constants (#2803 slice 2)

### Fixed
- scrub Extra Chill domain literal from external command error string

## [0.157.0] - 2026-06-28

### Added
- resume multi-step ephemeral workflows from first incomplete step

### Changed
- Conform Data Machine to the canonical flat approval envelope

## [0.156.2] - 2026-06-28

### Changed
- route DM provider turn through default adapter dispatch seam

### Fixed
- make direct/system tasks retryable through JobRetryPolicy

## [0.156.1] - 2026-06-28

### Changed
- fix phpcs findings in provider-turn-adapter slice
- stage default provider-turn adapter adoption seam in conversation loop

## [0.156.0] - 2026-06-27

### Added
- add read-only view_analytics capability tier

### Changed
- Improve bundle source import diagnostics
- Expose runtime package inputs to bundle runs
- Fail incomplete agent bundle waits
- Recognize wrapped typed artifact results
- Normalize typed artifact tool outputs
- Accept typed artifact tool output envelopes
- Accept top-level typed artifact outputs
- Add typed artifact publish handler

## [0.155.0] - 2026-06-26

### Added
- surface PHP fatals, disk pressure, and Action Scheduler bloat in wake briefing
- add Action Scheduler bloat guardrail and retention catch-up

## [0.154.0] - 2026-06-26

### Added
- bound Action Scheduler tables with row-count ceiling + frequent retention
- throttle flow-job admission to cap Action Scheduler queue growth

### Fixed
- satisfy strict phpcs NotPrepared sniff in count_active_jobs
- bound AI concurrency defers to stop runaway action generation

## [0.153.9] - 2026-06-26

### Fixed
- make AS deadlock-resilient runner idempotent and widen retry budget

## [0.153.8] - 2026-06-26

### Fixed
- retry Action Scheduler claim on transient deadlock instead of fataling

## [0.153.7] - 2026-06-26

### Fixed
- retry lifecycle state transitions on transient DB deadlocks

## [0.153.6] - 2026-06-25

### Changed
- Keep runtime tool policy host neutral
- Neutralize runtime vocabulary fixture
- Keep runtime package handler host neutral
- Add runtime package bundle handler
- Skip existing agent table dbDelta on SQLite
- Avoid table helper name collision

### Fixed
- treat daily-memory no-op as success instead of hard failure
- Fix SQLite table existence checks
- Fix tracked items table bootstrap on SQLite

## [0.153.5] - 2026-06-22

### Changed
- style(daily-memory): align assignment in overflow progress-ratio filter
- Neutralize Agents API runtime fixture vocabulary
- Add neutral sandbox tool policy contract
- Use neutral host tool policy fixtures
- Remove Codebox host tool policy alias
- Add generic runtime tool policy schema

### Fixed
- fix(daily-memory): let an over-budget MEMORY.md make compaction progress instead of failing the completion policy every day
- Fix policy smoke filter registration

## [0.153.4] - 2026-06-21

### Fixed
- remove Codebox-specific tool policy parsing

## [0.153.3] - 2026-06-21

### Changed
- Use tagged Blocks Engine transformer release
- Refresh Blocks Engine transformer pin

### Fixed
- remove Codebox-specific tool policy parsing

## [0.153.2] - 2026-06-20

### Changed
- Pin Blocks Engine transformer trunk commit
- Use Blocks Engine transformer for content formats
- Add generic run lifecycle store
- Add indexed run metadata and artifact manifests

### Fixed
- make RunMetrics engine_data writes compare-and-swap safe

## [0.153.1] - 2026-06-19

### Changed
- Add idempotent job creation foundation
- Add append-once engine state ledger writes

### Fixed
- emit real flow config in structured output instead of the table display placeholder
- make FilesystemHelper group-writable chmod best-effort (stop EPERM warnings)

## [0.153.0] - 2026-06-18

### Added
- let internal linking source forward-surface candidates via filter

### Changed
- Add content-addressed DataPacket refs

## [0.152.1] - 2026-06-18

### Changed
- Add replayable engine state ledger
- Add CAS-backed engine data mutations

### Fixed
- stop chat migration phpcs:disable block from unmasking ignored queries

## [0.152.0] - 2026-06-18

### Added
- store chat sessions network-wide so chat follows users across subsites

### Changed
- Expect canonical agent config defaults
- Add portable step result envelopes
- Add portable job artifact refs
- Route delegated runtime tools through result resolver

### Fixed
- green CI for network-wide chat sessions
- Fix step result envelope lint
- Fix job artifact PHPCS lint
- Fix job failure handler formatting
- Fix deterministic job lifecycle states

## [0.151.0] - 2026-06-18

### Added
- make get-post-blocks read prefer in-flight user autosave

### Changed
- align array arrows for new prefer_autosave key
- Store compact engine state trace entries
- Add runtime tool run state store
- Add versioned engine state ledger
- Add deterministic job lifecycle transitions
- Delegate host-owned tools through runtime path
- Normalize agent config and bundle path handling
- Add lightweight ability manifest registration
- Respect host-owned tool policy in runners
- Remove implicit image provider default hook
- Add generic execution metadata queries
- Add explicit handler tool declaration primitive
- Remove image generation provider defaults from core
- Document opaque knowledge corpus bundle extras
- Add generic runtime task ability contract
- Add explicit runtime activation primitive
- centralize plugin settings writes
- centralize retention count primitives
- centralize flow REST ability execution
- Guard duplicate handler registration
- centralize ability lifecycle guards
- satisfy bundle auth resolver lint
- fix bundle egress smoke under WordPress

### Fixed
- Fix engine state ledger lint warnings
- Fix runtime tool state lint issues
- Fix pipeline policy smoke ability registration
- Fix bundle runner workflow path lint

## [0.150.10] - 2026-06-17

### Changed
- align REST result arrays
- align job artifact output payload
- Add bundle source resolver registries
- centralize ability-backed tool adapter
- centralize output contract helpers
- centralize REST ability result handling
- Add REST execution access guard
- Add reusable lifecycle state transition helper

### Fixed
- preserve projected agent config paths
- satisfy job status transition checks
- centralize agent bundle projection ownership
- centralize job status transitions

## [0.150.9] - 2026-06-17

### Changed
- satisfy drain service lint
- satisfy tool schema lint
- satisfy bundle boundary lint

### Fixed
- share scoped Action Scheduler drain service
- normalize tool schemas consistently
- clean up bundle portable boundaries

## [0.150.8] - 2026-06-17

### Fixed
- centralize consumed queue entry primitives
- decouple agents api boundary hooks

## [0.150.7] - 2026-06-17

### Fixed
- centralize ability boundary helpers
- decouple step lifecycle source claims
- share option-backed lease store
- protect ability tool declaration boundaries

## [0.150.6] - 2026-06-17

### Fixed
- match live-origin bundle flows by rename-proof handler identity in adopt (#2683)

## [0.150.5] - 2026-06-17

### Changed
- satisfy typed artifact assertion lint

### Fixed
- support typed artifact output assertions

## [0.150.4] - 2026-06-17

### Changed
- align assignment operators to satisfy phpcs WordPress standard

### Fixed
- honor --dry-run on flows update (handler-config/set-user-message no longer persist)
- stage content-edit pending actions on the calling blog, not the target

## [0.150.3] - 2026-06-16

### Fixed
- pipeline-scoped flow disambiguation for agent adopt
- make flows update --handler-config discoverable + atomic for system_task steps

## [0.150.2] - 2026-06-16

### Fixed
- key bundle artifact matcher + adopt backfill on the unique slug

## [0.150.1] - 2026-06-16

### Fixed
- use public ability lookup after init
- defer scaffold ability lookup during activation

## [0.150.0] - 2026-06-16

### Added
- multisite-aware block-content abilities via optional blog_id

### Fixed
- use Yoda conditions in BlogContext for WordPress lint

## [0.149.0] - 2026-06-16

### Added
- add agent adopt + symmetric bundle artifact matching

## [0.148.11] - 2026-06-16

### Fixed
- relax daily memory expansion cap

## [0.148.10] - 2026-06-16

### Fixed
- clarify daily memory conservation retries

## [0.148.9] - 2026-06-16

### Fixed
- satisfy daily memory log alignment lint
- align daily memory log context

## [0.148.8] - 2026-06-16

### Fixed
- tighten daily memory archive prompt

## [0.148.7] - 2026-06-16

### Fixed
- align bundle output lint
- enforce required bundle run outputs

## [0.148.6] - 2026-06-16

### Fixed
- mark unsatisfied natural completion incomplete

## [0.148.5] - 2026-06-16

### Fixed
- iterate daily memory until completion

## [0.148.4] - 2026-06-16

### Fixed
- reject duplicate daily memory archives
- cook stale main issue backlog

## [0.148.3] - 2026-06-16

### Changed
- Add generic pending-action audit context
- stub artifact hasher in rebase smoke
- register adjacent handler smoke fixture in WordPress
- guard agents api smoke helpers
- add namespaced WP-fn stubs so smokes resolve unqualified core calls (#2643)
- load installed artifact smoke dependencies
- use runtime hooks in extras smoke
- update extras smoke bundle adapter
- align artifact store smoke with snapshots
- load package hasher in rebase smoke
- guard adjacent handler smoke stubs
- skip adjacent handler smoke in WordPress

### Fixed
- read bundle metadata ability tools
- align pending action metadata assignment
- surface scheduler run failures
- consume runtime ability tools in bundle runs
- add scoped daily memory remediation
- diagnose missing ability tool projections

## [0.148.2] - 2026-06-16

### Fixed
- support agent-scoped manual system tasks

## [0.148.1] - 2026-06-16

### Changed
- guard core-function polyfills in smokes against real-WordPress redeclare fatals

## [0.148.0] - 2026-06-15

### Added
- gate AGENTS.md composition in core behind DATAMACHINE_COMPOSE_AGENTS_MD

## [0.147.0] - 2026-06-15

### Added
- make CliCommandIntrospector handle __invoke/__default commands

### Changed
- remove google-analytics CLI command from core

## [0.146.4] - 2026-06-15

### Fixed
- load runtime for agent execution contexts
- load runtime for WP Codebox agent tasks

## [0.146.3] - 2026-06-15

### Fixed
- emit required tool resolution evidence
- Fix agent bundle ability registration for sandbox runs

## [0.146.2] - 2026-06-15

### Fixed
- classify failed bundle statuses

## [0.146.1] - 2026-06-15

### Fixed
- make add_processed_item race-safe with atomic upsert

## [0.146.0] - 2026-06-14

### Added
- shed engine_data from terminal jobs via retention (#2622)

### Changed
- skip stub-driven load-order simulation under real WordPress
- fix stale tool-name alias assertion in RequestBuilderMultimodalTest

## [0.145.1] - 2026-06-14

### Fixed
- clear PHPCS lint debt from AS retention cleanup + neighbouring alignment

## [0.145.0] - 2026-06-14

### Added
- batch Action Scheduler retention + per-hook age + opt-in OPTIMIZE

## [0.144.1] - 2026-06-13

### Changed
- style(agents-md): align equals sign in CliCommandIntrospector to clear phpcs lint warning

## [0.144.0] - 2026-06-13

### Added
- feat(agents-md): context-safe CLI command-tree introspection helper for section generators (#2613)

## [0.143.0] - 2026-06-13

### Added
- add admin scale fixture command

### Fixed
- satisfy benchmark fixture lint
- move admin scale setup to benchmark fixture

## [0.142.8] - 2026-06-12

### Changed
- Persist fail-job diagnostics in engine data
- Preserve failed tool diagnostics

### Fixed
- terminal disposition tools end the conversation and never overwrite each other
- Fix recovered tool result classification

## [0.142.7] - 2026-06-08

### Fixed
- honor runtime tool aliases in completion assertions

## [0.142.6] - 2026-06-08

### Changed
- cover host context binding precedence

### Fixed
- alias provider tool names

## [0.142.5] - 2026-06-08

### Changed
- opt-in ability tools resolve for sandbox runs
- Require bundled Agents API runtime
- Use Agents API identity store for agent materialization

### Fixed
- rely on bundled Agents API runtime

## [0.142.4] - 2026-06-08

### Changed
- repair memory bundle policy smoke

### Fixed
- degrade orphaned-pipeline and external HTTP failures to warning

## [0.142.3] - 2026-06-08

### Fixed
- delegate context bindings to Agents API

## [0.142.2] - 2026-06-08

### Fixed
- use canonical agent memory store resolver

## [0.142.1] - 2026-06-08

### Fixed
- prioritize Data Machine runtime bundle imports

## [0.142.0] - 2026-06-08

### Added
- per-agent network scope for wake_briefing on multisite

## [0.141.4] - 2026-06-08

### Changed
- update block format bridge dependency

### Fixed
- register wake_briefing_enabled in the settings allowlist

## [0.141.3] - 2026-06-07

### Fixed
- record direct tool result envelopes

## [0.141.2] - 2026-06-07

### Fixed
- record direct tool metadata payloads

## [0.141.1] - 2026-06-07

### Fixed
- fix Agents API conversation turn runner
- treat explicitly-empty enabled_tools as deny-all-optional (#2573)
- Fix inline runtime agent bundle imports

## [0.141.0] - 2026-06-07

### Added
- expose registered injectable memory files as a queryable list
- wake_briefing — felt agent continuity on wake

### Fixed
- correct stale AIStep comments implying per-step model fields exist

## [0.140.1] - 2026-06-06

### Fixed
- auto-bind job_id for handler-class tools so satellite handlers can't drop it (#2560)

## [0.140.0] - 2026-06-06

### Added
- escalate recurring schedules rejected on every tick

### Changed
- Harden tool ability execution contract
- Preserve workflow tool recorders in step configs
- reduce no-op release checks

## [0.139.39] - 2026-06-05

### Changed
- Align tool recorder projection assignment
- Project bundle tool recorders onto AI steps

### Fixed
- Fix tool recorder projection lint

## [0.139.38] - 2026-06-05

### Changed
- Record wrapped tool result data

## [0.139.37] - 2026-06-05

### Changed
- Record tool results into bundle engine data

### Fixed
- Fix tool recorder lint

## [0.139.36] - 2026-06-05

### Changed
- Preserve fetch handler error messages

## [0.139.35] - 2026-06-05

### Changed
- Preserve step execution error messages

## [0.139.34] - 2026-06-05

### Changed
- Update fetch handler return contract tests
- Fail fetch steps on handler errors

## [0.139.33] - 2026-06-05

### Changed
- Fail agent bundle no-item outcomes

## [0.139.32] - 2026-06-05

### Changed
- Apply agent bundle flow step patches

### Fixed
- Fix agent bundle patch lint

## [0.139.31] - 2026-06-05

### Changed
- Project declared bundle outputs

## [0.139.30] - 2026-06-05

### Fixed
- Fix declared tool context bindings

## [0.139.29] - 2026-06-04

### Changed
- Delegate runtime-tool lifecycle to Agents API
- align image generation tool projection expectations
- Project global tools through abilities
- Avoid unsafe late ability registration
- Migrate taxonomy ability failures to WP_Error
- Implement Agents API workflow recorder lookups

### Fixed
- Fix runtime tool lifecycle alignment
- align mediated tool result formatting
- stamp runtime agent identity for bundle runs
- restore provider tool call extraction
- align provider turn adapter handoff
- accept provider turn request objects
- satisfy artifact surface lint checks
- Fix workflow recorder lookup formatting
- Fix provider turn tool extraction delegation
- align provider turn adapter with loop signature
- pass provider turn runner to conversation loop
- support inline agent bundle imports
- make job artifact surfaces generic

## [0.139.26] - 2026-06-04

### Changed
- Preserve runtime chat permission grants

## [0.139.25] - 2026-06-04

### Changed
- Honor runtime principals for agents chat

## [0.139.24] - 2026-06-04

### Fixed
- Fix Action Scheduler data-machine group registration

## [0.139.23] - 2026-06-04

### Changed
- Expose semantic bundle run outputs

### Fixed
- Fix bundle output assignment alignment

## [0.139.22] - 2026-06-04

### Changed
- Update AI step mode plumbing smoke
- Allow bundle runs to set pipeline model config

## [0.139.21] - 2026-06-04

### Changed
- Add runtime agent bundle runner contract

### Fixed
- align runtime bundle runner style

## [0.139.20] - 2026-06-04

### Changed
- Allow agent bundle runs to return final engine data

## [0.139.19] - 2026-06-04

### Fixed
- prevent RecurringScheduler from creating duplicate recurring chains when AS datastore not ready

## [0.139.18] - 2026-06-04

### Changed
- Add headless agent bundle runner
- Update Agents API runtime tool contracts
- Update Agents API provider-turn contract
- gate substrate top-up on cheap canary check, fix docblocks
- Use provider-turn adapter for wp-ai-client dispatch

### Fixed
- clear release lint blockers
- bump agents-api lock to restore host tool visibility
- don't rely on $wp_filesystem global in MediaAbilitiesTest
- align runtime tool contract formatting
- preserve legacy runtime tool requests
- adapt runtime tool broker contracts
- bound internal-linking graph build to avoid 512MB OOM
- unconditionally top up agents-api substrate to prevent hasher fatal
- keep processed-item conventions generic

## [0.139.16] - 2026-06-04

### Changed
- use neutral corpus refresh fixtures

### Fixed
- preserve tool transcripts for wp-ai-client replay
- document corpus refresh processed-item conventions

## [0.139.15] - 2026-06-04

### Changed
- Add generic corpus system tasks

### Fixed
- Fix corpus system task lint

## [0.139.14] - 2026-06-04

### Fixed
- Fix corpus job surface lint
- expose corpus job artifact surfaces

## [0.139.13] - 2026-06-03

### Fixed
- scope tool source ordering to active registry

## [0.139.12] - 2026-06-03

### Fixed
- guard against agents-api dual-load version skew on bootstrap

## [0.139.11] - 2026-06-03

### Fixed
- align agent context propagation tests
- expose composable memory section provenance

## [0.139.10] - 2026-06-03

### Fixed
- resolve owning agent on flow/pipeline creation to prevent agent_id=NULL orphans

## [0.139.9] - 2026-06-03

### Fixed
- honor agents chat runtime controls

## [0.139.8] - 2026-06-03

### Fixed
- stabilize Agents API chat contracts
- avoid full graph builds for cold backlinks
- preserve Data Machine mediated tool semantics
- mediate conversation tools through Agents API

## [0.139.6] - 2026-06-03

### Fixed
- expose ability tool projections helper
- mark link diagnosis input unused
- keep backlink limit change lint-clean
- bound backlink ability responses
- preserve Agents API tool result payloads
- handle runtime agent bundle imports
- honor import-agent ability scope
- require explicit tool context bindings
- keep agent ability registration class-only
- drain targeted jobs reliably
- support late agent ability registration
- enforce token scopes in permission lifecycle

## [0.139.4] - 2026-06-03

### Changed
- remove legacy ai provider bridge

## [0.139.3] - 2026-06-03

### Fixed
- pass agent context to manual system tasks

## [0.139.2] - 2026-06-02

### Fixed
- preserve chat tool execution summaries
- prefer canonical pending action abilities
- route chat sessions through canonical abilities

## [0.139.1] - 2026-06-02

### Fixed
- carry chat tool summaries from orchestrator

## [0.139.0] - 2026-06-02

### Added
- expose ability-backed tool declarations

### Fixed
- expose agents chat tool execution summaries

## [0.138.16] - 2026-06-02

### Fixed
- align text tool parser assignments
- skip incomplete text tool calls

## [0.138.15] - 2026-06-02

### Fixed
- parse named text tool calls

## [0.138.14] - 2026-06-02

### Fixed
- satisfy result contract static analysis
- satisfy atomic artifact lint
- satisfy conversation manager lint
- make step and tool results explicit
- write job artifact files atomically

## [0.138.13] - 2026-06-02

### Changed
- centralize bootstrap dependency checks

### Fixed
- remove legacy migration repair paths

## [0.138.12] - 2026-06-01

### Fixed
- Fix resolver grant lint
- require pending action resolver grants

## [0.138.11] - 2026-06-01

### Fixed
- pass identity context to action policies

## [0.138.10] - 2026-06-01

### Changed
- cover explicit runtime tool bindings

### Fixed
- scope pending action access
- enforce agent access for canonical chat
- surface runtime tool source diagnostics
- harden tool approval contracts

## [0.138.9] - 2026-06-01

### Fixed
- parse tag-style text tool calls

## [0.138.8] - 2026-06-01

### Fixed
- merge top-level tool result fields

## [0.138.7] - 2026-06-01

### Fixed
- satisfy tool result exposure lint
- expose top-level tool result fields

## [0.138.6] - 2026-06-01

### Fixed
- block repeated tools until required follow-up

## [0.138.5] - 2026-05-31

### Fixed
- bound large tool trace arguments

## [0.138.4] - 2026-05-31

### Changed
- Decouple pipeline-editing surface into core pipeline_editor mode

## [0.138.3] - 2026-05-31

### Fixed
- preserve extension artifact type slugs

## [0.138.2] - 2026-05-31

### Changed
- Report bundle artifact persist failures

## [0.138.1] - 2026-05-31

### Fixed
- ensure bundle artifact table during import

## [0.138.0] - 2026-05-31

### Added
- add datamachine_indexnow_skip_auto_submit filter for bulk ops
- add opt-in normalized-name matching to resolve-term

## [0.137.2] - 2026-05-31

### Fixed
- use WP Codebox WordPress setting

## [0.137.1] - 2026-05-30

### Changed
- clear phpcs lint debt (release preflight)

## [0.137.0] - 2026-05-30

### Added
- scaffold Working Style section in default USER.md

## [0.136.1] - 2026-05-30

### Changed
- remove Discord coupling from generic AgentCall transport, add payload formatter hook (closes #2373)

### Fixed
- derive fallback email sender from site instead of hardcoded domain (closes #2374)

## [0.136.0] - 2026-05-30

### Added
- add blog ID and last-updated to NETWORK.md sites table; label SITE.md as current-site

### Changed
- Remove legacy Agents API compatibility shims
- Retry cURL empty reply AI failures
- Converge bundle artifacts on agent packages
- Add Agents API workflow job bridge
- Delegate tool execution mediation to Agents API
- Make agents/chat the canonical chat entry point
- Collapse tool source registry onto Agents API
- Normalize conversation loop diagnostics shape
- Require agent context for queued execution

### Fixed
- migrate admin entry points to createRoot for React 19
- stop truncating plugin descriptions in generated SITE.md
- skip unused worker status checks
- thread chat interrupt sources through runtime
- add job-claiming worker mode
- add lane-scoped worker locks
- reclaim split-cache stale worker locks
- defer send-email ability translations
- reclaim sticky stale worker locks
- harden settings and site context freshness
- mark silent max-turn tool runs incomplete
- register image optimization abilities
- hoist frontend email abilities
- Fix packaged Plugin Check errors
- Fix request input sanitization findings

## [0.135.3] - 2026-05-28

### Changed
- Separate step execution status from packet transport

### Fixed
- make oauth account scope fallback explicit

## [0.135.2] - 2026-05-28

### Changed
- Emit transcript and tool trace artifact files

### Fixed
- format array flow settings summaries

## [0.135.1] - 2026-05-28

### Fixed
- align hashable artifact formatting
- export hashable job trace artifacts

## [0.135.0] - 2026-05-28

### Added
- add source inventory system task

### Changed
- expect system task workflows to use step type
- Refresh Agents API runtime lock
- cover tracked item state transitions

### Fixed
- align workflow specs on step type contract
- honor allow policy for opt-in tools
- satisfy tool call array lint
- align tool trace metadata formatting
- harden system task workflow contracts
- parse fenced json tool call arrays
- preserve generic tool trace metadata

## [0.134.2] - 2026-05-27

### Fixed
- parse json tool call text envelopes

## [0.134.1] - 2026-05-27

### Fixed
- align xml parser assignment
- avoid strip_tags in xml tool parsing
- parse xml tool calls from text responses

## [0.134.0] - 2026-05-27

### Added
- expose generic content format conversion filter

### Fixed
- import flow step config in pipeline helpers

## [0.133.5] - 2026-05-27

### Fixed
- reclaim stale worker locks

## [0.133.4] - 2026-05-27

### Fixed
- harden worker memory and lock cleanup

## [0.133.3] - 2026-05-27

### Fixed
- satisfy drain deadline validation
- stop drain batches before timeout margin

## [0.133.2] - 2026-05-27

### Fixed
- avoid private job summary calls
- keep worker status compact
- make worker job status lightweight

## [0.133.1] - 2026-05-27

### Fixed
- hoist image-template registration out of runtime gate

## [0.133.0] - 2026-05-27

### Fixed
- guarantee category registration before ability registration on multisite subsites
- satisfy queue trim repair lint
- add runtime queue trim repair command

## [0.132.4] - 2026-05-23

### Changed
- Add bounded sync runner for exploration

### Fixed
- document direct database query exceptions
- Fix jobs list field hydration at operator scale
- delegate daily memory conservation
- scope agent authorize consent
- lighten pipeline admin list reads
- normalize WP Ability errors for legacy callers
- bundle agents api for release
- fail jobs when next-step scheduling fails
- protect active batch parents during recovery
- finalize completed pipeline batch parents
- require handler completion before natural finish
- report chat list message counts

## [0.132.3] - 2026-05-22

### Changed
- Classify empty AI packet diagnostics

## [0.132.2] - 2026-05-22

### Fixed
- add oauth account update helpers

## [0.132.1] - 2026-05-22

### Fixed
- recover stale in-progress step actions

## [0.132.0] - 2026-05-22

### Added
- add flow config pre-save filter

## [0.131.10] - 2026-05-22

### Fixed
- avoid runtime-branded agent descriptions

## [0.131.9] - 2026-05-22

### Changed
- Expose pipeline outcome classes

## [0.131.8] - 2026-05-22

### Fixed
- split wp ai client cache classes

## [0.131.7] - 2026-05-22

### Fixed
- clear remaining lint warnings

## [0.131.6] - 2026-05-22

### Fixed
- clean formatting lint blockers

## [0.131.5] - 2026-05-21

### Fixed
- align fetch ability schemas

## [0.131.4] - 2026-05-21

### Fixed
- clean remaining lint blockers

## [0.131.3] - 2026-05-21

### Fixed
- clean lint blocker formatting

## [0.131.2] - 2026-05-21

### Changed
- remove search console from core
- remove GA4 tooling from core
- narrow adjacent handler smoke assertion
- remove Bing Webmaster from core
- remove Google Search tool from core
- remove pagespeed from core

### Fixed
- add source-rejected processed item replay tooling
- back off empty drain queue ticks
- persist source disposition diagnostics
- clean internal linking lint
- remove stale Amazon core registration

## [0.131.1] - 2026-05-21

### Changed
- remove Amazon affiliate tool from core

## [0.131.0] - 2026-05-21

### Added
- add filter hooks so taxonomy-owning plugins can enrich AI tool descriptions and refuse AI-supplied values

## [0.130.2] - 2026-05-20

### Changed
- deprecate oauth account context writes

## [0.130.1] - 2026-05-20

### Changed
- deprecate oauth get account context

## [0.130.0] - 2026-05-20

### Added
- add oauth account context resolver

## [0.129.0] - 2026-05-20

### Added
- add explicit oauth agent account api

## [0.128.1] - 2026-05-20

### Fixed
- inspect direct workflow AI packets
- satisfy outcome metrics CI checks
- expose generic job outcome metrics

## [0.128.0] - 2026-05-20

### Added
- add explicit oauth site account api

## [0.127.11] - 2026-05-20

### Fixed
- summarize all matching pending actions

## [0.127.10] - 2026-05-20

### Changed
- deprecate auth disconnect cli verb

## [0.127.9] - 2026-05-20

### Changed
- share rest url smoke stub

## [0.127.8] - 2026-05-20

### Changed
- remove redundant action scheduler guards

## [0.127.7] - 2026-05-20

### Fixed
- align taxonomy CLI ability contract

## [0.127.6] - 2026-05-20

### Fixed
- guard pending action observer registration

## [0.127.5] - 2026-05-20

### Fixed
- run fetch handlers as flow owner
- satisfy oauth settings lint
- reconcile stale oauth state errors

## [0.127.4] - 2026-05-20

### Fixed
- preserve fetch step failures

## [0.127.3] - 2026-05-20

### Fixed
- accept canonical chat session owners

## [0.127.2] - 2026-05-20

### Fixed
- pass resolver context to pending actions

## [0.127.1] - 2026-05-20

### Fixed
- skip empty drain queue runs

## [0.127.0] - 2026-05-20

### Added
- add signed pending action resolution urls

## [0.126.0] - 2026-05-20

### Added
- dispatch pending action lifecycle observers

## [0.125.0] - 2026-05-20

### Added
- expose composable section provenance

## [0.124.9] - 2026-05-19

### Fixed
- deduplicate bundle config payload helpers

## [0.124.8] - 2026-05-19

### Fixed
- surface agentless flow ownership drift

## [0.124.7] - 2026-05-19

### Fixed
- preserve nested memory section headings

## [0.124.6] - 2026-05-19

### Fixed
- align legacy migrator formatting
- add operator-invoked legacy handler shape migrator

## [0.124.5] - 2026-05-19

### Fixed
- register network memory only on multisite

## [0.124.4] - 2026-05-19

### Changed
- decouple memory injection from mode slugs
- use interactive scope for agent memory

### Fixed
- preserve local memory context metadata
- include chat memory for custom interactive modes

## [0.124.3] - 2026-05-19

### Fixed
- align bundle rebase assignments
- reject legacy handler flow fields

## [0.124.2] - 2026-05-19

### Fixed
- rebase agent config bundle paths

## [0.124.1] - 2026-05-19

### Fixed
- parse repeated system run params from argv

## [0.124.0] - 2026-05-19

### Added
- propagate calling_user_id through AI invocation payload
- wp datamachine auth revoke command with per-user support
- audit log on successful per-user account reads
- add datamachine_resolve_oauth_account_for_user filter
- add per-user account API to BaseAuthProvider

### Fixed
- align auth ability assignments

## [0.123.3] - 2026-05-19

### Fixed
- include batch parent jobs in scoped drain
- preserve repeatable system run params

## [0.123.2] - 2026-05-19

### Fixed
- fail empty bundle upgrade applies

## [0.123.1] - 2026-05-19

### Fixed
- align AI failure diagnostics
- preserve AI failure diagnostics

## [0.123.0] - 2026-05-19

### Added
- scope drain by job id

### Fixed
- honor user principals in agent access store
- run drain actions without nested cli
- preserve workflow handler config fields
- isolate action scheduler drain failures
- align memory artifact assignments
- preserve resolved agent memory artifact scope

## [0.122.7] - 2026-05-18

### Fixed
- scope handler tool cache by job config

## [0.122.6] - 2026-05-18

### Fixed
- prevent duplicate path stubs

## [0.122.5] - 2026-05-18

### Fixed
- download all attachments instead of only the first

## [0.122.4] - 2026-05-18

### Fixed
- allow pending job cancellation

## [0.122.3] - 2026-05-18

### Changed
- update flow config unit fixtures
- require canonical flow step config

## [0.122.2] - 2026-05-18

### Fixed
- unify multi-mode model resolution

## [0.122.1] - 2026-05-18

### Fixed
- require canonical system task type field

## [0.122.0] - 2026-05-18

### Added
- add consult agent tool
- add agent chat tool

### Fixed
- keep consult agent tool definition

## [0.121.1] - 2026-05-18

### Changed
- make alt text fixture setup filesystem-independent

### Fixed
- preserve workflow system task settings

## [0.121.0] - 2026-05-18

### Added
- add datamachine_engine_snapshot filter at job init

## [0.120.0] - 2026-05-18

### Added
- send-email template registry + queued variant (closes #2064)

## [0.119.5] - 2026-05-18

### Changed
- clarify system task contracts

### Fixed
- require canonical system task setting
- drop legacy recurring task hook execution

## [0.119.4] - 2026-05-18

### Fixed
- support principal-owned session reads
- support nested agent config paths

## [0.119.3] - 2026-05-17

### Fixed
- preserve nested params in handler/settings JSON fields

## [0.119.2] - 2026-05-17

### Fixed
- avoid hard principal transcript dependency

## [0.119.1] - 2026-05-17

### Changed
- Guard principal access store adapter registration

## [0.119.0] - 2026-05-17

### Added
- switch release pipeline to homeboy-native release workflow

### Fixed
- preserve multimodal content blocks through wp-ai-client conversion

## [0.118.1] - 2026-05-17

### Fixed
- satisfy bundle artifact lint
- align completion assertion payload
- apply core bundle artifacts
- surface missing AI completion assertions

## [0.118.0] - 2026-05-16

### Added
- feat(system-task): DispatchMessageTask wrapping agents/dispatch-message
- add WordPress Playground marketing blueprint

### Fixed
- remote_path relative to project base_path

## [0.117.0] - 2026-05-16

### Added
- add external login primitives

### Fixed
- align rebased approval payload
- approve safe rebased bundle artifacts

## [0.116.3] - 2026-05-16

### Fixed
- preserve local agent config on bundle upgrades
- retain AI tool results across conversation turns
- complete assertion-only non-handler AI runs
- read direct workflow static prompts
- align principal sessions with WordPress workspace
- emit packets for assertion-only AI completions
- list principal-owned chat sessions by owner
- support principal-owned conversation store

## [0.116.2] - 2026-05-16

### Changed
- move release-asset build to release.published trigger

### Fixed
- reconcile completed processing artifacts
- normalize chat turn modes

## [0.116.1] - 2026-05-16

### Fixed
- preserve bundle flow step settings

## [0.116.0] - 2026-05-15

### Added
- allow disabling AI directives

### Changed
- fix directive policy alignment
- publish release asset zip
- Add transcript owner isolation

### Fixed
- align job reconciliation assignments
- Fix chat handler alignment
- prepare status reconciliation wildcards
- reconcile successful job status artifacts
- Fix transcript owner lint
- resolve CLI memory agent context

## [0.115.0] - 2026-05-15

### Added
- diagnose processing job liveness

### Fixed
- align liveness total summary formatting
- align liveness summary formatting

## [0.114.0] - 2026-05-15

### Added
- support multi-mode AI runs

### Changed
- phpcbf-formatted multi-mode changes
- Add audience grants for agent access

### Fixed
- clarify stuck job recovery output
- Fix audience grant dependency and lint
- clean up upsert attribution lint
- append source attribution on upsert

## [0.113.1] - 2026-05-15

### Fixed
- pipeline-policy tools follow pipeline mode inheritance

## [0.113.0] - 2026-05-15

### Added
- support custom mode tool inheritance via filter
- expose AI runtime provenance

### Changed
- align provenance formatting

### Fixed
- preserve scheduled jobs during stuck recovery
- ignore future source publication dates
- preserve original source attribution on posts
- complete agent chat after tool calls

## [0.112.0] - 2026-05-15

### Added
- support custom chat execution modes

### Changed
- align settings ability arrays
- align chat handler assignments

### Fixed
- target active WP Cloud plugin path
- guard MemoryFileRegistry against missing agents-api at bootstrap
- raise queue tuning operator ceilings
- expose pipeline AI concurrency settings
- inherit chat model for custom chat modes
- add items schemas for block chat tools

## [0.111.0] - 2026-05-14

### Added
- add HTTP Basic auth refs
- add active agent preference
- add generic HTTP proxy auth options
- register agents api host stores
- expose Data Machine agent access store
- allow AI steps to choose agent mode
- add source inventory profiling ability
- emit system task data packets

### Changed
- Expose persisted agents to Agents API
- align OAuth state coverage with nonce-keyed transients
- use reusable Homeboy workflow

### Fixed
- load full flow configs in pipelines admin
- match active agent property alignment
- align active agent lint formatting
- preserve principal active agent precedence
- include OAuth2 code in token exchange
- harden handlers API response
- surface pipeline fetch errors
- implement transcript session listing contract
- defer memory file registration until plugins load
- scope auth credentials by policy
- guard pipeline ids response mode
- make pipeline list responses explicit
- keep completion nudges natural
- align direct packet assignment
- preserve direct workflow step packets
- refresh engine data cache on job writes
- document jobs hide children option
- use lightweight jobs dropdown endpoints
- satisfy ai step mode checks
- remove duplicate flow output mode arg
- satisfy flow helper lint
- align flow formatter assignments
- use lightweight pipeline flow lists
- support flow output mode in REST
- render pipeline shell while flows load
- format flow settings display from loaded config
- satisfy drain query lint
- drain pipeline batch actions
- use tool runtime metadata in agent loop
- reduce agent loop tool friction
- raise conversation turn ceiling

## [0.110.1] - 2026-05-11

### Fixed
- scope drain query phpcs suppressions
- document dynamic drain status queries
- bound Data Machine worker passes

## [0.110.0] - 2026-05-11

### Added
- add Data Machine worker loop

### Changed
- centralize policy-gated pipeline tools

### Fixed
- align worker loop stats output
- preload pipeline flow page size
- satisfy changed pipeline lint
- align pipeline REST parameters
- reuse pipelines cache for selector defaults
- avoid embedded flows during pipeline hydration
- preserve minimum tool count assertions
- default flow steps to handler-backed rendering
- align completion assertion assignments
- require minimum successful tool counts
- avoid invalid AI handler detail request
- satisfy configuration tab lint
- clarify configuration mode copy
- attribute system task jobs
- render JSON handler settings

## [0.109.0] - 2026-05-10

### Added
- enhance completion outcome assertions

### Changed
- consume substrate-tracked loop result fields, drop by-reference accumulators

### Fixed
- export durable agent memory artifacts
- harden daily memory tool schema
- persist AI request metadata in transcripts

## [0.108.2] - 2026-05-10

### Changed
- unify duplicated WP_TESTS_* detection in should_load_full_runtime

## [0.108.1] - 2026-05-10

### Changed
- drop dead scan_and_instantiate + per-request migration callback

## [0.108.0] - 2026-05-10

### Added
- add cycle flow runner

### Fixed
- delete redundant datamachine_check_requirements() (#1919)
- fix(chat-tools): canonical JSON Schema across inc/Api/Chat/Tools/
- fix(publish-handlers): canonical JSON Schema for wordpress_publish and email_publish tools
- align cycle command assignments
- regenerate composable memory on first read
- apply ai request timeouts during model discovery

## [0.107.0] - 2026-05-09

### Added
- require prior tools before finalizers
- declare run artifact egress policy
- expose job artifacts for daily memory
- resolve bundle prompt files
- support outcome completion assertions
- add AI tool runtime rules
- add agent identity resolver
- report scheduler health

### Changed
- Require canonical AI tool schemas
- Expose in-flight run artifacts to tools
- align caller context invariant
- update caller context self-host invariant
- align caller context validation
- align caller context host assertions
- Add completion nudge observability
- Add natural completion assertions
- Normalize handler-free flow step settings
- Normalize handler-backed step config shape
- Use effective agent resolution for memory CLI
- Ensure DM tables exist on deploy-in-place and test boot
- Drop pending-action legacy top-level fields
- Rename misleading 'legacy' identifiers in active runtime code
- Drop bounded pre-1.0 runtime shims
- Drop pre-1.0 data-shape migrations

### Fixed
- clear focused release blockers
- inject agent daily memory directive
- persist inflight tool summaries
- preserve empty tool schema properties
- keep inflight daily memory artifacts
- preserve daily memory artifact scope
- keep no-argument tool schemas provider-compatible
- preserve agent scope for daily memory tools
- omit empty tool schema properties
- encode empty tool properties as objects
- normalize provider tool parameter schemas
- canonicalize fetch disposition tool schemas
- send empty schema for no-arg tools
- match prerequisite tool parameters
- normalize nested tool schema required flags
- use Agents API markdown overflow planner
- align completion assertion formatting
- align bundle prompt file assignments
- import bundled daily memory
- preflight required completion assertion tools
- require successful completion assertion tools
- satisfy runtime rule after action
- align runtime rule assignments
- satisfy runtime rule lint
- align runtime rule diagnostics
- gate daily memory tool for pipelines
- align agent slug context formatting
- align agent route formatting
- carry agent slugs through runtime contexts
- prefer agent slugs for public inputs
- align chat session assignments
- adapt transcripts to agent slugs
- align agent resolver assignments
- continue after duplicate tool corrections
- nudge after setup tools miss assertions
- Fix completion nudge lint alignment
- preserve bundle completion assertions
- reenqueue imported scheduled flows
- continue after handler setup tools
- reconcile locally modified bundle flows
- drain all due Data Machine actions
- Fix flow step settings lint
- honor bundle flow schedules
- Fix AIStep lint alignment
- Fix CI after migration cleanup

## [0.106.1] - 2026-05-08

### Changed
- run Homeboy tests on WordPress 7.0
- Consume Agents API as plugin dependency

### Fixed
- run agents dependency tests on WordPress 7.0
- keep PHPUnit runtime loading
- boot after late plugin inclusion
- initialize system tasks after ability hooks
- register abilities after api init
- allow bundle artifact upgrades on import
- Fix Agents API dependency PR checks

## [0.106.0] - 2026-05-07

### Added
- support auth headers for private GitHub/GHE archives (#1830)
- policy-driven rebase for locally modified artifacts (#1832)
- generic extras transport + post-install success hook (#1828)
- accept remote URLs for agent install/import/upgrade (#1826)

### Fixed
- mirror rebased handler throttles
- route GitHub archive URLs to api.github.com/zipball for PAT auth (#1840)
- fix(pipeline-card): hoist hooks above early-return guard (rules-of-hooks)
- fix(auth-providers): hoist useState above early-return guard in CallbackUrlDisplay
- clear advanced AI concurrency leases
- avoid poisoning source items on transport exhaustion
- throttle concurrent pipeline AI steps
- allow manual runs for paused flows
- shorten AI transport retry delays
- Fix wp-ai-client timeout semantics
- split fetch item dispositions
- guard scheduler checks before AS datastore init
- restore queue backups only for drain mode
- inspect wp-ai-client prompt slot in refinement context test

## [0.105.0] - 2026-05-06

### Added
- add FreshCandidateCollector primitive for selection-time filtering
- add synchronous job drain ability

### Changed
- collapse JobsOperations/JobsStatus passthrough into Jobs
- Require explicit memory modes for prompt injection

### Fixed
- Fix silent agent install rollback and misleading upgrade rejection (#1801)

## [0.104.1] - 2026-05-06

### Changed
- Project DataPackets before AI prompt serialization
- Apply wp-ai-client connect timeout to curl
- Allow tuning wp-ai-client connect timeout

### Fixed
- Fix pipeline transcript lookup

## [0.104.0] - 2026-05-05

### Added
- CLI commands to reassign agent_id on pipelines and flows

### Changed
- Preserve job data when retry is pending
- Revert #1790 and finish wp-ai-client prompt-dispatch fix
- Soft-skip AI steps that produce no actionable output
- Report bundle runtime queue drift
- Consume Agents API overflow strategy
- Consume Agents API loop events
- Consume Agents API transcript lock contract
- Consume Agents API caller context
- Consume Agents API workspace scope
- Consume Agents API memory context contracts
- Consume durable Agents API approval contracts
- Harden guideline-backed memory capability checks
- Consume Agents API consent policy contracts
- Consume Agents API tool policy contracts
- Adopt agent authorization contracts
- Consume updated Agents API substrate

### Fixed
- Fix flow user message step resolution
- Fix wp-ai-client pipeline prompt dispatch

## [0.103.14] - 2026-05-03

### Changed
- Consume Agents API pending store contract
- Consume Agents API action policy vocabulary
- Consume Agents API approval resolver contracts
- Adopt Agents API approval envelopes
- Persist pending actions durably
- Expose generic run metrics
- Add generic job retry backoff policy
- full end-to-end adoption of agents-api substrate, remove DM product loop

### Fixed
- project plugin bundle artifacts into packages
- satisfy stale action recovery lint
- reconcile terminal-backed stale actions

## [0.103.13] - 2026-05-02

### Fixed
- propagate wp-ai-client request timeouts

## [0.103.12] - 2026-05-02

### Fixed
- run drain action command in-process

## [0.103.11] - 2026-05-02

### Changed
- make SITE.md and NETWORK.md composable via SectionRegistry

### Fixed
- satisfy CI lint for flow command
- run drain actions by id
- drain Data Machine batch actions
- persist wp-ai-client metadata cache

## [0.103.10] - 2026-05-01

### Fixed
- declare items schema on local_search post_types

## [0.103.9] - 2026-05-01

### Fixed
- allow tool-only result text

## [0.103.8] - 2026-05-01

### Fixed
- repair stale flow metadata on upgrade

## [0.103.7] - 2026-05-01

### Fixed
- align upgrade planner assignments
- normalize package upgrade artifacts

## [0.103.6] - 2026-05-01

### Fixed
- make duplicate tool call message mode-aware

## [0.103.5] - 2026-05-01

### Fixed
- remap installed workflow step metadata

## [0.103.4] - 2026-05-01

### Fixed
- normalize internal message envelopes

## [0.103.3] - 2026-05-01

### Fixed
- archive runaway memory before AI compaction

## [0.103.2] - 2026-05-01

### Fixed
- extend wp-ai-client curl low-speed window

## [0.103.1] - 2026-05-01

### Fixed
- convert wp-ai-client history to message DTOs

## [0.103.0] - 2026-05-01

### Added
- feat(agents-api): consume standalone package
- project bundles as agent packages
- feat(agents-api): add package artifact registry
- feat(agents-api): add agent package contract

### Changed
- call wp-ai-client directly

### Fixed
- preserve matching recurring schedules
- fix(agents-api): align registration lifecycle
- extend wp-ai-client request timeout

## [0.102.8] - 2026-04-30

### Changed
- align agents api execution with wp-ai-client
- refactor(agents-api): align agent registry with core lifecycle

### Fixed
- claim in-flight source items

## [0.102.7] - 2026-04-30

### Fixed
- preserve explicit AI failure statuses

## [0.102.6] - 2026-04-30

### Changed
- refactor(agents-api): move substrate contracts to neutral namespace
- refactor(agents-api): harden agent registration facade
- refactor(agents-api): neutralize conversation tool result contract

## [0.102.5] - 2026-04-30

### Fixed
- normalize tool schema required flags

## [0.102.4] - 2026-04-30

### Changed
- route image generation through wp-ai-client
- migrate provider admin settings to wp-ai-client
- lock upsert-post format defaults
- remove ai http client runtime dependency
- enforce backend-only agents api boundary
- add agents api module boundary smokes
- move memory contracts into agents api module
- move transcript contract into agents api module
- add tool substrate boundary smoke
- require wp ai client for agent runtime
- consolidate agents api substrate contracts

## [0.102.3] - 2026-04-29

### Changed
- create agents api module boundary

### Fixed
- refresh BFB to 0.6.6

## [0.102.2] - 2026-04-29

### Fixed
- refresh BFB to 0.6.5

## [0.102.1] - 2026-04-29

### Fixed
- refresh BFB to 0.6.4

## [0.102.0] - 2026-04-29

### Added
- expose system prompt artifact metadata
- add pageable source aggregation primitive

### Changed
- split request assembly boundary
- pass directive context through adapter
- split generic tool policy filter
- split runtime payload adapter context
- split Data Machine tool policy adapters

### Fixed
- refresh BFB to 0.6.3
- move package lifecycle CLI under agent
- load full runtime in WordPress unit tests
- load full runtime during PHPUnit
- refresh broad unit suite expectations

## [0.101.2] - 2026-04-29

### Changed
- define agents api hook names

### Fixed
- skip heavy bootstrap on frontend views

## [0.101.1] - 2026-04-29

### Changed
- split runtime loop policy boundary

### Fixed
- update Block Format Bridge to v0.6.2

## [0.101.0] - 2026-04-29

### Added
- add WordPress-shaped registry vocabulary

### Fixed
- update BFB ability category metadata

## [0.100.0] - 2026-04-29

### Added
- add export-agent ability
- add import-agent ability

### Changed
- rename message envelope vocabulary
- rename memory store seam
- split Data Machine tool registry source
- rename agent conversation seam
- add conversation runner request boundary

## [0.99.0] - 2026-04-29

### Added
- support plugin-defined artifact extensions
- materialize artifact directories

### Changed
- baseline runtime smoke analysis
- narrow transcript store resolution
- split execution core from Data Machine decorators
- clarify agent memory store boundary
- split registry materialization
- split adjacent handler source from registry
- move pipeline policy args out of resolver

### Fixed
- skip recurring schedule reconciliation during install
- migrate legacy mode model settings
- skip deferred migrations during install

## [0.98.0] - 2026-04-28

### Added
- persist installed artifact tracking
- add handler auth refs foundation
- export agent bundles through value objects

### Fixed
- validate portable flow policy queues

## [0.97.1] - 2026-04-28

### Fixed
- keep empty bundle list JSON parseable

## [0.97.0] - 2026-04-28

### Added
- add agent bundle CLI
- update portable pipelines in place

## [0.96.0] - 2026-04-28

### Added
- add bundle-aware self-write policy
- add upgrade planner pending actions
- add prompt artifact auth ref contracts

## [0.95.0] - 2026-04-28

### Added
- add agent bundle artifact foundations

## [0.94.0] - 2026-04-28

### Added
- emit memory change events

### Changed
- cover content-format ability paths

## [0.93.1] - 2026-04-28

### Fixed
- pin BFB release

## [0.93.0] - 2026-04-28

### Added
- support workflow specs in bulk create

## [0.92.0] - 2026-04-28

### Added
- make message envelopes canonical

## [0.91.0] - 2026-04-28

### Added
- add guideline memory store

## [0.90.0] - 2026-04-28

### Added
- support workflow specs in bulk create

### Fixed
- repair system run param synopsis
- centralize spec validation

## [0.89.0] - 2026-04-28

### Added
- add run task params guardrails
- route bundle directories through value objects

## [0.88.0] - 2026-04-28

### Added
- add agent bundle version drift metadata
- add loop event sink contract
- add runtime tool declaration validator
- compose tools from source providers
- execute ability-backed tools
- define resumable run state vocabulary
- support WordPress content formats
- define message envelope contract
- introduce agent_call primitive
- bundle block format bridge substrate
- encrypt OAuth tokens at rest in BaseAuthProvider
- filter OAuth callback capability check

### Changed
- split conversation store contracts

### Fixed
- unify runtime step config resolution
- default AI upserts to markdown authoring

## [0.87.3] - 2026-04-28

### Added
- support payload propagation through OAuth state
- expose pipeline tool policy writes
- show AI tool policy summary

### Changed
- harden smoke source reads

### Fixed
- fix(daily-memory): skip cleanly when no AI model is configured
- pass handler config to resolved tools
- align agent_config writer with resolver schema
- fix(import-export): preserve portable AI flow state
- enforce snapshot pipeline tool policy
- preserve required handler tools
- restrict chat-only global tools
- align prompt display and CLI step config

## [0.87.2] - 2026-04-28

### Fixed
- restore variables consumed by fetchReport response

## [0.87.1] - 2026-04-28

### Fixed
- declare remote_path for deploy resolver

## [0.87.0] - 2026-04-28

### Added
- add per-agent directive policy

### Fixed
- apply page_filter to all GA4 actions

## [0.86.0] - 2026-04-27

### Added
- install persistent workflows from scaffolds
- inspect provider request shape
- add request metadata guardrails

### Changed
- centralize flow step config overlays
- centralize step config scaffolds
- migrate legacy auth config once
- share bundle slug accessor

### Fixed
- preserve registered verifier modes
- centralize execution order planning

## [0.85.0] - 2026-04-27

### Added
- map webhook payloads into data packets

### Changed
- add fake AI pipeline contract coverage
- centralize step config scaffolding
- declare completion strategy
- split Homeboy action checks

### Fixed
- make transition fan-out policy explicit
- mark step exceptions as failures
- validate conversation loop results
- protect child engine context from packet metadata
- require only downstream handler blockers
- drain due step actions after CLI runs
- preserve handler tool metadata for upsert handoff
- drop stale status field references (regression from #1112)
- drop `AFTER <col>` from retroactive column migrations
- reject ambiguous step type targets
- make queue consumption atomic
- normalize reordered step execution order
- protect engine configs from initial data
- handle task status and no-op queue moves

## [0.84.1] - 2026-04-27

### Fixed
- preserve handler-scoped tool definitions

## [0.84.0] - 2026-04-27

### Added
- add portable bundle schema
- add fetch handler dry-run alias
- collapse user_message into prompt_queue with queue_mode enum
- split prompt_queue payload polymorphism into two slots (#1292)

### Changed
- remove stale cleanup shims
- share fetch HTTP helper
- collapse handler config shapes
- share duplicate helper implementations
- route cleanup through system tasks
- consolidate three consumers onto shared consumeFromQueueSlot
- drop FlowAbilities proxy class
- refactor(system-task): replace per-task if-block with declarative passthrough

### Fixed
- remove redundant PHP version guard
- run schema migrations on plugins_loaded, not just activation
- migrate queue UI from queue_enabled boolean to queue_mode enum
- patch three callsites missed by the #1291 collapse
- route flow update prompt through user_message; rename --set-prompt → --set-user-message
- consult active agent context before owner→agent fallback (#1268)

## [0.83.0] - 2026-04-25

### Added
- feat(system-tasks): make fan-out tasks undoable end-to-end
- datamachine_post_types_for_meta_description filter for batch discovery (#1246)

### Fixed
- fix(system-tasks): propagate agent context end-to-end (closes #1208)
- document queueable patch shape contract + log merged_keys
- honor exclude_keywords config across fetch handlers
- processed-items audit honors --pipeline filter and works on SQLite

## [0.82.1] - 2026-04-25

### Changed
- consolidate chunked fan-out into BatchScheduler primitive

### Fixed
- remove pre-v0.67.0 layer-dir copy when convention_path applies
- fix(memory paths): report convention_path target, not the dead layer dir
- CallerContextDirective registers under modes key, not contexts

## [0.82.0] - 2026-04-25

### Added
- add MergeTermMetaAbility as the post-resolution meta-write primitive
- optional pipeline AI conversation transcript persistence
- pass through wp_insert_term args from ResolveTermAbility::resolve()

### Fixed
- align retention windows to prevent orphaned processed_items (#1222)

## [0.81.0] - 2026-04-25

### Added
- BrandTokens primitive + cached_file output mode

### Changed
- refactor(ai-step): split enabled_tools off handler_slugs (Phase 2b)
- refactor(flow-step-config): collapse callsites onto FlowStepConfig helper

### Fixed
- fix(daily-memory): conservation guard against lossy compaction
- preserve handler_config for handler-free step types
- fix(ai-step): include agent_id in directive payload

## [0.80.1] - 2026-04-24

### Fixed
- drop hardcoded handler_slug check; let step types own their config
- carry agent_id and user_id from parent to child jobs

## [0.80.0] - 2026-04-24

### Added
- queueable fetch step — drive handler params from prompt queue (#1196)

### Changed
- Dead code sweep in React admin

## [0.79.1] - 2026-04-24

### Changed
- provider-agnostic template verifier (#1179)

## [0.78.0] - 2026-04-23

### Added
- feat(upsert-post): add post_author parameter for create path

## [0.77.0] - 2026-04-23

### Added
- generic idempotent upsert primitive + ResolvePostByPath helper
- feat(composable-files): invalidation class + plugin state-change filter

### Changed
- disable homeboy autofix

## [0.76.0] - 2026-04-22

### Added
- add agent-direction resolution helpers

### Fixed
- detect filter vs direct callable convention in resolveHandlerTools

## [0.75.0] - 2026-04-21

### Added
- route all system tasks through execute-workflow engine

## [0.74.0] - 2026-04-21

### Added
- feat(processed-items): time-windowed revisit API + filter wire point
- bridge RequestBuilder to wp-ai-client when available

### Fixed
- use $mode after contexts -> modes rename in wp-ai-client dispatch log

## [0.73.0] - 2026-04-21

### Added
- agent write --from-file + stdin support (#1149)

## [0.72.0] - 2026-04-21

### Added
- **ActionPolicyResolver** (`inc/Engine/AI/Actions/ActionPolicyResolver.php`) — third sibling to `ToolPolicyResolver` and `MemoryPolicyResolver`. Decides whether a tool invocation executes directly, is staged for user approval (`preview`), or is refused (`forbidden`). Reads `agent_config.action_policy`. Resolution precedence: context-deny → per-agent tool → per-agent category → tool-declared default → mode preset → global default → `datamachine_tool_action_policy` filter.
- **PendingActionStore** (generic successor to `PendingDiffStore`): kind-agnostic transient storage for tool invocations awaiting user resolution.
- **PendingActionHelper** — convenience `stage()` method for tool handlers that need to produce a preview envelope. Fires `datamachine_pending_action_staged` action.
- **ResolvePendingActionAbility** (`datamachine/resolve-pending-action`): generic resolver that dispatches by `kind` via the `datamachine_pending_action_handlers` filter. REST: `POST /datamachine/v1/actions/resolve`.
- **`resolve_pending_action` chat tool** — thin BaseTool wrapper so the AI can close the loop on staged actions.
- `datamachine-actions` ability category.
- ActionPolicyResolver primitive for tool invocation approval
- extractor/resolver filters + edge typing (#1143)

### Changed
- `ToolExecutor::executeTool()` now consults `ActionPolicyResolver` before invoking a tool handler. Forbidden invocations return an error; preview invocations stage via `PendingActionHelper` and return the standardized envelope instead of firing the handler. Tools without `action_policy` metadata resolve to `direct` — behavior is unchanged for all existing tools.
- `ToolExecutor::executeTool()` accepts optional `$mode`, `$agent_id`, and `$client_context` parameters so the resolver has enough context. Old 4-arg callers continue to work (defaults: `mode=chat`, `agent_id=0`, `client_context=[]`).
- `AIConversationLoop::execute()` forwards `$context`, `$payload['agent_id']`, and `$payload['client_context']` into `ToolExecutor::executeTool()`.
- finish contexts → modes rename across model-selection, REST, and DB (#1138)
- Delete AGENTS.md and CLAUDE.md

## [0.71.0] - 2026-04-21

### Added
- **AgentModeDirective** (priority 22) replaces per-agent context files with a runtime directive. `AgentModeRegistry` replaces `ContextRegistry` (kept as `class_alias` shim). `datamachine_contexts` action fires via `do_action_deprecated()` from `datamachine_agent_modes`. Built-in modes: `chat`, `pipeline`, `system`. Extension modes (`editor`, `bridge`) provide content via `datamachine_agent_mode_{slug}` filter. MemoryFileRegistry metadata key renamed `contexts` → `modes` with BC shim. (#1129)
- **Tool registry consolidation**: `chubes_ai_tools` filter consolidated into `datamachine_tools`; tool metadata `contexts` renamed to `modes`. (#1130)
- **IterationBudget primitive**: generic bounded-iteration primitive used to enforce run limits. API: `increment()`, `exceeded()`, `remaining()`, `current()`, `ceiling()`, `toResponseFlag()`. Cross-site A2A chain depth exceedance returns 429 with `datamachine_chain_depth_exceeded`. (#1125)
- **Outbound client for cross-site agent calls** via `CallerContext` headers. (#1123)
- **`datamachine_conversation_store` filter seam** + `ConversationStoreInterface` route for raw-SQL chat leaks. (#1118, #1120)
- **RecurringScheduler primitive** + schedule registry — extracted reusable recurring-task infrastructure. (#1117)
- **Multi-agent DB primitives** + REST list bugfixes; scope-aware defaults and per-user access resolution in list-agents; locked-in self-service agent creation contract via tests. (#1110, #1112, #1113)
- New CLI: `wp datamachine agents cleanup-legacy-context-files [--dry-run]` for removing stale on-disk context files after the AgentMode migration.
- New docs: `docs/core-filters.md` documents AgentMode filter/action/registry.
- datamachine_register_agents hook + dogfooded default admin agent
- CallerContextDirective — surface authenticated A2A caller identity to receiving agent
- consolidate chubes_ai_tools + rename contexts → modes
- feat(engine/auth): IterationBudget primitive + cross-site A2A chain depth (closes #1122)
- AgentModeDirective — replace per-agent context files with runtime directive
- outbound client for cross-site agent calls (closes #1121)
- route raw-SQL chat leaks through ConversationStoreInterface
- extract RecurringScheduler primitive + schedule registry (closes #1114)

### Changed
- Payload key `context` → `agent_mode` (both set during migration window for BC).
- `MemoryFileRegistry`: drop unused header arg; move header ownership from core to registrar. (#1126, #1127)
- drop unused header arg from MemoryFileRegistry
- lock in self-service agent creation contract
- refactor(list-agents): scope-aware defaults, per-user access resolution

### Removed
- Per-agent `contexts/*.md` infrastructure: scaffolding no longer creates `contexts/` subdirectories; REST API drops `/files/agent/contexts/*` routes; admin file listing no longer surfaces context files; `AgentBundler` no longer exports/imports `contexts/`; `DirectoryManager::get_contexts_directory()` removed. (#1129)

### Fixed
- fix(import-export): restore flows + handler_configs on pipeline import (#1133)
- fix(import-export): honor step_config on pipeline import (#1133)

## [0.70.2] - 2026-04-20

### Changed
- remove dead legacy fan-out skip path from UpsertStep
- replace DailyMemorySelectorDirective with opt-in AgentDailyMemoryDirective (closes #1103)

### Fixed
- Fix AI conversation never completing due to non-AI handler slugs in completion gate

## [0.70.1] - 2026-04-19

### Changed
- rename executeUpdate() → executeUpsert() to complete upsert rename

## [0.70.0] - 2026-04-19

### Added
- MemoryPolicy resolver for per-agent memory file policy
- add token expiry and health indicators to auth status CLI
- list_subtree + route daily memory and context files through store

### Changed
- rename `update` step type to `upsert`
- scale Pipelines admin page — N+1 queries + selector search
- drop redundant _datamachine_post_pipeline_id (#1091)

### Fixed
- batch child jobs silently skip update step (#1096)
- green test suite — 0 failures, 933 passing (#1004)

## [0.69.0] - 2026-04-17

### Added
- introduce AgentMemoryStoreInterface + datamachine_memory_store filter
- add post_parent support to wordpress_publish ability

### Changed
- consolidate file consumers behind AgentMemory facade
- apply phpcbf auto-fixes across 57 files
- Scope SOUL.md and MEMORY.md to interactive contexts only
- Remove Rules and Context from SOUL.md template, remove ghost content guidelines from RULES.md
- Add datamachine_conversation_runner filter for runtime adapters
- Remove 'All Agents' option from AgentSwitcher dropdown

### Fixed
- centralize post origin tracking across all tool executions
- establish agent execution context in pipeline AI steps
- Fix WP-CLI writes to cap-gated memory files when no user context
- remove agent status field — dead weight with no practical enforcement
- resolve 4 lint/audit findings across data-machine
- restore datamachine/pagespeed ability name
- Fix ability category slug format — use dashes instead of slashes

## [0.68.0] - 2026-04-15

### Added
- add datamachine/get-backlinks ability
- ability categories and tool-ability linkage for pipeline tool scoping
- extract DailyMemoryStorage interface with pluggable storage filter

### Changed
- Write composable files only to convention_path — stop dual-writing AGENTS.md
- Remove post/term lifecycle hooks from SITE.md regeneration
- Auto-regenerate composable files on plugin activation/deactivation
- Add hooks to daily memory archive for custom storage handlers

### Fixed
- include must-use plugins and drop-ins in SITE.md scaffold
- chat_sessions table not created on SQLite due to COMMENT clauses in dbDelta
- harden agent files API error handling to prevent React crash
- scope agent memory files to selected agent in admin UI
- move Agents above Pipelines in wp-admin menu

## [0.67.0] - 2026-04-13

### Added
- unify agent read/write to support all files, not just MEMORY.md
- add datamachine_oauth_callback_url filter hook (closes #1041)

### Changed
- skip flow_config longtext for summary/ids modes, fix list next_run (closes #934)
- fix 22 stale test failures — align tests with current API surface

### Fixed
- route tool access level checks through PermissionHelper for manage_options fallback
- route CLI flow run through run-flow ability instead of execute-workflow (closes #1036)

## [0.66.0] - 2026-04-11

### Added
- OAuth2 support for public clients, implicit flow, and PKCE

## [0.65.2] - 2026-04-11

### Changed
- remove migrations.php monolith, switch to split files
- restrict homeboy to audit-only (no refactor/autofix)

### Fixed
- scaffold shared-layer files (RULES.md) during agent creation

## [0.65.1] - 2026-04-11

### Changed
- Optimize jobs cleanup: replace LIKE with IN for status queries
- Add composable file generation infrastructure
- Force direct filesystem method in context file scaffolding
- Add name search filtering to pipeline list across ability, CLI, REST, and DB layers

### Fixed
- Fix npm security vulnerabilities in transitive dependencies
- Fix section slug example in SectionRegistry docblock
- require explicit method key in tool definitions instead of fallback
- respect tool definition method key in ToolExecutor::executeTool()

## [0.65.0] - 2026-04-09

### Added
- add agent export/import CLI commands for portable agent bundles
- add agent lifecycle hooks (created, updated, deleted)

### Changed
- Replace hardcoded agent paths with MemoryFileRegistry query
- Delegate CLI files write to ability, fix JSON_UNQUOTE for SQLite
- remove workspace knowledge from core

### Fixed
- Fix Action Scheduler notice on every WP-CLI command
- create default agent on activation before scaffolding files
- resolve startup errors on fresh installs and PHP 8.5 deprecation
- replace MySQL-only schema queries with SQLite-compatible helpers (closes #1025)
- Fix AS init timing error in SystemAgentServiceProvider

## [0.64.0] - 2026-04-03

### Added
- add datamachine/send-message ability for canonical chat message dispatch

### Changed
- Revert "fix: single-arg AS scheduling for database flow execution (#1018)"

### Fixed
- eliminate dual-path flow execution — execute-workflow is ephemeral only
- single-arg AS scheduling for database flow execution
- rename nonce field to avoid REST API cookie auth collision
- manually validate cookie in authorize endpoint for browser flow

## [0.63.1] - 2026-04-03

### Added
- add token-level runtime context for agent auth
- add datamachine_agent_authorize_pre_token filter for PKCE support

### Changed
- Merge Agent Ping into System Task framework
- Add chat bridge hooks: response complete action and /agents/me endpoint
- Extract skill to standalone data-machine-skills repo

### Fixed
- scope pending session reuse by token login
- resolve all Dependabot security alerts (lodash, picomatch, yaml, flatted, brace-expansion, serialize-javascript, path-to-regexp)
- register ability hooks during plugins_loaded, not init

## [0.63.0] - 2026-04-02

### Added
- add ContextRegistry for execution context registration
- add unread messages backend

### Changed
- add is_wp_error() safety checks at all ability caller sites
- Add context-aware injection to MemoryFileRegistry
- Save sent emails to IMAP Sent folder after wp_mail()
- align Chat REST handlers with core Abilities API contract

### Fixed
- Fix flows create --step_configs not applying handler configs
- update .buildignore to exclude staging dir instead of build/

## [0.62.0] - 2026-03-29

### Added
- add datamachine_can_access_agent filter to PermissionHelper

### Fixed
- defer memory file scaffold when Abilities API unavailable at activation

## [0.61.0] - 2026-03-29

### Added
- add public access level for anonymous-safe chat tools

### Changed
- Add task_type indexed column to jobs table for fast system task lookups
- Add performance indexes to jobs table for scale
- centralize canonical content diff previews
- use shared chat transcript copy helper
- Revert "chore(ci): homeboy autofix — refactor (115 files)"
- Merge main into feat/public-tool-access-level
- resolve chat tools per-tool instead of all-or-nothing

### Fixed
- grant datamachine_chat capability to contributor role
- add get_username() to BaseAuthProvider for standardized username access
- non-OAuth auth providers save config to wrong storage key
- trust active editor client context in chat
- resolve test merge conflict for public access level

## [0.60.0] - 2026-03-25

### Added
- preview mode for content abilities + server-side diff resolution

## [0.59.0] - 2026-03-25

### Added
- Add flow pause/resume with non-destructive enabled boolean

### Changed
- standardize on item_identifier as canonical name for processed item dedup key

### Fixed
- drop orphaned per-site agent tables after network migration
- defer markProcessed to pipeline completion to prevent dropped events
- align InsertContentAbility tool registration with datamachine_tools filter signature

## [0.58.0] - 2026-03-24

### Added
- move InsertContentAbility to core alongside other content abilities
- HTML-aware smart text replace in EditPostBlocksAbility
- context-scoped agent memory files (contexts/{context}.md)

### Changed
- add client_context parameter and ClientContextDirective for chat
- Remove workspace infrastructure from core (moved to extension)
- migrate ChatSidebar to @extrachill/chat useChat hook

## [0.57.1] - 2026-03-24

### Fixed
- filter non-handler packets before fan-out to prevent dead grandchildren

## [0.57.0] - 2026-03-24

### Added
- add datamachine_pre_ai_step_check filter for pre-AI dedup
- scope agent dropdown to current site using site_scope column

### Changed
- add concurrency group to cancel stale PR runs

### Fixed
- use get_blog_option() for multisite log level check
- silence fan-out grandchild handler-miss noise in UpsertStep
- inline continuation for single-packet step transitions
- prevent duplicate tool calls with full conversation history dedup
- enforce concise skip_item reasons (2-5 words max)
- add log level gate to prevent debug/info writes when level is set higher
- Use correct parameter name when assigning taxonomies
- sync package.json version to 0.56.0 (manual release left versions split)
- verify AS action persistence inside FlowScheduling primitive

## [0.56.0] - 2026-03-23

### Added
- config context columns in CLI: `pipelines list` shows location/coordinates, `flows list` shows handler config summary (coordinates, city, domain, venue name, taxonomy selections)
- per-agent redirect URI validation and auth callback handler
- browser-based agent authorization flow
- universal handler dry-run command (`wp datamachine test`)

### Fixed
- `scheduling_unchanged()` now verifies AS action exists via `as_next_scheduled_action()` before skipping re-schedule — prevents orphaned flows when AS wasn't loaded during CLI creation
- remove hardcoded `location` taxonomy from CLI config summary — core reads `taxonomy_*_selection` keys generically
- show OAuth callback feedback and populate saved config values in settings

### Changed
- migrate agent tables to network scope (base_prefix)

## [0.55.2] - 2026-03-22

### Changed
- add 'list' output mode that skips handler enrichment

## [0.55.1] - 2026-03-22

### Changed
- batch next-run and service lookups in FlowFormatter

## [0.55.0] - 2026-03-22

### Added
- validate interval keys at creation time and add human-friendly aliases

### Changed
- fix N+1 queries in flows list — single query for flows and batched job lookup

## [0.54.2] - 2026-03-22

### Fixed
- save requested schedule on flow creation instead of manual-first workaround

## [0.54.1] - 2026-03-22

### Changed
- drop cron schedule — push to main covers release

### Fixed
- truncate job status to varchar(255) limit before DB write
- remove GitHub handler instantiation missed in extraction

## [0.54.0] - 2026-03-21

### Added
- multi-modal chat messages — attachments in REST endpoint, content blocks in conversation
- ability-linked tool permissions — tools declare which ability they wrap, resolver checks permissions

### Changed
- extract GitHub + workspace devtools to data-machine-code extension

## [0.53.0] - 2026-03-21

### Added
- self-service agent creation for non-admin users

## [0.52.0] - 2026-03-21

### Added
- agent self-identity in SOUL.md scaffolding and name-change propagation

## [0.51.0] - 2026-03-21

### Added
- add $meta parameter to HandlerRegistrationTrait

### Fixed
- engine_data clobber in AIStep + revert UpsertStep fallback + transport safety

## [0.50.1] - 2026-03-21

### Changed
- Add engine data fallback for update step when data packets are missing

## [0.50.0] - 2026-03-21

### Added
- memory file editability — read-only SITE.md/NETWORK.md, admin-gated RULES.md
- datamachine/scaffold-memory-file ability + daily memory integration
- unified FileScaffolder for all memory file creation
- auto-scaffold USER.md from WordPress profile on first chat
- automatic data retention policies for jobs, logs, processed items, and AS actions
- migrate to homeboy-action v2 convention-driven CI
- auto-refresh NETWORK.md on multisite structural changes

### Changed
- Pass enabled_tools through to handler_slugs in ephemeral workflows
- Preserve initial_data when RunFlowAbility builds engine snapshot
- Add PostIdentityIndex table for fast post deduplication
- add workflow_dispatch trigger for manual runs
- ability IS the primitive, remove FileScaffolder wrapper
- enable automated releases via cron schedule
- replace chat UI primitives with @extrachill/chat shared package
- Remove pipeline-level model/provider overrides — context system is the authority
- Admin UI: Remove AI step config modal entirely — prompt is inline, everything else is context-managed

### Fixed
- Fix package.json version drift: 0.48.0 → 0.49.0
- Fix readme.txt version drift: 0.48.0 → 0.49.0
- guard scaffold ability lookups to prevent _doing_it_wrong in tests
- agent_id scoping for chat sessions + schema nullable types
- chat REST API crashes from WP_Filesystem null + missing agent_id
- WP_Filesystem null in REST context + missing agent_id in handle_chat
- use execute_callback not callback for ability registration
- declare --agent flag on all agent memory CLI subcommands
- flows update --handler-config unwraps handler slug correctly
- flows create respects --handler-config flag

## [0.49.0] - 2026-03-19

### Added
- Enriched SITE.md with site structure, roles, plugin descriptions, and REST namespaces (#872)
- Consolidated SiteContext into SITE.md with auto-refresh (#871)
- Network-scoped USER.md and NETWORK.md for multisite (#816, #873)
- Capture token usage from AI providers (#849)

### Fixed
- Action Scheduler async dispatch never fired from cron/CLI contexts — 623x throughput improvement
- Jobs page: replaced Source column with Pipeline, Flow, and Label columns

## [0.48.0] - 2026-03-18

### Fixed
- create-flow scheduling race — AS action was never registered

## [0.47.0] - 2026-03-18

### Added
- Agent runtime auth: bearer tokens, auth middleware, and capability ceiling
- Auth CLI: set-token and refresh commands for headless credential injection
- Jobs page: parent/child expand UI with lazy-loaded children

### Changed
- Auth REST API refactored to thin wrappers over abilities
- CI: adopt categorized lint/test auto-issues from homeboy-action

### Fixed
- Batch fan-out child jobs created as processing instead of pending (#858)
- Jobs page SQL performance: removed CAST from JOINs, added child_count subquery

## [0.46.1] - 2026-03-18

### Fixed
- remove hardcoded content-type assumptions from skip_item tool

## [0.46.0] - 2026-03-18

### Added
- add getDefaultMaxItems() override point for subclass handlers

## [0.45.0] - 2026-03-18

### Added
- add audit subcommand and enhanced clear filters to processed-items CLI
- display batch parent/child relationships on Jobs page

### Fixed
- dedup was permanently discarding items cut by max_items cap
- system task status showing stale failure + add auth providers settings tab

## [0.44.1] - 2026-03-17

### Fixed
- flows list CLI defaults to all flows instead of 20

## [0.44.0] - 2026-03-17

### Added
- add link opportunities command — ranked internal linking opportunities from GSC + link graph
- add email handler — send and fetch emails

### Changed
- remove inject-category-links ability and CLI command

### Fixed
- merge DailyMemoryTask into single prompt, add extensible prompt variables, remove emojis
- prevent AI step from creating ghost child jobs (#832)

## [0.43.3] - 2026-03-17

### Changed
- replace agent identity directives with context directives

### Fixed
- prevent schedule reset when scheduling config hasn't changed

## [0.43.2] - 2026-03-16

### Fixed
- resolve undefined $agent_id and $job_snapshot in AIStep::executeStep()

## [0.43.1] - 2026-03-16

### Fixed
- enable publish dedup by default, add source-URL dedup, forward pre-selected taxonomies
- apply lint autofix — 46 files, 97 errors → 19, 249 warnings → 6

## [0.43.0] - 2026-03-16

### Added
- add editable AI prompts to system tasks UI

### Changed
- Extensible memory file layers — registry-driven, decoupled, layer-aware
- Remove user-layer MEMORY.md — agent-only, period
- remove standalone tool context — redundant with default model

### Fixed
- make daily memory parameter explicitly nullable

## [0.42.0] - 2026-03-16

### Added
- image optimization system task — diagnose + fix oversized images
- broken external link detection
- update WordPress handler to use resolveMediaUrls()
- add resolveMediaUrls() to PublishHandler base class
- add core video primitives — upload, validation, metadata, and pipeline plumbing

### Changed
- rename VideoAbilities to MediaAbilities, abilities to upload-media/validate-media
- extract MediaValidator base class from ImageValidator and VideoValidator

## [0.41.0] - 2026-03-15

### Added
- redesign System Tasks tab with cards, trigger info, and Run Now
- make system task AI prompts editable via REST API and CLI
- add CLI commands for system, handlers, taxonomy, step-types, and processed-items

### Changed
- extract TaskRegistry and TaskScheduler from SystemAgent
- make memory cleanup default prompt universal

### Fixed
- resolve all npm security vulnerabilities via overrides
- remove AI model config from Manage tab, clarify Configuration labels
- enqueue shared tab styles on Logs admin page
- add migration to assign orphaned resources to sole agent
- surface shared layer in Memory tab, pass agent_id in create endpoints, add layer grouping
- always show agent switcher and provide create-agent path in UI

## [0.40.2] - 2026-03-13

### Fixed
- make ensure_context_column index migration idempotent — check before DROP/ADD to avoid DB errors on every page load

## [0.40.1] - 2026-03-13

### Changed
- replace agent type with context and agent ids

### Fixed
- sync version targets to 0.40.0 — missed in v0.40.0 release
- add agent switcher to tabs header, refactor Manage tab
- redact local file paths from AI payloads
- defensive cleanup for orphaned scheduled actions
- Resolve audit issues #717, #722, #775
- Log level filter not applying in logs page
- Filter tools by context in pipeline UI
- centralize plugin defaults for settings UI

## [0.40.0] - 2026-03-10

### Added
- Agent edit view with identity editing and access management
- Agent management UI — list table, create modal, delete confirmation
- full REST API for agent CRUD and access management
- agent update ability + register all CRUD as WP Abilities
- add Chat CLI commands for session management
- agent scoping for chat sessions — close the last Admin UI gap
- ExecutionContext and EngineData carry agent identity
- agent_id context propagation in create/duplicate abilities
- agent CRUD CLI — create, show, delete, access management
- add --agent flag across all CLI commands
- Add granular daily memory selection for flows
- add datamachine/read-debug-log ability
- extensible settings — track handled keys, add filter, support github_pat

### Changed
- GitHubIssueTask delegates to GitHubAbilities::createIssue()

### Fixed
- use handler discovery tools instead of inline docs
- use 'chat' as default agent_type in chat list CLI

## [0.39.0] - 2026-03-09

### Added
- feat(#741): delete AgentType class — replace with string literals
- feat(#741): rename surface→context, add per-agent tool policies
- feat(#741): unify tool registry — single datamachine_tools filter with context arrays
- feat(#746): modernize logging — replace Monolog file routing with agent_id database-backed logs (#747)
- feat(#735): agent-first scoping — Phase 1 schema, DB layer, and permissions (#738)
- feat(#573): multi-agent UI scoping — REST API user_id filtering and ownership guards (#734)
- feat(#731): unify duplicate detection with SimilarityEngine and check-duplicate ability
- feat(#626): add wp datamachine flows bulk-config CLI command
- feat(#645): add ToolPolicyResolver — unified tool resolution for all surfaces

### Changed
- deprecated methods delegate to ToolPolicyResolver, one code path
- decouple Jobs from pipeline_id/flow_id requirement (#571) (#725)

### Fixed
- remove brain emoji and special styling from SOUL.md, rename Agent page to Agents (#736) (#739)
- fix(#730): queue-add uses unified check-duplicate instead of QueueValidator
- rewrite SettingsCommandTest to use Abilities API instead of WP_CLI
- remove legacy handler_config/handler_slug singular format (#712)
- fix(#699): move batch state from transient to engine_data (#710)
- resolve last 2 test failures — flow_id type cast and QueueAbility re-registration (#724)
- rename $class param to $class_name in StepTypeRegistrationTrait — fixes bootstrap crash (#711)

## [0.38.0] - 2026-03-08

### Added
- feat(#704): publish-level duplicate detection for wordpress_publish handler (#706)
- add 'wp datamachine agent paths' discovery subcommand (#708)
- add MEMORY.md cleanup phase to daily memory task (#705)
- agent CRUD CLI — create, show, update, delete, config commands (#702)

### Changed
- agent identity cleanup — rename ability, migrations extraction, legacy removal (#709)
- Add one-time scheduled flow execution (#659)

### Fixed
- add null guard to get_workspace_directory() filesystem access (#713) (#714)
- resolve release blockers —  param rename + PHPCS suppressions (#715)
- scale memory cleanup safety threshold for oversized files (#707)
- fix(#698): add log auto-rotation, fix cleanup logic, expose all log levels (#701)
- treat empty fetch/event_import as completed_no_items regardless of history (#700)
- swap migration/scaffold order and add RULES.md scaffolding (#703)
- fix(#695): move handler config sanitization into ability layer (#697)
- resolve 20 test failures across 5 test classes (#671)
- fix(#689): resolve post_type from flow publish step for queue dedup validation (#693)
- fix(#687): UserResolver returns 0 (unscoped) when no --user flag provided (#694)
- fix(#688): scope tool definition cache by flow_step_id (#690)
- agent file save returns 400 — apiFetch sends JSON, not text/plain (#692)
- prevent duplicate inline reviews from parallel jobs (#691)
- suppress known-safe DB queries + fix corrupted is_writable calls (#669)
- GSC submit_sitemap — upgrade OAuth scope to read-write and add Content-Length header (#656)
- sync version targets to 0.37.1

## [0.37.1] - 2026-03-07

### Changed
- split release workflow into 3 independent jobs (#665)
- decompose FileAbilities into AgentFileAbilities + FlowFileAbilities

### Fixed
- align named argument `class` → `class_name` across all step type callers
- replace raw PHP file operations with WP equivalents (#668)
- batch lint autofix — 72 violations across 53 files (#667)
- auto-fix 59 PHPCS violations via homeboy lint --fix (#664)
- auto-fix 30 Yoda and short ternary violations (#663)

## [0.37.0] - 2026-03-06

### Added
- multi-agent support — DB schema user_id scoping, directive user context resolution, CLI --user flag (#568, #572, #574)
- granular WordPress capabilities and PermissionHelper v2 (#651)
- layered memory architecture — site/agent/user memory file scoping (#654)
- first-class agent entities with chat session wiring (#655)
- layered architecture migration foundation (#647)
- workspace global read tools, git abilities, scoped fetch/publish handlers (#620, #621, #622)
- agent tools settings split into dedicated tab (#635)
- MySQL service container for CI test workflow
- homeboy lint autofix and baseline

### Changed
- CI: split PR checks into separate lint, test, audit jobs
- CI: release check workflow on push tags only (not every main merge)
- CI: scoped test and audit for PRs (changed files only)

### Fixed
- normalize malformed shared AI key storage — self-heal serialized string back to array (#660)
- default max_items to 1 at runtime to prevent unbounded batch fan-out
- nullable output schema types for CreatePipeline and CreateFlow abilities (#577)
- logger class import fatal redeclare crash in tests (#591)
- permission callback tests — WP-CLI bypass filter, WP 6.9 error codes (#592)
- FlowsCommandTest rewrite for Abilities API (#594)
- pre_http_request filter signature for WP 6.9 (#595)
- tool tests rewrite for WP 6.9 Abilities API (#596)
- ImageGenerationPromptRefinement and JobAbilities test rewrites (#606)
- AI step emitting conversation turns as DataPackets (#609)
- fail orphaned batch parents instead of leaving stuck processing jobs (#627)
- classify upsert-step tool misses as agent_skipped (#628)
- include schedule and max_items in flows list output (#629)
- align global AI tool classes with BaseTool conventions (#632)
- complete global tool convention methods for QueueValidator

## [0.36.0] - 2026-03-03

### Added
- cron expressions for flow scheduling (#482)
- wp datamachine auth CLI commands (#508)
- GA4 CLI batch — new actions, sorting, hostname filter, period comparison (#538, #548)
- IndexNow integration for instant search engine notification (#443)
- datamachine_github_issue_repos filter for extension plugin repo registration (#315)
- HandlerAbilities unit tests for getConfigFields (#532, #558)
- Homeboy CI workflow for automated PR lint and test

### Changed
- extract tool config save into BaseTool, remove wp_send_json exits (#535)

### Fixed
- prevent LogHandler crash during bootstrap when abilities not yet registered (#557)
- jobs list status prefix matching and --since date filter
- display structured error details in jobs show for failed jobs
- persist structured error context in engine_data on job failure
- auto-run DB migrations on deploy without activation hook
- single-handler steps show blank settings display (#528)
- merge base handler settings fields into getConfigFields for validation (#541)
- ensure UNIQUE index on processed_items and deduplicate existing rows (#542)
- update composer.lock to match composer.json (#559)

## [0.35.0] - 2026-03-03

### Added
- pipeline batch fan-out — PipelineBatchScheduler (#504)
- flow-scoped memory files with shared MemoryFilesReader (#500)
- handler multi-return — all fetch handlers return multiple items (#507)
- max_items setting for fetch handlers with cap at 100 (#510)
- jobs cleanup CLI command and auto-expiry via Action Scheduler (#519)
- queue validate CLI subcommand (#512)
- inject-category deterministic internal link injection (#521)

### Changed
- unified DataPacket wrapping in FetchHandler.get_fetch_data() (#506)
- consolidate dedup into FetchHandler base class (#516)
- seed child job engine data from DataPacket metadata (#515)
- extract site-specific title patterns into filterable hook in crosslinker
- MetaDescriptionTask writes to post_excerpt instead of custom meta key (#522)
- SKILL.md rewritten as discovery-first CLI guide (#494)

### Fixed
- PublishWordPressAbility bypasses WordPressSettingsResolver — posts get post_author 0 in headless contexts (#525, #527)
- WordPressSettingsResolver hardcoded user ID 1 fallback — now looks up first administrator (#527)
- rename PostTrackingTrait.php to match PostTracking class name (#518)
- use valid JobStatus for batch cancellation (#517)
- CLI --url flags renamed to avoid WP-CLI global parameter conflict (#493)

## [0.34.0] - 2026-03-02

### Added
- wp datamachine image CLI command (#407)
- GitHub integration — fetch handler, abilities, CLI, chat tools (#413)
- meta description system task for SEO generation (#480, #490)
- unified posts list command with combinable tracking filters (#465, #491)
- expose pipeline memory files in pipelines show + memory-files CLI (#470, #475)
- flows get shows detailed view with step configs (#469, #474)

### Changed
- extract SelectionMode utility for taxonomy selection logic (#299) (#457)
- auto-fix PHPCS lint warnings across codebase
- FlowStepNormalizer::getEffectiveSlug() — single source of truth for config slug resolution (#488)
- refactor PostTrackingTrait into automatic PostTracking in base handlers (#464)

### Fixed
- align GitHubAbilities and GitHubTools with codebase conventions (#462)
- resolveHandlerStep checks handler_slugs only, remove multi-pattern drift (#461)
- set-prompt no longer wipes handler config, detects agent_ping steps (#458, #459)
- normalizer wiping handler config for non-handler steps (#485)
- provide actionable guidance on PageSpeed 429 rate limiting (#486)
- parse Bing date format, add staleness detection and days filter (#484)
- move annotations inside meta for WP 6.9 Abilities API compatibility (#483)
- replace flat title word scoring with IDF-weighted scoring in crosslinker (#481)
- agent files created with group-writable permissions 0664 (#467)
- OAuth2 proactive refresh self-heals when token expires (#468)
- move post tracking meta keys from namespace constants to class constants (#466)

## [0.33.0] - 2026-02-27

### Added
- agent files CLI and namespace refactor (#454)
- add GD template image generation engine for branded social graphics
- add token lifecycle management to BaseOAuth2Provider
- deterministic scheduling stagger + consolidate scheduling code paths

### Changed
- temporary revert for PR
- remove Reddit handler and dead docs from core
- Add BaseOAuth2Provider test coverage for token lifecycle management
- BaseOAuth2Provider token lifecycle management
- remove default flow auto-creation from create-pipeline
- remove dead build_command — wordpress module handles builds

### Fixed
- Fix workspace read offset/limit and directory permissions (#453)
- Fix workspace read offset/limit and directory permissions
- sync version targets and add modules to homeboy.json (#436)
- match trySetFeaturedImage return type with parent class (#434)

## [0.32.0] - 2026-02-26

### Added
- System Task Runner step type (#277)
- add parent_job_id column for first-class job hierarchy
- batch tracking with parent jobs, cancellation, and CLI commands
- backfill undo support to AltTextTask and ImageGenerationTask
- Generic job undo system with effects tracking (#425)
- self-healing scaffolding — recreate missing agent files on first read

### Changed
- Add batch scheduling to prevent Action Scheduler flooding (#417)
- Split audit into focused abilities with caching, REST API, and chat tool
- Add internal link audit ability: scan content, build link graph, find orphans
- Add NetworkSettings for network-wide defaults with per-site override cascade
- Add BaseAuthProvider tests covering site-level option storage
- Share auth provider credentials across multisite network
- Include network-activated plugins in multisite scaffolding
- Populate agent scaffolding with WordPress site data instead of empty placeholders

### Fixed
- ability registration timing for CLI context (#430)
- add skip_default_flow to create-pipeline ability (#429)
- internal linking scores by title similarity, not just taxonomy (#416) (#426)
- jobs show displays engine data for all job types (#422) (#423)
- memory system improvements — date bug, \n escaping, daily memory tool, SOUL.md guidance (#406)

## [0.31.0] - 2026-02-25

### Added
- Google Analytics (GA4) and PageSpeed Insights integrations with CLI and REST layers
- Chat sessions abilities API (create, get, list, delete)
- Engine abilities API — migrate execution actions to abilities layer
- Memory search ability for agent and daily memory files
- Agent memory file size guardrails with actionable warnings
- Posts recent CLI command (wp datamachine posts recent)
- Workspace @file syntax for write and edit commands
- Post context (post_id, post_type, published_url) in agent ping payload
- Multisite support for plugin activation and new site creation
- Comprehensive uninstall cleanup with multisite support

### Changed
- Decompose Chat.php god file into abilities + ChatOrchestrator
- Route all file endpoints through abilities layer
- Condense SKILL.md for agent operators (784 → 289 lines)
- Comprehensive SKILL.md audit and rewrite
- Update README to reflect current plugin scope and features

### Fixed
- Conversation loop multi-handler bug (#328)
- PageSpeed category casing and guard page_filter for non-pagePath actions
- Use direct function call for engine data merge in publish ability
- Protect agent files from deletion
- Clean up file-level side effects, misplaced namespace, and duplicated date parsing
- Exclude all core memory files from pipeline memory picker

## [0.30.0] - 2026-02-24

### Added
- Inbound webhook trigger for flow execution (#342)
- Webhook rate limiting (#351)
- Agent workspace for managed repo operations (#337)
- Agent memory read/write as first-class ability (#332)
- Expose agent memory as global AI tool
- Agent Ping Callback API (#309)
- Daily memory system — YYYY/MM/DD.md files for agent cognitive history (#348, #352)
- System Tasks tab on Agent page with daily memory generation (#358)
- Jobs delete CLI command
- Workspace file operations with security hardening — read, write, edit, ls (#360)
- Validate containment for workspace file paths
- Support pre-authenticated context in PermissionHelper for webhook triggers (#356)
- Default memory file creation on activation (SOUL.md, MEMORY.md, USER.md)
- Enforce duplicate validation on queue-add ability (#326)

### Changed
- Extract FlowsQueueCommand and FlowsWebhookCommand from FlowsCommand (#349)
- Move flows commands to Commands/Flows/ namespace
- Rename agent CLI namespace to memory (#354)
- Replace filter-based registry with OOP MemoryFileRegistry
- Replace individual memory directives with CoreMemoryFilesDirective (#330)
- Extract QueueValidator::validate() as shared API
- Wire daily_memory_enabled to job lifecycle and ability gate (#355)
- Comprehensive documentation audit and updates for v0.29.0 codebase
- New documentation: WordPress as persistent memory for AI agents guide
- Documented new abilities: analytics, content, internal linking, media, system

### Fixed
- Rename dm_ prefix to datamachine_ across all post meta and transients (#327)
- Use UTC timestamps consistently in AgentPing (#336)
- Fix conversation loop completing after first handler in multi-handler steps (#334)
- Remove duplicate set() method in EngineData
- Remove dead settings, stale comments, style cleanup
- Remove AgentMemoryMigration (superseded by MemoryFileRegistry)
- Remove uploads fallback for workspace directory (#362)

## [0.29.0] - 2026-02-23

### Added
- Agent memory system — MEMORY.md auto-injected as directive at Priority 22
- Fetch abilities for Reddit and RSS
- WordPress post abilities (get, query, fetch media)
- `--handler-config` flag for `flows update` CLI command

### Changed
- Handlers delegate to Abilities API for execution logic
- Refactor UpdateWordPressAbility — delegate block operations to EditPostBlocksAbility, adopt HTML-attribute-safe text replace, use shared BlockSanitizer
- Expose full tool schema (title, updates, block_updates, taxonomies) in wordpress_update pipeline handler
- Rebase directive priorities with even spacing (10-80) for extensibility
- Extract social media handlers (Twitter, Facebook, Threads, Bluesky, Pinterest) to data-machine-socials plugin
- Remove Pinterest abilities from core (moved to data-machine-socials plugin)
- Update documentation to reflect social media handler extraction

### Fixed
- WordPress update handler uses wp_get_ability instead of nonexistent wp_execute_ability
- Register FetchWordPressMediaAbility and fix handler syntax errors
- Add missing EngineData::set() method
- Remove arbitrary limitation preventing last handler removal from flow steps
- Remove Google Sheets handler references after extraction to data-machine-business

## [0.28.3] - 2026-02-20

### Fixed
- update remaining self:: calls to FlowStepNormalizer in ability classes
- rename Chat::get_table_name() to avoid static override conflict
- update tests for disabled_tools opt-out pattern
- Move handler CLI commands from pipelines to flows (correct scope)

## [0.28.2] - 2026-02-20

### Fixed
- update activation hook for disabled_tools opt-out pattern

## [0.28.1] - 2026-02-20

### Added
- CLI commands for managing publish step handlers

### Changed
- Remove debug log for system agent task handlers loaded
- Remove pipeline context files (replaced by memory system)

### Fixed
- extract FlowStepNormalizer from trait to fix PHP 8.x deprecation

## [0.28.0] - 2026-02-19

### Added
- Block content editing abilities — get, edit, replace Gutenberg blocks by index (GetPostBlocksAbility, EditPostBlocksAbility, ReplacePostBlocksAbility)
- WP-CLI blocks command (wp datamachine blocks list|edit|replace)
- Pinterest board selection — three modes: pre-selected, AI decides, category mapping
- PinterestAbilities class with board sync, caching, and resolution
- WP-CLI pinterest command (wp datamachine pinterest sync-boards|list-boards|status)
- URL Inspection and Sitemaps endpoints for Google Search Console tool

### Changed
- Shared TabPanel styles across all admin pages (Agent, Logs, Settings)
- InternalLinkingTask refactored to use block-level abilities for granular paragraph editing
- Agent SOUL.md directive docs updated for 6-tier system

### Fixed
- Agent page response shape — query hooks now unwrap { success, data } responses
- SOUL.md deletion hardening — FileAbilities now blocks deletion with error return

## [0.27.0] - 2026-02-18

### Added
- Multi-handler steps — configure multiple publish handlers (WordPress + Pinterest) in a single pipeline step (#233)
- Per-agent default provider/model configuration — assign different models to chat, pipeline, and system agents
- Agent memory system — SOUL.md file-based identity, agent admin page with file browser/editor, settings migration (#279)
- Pipeline memory file references — select agent memory files as AI context per-pipeline (#280)
- Internal linking system agent task (#228)
- Image generation insert mode with smart content-gap placement

### Changed
- Handler config normalized to handler_slugs/handler_configs as single source of truth (lazy migration, zero downtime)
- Agent page consolidates memory files + configuration (tools, model, site context, max turns, webhook)
- Settings page simplified — General, API Keys, Handler Defaults only
- All tabbed admin pages now use @wordpress/components TabPanel
- Frontend state management cleanup — eliminated local state mirroring in favor of TanStack Query

### Fixed
- Jobs page Unknown Pipeline/Flow resolved with fallback name lookup
- InlineStepConfig race condition on initial page load
- Non-handler step types (Agent Ping, Webhook Gate) preserve handler_config during normalization
- Image generation sets featured image for standalone post_id calls
- Empty prompt queue treated as skipped, not failure
- Missing API endpoint registrations restored

## [0.26.0] - 2026-02-17

### Added
- ChatErrorBoundary wraps chat sidebar with retry UI
- BaseRepository abstract class for database CRUD patterns

### Changed
- ToolServiceProvider centralizes all 39 tool registrations — removed self-instantiation from global tools
- Bootstrap consolidated: 48 require_once lines → single inc/bootstrap.php
- EngineData consolidated: static retrieve/persist/merge methods + forJob() factory, procedural wrappers kept for compat
- BaseRepository extracted: shared constructor, find_by_id, delete_by_id, count_rows, log_db_error — 6 repos migrated
- Chat messages use TanStack Query cache as single source of truth (fixes dual-state race conditions)
- Chat backend: executeConversationTurn() helper eliminates 3-way duplication across handle_chat/continue/ping
- Request ID transient set before AI loop to prevent duplicate sessions on retry
- Consolidated duplicate tool resolution — ToolExecutor delegates to ToolManager
- Action closures extracted to dedicated Handler classes (FailJob, JobComplete, Log, LogManage, MarkItemProcessed)
- datamachine_log split into write-only (LogHandler) + management (LogManageHandler via datamachine_log_manage)
- Chat session dropdown replaced with @wordpress/components Dropdown
- Chat sidebar CSS split into 5 component-aligned files with @import entry point

### Removed
- Legacy PHP settings tabs, sanitize callback, and vanilla JS (dead code, -1,045 lines)
- Dead function datamachine_get_enabled_global_tools() (used wrong filter)
- No-op identity filter registrations in Admin, DataMachineFilters, Handlers
- Self-instantiation from all Global tool files

### Fixed
- Settings sanitization wiping cross-tab values (seeded from existing values + isset guards)
- Chat message duplication and missing responses (#4/#5) via single source of truth + transient timing fix

## [0.25.0] - 2026-02-17

### Added
- Bing Webmaster Tools analytics connector
- Webhook Gate step type — pause pipeline until external webhook fires
- Google Search Console connector
- Agent Soul structured identity directive
- GitHub Issue creation tool for System Agent
- Amazon Affiliate Link tool
- Chat sidebar tools: ManageJobs, ManageQueue, SendPing, SystemHealthCheck
- Image prompt refinement via DM AI engine

### Changed
- FlowStepCard schema-driven refactor (658 → 198 lines)
- Settings tabs use useFormState + shared SettingsSaveBar
- Scoped queue cache invalidation to specific pipeline
- Flow reconciliation polling extracted to useFlowReconciliation hook
- Modal callbacks moved from PipelinesApp into zero-prop ModalManager
- Consolidated duplicate API client + queryClient into shared modules
- Removed legacy PHP settings tabs, sanitize callback, and vanilla JS (-1,045 lines)

### Fixed
- WP-CLI settings set fatal when ability returns WP_Error
- ImageGenerationTask undefined $params in handleSuccess()
- Settings sanitization wiping cross-tab values
- DATAMACHINE_VERSION constant synced with header

## [0.24.0] - 2026-02-16

### Added
- Pinterest publish handler (#175)
- Job fail/retry abilities and CLI commands (#171)
- CLI logs commands (#170)
- Job show/list improvements with source-aware display and Action Scheduler status (#172)
- Pipeline --set-system-prompt CLI flag (#164)

### Fixed
- JPEG conversion crash — use wp_get_image_mime() instead of protected get_mime_type() (#165)
- Sideloaded image JPEG conversion for smaller file sizes (#161)
- Queue subcommands show proper --help output (#176)

## [0.23.2] - 2026-02-16

### Fixed
- Use correct Replicate models endpoint for image generation (fixes 422 errors)

## [0.23.1] - 2026-02-16

### Added
- Bing Webmaster Tools analytics connector

### Fixed
- WP-CLI settings set fatal when ability returns WP_Error
- ImageGenerationTask undefined $params in handleSuccess()

## [0.23.0] - 2026-02-16

### Added
- System Agent architecture with task-based async processing
- Image generation tool (global)
- Queue validator tool for duplicate detection
- site_url and wp_path in Agent Ping payload
- flows show alias for flows get

### Changed
- Alt text generation refactored as ability primitive
- Image generation refactored as ability primitive; tool wraps it

### Fixed
- Deferred ability instantiation to init hook (textdomain notice on WP 6.7+)
- Deferred admin page filter registration to init hook
- Synced DATAMACHINE_VERSION constant

## [0.22.4] - 2026-02-16

### Changed
- Refactored image generation as ability primitive; tool wraps it

## [0.22.3] - 2026-02-15

### Changed
- Maintenance release

## [0.22.2] - 2026-02-14

### Fixed
- Rebuild stale JS assets — Jobs page now correctly shows Pipeline/Flow source instead of 'unknown'

## [0.22.0] - 2026-02-11

- feat(agent-ping): add reply_to field for custom channel routing (#111)
- feat(queue): add queue-validate ability to check for duplicates (#110)
- refactor(FlowStepCard): unify Agent Ping config handlers
- Add Queue Performance settings to admin UI
- Remove noisy queue tuning log

## [0.21.5] - 2026-02-10

- Queue validation: queue-add ability now checks for duplicate prompts in queue and similar existing posts before adding

## [0.21.4] - 2026-02-08

- Fix: pin webpack to 5.104.1 for security; remove legacy CircleCI config

## [0.21.3] - 2026-02-08

### Changed
- Revert "release: v0.21.2"
- v0.21.2

### Fixed
- Fix prompt display when queue enabled but empty

## [0.21.2] - 2026-02-08

- CLI: Added --set-prompt option to flows update command for updating handler step prompts via WP-CLI
- CLI: flows get now shows prompt preview column (truncated to 50 chars)

## [0.21.1] - 2026-02-05

### Added
- add datamachine_session_title_prompt filter for customizing session title generation

## [0.21.0] - 2026-02-05

### Added
- add scheduled cleanup for stale Action Scheduler claims with configurable max age (default 24h)

## [0.20.5] - 2026-02-05

### Fixed
- Only check scheduled cleanup jobs in admin context

## [0.20.4] - 2026-02-04

### Fixed
- allow Action Scheduler queue runs to pass ability permission checks

## [0.20.3] - 2026-02-04

### Added
- re-queue prompt on job failure

### Fixed
- only clear backup on successful re-queue, fix WPCS indentation

## [0.20.2] - 2026-02-04

### Changed
- Remove --allow-root from examples, add note about root usage
- Add Data Machine agent skill in OpenClaw format

### Fixed
- handle WP_Error from ability execution

## [0.20.1] - 2026-02-03

### Added
- wire alt_text_auto_generate_enabled to SettingsAbilities
- Add toggle for alt text auto-generation on upload

## [0.20.0] - 2026-02-03

### Added
- centralize term resolution with datamachine/resolve-term ability
- system agent alt text generation with scheduled processing
- flows delete and flows update CLI subcommands
- auto-apply site handler defaults to unconfigured flow steps

### Fixed
- site-wide handler defaults not applied in handler details API endpoint
- alt-text scheduling gated on provider/model config
- taxonomy resolution null guard and Abilities API alignment

## [0.19.16] - 2026-02-03

### Added
- auto-resolve queueable step when --step omitted

### Fixed
- store failure reasons in job status using compound format
- correct timezone for next_run display

## [0.19.15] - 2026-02-03

### Fixed
- normalize shorthand flow scheduling intervals before validation

## [0.19.13] - 2026-02-03

### Changed
- Clarify Agent Ping outbound-only loop patterns and REST triggers in docs
- Align cache management and direct execution sentinel docs; drop stale cache endpoint example

## [0.19.12] - 2026-02-02

### Changed
- **BREAKING**: Replaced `enabled_tools` with `disabled_tools` in AI step configuration
  - Empty array now means "use all globally enabled tools" (no exclusions)
  - Non-empty array explicitly excludes those tools from the step
  - **Behavior change**: Steps with old `enabled_tools` config will now have access to ALL globally-enabled tools (old config is ignored, not migrated)
- Tool enablement logic: `Available = Globally enabled − Step disabled`

### Fixed
- Tool enablement bug where empty `enabled_tools` array disabled all tools instead of using defaults

## [0.19.11] - 2026-02-02

### Added
- add Agent Ping auth header fields to the pipeline builder UI

### Fixed
- default handler_slug to step_type for non-handler steps when saving handler_config

## [0.19.10] - 2026-02-02

### Added
- add optional auth header settings for Agent Ping webhooks

### Changed
- include optional auth header in Agent Ping webhook requests

## [0.19.9] - 2026-02-02

### Changed
- Merge pull request #69 from saraichinwag/fix/engine-step-failure-detection
- Merge pull request #68 from saraichinwag/fix/agent-ping-flow-id

### Fixed
- detect step failure from packet metadata
- fix(agent-ping): get flow_id/pipeline_id from flow_step_config

## [0.19.8] - 2026-02-02

### Added
- feat(agent-ping): add url_list field type with + button UI
- feat(agent-ping): support multiple webhook URLs

### Changed
- Merge pull request #67 from saraichinwag/feature/agent-ping-multi-url

### Fixed
- fix(url-list): use CSS classes and add sanitization

## [0.19.7] - 2026-02-02

### Changed
- Merge pull request #66 from Extra-Chill/fix/agent-ping-settings-display

### Fixed
- suppress step settings display when configured

## [0.19.6] - 2026-02-02

### Changed
- Merge pull request #64 from saraichinwag/fix/cli-pipeline-config-flag
- Merge pull request #65 from saraichinwag/fix/cli-step-parameter

### Fixed
- return updated_fields from executeUpdatePipelineStep
- add wp_unslash, is_array guards, restore JSON output
- add missing --step parameter declaration for queue commands
- implement --config flag for pipeline update command

## [0.19.5] - 2026-02-02

### Added
- add move command and step-level CLI support
- scope prompt queue per flow step

### Changed
- Merge pull request #61 from saraichinwag/docs/agent-orchestration
- Merge pull request #62 from saraichinwag/feat/queue-management
- Merge pull request #63 from Extra-Chill/feat/step-queue-inline-agent-ping

### Fixed
- keep queue enabled state when clearing

## [0.19.4] - 2026-02-02

### Added
- add PromptField component and Agent Ping configuration

### Changed
- Merge pull request #58 from saraichinwag/feat/promptfield-agent-ping-config
- Merge pull request #57 from saraichinwag/fix/ghost-step-filter
- Merge pull request #56 from saraichinwag/fix/tools-display-sync

### Fixed
- remove Agent Ping from API client (AI-only)
- remove pipeline-level Agent Ping UI/API/display
- revert to handler_config, set hasPipelineConfig false
- align Agent Ping config source of truth to pipeline_config
- wire WebhookUrlField, dedupe URL validation, remove dead state
- filter ghost steps without step_type from pipeline display
- sync tools display with global settings - correct logic

## [0.19.3] - 2026-02-02

### Changed
- Merge pull request #55 from saraichinwag/fix/agent-ping-wp-error-handling

### Fixed
- fix(agent-ping): handle WP_Error from ability execution

## [0.19.2] - 2026-02-02

### Changed
- Merge pull request #54 from saraichinwag/fix/engine-all-method

### Fixed
- fix(agent-ping): use engine->all() not getAll()

## [0.19.1] - 2026-02-02

### Fixed
- Align release metadata after the 0.19.0 tag

## [0.19.0] - 2026-02-02

### Added
- QueueableTrait for shared queue pop functionality across step types
- Agent Ping step now supports prompt queue (same as AI step)

### Changed
- AIStep refactored to use QueueableTrait instead of inline queue logic
- Agent Ping includes `from_queue` flag in webhook payload

## [0.18.6] - 2026-02-01

### Changed
- Merge pull request #52 from saraichinwag/fix/restore-prompt-field

### Fixed
- use addToQueue when queue is empty
- restore prompt field alongside queue modal button

## [0.18.5] - 2026-02-01

### Changed
- Merge pull request #51 from saraichinwag/fix/queue-modal-from-step
- Merge pull request #50 from saraichinwag/fix/remove-footer-queue

### Fixed
- open queue modal from step card button
- remove queue button from flow footer

## [0.18.4] - 2026-02-01

### Changed
- Hide handler badge for non-handler steps
- Allow adding prompt to queue when empty

## [0.18.3] - 2026-02-01

### Changed
- Document agent self-orchestration in README and overview
- Extend Agent Ping payload with engine_data context

## [0.18.2] - 2026-02-01

### Changed
- Document AI agent integration in new SKILL.md
- Hide Configure button for non-handler steps while keeping settings display

## [0.18.1] - 2026-02-01

### Changed
- Remove deprecated CLI agent command (#37)

### Fixed
- fix(agent-ping): use flow-level handler_config via abilities pattern (#38)
- fix(agent-ping): use flow-level handler_config instead of pipeline config (#36)
- engine data access bugs in AI step and queue (#35)

## [0.18.0] - 2026-02-01

### Added
- add CLI CRUD commands for pipelines (#33)

### Changed
- modularize abilities files for maintainability (#34)

## [0.17.0] - 2026-02-01

### Added
- add React UI for prompt queue management (#30)

### Fixed
- initialize queue before WP_Ability check for CLI compatibility (#28)

## [0.16.3] - 2026-02-01

### Added
- Prompt Queue for AI Flows (#27)

## [0.16.2] - 2026-02-01

- Bump ai-http-client to v2.0.13

## [0.16.1] - 2026-01-30

### Fixed
- Update DirectoryManager type hints to support direct execution mode (int|string for pipeline/flow IDs)

## [0.16.0] - 2026-01-30

### Changed
- Migrate all file operations to WordPress WP_Filesystem API for Plugin Check compliance
- Add centralized FilesystemHelper for filesystem initialization
- Remove forbidden fallback pattern in RemoteFileDownloader
- Modularize FlowAbilities and FlowStepAbilities into focused ability classes with shared helper traits
- Add explicit selection modes to configure_flow_steps: flow_step_ids array, global handler scope, all_flows opt-in

### Fixed
- Fix configure_flow_steps bulk mode to require explicit opt-in (prevents accidental pipeline-wide updates)

## [0.15.2] - 2026-01-28

### Changed
- Improve create_pipeline UX for AI agents
- Update documentation for clarity and accuracy

### Fixed
- Fix array alignment per WordPress coding standards
- Fix system prompt not appearing in Configure Step modal
- Fix taxonomy selection mismatch between card and modal
- Fix React/API synchronization for step creation and chat invalidation
- Fix chat timestamps incorrectly showing "just now"
- Fix chat loading state bleeding across sessions

## [0.15.1] - 2026-01-28

- Add BaseCommand class with standard WP-CLI format options (table, json, csv, yaml, ids, count)
- Fix type safety and code quality issues across codebase

## [0.15.0] - 2026-01-27

### Changed
- Add async turn-by-turn chat execution
- Add bulk mode to pipeline and flow creation abilities
- improved error handling for chat tools
- Remove PHPUnit from composer dependencies
- Update @wordpress/scripts to fix lodash vulnerabilities

## [0.14.12] - 2026-01-27

### Fixed
- Fix flows run CLI subcommand argument parsing

## [0.14.11] - 2026-01-27

### Changed
- Remove orphaned ToolRegistrationTrait require

### Fixed
- Complete truncated test function

## [0.14.10] - 2026-01-27

### Changed
- Unified BaseTool architecture for all AI tools

## [0.14.9] - 2026-01-27

### Fixed
- Add ChatToolErrorTrait for consistent WP_Error handling in chat tools with error_type classification to prevent AI infinite retry loops

## [0.14.8] - 2026-01-26

### Changed
- expand jobs.status column to varchar(255) for compound statuses with reasons

## [0.14.7] - 2026-01-26

### Added
- Add 'flows run' CLI subcommand for immediate/scheduled flow execution (#13)

## [0.14.6] - 2026-01-26

### Changed
- add stuck job recovery feature with abilities-first architecture
- made sure default model assigned to new pipeline ai steps (based on global settings)

## [0.14.5] - 2026-01-26

### Changed
- Add unified system health check ability with filter-based registration

## [0.14.4] - 2026-01-26

### Changed
- Add current_date to SiteContext for AI date awareness

## [0.14.3] - 2026-01-26

- Add dry-run support to base PublishHandler class for all publish handlers

## [0.14.2] - 2026-01-25

### Removed
- Delete deprecated SessionTitleGenerator.php (superseded by SystemAbilities)

### Fixed
- Move chat session title generation after database persistence to fix stale data issue (#7)

## [0.14.1] - 2026-01-25

### Fixed
- Fix WordPress Abilities API usage - use wp_get_ability()->execute() instead of non-existent wp_execute_ability()
- Fix malformed .gitignore entry that prevented build directory from being ignored
- Clean up duplicate version targets in homeboy configuration for reliable version bumping

## [0.14.0] - 2026-01-25

- Added System Agent Architecture - Hook-based system for infrastructure operations with automatic chat session title generation

## [0.13.6] - 2026-01-25

### Fixed
- Fix pipeline step deletion to sync flows and clean processed items

## [0.13.5] - 2026-01-24

### Fixed
- Fix WP Abilities API late registration warnings causing 'category string' notices in WP-CLI commands

## [0.13.4] - 2026-01-24

### Changed
- Restructure documentation from api-reference to development/hooks directory

### Fixed
- Fix undefined variable warnings in chat tools by adding missing self:: prefix to static property references

## [0.13.3] - 2026-01-24

- Fix uninitialized property errors by initializing instance properties before static registration guard

## [0.13.2] - 2026-01-24

- Remove duplicate datamachine ability category registration

## [0.13.1] - 2026-01-24

- Fix duplicate ability registrations during WP-CLI execution by adding static registration guards to all 14 ability classes

## [0.13.0] - 2026-01-22

- BREAKING: Consolidate singular/plural abilities - remove 7 redundant singular abilities (get-flow, get-job, get-pipeline, get-pipeline-step, get-flow-step, get-handler, get-step-type) in favor of plural abilities with optional ID parameters for single lookups

## [0.12.5] - 2026-01-22

- fix: Correct undefined variable references in DateFormatter static methods
- test: Add DateFormatterTest for comprehensive coverage

## [0.12.4] - 2026-01-20

### Added
- ToolExecutor now validates required parameters before execution with clear error messages
- LocalSearchAbilities class for WordPress 6.9 Abilities API

### Changed
- LocalSearch tool now delegates to LocalSearchAbilities (Abilities API integration)

### Fixed
- Log clearing functions renamed for clarity (datamachine_clear_log_files to datamachine_clear_all_log_files, datamachine_clear_log_file for single agent)

## [0.12.3] - 2026-01-20

- Fix React admin pages blank due to const vs window. declaration mismatch

## [0.12.2] - 2026-01-20

- Fixed regex pattern in admin asset enqueue - now correctly matches WordPress hook suffix format for all admin pages

## [0.12.1] - 2026-01-20

### Fixed
- Resolved blank React admin pages after Abilities API migration by refactoring asset enqueueing to use direct slug extraction instead of options storage

## [0.12.0] - 2026-01-20

### Added
- WordPress 6.9 Abilities API integration with 64 registered abilities across 13 ability classes
- PipelineAbilities with 8 abilities for pipeline CRUD and import/export operations
- PipelineStepAbilities with 6 abilities for step management
- FlowAbilities with 6 abilities for flow CRUD and duplication
- FlowStepAbilities with 4 abilities for flow step configuration
- JobAbilities with 6 abilities for execution, health monitoring, and problem flow detection
- FileAbilities with 5 abilities for file management and uploads
- ProcessedItemsAbilities with 3 abilities for deduplication tracking
- SettingsAbilities with 7 abilities for plugin and handler settings
- AuthAbilities with 3 abilities for OAuth authentication management
- LogAbilities with 6 abilities for logging operations
- HandlerAbilities with 6 abilities for handler discovery and configuration
- StepTypeAbilities with 3 abilities for step type discovery and validation
- PostQueryAbilities with unified query-posts ability supporting handler/flow/pipeline filters

### Changed
- Minimum WordPress requirement bumped to 6.9 for Abilities API support
- REST API endpoints now delegate to Abilities for all business logic
- CLI commands execute Abilities directly for consistent behavior
- Chat tools delegate to Abilities for all mutation operations
- Cache invalidation moved from CacheManager to individual ability classes

### Removed
- Services layer deleted - HandlerService, StepTypeService, PipelineManager, PipelineStepManager, FlowManager, FlowStepManager, ProcessedItemsManager, JobManager, AuthProviderService, LogsManager, CacheManager (~3000 lines removed)

## [0.11.6] - 2026-01-19

- Fixed Yoda fixer breaking null comparisons (self::null -> null)

## [0.11.5] - 2026-01-19

- Added PostTrackingTrait for upsert operations
- Linter and documentation fixes
- Test infrastructure now handled by Homeboy

## [0.11.4] - 2026-01-18

- Fixed: DATAMACHINE_VERSION constant now matches plugin header version (0.11.3)

## [0.11.3] - 2026-01-17

- {"component_id":"data-machine","type":"Removed","summary":"Removed unused post_date_source setting"}

## [0.11.3] - 2026-01-17

- {"component_id":"data-machine","type":"Removed","summary":"Removed unused post_date_source setting"}

## [0.11.2] - 2026-01-16

- Fixed: Chat session deduplication now catches sessions with status=processing in metadata, preventing duplicate sessions on Cloudflare timeout
- Changed: Updated ai-http-client to 2.0.12 for improved invalid JSON response handling

## [0.11.1] - 2026-01-16

- Fixed: Pass explicit agent_type in chat session creation and API queries to fix session listing and creation errors

## [0.11.0] - 2026-01-15

- Add WP-CLI agent command for chat interactions.
- Chat sessions table now records agent_type for chat and CLI sessions.

## [0.10.3] - 2026-01-15

- Docs: clarify direct execution cycle and WP-CLI agent usage.
- Docs: expand wp-ai-client migration blocker details for handler tools.

## [0.10.2] - 2026-01-08

### Changed
- **Chat tool message grouping** - `inc/Core/Admin/Pages/Pipelines/assets/react/components/chat/ChatMessages.jsx` now groups tool call/result messages within a single exchange using position-based buffering and pairs tool calls/results by tool name for display.
- **Chat request id propagation** - `inc/Core/Admin/Pages/Pipelines/assets/react/components/chat/ChatSidebar.jsx` now generates a `requestId` once per send and passes it into the request; `inc/Core/Admin/Pages/Pipelines/assets/react/queries/chat.js` now accepts `requestId` from the caller rather than generating it internally.

## [0.10.1] - 2026-01-08

### Fixed
- **WordPress publish empty-content guard** - `inc/Core/Steps/Publish/Handlers/WordPress/WordPress.php` now validates that `content` is not empty after `wp_filter_post_kses()` sanitization and returns a structured error response when sanitization strips everything, preventing accidental publication of empty posts.

## [0.10.0] - 2026-01-08

### Added
- **ExecutionContext** - New `inc/Core/ExecutionContext.php` centralizes flow vs direct execution context, deduplication checks, engine snapshot access, file context, and handler-scoped logging helpers.

### Changed
- **Flows scheduling contract** - `inc/Api/Flows/Flows.php` now delegates schedule updates to `inc/Api/Flows/FlowScheduling.php` and standardizes manual/one-time/recurring scheduling updates.
- **Flow status metadata sourcing** - Flow list/response metadata now derives last-run status/running state and next scheduled run from jobs history + Action Scheduler rather than flow row fields.
- **Job status finalization** - `inc/Core/Database/Jobs/JobsStatus.php` now validates completion using `JobStatus::isStatusFinal()` (supports compound statuses).
- **Fetch handler execution context** - `inc/Core/Steps/Fetch/Handlers/FetchHandler.php` and fetch handlers (Files/RSS/Reddit/Google Sheets/WordPress*) now consume `ExecutionContext` for consistent engine data access (e.g. `source_url`, `image_file_path`) and direct-mode compatibility.

### Improved
- **Flows UI status display** - `inc/Core/Admin/Pages/Pipelines/assets/react/components/flows/FlowCard.jsx` and `inc/Core/Admin/Pages/Pipelines/assets/react/components/flows/FlowFooter.jsx` now display a "Running" state and refine last-run status styling.

### Fixed
- **Direct execution job IDs** - `inc/Api/Execute.php` now creates direct execution jobs with `pipeline_id='direct'` and `flow_id='direct'` for consistent downstream handling.
- **Direct execution file context** - `inc/Api/Files.php` now supports `flow_id='direct'` in `get_file_context()`.

### Testing
- Updated `tests/Unit/Services/FlowManagerTest.php` to reflect the new flow metadata and scheduling behavior.

## [0.9.16] - 2026-01-07

### Improved
- **Chat session durability** - `inc/Api/Chat/Chat.php` now persists the user message immediately (status `processing`) and records failures as session status `error` with `error_message` when the AI loop returns an error or throws.
- **Chat completion status** - `inc/Api/Chat/Chat.php` now includes `status=completed` in the final session metadata.
- **ApiQuery parameter validation** - `inc/Api/Chat/Tools/ApiQuery.php` now requires either `endpoint` (single mode) or `requests` (batch mode) and returns a clear error directing external URLs to `web_fetch`.

### Changed
- **Direct execution identifiers** - `inc/Api/Execute.php` now marks direct execution jobs with `pipeline_id='direct'` and `flow_id='direct'` in engine configs (stored as `0` in the DB).
- **Job creation direct-mode normalization** - `inc/Core/Database/Jobs/JobsOperations.php` treats `'direct'` (or `0,0`) as direct execution and stores IDs as `0` while still rejecting mixed/invalid pipeline/flow ID combinations.
- **FetchHandler flow ID typing** - `inc/Core/Steps/Fetch/Handlers/FetchHandler.php` now supports `flow_id='direct'` in handler configs and returns `int|string` from `getFlowId()`.

## [0.9.15] - 2026-01-07

### Improved
- **Admin status display unification** - `inc/Core/Admin/assets/css/root.css` adds shared status utility classes (success/error/warning/neutral) and `inc/Core/Admin/Pages/Jobs/assets/react/components/JobsTable.jsx` now applies them based on the base job status (including compound statuses).
- **Flow last-run status visibility** - `inc/Core/Admin/Pages/Pipelines/assets/react/components/flows/FlowFooter.jsx` now displays the last run job status next to the last-run timestamp.
- **LocalSearch missing-query guidance** - `inc/Engine/AI/Tools/Global/LocalSearch.php` now returns a more actionable error message when `query` is missing.

### Changed
- **DateFormatter status suffix removal** - `inc/Core/Admin/DateFormatter.php` now returns only formatted timestamps and no longer appends status-specific suffixes.
- **Jobs page status CSS** - `inc/Core/Admin/Pages/Jobs/assets/css/jobs-page.css` removes job-status color classes in favor of the shared status utilities.
- **Dependency update** - `composer.lock` updates `chubes4/ai-http-client` from `v2.0.10` to `v2.0.11`.

## [0.9.14] - 2026-01-07

### Improved
- **Chat sessions table name hardening** - `inc/Core/Database/Chat/Chat.php` now centralizes table name sanitization/escaping and uses an identifier placeholder (`%i`) for safer table-name interpolation.
- **Engine data packet retrieval** - `inc/Engine/Actions/Engine.php` now retrieves step input packets via `FileRetrieval::retrieve_data_by_job_id()` using file context derived from the step’s `flow_id`.

### Fixed
- **Core action parameter validation** - `inc/Engine/Actions/DataMachineActions.php` now validates required params and `job_id` for `datamachine_mark_item_processed` (and logs clearer errors) before writing processed items.

## [0.9.13] - 2026-01-06

### Improved
- **Block-aware Source Attribution** - `inc/Core/WordPress/WordPressPublishHelper.php` now detects if content contains Gutenberg blocks and appends source attribution using proper `<!-- wp:paragraph -->` markup when necessary, preventing mixed HTML/block validation errors.

### Fixed
- **Build exclusions** - `.buildignore` updated to use `/build/` pattern for better directory matching.

### Added
- **Unit tests for WordPressPublishHelper** - `tests/Unit/WordPress/WordPressPublishHelperTest.php` provides coverage for the new block-aware attribution logic.

## [0.9.12] - 2026-01-06

### Improved
- **ApiQuery tool error reporting** - `inc/Api/Chat/Tools/ApiQuery.php` now provides specific error messages and HTTP status codes for failed requests, improving diagnostic visibility for AI agents.

### Fixed
- **Flow selection dropdown in Jobs UI** - `inc/Core/Admin/Pages/Jobs/assets/react/queries/jobs.js` corrects the data path (`response.data.flows`) for fetching flows, fixing the empty dropdown in the Jobs filter.

### Refined
- **Chat Sidebar UI tool result labeling** - `inc/Core/Admin/Pages/Pipelines/assets/react/components/chat/ChatSidebar.jsx` now explicitly labels tool results with name and success/failure status, and filters redundant assistant tool-call messages for a cleaner conversation history.
- **Duplicate tool call handling** - `inc/Engine/AI/AIConversationLoop.php` and `inc/Engine/AI/ConversationManager.php` now treat duplicate tool calls as failed tool results rather than user correction messages, improving consistency in the conversation loop.

## [0.9.11] - 2026-01-06

### Added
- **LocalSearch fallback search strategies** - `inc/Engine/AI/Tools/Global/LocalSearch.php` adds a title-only query mode (`title_only=true`) and automatic fallbacks (title matching and comma/semicolon split queries) when a standard WordPress search returns no results.

### Changed
- **Jobs table schema supports compound statuses** - `inc/Core/Database/Jobs/Jobs.php` expands the `datamachine_jobs.status` column size from `varchar(20)` to `varchar(100)` and includes an upgrade path that alters the column on existing installs.

### Fixed
- **Engine refresh captures tool-set job status** - `inc/Engine/Actions/Engine.php` refreshes `EngineData` after step execution so tools like `skip_item` can reliably set `job_status` before the job is finalized.

## [0.9.10] - 2026-01-06

### Added
- **Chat request idempotency support** - `inc/Api/Chat/Chat.php` accepts `X-Request-ID` and caches the REST response in a 60s transient to avoid duplicate AI runs when the client re-sends the same request.

### Improved
- **Chat UI double-submit hardening** - `inc/Core/Admin/Pages/Pipelines/assets/react/components/chat/ChatInput.jsx` adds a lightweight submit cooldown to prevent rapid-fire Enter submissions; `inc/Core/Admin/Pages/Pipelines/assets/react/components/chat/ChatSidebar.jsx` prevents concurrent "create new session" requests.
- **Chat request headers** - `inc/Core/Admin/Pages/Pipelines/assets/react/queries/chat.js` generates a request UUID and sends it as `X-Request-ID` with chat POST requests.
- **WordPress Post Reader tool contract** - `inc/Engine/AI/Tools/Global/WordPressPostReader.php` clarifies that `source_url` must be a WordPress permalink/shortlink and explicitly rejects REST API URLs.

## [0.9.9] - 2026-01-06

### Changed
- **Chat session list query** - `inc/Core/Database/Chat/Chat.php` updates the sessions query to `SELECT *` and adds null-safe handling for `messages`, `title`, `created_at`, and `updated_at` when assembling the sessions list response.
- **Pipelines UI styling** - `inc/Core/Admin/Pages/Pipelines/assets/css/pipelines-page.css` constrains the `.datamachine-pipeline-selector` width on desktop breakpoints.

## [0.9.8] - 2026-01-06

### Added
- **Persistent Chat Session Listing/Deletion** - New REST endpoints `GET /datamachine/v1/chat/sessions` (paginated) and `DELETE /datamachine/v1/chat/{session_id}` with user ownership enforcement.
- **Automatic Chat Session Titles** - New `ChatTitleGenerator` generates titles from the first user message (AI-generated when possible, with deterministic truncation fallback) and stores `title`, `provider`, and `model` per session.
- **Chat Sessions UI Components** - New React components for switching sessions (`ChatSessionSwitcher.jsx`) and browsing session history (`ChatSessionList.jsx`).

### Improved
- **Chat Session DB Contract** - `datamachine_chat_sessions` records now persist `title`, `provider`, and `model`, and expose `updated_at` ordering for recent sessions.
- **RunFlow Tool Behavior** - Tool definition and handler enforce: omit `timestamp` for immediate execution; support `count` (1–10) for multiple immediate runs; reject `timestamp` with `count > 1`.
- **Pipeline Builder Chat Sidebar** - UI and React Query layer updated to handle multiple sessions and improved message/session loading flows.
- **Settings UI (General Tab)** - Added/updated global settings fields in React (`GeneralTab.jsx`) and settings REST contract to support them.

### Fixed
- **Job Status Naming in Docs/Tools** - Consistently use `processing` for running jobs across docs and tool descriptions.

### Technical Details
- **New Chat session queries**: Added query/mutation helpers in `inc/Core/Admin/Pages/Pipelines/assets/react/queries/chat.js` for sessions list, session delete, and session switching.
- **Database methods**: Expanded `inc/Core/Database/Chat/Chat.php` with `get_user_sessions()` / `get_user_session_count()` and session update semantics.

## [0.9.7] - 2026-01-05

### Added
- **JobStatus Value Object** - Centralized job status management in `inc/Core/JobStatus.php` with support for compound statuses like `agent_skipped - reason`.
- **SkipItemTool** - New AI tool for fetch-type handlers allowing agents to explicitly skip items that don't meet processing criteria.
- **Tools Display in Pipeline Builder** - Added a "Tools" label to the Pipeline Step Card to show enabled AI tools for each step.

### Improved
- **Job Monitoring** - Enhanced `JobManager`, `Engine`, and `Flows` to use `JobStatus` for more granular status tracking and consecutive failure/no-items monitoring.
- **Date Formatting** - Updated `DateFormatter` to support localized display of skipped reasons and other compound statuses.

### Technical Details
- **Compound Status Support**: Implemented base status and reason parsing in `JobStatus` for better diagnostic visibility in logs and UI.
- **Tool Registration**: Automated `skip_item` tool registration for all fetch-type handlers via `FetchHandler::init()`.
- **Code Consolidation**: Replaced scattered status strings with `JobStatus` constants across core services.

## [0.9.6] - 2026-01-05

### Fixed
- **Tool Name Consistency** - Corrected references from `configure_flow_step` to `configure_flow_steps` across AddPipelineStep, ConfigurePipelineStep, and CreatePipeline tools
- **ApiQuery Parameter Naming** - Fixed UpdateFlow tool parameter from `schedule` to `scheduling_config` for consistency with codebase patterns
- **Chat Tool Response Format** - Added `tool_name` to AuthenticateHandler success/error responses for consistent tool identification

### Improved
- **ApiQuery Tool Simplification** - Streamlined to GET-only read operations, removed method and data parameters to enforce separation of discovery and mutation operations
- **Tool Description Clarity** - Updated ApiQuery documentation to clearly direct mutation operations to focused tools, reducing AI agent confusion
- **Parameter Documentation** - Enhanced ConfigureFlowSteps flow_step_id parameter description with clear format specification

### Technical Details
- **ApiQuery Refactoring**: Removed HTTP method support (POST/PUT/PATCH/DELETE), simplified request handling to GET-only mode
- **Code Reduction**: ApiQuery simplified by ~60 lines through parameter removal and logic simplification
- **Naming Standardization**: Unified tool references across 4 chat tools for better developer experience


### Improved
- **Scheduling Documentation Centralization** - Created `SchedulingDocumentation` class to provide JSON-formatted scheduling interval documentation for chat tools, eliminating duplicate interval definitions across multiple tools
- **Chat Tool Descriptions** - Simplified and streamlined tool descriptions across chat tools (AddPipelineStep, ApiQuery, CopyFlow, CreateFlow, CreatePipeline, ExecuteWorkflowTool, UpdateFlow) for improved AI agent comprehension
- **ApiQuery Tool** - Removed verbose documentation and examples, focusing on key endpoints for better discoverability
- **ExecuteWorkflowTool** - Removed embedded handler documentation to reduce prompt overhead; now uses `api_query` tool for handler config discovery

### Technical Details
- **New Utility**: Added `inc/Api/Chat/Tools/SchedulingDocumentation.php` (67 lines) with cached JSON interval output
- **Code Reduction**: Net -80 lines across 7 modified tools through documentation simplification and centralized interval management
- **Parameter Cleanup**: Removed deprecated `scheduling_config` parameter from UpdateFlow tool (use `schedule` instead)

## [0.9.4] - 2026-01-05

### Fixed
- **React Query Cache Invalidation** - Enhanced cache management to handle all paginated queries instead of exact matches only
- **Flow Deletion Total Count** - Fixed `total` count decrement when deleting flows from paginated lists
- **Cache Context Restoration** - Improved error recovery in `useUpdateUserMessage` with proper paginated query context handling

### Technical Details
- **Frontend**: Updated `setFlowInCache`, `patchFlowInCache`, and `useDeleteFlow` in `/inc/Core/Admin/Pages/Pipelines/assets/react/queries/flows.js` to use `setQueriesData` with `{ exact: false }` for broader cache updates
- **Data Structure**: Improved data structure handling to support both simple arrays and paginated responses with `{ flows: [...], total: n }` format
- **FlowCard**: Updated cache mutation in `/inc/Core/Admin/Pages/Pipelines/assets/react/components/flows/FlowCard.jsx` to use `setQueriesData` with consistent data structure handling

## [0.9.3] - 2026-01-05

### Added
- **AssignTaxonomyTerm Tool** - New AI chat tool for assigning taxonomy terms to one or more posts with append or replace modes
- **MergeTaxonomyTerms Tool** - New AI chat tool for merging duplicate taxonomy terms with post reassignment, optional metadata merging, and source term deletion

### Technical Details
- **New Tools**: Added inc/Api/Chat/Tools/AssignTaxonomyTerm.php (190 lines) and MergeTaxonomyTerms.php (260 lines)
- **Taxonomy Validation**: Both tools leverage TaxonomyHandler for system taxonomy checks and term resolution
- **Meta Merging**: MergeTaxonomyTerms includes smart metadata merging that only fills empty target values

## [0.9.2] - 2026-01-05

### Fixed
- **API Response Spreading** - Added response property spreading in api.js utility to ensure all response fields (beyond success, data, message) are available to callers

### Technical Details
- **Frontend**: Updated `request()` response handler in `/inc/Core/Admin/Pages/Pipelines/assets/react/utils/api.js` to spread all response properties
- **Compatibility**: Ensures backward compatibility while providing access to additional response metadata

## [0.9.1] - 2026-01-04

### Added
- **Shared Pagination Component** - Reusable Pagination component for consistent UI across admin pages
- **Flows Pagination** - Added pagination support to Pipelines > Flows section for better performance with large flow lists
- **Settings-based Page Limits** - Configurable per-page limits for jobs (jobs_per_page) and flows (flows_per_page) via Settings API

### Improved
- **Code Deduplication** - Removed duplicate JobsPagination component (~74 lines) and CSS styles (~50 lines)
- **API Consistency** - Flows API now supports standard pagination parameters (per_page, offset)
- **React Query Optimization** - Paginated flows queries reduce initial payload for pipelines with many flows
- **Shared Architecture** - Extracted pagination logic to /inc/Core/Admin/shared/ for cross-page reusability

### Technical Details
- **Shared Components**: Created @shared/components/Pagination and @shared/styles/pagination.css
- **React Refactoring**: Migrated JobsApp and PipelinesApp to use shared pagination
- **Query Enhancement**: Updated useFlows hook to return paginated data structure
- **API Enhancement**: fetchFlows() accepts {page, perPage} options with offset calculation
- **Settings Integration**: New settings.js query hook for retrieving per-page configuration

## [0.9.0] - 2026-01-04

### Added
- **Troubleshooting Problem Flows System** - Complete flow monitoring and diagnostics system for production workflows:
  - **GetProblemFlows Chat Tool** - AI agent can identify and troubleshoot failing/idle flows
  - **`completed_no_items` Job Status** - Distinguishes "no new items" from actual "failures"
  - **Flow Monitoring Counters** - Automatically tracks `consecutive_failures` and `consecutive_no_items` in scheduling configuration
  - **`/flows/problems` REST API** - Retrieve flows exceeding threshold with pipeline context and status history
  - **Configurable Thresholds** - `problem_flow_threshold` setting (default: 3) via Settings API
  - **Smart Counter Reset** - Resets on successful runs, increments based on failure/no-items status
  - **Troubleshooting Documentation** - Comprehensive guide for diagnosing flow issues (auth, configuration, source exhaustion)
- **Universal Web Scraper Architecture** (`datamachine-events`) - High-performance multi-layered event data extraction:
  - **17+ Specialized Extractors** - Platform-specific extraction (AEG/AXS, Red Rocks, Squarespace, Wix, WordPress, Timely, etc.)
  - **Schema.org Support** - JSON-LD and Microdata structured data extraction
  - **AI-Enhanced HTML Fallback** - Identifies candidate sections and passes to AI for structured parsing
  - **Centralized Processing** - `StructuredDataProcessor` for venue overrides, engine data storage, deduplication
  - **Smart Captcha Handling** - Dual-mode header strategy for bot detection
  - **Automatic Pagination** - Up to 20 pages with integrated deduplication
  - **Single Item Execution Model** - Processes exactly one event per cycle for isolation and reliability

### Improved
- **Jobs API Filtering** - Enhanced `get_jobs_count()` and `get_jobs_for_list_table()` with flow_id, pipeline_id, and status filters
- **Jobs Query Security** - Refactored to use prepared statements with column whitelist instead of match statements
- **Engine Execution Logic** - Smart distinction between "no new items" and "first run with nothing" for fetch steps
- **ProcessedItems Manager** - Added `hasProcessedItems()` method for flow history checking
- **Database Operations** - Added `has_processed_items()` in ProcessedItems for first-run detection
- **Flow Scheduling Tracking** - `update_flow_last_run()` now manages consecutive failure/no-items counters with proper reset logic

### Technical Details
- **New Tool**: `inc/Api/Chat/Tools/GetProblemFlows.php` (139 lines)
- **Database Method**: `Flows::get_problem_flows()` with JSON_EXTRACT for counter filtering
- **Flow Logic**: Counter increment/reset on `completed`, `completed_no_items`, `failed` statuses
- **API Endpoint**: `GET /flows/problems` with customizable threshold parameter
- **Documentation**: `docs/core-system/troubleshooting-problem-flows.md` (50 lines)
- **Extension Docs**: `docs/handlers/fetch/universal-web-scraper.md` (75 lines)
- **Engine Enhancement**: `Engine.php` checks processed items history before marking empty fetch as failure
- **Jobs Operations**: Refactored from match statements to prepared queries with column validation

### Notes
This release marks a new era of Data Machine with systematic flow monitoring and troubleshooting capabilities. The problem flow system enables production-grade reliability by automatically identifying and flagging flows that need attention, while the universal web scraper provides enterprise-grade event extraction from virtually any website.

## [0.8.18] - 2026-01-04

### Added
- **Delete File Tool** - New `delete_file` chat tool for removing uploaded files by filename
- **Delete Flow Tool** - New `delete_flow` chat tool for deleting flows by ID
- **Delete Pipeline Tool** - New `delete_pipeline` chat tool for deleting pipelines and all associated flows
- **Delete Pipeline Step Tool** - New `delete_pipeline_step` chat tool for removing steps from pipelines (affects all flows)
- **Reorder Pipeline Steps Tool** - New `reorder_pipeline_steps` chat tool for reordering steps within pipelines

### Improved
- **ApiQuery Tool** - Refined documentation to focus on read-only operations (discovery and monitoring)
- **Tool Architecture** - Added specialized deletion and reordering tools for better AI agent workflow management

### Technical Details
- **Chat Tools**: Added 5 new tools following ToolRegistrationTrait pattern
- **API Integration**: All new tools wrap existing REST API endpoints
- **Code Addition**: +467 lines across 5 new tool files
- **Consistency**: Aligned ApiQuery documentation with new specialized deletion tools

## [0.8.17] - 2026-01-04

### Improved
- **Google Sheets Lazy Auth** - Refactored `GoogleSheets` publish handler to lazy-load its authentication provider only when an execution is actually triggered, reducing initialization overhead.
- **Auth Provider Caching** - Added `clearCache()` to `AuthProviderService` and integrated it into `CacheManager::clearHandlerCaches()` for robust synchronization during dynamic handler registration.
- **Tool Documentation Cleanup** - Simplified the `execute_workflow` chat tool documentation by removing redundant taxonomy configuration sections, improving prompt clarity.

### Technical Details
- **Core**: Added `AuthProviderService::clearCache()` to manage static cache state.
- **Core**: Updated `CacheManager::clearHandlerCaches()` to include auth provider invalidation.
- **Handlers**: Updated `GoogleSheets.php` with `get_auth()` lazy-loader.

## [0.8.16] - 2026-01-04

### Added
- **Tool Configuration UI** - Introduced a new modal-based configuration interface in the Settings -> Agent tab, allowing users to configure tool-specific settings (e.g., API keys, endpoints) directly for global AI tools.
- **Tool Configuration API** - Added `GET` and `POST` REST API endpoints for managing tool-specific configurations, including server-side secret masking.
- **Update Taxonomy Term Tool** - Formally documented and integrated the `update_taxonomy_term` global AI tool, enabling agents to modify existing terms and custom meta (e.g., venue data).

### Improved
- **ConfigureFlowSteps Tool** - Enhanced the `configure_flow_steps` chat tool to support unique handler settings per flow during bulk pipeline-scoped operations via the new `flow_configs` parameter.
- **Tool Registration** - Added `get_config_fields` support to `ToolRegistrationTrait`, allowing tools to dynamically define their configuration schemas for the new UI.
- **Universal Web Scraper** - Expanded engine documentation and handler overviews to include the unified `universal_web_scraper` architecture.

### Technical Details
- **Frontend**: Created `ToolConfigModal.jsx` and `queries/tools.js` for React-based tool management.
- **Core**: Added `handle_get_tool_config` and registered routes in `Settings.php`.
- **Core**: Updated `ToolManager` to support translation readiness and configuration state tracking.
- **Documentation**: Updated `tools-overview.md`, `fetch-handler.md`, and `handlers-overview.md`.

## [0.8.15] - 2026-01-04

### Improved
- **Tool Call Extraction** - Refactored `ConversationManager` to prioritize metadata for tool call extraction, improving reliability of tool execution tracking.
- **Chat UI Word Wrapping** - Enhanced `chat-sidebar.css` with `overflow-wrap: anywhere` for message content and code blocks, preventing layout breaks with long strings.
- **Chat Input Loading States** - Refined `ChatInput.jsx` and `ChatSidebar.jsx` to properly handle loading states, disabling buttons while maintaining input focus when appropriate.

### Fixed
- **Tool Parameter Truncation** - Removed aggressive string truncation (50 chars) for tool parameters in `ConversationManager`, ensuring complete data is preserved in conversation history.
- **OAuth Handler Status** - Standardized `OAuthPopupHandler.jsx` to use the unified `/status` endpoint instead of the redundant `/oauth-url` route.

### Technical Details
- **Core**: Removed `handle_get_oauth_url` and associated route from `Auth.php`.
- **Core**: Updated `formatToolCallMessage` and `extractToolCallFromMessage` in `ConversationManager.php` for better metadata handling.
- **Testing**: Added unit test for non-truncated tool parameters in `FlowManagerTest.php`.

## [0.8.14] - 2026-01-04

### Improved
- **ConfigureFlowSteps Chat Tool** - Added support for handler switching with automated field mapping, enabling AI agents to migrate flow step configurations between different handlers while preserving compatible settings.
- **Bulk Flow Configuration** - Enhanced the `configure_flow_steps` tool to support per-flow configuration overrides in bulk mode, allowing for granular adjustments across multiple flows in a single operation.

### Technical Details
- **Core**: Added `target_handler_slug` and `field_map` parameters to `ConfigureFlowSteps.php` for intelligent handler migration.
- **Core**: Added `flow_configs` parameter to `ConfigureFlowSteps.php` for per-flow overrides in bulk operations.
- **Core**: Standardized `flow_id` handling to integer types across configuration methods.

## [0.8.13] - 2026-01-04

### Added
- **UpdateTaxonomyTerm AI Tool** - New specialized chat tool enabling AI agents to update existing taxonomy terms, including core fields and custom meta (e.g., venue data).
- **Single Item Execution Model** - Formally introduced the reliability-first execution model where jobs process exactly one item per cycle to ensure isolation and prevent timeouts.

### Improved
- **AI Model Selection UI** - Refactored AI provider and model selection into a shared `ProviderModelSelector` component used across both Pipeline and Settings interfaces.
- **Query Optimization** - Decoupled provider queries from tool queries in the Pipeline interface for better performance.
- **Architectural Alignment** - Comprehensive updates to technical documentation aligning core components with the Single Item Execution Model.

### Technical Details
- **Frontend**: Migrated `ConfigureStepModal.jsx` and `AgentTab.jsx` to use the standardized `ProviderModelSelector`.
- **Core**: Added `inc/Api/Chat/Tools/UpdateTaxonomyTerm.php` and registered it in the main plugin file.
- **Docs**: Significant updates to `architecture.md`, `engine-execution.md`, and handler documentation.

## [0.8.12] - 2026-01-04

### Added
- **Shared Authentication Support** - Handlers can now share credentials by declaring an `auth_provider_key` during registration. This allows multiple publish destinations (e.g., Facebook and Threads) to use a single set of Meta credentials.
- **Enhanced Flow Summaries** - Added `settings_summary` to flow steps in the REST API, providing a clean string representation of configuration for UI overviews.

### Improved
- **Flow Duplication Logic** - Refined `FlowManager` to ensure only scheduling intervals are copied during flow duplication, preventing run history and status metadata from leaking into new flows.
- **Handler Configuration Switching** - The system now automatically strips legacy configuration fields when switching handlers in a flow step, preventing configuration bloat and potential conflicts.
- **Venue Field Handling** - Improved `SettingsDisplayService` to suppress manual venue fields in summaries when a primary venue taxonomy term is selected.

### Technical Details
- **Services**: Updated `AuthProviderService` to support provider key resolution via handler metadata.
- **Frontend**: Renamed the localized settings object to `dataMachineSettingsConfig` to prevent collisions with other Data Machine components.
- **Testing**: Enhanced `tests/bootstrap.php` with support for the `datamachine-events` extension and additional database table initialization for jobs and processed items.

## [0.8.11] - 2026-01-04

### Added
- **Incremental Flow Step Config** - New `PATCH /flows/steps/{id}/config` REST endpoint for updating handler slugs and configuration without full state replacement.
- **Pipeline Retrieval API** - New `GET /pipelines/{id}` REST endpoint for retrieving individual pipeline details.
- **Centralized Scheduler Intervals** - Introduced `SchedulerIntervals.php` to provide a single source of truth for all background task intervals.

### Improved
- **FlowStepManager Service** - Enhanced `updateHandler` to support optional handler slugs, allowing for configuration-only updates.
- **ConfigureFlowSteps Chat Tool** - Refined validation logic and parameter handling for more reliable AI-led configuration.

### Changed
- **Admin Page Management** - Removed the "Enabled Pages" setting; all registered admin pages (Pipelines, Jobs, Logs, Settings) are now enabled by default to simplify onboarding.

### Technical Details
- **API**: Updated `FlowSteps.php` and `Pipelines.php` with new REST routes.
- **Service**: Modified `inc/Services/FlowStepManager.php` to handle merged handler settings.
- **Settings**: Cleaned up `SettingsFilters.php`, `Settings.php`, and `GeneralTab.jsx` to remove legacy page toggling logic.

## [0.8.10] - 2026-01-04

### Added
- **Markdown Support in Chat** - Integrated `react-markdown` for rich text rendering of AI responses, including headers, lists, and formatted code blocks.
- **Enhanced Chat Styling** - Added comprehensive CSS for the chat sidebar to properly render Markdown elements with distinct styling for user and assistant messages.

### Improved
- **Scheduling Architecture** - Decoupled recurring intervals from `manual` and `one_time` scheduling logic in `SchedulerIntervals.php`, providing a cleaner single source of truth for background tasks.
- **AI Tool Reliability** - Updated `CreateFlow`, `UpdateFlow`, `CopyFlow`, and `CreatePipeline` chat tools to explicitly support the full range of scheduling options including non-recurring modes.
- **Build Process** - Cleaned up stale React build assets and updated `.gitignore` to prevent tracking of unnecessary build artifacts.

### Technical Details
- **Frontend**: Added `react-markdown` dependency to `package.json` and updated `ChatMessage.jsx`.
- **CSS**: Refactored `chat-sidebar.css` with dedicated styles for Markdown-rendered HTML elements.
- **Core**: Refined `datamachine_get_default_scheduler_intervals()` to focus on recurring tasks while maintaining tool-level support for manual/one-time execution.

## [0.8.9] - 2026-01-04

### Added
- **Ephemeral Workflows** - Support for temporary workflows that execute without database persistence, utilizing sentinel values and dynamic snapshots.
- **Expanded Scheduling Intervals** - Added high-frequency and periodic intervals: `every_5_minutes`, `every_2_hours`, `every_4_hours`, `qtrdaily`, and `twicedaily`.
- **Chat Tool UI Enhancements** - New `ToolMessage.jsx` component for better AI tool interaction feedback and expanded interval support in `CreateFlow`/`UpdateFlow` tools.

### Improved
- **Batch Pipeline Creation** - Enhanced `PipelineManager::createWithSteps()` for atomic creation of pipelines with multiple predefined steps and flows.
- **Engine Execution Cycle** - Standardized on a robust four-action cycle (`run_now` → `execute_step` → `schedule_next` → `run_later`) for both database and ephemeral workflows.
- **REST API Capabilities** - Refactored `Execute` endpoint to support complex ephemeral workflow payloads and provided better job status feedback.
- **Settings UI Reliability** - Added defensive checks for API key rendering and improved AI provider key synchronization.
- **Testing Infrastructure** - Adjusted PHPUnit and Polyfills dependencies to v9.6 and v2.0 respectively for better environment compatibility.

### Technical Details
- **Engine**: Implemented job snapshots in `EngineData` to ensure configuration consistency during long-running background jobs.
- **Scheduling**: Centralized interval definitions in `datamachine_get_default_scheduler_intervals()` with filter support.
- **Documentation**: Comprehensive updates to core system guides (engine-execution.md, ephemeral-workflows.md) to reflect the standardized execution cycle and ephemeral support.
- **API**: Enhanced `inc/Api/Execute.php` with ephemeral workflow generation logic and better error handling.

## [0.8.8] - 2026-01-04

### Changed
- **Settings UI Optimization** - Simplified AI provider API key configuration by reverting masking in the React frontend while maintaining server-side security.
- **Autoloading Refactor** - Removed manual file loading in `composer.json` in favor of standardized PSR-4 autoloading for improved performance and cleaner dependency management.
- **Composer Configuration** - Updated Composer settings and scripts for better development workflow.

### Fixed
- **Testing Bootstrap** - Enhanced `tests/bootstrap.php` with improved mock functions and environment definitions to ensure consistent unit testing across environments.

## [0.8.7] - 2026-01-04

### Added
- **AI Provider Key Masking** - Implemented server-side masking for AI provider API keys in the Settings API to improve security.
- **Key Status Feedback** - Added visual "Saved" badges and improved "Clear" functionality for API keys in the Settings UI.
- **WP-Unit Testing Suite** - Integrated `wp-phpunit/wp-phpunit` and standard WordPress test bootstrap for better automated testing.

### Improved
- **Settings UI Robustness** - Improved API key management with better visibility toggling and validation logic to prevent accidental masking overrides.
- **Dependency Management** - Upgraded `chubes4/ai-http-client` to v2.0.9 for improved HTTP handling.

### Technical Details
- **API Security**: Refactored `inc/Api/Settings.php` to mask keys before sending to frontend and handle masked inputs during updates.
- **UI Components**: Enhanced `inc/Core/Admin/Settings/assets/react/components/tabs/ApiKeysTab.jsx` with status indicators and improved interaction states.
- **Testing Infrastructure**: Added `bin/install-wp-tests.sh`, `tests/bootstrap.php`, and `phpunit.xml.dist` for WordPress-native testing.

## [0.8.6] - 2026-01-03

### Added
- **Handler Defaults System** - Implemented a global configuration system for handler settings, allowing users to define default values across all flows.
- **New AI Chat Tools** - Added `GetHandlerDefaults` and `SetHandlerDefaults` tools for agent-led configuration management.
- **Jobs React Page** - Completed migration of the Jobs management interface to React, featuring real-time job status monitoring and improved filtering.
- **Settings React Page** - Migrated the main Settings interface to React, including consolidated AI provider management and tool toggle controls.

### Improved
- **Chat Agent Decisiveness** - Refined `ChatAgentDirective` to promote a more decisive, "ACT FIRST" personality for faster workflow configuration.
- **API Metadata** - Enhanced Step Types and Settings endpoints to provide enriched metadata (handler counts, provider keys) for the new React UI.
- **Chat Message Structure** - Standardized user message objects in `Chat.php` with explicit type markers for better frontend rendering.
- **Tool UI Discovery** - Added handler count metadata to Step Types API to improve step selection guidance in the UI.

### Technical Details
- **UI Migration**: Replaced legacy vanilla JS and CSS in `inc/Core/Admin/Pages/Jobs/` and `inc/Core/Admin/Settings/` with modern React components.
- **Core Services**: Integrated `HandlerService` and `StepTypeService` more deeply into the API layer for consistent data resolution.
- **Scheduling**: Refactored `UpdateFlow` chat tool to support a unified `schedule` parameter with interval validation.

## [0.8.5] - 2026-01-04

### Added
- **Chat API Validation** - Added strict provider and model validation to the Chat REST API.
- **AI Default Fallbacks** - Implemented automatic fallbacks to system-default provider and model settings in the chat endpoint.

### Improved
- **AI Architecture Roadmap** - Updated migration documentation to reflect a temporary pause in `wp-ai-client` integration due to dynamic API key requirements.
- **Dependency Management** - Upgraded `chubes4/ai-http-client` to v2.0.8.

### Technical Details
- **Chat API**: Enhanced `inc/Api/Chat/Chat.php` with sanitized provider/model extraction and `WP_Error` feedback for missing configurations.
- **Migration**: Updated `WP-AI-CLIENT-MIGRATION.md` with critical blocker details regarding custom storage locations.

## [0.8.4] - 2026-01-03

### Added
- **New AI Chat Tools** - Expanded agent capabilities with four new specialized tools:
  - `ReadLogs` - Allows AI agent to retrieve and analyze execution logs for debugging.
  - `ManageLogs` - Enables agent to clear logs and manage log levels.
  - `SearchTaxonomyTerms` - Facilitates discovery of existing WordPress terms for better workflow configuration.
  - `CreateTaxonomyTerm` - Allows agent to create new terms on-the-fly during workflow setup.
- **Enhanced Logging System** - Centralized logging in the `Step` base class that automatically injects `job_id`, `pipeline_id`, and `flow_id` context into all step-related logs.

### Improved
- **Log Filtering API** - Added support for filtering log content by `pipeline_id` and `flow_id` in the REST API and `LogsManager`.
- **UI State Management** - Implemented optimistic updates for log clearing and a visual "Copied!" feedback state for the log copy button.
- **Agent Intelligence** - Updated `ChatAgentDirective` with improved guidance for taxonomy discovery and management.
- **Code Consistency** - Refactored `FetchStep` and `WordPress` handlers to use the improved centralized logging system.

### Technical Details
- **New Chat Tools**: `inc/Api/Chat/Tools/ReadLogs.php`, `inc/Api/Chat/Tools/ManageLogs.php`, `inc/Api/Chat/Tools/CreateTaxonomyTerm.php`, `inc/Api/Chat/Tools/SearchTaxonomyTerms.php`.
- **API Enhancements**: `LogsManager::getContent()` and `GET /logs/content` now accept `pipeline_id` and `flow_id` parameters.
- **Log Context**: Logging now automatically extracts context from `engine->getJobContext()`.

## [0.8.3] - 2026-01-03

### Added
- **New AI Chat Tools** - Expanded agent capabilities with four new specialized tools:
  - `ReadLogs` - Allows AI agent to retrieve and analyze execution logs for debugging.
  - `ManageLogs` - Enables agent to clear logs and manage log levels.
  - `SearchTaxonomyTerms` - Facilitates discovery of existing WordPress terms for better workflow configuration.
  - `CreateTaxonomyTerm` - Allows agent to create new terms on-the-fly during workflow setup.
- **Enhanced Logging System** - Centralized logging in the `Step` base class that automatically injects `job_id`, `pipeline_id`, and `flow_id` context into all step-related logs.

### Improved
- **Log Filtering API** - Added support for filtering log content by `pipeline_id` and `flow_id` in the REST API and `LogsManager`.
- **UI State Management** - Implemented optimistic updates for log clearing and a visual "Copied!" feedback state for the log copy button.
- **Agent Intelligence** - Updated `ChatAgentDirective` with improved guidance for taxonomy discovery and management.
- **Code Consistency** - Refactored `FetchStep` and `WordPress` handlers to use the improved centralized logging system.

### Technical Details
- **New Chat Tools**: `inc/Api/Chat/Tools/ReadLogs.php`, `inc/Api/Chat/Tools/ManageLogs.php`, `inc/Api/Chat/Tools/CreateTaxonomyTerm.php`, `inc/Api/Chat/Tools/SearchTaxonomyTerms.php`.
- **API Enhancements**: `LogsManager::getContent()` and `GET /logs/content` now accept `pipeline_id` and `flow_id` parameters.
- **Log Context**: Logging now automatically extracts context from `engine->getJobContext()`.

## [0.8.2] - 2026-01-03

### Added
- **Chat Persistence Architecture** - Implemented conversation retrieval logic to maintain chat state across page refreshes.
- **useChatQueryInvalidation Hook** - New React hook for automatic TanStack Query cache invalidation when AI tools modify system state.
- **REST Chat Retrieval** - New `GET /chat/{session_id}` endpoint for fetching historical conversation turns.

### Improved
- **Chat Session Management** - Removed 24-hour expiration from `ChatDatabase` to support long-running development sessions.
- **UI Synchronization** - Enhanced chat sidebar with prioritized reloading and query invalidation for better workflow continuity.

### Technical Details
- **New Core File**: `inc/Core/Admin/Pages/Pipelines/assets/react/hooks/useChatQueryInvalidation.js`
- **Session Continuity**: Chat sessions now persist indefinitely in the database until manual deletion.
- **Data Retrieval**: Integrated `retrieve_session()` method into `Chat` REST API class.

## [0.8.1] - 2026-01-03

### Added
- **Cache Management Service** - New `CacheManager` class for centralized, cross-system cache invalidation.
- **Lazy Tool Resolution** - Implemented lazy loading for AI tool definitions to prevent WordPress 6.7+ translation timing issues.
- **Dynamic Invalidation Hooks** - Added `datamachine_handler_registered` and `datamachine_step_type_registered` actions for real-time cache syncing.

### Improved
- **Service Layer Caching** - Integrated high-performance caching into `HandlerService`, `StepTypeService`, and `HandlerDocumentation` (2x faster discovery).
- **Chat Context Awareness** - Enhanced AI chat endpoint with `selected_pipeline_id` payload, allowing agents to understand UI state.
- **Tool Registration Pattern** - Updated `ToolRegistrationTrait` and all chat tools to support callable definitions for lazy evaluation.
- **Documentation Utility** - Optimized `HandlerDocumentation` with internal caching and slug-based invalidation detection.

### Technical Details
- **New Core File**: `inc/Services/CacheManager.php`
- **Lazy Loading**: Tool definitions are now resolved only when first accessed, ensuring translations are loaded.
- **Context Injection**: `selected_pipeline_id` passed to `ChatPipelinesDirective` for prioritized inventory awareness.

## [0.8.0] - 2026-01-03

### Added
- **Integrated Chat Sidebar** - New React-based AI chat interface embedded directly into the Pipeline Builder for real-time conversational workflow assistance.
- **React Logs Interface** - Complete migration of the Logs management page to a modern React architecture with improved filtering and performance.
- **Step Type Registration Trait** - Introduced `StepTypeRegistrationTrait` to standardize registration for AI, Fetch, Publish, and Update steps.
- **AI Agent Context & Types** - New `AgentContext` and `AgentType` classes for managing specialized AI personalities and execution contexts.
- **Shared Admin UI** - Consolidated React components and styles into `/inc/Core/Admin/shared/` for cross-page reusability.

### Improved
- **Service Layer Consistency** - Refined `PipelineManager` and `PipelineStepManager` with standardized patterns and error handling.
- **Webpack Configuration** - Updated to support multiple React entry points (Pipelines and Logs).
- **Log Management** - Enhanced `LogsManager` and `Logs` API for better filtering and retrieval of execution records.

### Changed
- **Step Architecture Refactoring** - Removed individual filter classes for core steps in favor of trait-based registration.
- **Migration Roadmap** - Updated `WP-AI-CLIENT-MIGRATION.md` to target v0.9.0 for native AI client integration.

### Removed
- **Legacy Logs Assets** - Deleted legacy `admin-logs.js` and associated PHP template logic.
- **Step Filter Classes** - Removed `AIStepFilters`, `FetchStepFilters`, `PublishStepFilters`, and `UpsertStepFilters`.

## [0.7.1] - 2026-01-02

### Added
- **AI Context Enrichment** - Enhanced `ChatPipelinesDirective` to include flow summaries (ID, name, and active handlers) in the pipeline inventory, enabling the agent to learn from established configuration patterns.
- **Centralized Default Application** - Added `HandlerService->applyDefaults()` to provide a single source of truth for merging handler schema defaults with configuration.

### Improved
- **Chat Agent Directive** - Refined `ChatAgentDirective` with a focus on architecture-aware guidance, emphasizing handler roles and documented configuration patterns.
- **Flow Update Consistency** - Refactored `FlowStepManager` and `Flows` API to utilize the centralized default application logic, ensuring consistent configuration state across all entry points.
- **Classmap Cleanup** - Removed legacy/unused tool entries from `composer.json` to streamline the classloader.

### Technical Details
- **New Service Method**: Added `applyDefaults(string $handler_slug, array $config)` to `inc/Services/HandlerService.php`.
- **Logic Consolidation**: Removed `merge_handler_defaults()` from `inc/Api/Flows/Flows.php` in favor of `HandlerService`.
- **Directive Updates**: Significant content revision in `inc/Api/Chat/ChatAgentDirective.php` and context expansion in `inc/Api/Chat/ChatPipelinesDirective.php`.

## [0.7.0] - 2026-01-02

### Added
- **Modular AI Directive System** - Complete overhaul of AI system prompts into a modular architecture using `DirectiveInterface`, `DirectiveRenderer`, and `DirectiveOutputValidator`
- **Service Layer Expansion** - Migrated `AuthProviderService` and `StepTypeService` to the OOP services layer for better performance and maintainability
- **ChatPipelinesDirective** - New specialized directive for handling pipeline-related context in AI conversations
- **Cross-Pipeline Flow Copying** - (v0.6.25) Implemented advanced flow duplication between different pipelines with automatic step mapping

### Improved
- **AI Architecture** - Decoupled directive logic from monolithic strings into dedicated classes, improving agent reliability and prompt consistency
- **PromptBuilder** - Updated to utilize the new modular directive rendering engine
- **Service Layer Performance** - Enhanced `HandlerService`, `PipelineManager`, and `PipelineStepManager` with standardized patterns
- **API Response Standardization** - Unified response formats across Chat, Auth, Execute, and Flows endpoints

### Technical Details
- **New Core Components**: `inc/Engine/AI/Directives/DirectiveInterface.php`, `inc/Engine/AI/Directives/DirectiveRenderer.php`, and `inc/Engine/AI/Directives/DirectiveOutputValidator.php`
- **New Directives**: Added `inc/Api/Chat/ChatPipelinesDirective.php` for conversational pipeline management
- **New Services**: Migrated `inc/Services/AuthProviderService.php` and `inc/Services/StepTypeService.php`
- **Plan Update**: Updated `WP-AI-CLIENT-MIGRATION.md` to target v0.8.0 for native AI client integration

## [0.6.25] - 2026-01-02

### Added
- **Cross-Pipeline Flow Copying** - Implemented advanced flow duplication that allows copying flows between different pipelines, with automatic step mapping and compatibility validation
- **CopyFlow Chat Tool** - New AI tool enabling the chat agent to perform complex flow copies with configuration overrides and schedule customization
- **Step Configuration Overrides** - Support for overriding handler settings and user messages during the flow copy process, enabling rapid creation of variations

### Improved
- **FlowManager Service** - Enhanced with `copyToPipeline()` method and internal mapping logic for robust flow duplication
- **Pipeline Compatibility Validation** - Added systematic checks to ensure source and target pipelines have matching step structures before allowing cross-pipeline copies

### Technical Details
- **New Tool**: Added `inc/Api/Chat/Tools/CopyFlow.php` for conversational flow duplication
- **Service Enhancement**: Refactored `inc/Services/FlowManager.php` to support cross-pipeline logic and configuration remapping
- **Validation Logic**: Implemented `validatePipelineCompatibility()` to ensure structural alignment between pipelines

## [0.6.24] - 2026-01-02

### Added
- **Strict Handler Configuration Validation** - Implemented automated schema-based validation for AI tools (`ConfigureFlowSteps`), rejecting unknown `handler_config` fields to improve agent reliability
- **Enhanced AI Tool Documentation** - Refactored `HandlerDocumentation` utility to include field types and descriptions in tool definitions, providing AI agents with better context for parameter selection

### Improved
- **AI Directives** - Updated `ChatAgentDirective` with refined guidance on pattern-based discovery, instructing agents to query existing flows before creating new workflows
- **Tool Logic** - Enhanced `ConfigureFlowSteps` and `CreateFlow` tool descriptions to emphasize pattern discovery and schema compliance

### Technical Details
- **Validation Logic**: Added `validateHandlerConfig()` method to `inc/Api/Chat/Tools/ConfigureFlowSteps.php` for real-time parameter checking
- **Documentation Refactoring**: Updated `inc/Api/Chat/Tools/HandlerDocumentation.php` to parse and format field types and truncated descriptions
- **Directive Updates**: Refined "Discovery" and "Configuration" sections in `inc/Api/Chat/ChatAgentDirective.php`

## [0.6.23] - 2025-12-30

### Added
- **HandlerService** - New centralized service for handler discovery, validation, and lookup across the plugin, improving architectural consistency and reliability
- **Atomic CreateFlow Configurations** - Enhanced the `CreateFlow` AI tool to support optional `step_configs` during flow creation, enabling the AI to create and fully configure a flow in a single step

### Improved
- **AI Tool Performance** - Optimized `CreateFlow` tool to utilize `FlowStepManager` and `HandlerService` for more robust step-level configuration and validation

### Technical Details
- **New Service Layer Component**: Added `inc/Services/HandlerService.php` to centralize handler-related business logic
- **Tool Logic Refactoring**: Updated `inc/Api/Chat/Tools/CreateFlow.php` to support complex object parameters for atomic flow setup
- **Atomic Configuration**: AI agents can now provide `handler_slug`, `handler_config`, and `user_message` for multiple steps during `create_flow` tool calls

## [0.6.22] - 2025-12-26

### Changed
- **TaxonomyHandler Logging Simplification** - Removed unnecessary `logTaxonomyOperation()` method and replaced with direct `do_action('datamachine_log', ...)` calls for cleaner code

### Technical Details
- **Code Simplification**: Eliminated 8 lines by removing intermediate logging method abstraction
- **No Functional Changes**: Logging behavior unchanged; removed unnecessary method wrapper

## [0.6.21] - 2025-12-25

### Improved
- **WordPress Publish Schema Documentation** - Enhanced content field description in WordPress publish handler schema to clarify that source URL attribution and images are handled automatically by the system

### Technical Details
- **Schema Clarity**: Updated field description to prevent duplicate attribution or image handling in AI-generated content
- **WordPress Publish Handler**: Single line modified in schema definition for improved user/developer understanding

## [0.6.20] - 2025-12-25

### Fixed
- **Pipeline Step Configuration** - Fixed AI provider property names from `ai_provider`/`ai_model` to `provider`/`model` in PipelineStepCard inline editing
- **Mutation Pattern** - Migrated ConfigureStepModal from direct API call to useUpdateSystemPrompt mutation for proper React Query integration
- **Modal Success Callback** - Added onSuccess prop propagation to ModalManager baseProps for consistent modal callback handling

### Improved
- **Tool Selection Logic** - Removed unnecessary `configured` check from AIToolsSelector, now only filters by `globally_enabled`
- **Code Cleanliness** - Removed unused `useRef` import from ConfigureStepModal
- **Success Callback Handling** - Simplified ConfigureStepModal success callback to remove redundant onSuccess check

### Technical Details
- **React Query Pattern**: ConfigureStepModal now uses mutation with automatic cache invalidation
- **Data Contract Consistency**: Fixed property name mismatch in PipelineStepCard inline editing
- **Code Changes**: 3 React components modified with improved mutation patterns and cleaner code

## [0.6.19] - 2025-12-24

### Changed
- **WordPress Publishing Simplification** - Removed content sanitization methods for duplicate prevention (reverts v0.6.18 approach)
  - Removed `stripDuplicateSourceAttribution()` and `stripFeaturedImageFromContent()` from WordPressPublishHelper
  - Simplified WordPress publish handler to rely on standard WordPress content sanitization
  - Fixed indentation in WordPress publish handler

### Fixed
- **PHP Requirement Documentation** - Corrected PHP requirement from 8.0 to 8.2 across all documentation files
- **Version Inconsistencies** - Updated composer.json version from 0.6.13 to current 0.6.19

### Technical Details
- **Code Reduction**: -101 lines removed from WordPressPublishHelper.php
- **Simplification**: Content attribution and image handling now managed through standard WordPress sanitization only

## [0.6.18] - 2025-12-23

### Improved
- **WordPress Publishing Duplication Prevention** - Added content sanitization to prevent duplicate source attribution and featured image references when AI-generated content is published
  - Removes AI-generated source links before system adds its own attribution
  - Removes featured image references from content (figure blocks, img tags, markdown images)
  - Cleaner published content without redundant elements

### Fixed
- **AI Step Configuration Loading State** - Fixed race condition where AI step form could initialize before tools data finished loading
  - Added `isLoadingTools` state tracking to ConfigureStepModal
  - Form now waits for both providers and tools data before resetting
  - Dropdowns properly disabled during async data loading

### Technical Details
- **WordPressPublishHelper**: Added `stripDuplicateSourceAttribution()` with comprehensive regex patterns for duplicate detection
- **WordPressPublishHelper**: Added `stripFeaturedImageFromContent()` to prevent image duplication in published content
- **ConfigureStepModal**: Enhanced useEffect with loading state checks to prevent premature form initialization

## [0.6.17] - 2025-12-23

### Improved
- **OAuth2 Token Exchange Headers** - Enhanced OAuth2Handler to support custom HTTP headers during token exchange (required for Reddit OAuth authentication which uses Basic Auth instead of standard Authorization header)

### Technical Details
- **OAuth2Handler::exchange_token()**: Added custom header extraction and merging logic, allowing providers to override default Accept/Content-Type headers via `params['headers']` parameter
- **Reddit OAuth Support**: Enables proper token exchange for Reddit OAuth provider which requires Basic Authentication header
- **Backward Compatibility**: Default headers maintained for existing OAuth2 providers; custom headers only used when explicitly provided

## [0.6.16] - 2025-12-23

### Improved
- **OAuth Authentication Security** - OAuth authorization URL now fetched from REST API before opening popup to ensure proper server-side state parameter generation
- **OAuth Authentication UX** - Added loading state with "Connecting..." indicator during OAuth URL fetch
- **File Cleanup Scheduling Reliability** - Changed from `init` hook to `action_scheduler_init` hook for more consistent scheduling

### Fixed
- **AI Providers Tab** - Fixed variable name in label `for` attribute causing incorrect HTML ID references

### Technical Details
- **OAuthPopupHandler Component**: Now calls `/auth/{handler_slug}/oauth-url` endpoint before opening popup, ensuring state parameter is created server-side
- **Security Enhancement**: Server-side OAuth URL generation improves CSRF protection consistency
- **Error Handling**: Added try/catch block for OAuth URL fetch with proper error callback

## [0.6.15] - 2025-12-23

### Improved
- **OAuth State Generation** - Replaced WordPress nonces with cryptographically secure random bytes for OAuth 2.0 state parameter generation
  - Changed `create_state()` from `wp_create_nonce()` to `bin2hex(random_bytes(32))` for stronger cryptographic security
  - Updated `verify_state()` to remove nonce verification, now validates directly against transient storage with hash_equals()
  - Improved protection against CSRF attacks in OAuth callback flows across all OAuth2 providers

### Technical Details
- **Security Enhancement**: cryptographically secure 64-character hexadecimal state values (256-bit entropy) vs WordPress nonce limitations
- **OAuth Providers**: Applies to Google Sheets, Reddit, Facebook, and Threads OAuth authentication flows
- **Validation**: Simplified state verification logic with direct transient comparison and timing-attack safe hash_equals()
- **Code Change**: 2 lines modified in OAuth2Handler.php for cleaner, more secure OAuth state management

## [0.6.14] - 2025-12-23

### Improved
- **OAuth Handler Refactoring** - Removed duplicate OAuth state validation code from individual handler callback methods
  - Centralized state verification now handled entirely by OAuth2Handler::handle_callback()
  - Eliminated redundant state parameter validation across GoogleSheets, Reddit, Facebook, and Threads handlers
  - Added proper PHPCS suppression comments explaining OAuth state parameter provides CSRF protection

### Technical Details
- **Code Reduction**: Removed ~30 lines of duplicate validation code from 4 OAuth handler files
- **Security**: CSRF protection maintained through centralized OAuth2Handler state verification
- **Architecture**: Cleaner separation of concerns with OAuth2Handler managing state validation logic
- **Handler Updates**: GoogleSheetsAuth, RedditAuth, FacebookAuth, ThreadsAuth simplified to delegate callback handling

## [0.6.13] - 2025-12-23

### Added
- **Plugin Activation Redirect** - Users are automatically redirected to the Data Machine admin page after plugin activation for improved onboarding experience
- Smart redirect handling that skips bulk/network activation to prevent disruption

### Technical Details
- **New Function**: `datamachine_activation_redirect()` handles activation redirect with proper transient management
- **UX Enhancement**: 30-second transient timeout ensures redirect only happens immediately after activation
- **Safety Checks**: Bulk/network activation detection prevents unwanted redirects

## [0.6.12] - 2025-12-20

### Improved
- **Scheduler Group Migration**: Updated Action Scheduler group from `'datamachine'` to `'data-machine'` across all scheduled actions for WordPress.org compliance
- **Flow Re-scheduling on Activation**: Added comprehensive flow re-scheduling logic in plugin activation to automatically resume scheduled flows after plugin reactivation or updates
- **Plugin Activation Enhancements**: Enhanced `datamachine_activate_plugin()` with improved documentation and safety checks for flow re-scheduling operations
- **Code Cleanup**: Removed redundant HTTP filter logic and streamlined code in DataMachineFilters.php

### Technical Details
- **New Functions**: `datamachine_activate_scheduled_flows()` handles re-scheduling of recurring and one-time flows with error handling for fresh installs
- **Action Scheduler**: Updated hook group references to `'data-machine'` for proper scheduled action management
- **Logging**: Added info-level logging for flow re-scheduling operations
- **Safety Checks**: Added checks to prevent re-scheduling on fresh installs without existing flows

## [0.6.11] - 2025-12-20

### Added
- **Flow Re-scheduling on Activation** - Automatically re-schedules all flows with non-manual scheduling intervals when plugin is activated, ensuring workflows resume after plugin reactivation or updates

### Improved
- **Plugin Activation** - Enhanced `datamachine_activate_plugin()` with comprehensive documentation and flow re-scheduling logic
- **Scheduler Reliability** - Added safety checks and logging for flow re-scheduling operations

### Technical Details
- **New Functions**: `datamachine_activate_scheduled_flows()` handles re-scheduling of recurring and one-time flows on activation
- **Interval Support**: Handles all scheduling intervals (every_5_minutes, hourly, every_2_hours, every_4_hours, qtrdaily, twicedaily, daily, weekly)
- **Logging**: Added logging for re-scheduling operations
- **Backward Compatibility**: Gracefully handles fresh installs and deployments without existing flows

## [0.6.10] - 2025-12-20

### Improved
- **React Query Cache Consistency**: Fixed systematic query invalidation issues across pipeline step mutations (add, delete, reorder) to maintain cache coherency when pipelines and flows are modified
- **Pipeline Creation UX**: Enhanced `useCreatePipeline` hook with callback support, enabling automatic pipeline selection after creation without manual state management
- **Code Cleanliness**: Removed unused React hooks and API calls (`useFlow`, `usePipeline`, `fetchFlow`) that were no longer serving any purpose in the application
- **Plugin Uninstallation**: Added comprehensive cleanup of plugin-generated directories during uninstall (datamachine-files/ and datamachine-logs/ in uploads folder)
- **Mutation Architecture**: Improved separation of concerns by moving state updates from component callbacks to mutation `onSuccess` handlers

### Changed
- **Query Invalidation Patterns**: Consolidated single-pipeline queries to full pipeline list invalidation for more predictable cache behavior across all step-related mutations
- **Callback Handling**: Migrated from manual result handling in components to mutation option callbacks for cleaner, more maintainable code patterns
- **Plugin Cleanup**: Enhanced uninstall.php with recursive directory deletion helper and proper file cleanup sequence

### Fixed
- **Cache Invalidation**: Fixed `useAddPipelineStep`, `useDeletePipelineStep`, and `useReorderPipelineSteps` mutations to properly invalidate both pipelines and flows queries
- **Flow Execution**: Removed unnecessary queryClient invalidation in `useRunFlow` that was invalidating non-existent single flow query
- **Plugin Hygiene**: Added proper cleanup of temporary files and logs directory when plugin is uninstalled

### Technical Details
- **React Query**: Query invalidation now uses consistent patterns across all pipeline-related mutations
- **Mutations**: Enhanced `useCreatePipeline` to accept options object for better extensibility and callback support
- **Cleanup**: New `datamachine_recursive_delete()` function in uninstall.php handles nested directory removal safely
- **Code Reduction**: Removed ~30 lines of unused hook and query code
- **Architecture**: Improved component callback patterns following React best practices for mutation handling

## [0.6.9] - 2025-12-20

### Improved
- **WordPress.org Plugin Repository Compliance**: Standardized text domain from `'datamachine'` to `'data-machine'` across entire codebase (~80 files, 200+ occurrences) to align with plugin slug requirement
- **Database Security Hardening**: Refactored `JobsOperations::get_jobs_for_list_table()` to use WordPress prepared statement parameters (`%i` for table names) instead of manual validation logic
- **Plugin Architecture**: Updated plugin filename from `datamachine.php` to `data-machine.php` for proper WordPress directory compatibility
- **Source Code Documentation**: Added comprehensive "Source Code" section in readme.txt documenting React admin interface location, build instructions, and dependencies

### Changed
- **Plugin Filename**: Main plugin file renamed from `datamachine.php` to `data-machine.php` for WordPress.org compliance (existing installations should verify plugin activation after update)
- **Build Process**: Updated build.sh to reference new plugin filename and produce `data-machine.zip` output
- **Action Scheduler**: Updated hook group references from `'datamachine'` to `'data-machine'` for proper scheduled action cleanup

### Technical Details
- **Text Domain Migration**: Updated 80+ PHP files including API classes, admin pages, settings UI, fetch/publish/update handlers, OAuth providers, and service managers
- **Database Query Security**: Eliminated manual orderby/order validation in favor of explicit prepared queries for each allowed column (j.pipeline_id, j.flow_id, j.status, j.completed_at, p.pipeline_name, f.flow_name)
- **Code Quality**: Added proper phpcs directives (WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL) for standards compliance in database operations
- **Build Validation**: Enhanced build.sh to validate essential files exist and development files are properly excluded from production package

## [0.6.8] - 2025-12-19

### Improved
- **AI Tool Response Architecture**: Refactored success message handling from filter-based system to direct tool-provided messages for better performance and structure
- **Conversation Manager**: Enhanced response formatting with key identifier extraction (flow IDs, pipeline IDs, post IDs) for clearer AI agent feedback
- **CreateFlow Tool**: Added duplicate flow detection to prevent creation of flows with identical names in the same pipeline

### Technical Details
- **Code Changes**: Removed filter-based message handlers across 4 global AI tools, consolidated message logic in ConversationManager
- **Performance**: Eliminated WordPress filter overhead in tool success message processing
- **Architecture**: Simplified tool response handling while maintaining backward compatibility

## [0.6.7] - 2025-12-17

### Improved
- **Fetch Handler Consistency**: Standardized empty response handling across all fetch handlers to return consistent empty arrays
- **API Documentation**: Updated processed-items API documentation to use "deduplication tracking" terminology for better clarity
- **React Component Reliability**: Added type-safe ID comparison utilities to prevent type coercion bugs in React components
- **Version Number Consistency**: Fixed inconsistent version numbers across plugin files and documentation

### Fixed
- **Type Safety**: Implemented ID utility functions (`isSameId`, `includesId`, `normalizeId`) to handle string/number ID comparisons reliably
- **Component Updates**: Updated FlowCard, FlowSteps, PipelineCheckboxTable, and flows query components to use type-safe ID utilities

### Technical Details
- **Code Cleanup**: Standardized empty array returns in GoogleSheetsFetch and WordPressAPI handlers
- **Documentation**: Comprehensive API documentation updates for deduplication tracking endpoints
- **React Improvements**: New utils/ids.js utility file with type-safe ID comparison functions

## [0.6.6] - 2025-12-16

### Improved
- **Deduplication Tracking**: Renamed "ProcessedItems" endpoints to "Deduplication Tracking" throughout documentation for better clarity
- **Fetch Handler Consistency**: Standardized empty response handling across GoogleSheets and WordPressAPI fetch handlers
- **API Settings Display**: Updated FlowSteps API to use improved handler settings display method for better configuration management

### Technical Details
- **Documentation**: Updated API documentation to use consistent "deduplication tracking" terminology
- **Code Cleanup**: Removed inconsistent empty array returns in fetch handler methods
- **API Enhancement**: Improved handler settings retrieval in flow step configuration endpoints

## [0.6.5] - 2025-12-16

### Changed
- **License Update**: Changed project license from proprietary to GPL-2.0-or-later for open-source compatibility
- **PHP Version Requirement**: Increased minimum PHP version from 8.0 to 8.2 for improved performance and features
- **Dependency Updates**: Updated composer dependencies including TwitterOAuth (^7.0 → ^8.1), PHPUnit (^10.0 → ^12.0), and WordPress stubs (^6.8 → ^6.9)
- **Node.js Dependencies**: Minor updates to @wordpress/scripts (^31.0.0 → ^31.1.0) and React Query (5.90.10 → 5.90.12)
- **File Repository Architecture**: Enhanced file cleanup directory naming to include flow ID for better isolation
- **Fetch Handler Refactoring**: Simplified base FetchHandler by removing unused successResponse() and emptyResponse() helper methods
- **Handler Compatibility**: Updated GoogleSheets and Reddit fetch handlers to use direct array returns instead of removed helper methods

### Technical Details
- **Code Reduction**: -19 lines from FetchHandler refactoring
- **Compatibility**: PHP 8.2+ now required; existing PHP 8.0/8.1 installations must upgrade
- **Security**: Updated dependencies address potential vulnerabilities in older versions

## [0.6.4] - 2025-12-15

### Added
- **Optimistic UI Updates**: Added optimistic updates and reconciliation logic for flow execution in FlowCard component

### Improved
- **React Query Integration**: Refactored flow components to use query hooks instead of direct API calls
- **Flow Execution UX**: Enhanced flow execution with queued status display and automatic result reconciliation
- **API Documentation**: Synchronized auth.md and handlers.md with actual response structures and authentication metadata
- **Code Quality**: Cleaned up excessive comments and improved prop handling across flow components

### Fixed
- **Stable Tag**: Updated README.md stable tag to reflect current version 0.6.3

## [0.6.3] - 2025-12-15

### Improved
- **React Components**: Code cleanup and refactoring in flow-related components (FlowCard, FlowStepHandler, FlowsSection)
- **Code Quality**: Removed excessive comments, improved prop handling, and fixed linting issues

## [0.6.2] - 2025-12-14

### Fixed
- **Build Process**: Fixed version extraction in build.sh to automatically parse from plugin file headers instead of requiring manual setting
- **Pipeline UI**: Fixed type consistency issues in React components where pipeline ID comparisons failed due to string/number mismatches

### Added
- **Optimistic Updates**: Added optimistic UI updates for pipeline creation providing immediate feedback while API requests process
- **Debug Logging**: Added debug logging to AI conversation loop for tool call execution and results tracking

### Improved
- **AI Chat Agent**: Enhanced chat agent directive with action bias guidance, configuration section, and improved context understanding
- **UI State Management**: Improved pipeline selection state handling with better null checking and string normalization

## [0.6.1] - 2025-12-10

### Added
- **AuthenticateHandler Chat Tool** - New conversational tool for managing handler authentication via natural language
  - Actions: list (all statuses), status (specific handler), configure (save credentials), get_oauth_url (OAuth providers), disconnect
  - Security-aware design with warnings about credential visibility in chat logs
- **OAuth URL REST Endpoint** - New `GET /auth/{handler_slug}/oauth-url` for programmatic OAuth URL retrieval
- **Config Status in Auth Responses** - Auth status now returns masked credential indicators for better UX

### Enhanced
- **OAuth Authentication Modal** - Added "Change API Configuration" button for connected handlers, improved form visibility management
- **Handler Registration** - Added `auth_provider_key` metadata for flexible handler/auth provider mapping
- **Social Media Handlers** - Fixed auth provider key registration for Twitter, Facebook, Threads, and Bluesky

### Improved
- **FileCleanup Architecture** - Replaced `wp_delete_directory()` with native PHP recursive deletion for better cross-platform reliability

### Removed
- **Redundant OAuth Filter** - Removed `datamachine_oauth_url` filter (functionality moved to REST API)

### Documentation
- Added AuthenticateHandler tool documentation
- Updated Auth API documentation with OAuth URL endpoint

## [0.6.0] - 2025-12-08

### Milestone Release
- **WordPress Plugin Check Compliance**: Complete code cleanup and modifications to pass WordPress plugin directory standards
- **Testing Phase**: Version prepared for comprehensive testing prior to WordPress.org release

### Enhanced
- **Core Architecture**: Services layer refinements and function name standardization for better code organization
- **API Improvements**: Enhanced Files API with expanded functionality, Jobs API updates, and improved endpoint consistency
- **Chat Tools**: Updated ConfigureFlowSteps tool with improved bulk operations, ExecuteWorkflowTool enhancements, and ApiQuery refinements
- **Database Operations**: Chat database improvements, job operations enhancements, and pipeline data handling updates
- **OAuth System**: Authentication handler updates across Google Sheets, Reddit, Facebook, Threads, and Twitter providers
- **File Management**: Enhanced FileCleanup and RemoteFileDownloader with improved error handling and validation

### Changed
- **Function Naming**: Standardized function names in main plugin file (datamachine_run_datamachine_plugin, datamachine_activate_plugin_defaults)
- **Documentation**: Updated CLAUDE.md to reflect ConfigureFlowSteps tool improvements
- **Admin Interface**: Settings page refinements and UI component updates for better user experience

### Technical Details
- **Code Changes**: 54 files modified with 707 insertions and 691 deletions
- **Architecture**: Maintained backward compatibility while improving code quality and WordPress standards compliance
- **Performance**: Optimized database queries and API operations for better reliability

## [0.5.8] - 2025-12-05

### Security
- Additional package security updates and dependency fixes

### Enhanced
- **RunFlow Tool**: Improved timestamp validation logic for more reliable flow execution scheduling
- **React UI Components**: Added Zustand hydration checks to prevent initialization race conditions
- **State Persistence**: Enhanced UI store with better persistence configuration for cross-session memory

### Fixed
- **Package Version Mismatch**: Corrected package-lock.json version to match current release

## [0.5.7] - 2025-12-05

### Security
- Updated ai-http-client dependency from v2.0.3 to v2.0.7 for security fixes
- Updated node-forge from 1.3.1 to 1.3.3 in package dependencies

### Fixed
- React hydration timing issue in PipelinesApp component that could cause race conditions during initialization

### Documentation
- Added comprehensive AI Directives System documentation
- Added Import/Export System documentation
- Updated version references in documentation

## [0.5.6] - 2025-12-03

### Enhanced
- **ConfigureFlowSteps Tool**: Renamed from ConfigureFlowStep (singular) and enhanced with bulk pipeline-scoped operations for configuring multiple flow steps across all flows in a pipeline
- **FlowStepManager**: Handler configuration updates now merge into existing config instead of replacing, enabling incremental configuration changes
- **AIStep Image Handling**: Improved vision image processing to use engine data as single source of truth for file paths and metadata
- **UI State Persistence**: Added localStorage persistence for selected pipeline in React UI store for cross-session memory

### Added
- **HttpClient Documentation**: Comprehensive documentation for the centralized HTTP client architecture at `/docs/core-system/http-client.md`

### Technical Details
- **Bulk Operations**: ConfigureFlowSteps tool now supports both single-step and pipeline-wide bulk configuration modes
- **Merge Behavior**: Handler config updates use array_merge for incremental changes rather than full replacement
- **UI Enhancement**: Pipeline selection persists across browser sessions using Zustand persist middleware

## [0.5.5] - 2025-12-02

### Fixed
- **Timezone Handling**: Standardized UTC timezone usage across DateFormatter, Chat database, Flows scheduling, and file operations for better cross-timezone compatibility
- **API Parameter Bug**: Fixed pipeline title update endpoint to use correct `pipeline_id` parameter instead of `id`
- **Date Consistency**: Improved GMT timestamp handling using `current_time('mysql', true)` for consistent timezone-aware operations

### Removed
- **DynamicToolProvider.php**: Removed unused abstract base class that was relocated to datamachine-events extension

### Technical Details
- **Timezone Standardization**: All database date operations now use UTC timezone for consistent storage and retrieval
- **API Reliability**: Fixed parameter handling bug in pipeline management endpoints

## [0.5.4] - 2025-12-02

### Removed
- **DynamicToolProvider Base Class** - Removed unused abstract base class from core
  - Pattern relocated to datamachine-events where it's actually used
  - See datamachine-events `DynamicToolParametersTrait` for the active implementation

### Enhanced
- **OAuth Authentication UX**: Added redirect URL display in authentication modals for OAuth providers
- **Handlers API**: Enhanced OAuth provider metadata with callback URL information
- **WordPress Settings**: Improved taxonomy field label formatting in settings handlers

## [0.5.3] - 2025-12-02

### Fixed
- **Date Handling**: Improved timezone-aware date parsing across DateFormatter, Chat database, and Flows scheduling using DateTime instead of strtotime
- **DateFormatter**: Removed inconsistent relative time functionality for consistent absolute date display
- **Session Management**: Enhanced chat session expiration checking with proper error handling for invalid dates
- **Flow Scheduling**: Better timestamp calculations for scheduling intervals with timezone support

### Technical Details
- **Date Consistency**: Standardized DateTime usage with wp_timezone() across core database operations
- **Error Handling**: Added try/catch blocks for invalid date formats in critical paths

## [0.5.2] - 2025-12-02

### Fixed
- **ExecuteWorkflowTool**: Improved REST request error handling for better reliability
- **Flow Scheduling**: Preserve last_run_at and last_run_status when updating schedule configuration
- **Flow Data**: Include last_run_status in flow API responses for better status tracking
- **Date Formatting**: Enhanced display formatting to show status indicators for failed or no-items runs
- **Handler Settings Modal**: Prevent duplicate settings enrichment when handler details load asynchronously
- **Job Status Updates**: Properly update flow last_run_status when jobs complete
- **Pipeline Configuration**: Use array format instead of JSON strings for pipeline_config consistency

### Technical Details
- **Data Contract Consistency**: Standardized pipeline_config as arrays across service layer
- **Error Handling**: Improved REST API error response handling in chat tools
- **UI Reliability**: Fixed race conditions in React modal settings enrichment

## [0.5.1] - 2025-12-01

### Changed
- **ExecuteWorkflow Tool Architecture** - Consolidated modular directory structure into streamlined single-file architecture
  - Removed `ExecuteWorkflow/` subdirectory with 4 separate files (DefaultsInjector, DocumentationBuilder, ExecuteWorkflowTool, WorkflowValidator)
  - Added consolidated `ExecuteWorkflowTool.php` that delegates execution to the Execute API
  - Added shared `HandlerDocumentation.php` utility for dynamic handler documentation generation
- **Data Contract Standardization** - Centralized JSON encoding at database layer
  - Service managers now pass arrays to database operations
  - Database layer exclusively handles JSON encoding via `wp_json_encode()`
  - Eliminated dual-support fallbacks for string vs array input across 6 files
- **ConfigureFlowStep Tool** - Enhanced with dynamic handler documentation in tool description

### Fixed
- **Ephemeral Workflow Execution** - Fixed parameter key from `config` to `handler_config` in Execute API step processing

### Technical Details
- **Code Reduction**: -612 lines from ExecuteWorkflow modular structure
- **Code Addition**: +300 lines for consolidated architecture
- **Net Change**: -645 lines for cleaner, more maintainable codebase
- **Architecture**: Single source of truth for JSON encoding eliminates type ambiguity

## [0.5.0] - 2025-12-01

### Added
- **HttpClient Class** - New centralized HTTP client (`/inc/Core/HttpClient.php`) providing standardized request handling, error management, and logging across all handlers
- **@since 0.5.0** - Added version annotation to HttpClient class documentation

### Changed
- **HTTP Request Architecture** - Complete migration from filter-based HTTP requests to centralized HttpClient usage across all fetch and publish handlers
- **Handler Base Classes** - Updated `FetchHandler` and `PublishHandler` to integrate HttpClient for consistent HTTP operations
- **OAuth and Authentication** - Enhanced OAuth2Handler and provider classes with improved HTTP client integration

### Improved
- **Error Handling** - Standardized HTTP error responses and logging across all external API interactions
- **Code Consistency** - Unified HTTP request patterns eliminating duplication across 16+ handler files
- **Performance** - Optimized HTTP operations with consistent timeout handling and browser simulation capabilities

### Technical Details
- **New File**: +251 lines in HttpClient.php
- **Refactored Files**: 18 handlers updated to use HttpClient
- **Code Reduction**: -114 lines removed from DataMachineFilters.php HTTP filter logic
- **Compatibility**: No breaking changes, fully backward compatible

## [0.4.9] - 2025-11-30

### Enhanced
- **UI Layout Improvements** - Restructured flow header and footer components for better information hierarchy
  - Moved Flow ID display from header title area to footer for cleaner header layout
  - Improved flow card header structure with better action button organization
  - Enhanced FlowHeader and FlowFooter component layouts

### Improved
- **Chat Tool Documentation** - Enhanced RunFlow tool parameter descriptions for clearer immediate vs scheduled execution
  - Improved timestamp parameter documentation to prevent confusion
  - Better tool description clarity for AI agent usage

### Added
- **Comprehensive Chat Tool Documentation** - Created complete documentation for all 8 specialized chat tools
  - AddPipelineStep - Pipeline step management with automatic flow synchronization
  - ApiQuery - REST API discovery and query tool with comprehensive endpoint documentation
  - ConfigureFlowStep - Flow step configuration for handlers and AI messages
  - ConfigurePipelineStep - Pipeline-level AI settings configuration
  - CreateFlow - Flow creation from existing pipelines
  - CreatePipeline - Pipeline creation with optional predefined steps
  - RunFlow - Flow execution and scheduling tool
  - UpdateFlow - Flow property update tool

### Fixed
- **Modal Navigation** - Added "Back to Settings" button option in OAuth authentication modal
- **CSS Layout** - Improved flow header alignment and modal width handling for better responsive design
- **Documentation Version Synchronization** - Updated all version references from v0.4.6 to v0.4.9 across documentation

### Technical Details
- **Documentation**: Added 8 new comprehensive tool documentation files
- **Code Changes**: +15 lines added, -25 lines removed across 10 modified files
- **UI Components**: Enhanced FlowHeader, FlowFooter, and OAuth modal components
- **Compatibility**: No breaking changes, fully backward compatible
- **Components**: Improved React component structure and CSS styling

## [0.4.8] - 2025-11-30

### Enhanced
- **Chat Tools**: Improved CreatePipeline tool with AI step parameter support (provider, model, system_prompt) and clearer flow creation messaging to prevent duplicate flow creation
- **UI Improvements**: Added flow ID display in flow headers for better identification and enhanced flow card layouts with improved header structure
- **API Messaging**: Updated execution success messages for better async operation clarity and job status tracking

### Technical Details
- **Code Changes**: +47 lines for UI enhancements and chat tool improvements
- **Compatibility**: No breaking changes, fully backward compatible
- **Components**: Enhanced FlowHeader and FlowCard React components with better layout and information display

## [0.4.7] - 2025-11-30

### Enhanced
- **AI System Extensibility** - Improved dynamic provider and step type validation across chat and execution APIs
  - Chat API now validates AI providers dynamically using `chubes_ai_providers` filter instead of hardcoded enum
  - Execute API validates step types dynamically using `datamachine_step_types` filter instead of hardcoded array
  - Flow scheduling intervals now use dynamic validation via `datamachine_scheduler_intervals` filter

### Improved
- **PromptBuilder Architecture** - Streamlined directive application process with simplified build method
  - Removed verbose directive tracking and logging for cleaner code execution
  - Maintained core functionality while reducing code complexity
  - Improved performance through reduced overhead in directive processing

### Technical Details
- **Code Reduction**: -31 lines net change in PromptBuilder.php for improved maintainability
- **API Flexibility**: Dynamic validation enables easier extension of providers, step types, and scheduling intervals
- **Architecture**: Enhanced filter-based extensibility for core system components

## [0.4.6] - 2025-11-30

### Removed
- **Centralized Cache System** - Eliminated `inc/Engine/Actions/Cache.php` (329 lines) and `docs/core-system/cache-management.md` (398 lines)
  - Removed Cache action class with granular invalidation patterns
  - Removed cache management documentation and architectural patterns
  - Simplified DataMachineActions.php by removing cache registration

### Changed
- **Architecture Simplification** - Streamlined codebase through distributed caching approach
  - Maintained essential caching in PluginSettings, SiteContext, and EngineData
  - Eliminated centralized cache management in favor of component-level caching
  - Reduced code complexity and maintenance overhead

### Improved
- **Codebase Efficiency** - Net reduction of 1,602 lines across 27 files
  - Simplified database operation files and service managers
  - Consolidated documentation and removed redundant content
  - Enhanced maintainability through architectural simplification

### Technical Details
- **Code Reduction**: -1,602 lines net change across 27 modified files
- **Architecture**: Transition from centralized to distributed caching model
- **Performance**: Maintained caching benefits while reducing system complexity
- **Compatibility**: No breaking changes to APIs or user-facing functionality

## [0.4.5] - 2025-11-30

### Changed
- **ChatAgentDirective** - Simplified system prompt by removing verbose API documentation (-219 lines)
- **Chat Agent UX** - Streamlined directive from detailed handler tables to focused workflow guidance
- **System Prompt Architecture** - Shifted from comprehensive API reference to high-level workflow assistance

### Improved
- **Chat Agent Performance** - Reduced system prompt complexity for better AI agent focus
- **Documentation Separation** - API discovery now handled via `api_query` tool instead of system prompt
- **Maintainability** - Simplified directive structure easier to maintain and update

### Technical Details
- **Code Reduction**: -212 lines net change in ChatAgentDirective
- **Architecture**: Cleaner separation between system guidance and API discovery
- **Focus**: Chat agent now emphasizes workflow configuration over API documentation

## [0.4.4] - 2025-11-29

### Added
- **ConfigurePipelineStep Chat Tool** - Specialized tool for configuring pipeline-level AI step settings including system prompt, provider, model, and enabled tools
- **RunFlow Chat Tool** - Dedicated tool for executing existing flows immediately or scheduling delayed execution with proper validation
- **UpdateFlow Chat Tool** - Focused tool for updating flow-level properties including title and scheduling configuration

### Enhanced
- **ChatAgentDirective** - Updated system prompt documentation to include new specialized tools and improved workflow patterns
- **ApiQuery Tool** - Enhanced REST API query tool with comprehensive endpoint documentation for better discovery
- **ExecuteWorkflowTool** - Improved workflow execution with better error handling and response formatting
- **DocumentationBuilder** - Enhanced dynamic documentation generation from registered handlers

### Improved
- **Chat Tool Architecture** - Expanded specialized tool ecosystem for better AI agent performance and task separation
- **Tool Validation** - Added comprehensive parameter validation across all new chat tools
- **Error Handling** - Standardized error responses and success messages across new tools
- **Documentation** - Updated tool descriptions and parameter documentation for clarity

### Technical Details
- **Tool Specialization**: 3 new specialized tools added to chat agent toolkit
- **Code Addition**: +447 lines of new specialized chat tool functionality
- **Enhanced Capabilities**: Better AI agent performance through focused, operation-specific tools

## [0.4.3] - 2025-11-29

### Added
- **Specialized Chat Tools System** - Complete refactoring replacing generic MakeAPIRequest with focused, operation-specific tools:
  - **AddPipelineStep Tool** - Adds steps to existing pipelines with automatic flow synchronization
  - **ApiQuery Tool** - Dedicated REST API query tool with comprehensive endpoint documentation
  - **CreatePipeline Tool** - Enhanced pipeline creation with optional predefined steps
  - **CreateFlow Tool** - Streamlined flow creation from existing pipelines
  - **ConfigureFlowStep Tool** - Focused tool for configuring handlers and AI messages

### Changed
- **Chat Agent Architecture** - Migrated from generic API tool to specialized tools for improved AI agent performance
- **Tool Separation of Concerns** - Clear division between workflow operations and API management
- **Composer Autoload Configuration** - Updated to include new specialized tools

### Removed
- **MakeAPIRequest Tool** - Eliminated generic tool in favor of specialized, focused tools

### Technical Details
- **Tool Specialization**: 5 specialized tools replace 1 generic tool for better operation accuracy
- **Code Optimization**: Net +400 lines for dramatically improved AI agent capabilities

## [0.4.2] - 2025-11-29

### Added
- **CreateFlow Chat Tool** - Specialized tool for creating flow instances from existing pipelines with automatic step synchronization
  - Validates pipeline_id and scheduling configuration
  - Returns flow_step_ids for subsequent configuration
  - Supports all scheduling intervals (manual, hourly, daily, weekly, monthly, one_time)
- **ConfigureFlowStep Chat Tool** - Focused tool for configuring flow step handlers and AI user messages
  - Supports handler configuration for fetch/publish/update steps
  - Supports user_message configuration for AI steps
  - Uses flow_step_ids returned from create_flow tool

### Enhanced
- **Chat API Response Structure** - Added completion status and warning system
  - Added `completed` field to indicate conversation completion status
  - Added `warning` field for conversation turn limit notifications
  - Improved response data organization for better client handling

### Changed
- **MakeAPIRequest Tool Documentation** - Updated to reference specialized tools for cleaner separation of concerns
  - Removed flow creation and step configuration endpoints from tool scope
  - Added clear references to create_flow and configure_flow_step tools
  - Simplified endpoint documentation to focus on monitoring and management operations

### Improved
- **Chat Tool Architecture** - Better specialization with dedicated tools for specific workflow operations
- **Conversation Management** - Enhanced warning system when maximum conversation turns are reached
- **Tool Separation** - Clearer division between workflow creation/configuration (specialized tools) and API management (MakeAPIRequest)

## [0.4.1] - 2025-11-29

### Added
- **DynamicToolProvider Base Class** - New abstract base class for engine-aware tool parameter providers
  - Prevents AI from requesting parameters that already exist in engine data
  - Centralized pattern for dynamic tool parameter filtering

### Enhanced
- **ToolExecutor** - Added engine_data parameter to getAvailableTools() for dynamic tool generation
- **HandlerRegistrationTrait** - Updated AI tools filter registration to pass 4 parameters (added engine_data)
- **AIStep** - Enhanced to pass engine data to tool executor for better tool availability determination

### Technical Details
- **AI Tool Intelligence**: Tools now dynamically adjust parameters based on existing engine data values
- **Parameter Filtering**: Prevents redundant parameter requests in AI conversations
- **Engine Awareness**: Tool system now considers workflow context for parameter requirements

## [0.4.0] - 2025-11-29

### BREAKING CHANGES
- **Complete Service Layer Migration** - Replaced filter-based action system with direct OOP service manager architecture
  - Removed `inc/Engine/Actions/Delete.php` (581 lines) - Use `DataMachine\Services\*Manager` classes instead
  - Removed `inc/Engine/Actions/Update.php` (396 lines) - Use dedicated service managers
  - Removed `inc/Engine/Actions/FailJob.php` (94 lines) - Integrated into service managers
  - Removed `inc/Engine/Filters/Create.php` (540 lines) - Use service manager create methods
  - **Note**: All REST API endpoints maintain identical signatures - no breaking changes for frontend consumers

### Added
- **Services Layer Architecture** (`/inc/Services/`) - New centralized business logic with 7 dedicated manager classes:
  - **FlowManager** - Complete flow CRUD operations with validation and error handling
  - **FlowStepManager** - Flow step management with pipeline synchronization
  - **PipelineManager** - Pipeline operations with cascade handling
  - **PipelineStepManager** - Pipeline step management and ordering
  - **JobManager** - Job lifecycle management and status tracking
  - **LogsManager** - Centralized logging operations with filtering
  - **ProcessedItemsManager** - Processed items tracking and cleanup operations
- **Enhanced React Components** - Improved form handling and modal management:
  - **HandlerSettingField.jsx** - Better form validation and state management
  - **HandlerSettingsModal.jsx** - Enhanced modal architecture with cleaner state handling
  - **FlowCard.jsx & FlowHeader.jsx** - Improved UI consistency and interaction patterns

### Changed
- **API Layer Refactoring** - All REST endpoints now use service managers instead of filter indirection:
  - Direct service instantiation: `$manager = new FlowManager()`
  - Eliminated filter-based action calls: `do_action('datamachine_delete_flow', $flow_id)`
  - Improved error handling with proper WP_Error objects
  - Enhanced input validation and sanitization
- **Performance Optimization** - 3x faster execution paths through direct method calls vs filter resolution
- **Code Organization** - Centralized business logic in dedicated service classes following single responsibility principle
- **Enhanced FetchHandler** - Improved base class with better error handling and logging
- **Streamlined Engine Actions** - Removed redundant cache management and simplified action handling

### Improved
- **Type Safety** - Properly typed method signatures with return type declarations
- **Debugging** - Direct method calls provide clearer stack traces vs filter chain execution
- **Testing** - Service classes enable easier unit testing and mocking
- **Documentation** - Self-documenting service methods with comprehensive PHPDoc blocks
- **Memory Efficiency** - Service instances instantiated only when needed vs persistent filter hooks
- **Error Handling** - Consistent error patterns across all service managers

### Technical Details
- **Code Reduction**: Eliminated 1,611 lines of legacy filter-based code
- **Code Addition**: Added 1,901 lines of clean, maintainable service layer code
- **Net Change**: +290 lines for dramatically better architecture
- **Performance**: Direct method invocation replaces WordPress filter indirection
- **Compatibility**: All REST API endpoints maintain identical signatures for backward compatibility
- **Architecture**: Migrated from WordPress hook-based patterns to clean OOP service architecture where appropriate

### Documentation
- Updated 15+ documentation files to reflect service layer architecture
- Enhanced API documentation for auth and chat endpoints
- Improved fetch-handler and taxonomy-handler documentation
- Updated React component documentation for new patterns

## [0.3.1] - 2025-11-26

### Added
- **Auth API** - Added `requires_auth` check in `inc/Api/Auth.php` to bypass authentication validation for handlers that don't require it (e.g., public scrapers).
- **FetchHandler** - Added `applyExcludeKeywords()` method to base `FetchHandler` class for negative keyword filtering.

### Changed
- **Job Data Handling** - Changed `JobsOperations::get_job()` to return `ARRAY_A` (associative array) instead of object, and updated `retrieve_engine_data()` to match.
- **WordPress Publishing** - Simplified `WordPressPublishHelper::applySourceAttribution()` to use standard HTML paragraph tags instead of Gutenberg separator blocks.
- **Source Attribution** - Removed `generateSourceBlock()` method in favor of cleaner HTML output.

## [0.3.0] - 2025-11-26

### Added
- **ExecuteWorkflow Tool** (`/inc/Api/Chat/Tools/ExecuteWorkflow/`) - New specialized chat tool for workflow execution with modular architecture:
  - **ExecuteWorkflowTool.php** - Main tool class, registers as `execute_workflow` chat tool with simplified step parameter structure
  - **DocumentationBuilder.php** - Dynamically builds tool description from registered handlers via `datamachine_handlers` filter
  - **WorkflowValidator.php** - Validates step structure, handler existence, and step type correctness before execution
  - **DefaultsInjector.php** - Injects provider/model/post_author defaults from plugin settings automatically
- **Dynamic Handler Documentation** - Tool descriptions now auto-generate from registered handlers, ensuring documentation stays in sync with actual capabilities

### Changed
- **ChatAgentDirective Refactoring** - Slimmed from ~450 lines to ~255 lines with pattern-based approach:
  - Handler selection tables replace verbose endpoint documentation
  - Taxonomy configuration pattern with clear three-mode options (skip, pre-selected, ai_decides)
  - Strategic guidance for ephemeral vs persistent workflow decisions
- **MakeAPIRequest Tool** - Enhanced with comprehensive API documentation for pipeline/flow management, monitoring, and troubleshooting (excludes `/execute` endpoint now handled by `execute_workflow`)
- **TaxonomyHandler Backend** - `processPreSelectedTaxonomy()` now accepts term name/slug instead of requiring numeric ID, enabling direct use of term names from site context

### Improved
- **Tool Separation of Concerns** - Clear division between workflow execution (`execute_workflow`) and API management (`make_api_request`)
- **Chat Agent Architecture** - Extensible pattern for adding new specialized tools without bloating the system directive

## [0.2.10] - 2025-11-25

### Added
- **PluginSettings Class** (`/inc/Core/PluginSettings.php`) - Centralized settings accessor with request-level caching
  - `PluginSettings::all()` - Retrieve all plugin settings with automatic caching
  - `PluginSettings::get($key, $default)` - Type-safe getter for individual settings
  - `PluginSettings::clearCache()` - Manual cache invalidation (auto-clears on option update)
- **EngineData::getPipelineStepConfig()** - New method to retrieve configuration for specific pipeline steps, distinguishing between pipeline-level AI settings and flow-level overrides
- **Cache Management Documentation** (`/docs/core-system/cache-management.md`) - Comprehensive documentation for the cache system including action-based invalidation patterns
- **Logger Documentation** (`/docs/core-system/logger.md`) - Comprehensive documentation for the Monolog-based logging system

### Changed
- **Settings Access Architecture** - Migrated from scattered `get_option('datamachine_settings')` calls to centralized `PluginSettings::get()` pattern across 15+ files:
  - API layer: Chat.php, Providers.php, Settings.php
  - Engine layer: AIStep.php, ToolManager.php, FailJob.php
  - Directives: GlobalSystemPromptDirective.php, SiteContextDirective.php
  - Core services: WordPressSettingsResolver.php, FileCleanup.php
- **Social Media Handler Defaults** - Changed `include_images` default from `true` to `false` for Twitter, Bluesky, and Threads publish handlers (aligns with Facebook handler behavior)
- **FlowSteps API** - Simplified settings extraction logic to handle empty/null settings gracefully without unnecessary conditional branches
- **AIStep Provider Resolution** - Now falls back to default provider from PluginSettings when pipeline step provider is not configured, with improved error messaging

### Fixed
- **Settings Option Key Typo** - Corrected `job_data_cleanup_on_failure` to `cleanup_job_data_on_failure` in activation defaults

### Removed
- **Redundant Debug Logging** - Removed verbose handler configuration logging from Bluesky and Threads publish handlers that provided no diagnostic value

### Documentation
- Updated 45+ documentation files to reflect v0.2.10 changes
- Added comprehensive EngineData documentation for `getPipelineStepConfig()` method
- Enhanced engine-data.md with pipeline vs flow configuration distinction

## [0.2.9] - 2025-11-25

### Removed
- **Legacy AutoSave Hook** - Completely removed the redundant `datamachine_auto_save` action hook and AutoSave.php class. The REST API architecture now handles all persistence directly, eliminating duplicate database writes and improving performance.

### Changed
- **Delete Step Execution Order Sync** - Fixed execution_order synchronization gap in pipeline step deletion by implementing inline sync logic, ensuring flow steps maintain correct execution order after step removal.
- **Code Cleanup** - Removed all AutoSave references from core action registrations and documentation.
- **UI Form Validation** - Simplified form validation logic in ConfigureStepModal and FlowScheduleModal by removing unnecessary hasChanged checks, improving user experience and reducing code complexity.

### Technical
- **Performance Improvement** - Eliminated redundant database operations that were causing unnecessary writes during pipeline modifications.
- **Architecture Simplification** - Streamlined persistence logic by removing legacy hook-based approach in favor of direct REST API handling.

## [0.2.8] - 2025-11-25

### Added
- **Standardized Publish Fields** - Added `WordPressSettingsHandler::get_standard_publish_fields()` to centralize common WordPress publishing settings configuration.

### Changed
- **WordPress Settings Refactoring** - Updated `WordPressSettings` to use the new centralized standard fields method, reducing code duplication.
- **OAuth Modal UX** - Improved authentication modal to actively fetch and sync connection status, ensuring the UI always reflects the true backend state.
- **Date Formatting** - Moved date formatting logic from frontend (JS) to backend (PHP) for Jobs and Flows, ensuring consistency and respecting WordPress settings.

### Documentation
- **Architecture Updates** - Comprehensive updates to documentation reflecting v0.2.7 architectural changes (EngineData, WordPressPublishHelper).
- **Link Fixes** - Resolved broken internal links across handler documentation.

## [0.2.7] - 2025-11-24

### BREAKING CHANGES
- **EngineData API** - Removed WordPress-specific methods violating platform-agnostic architecture
  - Removed `EngineData::attachImageToPost()` (use `WordPressPublishHelper::attachImageToPost()` instead)
  - Removed `EngineData::applySourceAttribution()` (use `WordPressPublishHelper::applySourceAttribution()` instead)
  - Removed private `EngineData::generateSourceBlock()` method
- **Removed WordPressSharedTrait** - Extensions using this trait must migrate to direct EngineData usage and WordPressSettingsResolver
  - Affected: datamachine-events v0.3.0 and earlier
  - Fixed in: datamachine-events v0.3.1+

### Added
- **WordPressPublishHelper** - New centralized WordPress publishing utilities (`/inc/Core/WordPress/WordPressPublishHelper.php`)
  - `WordPressPublishHelper::attachImageToPost($post_id, $image_path, $config)` - Attach images to WordPress posts
  - `WordPressPublishHelper::applySourceAttribution($content, $source_url, $config)` - Apply source URL attribution
  - `WordPressPublishHelper::generateSourceBlock($url)` - Generate Gutenberg source blocks
- **WordPressSettingsResolver** (`/inc/Core/WordPress/WordPressSettingsResolver.php`) - Centralized utility for WordPress settings resolution with system defaults override
  - `getPostStatus()` - Single source of truth for post status resolution
  - `getPostAuthor()` - Single source of truth for post author resolution
  - Eliminates ~120 lines of duplicated code across handlers

### Removed
- **WordPressSharedTrait** (`/inc/Core/WordPress/WordPressSharedTrait.php`) - Eliminated architectural bloat by removing trait wrapper layer

### Changed
- **WordPress Publish Handler** - Migrated to use `WordPressPublishHelper` for image and source attribution operations
- **WordPress Update Handler** - Refactored to use direct EngineData instantiation
- **EngineData Architecture** - Restored platform-agnostic design, now provides only data access methods (`getImagePath()`, `getSourceUrl()`)
- **Single Source of Truth Architecture** - All handlers now use direct EngineData pattern for consistent, predictable data access
- **EngineData Configuration Keys** - Updated parameter names for consistency
  - `include_source` → `link_handling` (values: 'none', 'append')
  - `enable_images` → `include_images`
- **Handlers API** (`/inc/Api/Handlers.php`) - Enhanced with authentication status
  - Added `is_authenticated` boolean to handler metadata
  - Added `account_details` when authenticated
- **TaxonomyHandler** - Enhanced taxonomy retrieval with post type filtering
  - `getPublicTaxonomies()` now accepts optional `$post_type` parameter
- **WordPressSettingsHandler** - Added post type and exclude taxonomies support
  - Taxonomy fields now support `post_type` and `exclude_taxonomies` configuration options

### Improved
- **Architectural Consistency** - EngineData now matches pattern used by all social media handlers (Twitter, Threads, Bluesky, Facebook)
- **Single Responsibility** - WordPress-specific operations centralized in dedicated helper class
- **KISS Principle** - Eliminated WordPress dependencies from core data container class
- **UI/UX** - Pipeline Builder horizontal scrolling layout for better step navigation
- **CSS Architecture** - Moved common UI components to centralized `/inc/Core/Admin/assets/css/root.css`
  - Status badge styles centralized
  - Common admin notice component styles added
  - Hidden utility class added
- **Empty State Actions** - Added action buttons to empty state displays

### Documentation
- **WordPressSharedTrait Documentation** - Updated to mark as removed with migration guide
- **EngineData Documentation** - Removed dual-path "or via trait" references, established single direct usage pattern
- **Architecture Documentation** - Updated to reflect removal of WordPressSharedTrait and direct EngineData integration
- **WordPress Components Documentation** - Updated integration patterns to show direct EngineData usage
- **Featured Image Handler Documentation** - Removed trait wrapper references
- **Source URL Handler Documentation** - Removed trait wrapper references

## [0.2.6] - 2025-11-23

### Added
- **Base Authentication Provider Architecture** (`/inc/Core/OAuth/`) - Complete authentication provider inheritance system
  - **BaseAuthProvider** - Abstract base for all auth providers with option storage/retrieval (@since 0.2.6)
  - **BaseOAuth1Provider** - Base class for OAuth 1.0a providers extending BaseAuthProvider (@since 0.2.6)
  - **BaseOAuth2Provider** - Base class for OAuth 2.0 providers extending BaseAuthProvider (@since 0.2.6)

- **React Architecture Enhancements** (`/datamachine/src/`) - Advanced state management patterns
  - **HandlerModel.js** - Abstract model layer for handler data operations
  - **HandlerFactory.js** - Factory pattern for handler model instantiation
  - **useHandlerModel.js** - Custom hook for handler model integration
  - **ModalSwitch.jsx** - Centralized modal routing component
  - **HandlerProvider.jsx** - React context for handler state management

### Changed
- **OAuth Provider Migration** - All authentication providers now extend base classes
  - TwitterAuth extends BaseOAuth1Provider (migrated from custom implementation)
  - RedditAuth extends BaseOAuth2Provider (migrated from custom implementation)
  - FacebookAuth extends BaseOAuth2Provider (migrated from custom implementation)
  - ThreadsAuth extends BaseOAuth2Provider (migrated from custom implementation)
  - BlueskyAuth extends BaseAuthProvider (migrated from custom implementation)
  - GoogleSheetsAuth extends BaseOAuth2Provider and moved to `/inc/Core/OAuth/Providers/` directory
- **Flow Ordering** - Changed default flow sorting from newest-first to oldest-first (ASC) to ensure new flows appear at the bottom of the list
- **Pipeline Builder React Architecture** - Modernized state management and component patterns
  - Implemented model-view separation pattern for handler state management
  - Added service layer abstraction for handler-related API operations
  - Centralized modal rendering through ModalSwitch component
  - Enhanced component directory structure with models/, services/, context/ directories

### Improved
- **Code Consistency** - Unified authentication patterns across all providers through base class inheritance
- **Maintainability** - Centralized option storage logic eliminates duplication across providers
- **Extensibility** - New authentication providers integrate easily via base class extension

### Fixed
- **Taxonomy Handling** - Resolved bug in taxonomy processing and removed redundant filter registrations
- **WordPressAPI Type Safety** - Fixed TypeError by ensuring fetch_from_endpoint returns array not null
- **Engine Data Architecture** - Implemented single source of truth for execution context, removed redundant methods

### Documentation
- **EngineData Documentation** - Created comprehensive documentation for EngineData class consolidating featured image and source URL operations
- **Deprecated Handler Documentation** - Updated FeaturedImageHandler and SourceUrlHandler documentation to reflect deprecation and migration to EngineData
- **WordPress Components Documentation** - Updated to reflect v0.2.6 architecture with EngineData consolidation
- **OAuth Handlers Documentation** - Removed BaseSimpleAuthProvider references (class was never implemented), updated to reflect 3-class base architecture
- **Architecture Documentation** - Updated core architecture documentation to reflect EngineData consolidation and component evolution
- **Internal Link Cleanup** - Removed internal .md links throughout documentation per WordPress navigation handling requirements

## [0.2.5] - 2025-11-20

### Added
- **PromptBuilder.php**: New unified directive management system for AI requests
  - Centralized directive injection with priority-based ordering
  - Replaces scattered filter applications with structured builder pattern
  - Ensures consistent prompt structure across all AI agent types

### Changed
- **RequestBuilder.php**: Updated to integrate PromptBuilder for directive application
  - Streamlined AI request construction with centralized directive management
  - Improved consistency between Chat and Pipeline agent request building

## [0.2.4] - 2025-11-20

### Added
- **FlowScheduling.php**: New dedicated API endpoint for advanced flow scheduling operations
- **ModalManager.jsx**: Centralized modal rendering system for improved UI consistency
- **useFormState.js**: Generic form state management hook for React components
- **FailJob.php**: Dedicated action class for handling job failure scenarios
- **WordPressSharedTrait** (`/inc/Core/WordPress/WordPressSharedTrait.php`) - Shared functionality trait for WordPress handlers with content updates, taxonomy processing, and image handling (removed in v0.2.7)

### Changed
- **Handler Architecture Refactoring**: Consolidated handler registration by removing individual filter files
  - Eliminated 14 separate filter files (FilesFilters.php, GoogleSheetsFetchFilters.php, RedditFilters.php, etc.)
  - Integrated filter logic directly into handler classes for cleaner architecture
  - Reduced code duplication and improved maintainability
- **Schedule API Consolidation**: Removed standalone Schedule.php endpoint, integrated scheduling into Flows API
- **React Component Updates**: Enhanced modal components with improved state management and error handling
- **OAuth System Cleanup**: Removed OAuthFilters.php, consolidated OAuth functionality
- **Engine Actions Optimization**: Streamlined Engine.php and improved job execution flow

### Removed
- **Schedule.php API Endpoint**: Eliminated redundant scheduling endpoint (292 lines removed)
- **Handler Filter Files**: Removed 14 individual filter files (~800 lines) in favor of direct integration
- **OAuthFilters.php**: Consolidated OAuth filter logic into core handlers
- **Redundant API Methods**: Cleaned up duplicate functionality in various API endpoints

### Fixed
- **React Component Bugs**: Fixed various issues in modal components and form handling
- **API Consistency**: Improved endpoint standardization and error handling
- **State Management**: Enhanced React component state synchronization

### Technical Details
- **Architecture Simplification**: Reduced codebase by ~500 lines through consolidation
- **Performance Improvements**: Streamlined API calls and reduced handler registration overhead
- **Code Quality**: Improved maintainability through centralized functionality

## [0.2.3] - 2025-11-20

### Added
- **TanStack Query + Zustand Architecture** - Complete modernization of React state management
  - Replaced context-based state management with TanStack Query for server state
  - Implemented Zustand for client-side UI state management
  - Eliminated global refresh patterns for granular component updates
  - Added intelligent caching with automatic background refetching
  - Optimistic UI updates for improved user experience

### Improved
- **Performance Enhancements** - No more global component re-renders on data changes
  - Granular updates: only affected components re-render when their data changes
  - Intelligent caching prevents unnecessary API calls
  - Better error handling and loading states throughout the UI
  - Cleaner separation of server state (TanStack Query) and UI state (Zustand)

### Removed
- **Legacy Context System** - Complete removal of PipelineContext and FlowContext
  - Eliminated context brittleness and complex provider hierarchies
  - Removed old hook files that are no longer needed
  - Streamlined component architecture for better maintainability

## [0.2.2] - 2025-11-19

### Added
- **HandlerRegistrationTrait** (`/inc/Core/Steps/HandlerRegistrationTrait.php`) - Eliminates ~70% of boilerplate code across all handler registration files
  - Standardized `registerHandler()` method for consistent registration patterns
  - Automatic filter registration for handlers, auth providers, settings, and AI tools
  - Refactored all 14 handler filter files to use the trait
- **ToolRegistrationTrait** (`/inc/Engine/AI/Tools/ToolRegistrationTrait.php`) - Standardized AI tool registration functionality
  - Agent-agnostic tool registration with dynamic filter creation
  - Helper methods for global tools, chat tools, and configuration handlers
  - Extensible architecture for future agent types

### Improved
- **Server-Side Single Source of Truth** - Enhanced API as access layer for pipeline builder operations
- **Centralized ToolManager** - Consolidated tool management to reduce execution errors
- **Simplified WordPress Settings** - Removed overengineered global defaults logic from WordPress handlers
- **Directive System Cleanup** - Removed legacy compatibility code for cleaner architecture

### Removed
- **Overengineered WordPress Settings Tab** - Eliminated confusing global default functionality
- **Legacy Directive Compatibility** - Cleaned up deprecated directive system code

### Technical Details
- **Handler Registration Standardization**: All handler filter files now use HandlerRegistrationTrait, reducing code duplication by ~70%
- **Tool Registration Extensibility**: ToolRegistrationTrait enables unlimited agent specialization while maintaining consistent patterns
- **Architecture Simplification**: Removed complex WordPress settings logic in favor of programmatic workflow creation via chat endpoint

## [0.2.1] - 2025-11-18

### Added
- **Complete Base Class Architecture**: Major OOP refactoring with standardized inheritance patterns
  - **Step** (`/inc/Core/Steps/Step.php`) - Abstract base for all step types with unified payload handling, validation, logging
  - **FetchHandler** (`/inc/Core/Steps/Fetch/Handlers/FetchHandler.php`) - Base for fetch handlers with deduplication, engine data storage, filtering, logging
  - **PublishHandler** (`/inc/Core/Steps/Publish/Handlers/PublishHandler.php`) - Base for publish handlers with engine data retrieval, image validation, response formatting
  - **SettingsHandler** (`/inc/Core/Steps/Settings/SettingsHandler.php`) - Base for all handler settings with auto-sanitization based on field schema
  - **SettingsDisplayService** (`/inc/Core/Steps/Settings/SettingsDisplayService.php`) - Settings display logic with smart formatting
  - **PublishHandlerSettings** (`/inc/Core/Steps/Publish/Handlers/PublishHandlerSettings.php`) - Base settings for publish handlers with common fields
  - **FetchHandlerSettings** (`/inc/Core/Steps/Fetch/Handlers/FetchHandlerSettings.php`) - Base settings for fetch handlers with common fields
  - **DataPacket** (`/inc/Core/DataPacket.php`) - Standardized data packet creation replacing scattered array construction
- **FilesRepository Architecture**: Modular component structure at `/inc/Core/FilesRepository/`
  - **DirectoryManager** - Directory creation and path management
  - **FileStorage** - File operations and flow-isolated storage
  - **FileCleanup** - Retention policy enforcement and cleanup
  - **ImageValidator** - Image validation and metadata extraction
  - **RemoteFileDownloader** - Remote file downloading with validation
- **WordPress Shared Components**: Centralized WordPress functionality at `/inc/Core/WordPress/`
  - **FeaturedImageHandler** - Image processing and media library integration
  - **TaxonomyHandler** - Taxonomy selection and term creation
  - **SourceUrlHandler** - URL attribution with Gutenberg blocks
  - **WordPressSettingsHandler** - Shared WordPress settings fields
  - **WordPressFilters** - Service discovery registration
- **Enhanced Universal Engine**: Additional conversation management utilities
  - **ConversationManager** - Message formatting and conversation utilities
  - **ToolResultFinder** - Universal tool result search utility for data packet interpretation

### Improved
- **Code Consistency**: Standardized execution method across all step type extension files
- **Architectural Clarity**: Eliminated code duplication through inheritance patterns
- **Maintainability**: Centralized common functionality in reusable base classes

## [0.2.0] - 2025-11-14

### Added
- **Complete REST API Implementation**: Brand new REST API architecture with 10+ endpoints (Auth, Execute, Files, Flows, Jobs, Logs, Pipelines, ProcessedItems, Settings, Users) - did not exist in 0.1.2
- Complete Chat API implementation with session management, conversation persistence, and tool integration
- New REST API endpoints: Handlers, Providers, StepTypes, Tools for enhanced frontend integration
- **Universal Engine Architecture**: Shared AI infrastructure layer at `/inc/Engine/AI/` for Pipeline and Chat agents
- **AIConversationLoop**: Multi-turn conversation execution with automatic tool execution and completion detection
- **RequestBuilder**: Centralized AI request construction with hierarchical directive application
- **ToolExecutor**: Universal tool discovery, enablement validation, and execution with error handling
- **ToolParameters**: Unified parameter building for standard tools and handler tools with engine data integration
- **ConversationManager**: Message formatting and validation utilities for standardized conversation management
- **Filter-Based Directive System**: `datamachine_global_directives` and `datamachine_agent_directives` filters for extensible AI behavior
- AdminRootFilters.php for centralized admin functionality
- Standardized execution method across all step type extension files

### Changed
- **Complete migration from jQuery/AJAX to React**: Full removal of jQuery dependencies and AJAX handlers, replaced with modern React components and REST API integration
- **Massive prefix standardization**: Complete migration from `dm_` to `datamachine_` across ALL filters, actions, functions, CSS classes, database operations, and API endpoints
- **Major cache system overhaul**: Implemented granular WordPress action-based clearing system with targeted invalidation methods
- **Settings Architecture Refactoring**: Moved `SettingsHandler` to `/inc/Core/Steps/Settings/` and extracted complex display logic into `SettingsDisplayService` for better OOP organization
- **AI HTTP Client updates**: Refined and updated existing AI HTTP client integration with improved execution context handling
- **Security updates**: Latest stable package versions with vulnerability resolutions and package overrides
- **Enhanced modal system**: Resolved legacy modal conflicts and improved modal architecture
- **Directory restructuring**: Plugin directory renamed from `data-machine` to `datamachine` for ecosystem consistency

### Improved
- **Performance optimizations**: 50% reduction in modal load queries and database operations
- **Filter system enhancements**: Reduced database load and query overhead through optimized patterns
- **Codebase streamlining**: Removal of dead PHP template files, unused CSS, and outdated documentation
- **Documentation updates**: Comprehensive API reference and architectural documentation alignment

### Removed
- **Complete jQuery removal**: All jQuery dependencies, AJAX handlers, and legacy JavaScript patterns
- **Legacy prefix cleanup**: All remaining `dm_` prefixed code components
- **Dead code elimination**: Unused PHP templates, CSS files, and development artifacts
- **Outdated files**: Removed next-steps.md and other obsolete documentation

### Deprecated
- **AIStepConversationManager**: Replaced by Universal Engine components (AIConversationLoop + ConversationManager)
- **AIStepToolParameters**: Replaced by ToolParameters class in Universal Engine
- **Direct ai-http-client calls**: Use RequestBuilder::build() instead for consistent directive application

### Fixed
- **Chat endpoint refinements**: Improved chat API functionality and error handling
- **Security updates**: Fixed webpack-dev-server vulnerabilities and upgraded js-yaml to address Dependabot alerts
- **Package updates**: Updated all packages to latest stable versions for security and compatibility

### Improved
- **Code consistency**: Standardized execution method across all step type extension files
- **Performance optimizations**: Removed dead pipeline status CSS file and cleaned up unused assets
- **Documentation accuracy**: Corrected changelog entries and updated @since comments in Chat API files

## [0.1.2] - 2025-10-10

### Security
- Updated all packages to latest stable versions to address security vulnerabilities
- Added package overrides and force resolutions for remaining moderate vulnerabilities

### Fixed
- Bluesky authentication issues preventing successful OAuth flow
- Flow step card CSS styling inconsistencies in pipeline interface
- Vision/file info handling in fetch step data packets for proper image processing
- Type bug in AIStepConversationManager affecting conversation state

### Changed
- Renamed plugin directory from `data-machine` to `datamachine` for consistency with function prefixes
- Completed migration from `dm_` to `datamachine_` prefix across all remaining code components
- Updated gitignore patterns for production React assets
- Continued React migration and jQuery removal across admin interfaces
- Refined WordPress publishing system with improved component integration

### Improved
- WordPress Update handler now performs granular content updates instead of full post replacement
- AI directive system enhanced with pipeline context visualization and "YOU ARE HERE" marker
- Filter system database load optimizations reducing query overhead
- Comprehensive AI error logging and optimized fetch handler logging
- Bluesky settings interface aligned with ecosystem standards

### Removed
- Removed outdated `next-steps.md` file

## [0.1.1] - 2025-09-24

### Added
- Admin notice for optional database cleanup of legacy display_order column
- User-controlled migration path instead of automatic database modifications
- Proper logging for database cleanup operations

### Removed
- Flow reordering system including drag & drop arrows, database display_order column, and complex position management
- PipelineReorderAjax class and associated JavaScript reordering methods
- CSS styles for flow reordering arrows and drag interactions
- Database methods: increment_existing_flow_orders, update_flow_display_orders, move_flow_up, move_flow_down

### Improved
- Flow creation performance: reduced from 21 database operations to 1 operation per new flow
- Simplified flow ordering using natural newest-first behavior (ORDER BY flow_id DESC)
- Eliminated unnecessary cache clearing operations during flow management
- Streamlined database schema by removing unused display_order column and index



### Technical Details
- Maintained newest-at-top flow display behavior without complex reordering UI
- Followed WordPress native patterns for admin notices and AJAX security
- Implemented KISS principle by eliminating over-engineered cosmetic feature

## [0.1.0] - 2025-09-20

### Added
- Initial release of Data Machine
- Pipeline+Flow architecture for AI-powered content workflows
- Multi-provider AI integration (OpenAI, Anthropic, Google, Grok, OpenRouter)
- Visual pipeline builder with drag & drop functionality
- Fetch handlers: RSS, Reddit, Google Sheets, WordPress Local/API/Media, Files
- Publish handlers: Twitter, Bluesky, Threads, Facebook, WordPress, Google Sheets
- Update handlers: WordPress Update with source URL matching
- AI tools: Google Search, Local Search, WebFetch, WordPress Post Reader
- OAuth integration for social media and external services
- Job scheduling and execution engine
- Admin interface with settings, logging, and status monitoring
- Import/export functionality for pipelines
- WordPress plugin architecture with PSR-4 autoloading
