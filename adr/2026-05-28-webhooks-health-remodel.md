---
title: Webhook endpoint health remodel
date: 2026-05-28
status: proposed
area: framework
tags: [webhook, health, circuit-breaker, reliability, outbox]
---

# Webhook endpoint health remodel

> Each webhook gets its own health state: HEALTHY, DEGRADED (deliveries paused for now), SUSPENDED (stopped, still trying to recover) or DISABLED (off).
> A failing endpoint is paused, tried again after longer and longer waits, and recovers by itself on a real success; a suspension always ends in a decision.
> It replaces the failure counter (`errorCount`) that switches a webhook off for good, behind the `WEBHOOKS_REWORK` flag.
> Health decides *whether* a delivery may go out; it never changes *how* it is sent.

Tracking: [shopware/shopware#16565](https://github.com/shopware/shopware/issues/16565) (follow-up to [#16560](https://github.com/shopware/shopware/issues/16560)).
Foundation: [`adr/2026-04-14-webhook-outbox-transport.md`](2026-04-14-webhook-outbox-transport.md).

## Context

The webhook rework ships in stages, called phases.
Phase 1, already built, writes each business event (something that happens in the shop that apps can subscribe to, such as an order being placed) to an *outbox* first: an entry in the webhook event log (the history of what was sent and how it went) plus a delivery row (the to-do item for sending it).
A worker (a background process) then picks the row up and sends it to the app.
Synchronous delivery uses the same rows.
A *deliverable* row is one that is ready to be sent, and a delivery is *in flight* while a worker is sending it.
A *held* row is one that waits and is not sent; its delivery status is `paused`.
The *transport* is the Phase 1 code that picks these rows up and sends them.
While it sends, the transport takes a per-app delivery lock: one worker at a time delivers an app's events.
First attempts go out in the order the events were written; a retry can arrive after newer events.
Phase 2 is not part of this record.
Phase 3, a later stage of the rework, has its own decision record; it adds separate delivery queues inside one app, a cap on the number of held rows, and a way to send failed events again.
Phase 1 replaced how deliveries are sent, but failures are still handled by the old failure counter:

1. Every failed delivery raises the webhook's `errorCount` by one.
2. When `errorCount` reaches 10, the webhook's `active` field is set to `false` and stays off until someone switches it back on.

```mermaid
flowchart LR
    subgraph TODAY ["Today: one counter for every failure, switched off for good"]
        direction TB
        E["401 / timeout / TLS / 503<br/>all the same to the counter"] --> C["errorCount + 1"]
        C -->|">= 10"| D1["active = false<br/>off for good"]
        D1 --> D2["only a person can<br/>switch it back on"]
    end

    style C fill:#f96,stroke:#333
    style D1 fill:#c33,stroke:#333,color:#fff
    style D2 fill:#c33,stroke:#333,color:#fff
```

One counter cannot tell a `503` (server briefly down) from a `401` (credentials rejected), so the only outcome it can reach is switching the webhook off for good:

| Problem | Impact |
|:---|:---|
| **No error categories.** One counter for every failure. | A `401` and a `503` count toward the switch-off at the same rate. |
| **No automatic recovery.** `active = false` is an off switch. | A 10-minute outage still needs a person to switch the webhook back on, often hours later. |

The parties are the **operator** (the merchant running the shop), the **app vendor** (who owns the endpoint) and **Shopware** (which sends the deliveries).

Running example: an app's endpoint starts answering `503` at 12:00 and stays broken until 22:15.

## Decision

Every webhook gets its own **health state**, behind the existing `WEBHOOKS_REWORK` flag.
With the flag off, the shop behaves exactly as it does today: the health code does nothing (details under [Building blocks](#building-blocks)).

```mermaid
stateDiagram-v2
    direction LR
    [*] --> HEALTHY
    HEALTHY --> DEGRADED: 5 temporary failures
    DEGRADED --> HEALTHY: trial 2xx / idle / reset *
    HEALTHY --> SUSPENDED: rejection streak
    DEGRADED --> SUSPENDED: rejection streak / all waits tried
    SUSPENDED --> DEGRADED: trial 2xx (after the wait)
    SUSPENDED --> DISABLED: 7 days
    SUSPENDED --> HEALTHY: reset *
    DISABLED --> HEALTHY: reset *
    note right of DISABLED
        operator deactivate: any state → DISABLED
        (origin operator: survives app updates
        and the app's own calls; only the operator undoes it)
    end note
```

| State | New events | Delivery | Way out |
|:---|:---|:---|:---|
| **HEALTHY** | written as deliverable rows | yes | none needed |
| **DEGRADED** | written as held (`paused`) rows | paused; one trial at a time after each wait | trial `2xx`, or an automatic return to HEALTHY when nothing is waiting (nothing held, nothing in flight; called *idle promotion*) |
| **SUSPENDED** | **skipped: no row, nothing written** | no; rows queued before the suspension stay held, and rows older than 24 hours are cancelled when they would be sent again | after each wait one delivery is tried: the oldest held one, else the next new event; each `2xx` moves it one state toward HEALTHY. App install/update → HEALTHY. 7 days → DISABLED |
| **DISABLED** | no | no; everything undelivered is cancelled | disabled by escalation (Shopware switched it off automatically after the time limit): app install/update or a manual switch-on. Disabled by the operator: **only the operator** undoes it |

| Diagram label | Meaning |
|:---|:---|
| 5 temporary failures | `degraded_threshold_count` (see [Defaults](#defaults)); every failed attempt counts, retries of the same delivery included; counted only while the webhook is HEALTHY |
| rejection streak | 3 `401`/`403` in a row with no `2xx` in between; `410` suspends at once; `404` counts as temporary |
| reset \* | a clean slate from an app install/update (DISABLED: only when disabled by escalation), the app's reactivate API (refused when the operator disabled it), or a manual switch-on |
| 7 days | the start of the suspension plus `max_suspended_days`. The start is kept if the webhook is suspended again before it recovers. The clock pauses while the app is deactivated. |

The rules:

1. **Every result gets a category.**
   A fixed rule (same input, same answer) sorts each result into temporary, rejection or this-message-only ([Error classification](#error-classification)).
   Suspension needs 3 rejections in a row, so a single stray `401`/`403` from a firewall or a content delivery network (CDN) check can't cause it.
2. **One recovery schedule for DEGRADED and SUSPENDED.**
   After each wait, exactly one delivery goes out as a trial.
   Each `2xx` climbs exactly **one state** toward HEALTHY.
   An app install or update also resets health fully (a *clean slate*).
3. **Queued work is held, not dropped.**
   Rows queued when a webhook leaves HEALTHY are held.
   When they would go out again, rows older than 24 hours are cancelled instead of arriving stale, and stay replayable (they can be sent again later).
   Only DISABLED cancels everything held.
4. **State changes are pushed.**
   Every state entry emits a lifecycle event (a business event that apps and automations can subscribe to); SUSPENDED and DISABLED also write an Admin notification.
5. **The operator's off switch wins.**
   Health records who disabled the webhook: `operator`, or `escalation` when Shopware did it automatically.
   Apps read it as `disabledOrigin` on the state endpoint and as `origin` on the disabled event.
   Automation never undoes an operator's decision; only the operator's `PATCH active = true` does.
6. **Suspension has an end.**
   SUSPENDED becomes DISABLED after a configurable number of days, 7 by default.

Health is per webhook: an app with five subscriptions has five separate health states, and a `401` on the customer webhook does not pause the order webhook.
One timing caveat: until Phase 3 lets apps split their webhooks into separate delivery queues, all webhooks of one app share one per-app delivery lock.
A failing webhook can therefore *delay* the app's other webhooks, but never degrade or disable them.
Blame is per webhook; delivery speed is shared per app.

### Building blocks

1. **The health service** owns the health records and every state change.
2. **The classification** is a fixed lookup from HTTP status to a category: same input, same answer, no database, no clock.
   Status `0` means no response arrived.
   Everything stateful stays in the health service.
3. **The gate.**
   For each new event, the code that queues new events (the dispatch) asks the health service: deliver, hold or skip.
   The transport writes exactly that answer: a deliverable row (HEALTHY), a `paused` row (DEGRADED), or nothing at all (SUSPENDED, DISABLED).
   Nothing later decides again.
   If the state changes at the same moment, the answer can be out of date for a moment.
   It fixes itself in both cases.
   A deliverable row on a webhook that just suspended goes out once, and its result counts like any other.
   A `paused` row on a webhook that just recovered is resumed within a minute by the *health tick*, the health check that runs every 60 seconds.
4. **The `paused` delivery status** is the held state.
   Workers never pick it up, so health controls delivery only by pausing and releasing rows.
   The Phase 1 code that picks up, locks and sends rows does not change.
   Only the cleanup after a worker crash (*crash recovery*, which handles deliveries a crashed worker left half-done) now checks health ([below](#new-events-and-the-queued-backlog)).
5. **The `WEBHOOKS_REWORK` flag** is the Phase 1 flag; off keeps the old failure handling.
   While it is off, no health work is done: each place where health code can start checks the flag first.
   Those places are the worker asking the transport for messages, the queuing of new events, the handling of delivery results, the code that reacts to app installs and updates and to changes of the `active` field, and the health routes.
   Admin notifications come only from lifecycle events, so they stop as well.

```mermaid
flowchart TD
    EV["New business event"] --> GATE{"gate:<br/>health state?"}
    GATE -->|"HEALTHY"| CLAIM["deliverable"]
    GATE -->|"DEGRADED"| HELD["held<br/>(paused; cap from Phase 3)"]
    GATE -->|"SUSPENDED / DISABLED"| SKIP["skipped<br/>(no row, nothing written)"]
    GATE -->|"SUSPENDED, wait over,<br/>nothing held: one trial"| CLAIM

    subgraph OUTBOX ["delivery rows (by status)"]
      CLAIM
      HELD
    end

    CLAIM --> RECV["Phase 1 transport<br/>(lock, pick up, send)"]
    RECV --> CLS["classification"]
    CLS --> HS["health service<br/>records success / failure"]
    HS -->|"state + counters"| WH[("health records")]
    HS -.->|"pause / release / resume / drop"| OUTBOX
    HS -.->|"state entry"| NOTIF["lifecycle events<br/>(activated / degraded /<br/>suspended / disabled)<br/>+ Admin notification<br/>(SUSPENDED, DISABLED)"]
    TICK["health tick (60 s,<br/>started by the delivery worker):<br/>every time-based job,<br/>in the order listed under Recovery"] -.->|"release one<br/>(DEGRADED + SUSPENDED)"| HELD
    REC["reactivate (Admin / API)"] --> HS

    style OUTBOX fill:#eef,stroke:#88a
    style RECV fill:#69c,stroke:#333,color:#fff
    style HS fill:#4a9,stroke:#333,color:#fff
    style HELD fill:#f90,stroke:#333,color:#fff
```

Health and the transport meet at the delivery status: health writes pause, release, resume and drop, and the transport sends deliverable rows.
Each reads the other only where a decision needs it.
Before health changes the status of a webhook's rows, it checks that webhook's state again while other writes to the webhook wait.
Health also reads the delivery rows when it releases or admits a trial.
The transport reads the health state in one place only, crash recovery.

### New events and the queued backlog

The gate decides only *new* events.
When a webhook changes state it usually still has queued rows the workers haven't sent; left deliverable, they would keep hitting an endpoint that was just judged bad.

```mermaid
flowchart TD
    subgraph NEW ["A new event arrives"]
        G{state?}
        G -->|"HEALTHY"| NQ["deliverable row<br/>→ sent"]
        G -->|"DEGRADED"| NP["paused row<br/>→ held (cap from Phase 3)"]
        G -->|"SUSPENDED / DISABLED"| NS["skipped<br/>(no row, nothing written)"]
    end
    subgraph OLD ["The existing backlog at a state change"]
        T{change}
        T -->|"→ DEGRADED / → SUSPENDED"| BP["deliverable rows → paused<br/>(held; cap from Phase 3)"]
        T -->|"→ DISABLED"| BD["everything undelivered<br/>cancelled (log → FAILED,<br/>replayable)"]
    end
    BP -->|"recovery: rows<br/>younger than 24 h"| RES["resumed,<br/>sent in order"]
    BP -->|"older than 24 h<br/>(at resume or release)"| CAN["cancelled<br/>(log → FAILED,<br/>replayable)"]

    style NP fill:#f90,stroke:#333,color:#fff
    style BP fill:#f90,stroke:#333,color:#fff
    style RES fill:#4a9,stroke:#333,color:#fff
    style BD fill:#999,stroke:#333,color:#fff
    style CAN fill:#999,stroke:#333,color:#fff
```

- **DEGRADED holds.**
  Deliverable rows change to `paused` in one bulk update (a *flip*; pausing, resuming and cancelling each work this way) and resume on recovery.
- **SUSPENDED holds too, with an age limit.**
  Held rows wait for recovery or DISABLED, but nothing older than **24 hours** (always 24 hours, measured from when the row was created) is ever sent again.
  The check runs wherever held rows would go out again, for a bulk resume and a single release alike; too-old rows are cancelled there, and the replay feature (an API that comes with Phase 3) is how to get them back.
- **Cancelling removes only the delivery.**
  The event's log entry stays: FAILED, with its content kept and replayable, and with a reason that says which path cancelled it.
  The reason tells four cases apart: a held row past the age limit, an extra deliverable row or a crash leftover (a delivery a crashed worker left half-done) on a SUSPENDED webhook, anything undelivered on a DISABLED webhook, and a held row of a webhook that was deleted.
  A wrong suspension costs time, never queued work younger than a day.
- **Every return to HEALTHY resumes the held rows** (age limit applied), whether through the schedule, a manual switch-on, the API or an app reset.
  No held row outlives recovery.
- **New events during SUSPENDED are skipped: no row, nothing written.**
  DEGRADED keeps new work and SUSPENDED drops it.
  That difference *is* what separates the two states, and skipping costs no database work.
  Apps can bound the skipped window with `suspendedSince` on the app's state endpoint (`GET /api/app-system/webhook/state`, written `GET /state` below).
- **The order of held rows is kept, but a gap can exist.**
  Held rows resume ahead of newer traffic, oldest first, in the order they were written.
  After recovery the receiver sees the events from before the suspension, then a gap (the skipped window), then live traffic.
  Each delivered event carries a running number in the `X-Shopware-Sequence` header.
  Skipped events never got one, so the receiver can't spot the gap in the numbers.
  The gap shows only on `GET /state`, and the Admin notification marks the suspension and the recovery.
- **The transport doesn't change, apart from crash recovery (below).**
  `paused` just isn't picked up; held rows come back only through a single release or a bulk resume, and each flip is one all-or-nothing database change.
  The transport stores what the gate decided; there is no second decision.
- **Two timing mismatches fix themselves.**
  A row written deliverable on a webhook that just suspended goes out once, and its result counts like any other.
  A row written `paused` on a webhook that just recovered is resumed by the health tick within a minute.

A delivery already in flight when the state changes:

| Situation | What happens |
|:---|:---|
| A worker is mid-delivery during a state change | The HTTP call finishes and its result is recorded like any other, or ignored if its delivery row was already deleted. |
| A crash leftover is re-queued on a webhook that is now SUSPENDED | It must not just go out. Crash recovery cancels it before a worker can pick it up, and the health tick cancels any extra deliverable row; only the one row released on purpose may be in flight. |
| The webhook becomes DISABLED | Everything undelivered (queued, held, in flight) is cancelled; the operator's off switch also cancels deliveries that could still have been sent. A worker that finishes after its row was deleted changes nothing. |

If holding the backlog fails after a webhook is suspended (for example because the database write fails), the next health tick cancels every deliverable row except the one kept as the trial, and the cancelled rows stay available for replay.

**Crash recovery reads the health state.**
Phase 1's crash recovery frees rows that a crashed worker left in flight, and what it does with them depends on the webhook's state, read while other writes to that webhook wait.
For a HEALTHY webhook the rows go back to the queue, as before.
For a DEGRADED webhook they are held again, keeping their attempt count, and a later tick releases the next trial.
For a SUSPENDED or DISABLED webhook they are cancelled and stay replayable.

**What a flip costs, and why it is bounded.**
A flip is one large write.
Anything else that needs those rows, such as a worker picking up deliveries, waits until it finishes, so that waiting time holds up webhook delivery directly.
It writes *two* tables, because the delivery status is stored both on the delivery row and on the much larger event log row, and the transport reads the event log's copy when it picks rows up.
The event log also stores request and response content (about 3 KB per row), so once the table no longer fits in the database's memory cache (MySQL calls it the buffer pool) its write takes most of the time.
Measured for a pause flip on MySQL 8.4 with a 128 MB buffer pool:

| Rows touched | Waiting time (delivery + event log) |
|---:|---:|
| 1,000 | ~55 ms |
| 10,000 | ~370 ms |
| 100,000 | ~8.7 s |
| 1,000,000 | ~184 s |

Cancelling the held rows (deleting the delivery rows and marking their log entries FAILED, the same operation as the automatic move to DISABLED) has the same shape and size.
The large counts need two faults at once: dead workers build a big backlog, *then* the state changes.
So 100,000 rows and above describe a shop whose workers are down, not a running shop.
The waiting time is also bounded on purpose, but not by this change: a **cap on held rows** (default 10 000, about 0.4 s per flip) comes with Phase 3, planned for the same release.
It limits every *held set* (the held deliveries of one webhook), both the DEGRADED hold and the SUSPENDED hold.
Until that cap ships, a held set has no upper limit.
The full cap contract is under [Must ship together](#must-ship-together).

### Error classification

Failures come in three categories.
**Temporary**: probably passes, worth retrying.
**Rejection**: the endpoint itself refuses us, and retrying won't change the answer.
**This message only**: the message is the problem, and the endpoint's health must not suffer for it.

The classification takes only the HTTP status and returns one category, with no other input and no state; status `0` stands for a network failure without a response.
The classification only says *what category* of failure it was.
*When* to retry is decided separately by the delivery code: it takes the next retry time from Phase 1's retry schedule (waits of 5 s, 30 s, 5 min, 30 min, then 4 h) and, for a `429`, applies the server's own wait-time hint (the `Retry-After` header).

| Response | Delivery | Health |
|:---|:---|:---|
| `2xx` | success | reset both failure streaks (temporary and rejection), clear the wait; DEGRADED → HEALTHY |
| `404`, `408`, `5xx`, network, name lookup (DNS), timeout, failed secure-connection (TLS) setup | retry with growing delays, between 5 s and 4 h | temporary streak + 1 for every failed attempt, retries included; reaching the threshold → DEGRADED (from HEALTHY only) |
| `429` (rate limited) | retry after `Retry-After`, between 1 s and 4 h | temporary streak + 1 for every failed attempt; counts toward the DEGRADED threshold (from HEALTHY only) |
| `400`, every other unlisted `4xx` | fail at once | **no health change**: the message is the problem, not the endpoint |
| `3xx` (a redirect; Shopware does not follow redirects) | fail at once while the webhook is HEALTHY or DISABLED; while it is DEGRADED or SUSPENDED the row is held again, like any temporary failure | temporary streak + 1. A lasting redirect is endpoint setup, not message content, so it moves the webhook to DEGRADED instead of failing silently forever. |
| `401`, `403` (credentials rejected) | fail at once | rejection streak + 1; a streak of `non_transient_threshold_count` (default 3) → SUSPENDED. One count per delivery (these fail at once, so there is no retry), reset by any `2xx`; temporary failures neither add to it nor reset it. |
| no response, because the shop's own rules for outgoing requests refuse to send it (for example to a private address) | fail at once | counted as one rejection, like a `401`: the request never leaves the shop, so a retry would get the same refusal |
| `410` (gone for good) | fail at once | → SUSPENDED at once: `Gone` is the endpoint saying it was retired |

"From HEALTHY only" means the temporary-failure threshold only moves a webhook from HEALTHY to DEGRADED.
Once a webhook is DEGRADED or SUSPENDED, temporary failures feed the [recovery schedule](#recovery-one-schedule-for-degraded-and-suspended) instead.

Why the lines are drawn here:

- **`400` and unlisted `4xx` never touch health.**
  One malformed event must not block thousands of good ones.
  The default branch has no health effect, so no status class goes unhandled.
- **One `401`/`403` is a blip, not a verdict.**
  Firewalls, CDN challenges and OAuth gateways send stray auth errors in front of healthy endpoints, so suspension needs a streak (`non_transient_threshold_count`, default 3, no `2xx` in between).
  Waiting for a streak costs a couple of failed deliveries.
  Suspending on the first one would stop delivery because of a single stray response.
  No mainstream platform suspends on a single response.
- **`404` is temporary.**
  It is usually a deploy or setup change in progress, and a *lasting* `404` still leads to DEGRADED.
  `410 Gone` is the explicit retirement signal and suspends at once.
- **Errors while setting up the secure connection (TLS) are temporary.**
  Certificate renewals, CDN restarts and DNS hiccups cause single TLS errors, and a lasting misconfiguration still reaches the threshold.
  Some tools that test whether a server can be reached treat name-lookup and TLS errors as final; this design deliberately doesn't ([Alternatives](#tls-failures)).
- **`Retry-After` is kept between 1 s and 4 h**; a value outside that falls back to the schedule.

### Recovery: one schedule for DEGRADED and SUSPENDED

Recovery works like a circuit breaker, a safety cut-off for a failing service: stop sending to a failing endpoint, wait, then let exactly one *trial* delivery through and judge its result.
Both DEGRADED and SUSPENDED use the same mechanism:

- **One schedule.**
  `cooldown_schedule_seconds` (5 min → 4 h), per webhook.
  Each entry on it is a *step*, counted from 0; the current step's length is the *wait*.
  Step 0 must be longer than the time limit for one delivery call (20 seconds), so that deliveries already in flight when the webhook left HEALTHY finish before the first trial; the configuration requires at least 21 seconds.
- **One delivery at a time.**
  When the wait is over, one row is released as the trial.
- **One success rule.**
  A `2xx` climbs exactly one state toward HEALTHY.
- **One clock.**
  The health tick runs every 60 s and handles every time-based job with a quick lookup per webhook.
  Each tick runs its jobs in this order:
  1. push back the start of the 7-day clock for webhooks of deactivated apps, so deactivated time doesn't count;
  2. move webhooks suspended past the limit to DISABLED (skipping deactivated apps);
  3. release due trials and promote idle webhooks;
  4. cancel extra deliverable rows of SUSPENDED webhooks (crash leftovers);
  5. resume rows that a timing mismatch left held on webhooks that are already HEALTHY;
  6. cancel what is still undelivered on DISABLED webhooks;
  7. cancel held rows of deleted webhooks.

  The move to DISABLED comes before the releases, so a webhook past the limit gets no last trial.
  It uses short transactions, each locking one webhook's health record, and makes no HTTP calls; released rows go out through the normal worker path.
  When it starts after a period without ticks (the heartbeat, a timestamp saying when the last tick finished, is missing or older than two intervals), it first corrects any health record that disagrees with the webhook's on/off switch (`active`); see [Storage and APIs](#storage-and-apis).

**What drives the clock.**
The delivery worker triggers the tick each time it asks the transport for messages; a scheduled task does not.
How often a scheduled task runs depends on what starts it on the server: cron (the server's timed job runner) or the admin worker (which runs only while someone has the Admin open), commonly about every 10 minutes, so it cannot keep 60 s.
A timer inside each worker process allows one tick per interval per worker.
Every worker runs the checks; on purpose, no single worker is in charge.
Every job either updates a record only if nobody else changed it meanwhile, or handles one webhook at a time while other writes to that webhook wait.
So two workers running the same job only repeat a few quick lookups and never make a wrong state change.
After a completed tick the worker writes the heartbeat (stored with the shop's internal settings) that the health-status endpoint reports as `lastTickAt`.
If no worker is running, nothing is delivered and so nothing needs judging; whenever deliveries happen, a worker is running and the clock ticks.

```mermaid
flowchart LR
    TICK["tick (60 s)"] --> DUE{"wait<br/>over?"}
    DUE -->|"no"| W["wait"]
    DUE -->|"yes"| INF{"a trial already<br/>in flight?"}
    INF -->|"yes"| W
    INF -->|"no"| HELD{"held<br/>row?"}
    HELD -->|"yes"| REL["release the oldest<br/>(one delivery)"]
    HELD -->|"no, DEGRADED"| IDLE["idle → HEALTHY"]
    HELD -->|"no, SUSPENDED"| NAT["the next new event<br/>becomes the trial"]
    REL --> RES["its result decides<br/>(rules below)"]
    NAT --> RES

    style REL fill:#69c,stroke:#333,color:#fff
    style IDLE fill:#4a9,stroke:#333,color:#fff
```

On HEALTHY → DEGRADED the deliverable backlog flips to `paused` in bulk, and new events while DEGRADED are written `paused` directly.
On each tick, for every DEGRADED or SUSPENDED webhook whose wait is over:

- **The previous trial is still in flight** (a row is being sent, or a deliverable row is due now): nothing happens this tick.
- **A deliverable row exists that is not due yet** (a retry scheduled for later, left by a timing mismatch) and nothing is in flight: the tick makes the oldest such row due now and treats it as the trial.
  Recovery therefore never waits for a retry time that was set before the webhook left HEALTHY.
  A wait the endpoint asked for with `Retry-After` is cut short for that one row.
- **A `paused` row exists and nothing is in flight**: release the oldest (it becomes deliverable and is due now).
  A release on its own never counts as a step on the schedule.
- **Nothing held, nothing in flight**: DEGRADED is promoted as idle (below).
  SUSPENDED lets the **gate** admit the next new event as the trial.
  The gate does this with one write on the webhook's health record.
  The write only succeeds if nothing changed since the record was read: the wait is over, the schedule is still at the same step, and nothing is held or in flight.
  The same write moves the schedule one step and starts the next wait.
  So only the first of several events arriving at once becomes the trial, and a burst can't create several trials.
  SUSPENDED is never promoted as idle.

The released row's result decides, one state per `2xx`:

1. **`2xx`**: SUSPENDED → DEGRADED with the schedule back at step 0, because one success after a deep failure isn't proof of health; HEALTHY is earned through the same schedule.
   DEGRADED → HEALTHY: all `paused` rows resume, age limit applied, sent in the app's delivery order.
2. **Temporary failure**: the row is held again and the schedule climbs one step (up to 4 h).
   A row that fails as a trial and is held again gets that attempt back: a failed trial does not count against the delivery's own retry limit.
   This also applies to a trial taken from new traffic: its row joins the held set, which therefore grows by at most this one row while SUSPENDED.
   While DEGRADED, the same step number counts the failed trials: reaching the end of the schedule → SUSPENDED.
3. **Rejection**: the row fails, the rejection streak grows (→ SUSPENDED at the threshold), and it counts as a failed trial.
4. **This message only (`400` and other unlisted `4xx`)**: fails *that row only*.
   If the row was the trial the tick released, the trial is **not** used up: the next-oldest held row is released at once.
   If it was a trial the gate admitted from new traffic while SUSPENDED, its wait was already counted when it was admitted, so the next event is admitted only when the next wait is over.
   Only endpoint-level results decide recovery, so one malformed event at the front of the held set can't block it.

One rule per released row, however it was released.

**Only trials move the schedule:**

| Row | Moves the schedule when it fails? | Counted when |
|:---|:---|:---|
| Trial released by the tick (the oldest held row, or a not-yet-due deliverable row the tick pulled forward) | yes, exactly once | when its result arrives |
| Trial admitted by the gate (new traffic while SUSPENDED) | yes, exactly once | when it is admitted; its result doesn't count again |
| A delivery already in flight when the webhook left HEALTHY | no | never; the row is just held again |
| A row a crashed worker left in flight | no, not on its own | never by crash recovery itself: on DEGRADED it is held again and counts only if a later tick releases it as the trial; on SUSPENDED or DISABLED it is cancelled; on SUSPENDED that includes a released trial, and a later tick releases the next one |

The health record remembers which delivery row the tick released as the trial.
Only that row's result moves the schedule.
Every other result is a result from an earlier attempt that arrived late, or a trial admitted from new traffic, which was already counted when it was admitted.

Only one trial can be out at a time: the tick checks for in-flight rows before releasing, and the gate admits a trial only through that one write on the health record.

**One step on the schedule.**
Shopware keeps one step counter per webhook, used in both states.
It resets to 0 when a `2xx` moves the webhook into DEGRADED, and every time a rejection streak or a `410` sends it straight to SUSPENDED.
In DEGRADED the same number counts the failed trials, so there is deliberately no separate setting for how many trials DEGRADED allows: that number *is* the schedule's length, and changing the schedule changes it.

**Running example.**
The endpoint answers `503` from 12:00, and every trial fails with a temporary error until 22:15.
Times are idealized; the 60 s tick can add up to a minute per step.

| Time | What happens |
|:---|:---|
| 12:00 | 5th temporary failure → **DEGRADED** (step 0); the backlog flips to `paused` |
| 12:05 – 14:15 | trials after 5 min, 10 min, 20 min, 40 min and 1 h all fail; the step climbs 1 → 5 |
| 18:15 | the trial after 4 h fails; every wait of the schedule has been tried → **SUSPENDED**, staying at the top step |
| 22:15 | the trial after 4 h returns `2xx` → **DEGRADED**, step 0 |
| 22:20 | the trial after 5 min returns `2xx` → **HEALTHY**; held rows younger than 24 h resume |

**Idle promotion** (DEGRADED only: nothing held, nothing in flight → HEALTHY) resets the step and the wait but **keeps its count of temporary failures**.
Nothing was delivered, so nothing proved health: a webhook that was degraded by the threshold still has its count at the threshold, so the first temporary failure after traffic returns degrades it again at once, and a real `2xx` clears the count.
HEALTHY is the right resting state, because a "stay DEGRADED" rule would keep a webhook without traffic there forever.
Idle promotion never fires while a trial is still pending.

### What SUSPENDED adds

SUSPENDED is not the end.
The backlog from before the suspension stays held (age limit applied at resume), new events are skipped, and recovery uses the shared schedule.
Three rules are specific to SUSPENDED:

- **Where it starts on the schedule.**
  Going straight to SUSPENDED (a *direct suspension*: rejection streak or `410`) starts at step 0, so the first trial comes after 5 min and a blip recovers in minutes.
  Arriving from DEGRADED after every wait of the schedule was tried keeps the top step: an endpoint that already spent about 6 hours on trials gets no fast retries.
  Each failed trial climbs one step, up to 4 h.
- **Trials from new traffic.**
  With nothing held, the gate admits the next new event as the trial.
  It is treated like any released row: a temporary failure holds it, so the held set grows by at most this one row while SUSPENDED.
- **No idle promotion.**
  Without a `2xx`, SUSPENDED ends only through a reset (below) or the time limit.

```mermaid
flowchart TD
    IN(["enters SUSPENDED:<br/>rejection streak · 410 ·<br/>DEGRADED, all waits tried"]) --> SUS["SUSPENDED<br/>new events skipped<br/>backlog held"]
    SUS -->|"wait over:<br/>one trial"| TRY{"result?"}
    TRY -->|"2xx"| DEG["→ DEGRADED<br/>then HEALTHY<br/>(same schedule)"]
    TRY -->|"failure:<br/>row held again,<br/>next step"| SUS
    SUS -->|"7 days<br/>suspended"| DIS["→ DISABLED<br/>(escalation)"]

    style SUS fill:#c63,stroke:#333,color:#fff
    style DEG fill:#f90,stroke:#333,color:#fff
    style DIS fill:#999,stroke:#333,color:#fff
```

The trial is a real delivery, so recovery works whatever caused the suspension and never happens without real proof.
Broken credentials keep returning `401` and never recover this way; they recover through the clean-slate reset below or manually.
A `404` or `410` recovers only if it really was a blip.

The only point where Shopware gives up is the **7-day limit**, counted in real time whether or not traffic flows:

- The start of the suspension (`suspendedSince` on the state endpoint) is written when the webhook **first** enters SUSPENDED and is not overwritten until full recovery; it is only set while it is empty.
  A SUSPENDED → DEGRADED → SUSPENDED loop does **not** restart the clock; the start is cleared only on reaching HEALTHY.
- After `max_suspended_days` (default **7**) the health tick moves the webhook to DISABLED with origin `escalation`.
  This depends on time, not traffic, so a dead endpoint with no traffic still ends up DISABLED.
- **The clock pauses while the app is deactivated.**
  Events for a deactivated app (one the operator switched off in the Admin) are dropped before they reach the gate, so its webhooks get no trials, and counting that time would be unfair.
  The 7-day check therefore skips webhooks of deactivated apps, *and* switching the app back on shifts the start of the suspension later by exactly the deactivated time.
  Suspended 2 days, app deactivated 3, then switched back on: the clock reads 2 days, not 5.
  Only skipping the check would move the webhook to DISABLED on the first tick after the app is switched back on.
- There is no counter of suspension cycles: the wait is already driven by time, and a counter would only repeat the elapsed time.

### Clean-slate reset on app install or update

An app install or update (`app.installed` / `app.updated`) is a deliberate operator action that replaces exactly what usually broke the endpoint, its configuration and credentials, so it counts as a clean slate:

- Health resets every webhook of the app that isn't HEALTHY (DEGRADED, SUSPENDED or DISABLED) to HEALTHY, except one the operator disabled (origin `operator`).
  The merchant's explicit off switch survives a routine app update; only the operator undoes it, with `PATCH active = true` in the Admin.
  One known exception, a disable recorded before this rework, is described under [Storage and APIs](#storage-and-apis).
- For a webhook DISABLED by escalation, this is the **only** automatic way back.
- It resets the health state only: later events are delivered because the state allows it, and every event still goes through the gate.
- Known gap: changing the app secret with a console command or through the API does not trigger an install or update event.
  Such webhooks recover through a manual switch-on.

### Lifecycle events and notifications

Every state change is pushed as a lifecycle event; SUSPENDED and DISABLED also notify the operator.

| State entered | Lifecycle event | Admin notification |
|:---|:---|:---|
| HEALTHY (any path) | `webhook.health.activated`, with the trigger: trial `2xx`, idle promotion, manual, app reset, or the app's reactivate API. One event covers every return to HEALTHY; there is no separate reactivation event. | a short recovery notice when a suspended webhook recovers |
| DEGRADED | `webhook.health.degraded` | none: it heals itself routinely, so it sends an event but does not alert the operator |
| SUSPENDED | `webhook.health.suspended` | yes, **one per suspension**, tied to the moment the suspension started, which stays fixed even while a deactivated app's clock is moved forward; a webhook that trips again before reaching HEALTHY doesn't notify again |
| DISABLED | `webhook.health.disabled` | yes, always |

- **Sent once; if sending fails, the state change still stands.**
  Events are sent after the state change is saved, and code that reacts to an event and fails never affects the state change.
  Events are only a notice; the health record is what counts.
  Events and logs are also the record of who did what; there is no separate audit table.
- **What an event carries.**
  Ids, names, simple state and cause labels, and timestamps; never the endpoint URL, headers, delivery content, exception messages or counts.
  Every event carries:
  - `webhookId`;
  - `webhookName`, the vendor's key into `GET /state` and `POST /reactivate`, which both work by name;
  - `eventName`, the subscription of the affected webhook, which makes an operator's automation rule in Flow Builder (Shopware's tool for building automations) readable;
  - `fromState`, the state the webhook left (`healthy` | `degraded` | `suspended` | `disabled`);
  - `occurredAt`, the time of the state change itself.
    The timestamp every delivery carries is per delivery *attempt*, so a held event delivered late would otherwise carry no time for the change.

  Each event adds its own fields:
  - `webhook.health.activated` adds `trigger`, what brought the webhook back: `trial` (a trial `2xx`), `idle` (idle promotion), `manual` (the `active` field switched on), `app_reset` (an app install or update) or `app_reactivate_api` (the app's reactivate route).
    It also adds `clearedSuspendedSince`, the start of the suspension this recovery ends, or empty when the webhook was not recovering from a suspension.
  - `webhook.health.degraded` adds nothing.
  - `webhook.health.suspended` adds `suspendedSince` (the start of this suspension) and `cause` (`auth_streak` | `gone` | `schedule_exhausted`).
  - `webhook.health.disabled` adds `origin`, who disabled it (`operator` | `escalation`).

  Times are sent as date-time strings with their time zone.
  The `cause` value is a fixed code that programs can rely on, because the fix differs per cause (rotate credentials, fix a retired URL, wait for recovery).
  The wording of the Admin notice is not part of the contract, and it still carries no counts and no fix instructions.
- **Only the owning app and administrators' webhooks see health events.**
  A webhook owned by an app only ever sees its own app's events.
  A webhook without an app receives every app's health events, names included, only when the user or integration (API client) that owns it is an administrator: such an owner already has the same access as an Admin user.
  A webhook without an app whose owner has limited permissions receives none, because the right to create webhooks should not reveal which apps are failing.
- **One notification per suspension**, because repeated alarms from an endpoint that keeps flipping would teach operators to ignore the channel.
- **The recovery notice closes the loop**, deliberately without counts or fix instructions: the merchant reads the notice, but closing the gap of missed events is the app vendor's job.
  The vendor's record is `GET /state` (`suspendedSince` up to recovery bounds the window) plus the replayable FAILED log entries.
  Replayed deliveries are ordinary subscribed events, so recovery never brings a new event type an app has to learn.

### Defaults

| Setting | Value | Why |
|:---|:---|:---|
| `degraded_threshold_count` | 5 failed attempts with a temporary error, retries included | One short outage produces 4 or 5 retries; the 5th flips to DEGRADED, so a single spike doesn't pause delivery. |
| `non_transient_threshold_count` | 3 in a row | Firewalls, CDN challenges and OAuth gateways send stray `401`/`403`s in front of healthy endpoints. Three failed *deliveries* with no `2xx` in between is evidence about the endpoint that a single stray response cannot produce. `410` skips the threshold; `404` is temporary. Reset by any `2xx`. |
| Backlog age limit | 24 h, **a fixed constant, not a setting** | Applied wherever held rows would go out again (resume and release): younger rows go out, older ones are cancelled (FAILED, replayable). How stale is too stale doesn't vary per shop; the replay feature is the configurable way out. Held sets get a cap with Phase 3; it is not part of this change ([Must ship together](#must-ship-together)). |
| `cooldown_schedule_seconds` | `[300, 600, 1200, 2400, 3600, 14400]` | 5 min → 10 min → 20 min → 40 min → 1 h → 4 h: doubling up to 40 min, then 1 h, and the last jump from 1 h to 4 h matches Phase 1's longest retry wait for one delivery. |
| Time allowed in DEGRADED | derived from the schedule: 5+10+20+40+60+240 min = 375 min ≈ 6 h 15 min | Not a setting; the schedule's length sets this time, so changing the schedule changes it. An endpoint that can't recover in six hours is broken, and SUSPENDED is the honest label. |
| Starting step in SUSPENDED | step 0 (5 min) on a direct suspension; the top step when coming from DEGRADED after every wait was tried | The shared schedule, no new setting: an endpoint suspended by a blip recovers in minutes, and one that already spent about 6 h on trials keeps waiting 4 h. |
| `max_suspended_days` | 7 | A week before moving to DISABLED: in line with common per-endpoint practice (a few days), and short enough that abandoned apps leave the delivery path. Configurable up to 14. Recovery (schedule, install/update, manual) stays available the whole time. |
| Health tick | 60 s, a fixed constant, not a setting | One clock for every time-based job, with quick lookups. Triggered by the delivery worker, at most once per interval per worker; workers that run it at the same time do no harm, because each job checks the state before it changes anything. The shortest wait is 300 s, so a due trial is never late by more than a fifth of its wait. |

The settings `degraded_threshold_count`, `non_transient_threshold_count`, `cooldown_schedule_seconds` and `max_suspended_days` live under `shopware.webhook.health`.
The backlog cap is not among them: its setting comes with Phase 3.
Everything else above is a constant or derived.

### Storage and APIs

Health lives in an **internal health table**: a normal database table that is not exposed through the public API.
Shopware's Data Abstraction Layer (DAL) puts every column of an entity on the public read and write API, so as DAL fields all nine internal bookkeeping columns would become part of the public `/api/webhook`, which can't change without a major release ([Alternatives](#where-health-lives)).
Like Phase 1's delivery tables it is a plain internal table: one row per webhook, so deleting a webhook deletes its health row.
Its nine fields are the state; three counters (temporary streak, rejection streak, step on the schedule); three timestamps (end of the current wait, start of the suspension, start of the disable); who disabled it (`operator` | `escalation`); and the delivery row the tick last released as the trial.

- **Other additions:** the `paused` delivery status, a cancellation reason on the event log entry, and one internal setting of the shop that holds the tick heartbeat; it is absent until the first completed tick.
  The clock needs no table, and there is no audit table: the lifecycle events and logs record who did what.
- **Old fields kept in sync:** the webhook's `active` and `errorCount` are still written, copied from the health state on every state change (the *synced fields*), so reads *and* filters on `/api/webhook` keep working.
- **Migration:** the database update creates the new table and column and writes no health rows.
  A webhook gets its health row on its first health write, from its `active` field: switched on becomes HEALTHY, switched off becomes DISABLED with origin `escalation`.
  A webhook without a row reads the same way, at the gate and on `GET /state`.
  A known trade-off: an operator's disable from before the rework, or from a time when the flag was off, can't be told apart from an automatic one, so an app update can switch it back on.
  That isn't new: before the rework, every app update already switched the app's webhooks back on, and that way back stays.

Two new app-system endpoints and two Admin endpoints:

| Endpoint | Auth | Purpose |
|:---|:---|:---|
| `GET /api/app-system/webhook/state` | app credentials | Health per webhook for the calling installation (fields below). |
| `POST /api/app-system/webhook/reactivate` | app credentials | Switches one or more webhooks back on; 10 calls per minute per integration (the API credentials an app uses), at most 50 webhook `names` per call. **Refuses webhooks the operator disabled**: that recovery belongs to the operator. |
| `GET /api/_action/webhook/health-status` | Admin user | The tick heartbeat, for self-hosted monitoring. |
| `POST /api/_action/webhook/{webhookId}/deactivate` | Admin user | The operator's off switch: → DISABLED with origin `operator`, from **any** state. It is needed because `PATCH active = false` changes nothing on a SUSPENDED or DISABLED webhook: its `active` field is already `false`, so the write shows no deliberate action (write rules below). |

What each route takes and returns:

- **State.**
  The answer is `webhooks`, one entry per webhook of the calling app, sorted by name.
  Each entry has `name`, `endpointState` (`healthy` | `degraded` | `suspended` | `disabled`), `active`, `errorCount`, `cooldownUntil` (the end of the current wait), `suspendedSince`, `disabledSince`, `disabledOrigin` (`operator` | `escalation`, or empty) and the current `url`.
- **Reactivate.**
  The request carries `names`, a list of up to 50 distinct webhook names.
  The answer is `reactivated`, one entry per name that belongs to the calling app, with `name`, `url` and `reset`.
  `reset` is true when the call switched the webhook back on and false when there was nothing to do or the call was refused.
  An entry the operator's off switch blocked also carries `refused` with the value `operator_disabled`.
  Names the app doesn't own are left out of the answer.
  A `names` value that is not a list, or more than 50 names, is refused with `400`, and a caller over the rate limit gets `429`.
- **Health status.**
  The answer has `lastTickAt`, the time of the last completed tick or empty before the first one, and `stale`, true when the heartbeat is missing or older than two tick intervals.
- **Deactivate.**
  The answer has `disabled`: true when this call switched the webhook off, and false when it was already DISABLED (in that case the origin changes from `escalation` to `operator`).
  A webhook that doesn't exist gets `404`.

Both Admin routes need a logged-in Admin user with the `system.plugin_maintain` privilege; a call made with integration credentials is refused with `403`, even when the integration holds that privilege.
With the flag off, all four routes answer `404`.

The replay feature over FAILED event log entries, covering the cancelled backlog and retries that ran out, ships in the same release and is specified in the Phase 3 decision record.
Skipped events have no rows by design; apps reconcile that window by time through the Admin API.

**Reads.**
`active` and `errorCount` are derived from the new state (table below) and reported next to `endpointState` on the health API.
`/api/webhook` carries only the synced fields: the health fields are deliberately not on that API, and live status lives on the health API.

The copied values must never show an old client a broken webhook with `errorCount = 0`.
A webhook suspended for rejections may never have had a temporary failure, so its temporary streak can be 0.
So `errorCount` takes the larger of the two failure streaks:

| `endpointState` | `active` | `errorCount` | Admin label |
|:---:|:---:|:---:|:---|
| `healthy` | `true` | `0` | Active |
| `degraded` | `true` | larger failure streak (temporary or rejection) | Degraded, retrying |
| `suspended` | `false` | larger failure streak | Suspended, delivery paused |
| `disabled` | `false` | larger failure streak | Disabled, requires action |

**Writes.**
Without a guard, the Admin saving a suspended webhook back unchanged would count as an operator's off switch, because saving the whole record writes `active = false` again.
So a deliberate action by the operator is read only from writes that actually *change* the value:

| Write | Changes the synced value? | Effect |
|:---|:---|:---|
| `PATCH active = true` | yes, it was `false` | switches the webhook on: the operator's gesture, whatever origin is recorded. A webhook the operator disabled is switched back on only by a logged-in Admin user with the `system.plugin_maintain` privilege, the rule of the deactivate route; the same write from an integration is refused. |
| `PATCH active = false` | yes, it was `true` | operator's off switch → DISABLED, origin `operator`; the change shows the operator meant it |
| `PATCH active` with the value it already has | no, it only re-sends the same value (for example saving the whole record unchanged while suspended) | **nothing happens**: re-sending a value shows no deliberate action; the clear gesture is the dedicated action below |
| `POST /api/_action/webhook/{webhookId}/deactivate` | not a value write | operator's off switch → DISABLED, origin `operator`, in any state |

Value changes through the API and the dedicated action are the only signs of a deliberate action.
A change made to the `active` field in any other way is not noticed while the tick is running.

The one exception is a period without ticks, for example while `WEBHOOKS_REWORK` was off: code that doesn't know the health records may have switched a webhook's `active` field in that time.
The first tick after such a period resets each health record to match the on/off switch: switched on while SUSPENDED or DISABLED becomes HEALTHY, switched off while HEALTHY or DEGRADED becomes DISABLED with origin `escalation`.
Records that agree with the field keep their clocks and their origin.
The correction is a normal state change, so its lifecycle event and notification go out late, at that first tick.
Two limits: an event that arrives after the flag is switched on and before the first completed tick still meets the old record, and a period shorter than two tick intervals goes unnoticed.

Automation that uses the old off/on toggle gets the off-switch behaviour; the v6.8.0 release notes say so.

**Changed meaning:** from v6.8.0, `active = true` means the webhook *may* receive deliveries.
A DEGRADED webhook reports `active = true` while delivery is briefly paused.
The v6.8.0 release notes document it.

## Alternatives

Only the contested decisions are listed.

### Where health lives

| Option | Why not |
|:---|:---|
| Columns on the webhook DAL entity | The DAL requires every column to be a declared public field, so the nine internal bookkeeping columns would become part of the public `/api/webhook`, which can't change without a major release. Writing such columns directly, past the DAL, would also skip the DAL's events and checks. Fast-changing operational state doesn't belong on a public configuration entity. |
| A cache (Redis, a fast in-memory data store, or memory inside each process) as the only place health is kept | The textbook store for a circuit breaker, but a cache flush would lose the suspension clock, the Admin UI data and `GET /state`, and health must survive restarts. Only the cache as the *only copy* is ruled out: a cache in front of the table is a fine later optimization for the frequent gate read. Writes still land in the health table, and a stale read errs toward delivering rather than blocking and corrects itself. |
| **Internal health table (chosen)** | Matches Phase 1's plain internal tables (the delivery rows and the per-app streams) and keeps health internal and off the public entity; only the health service writes it. Syncing `active` and `errorCount` covers the old API until v6.8.0. |

### How DEGRADED holds deliveries

| Option | Why not |
|:---|:---|
| Reading the webhook's record in the transport's fetch, plus a column marking which delivery is the trial | Ties health into how the transport picks rows up, makes the busiest read slower and makes more of it wait, and brought a cluster of timing problems when several workers act at once: rows one worker couldn't see yet, a trial marker cleared too late, after it was already reused, and a per-app delivery lock held with nothing to send. |
| Reuse only the next retry time (no new status; hold rows with a far-future time) | Gives the existing retry status a second meaning, "held by health". Held rows then look like real retries, the skip and backlog counts that monitoring reads can't count them, and the retry scheduler would set the same field to its own times. More code than a new status, and worse separation. |
| **A `paused` delivery status the transport ignores (chosen)** | The transport already ignores statuses it can't pick up. Health owns the flip between `paused` and deliverable in its own states. The only field it shares with the retry scheduler is the next retry time: a release or resume sets it to now, so the row is due at once. One deliverable row among paused ones is exactly one trial. Picking up and sending don't change, and the held state can be queried directly. |

### The clock for time-based jobs

| Option | Why not |
|:---|:---|
| A scheduled task with a 60 s interval | The task *declares* 60 s, but whatever starts it on the server decides how often it runs: cron setups commonly run `scheduled-task:run` every few minutes up to tens of minutes, and the admin worker runs only while an Admin session is open. A due trial could wait most of its wait again just for the clock, and the schedule's timings stop being true. |
| Choosing one worker among all workers, with a one-row table that one worker claims at a time, or a lock shared across servers | Choosing one runner only removes repeated work that is already safe and cheap to repeat: every job either updates a record only if nobody else changed it meanwhile, or handles one webhook at a time while other changes to it wait, and on a quiet system the checks are a handful of quick lookups that find almost nothing. A dedicated table (or one more internal setting) for that is extra data nobody needs. Symfony (the PHP framework Shopware is built on) has a lock tool, but it does not guarantee a single runner: by default its lock is a file on one server, which other servers can't see. |
| **The delivery worker, each time it asks the transport for messages; at most once per interval per worker, no single runner (chosen)** | Symfony Messenger (the framework's part that runs background workers) asks the transport for messages about once a second whether or not traffic flows: a free, always-present regular signal on exactly the process that must be alive for health to matter. The timer inside each worker process limits the cost to one tick per interval per worker, and because each job checks the state before it changes anything, workers that run it at the same time do no harm. After a completed tick the worker writes the heartbeat. The code around the transport only triggers the timer: picking rows up stays unaware of health, and a failing tick is caught and logged, never thrown into the worker loop. |

### How SUSPENDED recovers

| Option | Why not |
|:---|:---|
| The opt-in `app.system_heartbeat` ping | Apps that don't subscribe never recover by themselves; the heartbeat is weekly and opt-in; and a `2xx` on it can come from a *different* endpoint than the broken one. |
| Actively checking reachability (a scheduled `HEAD` request to the webhook URL or to a health URL under the app's `base-app-url`) | Rare in the industry. A `HEAD` proves the server answers, not that the real authenticated `POST` succeeds. It adds new scheduled outbound requests that an attacker could point at internal addresses, making the shop call its own internal systems, and not every app declares a `base-app-url`. |
| Reopening without a check: back to HEALTHY whenever the wait is over | Brings back an endpoint that is still broken with no evidence it was fixed; an endpoint with broken credentials would fail on the next event and flip back and forth. |
| **The shared recovery schedule: oldest held row, else new traffic (chosen)** | When the wait is over (5 min on a direct suspension), exactly one delivery goes out: the oldest held row, released by the health tick so order is kept, else the next new event, admitted by the gate. A `2xx` climbs one state toward HEALTHY (SUSPENDED → DEGRADED), and HEALTHY is then earned on the same schedule. This is the standard circuit-breaker trial, and one mechanism instead of two. It never recovers without real proof: an endpoint with broken credentials never returns `2xx` and recovers through the clean-slate reset. Releasing held work first means recovery never spends a *new* business event while accepted work waits. |

### TLS failures

| Option | Why not |
|:---|:---|
| Treat DNS and TLS failures as rejections at once | Right where blocking too much is cheap, such as gating a sign-up form; wrong for webhook delivery, where a false suspension on a certificate-renewal blip drops business events. |
| **Classify TLS failures as temporary, like a timeout (chosen)** | A lasting TLS misconfiguration still reaches the normal DEGRADED threshold. |

### Events during SUSPENDED

| Option | Why not |
|:---|:---|
| Queue new events and deliver them on recovery | Rows pile up for the whole suspension, the queue of deliverable rows grows, and on recovery everything arrives at once. |
| Hold the backlog indefinitely and send all of it on recovery | After a suspension of several days this sends events days old mixed with fresh ones, a large jump in time for the receiver. The *bounded* age limit keeps the hold without the staleness. |
| Cancel the backlog at the moment of suspension | A single stray rejection (a firewall rule, a CDN challenge, a `404` during a deploy) would cancel every queued delivery the moment it suspended the webhook. No mainstream delivery platform throws away accepted work on a single response. The streak rule makes a suspension harder to cause; the age limit removes the haste. |
| **Hold; apply the age limit wherever rows go out again; skip new events (chosen)** | On suspension the backlog is paused (the same flip as DEGRADED, limited in size once Phase 3 ships) and stays held until recovery or DISABLED, with no background sweep. Wherever held rows would go out again (resume and release), rows older than 24 h are cancelled, **the delivery only**: the delivery row is deleted, and the event's log entry becomes FAILED with its content kept, which is what the replay feature works from. Younger rows go out. New events are skipped outright, **no row, nothing written**, so the log grows only while a webhook can be delivered to (the deliberate contrast with DEGRADED's hold), and skipping costs no database work. Receivers reconcile the skipped window by time (`suspendedSince` on `GET /state`); nothing older than the age limit is ever sent again. |

### Rejected simplifications

Six simplifications were considered.
Two shipped: the shared recovery schedule, and the age check at resume that replaced a separate sweep.
Four were rejected, each because of a concrete failure:

| Proposed cut | Why it stays |
|:---|:---|
| Replace the step on the schedule with elapsed time plus "at least one trial result seen" | The failure: a trial is released at +5 min, and its result arrives 6 h later because the workers were slow. By then the time has passed and one result has been seen, so the webhook would suspend on a single result. The counter reads 1 of 6 and protects against exactly this: it moves on evidence. |
| Restart the start of the suspension on app reactivation instead of moving it forward | The start of the suspension (`suspendedSince`) is what apps use to bound the skipped window on `GET /state`. Restarting it makes apps underestimate the window they missed. |
| Remove idle promotion | The first event after a quiet period would wait out the *rest* of the current wait (up to 4 h), and a webhook without traffic would show DEGRADED forever, exactly the trap idle promotion prevents. A real cost for shops with little traffic. |
| Count `410` in the rejection streak | A retired endpoint with little traffic would stay "healthy" until three real business events failed against it. `Gone` is the endpoint's own retirement signal, and handling it at once is one line. |

## Before / After

| Concern | Before | After |
|:---|:---|:---|
| **What switches a webhook off** | 10 errors of any kind → off for good | `degraded_threshold_count` failed attempts with a temporary error, retries included (default 5) → DEGRADED; 3 rejections in a row (`410` at once) → SUSPENDED |
| **Recovery** | Only manually | One recovery schedule where each `2xx` climbs one state (SUSPENDED → DEGRADED → HEALTHY); clean slate on app install/update; 7-day limit → DISABLED; manual or API reactivation |
| **Error categories** | All errors equal | Three categories ([Error classification](#error-classification)): temporary, rejection, or this message only |
| **Coupling to the transport** | n/a | Health controls delivery through the `paused` status; the Phase 1 pick-up, lock and send code is untouched; only Phase 1's crash recovery reads the health state |
| **Events while suspended** | n/a | Backlog held, too-old rows cancelled when they would go out again (FAILED, replayable); new events skipped (no row; window reconciled through `GET /state`); a notification on the suspension |

## Consequences

### Positive

- Automatic recovery from DEGRADED and SUSPENDED, through one recovery schedule with one state per `2xx`.
  Recovery needs a real success, so a still-broken endpoint never recovers without real proof.
  Recovery adds no new outbound requests: the trial is a normal delivery.
- Each failure category gets its own handling.
  Auth and `Gone` errors stop delivery fast, but never on a single stray response; temporary errors retry slowly; message errors never touch endpoint health.
  That means fewer false switch-offs and faster removal of dead endpoints.
- State changes are visible.
  Every state entry emits an event, and SUSPENDED and DISABLED add an Admin notification, one per suspension.
  The operator is told about a failure instead of finding it by checking.
- The operator's decision lasts.
  The recorded origin of a disable stops an app update, an app's own API call or a re-sent value from undoing an operator's off switch.
- The API stays compatible.
  `active` and `errorCount` keep working until they are removed in v6.8.0; the warnings for the old fields and the steps to remove them ship with this change.

### Negative

- Deliveries can still be cancelled or skipped during SUSPENDED and DISABLED:
  - Held rows past the age limit: the delivery is cancelled, and its event log entry stays FAILED and replayable.
  - New events are skipped with **no row at all**.
    This is deliberate: the log must not grow while a webhook can't be delivered to, or the two states would barely differ.
    Skipped events can never be listed one by one; the loss is bounded by the window (`suspendedSince` to recovery, both exposed) and reconciled by time through the Admin API.
- `active` changes meaning: a DEGRADED webhook reports `active = true` while delivery is briefly paused.
  Read `endpointState` for live status (v6.8.0 release notes).

### Must ship together

These come with Phase 3, planned for the same release; neither is part of this change.
They aren't optional: the flip timings measured above are only safe because the cap exists, and the replay API is how everything this design cancels gets recovered.

- **Cap on held rows** (default 10 000, configurable; its setting comes with Phase 3).
  The held set works like a fixed-size queue: when a held set is full, each new row pushes out the oldest, whose delivery is cancelled and whose log entry becomes FAILED, the same contract as any other cancel.
  It covers both holds, DEGRADED and SUSPENDED.
  It never touches the queue of waiting deliveries of a HEALTHY webhook: a long queue there means *Shopware's own workers* are behind or down, not that the endpoint is bad, and those events must all go out once the workers are back.
  The cap bounds every pause, resume and drop flip (about 0.4 s at 10,000 rows; see [what a flip costs](#new-events-and-the-queued-backlog)).
  Raising it trades a longer wait for more held history, which is the risk of a high cap.
- **Replay API** over FAILED event log entries, covering the cancelled backlog and retries that ran out: the answer to "send again what was cancelled".

### Later

- Resetting the count of temporary failures after a quiet period, so an old failure count fades.
- Splitting one app's webhooks into separate delivery queues, one per key the app chooses (Phase 3): isolation at the level of the per-app delivery lock, which removes the shared per-app delay named under [Decision](#decision).
- A JSON format for the delivered events, sending several deliveries to the same destination in one request, and connections to external message queues that keep events in order.

## For app developers

While an endpoint fails, Shopware holds accepted events, skips new events during SUSPENDED, and keeps cancelled held events replayable.

- **The receiving contract doesn't change.**
  The same headers and the same rule as Phase 1: receiving the same event twice must be safe, so ignore events you have already processed, using the `X-Shopware-Event-Id` header.
- **Recovering from SUSPENDED needs one `2xx`.**
  After a wait, one trial goes out: your oldest held event, else the next event the shop triggers.
  A `2xx` moves the endpoint to DEGRADED; the app does not have to register again, and recovery sends the held events younger than a day.
  An endpoint suspended for **auth** won't recover this way: fix the credentials, then **install or update** the app (a clean slate) or call the reactivate API.
  Otherwise DISABLED follows after the limit (7 days by default).
- **Subscribe to learn about outages.**
  Every state entry fires a lifecycle event (`webhook.health.activated`, `webhook.health.degraded`, `webhook.health.suspended`, `webhook.health.disabled`, usable in Shopware's automation tool, Flow Builder), and SUSPENDED and DISABLED also write an Admin notification, one per suspension.
  The events go out like any other app event, so if your only endpoint is the broken one, checking `GET /state` regularly is the backup. It exposes `suspendedSince`, so the missed window can be computed exactly.
- **Getting missed events back:**

  | What was missed | How to get it back |
  |:---|:---|
  | Cancelled deliveries (the dropped backlog, retries that ran out) | Their event log entries remain as FAILED, so they can be listed and replayed through the replay feature shipping in the same release, `*.deleted` events included (the event content was kept). |
  | Events skipped during a suspension | No rows exist. Reconcile the window by time, from `suspendedSince` to recovery, through the Admin API. |
  | A `*.deleted` event (for example `product.deleted`) skipped during a suspension | The one case that can't be recovered: the entity is gone and nothing was recorded. Checking `GET /state` regularly keeps this window short. |

- **Read `endpointState`, not `active`**, for live delivery status (the meaning shift is in the v6.8.0 release notes).
- **`GET /api/app-system/webhook/state`** returns health per webhook, and **`POST /api/app-system/webhook/reactivate`** (10 calls per minute per integration, at most 50 webhook names) is the way to recover by API.
  It can't switch on a webhook the operator disabled; that recovery belongs to the merchant.

## Rollout

Behind `WEBHOOKS_REWORK`, off by default.
The cap on held rows and the replay API from Phase 3 are planned for the same release ([Must ship together](#must-ship-together)).

## References

- [Webhook outbox transport](2026-04-14-webhook-outbox-transport.md): Phase 1, the delivery rows, per-app delivery lock and retry schedule this design builds on.
- [#19145](https://github.com/shopware/shopware/pull/19145): removed the copying of failure counts between webhooks with the same event and URL.

> A SUSPENDED or DISABLED webhook never recovers without a real `2xx` or a deliberate reset, every cancelled delivery stays replayable, and automation never undoes an operator's off switch.
