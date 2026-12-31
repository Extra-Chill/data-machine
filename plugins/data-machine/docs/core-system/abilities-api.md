# Abilities API

WordPress 6.9 Abilities API provides standardized capability discovery and execution for Data Machine operations. All REST API, CLI, and AI tool operations delegate to registered abilities.

## Overview

The Abilities API in `inc/Abilities/` provides a unified interface for Data Machine operations. Each ability implements `execute_callback` with `permission_callback` for consistent access control across REST API, CLI commands, and AI tools.

**Total registered abilities**: 205

This page documents the shape of the current ability surface and the source files that own each domain. For an exact live inventory, run `wp abilities list --category=datamachine-*` in a loaded WordPress install or inspect `wp_register_ability()` callsites under `inc/Abilities/`.

Normal frontend page views intentionally skip the full Data Machine runtime. Abilities that have proven frontend-lite consumers are documented in [Runtime-Gated Abilities Audit](runtime-gated-abilities-audit.md); only those proven reachable abilities should be hoisted out of the runtime gate.

## Multi-Agent Scoping

Data Machine follows a WordPress-shaped identifier model: `agent_id` is the stable numeric row ID, and `agent_slug` is the human-readable, portable identifier. Programmatic ability inputs should use explicit fields (`agent_id` when selecting by row ID, `agent_slug` when selecting by slug). The generic `agent` selector is reserved for CLI and resolver-style boundaries that intentionally accept either ID or slug. The `PermissionHelper` class resolves selectors to scoped agent and user IDs, enforces ownership checks via `owns_resource()` and `owns_agent_resource()`, and controls access grants via `can_access_agent()`.

## Registered Ability Domains

The current core registry has 189 `datamachine/*` abilities across these domains:

| Domain | Count | Source anchor | Examples |
|--------|-------|---------------|----------|
| AI diagnostics | 1 | `inc/Abilities/AI/` | `datamachine/inspect-ai-request` |
| Agent identity | 11 | `inc/Abilities/AgentAbilities.php` | list/get/create/update/delete/rename/import/export agents, active-agent selection, audience access |
| Agent calls | 1 | `inc/Abilities/AgentCall/` | `datamachine/agent-call` |
| Agent memory | 5 | `inc/Abilities/AgentMemoryAbilities.php` | read/update/search sections, self-memory writes |
| Agent tokens | 3 | `inc/Abilities/AgentTokenAbilities.php` | create/list/revoke agent bearer tokens |
| Auth | 7 | `inc/Abilities/AuthAbilities.php` | provider listing, status, connect/disconnect, token set/refresh/revoke |
| Chat identity | 5 | `inc/Abilities/ChatIdentityAbilities.php` | link/unlink/list chat identities, resolve a chat person, run an ability as an agent ([Chat bridge abilities](chat-bridge-abilities.md)) |
| Content/block editing | 5 | `inc/Abilities/Content/` | upsert posts, get/edit/replace blocks, insert content |
| Daily memory | 5 | `inc/Abilities/DailyMemoryAbilities.php` | read/write/list/search/delete daily memory artifacts |
| Duplicate checks | 2 | `inc/Abilities/DuplicateCheck/` | duplicate detection, title matching |
| Email | 10 | `inc/Abilities/Email/` | reply/delete/move/flag/batch/unsubscribe/test connection |
| Engine | 5 | `inc/Abilities/Engine/` | run flow, drain job, execute/schedule steps |
| Fetch handlers | 7 | `inc/Abilities/Fetch/` | RSS, files, email, WordPress API/media/post queries |
| Files | 11 | `inc/Abilities/File/` | agent files, flow files, memory scaffolds, cleanup |
| Flow | 28 | `inc/Abilities/Flow/` | CRUD, pause/resume, queues, config patches, webhooks |
| Flow steps | 3 | `inc/Abilities/FlowStep/` | get/update/configure flow steps (`configure-flow-steps` supports `validate_only`) |
| Handlers | 6 | `inc/Abilities/HandlerAbilities.php`, `inc/Abilities/Handler/` | discovery, validation, defaults, test harness |
| Internal linking | 7 | `inc/Abilities/InternalLinkingAbilities.php` | diagnostics, audit, backlinks, broken links, opportunities |
| Jobs | 10 | `inc/Abilities/Job/` | list/summary/delete/execute/retry/fail/recover/metrics/problem flows |
| Local search | 1 | `inc/Abilities/LocalSearchAbilities.php` | site-local post/content search |
| Logs | 5 | `inc/Abilities/LogAbilities.php` | write/read/clear/metadata/debug log |
| Media | 10 | `inc/Abilities/Media/` | alt text, image generation/optimization/templates, upload/validate/video metadata |
| Pipeline | 7 | `inc/Abilities/Pipeline/` | CRUD, duplicate, import/export |
| Pipeline steps | 5 | `inc/Abilities/PipelineStepAbilities.php` | get/add/update/delete/reorder steps |
| Post queries | 2 | `inc/Abilities/PostQueryAbilities.php` | query/list Data Machine-created posts |
| Processed items | 6 | `inc/Abilities/ProcessedItemsAbilities.php` | clear/check/history/stale/never-processed helpers |
| Publish | 3 | `inc/Abilities/Publish/` | WordPress publish, immediate and queued email sends |
| SEO | 2 | `inc/Abilities/SEO/` | meta descriptions |
| Settings | 7 | `inc/Abilities/SettingsAbilities.php` | settings, intervals, tool config, handler defaults |
| Source inventory | 2 | `inc/Abilities/SourceInventoryAbility.php`, `inc/Abilities/SourceAggregateAbility.php` | source inventory and aggregate reporting |
| Step types | 2 | `inc/Abilities/StepTypeAbilities.php` | list/validate step types |
| System | 2 | `inc/Abilities/SystemAbilities.php` | health checks, system task runs |
| Taxonomy | 6 | `inc/Abilities/Taxonomy/` | get/create/update/delete/resolve terms, merge term meta |
| Tracked items | 4 | `inc/Abilities/TrackedItemsAbilities.php` | upsert/get/list/summarize durable source coverage state |
| Update handlers | 1 | `inc/Abilities/Update/` | WordPress update handler |

