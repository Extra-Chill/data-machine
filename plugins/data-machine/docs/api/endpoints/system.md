# System Task Abilities

**Implementation**: `inc/Abilities/SystemTaskAbilities.php`, `inc/Abilities/SystemAbilities.php`

The `datamachine/v1/system` REST routes were retired in #3456. System tasks and their prompt overrides are managed through REST-visible Data Machine abilities, executed through WordPress core's ability runner:

```
POST /wp-json/wp-abilities/v1/abilities/datamachine/<slug>/run
Content-Type: application/json

{ "input": { ... } }
```

The admin Agent page (System Tasks tab) calls these through the shared `executeAbility()` client (`inc/Core/Admin/shared/utils/api.js`).

## Authentication

The task list and prompt abilities require `PermissionHelper::can( 'manage_settings' )`; `run-task` and `system-health-check` require `PermissionHelper::can_manage()`. The core runner requires a valid REST nonce for cookie-authenticated callers.

## Abilities

| Ability slug | Retired route | Input | Purpose |
| --- | --- | --- | --- |
| `datamachine/list-system-tasks` | `GET /system/tasks` | none | Registered system tasks with registry metadata plus `last_run_at`, `last_status`, and `run_count` (`tasks`). |
| `datamachine/run-task` | `POST /system/tasks/{task_type}/run` | `task_type`, optional `task_params` | Schedule a task that supports manual runs; returns `job_id`. |
| `datamachine/list-system-task-prompts` | `GET /system/tasks/prompts` and `GET /system/tasks/prompts/{task_type}/{prompt_key}` | none | Every editable prompt with default, variables, override, effective text, and artifact version metadata (`prompts`). |
| `datamachine/set-system-task-prompt` | `PUT /system/tasks/prompts/{task_type}/{prompt_key}` | `task_type`, `prompt_key`, `prompt` | Save a non-empty override. |
| `datamachine/reset-system-task-prompt` | `DELETE /system/tasks/prompts/{task_type}/{prompt_key}` | `task_type`, `prompt_key` | Remove the override; returns the `default` now in effect. |
| `datamachine/system-health-check` | `GET /system/status` (static payload) | optional `types`, `options` | Health diagnostics. The retired status route only echoed the plugin version. |

The `datamachine_task_prompt_variable_definitions` filter still decorates the `variables` returned by `list-system-task-prompts`.
