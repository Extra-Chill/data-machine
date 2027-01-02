# Policy Resolvers

Data Machine uses small policy resolvers instead of one shared policy base class. Each resolver reads declarative configuration near the thing it governs, normalizes that policy, and answers one runtime question.

| Resolver | Question | Primary input | Return shape |
|---|---|---|---|
| `ToolPolicyResolver` | Which tools can this request see? | Tool sources, request args, `agent_config.tool_policy` | `array<tool_name, tool_def>` |
| `MemoryPolicyResolver` | Which memory files inject? | Memory registry/config, `agent_config.memory_policy` | `array<filename, metadata>` |
| `DirectivePolicyResolver` | Which directives remain in the prompt stack? | Registered directives, `agent_config.directive_policy` | `array{directives: array, suppressed: array}` |
| `ActionPolicyResolver` | How may one tool invocation execute? | Tool definition, mode, `agent_config.action_policy` | `direct`, `preview`, or `forbidden` |
| `PipelineTranscriptPolicy` | Should the pipeline transcript persist? | Flow config, pipeline config, site option | `bool` |

The shared convention is policy normalization plus explicit precedence. The classes do not share a parent because their return values and call sites are intentionally different.

## Tool Policy Resolver

`ToolPolicyResolver` is the single entry point for runtime tool visibility.

```php
$tools = ( new ToolPolicyResolver() )->resolve( array(
    'mode'       => ToolPolicyResolver::MODE_SYSTEM,
    'agent_id'   => $agent_id,
    'deny'       => array( 'dangerous_tool' ),
    'allow_only' => array( 'safe_tool' ),
    'categories' => array( 'content' ),
) );
```

Current implementation shape:

```text
ToolPolicyResolver::resolve()
    |
    +--> ToolSourceRegistry::gather()
    |       - adjacent_handlers in pipeline mode
    |       - static_registry in every mode
    |
    +--> WP_Agent_Tool_Policy::resolve()
    |       - mandatory Data Machine tools are preserved
    |       - generic allow/deny/category/mode filtering
    |       - access-level and linked-ability permission checks
    |         via DataMachineToolAccessPolicy
    |
    +--> apply_filters( 'datamachine_resolved_tools', ... )
```

Resolution concepts:

| Layer | Meaning |
|---|---|
| Explicit `deny` | Highest-precedence removal list. Pipeline `disabled_tools` becomes this arg. |
| Per-agent `tool_policy` | Read from `agent_config.tool_policy` through `DataMachineAgentToolPolicyProvider`. |
| Categories | Resolved through linked WordPress Abilities, not a separate Data Machine tool category registry. |
| `allow_only` | Narrows optional/static tools. Pipeline `enabled_tools` becomes this arg. |
| Mode preset | Tool definitions declare `modes`; source registry gathers sources by mode. |
| Global/config checks | `DataMachineToolRegistrySource` calls `ToolManager::is_tool_available()` and `is_globally_enabled()`. |
| Final filter | `datamachine_resolved_tools`. |

Adjacent handler tools are different from optional/static tools. They come from the previous and next pipeline steps and represent the workflow's required flow plumbing. They are gathered by `AdjacentHandlerToolSource` before generic policy filtering and are protected by Data Machine's mandatory-tool policy where appropriate. A required adjacent publish/upsert handler with no callable AI tool fails before the model call; request inspection reports the same missing-handler state.

### Abilities In An Agent's Policy

`tool_policy.tools` may name an ability where it names tools:

```php
'tool_policy' => array( 'mode' => 'allow', 'tools' => array( 'web_fetch', 'my-plugin/get-order' ) ),
```

- When tools are registered for that ability alone, the name means those tools, with their own modes, parameters and approval rules.
- Otherwise an allowed ability becomes a tool of that agent only, in every mode, named as WordPress names it: `wpab__my-plugin__get-order`. The ability's own permission check still applies to each call.
- A denied ability removes every tool registered to run it, even one that also runs others.

An agent without a policy doesn't get more tools from this.

### Tools for Runtimes Outside WordPress

Tools in the `runtime` mode are offered only by `datamachine/list-agent-tools`, not to flows. `send_message` and `list_send_targets` are two: they post in another channel or thread as the agent, and find where it can. They work only while the runtime holds one of the agent's chat turns on this site, which its integration tells Agents API through `agents_api_current_chat_claim`. The agent never sees or chooses the run.

`create_automation` lets an agent propose something done on a schedule, or once at a later time, in the conversation it is answering. A run can start by reading what is new from a source. Then it asks the agent the instruction in that conversation, or, with a destination, AI follows the instruction and the result goes there, such as a new post. `list_automation_options` lists the sources, destinations and settings, which come from the site's handlers, so a plugin's handlers are offered too. It becomes a pending action that says what is read, where the result goes and whether anyone reviews it first. Someone in the conversation who may manage flows approves it, and then it's a flow that runs as that person. Posts are drafts unless the agent asks for another status, whatever the site's handler defaults say.