Workspace, GitHub, and code-review abilities are intentionally not registered by Data Machine core. They live in the `data-machine-code` extension plugin.

`content_format` remains the caller's authoring/source format (`markdown`, `html`, or `blocks`) and is distinct from the stored `post_content` format selected by `datamachine_post_content_format`. Content/block abilities read the post type's canonical stored format through `DataMachine\Core\Content\ContentFormat`, convert to block markup for block edits, then convert back before writing.

## Category Registration

Data Machine registers multiple ability categories via `wp_register_ability_category()` on the `wp_abilities_api_categories_init` hook. Category slugs use the `datamachine-{domain}` format (e.g. `datamachine-content`, `datamachine-flow`, `datamachine-pipeline`):

```php
wp_register_ability_category(
    'datamachine-flow',
    array(
        'label' => 'Flow',
        'description' => 'Flow CRUD, scheduling, queue management, and webhook triggers.',
    )
);
```

See `inc/Abilities/AbilityCategories.php` for the full list of registered categories.

## Permission Model

All abilities support both WordPress admin and WP-CLI contexts via the shared `PermissionHelper`:

```php
// Standard permission check
PermissionHelper::can_manage(); // WP-CLI/background/pre-auth contexts pass; web users need a mapped Data Machine capability.

// Multi-agent scoped permission check. Requests may provide explicit
// `agent_id` or `agent_slug`; resolver boundaries may also accept `agent`.
PermissionHelper::can_access_agent($agent_id);
PermissionHelper::owns_resource($resource_user_id);
PermissionHelper::resolve_scoped_agent_id($params);
PermissionHelper::resolve_scoped_user_id($params);
```

## Architecture

### Delegation Pattern

REST API endpoints, CLI commands, and AI tools delegate to abilities for business logic. Abilities are the canonical, public-facing primitive; implementation classes below an ability are internal details.

```
REST API Endpoint → Ability → Database / WordPress API
CLI Command → Ability → Database / WordPress API
AI Tool → Ability → Database / WordPress API
```

### Facade Pattern

Several top-level ability classes serve as facades that instantiate sub-ability classes from subdirectories; other domains are registered directly from their subdirectory classes:

- `inc/Abilities/EngineAbilities.php` → `inc/Abilities/Engine/RunFlowAbility.php`, etc.
- Flow abilities are registered from `inc/Abilities/Flow/CreateFlowAbility.php`, `inc/Abilities/Flow/QueueAbility.php`, `inc/Abilities/Flow/WebhookTriggerAbility.php`, etc.

