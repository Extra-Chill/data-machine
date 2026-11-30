# AI Providers Ability

**Implementation**: `inc/Abilities/SettingsAbilities.php`

The public `datamachine/v1/providers` REST route was retired in #3456. AI provider discovery is the REST-visible `datamachine/get-ai-providers` ability, executed through WordPress core's ability runner:

```
POST /wp-json/wp-abilities/v1/abilities/datamachine/get-ai-providers/run
Content-Type: application/json

{ "input": {} }
```

The admin provider/model selectors call this through the shared `useProviders()` query (`inc/Core/Admin/shared/queries/providers.js`).

## Authentication

The retired route was public. The ability requires `PermissionHelper::can_manage()`, and the core runner requires a valid REST nonce for cookie-authenticated callers.

## Output

| Key | Description |
| --- | --- |
| `providers` | Providers registered in wp-ai-client, keyed by provider ID, each with `label` and `models`. |
| `defaults` | Site default `provider` and `model`. |
| `modes` | Registered agent modes for per-mode model selection. |
| `mode_models` | Saved per-mode provider/model overrides. |
