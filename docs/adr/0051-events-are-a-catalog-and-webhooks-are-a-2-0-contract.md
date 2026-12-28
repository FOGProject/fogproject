# Events are a catalog, and webhooks are a 2.0 contract

## Status

proposed, 2026-12-10

Amended 2026-12-12 (Decision 6): 1.x ships a minimal outbox for three wire
events. The catalog (Decision 1) and the delivery contract (Decision 2) stay
as written. 1.x implements a declared subset of them. Decision 5 and the
first two rows of "Alternatives rejected" are superseded where Decision 6
says so.

Amended 2026-12-21 (#3216): nine entity events join the three task events.
`host.created`, `host.updated`, `host.deleted`, `image.created`,
`image.updated`, `image.deleted`, `snapin.created`, `snapin.updated` and
`snapin.deleted` are written to `webhookEvents` and sent by the same sender.
The rules below apply to them.

- **Payload.** `data` holds the id of the object under `<class>ID`: `hostID`,
  `imageID` or `snapinID`. A `*.updated` event also holds `fields`, the sorted
  names of the properties that changed. It never holds a value.
- **Bookkeeping.** A change to a property that the server writes by itself
  sends no `*.updated`. A change to only those properties writes no row. A
  change to one of them beside a user change leaves it out of `fields`. For a
  host the properties are `deployed`, `pending`, `pub_key`, `sec_tok`,
  `prev_sec_tok`, `sec_time`, `pingstatus`, `pingmethod`, `lastping`,
  `lastcheckin`, `sbstate`, `sbstatetime`, `sbenrolled`, `sbenrollcert`,
  `sbenrollvia`, `token`, `tokenlock`, `tokenlocktime`, `agentFingerprint`,
  `agentNotAfter`, `agentVersion`, `agentCheckin`, `agentUpdateState`,
  `sec_vouched`, `authFailSince`, `authFailCode`, `authFailCount` and
  `authFailIP`. For an image they are `deployed`, `size` and `srvsize`. For a
  snapin they are `hash` and `size`. The lists are `EntityEvents::BOOKKEEPING`.
- **Best effort, after the write.** `EntityEvents` writes the row after the
  save or the delete has stored. It catches every `Throwable`. It writes one
  fault line and returns. No transaction wraps the entity save. The reason:
  `PDODB::transaction()` turns on `throwOnQueryError`. That would change how
  every host, image and snapin save reports its errors. The cost: a crash
  between the save and the insert loses the event. A task event keeps its
  transaction (Decision 6).
- **Schema.** An entity event has no task. Step `gh3216-webhook-entity-events`
  changes `webhookEvents.wevTaskID` to `int NULL`. The unique key
  `(wevTaskID, wevWireName)` ignores NULL, so two events of one kind for one
  object are two rows. A task event keeps its task id. The step also adds
  `webhookEvents.wevAudience`, a nullable text column. Only a `*.deleted` row
  fills it.
- **Access.** The sender sends an entity event to an endpoint owner only when
  all of these hold. The owner exists. The owner holds `webhook.view` and
  `<class>.view`. The owner is unrestricted or not narrowed by site, or the
  object is in the owner's site scope. Each check fails closed.
  `Matcher::ownerMayReceiveEvent()` makes the decision, at fan-out and again
  at send time. Task events and `webhook.test` are checked as before.
- **Deleted objects.** A deleted object has no scope to check. The rule: a
  site-limited owner receives `*.deleted` when the object was in its scope at
  the moment of the delete. `EntityEvents::audienceBefore()` decides this
  before the DELETE. It stores the sorted owner ids in `wevAudience`. The
  audience is never part of the payload and the sender never sends it. An
  unrestricted or unscoped owner needs no entry. A missing audience fails
  closed. An image or a snapin is not site-scoped, so a limited owner is
  always in its audience.
- **Behavior change.** An endpoint whose event list is empty receives every
  event. It now receives the nine new events too. An endpoint that wants only
  task events must name them. This is deliberate (2026-12-21): "empty" means
  every event, also the events added later. A receiver ignores a `type` it
  does not know. This is the common webhook rule (GitHub's `*`, Stripe's
  `enabled_events: ["*"]`).
- **Prefix.** An endpoint may name the nine events one by one. `task.*` is
  still the one prefix entry the API accepts.

Amended 2026-12-22 (#3387): a webhook has a body version. `/api/v2` names a
field another way than v1, and a webhook body had the v1 names for everyone. So
a client of v2 read `hostId` in an answer and `hostID` in an event.

- **One version for each webhook.** `webhookEndpoints.wepApiVersion` is `v1` or
  `v2`. Every webhook that existed is `v1`, because a receiver in use must not
  see its body change. Stripe has the same model.
- **A new webhook has the version of the API that makes it.** `POST
  /api/v2/webhooks` makes a `v2` one, and takes `apiVersion` for another. The
  web page and the v1 and unversioned routes make a `v1` one.
- **The v1 body does not change.** It is the text in `wevPayload`, byte for
  byte.
- **The v2 body** is `id`, `type`, `apiVersion` (`"v2"`), `occurredAt` and
  `data`. A task event has `taskId`, `hostId`, `typeId` and `stateId`. An entity
  event has `hostId`, `imageId` or `snapinId`. `webhook.test` has `webhookId`.
  `fields` holds the v2 names of the properties, sorted. A property that v2 does
  not have is left out. The list can then be empty, and the event is still sent.
- **The names have one source.** `FOG\Webhook\EventBody` makes the v2 body with
  `V2Name` and `V2Entity`, as v2 itself does. A test fails when an event has a
  key with no v2 name.
- **The stored event stays v1.** The sender makes the body at each attempt. So
  one event is one row for every webhook, a change of version applies from
  the next pass of the sender, and the owner and site checks read what they read before. The
  event id, the headers, the signature and the retries do not change. The
  signature is of the bytes sent.
- **Where it is set.** The web page, `POST /api/v2/webhooks`, and `PUT` and
  `PATCH /api/v2/webhooks/{id}`. The v1 and unversioned routes do not show it,
  refuse it as any unknown field, and do not change it.

Rejected: a v2 body for every webhook, because it breaks the receivers in use;
and both sets of names in one body, because the old names could then never go.

## Context

The REST API has no push channel. An integrator learns that a task ended by
polling. The API review (`docs/reviews/api-review-2026-12-10.md`, section 8)
lists the in-process events that a webhook could use. It also lists the gaps.

What exists today:

- `EventManager::notify()` and `HookManager::processEvent()` are in-process
  buses (ADR 0017). A listener runs inside the request that fires the event.
- The Slack, ntfy and Pushbullet plugins already send events outbound. Each one
  registers a listener for `HOST_IMAGE_COMPLETE`, `HOST_IMAGEUP_COMPLETE`,
  `HOST_IMAGE_FAIL`, `HOST_SNAPIN_COMPLETE` or `HOST_SNAPINTASK_COMPLETE`
  (`/home/telliott/fog-plugins/slack/src/Events/ImageComplete_Slack.php:42-46`
  and `ImageFail_Slack.php:133`). The listener sends the message during the
  same request. A failed send is lost. No queue, retry or log exists.
- A cancel fires no event. `Task::cancel()` writes a `taskLog` row and calls
  `UbootTftpSync::remove()` (`packages/web/src/Items/Task.php:494-529`). The
  comment at `:523-525` says so.
- A non-imaging task failure fires no event. `TaskError.php` returns before
  `HOST_IMAGE_FAIL` when `isImagingTask()` is false (the comment at
  `packages/web/src/TaskHandling/TaskError.php:224-231`, the return after it).
  The row and the log line are still written.
- No event exists for a storage sync finishing or a storage node going offline.
  `PingHosts` pings hosts. It does not watch storage nodes.
- A task has no first-class job resource. A client that starts a task gets a
  success body and must find the task by polling the task list.

Activity and audit are already separate (ADRs 0020, 0021 and 0023). Activity is
a filtered view over `history`, `userTracking` and `taskLog`. The audit trail is
`auditLog` and `auditChange`. Both record who did what, and both are written
for people to read.

A webhook is a different thing. It is a machine contract with a delivery
guarantee. This ADR decides its shape, and it decides what 1.x does now.

## Decision

Each part below is marked `1.x-additive` or `2.0`.

### 1. The event catalog is a public name list (2.0 contract, 1.x-additive fire points)

The catalog names events for integrators. The names are not the internal
`HOST_*` names. A mapping table connects the two. An internal rename never
changes a wire name.

| Wire name | Existing source | Status |
|---|---|---|
| `task.created` | `Task` creation path. The `materialize()` call at task creation is the only hook point named in `Task.php:526-528`. | No event source today. Needs a new fire point where a task row is first saved. 1.x-additive. |
| `task.started` | `HOST_CHECKIN`, `EventManager::notify` at `TaskQueue.php:438-441`. It does not fire for a hostless task. | Partial. A hostless task needs its own fire point. 1.x-additive. |
| `task.progress` | None. FOS reports progress to the task row, not to the event bus. | No source. Needs a fire point in the progress write. 2.0 only. A progress event is high volume, so 1.x does not add it. |
| `task.completed` | `HOST_TASKING_COMPLETE`, `HookManager::processEvent` at `TaskQueue.php:1251`. For an imaging task, `HOST_IMAGE_COMPLETE` and `HOST_IMAGEUP_COMPLETE` at `TaskQueue.php:1374-1377`. | Exists. One wire name, many sources. |
| `task.failed` | `HOST_IMAGE_FAIL` at `TaskQueue.php:1371` and `TaskError.php:239-240`. | Imaging only. A non-imaging failure needs a new fire point in `TaskError.php` at the early return. 1.x-additive. |
| `task.canceled` | None. | No source. Needs a new fire point in `Task::cancel()` after the successful save, beside `TaskLog::recordState()` (`Task.php:521-522`). 1.x-additive. |
| `host.registered` | `HOST_REGISTER`, `processEvent` at `Registration.php:550, 1013, 1075`. | Exists. |
| `image.captured` | `HOST_IMAGEUP_COMPLETE` at `TaskQueue.php:1376`. | Exists. It is the capture half of `task.completed`. The wire event carries the image id. |
| `snapin.completed` | `HOST_SNAPIN_COMPLETE` (`Agent/Snapins.php:559-560`, `Client/SnapinClient.php:77-78`) and `HOST_SNAPINTASK_COMPLETE` (`Agent/Snapins.php:516-517`). | Exists. The two sources map to one name. The payload carries the snapin task id, and the job id when the job ends. |
| `storage.sync.completed` | None. `SyncReplicator` has no event. | No source. Needs a new fire point at the end of a replication pass for one node or group. 1.x-additive. |
| `node.offline` | None. | No source. `PingHosts` pings hosts only. A new fire point needs a node health check, which does not exist. 2.0 only. |

Payload rules:

- Every payload carries `id`, `type`, `occurredAt` and `data`.
- `occurredAt` is UTC with a zone suffix, in ISO 8601.
- The `data` object carries ids, not nested records. A consumer fetches the
  record from the REST API.
- A payload never carries a credential, a token or a host key. This follows the
  secret-strip rule at the emitter.

The additive fire points are the only part that 1.x builds (Decision 5). They
call `EventManager::notify()` with a new internal name. The five existing
plugin listeners are unaffected, because they register by name.

### 2. Delivery is signed, timestamped, retried and logged (2.0)

| Item | Decision |
|---|---|
| Event id | A UUID, set once when the event is recorded. Every attempt for the event carries the same id. |
| Guarantee | At-least-once. A consumer dedupes on `id`. |
| Body | JSON, UTF-8, the payload from Decision 1. |
| Header `X-FOG-Event` | The wire name, for example `task.failed`. |
| Header `X-FOG-Delivery` | The event id. |
| Header `X-FOG-Timestamp` | Unix seconds at the time of this attempt. |
| Header `X-FOG-Signature` | `v1=` followed by the lowercase hex HMAC-SHA256. |
| Signing string | `<X-FOG-Timestamp>.<X-FOG-Delivery>.<raw body bytes>`. The key is the endpoint secret. |
| Replay window | A consumer rejects a timestamp more than 300 seconds from its own clock. Each retry gets a fresh timestamp and a fresh signature. |
| Secret | One per endpoint. FOG shows it once at creation. A rotation keeps the old secret valid for 24 hours, and the sender signs with both (`v1=` twice). |
| Success | Any 2xx response within 10 seconds. |
| Retry | Exponential backoff with jitter: 30 seconds, 2 minutes, 10 minutes, 1 hour, 6 hours. That is five retries after the first attempt. |
| Redirects | The sender does not follow them. |
| Dead letter | After the last retry the delivery enters the `dead` state. Dead rows stay until retention removes them. An operator can redeliver one from the UI or the API. |
| Delivery log | One row per attempt: time, response status, duration and the first 1 KiB of the response body. The UI lists them per endpoint and per event. |
| Endpoint health | An endpoint with 50 consecutive dead deliveries becomes `paused`. A paused endpoint records events but does not send. An operator resumes it. |
| TLS | Verification is on. This matches the outbound default in `FOGURLRequests` and the outbound-defaults bug class. |

The sender writes each event to a delivery table in the same transaction that
records the state change, or immediately after it. A listener never sends during
the request. A failed send must never fail the task transition that caused it.
This differs from the plugin listeners, which send inline.

### 3. Events and the activity feed do not share a source (2.0 design, no 1.x change)

The event stream and the activity feed stay separate.

| Option | Cost |
|---|---|
| Events read from `history`, `userTracking` and `taskLog` | Those tables record what a person did, in prose with a structured frame (ADR 0020). They omit machine events such as a sync pass. Retention deletes rows (ADR 0023), which would drop an undelivered event. A reader rewrite changes what Activity shows. |
| Activity reads from the event table | It moves the three tables the viewer reads today. It breaks ADR 0020 and ADR 0023, which are implemented. |
| **Two writers, one fire point (chosen)** | The code that fires an event also calls the existing writers where it does today. The event table is a new table. Each has its own retention. |
| Events read from `auditLog` | The audit trail records authorization decisions, including refused ones (ADR 0021). An event stream must not expose refusals to a webhook consumer. |

The rules:

- The fire point is the single place that knows a transition happened. It
  writes the activity rows as it does today, and it records the event.
- The event table has its own retention, registered in the retention registry
  of ADR 0023.
- An event never replaces an audit row. A webhook delivery is not an audit
  record.
- The activity viewer does not show a delivery. A delivery log is a UI page for
  endpoint owners.

### 4. A task is a first-class job resource (2.0)

A call that starts long work answers `202 Accepted` with:

- a `Location` header with the status URL, `/tasks/{id}`;
- a body with `id`, `state`, `type`, `createdAt` and the status URL.

The status resource returns the state, the timestamps, the error object when
the task failed, and links to the host, the image or the snapin. The state
names are the catalog names: `queued`, `running`, `completed`, `failed`,
`canceled`. A client that cannot receive webhooks polls the status URL. The
status URL and the webhook payload carry the same ids and the same error
object, so one parser serves both.

The 1.x task routes are unchanged. They are the source of the 2.0 model, not
the 2.0 resource.

### 5. 1.x gets the missing fire points and no delivery (1.x-additive)

1.x adds four internal events and nothing else:

| Internal event | Fire point |
|---|---|
| Task created | the first save of a task row |
| Task canceled | `Task::cancel()`, after the successful save, at `Task.php:521-522` |
| Non-imaging task failed | `TaskError.php`, at the early return after the report is stored |
| Storage sync pass completed | the end of a pass in `src/Service/SyncReplicator.php` |

Each is an `EventManager::notify()` call. No schema change. No new daemon.
No payload contract beyond the existing in-process arrays. The additions are
additive: no existing listener sees a changed event. A plugin may use them.

The reason is the cost of a delivery loop. A delivery queue needs a table, a
sender that survives a restart, and a clock for the backoff. FOG's PHP daemons
under `packages/service/` offer three hosts:

| Host | Fit | Cost |
|---|---|---|
| A new daemon, for example `FOGWebhookSender` | Right shape. One loop, one job. | A new service unit, an installer step for each distro family, a log file, rotation, and a setting. This is the largest cost. |
| `FOGPluginRunner` (`src/Service/PluginRunner.php`) | It already runs plugin-declared tasks as the web user, which matches the web tier that writes the table. | Its sleep floor is the `PLUGINRUNNERSLEEPTIME` setting, default 60 seconds (`PluginRunner.php:89-95`). Each task interval rounds up to it (`:186-188`). The 30-second first retry would round up to 60. A sender would live in a plugin, not core. |
| `FOGTaskScheduler` | It runs as root and carries scheduled-task work. | It mixes a network sender into a root daemon. ADR 0010 moved plugin code out of root for the same reason. Rejected. |

Any of these also needs a delivery table, a secret store and a UI page. That is
a schema step and a feature, not a fire point. The 1.x line is the patch line.
A 1.x webhook that later gives way to the 2.0 contract would leave two
contracts to support. The existing plugins already cover chat notices for
people. An integrator who needs a machine feed can write a plugin listener for
the existing and new internal events. This ADR does not block that.

### 6. 1.x ships a minimal outbox (amended 2026-12-12)

**Decision.** 1.7.2 ships core webhooks for a declared subset of this ADR.
The subset uses the Decision 1 wire names and the Decision 2 contract
unchanged. A 1.x consumer therefore works against 2.0 with no change.

| Part | In the 1.x subset |
|---|---|
| Wire events | `task.completed`, `task.failed`, `task.canceled`. No other event is sent, except `webhook.test`: `POST /webhook/{id}/test` delivers one to that endpoint, with `data: {endpoint}` and the same headers and signature. The v1 OpenAPI document lists all four under `webhooks` |
| Catalog (Decision 1) | Unchanged. The other names stay reserved for 2.0 or a later 1.x |
| Payload rules (Decision 1) | All of them: `id`, `type`, `occurredAt` (UTC with `Z`), `data` with ids only, no secret |
| Delivery contract (Decision 2) | All of it: event id, headers, signing string, 300 s replay window, 10 s timeout, the retry schedule, no redirects, TLS verification on, the delivery log, pause after 50 dead deliveries, dual-secret rotation for 24 hours |
| Task job resource (Decision 4) | Not in this decision. The 1.x task handle is a separate change (it amends Decision 4 in its own PR) |

**Fire points.** The outbox row is written where the task state changes, not
where an internal event fires. As built in 1.7.2 (amended with the code facts
found in the build):

| Wire name | Where the state changes |
|---|---|
| `task.completed` | `TaskQueue::checkout()`, the one save that moves a task to Complete. `HOST_TASKING_COMPLETE`, `HOST_IMAGE_COMPLETE` and `HOST_IMAGEUP_COMPLETE` all follow it. (Amended 2026-12-22, #3409) Not the one save: `TaskManager::completeTaskRows()` moves a task that ends without a checkout (a snapin job that ends, a multicast session that the server completes, a Wake Up task). A REST edit that sets `stateID` fires all three names, in `Route::_saveEdited()` |
| `task.failed` | `TaskError::_markFailed()`, imaging and non-imaging alike. `TaskManager::reapUnrunnable()` (a task that can never run) and `TaskManager::reapSilentHostless()` (a hostless task that never reported, moved to No Report, with that state id in the payload). (Amended 2026-12-22, #3409) A REST edit that sets `stateID` to Failed, in `Route::_saveEdited()` |
| `task.canceled` | `Task::cancel()`, and `TaskManager::cancel()`, the bulk path the UI and `Route::cancel()` use. (Amended 2026-12-22, #3409) A REST edit that sets `stateID` to Canceled, in `Route::_saveEdited()` |

The row the original table cited at `TaskQueue.php:1371` (`HOST_IMAGE_FAIL`
in the checkout) is not a fire point: that catch path logs and does not save
a failed state, so no `task.failed` comes from it. A failed capture move
inside the checkout takes back the `task.completed` row it already wrote
(`Outbox::retract()`), so a consumer never sees a completion that the task
does not keep.

Two facts in the code shape the mapping:

- An imaging task with a host fires both `HOST_TASKING_COMPLETE` and
  `HOST_IMAGE_COMPLETE`. A hostless imaging task fires only the second.
  So the outbox records **one event per task per outcome**. A unique key on
  `webhookEvents (taskID, wireName)` enforces it in the database. A second
  source for the same task and wire name adds no row.
- The four existing events fire in `_afterCommit()`, after the transaction
  that closes the task. The `webhookEvents` row is written **inside** that
  transaction where one exists, beside the state change, not in an
  after-commit listener. A crash between the commit and a listener then
  cannot lose the event. Where no transaction exists (`Task::cancel()`),
  the row is written immediately after the successful save, as Decision 2
  allows.
- (Amended 2026-12-12, code fact.) `TaskQueue::checkout()` had no
  transaction. Every fire point now runs the state save and the event insert
  in one `PDODB::transaction()` (`Outbox::transition()` for one task,
  `Outbox::transitionMany()` for a bulk move). A failed insert logs a fault
  and the task still commits; a deadlock rolls back both and is rethrown.
- (Amended 2026-12-22, #3436.) A cancel, a checkout, an error report and the
  bulk moves end a task once. `Task::endOnce()` and `TaskManager` read the
  stored state under a row lock in that transaction, and one that comes after
  the end sends no event. An API edit of `stateID` can still move a task that
  has ended to another end state, and that sends a second event.

The task transition writes only the `webhookEvents` row. It never reads the
endpoint list and never writes a delivery row. `FOGWebhookSender` fans each
event out to one `webhookDeliveries` row per matching endpoint. The send never
happens inside the request. A failed or slow endpoint never fails or delays
the transition.

**Parts of Decision 5 that stay.** The task-created and storage-sync fire
points stay 1.x-additive internal events. They are not built in 1.7.2 and
are not wire events in 1.x.

**Storage.** Four tables:

| Table | One row per | Holds |
|---|---|---|
| `webhookEvents` | event | event id (UUID), task id, wire name, payload, `occurredAt`, fanned-out flag. `UNIQUE (taskID, wireName)` |
| `webhookEndpoints` | endpoint | URL, owner, event list, enabled, paused, consecutive dead count, the secret hash, the secret encrypted for signing, the previous secret and its expiry during a rotation |
| `webhookDeliveries` | event and endpoint | event, endpoint, state, attempt count, next attempt time. `UNIQUE (event, endpoint)` |
| `webhookAttempts` | attempt | delivery, time, response status, duration, and the first 1 KiB of the response body on a non-2xx answer only |

The event carries the payload once. Every delivery of it signs the same bytes.
Decision 2 keeps one log row per attempt. A delivery row alone keeps only the
last attempt, so the attempt log is its own table. Each table registers with
the retention registry (ADR 0023). An event row is removed only after it has
no delivery row left. (Amended 2026-12-12, code fact.) The registry keeps one
window per table, so the provisional 30 and 90 days became one setting,
`FOG_WEBHOOK_RETENTION_DAYS`, default 90. A dead delivery therefore keeps its
evidence for the longer window.

**The signing-secret key.** The sender must sign with the endpoint secret, so
the secret is stored encrypted, not only hashed. The hash serves the "shown
once" check. The encryption key lives in its own file under `/etc/fog/pki`.
The file is owned by root and is readable only by root and the group that the
web user and `FOGWebhookSender` share (mode `0640`). The key is never stored in
the database or in `.fogsettings`. A database dump or backup therefore holds
no usable endpoint secret. The installer creates the key once and never
rotates it on an update. Losing the file makes every stored secret unusable;
the admin then rotates each endpoint secret.

**Endpoint URL guard (server-side request forgery).** This resolves the open
question for 1.x. The sender and the create and edit paths apply the same
check.

- **Always refused**, in every spelling: loopback `127.0.0.0/8` and `::1`;
  link-local `169.254.0.0/16` and `fe80::/10`; unspecified `0.0.0.0` and
  `::`. An IPv4-mapped IPv6 address (`::ffff:0:0/96`) is checked by its
  embedded IPv4 address.
- **This server's own addresses are refused by default**: the address that
  `FOG_WEB_HOST` names, the server's configured IPs, and every
  `--extra-server-ip` value. The setting `FOG_WEBHOOK_ALLOW_SELF=1` allows
  them. The default is `0`. (Amended 2026-12-12, code fact.) The configured
  IPs are every address on the server's interfaces. The `--extra-server-ip`
  list lived only in `.fogsettings`, which web code never reads, so an
  address that exists only on a NAT router was invisible. The installer now
  also writes that list to `/opt/fog/.fognetwork` as `NET_extra_server_ips`.
  The guard refuses those addresses, and every address that resolves from
  the server's hostname (`NET_hostname`), an `--extra-server-name`
  (`PKI_san_dns_names`, wildcards skipped) or a name on the DNS Names page
  (`NET_extra_server_names`).
- **Private ranges are allowed by default**, because FOG integrations run on
  the LAN. `FOG_WEBHOOK_ALLOW_PRIVATE=0` refuses them.
- **Every resolved address must pass**, not only the first. The sender then
  connects to the address it checked, pinned for that connection. A second
  DNS answer cannot move the request (DNS rebinding).
- **Redirects are not followed** (Decision 2), so a 3xx cannot move the
  request to a refused address.
- **The response body is not a read channel.** The first 1 KiB is stored only
  for a non-2xx answer. Only a holder of `webhook.edit` sees it. A 2xx answer
  stores the status and the duration only.

**Sender.** A new daemon, `FOGWebhookSender`, named for its job as ADR 0026
names `FOGRetentionRunner`. It fans new `webhookEvents` rows out to
`webhookDeliveries`, then drains the due deliveries. It runs as the web user,
not root (ADR 0010). Its
loop interval must be shorter than the first 30-second retry, so the
schedule is not rounded up. That is why `FOGPluginRunner`, with its 60-second
floor, is not the host.

**Access.** A new permission node, `webhook`, with the actions `view`,
`create`, `edit` and `delete`. Decided by the maintainer on 2026-12-12. An
endpoint receives an event only for a task whose host is in a site its owner
can read (ADRs 0006 and 0019). A hostless task has no site. Its events go
only to endpoints whose owner is unrestricted by site. This fails closed.
(Amended 2026-12-12, build.) The sender checks the owner again at send time,
so a role change after the fan-out still stops the send; such a delivery goes
dead and does not count toward the pause. A caller sees only the endpoints it
owns; a `*` holder sees all, and another user's endpoint answers 404. Create
does not honor `Idempotency-Key`: the replay store would keep the response,
and that response holds the secret. (Amended 2026-12-24: on `/api/v2` it does.
The store keeps that response encrypted. See ADR 0050.)

**Why reverse Decision 5.**

- Push for task outcomes is the third gap in the 1.7.1 API scorecard
  (`docs/reviews/api-scorecard-1.7.1.md`). Every integration polls.
- Decision 5 rejected a 1.x sender for two reasons. The first was the
  cost of a daemon, a table, a secret store and a UI. That cost is
  unchanged, and 1.7.2 pays it. The second was a second contract beside
  2.0. The subset uses the 2.0 wire names, headers and signature, so it
  adds no second contract.
- 1.7 is not only a patch line. 1.7.0 and 1.7.1 both added features.

**What 1.x still leaves out.** `task.created`, `task.started`,
`task.progress`, `host.registered`, `image.captured`, `snapin.completed`,
`storage.sync.completed` and `node.offline` are not sent. Filtering by
prefix (`task.*`) works, because all three events share the prefix.

**Superseded.** Decision 5's "no delivery" sentence, and the
"Alternatives rejected" rows "A core webhook in 1.x on `FOGPluginRunner`"
(for its second-contract reason only) and "A new 1.x daemon".

## Consequences

- 1.x integrators keep polling. Their completion time is the poll interval. This
  is a known gap, stated in the API review as integrator-pain. (Amended
  2026-12-12: from 1.7.2, Decision 6 pushes the three task outcomes. Every
  other event still needs a poll.)
- (Amended 2026-12-12) The endpoint-URL guard against server-side request
  forgery is decided for 1.x in Decision 6.
- The four 1.x fire points ship small and reversible. A cancel, a non-imaging
  failure, a task creation and a sync pass become visible to every plugin.
- The `task.progress` and `node.offline` events wait for 2.0. Neither has a
  source, and each needs new design.
- The 2.0 sender must not run inside the request that changes state.
- The event table needs a retention entry and a size bound. A busy site fires
  an event for every task transition.
- A consumer must dedupe. The docs state the at-least-once rule in plain words.
- The wire names and the internal names can differ. A test in 2.0 pins the
  mapping table.
- Signing uses a shared secret. A consumer that skips the check accepts forged
  events. The docs show a verification example in two languages.

## Alternatives rejected

| Alternative | Why rejected |
|---|---|
| A core webhook in 1.x on `FOGPluginRunner` | The 60-second floor blurs the backoff. It needs a table, a secret store and a UI in the patch line. It leaves a second contract beside 2.0. |
| A new 1.x daemon | A new unit on every distro is a heavy installer change for the patch line. |
| A 1.x core sender inline in the request, like the plugins | A failed or slow endpoint stalls the FOS check-in or the cancel. There is no retry. |
| Events share `history`, `userTracking` and `taskLog` | See Decision 3. It conflicts with ADRs 0020 and 0023. |
| Server-sent events or WebSocket instead of webhooks | A consumer behind NAT can use them, but each open stream needs a held process. PHP-FPM holds none cheaply. The 2.0 Node server can add SSE later without changing the catalog. |
| A bearer secret header instead of an HMAC | The header replays. The signature binds the timestamp and the body. |
| Exactly-once delivery | Not achievable over HTTP. At-least-once with an event id gives the same effect for a consumer that dedupes. |

## Open questions

Each item has a provisional call. A later ADR or the 2.0 design may change it.

- **Does 2.0 keep the plugin listeners as they are?** Provisional: yes. They
  become consumers of the same event table, so a Slack message gains a retry.
- **How long does the event table keep rows?** Provisional: 30 days for
  delivered rows, 90 days for dead rows. Both are settings.
- **Can an endpoint filter by event type?** Provisional: yes, a list of wire
  names or a prefix such as `task.*`. The default is all events.
- **Can an endpoint filter by site or group?** Provisional: yes, through the
  object-scope boundary of ADRs 0006 and 0019. An endpoint receives only events
  for objects its owner can read.
- **Which permission creates an endpoint?** Provisional: a new `webhook`
  permission node. A role without it sees no endpoint and no delivery log. This
  is an access-control choice, so the 2.0 design asks for sign-off.
- **Does a payload include a before and after of the record?** Provisional: no.
  A payload carries ids and the new state. The consumer fetches the rest.
- **Do hostless tasks fire `task.started`?** Provisional: yes, with a null host
  id. `HOST_CHECKIN` skips them today (`TaskQueue.php:435`).
- **Does `task.completed` fire once per snapin or once per job?** Provisional:
  `snapin.completed` fires once per snapin task, and `task.completed` does not
  fire for a snapin job. This matches the two existing internal names.
  **Amended 2026-12-22 (#3409):** `task.completed` fires once for the task that
  carries a snapin job (All Snapins, Single Snapin), when its last snapin ends.
  It does not fire for each snapin, or for a job that a deploy task carries.
  The completions outside `TaskQueue::checkout()` go through
  `TaskManager::completeTaskRows()`: a snapin job that ends, a multicast session
  that the server completes, and a Wake Up task. `snapin.completed` is still not
  sent in 1.x.
- **Does a plugin plan to ship the 1.x webhook?** Provisional: not in this
  workstream. If a plugin author asks, the four fire points are enough to
  build it.
- **What guards the endpoint URL against server-side request forgery?**
  Provisional: the sender refuses loopback, link-local and private ranges unless
  an admin setting allows them. A lab uses private ranges, so the default needs
  a decision in the 2.0 design. **Resolved for 1.x on 2026-12-12 (Decision 6):**
  private ranges are allowed by default; loopback, link-local, unspecified and
  this server's own addresses are refused.
