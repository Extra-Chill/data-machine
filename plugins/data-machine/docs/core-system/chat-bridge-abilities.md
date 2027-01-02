# Chat bridge abilities

A chat bridge connects a chat platform to an agent. It calls two abilities, as a site administrator or over WP-CLI as the host operator:

- `datamachine/resolve-chat-person` tells the bridge who a chat actor is for an agent, and returns the memory to inject.
- `datamachine/run-chat-agent-ability` runs an ability that the site already has, as that agent, for that actor.

Neither is shown in REST or offered to agents as a tool.

If an identity, agent or access-grant database read fails, either ability returns `WP_Error` with code `chat_person_lookup_failed` and status `503`. No actor is admitted and no delegated ability runs. Treat this as a failed verification that can be retried, not as a denial to cache. Genuine denials retain their existing reasons.

`datamachine/link-chat-identity` also refuses to write when it cannot check whether the actor is already linked, returning `chat_identity_lookup_failed` (`503`).

## Run an ability as the agent

| Input | Meaning |
|-------|---------|
| `agent_slug` | The agent to run as |
| `platform`, `actor_id` | The linked chat identity of the person the agent is working for |
| `ability` | Name of the registered ability |
| `input` | Input for that ability. Omit it when the ability takes none |

For example, this saves a note in the agent's own `MEMORY.md`:

```json
{
  "agent_slug": "my-agent",
  "platform": "my-platform",
  "actor_id": "12345",
  "ability": "datamachine/write-self-memory",
  "input": { "section": "Notes", "content": "Deploys run on Tuesdays." }
}
```

The actor is resolved again on every call and needs operator or admin access to the agent. The ability then runs through the Abilities API in the agent's context, with the capabilities of the agent's owner. Its own permission check, input validation and policy apply. The previous context is restored afterwards, also when the ability fails.

The response is the ability's own result or its own `WP_Error`, unchanged. These refusals come before the ability runs:

| Error code | Reason |
|------------|--------|
| `ability_not_runnable_from_chat` | The ability is this one, `datamachine/resolve-chat-person`, or one that links, unlinks or lists chat identities |
| `no_actor` | `actor_id` is empty |
| `actor_not_linked` | The actor is not linked to a WordPress user |
| `agent_not_found` | No agent has this slug |
| `access_denied` | The linked user has no access to the agent |
| `operator_access_required` | The linked user is only a viewer, or a `datamachine_can_access_agent` filter withholds operator access |
| `ability_not_found` | No ability has this name |

## Limit which abilities the bridge can reach

**The bridge's host configuration decides which abilities can be reached.** Data Machine has no allowlist here, and WP-CLI passes most permission checks, so do not rely on an ability's permission check to keep it away from chat. Configure the bridge with the exact ability names it may pass, and never let a chat message or the agent choose a name outside that list.

- `agent_slug`, `platform` and `actor_id` must come from the bridge itself, not from the agent or the message text.
- The agent context does not change the current WordPress user. An ability that checks `current_user_can()` sees the user who called the bridge ability, not the chat actor or the agent's owner.
- An allowed ability that can run other abilities or workflows extends the list with everything it can run.
