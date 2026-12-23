# Database Schema

Data Machine persists workflow definitions, execution state, access control, source tracking, artifacts, and logs in custom tables. The authoritative installation path is `ActivationServiceProvider::ensure_all_tables()`; table names and columns are authoritative in each repository's `TABLE_NAME` and `create_table()` implementation.

The current install path creates 15 named tables. Agent identity tables use `$wpdb->base_prefix`; workflow tables generally use the current site's `$wpdb->prefix`.

| Scope | Tables |
|---|---|
| Network agent identity | `datamachine_agents`, `datamachine_agent_access`, `datamachine_agent_principal_access`, `datamachine_agent_tokens` |
| Workflow and execution | `datamachine_pipelines`, `datamachine_flows`, `datamachine_jobs`, `datamachine_batch_items`, `datamachine_run_metadata` |
| Source and content identity | `datamachine_processed_items`, `datamachine_tracked_items`, `datamachine_post_identity_reservations` |
| Artifacts and operations | `datamachine_bundle_artifacts`, `datamachine_logs` |

The detailed sections below explain the primary product tables. The implementations under `inc/Core/Database/` define tables not expanded here.

Approvals live in the Agents API table `{prefix}agents_api_pending_actions`. A site that used an earlier version keeps its `datamachine_pending_actions` table as the source of the `approvals.agents-api-store` migration; see [Pending Actions](pending-actions.md#actions-from-the-earlier-table).

## Multisite deletion and orphan cleanup

When Data Machine is loaded during permanent site deletion, WordPress drops its site-scoped tables along with the site's core tables. Shared agent identity tables are not included, even when the site's prefix is the network base prefix.

Tables orphaned before this fix are not dropped automatically. To reconcile them, back up the database, then use `wp db tables --all-tables` to inventory the physical tables. Compare the numbered site prefixes with the blog IDs in the network's `blogs` table (check all networks if they share the database). Only after confirming that the site ID has no row and the tables are no longer needed, drop the reviewed Data Machine tables by exact name with `wp db query` and `DROP TABLE IF EXISTS`. Do not drop a whole prefix or include tables owned by other plugins.

## Core Tables

### `wp_datamachine_pipelines`

**Purpose**: Reusable workflow templates

```sql
CREATE TABLE wp_datamachine_pipelines (
    pipeline_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    user_id bigint(20) unsigned NOT NULL DEFAULT 0,
    agent_id bigint(20) unsigned DEFAULT NULL,
    pipeline_name varchar(255) NOT NULL,
    pipeline_config longtext NULL,
    created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (pipeline_id),
    KEY user_id (user_id),
    KEY agent_id (agent_id),
    KEY pipeline_name (pipeline_name),
    KEY created_at (created_at),
    KEY updated_at (updated_at)
);
```

**Fields**:
- `pipeline_id` - Auto-increment primary key
- `user_id` - WordPress user who created the pipeline
- `agent_id` - Agent this pipeline belongs to (multi-agent scoping, @since v0.36.1)
- `pipeline_name` - Human-readable pipeline name
- `pipeline_config` - JSON configuration containing step definitions
- `created_at` - Creation timestamp
- `updated_at` - Last modification timestamp

### `wp_datamachine_flows`

**Purpose**: Scheduled instances of pipelines with specific configurations

```sql
CREATE TABLE wp_datamachine_flows (
    flow_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    pipeline_id bigint(20) unsigned NOT NULL,
    user_id bigint(20) unsigned NOT NULL DEFAULT 0,
    agent_id bigint(20) unsigned DEFAULT NULL,
    flow_name varchar(255) NOT NULL,
    flow_config longtext NOT NULL,
    scheduling_config longtext NOT NULL,
    PRIMARY KEY (flow_id),
    KEY pipeline_id (pipeline_id),
    KEY user_id (user_id),
    KEY agent_id (agent_id)
);
```

**Fields**:
- `flow_id` - Auto-increment primary key
- `pipeline_id` - Reference to parent pipeline
- `user_id` - WordPress user who created the flow
- `agent_id` - Agent this flow belongs to (multi-agent scoping, @since v0.36.1)
- `flow_name` - Instance-specific name
- `flow_config` - JSON configuration with flow-specific settings
- `scheduling_config` - Scheduling rules and automation settings

### `wp_datamachine_jobs`

**Purpose**: Individual execution records

```sql
CREATE TABLE wp_datamachine_jobs (
    job_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    user_id bigint(20) unsigned NOT NULL DEFAULT 0,
    agent_id bigint(20) unsigned DEFAULT NULL,
    pipeline_id varchar(20) NULL DEFAULT NULL,
    flow_id varchar(20) NULL DEFAULT NULL,
    source varchar(50) NOT NULL DEFAULT 'pipeline',
    label varchar(255) NULL DEFAULT NULL,
    parent_job_id bigint(20) unsigned NULL DEFAULT NULL,
    status varchar(255) NOT NULL,
    engine_data longtext NULL,
    created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at datetime NULL DEFAULT NULL,
    PRIMARY KEY (job_id),
    KEY status (status),
    KEY pipeline_id (pipeline_id),
    KEY flow_id (flow_id),
    KEY source (source),
    KEY parent_job_id (parent_job_id),
    KEY user_id (user_id),
    KEY agent_id (agent_id)
);
```

**Fields**:
- `job_id` - Auto-increment primary key
- `user_id` - WordPress user who triggered the job
- `agent_id` - Agent this job belongs to (multi-agent scoping, @since v0.36.1)
- `pipeline_id` - Reference to source pipeline, or `'direct'` for ephemeral execution mode
- `flow_id` - Reference to flow that created this job, or `'direct'` for ephemeral execution mode
- `source` - Execution source: `'pipeline'` (standard), `'system'` (system tasks), or `'direct'` (ephemeral)
- `label` - Human-readable label for the job (used by system tasks)
- `parent_job_id` - Reference to parent job for batch execution (child jobs link back to parent)
- `status` - Canonical base execution status (`pending`, `processing`, `waiting`, `completed`, `completed_no_items`, `agent_skipped`, `failed`, `cancelled`)
- `status_reason` - Nullable human-readable detail for the status
- `engine_data` - Engine parameters (source_url, image_url, effects for undo) stored by handlers for downstream use
- `created_at` - Job creation timestamp
- `completed_at` - Completion timestamp

**Note:** `pipeline_id` and `flow_id` are `varchar(20)` to support both numeric IDs and the `'direct'` sentinel value for ephemeral workflows.

### `wp_datamachine_processed_items`

**Purpose**: Deduplication tracking to prevent duplicate processing

```sql
CREATE TABLE wp_datamachine_processed_items (
    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    flow_step_id VARCHAR(255) NOT NULL,
    source_type VARCHAR(50) NOT NULL,
    item_identifier VARCHAR(255) NOT NULL,
    job_id BIGINT(20) UNSIGNED NOT NULL,
    processed_timestamp DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY `flow_source_item` (flow_step_id, source_type, item_identifier(191)),
    KEY `flow_step_id` (flow_step_id),
    KEY `source_type` (source_type),
    KEY `job_id` (job_id),
    KEY `flow_source_ts` (flow_step_id, source_type, processed_timestamp)
);
```

**Fields**:
- `id` - Auto-increment primary key
- `flow_step_id` - Composite identifier: `{pipeline_step_id}_{flow_id}`
- `source_type` - Handler type (rss, wordpress_local, reddit, etc.)
- `item_identifier` - Unique identifier within source type
- `job_id` - Job that processed this item
- `processed_timestamp` - Processing timestamp

**Indexes**:
- `flow_source_item` (UNIQUE) — point lookups + dedupe constraint.
- `flow_step_id`, `source_type`, `job_id` — bulk deletes and filtered audits.
- `flow_source_ts` (since 0.71.0) — covers time-windowed range scans used by `find_stale()` / `has_been_processed_within()`.

### `wp_datamachine_tracked_items`

**Purpose**: Durable source/entity coverage ledger

Tracked items are separate from `wp_datamachine_processed_items`. Processed items remain the short-lived dedupe and claim table for flow execution. Tracked items store long-lived coverage state for source entities that need a durable answer such as discovered, queued, generated, reviewed, intentionally excluded, stale, or failed.

```sql
CREATE TABLE wp_datamachine_tracked_items (
    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    namespace VARCHAR(191) NOT NULL,
    item_id VARCHAR(191) NOT NULL,
    item_type VARCHAR(100) NOT NULL DEFAULT '',
    state VARCHAR(40) NOT NULL DEFAULT 'discovered',
    source_ref VARCHAR(255) NOT NULL DEFAULT '',
    source_revision VARCHAR(100) NOT NULL DEFAULT '',
    source_path VARCHAR(255) NOT NULL DEFAULT '',
    source_line BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
    output_ref VARCHAR(255) NOT NULL DEFAULT '',
    metadata_json LONGTEXT NULL,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    last_job_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY namespace_item (namespace, item_id),
    KEY namespace_type_state (namespace, item_type, state),
    KEY namespace_state (namespace, state),
    KEY source_ref (source_ref(191)),
    KEY updated_at (updated_at)
);
```

**Fields**:
- `id` - Auto-increment primary key
- `namespace` - Consumer/project scope for separating ledgers
- `item_id` - Stable source/entity identifier within the namespace
- `item_type` - Generic type such as `function`, `class`, `hook`, `block`, `endpoint`, `article`, `ticket`, or another consumer-defined type
- `state` - Generic coverage state: `discovered`, `queued`, `generated`, `reviewed`, `excluded`, `stale`, or `failed`
- `source_ref` - Source system or repository reference
- `source_revision` - Source revision, commit, cursor, or equivalent freshness marker
- `source_path` and `source_line` - Optional file/source location
- `output_ref` - Generated artifact, page, document, or other downstream output reference
- `metadata_json` - Consumer-defined metadata for domain-specific facts and relationships
- `first_seen_at`, `last_seen_at`, `updated_at` - Coverage ledger timestamps
- `last_job_id` - Last Data Machine job associated with the tracked state

**Indexes**:
- `namespace_item` (UNIQUE) — stable upsert key.
- `namespace_type_state` and `namespace_state` — coverage summaries by namespace/type/state.
- `source_ref` — source-scoped audits.
- `updated_at` — recent changes and stale-state scans.

### Retired: `datamachine_chat_sessions`

Data Machine no longer owns chat. The legacy `datamachine_chat_sessions` table (network and per-site variants) is no longer created or migrated; `uninstall.php` still drops it if one is left over. Chat sessions are owned by Agents API (`agents/chat`) and host chat runtimes; pipeline transcripts go to the Agents API conversation store registered through the `wp_agent_conversation_store` filter.

### Retired: `datamachine_post_identity`

The per-site post identity index had no writer after Extra-Chill/data-machine#675 and was removed in Extra-Chill/data-machine#4193. Nothing creates or reads it; `uninstall.php` drops a leftover table.

### `wp_datamachine_agents`

**Purpose**: Agent registry for multi-agent architecture (@since v0.36.1)

**Implementation**: `inc/Core/Database/Agents/Agents.php`

```sql
CREATE TABLE wp_datamachine_agents (
    agent_id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    agent_slug VARCHAR(200) NOT NULL,
    agent_name VARCHAR(200) NOT NULL,
    owner_id BIGINT(20) UNSIGNED NOT NULL,
    instance_key LONGTEXT NOT NULL,
    instance_key_hash CHAR(64) NOT NULL,
    provisioning_token CHAR(64) NOT NULL DEFAULT '',
    provisioning_started_at DATETIME NULL DEFAULT NULL,
    provisioned_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    site_scope BIGINT(20) UNSIGNED NULL DEFAULT NULL,
    agent_config LONGTEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (agent_id),
    UNIQUE KEY agent_identity_scope_hash (agent_slug, owner_id, instance_key_hash),
    KEY owner_id (owner_id),
    KEY site_scope (site_scope)
);
```

**Fields**:
- `agent_id` - Auto-increment primary key
- `agent_slug` - Agent identifier for filesystem directory naming and CLI reference; unique together with `owner_id` and the instance key
- `agent_name` - Human-readable display name
- `owner_id` - WordPress user ID of the agent's owner
- `instance_key` / `instance_key_hash` - Materialized instance (`default` unless a runtime asks for another) and its SHA-256 digest, which the unique key uses
- `provisioning_token`, `provisioning_started_at`, `provisioned_at` - Provisioning lease and completion time
- `site_scope` - Optional site the agent is scoped to
- `agent_config` - JSON configuration (AI provider preferences, model settings)
- `created_at` - Creation timestamp
- `updated_at` - Last modification timestamp

Tables created before the identity scope schema had `UNIQUE KEY agent_slug (agent_slug)`. Schema convergence migrates them; see `AgentIdentityScopeUpgrade`.

### `wp_datamachine_agent_access`

**Purpose**: Role-based access control for multi-agent resource sharing (@since v0.36.1)

**Implementation**: `inc/Core/Database/Agents/AgentAccess.php`

```sql
CREATE TABLE wp_datamachine_agent_access (
    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    agent_id BIGINT(20) UNSIGNED NOT NULL,
    user_id BIGINT(20) UNSIGNED NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'viewer',
    granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY agent_user (agent_id, user_id),
    KEY agent_id (agent_id),
    KEY user_id (user_id),
    KEY role (role)
);
```

**Fields**:
- `id` - Auto-increment primary key
- `agent_id` - Reference to the agent
- `user_id` - WordPress user who has access
- `role` - Access level: `'viewer'` (read), `'operator'` (read + execute), `'admin'` (full control)
- `granted_at` - When access was granted

**Role Hierarchy**: `viewer` (0) < `operator` (1) < `admin` (2). Higher roles inherit all lower-level permissions.

### `wp_datamachine_logs`

**Purpose**: Centralized system logs for all agent activity (@since v0.4.0)

**Implementation**: `inc/Core/Database/Logs/LogRepository.php`

```sql
CREATE TABLE wp_datamachine_logs (
    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    agent_id BIGINT(20) UNSIGNED DEFAULT NULL,
    user_id BIGINT(20) UNSIGNED DEFAULT NULL,
    level VARCHAR(20) NOT NULL DEFAULT 'info',
    message TEXT NOT NULL,
    context LONGTEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_agent_time (agent_id, created_at),
    KEY idx_level_time (level, created_at),
    KEY idx_created_at (created_at)
);
```

**Fields**:
- `id` - Auto-increment primary key
- `agent_id` - Agent context for the log entry (nullable)
- `user_id` - WordPress user context (nullable)
- `level` - Log severity: `'debug'`, `'info'`, `'warning'`, `'error'`, `'critical'`
- `message` - Human-readable log message
- `context` - JSON context data (job_id, flow_id, stack traces, etc.)
- `created_at` - Log timestamp

## Relationships

### Primary Relationships

```
Agent (1) ──→ Pipeline (many)
           ──→ Flow (many)
           ──→ Job (many)

AgentAccess: Agent (1) ←→ User (many)  [role-based]

Pipeline (1) → Flow (many) → Job (many)
                ↓
            ProcessedItems (many)

Job (1) → ChildJob (many)  [via parent_job_id, batch execution]
```

### Key Identifiers

**Pipeline Step ID**: UUID4 for cross-flow step referencing
```php
$pipeline_step_id = 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx';
```

**Flow Step ID**: Composite identifier for flow-specific tracking
```php
$flow_step_id = $pipeline_step_id . '_' . $flow_id;
```

**Agent Slug**: Unique string identifier for filesystem and CLI
```php
$agent_slug = 'my-agent'; // maps to agents/{slug}/ directory
```

## Database Operations

### Pipeline Operations

**Create Pipeline**:
```php
$pipeline_id = $db_pipelines->create_pipeline([
    'pipeline_name' => 'RSS to Twitter',
    'pipeline_config' => $config_json
]);
```

**Get Pipeline Config**:
```php
$config = $db_pipelines->get_pipeline_config($pipeline_id);
```

### Flow Operations

**Create Flow**:
```php
$flow_id = $db_flows->create_flow([
    'pipeline_id' => $pipeline_id,
    'flow_name' => 'Morning Posts',
    'flow_config' => $flow_config_json
]);
```

**Get Flow Config**:
```php
$config = ( new \DataMachine\Core\Database\Flows\Flows() )->get_flow( $flow_id )['flow_config'];
```

### Job Operations

**Create Job**:
```php
$job_id = $db_jobs->create_job([
    'pipeline_id' => $pipeline_id,
    'flow_id' => $flow_id
]);
```

**Create Child Job** (batch execution):
```php
$child_job_id = $db_jobs->create_job([
    'pipeline_id' => $pipeline_id,
    'flow_id' => $flow_id,
    'parent_job_id' => $parent_job_id
]);
```

**Fail Job**:
```php
// Abilities API
$ability = wp_get_ability( 'datamachine/fail-job' );
$ability->execute( [ 'job_id' => $job_id, 'reason' => 'Processing failed: timeout exceeded' ] );

// Action Hook (for extensibility)
(new \DataMachine\Core\Database\Jobs\Jobs())->complete_job( $job_id, 'failed - timeout exceeded' );
```

### Processed Items

**Mark Item Processed**:
```php
$context->markItemProcessed($item_id);
```

**Check If Processed**:
```php
$is_processed = $context->isItemProcessed($item_id);
```

### Agent Operations

**Create Agent**:
```php
$result = wp_execute_ability('datamachine/create-agent', [
    'slug' => 'my-agent',
    'name' => 'My Agent',
]);
```

**Check Access**:
```php
$agent_access = new \DataMachine\Core\Database\Agents\AgentAccess();
$can_access = $agent_access->user_can_access($agent_id, $user_id, 'operator');
```

**Grant Access**:
```php
$agent_access->grant_access($agent_id, $user_id, 'operator');
```

## Configuration Storage

### Pipeline Config Structure

```json
{
    "step_uuid_1": {
        "step_type": "fetch",
        "handler": "rss",
        "execution_order": 0,
        "system_prompt": "AI instructions...",
        "handler_config": {
            "rss_url": "https://example.com/feed.xml"
        }
    },
    "step_uuid_2": {
        "step_type": "publish",
        "handler": "twitter",
        "execution_order": 1,
        "handler_config": {
            "twitter_include_source": true
        }
    }
}
```

### Flow Config Structure

```json
{
    "step_uuid_1_123": {
        "prompt_queue": [
            {
                "prompt": "Custom prompt for this flow instance...",
                "added_at": "2026-04-26T00:00:00+00:00"
            }
        ],
        "queue_mode": "static",
        "execution_order": 0
    },
    "step_uuid_2_123": {
        "execution_order": 1
    }
}
```

## Data Access Patterns

### Service Discovery

All database operations use direct repository instantiation:

```php
$db_pipelines      = new \DataMachine\Core\Database\Pipelines\Pipelines();
$db_flows          = new \DataMachine\Core\Database\Flows\Flows();
$db_jobs           = new \DataMachine\Core\Database\Jobs\Jobs();
$db_processed_items = new \DataMachine\Core\Database\ProcessedItems\ProcessedItems();
$db_agents         = new \DataMachine\Core\Database\Agents\Agents();
$db_agent_access   = new \DataMachine\Core\Database\Agents\AgentAccess();
$db_logs           = new \DataMachine\Core\Database\Logs\LogRepository();
```

### Transactional Operations

Database operations maintain referential integrity through foreign key constraints and cascading deletes.

**Pipeline Deletion**: Automatically removes associated flows, jobs, and processed items
**Flow Deletion**: Automatically removes associated jobs and processed items
**Job Deletion**: Sets processed items job_id to NULL
**Agent Deletion**: Removes agent_access grants; optionally removes filesystem directory

### Multi-Agent Scoping

All major tables carry `user_id` and `agent_id` columns for resource isolation:
- Queries filter by `agent_id` when in multi-agent context
- Single-agent mode uses `agent_id = NULL` or `0` (valid state)
- Migration (`datamachine_backfill_agent_ids`) backfills existing resources when agents are created

## Indexing Strategy

### Performance Indexes

- **Pipeline Name** - Fast pipeline lookups by name
- **Flow Pipeline ID** - Efficient flow-to-pipeline joins
- **Job Status** - Quick job status filtering
- **Job Parent ID** - Fast batch child-job lookups
- **Job Source** - Filter by execution source (pipeline, system, direct)
- **Processed Items Composite** - Fast deduplication checks
- **Timestamp Indexes** - Chronological queries and cleanup
- **Agent Slug (unique)** - Fast agent lookups by slug
- **Agent/Time Composite** - Log filtering by agent and time range
- **Level/Time Composite** - Log filtering by severity

### Query Optimization

- **Prepared Statements** - All queries use wpdb::prepare()
- **Selective Columns** - Only required columns retrieved
- **Proper Limits** - Pagination for large result sets
- **Index Hints** - Strategic use of composite indexes

## Migration History

### Key Schema Migrations

| Version | Migration | Description |
|---------|-----------|-------------|
| v0.4.0 | `LogRepository::create_table()` | Added centralized logs table |
| v0.36.1 | `datamachine_migrate_to_layered_architecture()` | Created agents table, migrated filesystem to three-layer dirs |
| v0.36.1 | `AgentAccess::create_table()` | Added role-based access control |
| v0.36.1 | `Pipelines::migrate_columns()` | Added `user_id`, `agent_id` to pipelines |
| v0.36.1 | `Flows::migrate_columns()` | Added `user_id`, `agent_id` to flows |
| v0.36.1 | `Jobs::migrate_columns()` | Added `user_id`, `agent_id`, `source`, `label`, `parent_job_id` to jobs |
| v0.36.1 | `datamachine_backfill_agent_ids()` | Backfilled agent_id on existing resources |

The canonical schema is checked by `datamachine_maybe_ensure_current_schema()` on `plugins_loaded` at priority 5. It runs the idempotent current-schema bootstrap whenever the stored database version or live schema is not current.
