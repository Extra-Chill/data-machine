# Automations page

The first page of the Data Machine menu lists what runs by itself. An automation is a flow with its pipeline, described by what it does. Pipelines and flows stay the words of the code, WP-CLI and abilities.

- **Each row** says what the automation reads and where the result goes, its schedule, its next run and how the last one went. A pipeline's name is shown as the group its flows belong to.
- **Order:** those whose last run failed, then those that run as a person, then the rest.
- **Filters:** all, failed and paused, by site, and a search of names, groups, sources, destinations and web addresses.
- **Actions:** pause or resume, run now, edit steps and delete.

On a network whose sites work together it lists every site where the user may manage automations, and changes are made on the site the automation is on. See [policy resolvers](../architecture/policy-resolvers.md).

The page uses two abilities, `datamachine/list-automations` and `datamachine/run-on-site`. Its source is in `inc/Core/Admin/Pages/Automations/`.

"Edit steps" opens the [Pipelines page](pipeline-builder.md) of that site with `pipeline` and `flow` in the address. It then shows only that flow, since a pipeline can have hundreds.
