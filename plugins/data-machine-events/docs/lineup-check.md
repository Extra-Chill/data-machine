# Lineup check

An import can match the wrong event and add artists from another show, or tag a
venue or concert series as a festival. A daily task checks events that changed
since its last run, fixes what the repair rules are certain about, and queues
unclear artists for an agent. No person has to act on the results.

## What imports record

When an import adds artists to an existing event, the event stores which ones,
when, and the source, flow ID and job ID, in
`_datamachine_event_lineup_growth`. The last 20 additions are kept. If the
event's own source ran the import, the names in its source data are stored too.
Recording runs after the event is saved. If it fails, a warning is logged and
the import result stays the same.

Only recorded artists can be removed automatically. Artists from an event's
creation, and additions made before this feature, are never touched.

## What is checked

| Finding | Action |
| --- | --- |
| A recorded artist the event does not name, whose own show is elsewhere on an overlapping date | Removed |
| A recorded artist the event does not name, added by one flow to several unrelated events (`shared_stray`) | Removed, or reviewed if the event's own source billed it |
| The same, but another artist on the event has this one in its name ("A feat. B" and "B") | Reviewed by the agent |
| Any other recorded artist that neither the event nor its own source names | Reviewed by the agent |
| A festival term taken from the venue name (`repair-festival-terms` marks it `removable`) | Removed |
| A festival named like the venue | Counted only |
| A festival with 5 or more dates at one venue in one year, spread over more than 21 days | Counted only |

The repair rules are described in [Event upsert system](event-upsert-system.md).
A tour plays each venue once or twice, so a long date spread alone is never a
finding. Artists on real festival events are not checked, because those lineups
are merged on purpose. Human-owned events are never changed.

## Agent review

Reviews are off until an agent is named. Until then events stay queued.

```bash
wp option update datamachine_events_lineup_review_agent <agent-slug>
```

The agent needs a model for the `pipeline` mode, and its owner needs the
`edit_others_posts` capability (or the one returned by
`datamachine_events_write_capability`).

Each event gets a one-step job with two tools, `lineup_review_inspect` and
`lineup_review_decide`, which act only on that event. The agent sees the
listing, the added artists and their other shows.

| Verdict | Effect |
| --- | --- |
| `remove` | The named artists are taken off the event. Only recorded artists the event does not name are accepted. |
| `keep` | No change. |
| `unsure` | No change. |

A verdict is stored in `_datamachine_event_lineup_review`. The event is not
reviewed again until its title, content, dates, venue, festivals or artists
change. If an import adds a removed artist again and nothing else changed, the
stored `remove` is applied again without a new review. A verdict is refused if
the event changed during the review. After three failed reviews, `unsure` is
stored. Past events are not reviewed.

## Limits

| Filter | Default | Purpose |
| --- | --- | --- |
| `datamachine_events_lineup_check_enabled` | `true` | Whether the daily task is scheduled. |
| `datamachine_events_lineup_check_limit` | `10000` | Most changes one run may check. A run also stops after about two minutes. |
| `datamachine_events_lineup_review_agent` | the option | Agent slug. An empty string turns reviews off. |
| `datamachine_events_lineup_review_cap` | `20` | Most reviews one run may start. |

Each run continues where the last one stopped, also after a crash. The
first run starts with the changes of the last day; older events are checked once
they change.

## Totals

Each run logs `Event lineup check totals.` and stores the same totals in its
job. `Lineup review run totals.` follows once the reviews finish. `wp
data-machine-events check quality` shows the latest of both. Single events are
not reported.

A warning is logged when one flow has at least 10 flagged events in a run and
more than three times the average of its own last runs (up to seven). A flow
needs three earlier runs before it can trigger the warning.

## Undo

```bash
wp data-machine-events repair-festival-lineups --events=<ids> --restore
wp data-machine-events repair-festival-terms --events=<ids> --restore
```

Both put the removed terms back. The daily check does not remove a restored
term again, unless a later import adds that artist anew. Fixes change only
artist and festival terms.
