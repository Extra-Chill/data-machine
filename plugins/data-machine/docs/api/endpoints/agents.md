# Agents

**Implementation**: `inc/Abilities/AgentAbilities.php`, `inc/Abilities/AgentTokenAbilities.php`, `inc/Core/Auth/AgentAuthorize.php`, `inc/Core/Auth/AgentAuthCallback.php`

## Overview

Agent record and token management is exposed as REST-visible Data Machine abilities and executed through WordPress core's ability runner (`POST /wp-json/wp-abilities/v1/abilities/datamachine/<slug>/run`). The former `datamachine/v1` `/agents*` wrapper routes were retired in #3456. Access grants are managed through the Agents API substrate abilities `agents/list-agent-users`, `agents/grant-agent-access`, and `agents/revoke-agent-access` (Automattic/agents-api#538), keyed by agent slug. The browser authorization flow (`/agent/authorize`, `/agent/auth/*`) remains on `datamachine/v1` because it is a browser-facing redirect/callback transport.

## Authentication

- All agent abilities use the current WordPress user and Data Machine agent capabilities via `PermissionHelper` (`manage_agents`, `create_own_agent`, or `use_tools` depending on the ability).
- Agent bearer tokens populate `PermissionHelper` agent context. Token capabilities can be restricted by a capability ceiling, so a token can be narrower than the owning agent's full Data Machine capability set.
- The `/agent/authorize` and `/agent/auth/callback` routes are browser-facing flow endpoints with open REST permissions, then validate login cookies, nonces, redirect URIs, or callback payloads inside the handler.

Token values are sensitive. `create-agent-token` returns `raw_token` once; `list-agent-tokens` returns token metadata only.

## Ability Reference

| Ability | Permission | Purpose |
|---|---|---|
| `datamachine/list-agents` | `use_tools`, `create_own_agent`, or `manage_agents` | List agents accessible to the caller. `scope=mine` (default, owned + granted) or `scope=all` (admin only). `user_id` for admin queries, `site_id` to filter by site scope, `include_role` to enrich rows with the resolved user's role. |
| `datamachine/get-agent` | `manage_agents` | Fetch one agent by `agent_slug` or `agent_id`, including access grants and directory info. `me: true` resolves the acting principal's own agent (agent-token context, else the user's default agent) and includes `site` metadata — replaces the retired `GET /agents/me`. |
| `datamachine/create-agent` | `manage_agents` or `create_own_agent` | Create an agent. `agent_slug` required; `agent_name` defaults to the slug; `owner_id` defaults to the acting user (admins may pass another user); `config` and `site_scope` optional. Non-admins can only create for themselves, subject to a per-user limit. |
| `datamachine/update-agent` | Agent administration | Update the name, config, or `skill_policy` of `agent` (slug or ID). Set `skill_policy` to `{ "mode": "explicit", "allowed": ["skill-name"] }`; an empty selection clears shared skills without changing own skills. |
| `datamachine/list-agent-skills` | Agent use | Return `own` skill names and descriptions and the `shared` catalog with `picked` and `available` flags. |
| `datamachine/get-agent-skill` | Agent use | Read a skill by `name`. Returns `name`, `description`, `instructions`, and companion `files` (relative names only). |
| `datamachine/save-agent-skill` | Agent edit | Create or replace an own skill from `name`, `description`, and `instructions`. Returns `name`. |
| `datamachine/delete-agent-skill` | Agent edit | Remove an own skill and its files by `name`. Returns `name`. |
| `datamachine/delete-agent` | `manage_agents` | Delete an agent and its access grants. `delete_files: true` also removes the filesystem directory. |
| `datamachine/create-agent-token` | `manage_agents` plus admin access to the agent | Create a bearer token. `label`, `capabilities` (null = all agent capabilities), `expires_in` (seconds) optional. |
| `datamachine/list-agent-tokens` | `manage_agents` plus operator access to the agent | List token metadata for an agent. |
| `datamachine/update-agent-token` | `manage_agents` plus admin access to the agent; no agent token authentication | Update a token by `agent_id` and `token_id` without rotating its secret. Returns the explicit ability allow lists as `before` and `after`. |
| `datamachine/revoke-agent-token` | `manage_agents` plus admin access to the agent | Revoke a token by `token_id`. The token stops working immediately. |

