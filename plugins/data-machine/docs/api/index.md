# Data Machine REST API

Complete REST API reference for Data Machine.

## Overview

**Base URL**: `/wp-json/datamachine/v1/`

**Authentication**: WordPress application password, WordPress admin cookie authentication, or endpoint-specific bearer-token authentication where noted.

**Permissions**: REST controllers use `DataMachine\Abilities\PermissionHelper`, not a single generic `manage_options` check. WordPress administrators still pass because `manage_options` grants the mapped Data Machine capabilities, but the canonical permissions are scoped actions such as `manage_flows`, `manage_agents`, `manage_settings`, `use_tools`, `view_logs`, and `create_own_agent`.

**Implementation**: All REST route registrations live in `inc/Api/`. This inventory is sourced from `register_routes()` implementations in that directory.

## Route Inventory

| Group | Routes | Permission model | Source | Docs |
|-------|--------|------------------|--------|------|
| Agents | Retired in #3456 — agent CRUD and tokens are REST-visible abilities; access grants go through Agents API's `agents/list-agent-users` / `grant-agent-access` / `revoke-agent-access` run through `/wp-abilities/v1/abilities/datamachine/<slug>/run`; `/agents/me` is `datamachine/get-agent` with `me: true` (see [Agents](endpoints/agents.md)). The browser authorization routes (`/agent/authorize`, `/agent/auth/*`) remain on `datamachine/v1`. | Each ability's permission callback (`manage_agents`, `create_own_agent`, or `use_tools` through `PermissionHelper`, plus per-agent access checks on tokens and access management). | `inc/Abilities/AgentAbilities.php`, `inc/Abilities/AgentTokenAbilities.php` | [Agents](endpoints/agents.md) |
| Agent Ping | `/agent-ping/confirm`, `/agent-ping/callback/{callback_id}` | Bearer-token callback auth using the configured agent-ping callback token. No WordPress capability check. | `inc/Api/AgentPing.php` | [Agent Ping](endpoints/agent-ping.md) |
| Agent Bundles | Retired in #3456 — bundle list, status, plan, rebase preview, and upgrade are REST-visible `datamachine/*-agent-bundle*` abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run`; read-only ones are annotated `readonly` and must be run with GET. | Each ability's permission callback (`PermissionHelper::can_manage()`). | `inc/Abilities/AgentAbilities.php` | [Agent Bundles](../core-system/agent-bundles.md) |
| Analytics | Removed in #3456 — analytics integrations (Google Analytics, Search Console, Bing Webmaster, PageSpeed) are Data Machine Business abilities exposed to AI tools and `wp datamachine analytics` CLI commands only; they have no REST surface. | Each ability's permission callback. | `data-machine-business/inc/Abilities/` | — |
| Auth | Retired in #3456 — handler auth status, config, disconnect, token injection, and refresh are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Auth](endpoints/auth.md)). OAuth provider callbacks/redirects are transport-specific and unaffected. | Each ability's permission callback (`PermissionHelper::can_manage()`). | `inc/Abilities/AuthAbilities.php` | [Auth](endpoints/auth.md) |
| Chat | Removed — chat sessions and the chat REST surface are owned by Agents API (`agents/chat`) and host chat runtimes, not Data Machine. | — | — | — |
| Email | Retired in #3456 — email send/fetch/manage operations are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Email](endpoints/email.md)). | Each ability's permission callback (email family: `PermissionHelper::can( 'use_tools' )` or `PermissionHelper::can_manage()`, plus agent-token ability scopes). | `inc/Abilities/Email/`, `inc/Abilities/Fetch/FetchEmailAbility.php`, `inc/Abilities/Publish/SendEmailAbility.php` | [Email](endpoints/email.md) |
| Execute | Retired in #3456 — run a flow immediately with the REST-visible `datamachine/run-flow` ability at `POST /wp-abilities/v1/abilities/datamachine/run-flow/run` (`{ "input": { "flow_id": 42 } }`). Ephemeral workflows run through `datamachine/execute-workflow` (PHP/CLI). | Ability permission callback (`PermissionHelper::can_manage()`). | `inc/Abilities/Engine/RunFlowAbility.php` | — |
| Files | `/files` (multipart upload) | Multipart upload is a retained transport route; it requires a logged-in user plus `PermissionHelper::can_manage()`. Flow-file and agent-file listing/reads/writes are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Files](endpoints/files.md)). | `inc/Api/FlowFiles.php`, `inc/Abilities/File/AgentFileAbilities.php`, `inc/Abilities/DailyMemoryAbilities.php` | [Files](endpoints/files.md) |
| Flows | Retired in #3456 — flow CRUD, steps, queues, and memory files are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Flows](endpoints/flows.md)). | Each ability's permission callback (flow family: `PermissionHelper::can_manage()`). | `inc/Abilities/Flow/`, `inc/Abilities/FlowStep/` | [Flows](endpoints/flows.md) |
| Handlers | Retired in #3456 — handler discovery and detail are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Handlers](endpoints/handlers.md)). | Each ability's permission callback (`PermissionHelper::can_manage()`); the public wrapper routes are gone. | `inc/Abilities/HandlerAbilities.php`, `inc/Abilities/Handler/HandlerDetailAbility.php` | [Handlers](endpoints/handlers.md) |
| Internal Links | Retired in #3456 — link audit, orphans, backlinks, broken-link checks, and diagnostics are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Internal Links](endpoints/internal-links.md)). | Each ability's permission callback (internal-links family: `PermissionHelper::can_manage()`). | `inc/Abilities/InternalLinkingAbilities.php` | [Internal Links](endpoints/internal-links.md) |
| Jobs | Retired in #3456 — job listing, lookup, and deletion are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Jobs](endpoints/jobs.md)). | Each ability's permission callback (`PermissionHelper::can_manage()`) plus row-level ownership checks inside the abilities. | `inc/Abilities/Job/GetJobsAbility.php`, `inc/Abilities/Job/DeleteJobsAbility.php` | [Jobs](endpoints/jobs.md) |
| Logs | Retired in #3456 — log read/metadata/clear are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Logs](endpoints/logs.md)). | Each ability's permission callback allows `view_logs`, matching the retired wrapper routes. | `inc/Abilities/LogAbilities.php` | [Logs](endpoints/logs.md) |
| Pipelines | Retired in #3456 — pipeline CRUD, steps, and memory files are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Pipelines](endpoints/pipelines.md)). | Each ability's permission callback (pipeline family: `PermissionHelper::can_manage()`). | `inc/Abilities/Pipeline/`, `inc/Abilities/PipelineStepAbilities.php` | [Pipelines](endpoints/pipelines.md) |
| Processed Items | Retired in #3456 — processed-items clearing is the REST-visible `datamachine/clear-processed-items` ability (see [Processed Items](endpoints/processed-items.md)). | Ability permission callback (`PermissionHelper::can_manage()`). | `inc/Abilities/ProcessedItemsAbilities.php` | [Processed Items](endpoints/processed-items.md) |
| Providers | Retired in #3456 — AI provider discovery is the REST-visible `datamachine/get-ai-providers` ability (see [Providers](endpoints/providers.md)). | Ability permission callback (`PermissionHelper::can_manage()`); the public route is gone. | `inc/Abilities/SettingsAbilities.php` | [Providers](endpoints/providers.md) |
| Settings | Retired in #3456 — settings, scheduling intervals, tool config, and handler defaults are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [Settings](endpoints/settings.md)). | Each ability's permission callback (`PermissionHelper::can_manage()`). | `inc/Abilities/SettingsAbilities.php` | [Settings](endpoints/settings.md), [Scheduling Intervals](endpoints/intervals.md) |
| Step Types | Retired in #3456 — step-type discovery is the REST-visible `datamachine/get-step-types` ability (see [Step Types](endpoints/step-types.md)). | Ability permission callback (`PermissionHelper::can_manage()`); the public wrapper routes are gone. | `inc/Abilities/StepTypeAbilities.php` | [Step Types](endpoints/step-types.md) |
| System | Retired in #3456 — system task listing, manual runs, and prompt overrides are REST-visible abilities run through `/wp-abilities/v1/abilities/datamachine/<slug>/run` (see [System](endpoints/system.md)). | Each ability's permission callback (`manage_settings` for task list/prompts, `PermissionHelper::can_manage()` for `run-task`). | `inc/Abilities/SystemTaskAbilities.php`, `inc/Abilities/SystemAbilities.php` | [System](endpoints/system.md) |
| Tools | Retired in #3456 — AI tool discovery is the REST-visible `datamachine/list-tools` ability (see [Tools](endpoints/tools.md)). | Ability permission callback (`PermissionHelper::can_manage()`); the public route is gone. | `inc/Abilities/SettingsAbilities.php` | [Tools](endpoints/tools.md) |
| Webhook Triggers | `/trigger/{flow_id}` | Public route with per-flow bearer or HMAC verification. The callback is `__return_true` because authorization is performed by `WebhookAuthResolver`/`WebhookVerifier`, then ability execution runs inside a bounded authenticated context. | `inc/Api/WebhookTrigger.php`, `inc/Api/WebhookAuthResolver.php`, `inc/Api/WebhookVerifier.php` | [Webhook Triggers](endpoints/webhook-triggers.md) |