### Ability Registration

Each abilities class registers abilities on the `wp_abilities_api_init` hook:

```php
public function register(): void {
    add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
}
```

## Term aliases

`datamachine/resolve-term` tries an ID first, then a recorded alias, then the literal name or slug, an optional spelling match, optional fuzzy matching, and optional creation. `match_spelling` (default `false`) reuses the only existing term whose name differs just by `&`, `+` or `and` between words, or by apostrophe or dash style; a leading "The", initials and dots still count as different names. Successful results include `alias_used` and `spelling_used`. An alias match returns the existing target with `created: false`, even if a duplicate term still carries the alias as its name or slug. Integer inputs are IDs only; a numeric string that resolves as an ID also takes precedence. `args.alias_of` is WordPress's separate `term_group` feature, not a recorded alias.

| Ability | Input | Result on success |
| --- | --- | --- |
| `datamachine/add-term-alias` | `taxonomy`, `term_id`, `alias` | `success`, `alias` (the recorded spelling) |
| `datamachine/list-term-aliases` | `taxonomy`, `term_id` | `success`, `aliases` (array of recorded names) |
| `datamachine/remove-term-alias` | `taxonomy`, `term_id`, `alias` | `success`, `removed` (`false` if not recorded on this term) |

Aliases are curated, scoped to one taxonomy, and compared exactly after decoding HTML entities, collapsing whitespace, and ignoring case. Adding the same name to the same term is safe to repeat; adding the term's own name or claiming another term's alias is rejected. Aliases do not redirect archive URLs or retag posts. Update and delete always address literal IDs, names, or slugs and never follow aliases. See [WP-CLI taxonomy commands](wp-cli.md#datamachine-taxonomy) for the CLI equivalents.

## Merge duplicate terms

`datamachine/merge-terms` takes `taxonomy`, `source_term_ids` (a nonempty array of positive integers), `target_term_id` (a positive integer), and optional `apply` (boolean, default `false`). It requires Data Machine management permission. IDs are literal and never resolve through aliases.

The preview returns the target and a report for each source, including its name, slug, archive URL, relationship counts and up to 25 object IDs in each sample, meta keys to fill or in conflict, aliases to move, and blockers. Preview plans describe the current target; on apply, sources are processed in the given order and the first source to fill an empty field wins. Existing nonempty meta and descriptions are kept. On sort-enabled taxonomies the target takes the earlier position of the source and target, with other terms left in order.

Sources with children, default terms, and terms referenced by ID in saved flow or pipeline taxonomy settings are blocked. Configs are not rewritten. Plugins can add `code`/`message` blockers through `datamachine_term_merge_blockers( $blockers, $source, $target )`. On deletion, `datamachine_term_merged( $source, $target, $source_url )` fires once with the original source and URL. The action is an integration point; core does not install redirects.

Apply reports progress per source and continues to the next source after a refusal or failure. A missing source is a no-op on rerun. If the source was deleted but its final name alias could not be saved, the report says so; resolve the alias error and use `datamachine/add-term-alias` to record it separately.

## Testing

Term alias integration tests use real WordPress terms in `tests/Unit/Abilities/TermAliasTest.php`. Additional ability coverage lives in focused smoke tests under `tests/`. The ability-related smoke tests cover registration, schema contracts, permission contexts, tool integration, source inventory, queue behavior, taxonomy cleanup, auth scoping, and wp-ai-client runtime boundaries. Run them through the repository's configured test command or directly through the PHP smoke harness:

```bash
php tests/lightweight-ability-manifest-smoke.php
```

## WP-CLI Integration

CLI commands execute abilities directly. See individual command files in `inc/Cli/Commands/` for available commands.

## Post Tracking

The `PostTracking` class in `inc/Core/WordPress/PostTracking.php` provides post tracking functionality for handlers creating WordPress posts.

**Meta Keys**:
- `_datamachine_post_handler`: Handler slug that created the post
- `_datamachine_post_flow_id`: Flow ID associated with the post
- `_datamachine_post_pipeline_id`: Pipeline ID associated with the post

**Usage**:
```php
use DataMachine\Core\WordPress\PostTracking;

// After creating a post
$this->storePostTrackingMeta($post_id, $handler_config);
```
