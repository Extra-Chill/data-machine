# Data Machine 1.0 Baseline

Data Machine 1.0 supports one current schema and one current runtime contract. Fresh installs and deploy-in-place updates run the idempotent schema bootstrap in `inc/setup/schema.php`; activation and that bootstrap both converge through `ActivationServiceProvider::ensure_all_tables()`. A successful convergence stores a schema fingerprint (plugin version plus `current_schema_requirements()`) in the `datamachine_schema_fingerprint` site option; ordinary requests call `ActivationServiceProvider::ensure_all_tables_if_needed()`, which is a single option read until that fingerprint changes.

## Upgrade Boundary

- The 1.0 package does not transform pre-1.0 flow, handler, queue, bundle, result, or import/export shapes.
- Data Machine no longer stores chat sessions and does not create or migrate the legacy `datamachine_chat_sessions` tables; `uninstall.php` drops any leftover table.
- Stored `mode_models['chat']` overrides are not migrated; the agent model override lives under `mode_models['agent']`.
- Pre-1.0 agent-owned flows that relied on the implicit default mailbox are not migrated seamlessly. Administrators must reset that mailbox configuration and explicitly reauthorize the named mailbox grant before the flow can run under 1.0. Runtime rejection of an absent or unauthorized mailbox is the canonical safety behavior.
- An installation that did not cross that final pre-1.0 release must reset unsupported Data Machine configuration and runtime data, then recreate or import it using the canonical 1.0 contracts.
- Current tables, columns, indexes, capabilities, defaults, and memory scaffolding remain idempotent bootstrap requirements. They are installation behavior, not compatibility migrations. Agents API handles recurring schedule repair independently of setup.

## Canonical Contracts

- Ability failures are `WP_Error`; successful callbacks return their documented payload.
- REST, WP-CLI, and AI tools may shape native results at their presentation boundary, but internal code does not accept legacy failure arrays.
- Pipeline CSV uses `format_version,row_type,pipeline_id,pipeline_name,step_position,step_type,step_config,flow_id,flow_name,settings`. Every row declares format version `1.0` and one of `pipeline_step`, `flow`, or `flow_step`. A durable `flow` metadata row carries canonical schedule desired state independently of step settings; `flow_step.settings` carries canonical portable flow-step fields. The lossy unversioned pre-1.0 header and redundant scalar handler column are not accepted.
- Pending actions use the canonical `agents/resolve-pending-action` ability.

Compatibility is retained only for a named current external or persisted contract. New compatibility paths require that consumer or data requirement to be documented alongside the code.

## Retained Upgrade Edges

The following grep-visible paths are intentionally retained and are not pre-1.0 API compatibility promises:

- **Current schema/bootstrap:** repository `create_table()` methods create missing tables via `dbDelta`. They must not `ALTER` existing tables, `SELECT`/`UPDATE` existing rows, move files, or run chat-network convergence on web `init`. Bounded data migrations (row walks, file moves, repairs) live on the migrations API: a `Migration` subclass (`id/description/inspect/apply(limit)/isComplete`) registered in `MigrationRunner`, which refuses web requests, serializes `apply()` under a lease, and runs from `wp datamachine migrate status|run` or its Action Scheduler action `datamachine_migrations_run_next` (one batch per invocation, rescheduled while work remains). Web requests only read the completion record and enqueue that action. Delete a migration once it has drained everywhere; keep the framework.
- **Legacy agents table:** schema convergence (`ActivationServiceProvider::ensure_all_tables()`, which runs on activation and on the first request after a version change) runs `AgentIdentityScopeUpgrade` before agents are materialized. A site upgrading from a release before the identity scope schema (e.g. 0.108.x) has a unique key on `agent_slug` alone and rows with an empty `instance_key_hash`; it backfills each row as its owner's `default` instance, ensures the `agent_identity_scope_hash` unique key and drops the legacy one. It runs synchronously because materialization fails on every request until it has run, and it touches one small network table. On a current table it only reads.
- **Concrete persisted production data:** generation-less recurring actions, pending-action numeric owner columns, installed bundle artifact config mirrors (including the concrete singular `handler_config` runtime overlay consumed by `AgentBundleRuntimeDrift` and `AgentBundleArtifactPayloads`), and existing memory directories remain readable so current queued work and operator data survive the production upgrade.
- **Shipped external edges:** stable `datamachine/v1` REST error codes, the `datamachine_tools` and pending-action handler extension filters, OAuth implicit-flow support, and both possible PSR-16 namespaces are presentation, extension, or dependency boundaries rather than alternate internal models.
- **Current pipeline delegation edge:** `ToolPolicyResolver` accepts top-level `runtime_tool_declarations` because the current pipeline policy consumer supplies run-scoped client declarations there. The namespaced client-context envelope remains supported for interactive runtime adapters.
- **External/dependency edges:** Action Scheduler owns its schema compatibility hooks; WordPress owns the Abilities REST runner; Agents API owns the canonical pending-action ability and approval vocabulary. Data Machine keeps only the required adapters and verified dependency seams.
- **Canonical rejection paths:** references to unsupported handler fields, task fields, bundle scope literals, and malformed result packets reject or inspect bad input; they do not translate it into the canonical contract.

These retained edges have a named data owner or external consumer. Other removed migration transforms, aliases, and dual import/result shapes had neither after production data and managed workspace consumers were inventoried.
