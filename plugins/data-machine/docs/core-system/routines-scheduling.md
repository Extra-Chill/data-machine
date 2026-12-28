# Routines Scheduling

All recurring scheduling in Data Machine — flow schedules and built-in system
task schedules — runs on **Agents API Routines** (v0.17.0). The adapter lives
at `inc/Engine/Scheduling/FlowRoutines.php`; Agents API owns schedule records,
single-flight scheduling, and drift repair.

## Identity contract

| | Routines |
|---|---|
| Hook | `wp_agent_routine_run_scheduled` |
| Args | `['routine_id' => 'flow-N']` |
| Group | `agents-api` |
| Fencing | substrate generations (`agents_routine_generation_<id>`) |
| One-time | single action under `datamachine_run_flow_once` (group `data-machine`) |
| Reconcile | `Registry::reconcile()` via `FlowRoutines::reconcile()` |

`datamachine_run_flow_now` is not a scheduling hook: it carries one-off wakes
(`[flow_id]` / `[flow_id, job_id]`) from queue backpressure deferrals and
stuck-job recovery.

## How it works

- **Flows:** every enabled, non-manual, non-one-time flow is a routine
  `flow-<flow_id>` whose wake target is the `datamachine/run-flow` ability.
  Interval aliases resolve to seconds through `datamachine_scheduler_intervals`;
  cron expressions pass through as routine `expression` triggers,
  which run on the flow's `timezone` when `scheduling_config` has one, and
  otherwise on the site's (Settings → General).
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

## Reconcile

```bash
wp datamachine flows reconcile-schedules         # audit routine coverage
wp datamachine flows reconcile-schedules --apply # repair missing coverage
```
