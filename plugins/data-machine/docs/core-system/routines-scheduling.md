# Routines Scheduling

All recurring scheduling in Data Machine — flow schedules and built-in system
task schedules — runs on **Agents API Routines** (v0.17.0). The adapter lives
at `inc/Engine/Scheduling/FlowRoutines.php`; Agents API owns schedule records,
single-flight scheduling, and drift repair.

## Identity contract

| | Before (bespoke scheduler) | After (routines) |
|---|---|---|
| Hook | `datamachine_run_flow_now` | `wp_agent_routine_run_scheduled` |
| Args | `[flow_id, null, {generation}]` | `['routine_id' => 'flow-N']` |
| Group | `data-machine` | `agents-api` |
| Fencing | DM generation options | substrate generations (`agents_routine_generation_<id>`) |
| One-time | single action, same hook | single action under `datamachine_run_flow_once` (group `data-machine`) |
| Reconcile | `FlowScheduleReconciler` + lock | `Registry::reconcile()` via `FlowRoutines::reconcile()` |

## How it works

- **Flows:** every enabled, non-manual, non-one-time flow is a routine
  `flow-<flow_id>` whose wake target is the `datamachine/run-flow` ability.
  Interval aliases resolve to seconds through `datamachine_scheduler_intervals`;
  cron expressions pass through as routine `expression` triggers.
- **System schedules:** each entry from the `datamachine_recurring_schedules`
  filter becomes a routine `system-<schedule_id>` targeting the
  `datamachine/dispatch-system-task` ability, which fans ticks out into DM jobs
  (per-agent schedules fan out one job per active agent) and records rejection
  telemetry via `RecurringRejectionTracker`.
- **Boot:** the registry is in-memory per request, so `FlowRoutines::boot()`
  re-declares every persisted flow and active system schedule on `init`. The
  bridge checks the persisted recurrence signature (interval seconds or cron
  expression) before querying Action Scheduler. Boot still reads the Data
  Machine flow table, but unchanged declarations do not query Action Scheduler.
- **Repair:** Agents API runs `wp_agent_routines_reconcile` hourly via WP-Cron.
  This pass checks live coverage rather than trusting schedule records, repairs
  missing chains, collapses duplicates, and removes orphans. An explicit
  reconcile is still available via the CLI and ability; apply mode uses the
  same substrate lock as the hourly pass.
- **First run:** Data Machine still applies `first_run_callback` / `first_run_arg`
  when registration creates a fresh interval chain for a system schedule.
  Agents API does not yet accept a first-run timestamp for interval routines.
- **Permission:** the substrate defaults to deny for scheduled ability
  execution. `FlowRoutines::filter_ability_permission()` allows only routines
  actually registered this request, targeting `datamachine/run-flow` or
  `datamachine/dispatch-system-task`.

## Migration

Boot does not cancel legacy generated actions (hook `datamachine_run_flow_now`,
args `[flow_id, null, {generation}]`). Use the explicit migration command to
inspect and cancel them:

```bash
wp datamachine flows migrate-routines            # dry run: prints the plan
wp datamachine flows migrate-routines --apply    # cancel legacy chains now
wp datamachine flows reconcile-schedules         # audit routine coverage
wp datamachine flows reconcile-schedules --apply # repair missing coverage
```

First runs after the migration shift by up to `min(interval, 3600)`s because
the substrate staggers the new chains deterministically per routine id.
`datamachine_run_flow_now` remains a live hook for queue backpressure deferral
ticks and is scheduled to retire one release after this migration.
