# Pending Actions

A pending action is a proposed change that waits for a decision. Agents API stores it, checks who may decide, applies it once and announces the outcome. Data Machine adds:

- `PendingActionHelper`, which stages an action and returns the approval envelope;
- handlers for Data Machine's own kinds (content edits, email, memory sections, bundle upgrades);
- resolver grants and signed approval links;
- WP-CLI and admin views;
- deciding an action that belongs to another site of the network.

Actions live in the Agents API table `{prefix}agents_api_pending_actions`, one per site. Agents API creates the table on the first write. Read and decide actions with the Agents API store (`AgentsAPI\AI\Approvals\agents_get_pending_action_store()`) or its abilities.

## Staging

Call `PendingActionHelper::stage( array $args )` (`inc/Engine/AI/Actions/PendingActionHelper.php`).

| Argument | Meaning |
| --- | --- |
| `kind` | Handler key, passed through `sanitize_key()`. Required. |
| `apply_input` | Non-empty, self-contained array given to the handler on approval. Required. |
| `summary` | What the person is asked to approve. |
| `preview_data` | Array shown as the preview. |
| `agent_id`, `user_id` | Who staged it. `user_id` defaults to the current user. Stored as `agent:<id>` and `user:<id>`. |
| `context`, `metadata` | Extra data stored with the action. |
| `resolver_grants` | Agents, system tasks or operators that may also decide. |
| `ttl`, `expires_at` | Lifetime. The default is seven days and the shortest `ttl` is one hour. |
| `action_id` | An ID from `PendingActionHelper::generate_id()`, when the preview needs it before staging. |

The result is the Agents API `approval_required` envelope with top-level `staged => true` and `action_id`. On failure it is `array( 'staged' => false, 'error' => ..., 'error_code' => ... )`.

An action is stored on the site that stages it. Stage before switching to another blog, and carry the target `blog_id` in `apply_input`.

## Approving without asking

A person can have an agent's actions approved instead of being asked, with `agents/set-approval-mode`. Pass the agent's slug, or no agent for all of them. An action the agent raises while answering that person is then stored, applied as them and recorded as automatic, and the agent gets the result. Actions raised by pipelines and background tasks still wait.

While an agent's tool runs, `metadata['tool']` is set to its name, so a person can set approvals for that tool.

Set `'metadata' => array( 'always_ask' => true )` for an action a person must see every time. Stripe payment links and Facebook ads do. See [Agents API](https://github.com/Automattic/agents-api/blob/main/docs/connectors-workflows-operations.md#built-in-approval-store) for the rest.

## Handlers

Each kind needs a `WP_Agent_Pending_Action_Handler` on the `wp_agent_pending_action_handlers` filter. `PendingActionHandler` builds one from callbacks. It uses the approval's receipt before calling the apply callback, so the callback only runs for the approved input, once.

```php
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use DataMachine\Engine\AI\Actions\PendingActionHandler;

add_filter( 'wp_agent_pending_action_handlers', static function ( array $handlers ): array {
    $handlers['example_post_title'] = new PendingActionHandler(
        static function ( array $input ) {
            $result = wp_update_post(
                wp_slash( array( 'ID' => (int) $input['post_id'], 'post_title' => $input['title'] ) ),
                true
            );
            return is_wp_error( $result ) ? $result : array( 'post_id' => $result );
        },
        static fn( WP_Agent_Pending_Action $action ): bool =>
            current_user_can( 'edit_post', (int) ( $action->get_apply_input()['post_id'] ?? 0 ) )
    );
    return $handlers;
} );
```

- The apply callback receives `( array $input, WP_Agent_Pending_Action $action, string $resolver )`. The resolver is the authenticated approval principal from the receipt (for example, `user:42`). Return a `WP_Error` to record the action as `failed`. Check anything that can change between staging and approval again here.
- The optional second callback receives `( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision )` and can only narrow who may decide.
- Rejecting runs no callback.

A handler that implements the interface itself must call `$context['receipt']->consume( $operation, $input )` before it changes anything, and stop unless the result is `true`. The operation is the action kind. A receipt refuses a changed input and a second use.

## Who may decide

The built-in rule lets the person who staged an action, and administrators, decide it. `PendingActionDecisionPolicy` adds to it through `agents_pending_action_can_resolve`:

- A signed link decides exactly the action and decision it was signed for.
- An agent or system task needs a matching resolver grant, even when it runs for someone who may decide.
- An agent never decides what it staged, whether it is named by ID or by slug. A person's saved choice to approve its actions is their decision, not the agent's.

Identity comes from the authenticated actor. `payload` and `context` come from the caller and never establish it.

### Resolver grants

```php
'resolver_grants' => array(
    array( 'type' => 'system_task', 'kinds' => array( 'my_kind' ), 'decisions' => array( 'accepted' ) ),
),
```

| Key | Limits the grant to |
| --- | --- |
| `types` | `agent`, `system_task` or `operator`. |
| `resolvers` | Recorded resolver names, such as `token:42`. |
| `kinds`, `decisions` | Action kinds, and `accepted` or `rejected`. |
| `agent_id`, `session_id` | Actions staged by that agent or in that session. |
| `required_payload_fields`, `required_context_fields` | Decisions that carry these non-empty fields. |

An omitted key does not limit the grant, so name at least the type and kind. A grant works only in the action's own workspace, and the handler's own check still applies.

## Signed approval links

`datamachine/sign-pending-action-resolution` takes `action_id` and an optional `lifetime` in seconds (seven days by default, 30 at most). It returns `approve_url`, `reject_url` and `expires_at`. It signs only for callers that could decide the action themselves. Host code that delivers links to a person can call `SignPendingActionResolutionAbility::execute()`.

Opening a link (`GET /datamachine/v1/actions/resolve-by-token?t=...`) shows a confirmation page. The decision is made by the POST from that page and is recorded for the link, not for a WordPress user. An action that is already accepted or rejected returns that decision; one that can no longer be decided returns `410`.

`SignPendingActionResolutionAbility::rotate_secret()` invalidates every existing link.

## Announcements

Agents API announces each saved outcome once:

- `wp_agent_pending_action_resolved( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, string $resolver )`
- `wp_agent_pending_action_expired( WP_Agent_Pending_Action $action )`

`resolved` also fires when an approved action fails to apply. Check `$action->get_status()`: it is `accepted`, `rejected` or `failed`.

## Surfaces

- Abilities: `agents/list-pending-actions`, `agents/get-pending-action`, `agents/summary-pending-actions`, `agents/resolve-pending-action`, `datamachine/sign-pending-action-resolution`. Over REST, run them at `POST /wp-abilities/v1/abilities/{ability}/run`.
- WP-CLI: `wp datamachine pending-actions list|get|summary|accept|reject`. Select the deciding person with `--user`.

## Multisite

Each site stores its own actions. To decide one from another site of the network, pass the stored `context.wordpress` to `agents/resolve-pending-action`. The decision then runs on the site named by `context.wordpress.blog_id`, with that site's permissions, and only when the stored action names the same site.

## Actions from the earlier table

The `approvals.agents-api-store` migration copies each site's `datamachine_pending_actions` rows into the Agents API store. It runs in the background or with `wp datamachine migrate run`, in batches, and is safe to run again. It announces nothing. Rows that cannot be converted are logged and skipped. The old table stays until Data Machine is uninstalled.

Until a site's migration completes, looking up or deciding an action by ID copies that one row first. Lists show only copied rows.
