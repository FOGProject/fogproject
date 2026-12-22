# Metrics are counted at scrape time and carry no unbounded label

## Status

accepted. Written 2026-12-21 (#3290).

## Context

FOG has no metrics. An operator who wants a graph or an alert must poll the
REST lists and count rows. Prometheus is the common tool, and most others read
its text format.

Constraints:

- No new required PHP extension, no daemon, no installer change.
- No database write per request for a metric.
- A scrape every 15 seconds must stay cheap.
- FOG holds host names, MAC addresses, IP addresses and user names. A metrics
  store is copied, kept for a long time and read by many people, so none of
  those may reach it.

## Decision

**D1. The path is `GET /api/v1/system/metrics`.** It is on v1 only, and it is
not in the frozen unversioned document. The body is the Prometheus text format
0.0.4 (`text/plain; version=0.0.4; charset=utf-8`). It is OpenMetrics 1.0
(`application/openmetrics-text; version=1.0.0; charset=utf-8`) when the
`Accept` header gives that type a higher `q` than `text/plain`. `*/*` and no
header mean 0.0.4. An error is an RFC 9457 problem document. The answer carries
`Cache-Control: no-store` and `Vary: Accept`, and no `ETag`. The body does not
pass through `Initiator::sanitizeOutput()`, which collapses white space.

**D2. Only a token made for this can read it.** The caller sends a FOG API
token or an OAuth access token as `Authorization: Bearer`. Three things must be
true after the sign-in:

- the request was signed in by that token (`RouteAuth::bearerTokenID() > 0`),
  not by a session that came along with the header;
- the token's scope list names `system.metrics.view` itself;
- the token's owner holds the permission.

`*`, `system.*` and a full-access token (no scope list) do not name it, so they
are refused. ADR 0052 lets a full-access token do what its owner can do. This
route is an exception, as the peer approval check is. The scraper's credential
sits in a config file on another machine, so a token with wider access must not
be the one that works by accident. So no token that exists today gains the
route. An OAuth client that already holds `system.*` can ask for a token with
this narrower scope, which is how OAuth scopes work. Its owner must hold the
permission.

| Caller | Answer |
|---|---|
| No credential, a bad token or a bad password | 401, as on every v1 route |
| A session cookie, HTTP basic or the legacy headers, signed in | 401 `auth.bearer_required` |
| A token whose scope list does not name the permission | 403 `auth.forbidden`, and `WWW-Authenticate` names the scope |
| A token whose owner does not hold the permission | 403 `auth.forbidden` |
| A credential over plain HTTP | 403 `auth.tls_required`, unless `FOG_API_ALLOW_HTTP` is on |

The permission of the caller is checked before the route runs. So a caller who
does not hold it gets the 403 first, whatever the credential is. A token that
misses the scope writes one `denied` audit row for each request, as every other
denial does.

No role is seeded with the permission. A role that holds `*` or `system.*`
covers it. A `system.*` role can already export the database, which holds far
more than these counts.

**D3. The permission name has three parts.** The node is `system` and the
action is `metrics.view`. `Authorization::splitPermission()` already splits at
the first dot. The role page and `Role` split at the last dot, which drops the
grant, so those now split at the first dot. No other grantable core name has two
dots. The audit gate still takes the part after the last dot. There, `view`
means an allowed read, which writes no audit row, so a scrape writes none.

**D4. The counts cover the whole server.** They are not narrowed to a site. An
aggregate that changes with the caller cannot be cached or alerted on. So a
person who is limited to one site, and who holds the permission, reads the
totals of every site. The permission's label on the role page says so.

**D5. The metrics.** Every name starts with `fog_`. A unit is a base unit.

| Name | Type | Labels |
|---|---|---|
| `fog_build_info` | gauge, always 1 | `version`, `schema`, `schema_steps`, `php_version` |
| `fog_tasks_active` | gauge | `state`, `type` |
| `fog_multicast_sessions_active` | gauge | none |
| `fog_storage_nodes` | gauge | `state`: `up`, `down`, `disabled` |
| `fog_storage_group_free_bytes` | gauge | `storage_group_id` |
| `fog_agents_checked_in` | gauge | `window_minutes`: `5`, `60`, `1440` |
| `fog_webhook_deliveries` | gauge | `state`: `pending`, `dead` |
| `fog_webhook_endpoints_paused` | gauge | none |
| `fog_api_rate_limited_requests` | gauge | none |
| `fog_api_failed_sign_ins` | gauge | none |
| `fog_http_metrics_available` | gauge, 0 or 1 | none |
| `fog_http_requests_total` | counter, APCu only | `route`, `method`, `status_class` |
| `fog_http_request_duration_seconds` | histogram, APCu only | `route`, `method`, `status_class`, `le` |
| `fog_scrape_family_success` | gauge, 0 or 1 | `family` |

`schema` stays 570 (ADR 0064), so `schema_steps` is the number of named steps
that the database holds.

`fog_tasks_active` counts the states that are not finished: queued, checked in
and in progress. The table keeps every task that ever ran, so a count of all
states reads the whole history on each scrape.

The two API limiter values are gauges, not counters, because a bucket starts
again with each window:

- `fog_api_rate_limited_requests` is the sum of `rlCount - limit`, where it is
  above 0, over the `p:` and `i:` buckets of the current minute. It is 0 when
  that limit is off.
- `fog_api_failed_sign_ins` is the sum of the `f:` buckets of the current
  failure window. The limiter writes no row for a request that it refuses
  because of failed sign-ins, so that refusal is not in either value. With
  APCu it is in `fog_http_requests_total` as a `4xx`.

**D6. A label value comes from a bounded set.** No label holds a host name, a
MAC, an IP address, a user name, a token, or a path with an ID. The route label
is the name in the route table, never the URL. A request that no route matched
has the label `none`. An unknown HTTP method is `other`.

The renderer holds the allowed labels of each metric and refuses any other, so a
new label is a change to that list and to its test. `state` and `type` are
fixed words for the rows FOG ships. A row that an administrator added has the
value `custom_<id>`. A storage group is its ID. So no label holds text that a
person typed.

**D7. The counts are read at scrape time.** One query answers one family.

| Family | Index |
|---|---|
| Active tasks | `tasks.taskStateID` |
| Active multicast sessions, without the site children | `multicastSessions.msState` |
| Agents: hosts with a seat that checked in, each host once | `hostAgents.haCheckin`, new |
| Webhook deliveries | `webhookDeliveries.wdlDue` |
| Paused endpoints | none: the table has a few rows |
| Storage nodes to ask | none: one row for each node |
| API limiter | the primary key, by prefix |

A named schema step adds the one new index. It is the only schema change. The
cutoff for an agent is computed in the zone that the column is stored in
(`StorageEpoch`), never with SQL `NOW()`.

**D8. A node is asked live, and the answer is kept longer.** No table stores
whether a node is up or how much space it has. A daemon that records it was
ruled out. So a scrape asks all enabled nodes at the same time, with one
deadline for the whole set.

- A FOG node is asked for its free space. It is `up` when it answers over HTTP
  at all, whatever the status. Otherwise its SSH port is tried.
- An external node has no FOG to ask, so only its SSH port is tried.
- A node that does not answer by the deadline is `down`.
- Free space counts only from a 200 with no `error` and a whole number of 0 or
  more. An error answer carries `free: 0`, which is not a full disk.
- No redirect is followed, and the answer has a size limit.
- A name lookup that hangs does not change what the scrape says about another
  node. D9 says what it can still delay.

The answers are kept for 60 seconds, so most scrapes ask no node. A group's free
space is the least free space of its nodes that reported, because an image must
fit on every node of the group. A group with no report has no sample.

**D9. A scrape is bounded.** Each query has a time limit in the server
(`max_statement_time` on MariaDB, `max_execution_time` on MySQL), and the
session value is put back after. The whole scrape has one deadline of 8 seconds,
which holds the wait for another scrape, the queries and the nodes. A query gets
2 seconds or the time left, and the nodes get 3 seconds or the time left. A
family with less than 0.25 seconds left does not start, and the nodes are not
asked with less than 1 second left. The nodes are last, so they cannot take the
time of another family. A family that fails or does not start is left out, and
`fog_scrape_family_success` is 0 for it. A missing sample is honest, and a 0
that means "could not count" is not.

One case can still pass the 8 seconds. Before PHP 8.3, PHP waits at the end of
the request for a name lookup that hangs. With PHP-FPM the reply is sent before
that wait, and only the PHP process is busy for longer. Without PHP-FPM the
scraper waits too, for as long as the resolver takes. The results are already kept by then,
so for 60 seconds a scrape asks no node and does not wait.

A lock file keeps two scrapes from asking the nodes at the same time. The second
one waits 4 seconds, which is longer than the nodes may take. If the first one
still asks them after that, the second one leaves the node families out. When
the lock file cannot be used, because it is a link, has another owner or cannot
be made, a scrape counts without the lock, and two can ask at the same time.

The result is cached for 5 seconds. The token is checked before the cache is
read. The cache folder is world-writable, so a cache file is written with a
temporary name and renamed, has mode 0600, and is ignored when it is a link or
has another owner. A scraper that finds another one counting waits for it for a
short time, then counts for itself. It never waits without a limit. The request
metrics are not in the cached result. A slow scrape could write an older count
over a newer one, and a counter that goes back looks like a restart.

**D10. Request metrics need APCu.** A PHP request shares no memory with the
next one. When APCu is on, one shutdown function counts each API request. When
it is off, the two families are absent and `fog_http_metrics_available` is 0.
The values are per web server and start again at 0 when PHP restarts, which
Prometheus handles for a counter.

A request that ends before the router starts is not counted, for example when
the database is down or the schema is old. The scrape fails then too, and
Prometheus shows that as `up` 0.

Other software can fill APCu. When `apc.ttl` is above 0, APCu can then drop a
single bucket, and Prometheus reads that as a counter reset.

## Rejected

| Option | Why it lost |
|---|---|
| `/metrics` at the web root | It is outside the API, so it would need its own token, TLS and limit rules. |
| Anonymous access, or an allowed IP list | The counts describe the network, and an address is not an identity. |
| A session cookie | A scraper has no session. Allowing it adds a second way in with no user. |
| A new node, `metrics.view` | It needs no parser fix, and a `system.*` role would not cover it. It lost to the name in #3290, which groups the grant with the other server grants. |
| Group names as a label | An administrator can type an address or a host name in one. The ID joins to the name in the REST API. |
| All task states | See D5. |
| A required client library | `promphp` needs APCu, Redis or a database write. The text format is small. |
| Counters in the database | One write for each request, on the busiest path. |
| A daemon that samples | A new service, and the installer would change. |
| Push to a gateway | The operator must run one more server, and a dead FOG looks healthy. |
| One series per node or per host | Its label is a host name, and the number of series grows with the fleet. |
| Free space as the sum of a group | Its nodes hold copies, so the sum promises space that no image can use. |

## Consequences

- An operator installs APCu to get request metrics. The page and the output say
  so.
- A dashboard cannot name the node that is down. The FOG dashboard does.
- A new metric needs a row in D5, an entry in the renderer's list, and a test.
