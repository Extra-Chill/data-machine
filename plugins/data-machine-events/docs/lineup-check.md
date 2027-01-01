# Lineup check

An import can match the wrong event and add artists from another show, or assign
a wrong term. A daily task checks events that changed
since its last run, fixes what the repair rules are certain about, and queues
unclear artists for an agent. No person has to act on the results.

## What imports record

When an import adds artists, the event stores which ones, when, and the
source, flow ID and job ID in `_datamachine_event_lineup_growth`. The last 20
entries are kept. New records distinguish the initial bill from later additions;
the existing leaked-lineup check still only uses later additions.

A full re-import with a nonempty, successfully resolved bill can withdraw an
artist that was previously added by the exact primary source event and flow.
It cannot claim an existing artist by listing it. When another feed confirms
an artist or the flow explicitly selects it, the artist loses its exclusive
source provenance. Human-owned events, events protected by term checks, and
fill-only imports are not eligible for withdrawals.

Older growth records describe the import that added a term, but the source
label and flow do not prove the exact upstream event. No ownership is inferred
from those records, the post's primary source, or its current terms. Legacy
artists without exact provenance stay attached on re-import. The optional
fragment and leak checks below use independent billing evidence, not source ownership.

## What is checked

| Finding | Action |
| --- | --- |
| A recorded artist the event does not name, whose own show is elsewhere on an overlapping date | Removed |
| A recorded artist the event does not name, added by one flow to several unrelated events (`shared_stray`) | Removed, or reviewed if the event's own source billed it |
| The same, but another artist on the event has this one in its name ("A feat. B" and "B") | Reviewed by the agent |
| A recorded artist the event does not name, when the job that created the event could not be found but may still exist (`source_unknown`) | Reviewed by the agent |
| Any other recorded artist that neither the event nor its own source names | Reviewed by the agent |
| A term that another plugin's [term check](#checking-other-taxonomies) is certain is wrong | Removed |
| A term that such a check finds suspicious | Counted only |

The repair rules are described in [Event upsert system](event-upsert-system.md).
Lineups that a term check protects are not checked, because they are merged on
purpose. Human-owned events are never changed.

## Checking other taxonomies

This plugin registers no term checks, so by default only artists are checked. A
plugin that owns an event taxonomy can add a check by returning an object that
implements
`DataMachineEvents\Core\EventTermCheck`:

```php
add_filter( 'data_machine_events_term_checks', function ( array $checks ): array {
	$checks[] = new Example_Series_Check();
	return $checks;
} );
```

| Method | Purpose |
| --- | --- |
| `taxonomy()` | Slug of the taxonomy. |
| `removable( $event_ids )` | Terms that are certainly wrong, as rows by event ID. |
| `apply( $rows )` | Removes the terms of those rows and keeps its own undo record. Returns `removed` and `failed`. |
| `suspicious( $event_id, $removable )` | Terms that are only counted, as reasons by term ID. |
| `protects_lineup( $event_id )` | Whether the lineup is merged on purpose. The daily check and `repair-lineups` then leave it alone. |

- If all terms of a protecting taxonomy on an event are suspicious, the daily
  check does not leave the lineup alone because of them.
- Each taxonomy has one check; a later entry replaces an earlier one. Entries
  that do not implement the interface, and checks for the performer taxonomy,
  are dropped.
- A check that throws is logged and counted as a failed fix. All checks are
  asked before anything changes, so the event keeps its terms and lineup, and
  the run goes on. Only an error inside `apply()` itself can come after a change.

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
reviewed again until its title, content, dates, venue, artists or other
multi-valued terms change. If an import adds a removed artist again and nothing
else changed, the stored `remove` is applied again without a new review. A
verdict is refused if
the event changed during the review. After three failed reviews, `unsure` is
stored. Past events are not reviewed.

## Limits

| Filter | Default | Purpose |
| --- | --- | --- |
| `datamachine_events_lineup_check_enabled` | `true` | Whether the daily task is scheduled. |
| `datamachine_events_lineup_check_limit` | `10000` | Most changes one run may check. A run also stops after about two minutes. |
| `datamachine_events_creating_job_scan_limit` | `1000` | Most jobs read to find the one that created an event, when it is not in the event's own flow. |
| `datamachine_events_lineup_review_agent` | the option | Agent slug. An empty string turns reviews off. |
| `datamachine_events_lineup_review_cap` | `20` | Most reviews one run may start. |

A changed event may be the real show of an artist that another event got by
mistake, so up to 50 events that share a recorded artist are checked with it.
Each of them is checked this way once per run.

