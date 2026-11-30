# AI Tools Ability

**Implementation**: `inc/Abilities/SettingsAbilities.php`, `inc/Engine/AI/Tools/ToolManager.php`

The public `datamachine/v1/tools` REST route was retired in #3456. AI tool discovery is the REST-visible `datamachine/list-tools` ability, executed through WordPress core's ability runner:

```
POST /wp-json/wp-abilities/v1/abilities/datamachine/list-tools/run
Content-Type: application/json

{ "input": { "mode": "pipeline" } }
```

The admin Pipeline Builder calls this through `getTools()` (`inc/Core/Admin/Pages/Pipelines/assets/react/utils/api.js`). Per-tool configuration stays on `datamachine/get-tool-config` / `datamachine/save-tool-config` (see [Settings](settings.md)).

## Authentication

The retired route was public. The ability requires `PermissionHelper::can_manage()`, and the core runner requires a valid REST nonce for cookie-authenticated callers.

## Input

| Key | Description |
| --- | --- |
| `mode` | Optional execution mode (`pipeline`, `system`, …). When set, only tools available in that mode are returned. Replaces the retired route's `context` query parameter. |

## Output

`tools` is keyed by tool ID. Each entry has `label`, `description`, `requires_config`, `configured`, `globally_enabled`, and `modes`.