On a network whose sites work together, both tools take a `site`, the address of another one. That site answers with its own handlers, post types, time zone and permission checks, and an approved automation is added there. It needs a destination, since a message can only be answered in the conversation it was set up in. `SiteRequest` does this with a request to the other site, because `switch_to_blog()` doesn't load that site's plugins.

This is off until a network administrator turns it on, since the sites of a network can belong to different people: `wp site option update datamachine_sites_work_together 1`, or the `datamachine_sites_work_together` filter. With it on, the person asking and the agent's owner both have to be able to manage automations on the other site. Sites where they can't are neither listed nor acknowledged to exist.

The same option decides whether the sites share agents and connected accounts. While it's off, someone who administers a site but not the network reaches only the agents of that site, can't change or run as one that a network administrator owns, and can't change what every site uses. Each site then has its own connected accounts, and the main site keeps the network's. Network administrators and WP-CLI are never limited.

`datamachine/list-agent-tools` and `datamachine/run-agent-tool` accept an optional integer `person_id` only from an authorized local WP-CLI caller, never through REST. The WordPress user must exist and pass the same chat-access check as `agents/chat`. The list still shows the agent's saved tool policy and skill reader, not a prediction of what the person can execute.

When running a tool, the person is the current WordPress user and both they and the agent owner must have the required permissions. The agent's tool and approval policies still apply. A tool that runs its own code instead of an ability needs the person to have its `access_level`, which is `admin` unless it declares one. A permission refusal returns `success: false` without staging an action; an allowed action that needs approval is raised for the person without running it. Omitting `person_id` or naming the agent owner leaves the existing execution behavior unchanged.

### Changing Automations

An agent whose policy names the abilities behind flows and pipelines, such as `datamachine/create-pipeline`, gets them as tools that only propose the change. `AutomationToolPolicy` makes each a pending action whose summary names the automation, its steps, settings and next two runs. Someone who may manage flows, and is in the conversation it came from, approves it. A new automation belongs to whoever approved it.

- Every ability in the `datamachine-flow` and `datamachine-pipeline` categories needs approval, as do `run-flow`, `schedule-flow` and `execute-workflow`, unless it is on the class's list of those that only read. A new ability needs it by default.
- `validate_only` doesn't skip approval.
- An agent's own `action_policy` can still override this for a tool.
- Only agents using these as tools are asked. Admin screens, REST, WP-CLI and code that execute the abilities are not.

### The Site's Other Abilities

`datamachine/list-agent-tools` includes one non-deferred, read-only `get_agent_skill` tool when the agent has an own skill or a picked shared skill that is available, even if its tool policy only allows other tools. The description lists those skills by name and description. Call it through `datamachine/run-agent-tool` with a required string `name` to read that skill as the agent.

A site can have hundreds of abilities without a tool. `datamachine/list-agent-tools` with `site_abilities` lists those the agent may use as `deferred`, for a runtime that has its model search them. `datamachine/run-agent-tool` runs the same ones.

| Policy | Abilities |
|---|---|
| None | All |
| `deny` | All but those it denies by name or category |
| `allow` | Those in its `categories`. The `readonly` category means every ability marked `readonly`, and those that read automations |

Discovery skips abilities registered with `meta.datamachine_internal: true`, such as agent, token, job, chat, credential and tracking management. Business integrations, content, email, documents, calendars and automations are eligible. The `agents/` and `wp-coding-agents/` prefixes remain excluded until those packages mark theirs. Unless an `allow` policy covers it, discovery also skips an ability with a tool the agent doesn't have.

Discovered tools run directly by default only when the ability declares WordPress's `meta.annotations.readonly: true`. WordPress then serves it over REST with GET instead of POST, so mark an existing ability only when nothing calls it with POST. Otherwise they ask before changing anything, including when the annotation is missing. An agent's `action_policy` can override the default by tool or category. Registered tools, flows, pipelines, and handlers keep their own behavior.

Each listed tool has an `approval` boolean: `true` means a call can wait for approval, not that every call will. The list uses the tool's action policy and declarations; tools that stage inside their own code can declare `stages_approval: true`. For example, `send_email` stages when called with `on_behalf_of`.

### Opt-In Tools

Some tools are too powerful for default exposure but are still valid in their real modes. They declare those real modes plus `requires_opt_in`.

```php
'modes' => array( ToolPolicyResolver::MODE_SYSTEM, ToolPolicyResolver::MODE_PIPELINE ),
'requires_opt_in' => true,
```

`DataMachineToolRegistrySource` includes such a tool only when `ToolPolicyResolver::isOptInToolAllowed()` sees the tool name in `allow_only`. In practice, that means the flow-step snapshot's `enabled_tools` list opted in.

### Pipeline Disabled Tools

`PipelineToolPolicyArgs::fromConfigs()` converts snapshot config into resolver args:

| Snapshot config | Resolver arg |
|---|---|
| `flow_step_config.enabled_tools` | `allow_only` |
| `pipeline_step_config.disabled_tools` | `deny` |
| `flow_step_config.disabled_tools` | `deny` |