Each run continues where the last one stopped, also after a crash. The
first run starts with the changes of the last day; older events are checked once
they change, unless an optional performer maintenance scan covers them.

## Performer maintenance

All steps are off by default. To preview them, add a filter on the site:

```php
add_filter( 'datamachine_events_performer_maintenance_modes', static fn() => array(
    'changed' => 'report', // Changed events on the daily cursor.
    'archive' => 'report', // Page through old performer terms and their events.
    'merge'   => 'report', // Retire empty joined terms into the first act.
    'unused'  => 'report', // Mark unused terms or delete after the grace period.
    'fragments' => 'report', // Find redundant relationships on existing events.
    'leaks'   => 'report', // Find groups of unnamed artists on unrelated bills.
) );
```

Set each step independently to `apply` to enable writes or `off` to disable it.
`report` does not create terms, change relationships, or start the 14-day grace
period. It reports against the current data: a joined term that still has links
is not listed for retirement until those links are gone. The dry run is scoped to
performer maintenance; it does not disable existing lineup checks and repairs.

Archive repair splits only on semicolons outside parentheses. Commas and plus
signs are preserved within each act; the repair does not change import splitting.
The `fragments` step walks published events independently of the daily change
cursor. Every name in the event-details performer field must resolve literally
(using spelling normalization) to a distinct, attached term. A candidate must
span a boundary between adjacent billed names, with no extra text other than a
billing separator. A substring of just one act is not evidence, and an artist
with another published event that has none of the billed acts is kept. The pass skips
human-owned and protected events, preserves curated aliases, and removes only
the event relationship, never the performer term or its other shows. Use
`report` first to inspect the event/term pairs, then `apply` to write; apply
starts its scan independently of the preview. `fragment_limit` (default 250)
is the maximum number of events scanned per run.

The `leaks` step walks settled published events by ID with its own cursor and
`leak_limit` (default 250, maximum 25,000 events per run); events
with fewer than three artists are passed over quickly. It does not need a
lineup-growth record. The event must have an explicit performer field, with
every billed act resolving to a distinct attached artist. An artist named in
the title, text, billing, or stored creating-job lineup is not a candidate.
If that source lookup is inconclusive, the event is skipped.

An unnamed artist needs a second unnamed artist that occurs with it on at
least three other eligible bills. All four bills must have different headliners,
no billed acts in common, and distinguishable venues. A listing that names the
candidate with the target headliner blocks removal. Five or more unnamed
artists shared with a single other eligible, unrelated bill are also enough,
because an earlier repair may have left a group on two events only. Festivals (by title or event
type), multi-day events, human-owned events, and events with failed or protecting
term checks are skipped. A site with a separate festival taxonomy should use a
[term check](#checking-other-taxonomies) to protect those listings. Restore
exempts the returned relationships from later leak scans.

Events with more than 50 artists or four venue terms, and artists with more
than 200 relationships, are left alone rather than drawing conclusions from
partial results. Preview rows include the event and artist, the other artist
in the pair or group, and the IDs of the supporting events. Switching to `apply`
restarts the cursor and recomputes evidence from live data. Apply plans each
page before writing so repairs on that page do not erase one another's
witnesses. Repairs can reduce the evidence available to later pages; those
uncertain relationships stay attached.

The archive, unused, fragment, and leak scans wrap around at the end. To tune each
run, filter `datamachine_events_performer_maintenance_limits`: `scan_limit`
(default 5,000 performer terms), `archive_limit` (100 candidate event links),
`merge_limit` (25 retirement attempts), and `unused_limit` (100 orphan candidates).
Term counts are not used to decide whether a term is unused. A new relationship
in any status resets its waiting period, even if the relationship is removed later.

## Totals

Each run logs `Event lineup check totals.` and stores the same totals in its
job. `Lineup review run totals.` follows once the reviews finish. `wp
data-machine-events check quality` shows the latest of both. Single events are
not reported for the existing checks. Performer maintenance adds applied and
planned counts to the same totals. `check quality` lists the first 100 dry-run
rows; the run log includes every dry-run row.

`terms_removed` counts removed terms and `terms_flagged` counts events with
suspicious terms, both keyed by taxonomy.

A warning is logged when one flow has at least 10 flagged events in a run and
more than three times the average of its own last runs (up to seven). A flow
needs three earlier runs before it can trigger the warning.

## Undo

```bash
wp data-machine-events repair-lineups --events=<ids> --restore
```

This puts the removed artists back. The daily check does not remove a restored
artist again, unless a later import adds it anew. Terms removed by a term check
are restored with the tools of the plugin that registered it. Fixes change only
artist terms and the terms of checked taxonomies.