## Endpoint Categories

### Workflow Execution

- `datamachine/run-flow` ability: Run a flow immediately through `/wp-abilities/v1/abilities/datamachine/run-flow/run`.
- [Webhook Triggers](endpoints/webhook-triggers.md): Trigger a flow through bearer or HMAC webhook authentication.
- [Agent Ping](endpoints/agent-ping.md): Agent callback confirmation and polling endpoints.
- [Scheduling Intervals](endpoints/intervals.md): Available scheduling intervals and configuration.

### Pipeline & Flow Management

- [Pipelines](endpoints/pipelines.md)
- [Flows](endpoints/flows.md)
- [Jobs](endpoints/jobs.md)
- [Processed Items](endpoints/processed-items.md)

### Agents & Memory

- [Agents](endpoints/agents.md)
- [Agent Ping](endpoints/agent-ping.md)
- [Files](endpoints/files.md)

### Tools, Providers & Handlers

- [Handlers](endpoints/handlers.md)
- [Providers](endpoints/providers.md)
- [Tools](endpoints/tools.md)
- [Step Types](endpoints/step-types.md)

### Content & Email

- [Email](endpoints/email.md)
- [Internal Links](endpoints/internal-links.md)

### Configuration & Operations

- [Auth](endpoints/auth.md)
- [Authentication](endpoints/authentication.md)
- [Settings](endpoints/settings.md)
- [System](endpoints/system.md)
- [Logs](endpoints/logs.md)
- [AI Directives](../core-system/ai-directives.md)