This keeps direct workflows and historical job runs deterministic. Do not re-read persisted pipeline rows while resolving runtime policy.

## Tool Source Registry

`ToolSourceRegistry` is a composition seam, not a policy resolver. It asks named sources for candidate tools before `ToolPolicyResolver` applies policy.

Default source order:

| Mode | Sources |
|---|---|
| `pipeline` | `adjacent_handlers`, then `static_registry` |
| `system` | `static_registry` |
| custom mode | `static_registry` unless `agents_api_tool_sources_for_mode` changes it |

Extension hooks:

| Hook | Purpose |
|---|---|
| `agents_api_tool_sources` | Register source callbacks keyed by source slug. |
| `agents_api_tool_sources_for_mode` | Select source slugs for a mode. |

Data Machine's `datamachine_tools` filter remains the product registry adapted by `DataMachineToolRegistrySource`. The old source filters with Data Machine-specific names are not mirrored.

## Directive Policy Resolver

`DirectivePolicyResolver` applies per-agent directive suppression after directives are registered and before prompt assembly continues.

Policy shape:

```json
{
  "directive_policy": {
    "mode": "deny",
    "deny": ["CoreMemoryFilesDirective"],
    "modes": ["pipeline"]
  }
}
```

Supported modes are:

| Policy mode | Effect |
|---|---|
| `default` | No-op. |
| `deny` | Suppress matching directive classes. |
| `allow_only` | Keep only matching directive classes. |

Policy entries match either the fully-qualified class name or the short class name. The optional `modes` list scopes the directive policy to request modes. The resolver returns both the filtered directive list and the suppressed short names for observability.

Final filter: `datamachine_resolved_directives`.

## Action Policy Resolver

`ActionPolicyResolver` answers a different question from tool policy. Tool policy decides whether the model can see a tool. Action policy decides what happens after the model calls it.

Values use the Agents API vocabulary:

| Value | Meaning |
|---|---|
| `direct` | Execute immediately. |
| `preview` | Stage through `PendingActionHelper` and return an approval-required envelope. |
| `forbidden` | Refuse the invocation. |

Resolution order:

1. Explicit `deny` context list.
2. Per-agent `agent_config.action_policy.tools[tool_name]`.
3. Per-agent `agent_config.action_policy.categories[category]`.
4. Tool-declared default, including per-mode keys such as `action_policy_system`.
5. Mode provider default from `DataMachineModeActionPolicyProvider`.
6. Agents API global default.
7. `datamachine_tool_action_policy` filter.

`ToolExecutor` enforces the result. `preview` requires the tool definition to declare `action_kind`; otherwise Data Machine logs a warning and falls back to direct execution because it cannot safely synthesize replay semantics.

## Pending Action Helper

`PendingActionHelper` is the staging helper used when action policy resolves to `preview`. It saves a pending action in the Agents API store, fires `datamachine_pending_action_staged`, and returns an Agents API `approval_required` message.

The approval envelope includes the action's ID, summary, preview, stored input, and user-facing instructions. It also carries top-level `staged` and `action_id` compatibility fields for internal callers.

Tools should provide self-contained `apply_input`. The accepted/rejected resolution path replays the stored input through the registered pending action handler, so preview staging must not depend on transient local variables.

## Memory and Transcript Policies

`MemoryPolicyResolver` keeps the same convention but filters memory file sets rather than tools. It has two paths: registered memory files for a mode and explicit memory lists from pipeline/flow configuration.

`PipelineTranscriptPolicy` bends the convention because transcript persistence is scoped to a pipeline run, not to an individual agent tool or memory file. It reads flow config, then pipeline config, then the site option.

## Adding Another Resolver

Use this pattern when adding a new policy question:

1. Pick the locus: agent config, flow config, pipeline config, site option, or request context.
2. Pick the return shape that answers the question directly.
3. Normalize invalid or no-op policy to `null` where possible.
4. Write the precedence order in the class docblock before implementing it.
5. Keep the public method named after the question, such as `resolve()`, `resolveForTool()`, or `shouldPersist()`.
6. Add a final filter for extension points.
7. Call the resolver from the one runtime path that consumes the answer.

Avoid a shared base class unless a real consumer needs to handle multiple policies polymorphically and they share both input and output shapes. That is not true for the current resolvers.

## Files

```text
inc/Engine/AI/Tools/ToolPolicyResolver.php
inc/Engine/AI/Tools/ToolSourceRegistry.php
inc/Engine/AI/Memory/MemoryPolicyResolver.php
inc/Engine/AI/Directives/DirectivePolicyResolver.php
inc/Engine/AI/Actions/ActionPolicyResolver.php
inc/Engine/AI/Actions/PendingActionHelper.php
inc/Engine/AI/PipelineTranscriptPolicy.php
inc/Core/Steps/AI/ToolPolicy/PipelineToolPolicyArgs.php
```

## Related Docs

- [Tool Manager](../core-system/tool-manager.md)
- [Tool Execution Architecture](../core-system/tool-execution.md)
- [Memory Policy](../core-system/memory-policy.md)
