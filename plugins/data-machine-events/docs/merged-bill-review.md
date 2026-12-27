# Merged-bill review

One bill is sometimes imported as two events, one per headliner. A daily scan
finds upcoming pairs with the same venue and start time and different titles,
scores them, and queues likely pairs. Each queued pair is then reviewed by an
agent, which records a verdict. No person has to act on the queue.

## Setup

Reviews are off until an agent is named. Until then the scan queues pairs and
logs that review is not configured.

```bash
wp option update datamachine_events_merged_bill_review_agent <agent-slug>
```

The agent needs a model for the `pipeline` mode, and its owner needs the
`edit_others_posts` capability (or the one returned by
`datamachine_events_write_capability`).

| Filter | Default | Purpose |
| --- | --- | --- |
| `datamachine_events_merged_bill_review_agent` | the option | Agent slug. An empty string turns reviews off. |
| `datamachine_events_merged_bill_review_cap` | `20` | Most reviews one scan may start. |

## Reviews

Each review is a one-step workflow started through
`datamachine/execute-workflow`. It has two tools, `merged_bill_inspect` and
`merged_bill_decide`, and both act only on the pair the job was started for.

| Verdict | Effect |
| --- | --- |
| `merge` | The other post is moved to the trash through `data-machine-events/merge-event-posts` and can be restored. |
| `distinct` | No event changes. The pair is not queued again. |
| `uncertain` | No event changes. The pair is queued again only when a title, date, venue, ticket URL or performer changes. |

A merge is refused, whatever the agent says, unless the current posts share a
venue and start time and either link to the same ticket page or each name the
other's headliner. Two different ticket pages on one ticket site count as
separate shows. A site's home page or general listings page is not evidence.

Human-owned events are never trashed. If one post is human-owned, it is the one
kept. If both are, the merge is refused.

A pair with a review in progress is not given a second one. If a review fails,
the events are unchanged and the pair is tried again on a later scan, after
pairs that have not been tried. Pairs stay queued until the show starts.

## Logs

Once a run's reviews finish, `Merged-bill review run totals.` is logged with
`queued`, `started`, `merged`, `distinct`, `uncertain`, `failed`, `stale` (a
post was no longer published) and `in_progress`. If reviews are still running
at the next scan, the totals are logged then and those count as `in_progress`.
