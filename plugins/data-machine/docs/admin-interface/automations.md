# Automations page

The first page of the Data Machine menu lists what runs by itself. An automation is a flow with its pipeline, described by what it does. Pipelines and flows stay the words of the code, WP-CLI and abilities.

- **Each row** says what the automation reads and where the result goes, its schedule, its next run and how the last one went. A pipeline's name is shown as the group its flows belong to.
- **Order:** those whose last run failed, then those that run as a person, then the rest.
- **Filters:** all, failed and paused, by site, and a search of names, groups, sources, destinations and web addresses.
- **Actions:** pause or resume, run now, edit, edit steps and delete.

**Add automation** asks for a name, an instruction and a schedule, and optionally what to read first and where the result goes. Without a destination, the agent gets the instruction in a new conversation each time. Posts are drafts unless the person chooses otherwise. **Edit** changes the name, the instruction and the schedule.

**Add another like this** adds a flow to the same pipeline, so both use the same steps. The person names it and can change what it reads, its instruction and its schedule. The rest is copied.

On a network whose sites work together it lists every site where the user may manage automations, and changes are made on the site the automation is on. See [policy resolvers](../architecture/policy-resolvers.md).

The page uses `datamachine/list-automations`, and `datamachine/run-on-site` for everything else, including `datamachine/get-automation-options` and `datamachine/create-automation`. Those two share their checks with the `create_automation` tool of agents, in `inc/Engine/Automations/AutomationBuilder.php`. Its source is in `inc/Core/Admin/Pages/Automations/`.

### Automation abilities

- `datamachine/create-automation` accepts `start_from_now: true` to mark the items returned by the initial source read as seen before the automation can run. It is off by default: by default the first run can include existing items. If the initial read fails, nothing is created. Agent approvals say whether existing items will be skipped.
- Set `paused: true` to create without starting the schedule. When there is no destination, set `session_id` to deliver into a conversation you can access instead of starting a new one.
- `datamachine/update-automation` takes `flow_id` and any of `name`, `instruction`, `schedule`, or `source`. It preserves the flow ID, owner, history, and omitted settings. Pass `source: null` to remove an unshared source step. On a shared pipeline you can change source settings, but not add or remove the step or change its step type. When the source changes, items that are already there count as seen, except those it still had to send. If the source can't be read, nothing changes. Agent requests to update an automation go through the existing approval flow.
- `datamachine/get-automation-options` returns a boolean `ready` for each source and destination. It indicates whether the option can be chosen with its current setup, not whether a particular configuration will fetch or deliver successfully.

The [Pipelines page](pipeline-builder.md) is not in the menu. "Build one from steps" opens it, and "Edit steps" opens it for one automation on its own site, with `pipeline` and `flow` in the address. It then shows only that flow, since a pipeline can have hundreds.