Ability inputs are passed as `{ "input": { ... } }` in the run-request body. Errors surface as native REST errors with HTTP status codes (404 unknown agent, 400 validation, 403 access denied).

For token updates, pass `allow` and/or `remove` (arrays of ability slugs) to edit a structured scope's `ability_allow` without changing other scope fields. Removal wins if a slug appears in both arrays. Removing an explicit grant does not add a deny rule or override category access. Use `capabilities` instead for full replacement, including when the token is unrestricted or stores a plain capability list. An explicit `null` restores the full owner ceiling.

Skill abilities accept `agent` (slug or ID), defaulting to the acting agent when known. Agent tool calls cannot target another agent. Saves accept lowercase hyphenated slugs up to 64 bytes, one-line descriptions up to 1,024 bytes, and Markdown instructions up to 65,536 bytes, without front matter. Replacing instructions preserves companion files.

## Retained Browser Authorization Routes

| Method | Route | Auth model | Purpose |
|---|---|---|---|
| GET | `/agent/authorize` | Browser session | Show consent or redirect to login. |
| POST | `/agent/authorize` | Browser session plus nonce | Approve or deny authorization. |
| GET | `/agent/auth/callback` | Pending `state` | Receive and store an external token for an authorization started by `wp datamachine external connect`. |

Stored external tokens are not exposed over REST. Inspect them with `wp datamachine external list` and `wp datamachine external show <key>`.

### Browser Authorization Parameters

| Parameter | Route | Type | Notes |
|---|---|---|---|
| `redirect_uri` | `/agent/authorize` | string | Required. Validated against the agent allowlist or localhost rules. |
| `action` | `/agent/authorize` | string | `authorize` or `deny`. |
| `_authorize_nonce` | `/agent/authorize` | string | WordPress nonce from the consent form. |
| `code_challenge` | `/agent/authorize` | string | Optional PKCE-style challenge. |
| `code_challenge_method` | `/agent/authorize` | string | Optional challenge method. |
| `state` | `/agent/authorize` | string | Optional opaque client state echoed through redirects. |
| `token`, `agent_slug`, `agent_id`, `error`, `state` | `/agent/auth/callback` | mixed | Callback result fields from the remote authorizing site. `state` must match a single-use pending authorization (15 minute lifetime) recorded by `external connect`; the token is stored under the remote site recorded there. |

## Response Shapes

`get-agent` returns the full agent record:

```json
{
  "success": true,
  "agent": {
    "agent_id": 2,
    "agent_slug": "sarai",
    "agent_name": "Sarai",
    "owner_id": 1,
    "agent_config": {},
    "created_at": "2026-01-01 00:00:00",
    "updated_at": "2026-01-01 00:00:00",
    "agent_dir": "/path/to/agent",
    "has_files": true,
    "access": [],
    "principal_access": []
  }
}
```

With `me: true`, identity lookups additionally return site metadata:

```json
{
  "success": true,
  "agent": { "agent_id": 2, "agent_slug": "sarai" },
  "site": {
    "site_url": "https://example.com",
    "site_name": "Example"
  }
}
```

`create-agent-token` returns the token once:

```json
{
  "success": true,
  "token_id": 123,
  "raw_token": "datamachine_...",
  "token_prefix": "datamachine_abcd",
  "message": "Token created. Save it now - it cannot be retrieved again."
}
```

## Usage Examples

Create a token for an external agent client:

```bash
curl -X POST https://example.com/wp-json/wp-abilities/v1/abilities/datamachine/create-agent-token/run \
  -H "Content-Type: application/json" \
  -u username:application_password \
  -d '{"input":{"agent_id":2,"label":"kimaki-prod","expires_in":2592000}}'
```

Use the returned bearer token to discover the active identity:

```bash
curl -X POST https://example.com/wp-json/wp-abilities/v1/abilities/datamachine/get-agent/run \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer datamachine_..." \
  -d '{"input":{"me":true}}'
```

Start the browser authorization flow for a local client:

```text
https://example.com/wp-json/datamachine/v1/agent/authorize?agent_slug=sarai&redirect_uri=http://localhost:31337/callback&label=local-cli&state=abc123
```
