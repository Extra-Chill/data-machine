# Auth Abilities

**Implementation**: `inc/Abilities/AuthAbilities.php`

The `datamachine/v1/auth` REST routes were retired in #3456. Handler authentication is managed through the REST-visible Data Machine abilities, executed through WordPress core's ability runner:

```
POST /wp-json/wp-abilities/v1/abilities/datamachine/<slug>/run
Content-Type: application/json

{ "input": { ... } }
```

The admin Settings page (Auth Providers tab) and the Pipeline Builder OAuth modal call these through the shared `executeAbility()` client (`inc/Core/Admin/shared/utils/api.js`).

The OAuth provider callback and redirect endpoints are not part of this surface; they remain transport-specific and are owned by the OAuth providers.

## Authentication

Each ability's permission callback enforces `PermissionHelper::can_manage()`. The core ability runner also requires `show_in_rest` and a valid REST nonce for cookie-authenticated callers.

## Response Envelope

The ability runner returns the ability's output directly. Errors return standard REST error objects (`code`, `message`, `data.status`).

## Auth Abilities

| Ability slug | Retired route | Input | Purpose |
| --- | --- | --- | --- |
| `datamachine/list-auth-providers` | `GET /auth/providers` | none | All registered auth providers with type, configured/authenticated status, config fields, callback URL, and account details (`providers`). |
| `datamachine/get-auth-status` | `GET /auth/{handler_slug}/status` | `handler_slug` | Authentication status; for OAuth handlers also mints and returns a single-use `oauth_url`. |
| `datamachine/save-auth-config` | `PUT /auth/{handler_slug}` | `handler_slug`, `config` | Save provider configuration (API keys, client credentials). |
| `datamachine/disconnect-auth` | `DELETE /auth/{handler_slug}` | `handler_slug` | Clear stored account credentials. |
| `datamachine/set-auth-token` | `PUT /auth/{handler_slug}/token` | `handler_slug`, `account_data` | Inject account/token data manually (migration, external flows). |
| `datamachine/refresh-auth` | `POST /auth/{handler_slug}/refresh` | `handler_slug` | Force an OAuth2 token refresh. |

## Example

```bash
curl -X POST https://example.com/wp-json/wp-abilities/v1/abilities/datamachine/get-auth-status/run \
  -u username:application_password \
  -H "Content-Type: application/json" \
  -d '{"input":{"handler_slug":"twitter"}}'
```