## Common Patterns

### Authentication

Data Machine supports three authentication shapes:

1. **Application Password** for external WordPress REST clients.
2. **Cookie Authentication** for WordPress admin sessions.
3. **Endpoint-specific Bearer/HMAC auth** for webhook-style callbacks that do not map cleanly to a logged-in WordPress user.

See [Authentication](endpoints/authentication.md).

### Permission Resolution

`PermissionHelper::can()` maps Data Machine actions to concrete WordPress capabilities:

| Action | WordPress capability |
|--------|----------------------|
| `manage_agents` | `datamachine_manage_agents` |
| `manage_flows` | `datamachine_manage_flows` |
| `manage_settings` | `datamachine_manage_settings` |
| `use_tools` | `datamachine_use_tools` |
| `view_logs` | `datamachine_view_logs` |
| `create_own_agent` | `datamachine_create_own_agent` |

Administrators retain access through `manage_options`, but docs and integrations should refer to the scoped Data Machine actions above.

### Error Handling

All endpoints return standardized error responses following WordPress REST API conventions. Common error codes include:

- `rest_forbidden` (403) - Insufficient permissions.
- `rest_invalid_param` (400) - Invalid parameters.
- Resource-specific errors (404, 422, 500).

See [Error Handling Reference](endpoints/errors.md) for complete error code documentation.

### Pagination

Endpoints returning lists commonly support pagination parameters:

- `per_page` - Number of items per page.
- `offset` or `page` - Pagination offset.

## Implementation Guide

REST handlers should stay thin: validate request shape, call the service or ability that owns the behavior, and return a WordPress REST response.

```php
register_rest_route( 'datamachine/v1', '/pipelines', array(
    'methods'             => 'GET',
    'callback'            => array( Pipelines::class, 'get_pipelines' ),
    'permission_callback' => array( Pipelines::class, 'check_permission' ),
) );
```

For detailed implementation patterns, see the [Development](../development/) section for hooks and extension guides.

## Related Documentation

- [Authentication](endpoints/authentication.md)
- [Errors](endpoints/errors.md)
- [Engine Execution](../core-system/engine-execution.md)
- [Settings](endpoints/settings.md)
- [Development Guides](../development/)

---

**API Version**: v1
**Last Updated**: 2026-05-12
