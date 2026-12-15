# FOG 1.6 REST API contract review, 2026-12-10

Base: `dev-branch` at `2c6811afa`. All paths are under `packages/web/`
unless stated. `R` is `src/Router/Route.php`. `OA` is
`src/Router/OpenAPI.php`. Every claim was checked in the code. No live
server was called for this review.

An outside review graded the API strong on discovery and auth, and weak
on contract consistency and integration ergonomics. This document tests
its eleven claims, then lists what else a commercial integrator trips on,
then decides which implementation phases the evidence supports.

## Summary

| # | Claim | Verdict |
|---|---|---|
| 1 | Error responses have no consistent shape | **Holds** |
| 2 | No API versioning | **Holds for REST.** The fog-agent channel is already `/agent/v1/` |
| 3 | Raw DB column names are accepted as properties | **False at the REST layer.** Only the PHP model layer accepts them. The OpenAPI text says otherwise, and it is wrong |
| 4 | No rate limiting, including failed token auth | **Holds** for REST and web login. One iPXE endpoint has its own limiter |
| 5 | No ETag / conditional requests; concurrent PUTs overwrite | **Holds** |
| 6 | No idempotency key on POST | **Holds** |
| 7 | Bearer tokens carry the owner's full permissions | **Holds** |
| 8 | Task completion is observable only by polling | **Holds for REST.** In-process events exist for most outcomes |
| 9 | Offset pagination; is ordering deterministic? | **Offset, and not deterministic.** No tie-breaker |
| 10 | Unauthenticated `swagger.json` reveals plugin classes | **Holds** |
| 11 | Two upload routes are missing from the spec | **False.** Both are documented |

Severity key: **breaking-risk** (a client can act on wrong data or lose a
write), **integrator-pain** (a client works, at extra cost), **cosmetic**.
Fix key: **additive** (safe on `dev-branch`) or **breaking** (2.0 material,
or a new API version).

## 1. Error responses have no consistent shape: holds

There is one choke point, and most errors pass through it.
`Route::sendResponse()` (R:2645) calls `HTTPResponseCodes::breakHead()`
(`src/Router/HTTPResponseCodes.php:251`). `breakHead()` sets the status,
always sends `Content-Type: application/json` (`:266`), echoes the body
verbatim and exits. The shapes that reach it differ.

| Location | Status | Body shape | Example |
|---|---|---|---|
| R:2283 unknown route | 404 | `{error}` | `{"error":"No such route."}` |
| R:2277 wrong verb (+ `Allow`) | 405 | `{error}` | `{"error":"Method not allowed."}` |
| R:2288 other dispatch miss | 501 | empty | |
| R:8484 `_requireFound` (indiv, edit, task, cancel) | 404 | **empty** | |
| R:8738 `delete` | 404 | **empty** | |
| R:1544 `_assertFilterKeys` | 400 | `{error, valid[]}` | `Unknown filter field(s) for host: foo` |
| R:1619, 10072, 10170, 10196 field checks | 400 | `{error}` | `Cannot select %s field(s): %s` |
| R:11751 `_requestObject` | 400 | `{error}` | `Request body must be a JSON object` |
| R:7337, 7375, 7439, 7480, 7887, 7957, 8139, 9735 | 400 | `{error}` | `Required database field is empty: name` |
| R:6837, 7930 duplicate | 409 | `{error}` | `Already created` |
| R:6912 referenced id out of scope | 404 | `{error}` | `A referenced object does not exist.` |
| R:7700, 8193, 12557, 12700, 12722 `save()` false | 500 | **empty** | |
| R:12751 join on non-group class | 400 | **empty** | |
| R:2731 `_sendCaught`, 25 call sites | exception code if 400-599, **else 406** | `{error: getMessage()}` | |
| R:11670 `deletemass` DB refusal | 409 on FK text, else 406 | `{error}` with driver text | |
| R:4336-4404 `classImport` | 400 / 500 | `{error, title}` | `{"error":"The request body is empty.","title":"Import Failed"}` |
| R:8237, 8243, 8309, 8314 snapin uploads | 400 / 500 | **bare text** labeled JSON | `Storage Node: 10.0.0.5: SSH Connection has failed.` |
| R:3708 agent enrollment action | 404 | **bare text** labeled JSON | `unknown action` |
| R:2350, 2542, 2594, 2624 auth failures | 401 | **empty** | |
| R:1298 role network restriction | 403 | `{error}` | |
| `src/Auth/Authorization.php:2017, 2765, 1700` | 403 | `{error}` | `You do not have permission to perform this action.` |
| `src/Auth/CSRF.php:72` session-cookie CSRF | 403 | **plain text, text/html** | `Forbidden (invalid CSRF token)` |
| `src/Base/FOGManagerController.php:1831` `fatal()` | **200** | `{error}` with SQL | `An SQL error occurred: ... SQL: SELECT ...` |
| R:1229, 3271-3608 `/agent/v1/*` | 401/400/403/409/503 | `{status:"error"\|"blocked"\|..., reason\|error}` | `{"status":"blocked","reason":"..."}` |
| fog-plugins `oidc` `OIDCFlow::_fail` | 302 | redirect, flash message | |

- **Counts.** `sendResponse(` 57 call lines in R. `setErrorMessage(` 25.
  `_sendCaught(` 25. `breakHead(` 17, 16 of them on agent routes. Ad hoc
  `http_response_code` + `echo`: CSRF.php (3), Authorization.php (4,
  page/AJAX only), DatabaseManager.php (4).
- **No 422 exists.** Field validation answers 400.
- **406 is wrong.** An exception without a 4xx/5xx code answers 406 Not
  Acceptable (R:2735). 406 means content negotiation failed. It covers
  last-admin guards and grant checks (`Authorization.php:3263-3555`).
- **No uncaught-error handler.** There is no `set_exception_handler` on the
  web path. `create` and `edit` catch `\Exception`, not `\Error`. A
  `TypeError` becomes a PHP fatal whose body depends on `display_errors`.
- **The spec declares the shape weakly.** One `Error` schema, `{error:
  string}` (OA:643). 400 references it. 401, 403 and 404 declare no body
  (OA:3113-3115).

**Leaks into response bodies.** No stack traces were found. These leak:

- `fatal()` puts the PDO message and the full SQL into a **200**
  (`FOGManagerController.php:1812`, `:1831-1837`). Any list query that
  fails at the database triggers it. I found no way for a caller to force
  it: filter keys are checked (R:1523) and values are bound.
- `_sendCaught` returns `getMessage()` of every caught exception, including
  `PDOException` (R:2783).
- `deletemass` returns driver text for a non-FK DB error (R:11670).
- Snapin uploads return the storage node IP and remote paths
  (`src/Items/Snapin.php:588, 601, 614, 835, 851`).
- Agent routes return `getMessage()`, and `src/Agent/Enrollment.php:928`
  puts the signing helper's raw output into it.

Severity: **integrator-pain**, and **breaking-risk** for the 200-with-error
and the leaks. Fix: **additive** if the new body is a superset of the old
(see ADR 0049). Size: 6-8 files; schema no; reversible yes; lab run yes.

## 2. No API versioning: holds for REST

- REST routes are `<webroot>/<class>/<action>`. The installer rewrites
  every non-file path to `api/index.php` (`lib/common/functions.sh:17080-17082`
  Apache, `:16487` nginx).
- No request version header is read. No `Deprecation` or `Sunset` header
  is sent. No operation is `deprecated: true` in the document.
- `info.version` is the FOG release, `FOG_VERSION` (OA:271). `servers[]` is
  the bare webroot (OA:310-324).
- **Exception:** the fog-agent channel is already versioned:
  `AGENT_ROUTE_SEGMENT = 'agent/v1/'` (R:148, routes R:1894-1901).

Severity: **integrator-pain** now, **breaking-risk** at 2.0. Fix:
**additive**. Size: 3-4 files; schema no; reversible yes; lab run yes
(rewrite rules on Apache and nginx).

## 3. Raw column names accepted as properties: false at the REST layer

The OpenAPI `info.description` says "every property is also addressable by
its raw database column name" (OA:289-292). That is true of the PHP model
layer only. `FOGController::key()` (`src/Base/FOGController.php:1536`)
flips a column name to its property, and `get()`/`set()` accept either.

The REST layer reads property names only:

- **Create:** `_applyCreateFields` (R:7982-7984) maps each column to its
  property, then reads the body by property.
- **Update:** `_applyEditFields` (R:7074-7091) does the same, and skips any
  key the body does not carry by property name. So
  `PUT /host/1 {"hostName":"x"}` changes nothing and still answers
  success. **That silent drop is the real integrator trap.**
- **Filters:** `_assertFilterKeys` (R:1523-1544) refuses any key that is
  not a property, with a 400.
- **Responses:** rows are re-keyed to property names
  (`FOGController.php:1873-1896`). No response carries a column name.
- `x-fog-column` (OA:788) is an annotation only.

| Consumer | Talks to REST? | Sends or reads column names? | Evidence |
|---|---|---|---|
| Web UI JS | Barely: `system/userpref`, `system/savedfilter*` only | No (its column-like keys come from `management/index.php` grids) | `management/js/fog/fog.common.js:254-256, 562, 597`; `fog.filters.js:28-515` |
| fog-agent | `/agent/v1/*` only | No; snake_case bodies | fog-agent `internal/enroll/client.go:500-786` |
| FOS | No; `service/*.php` | No | fos `rootfs_overlay/.../funcs.sh:2412` and siblings |
| fog-sdk | Yes, generated | Reads `x-fog-column` as metadata, makes a PowerShell parameter alias; wire keys are properties | fog-sdk `spec/tools/Build-FogApiSpec.ps1:242`, `spec/fog-api-spec.json:5406-5414` |
| FogApi (PowerShell) | Yes | No. Sends properties; reads the `imagename` extra key | FogApi `New-FogHost.ps1:67-70`, `Send-FogImage.ps1:198` |
| Plugins | In-process only (`Route::getList` etc.) | Use properties | fog-plugins `location/src/Hooks/AddLocationImport.php:97` |

Severity: **integrator-pain** (the silent drop), **cosmetic** (the wrong
sentence). Fix: **additive**. Size: 2 files; schema no; reversible yes;
lab run no.

## 4. No rate limiting: holds

- A bad Bearer token, `fog-api-token`, `fog-user-token` or basic-auth
  password is audited and answered 401 with no counter, delay or lockout
  (R:2296-2350, 2510-2552, 2560-2594).
- `HTTP_TOO_MANY_REQUESTS` is defined (`HTTPResponseCodes.php:79`) and used
  nowhere.
- Web login has no lockout either (`src/Items/User.php:197, 873-884`).
- **Exception:** `service/checkcredentials.php:27-60` limits the iPXE
  credential prompt to 5 tries per IP per 300 s. It does not cover REST.

Severity: **breaking-risk** (credential guessing is unbounded). Fix:
**additive**. Size: 4-6 files; **schema yes** (a counter table and three
settings); reversible yes; lab run yes.

## 5. No conditional requests: holds

- No `ETag`, `If-Match`, `If-None-Match` or `Last-Modified` anywhere.
  `HTTP_PRECONDITION_FAILED` is defined and unused (`HTTPResponseCodes.php:66`).
- `edit()` (R:7666) sets only the fields the body carries, but
  `FOGController::save()` writes **every** field from the row it loaded at
  the start of the request (`FOGController.php:727, 918`). Two concurrent
  PUTs to different fields: the second writes back the first one's field
  from its stale snapshot. Last writer wins, silently.
- There is no version column.

Severity: **breaking-risk**. Fix: **additive** (If-Match is optional).
Size: 3-4 files; schema no (hash the loaded row); reversible yes; lab run
yes.

## 6. No idempotency key: holds

No code reads an `Idempotency-Key` header. A retried task-create can create
a second task. Severity: **breaking-risk** for automation. Fix:
**additive**. Size: 4-5 files; **schema yes** (a key store); reversible
yes; lab run yes.

## 7. Tokens carry full permissions: holds

- `apiTokens` (`commons/schema.php:7567-7597`) has `atUserID`, `atHash`,
  `atEnabled`, `atLastUsed`. No scope, read-only or expiry column. The
  schema comment says "Every token acts with this user's roles".
- `APIToken::resolve()` loads the owner and returns it
  (`src/Items/APIToken.php:~330-355`). `_testBearer` binds that user
  (R:2510-2530).
- Last-used tracking **exists**: `touch()` writes `atLastUsed` at most every
  300 s (`APIToken.php:55`).
- `resolve()` does not check the owner's `uAllowAPI`, by design (schema
  comment). An OIDC-sourced account can hold a Bearer token.

Severity: **integrator-pain** (no least-privilege token for a CI job).
Fix: **additive** with grandfathering. Size: 4-6 files; **schema yes**;
reversible yes; lab run yes.

## 8. Completion only by polling: holds for REST

No webhook, SSE or push exists in core. The in-process events a webhook
could hang off:

| Event | Bus | Fired at |
|---|---|---|
| `HOST_CHECKIN` | `EventManager::notify` | `src/TaskHandling/TaskQueue.php:438-441` |
| `HOST_TASKING_COMPLETE` | `HookManager::processEvent` | `TaskQueue.php:1251` |
| `HOST_IMAGE_COMPLETE` / `HOST_IMAGEUP_COMPLETE` | notify | `TaskQueue.php:1376-1377` |
| `HOST_IMAGE_FAIL` | notify | `TaskQueue.php:1371`; `src/TaskHandling/TaskError.php:239-240` (from `service/taskerror.php`) |
| `HOST_SNAPIN_COMPLETE` | notify | `src/Agent/Snapins.php:559-560`; `src/Client/SnapinClient.php:77-78` |
| `HOST_SNAPINTASK_COMPLETE` | notify | `src/Agent/Snapins.php:516-517` |
| `HOST_REGISTER` | processEvent | `src/Boot/Registration.php:550, 1013, 1075` |

- **Gaps:** cancel fires nothing (`src/Items/Task.php:494-521`). A
  non-imaging failure fires nothing (`TaskError.php:224-231`). No storage
  sync or node-offline event exists.
- Every task transition writes a `taskLog` row (`src/Items/TaskLog.php:211`).
- The Slack, Pushbullet and ntfy plugins already deliver five of these
  events outbound. They are the pattern a webhook follows.
- Activity and audit are **already separate** (ADRs 0020, 0021, 0023):
  `history`/`userTracking`/`taskLog` feed Activity; `auditLog`/`auditChange`
  are the audit trail.

Severity: **integrator-pain**. Fix: **additive** (a minimal webhook) or 2.0.
Size: design only in this workstream (ADR 0051).

## 9. Pagination: offset, not deterministic

- `?start` and `?length` become `LIMIT start, length`
  (`FOGManagerController.php:494-557`). No `start` means `LIMIT 0, 10000`.
- Ordering is `ORDER BY name ASC` with **no tie-breaker**
  (`FOGManagerController.php:693`; client order at `:697-726`). Two hosts
  with one name can swap between pages, so a page walk can repeat one and
  skip the other.
- The envelope's `nextUrl` is the only end-of-data signal (OA:1318-1321).

Severity: **breaking-risk** (silent skip). Fix: **additive** (append the
primary key). Size: 1 file; schema no; reversible yes; lab run no.

## 10. Unauthenticated `swagger.json`: holds

`system/openapi` and `swagger.json` are in `$unauthexact` (R:1169-1187).
`API_VALID_CLASSES` runs before dispatch (R:1325), so installed plugin
classes appear in the document. The only gate is `FOG_API_ENABLED`. There
is no setting to hide or authenticate the document.

Severity: **cosmetic** to **integrator-pain** (inventory disclosure). Fix:
**additive** (a setting). Size: 2-3 files; schema yes (a setting row);
reversible yes; lab run no.

## 11. Two upload routes missing from the spec: false

R:1994 registers `POST /snapin/createwithfile`. R:1995 registers
`POST /storagegroup/[i:id]/uploadsnapinfiles`. Both are in the document
(OA:5047-5048, ops at OA:5139 and OA:5281).
`tests/openapi-route-coverage.test.php` passes: "58 routes served, 57
described, 1 deliberately not (openapiSwaggerAlias)". Plugin `/ext/` routes
are not in the document; that is the only real gap.

## Other things an integrator trips on

| Finding | Evidence | Severity | Fix |
|---|---|---|---|
| 200 with an error body | `fatal()` above; `/bandwidth/{dev}` answers 200 `{"dev":"Unknown",...}` (R:9982) | breaking-risk | additive |
| Empty-body 401/404/500 | R:2350, 8484, 7700 | integrator-pain | additive |
| Bare text labeled JSON | R:3708, 8239, 8245, 8311, 8316 | integrator-pain | additive |
| 406 for refusals | R:2735 | integrator-pain | breaking (status change) |
| No 422 | field errors are 400 | cosmetic | breaking (status change) |
| Mixed casing | entities camelCase; envelope `_lang`, `DT_RowId`; agent routes snake_case (R:3463) | cosmetic | breaking |
| `''` vs `null` for "never" | `lastAttempt` is `''`, `readAt` is `null` (OA:2158-2171) | integrator-pain | breaking |
| Dates are `Y-m-d H:i:s`, no zone, declared `format: date-time` | `FOGManagerController.php:319-322`; OA:590; zone varies by era (`src/Base/StorageEpoch.php:1-17`) | integrator-pain | doc fix additive; value change breaking |
| Booleans as `"0"`/`"1"` or `0`/`1` | ENUM vs TINYINT columns (OA:566-576; ADR 0028) | integrator-pain | breaking |
| Success is `{"msg":"success"}`, 17 sites | R:2806, 2857 | cosmetic | additive |
| Session CSRF failure is text/html | `CSRF.php:72` | integrator-pain | additive |

## Gate: which phases the evidence supports

| Phase | Decision | Why |
|---|---|---|
| 1 ADRs | **Keep all four.** Numbers 0049-0052 | `docs/adr/0048-*.md` exists untracked in the main checkout from an earlier attempt. Skipping 0048 avoids a collision if it is ever committed |
| 2 Error envelope | **Keep.** Add `fatal()` and the `/bandwidth` 200 to the emitter list. Exclude `/agent/v1/*` from the envelope (see ADR 0049) but stop its 5xx leaks | Claim 1 holds, and the leaks are worse than the brief assumed |
| 3 Versioning | **Keep, reshaped.** There is no raw-column REST usage to deprecate. Apply Deprecation/Link and logging to **column-spelled body keys**, which are silently dropped today. Correct the false OpenAPI sentence | Claim 3 is false; the silent drop is the real risk |
| 4 Write safety | **Keep all three items.** Add the pagination tie-breaker as its own commit | Claims 4, 5, 6 hold; claim 9 found a silent-skip bug |
| Claim 11 | **Cut.** Nothing to add | Both routes are documented |

The review changes details, not scope, so the work continues without a
stop.

## Addendum: 1.7.2 closure (2026-12-14)

This addendum records the state of the 56 numbered rows of
`docs/reviews/api-scorecard-1.7.1.md` after the 1.7.2 program. Each status comes
from the row's own text, a pull request body, or a merge commit on `dev-branch`.
"Closed on v1" means the `/api/v1/` routes changed. The unversioned routes stay
frozen (ADR 0050). A pull request number is `#n`. The sha is the merge commit.

Totals: 19 Closed, 10 Closed on v1, 4 By design, 23 Open, 0 Unverified.

| Row | Gap | Status | Evidence |
| --- | --- | --- | --- |
| 1 | Token scopes and expiry | Closed | #2739, 0ae377b19b |
| 2 | Timestamps without a zone | Closed on v1 | #2743, 4ae4ffcdb4. Unversioned values frozen; its document fixed by row 32 |
| 3 | No push for task outcomes | Closed | #2747, 2b0e44e7bb. Webhooks for completed, failed, canceled |
| 4 | No job handle for tasks | Closed on v1 | #2746, ecb560ed44. Unversioned body stays a placeholder |
| 5 | Create answers 200 without `Location` | Closed on v1 | #2743, 4ae4ffcdb4 |
| 6 | Mixed booleans and empty values | Closed on v1 | #2743, 4ae4ffcdb4. Rows 13 and 14 name the routes not shaped |
| 7 | No `sort`, `fields`, filter operators | Closed | #2742, 5797895fce. Both prefixes; cursor paging added |
| 8 | DataTables keys in the envelope | Closed on v1 | #2743, 4ae4ffcdb4 |
| 9 | No PATCH | Closed | #2746, ecb560ed44 |
| 10 | No OAuth2 client credentials | Closed | #2812, 2550df8f11. ADR 0054; `/api/v1/oauth/token` only |
| 11 | OpenAPI 3.0.3 | Closed on v1 | #2816, 2f81620b58. See row 55 |
| 12 | Token management over REST | Open | Decided UI-only on 2026-12-12; needs its own ADR. No issue |
| 13 | v1 shaping skips count, names, ids, unisearch, `system/*` | Closed on v1 | Typed on v1: names, ids, unisearch and `system/savedfilters`. `count` and the rest of `system/*` need no shaping. See scorecard row 13 |
| 14 | `pluginItems` keep raw 1.x values on v1 | Open | Needs a plugin-side column type. No issue |
| 15 | v1 412 names no fields | Open | `If-Match` is one ETag per object. No issue |
| 16 | Edit inputs the ratchet cannot see | Open | The count is a lower bound. No issue |
| 17 | Host level radios outside any form | Open | Needs a client rule for a radio set. No issue |
| 18 | CI has no database for `*-db` tests | Open | Needs a CI database service in `fog-workflows`. No issue |
| 19 | Update onto a taken unique value answers 500 | Open | #2766 changed creates only ("Updates keep their current path"). No issue |
| 20 | Plugin creates that relied on the upsert | Open | The plugins repo is not audited. No issue |
| 21 | Host create or edit moves a MAC another host owns | Closed | #2798, 3d22f3352a (fixes #2763). 409 `resource.duplicate` |
| 22 | `createwithfile` replaces a same-name file before the 409 | Open | #2777 fixed snapin edit only, not this path. No issue |
| 23 | 409 entry returns `params`, `args`, `runWithArgs`, `uri` text | Open | Not in the redaction pattern. No issue |
| 24 | StorageNode edit page renders `pass` and `apikey` | Open | #2765 |
| 25 | Secrets excluded from conflict detection | Open | Waits for #2765 |
| 26 | Duplicate `operationId` `System_SearchAll` | Closed | #2778, 469d6db67f |
| 27 | `POST /unisearch/{item}` not documented | Closed | #2778, 469d6db67f |
| 28 | `HEAD /system/status` and `/system/info` undocumented | By design | HEAD is `GET` without a body. Allow-listed in the contract test |
| 29 | `POST /hostdirectory` cannot succeed | Open | Documented only; router and model still conflict. No issue |
| 30 | `POST /task` always answers `validation.required` | Open | Documented only; use `POST /{host,group}/{id}/task`. No issue |
| 31 | v1 document listed five `/agent` routes it does not serve | Closed | #2778, 469d6db67f. Eight `/agent/v1/` operations stay listed and pinned |
| 32 | Unversioned timestamps declared `date-time` | Closed | #2778, 469d6db67f. Document fix; routes unchanged |
| 33 | `multicastsession` and `userprefs` shapes undocumented | Closed | #2778, 469d6db67f. Document fix; routes unchanged |
| 34 | v1 `userprefs` and `multicastsession` shapes | Closed | #2778, 469d6db67f |
| 35 | Integer types vary by PHP version | Closed on v1 | #2778, 469d6db67f. Unversioned is documented as `oneOf` |
| 36 | `POST /imagetype` overwrote a row | Closed | #2766, a2524c25b7 (fixes #2756) |
| 37 | A duplicate create answered 500 on 20 classes | Closed | #2766, a2524c25b7 (fixes #2756) |
| 38 | `GET /{class}/ids` item type | Closed | #2778, 469d6db67f. Document fix |
| 39 | Settings cache flush and refresh bodies | Closed | #2778, 469d6db67f. Document fix |
| 40 | `/{class}/names` logs a PHP warning | Open | #2773. Route frozen; pinned in the contract walk |
| 41 | `GET /logfiles/{id}` documented as an object | Closed | #2778, 469d6db67f. Document fix |
| 42 | `?expand` counters not in the schema | Closed | #2778, 469d6db67f. Document fix |
| 43 | `POST /group/join` with a non-array `hosts` | Open | Route frozen; not changed. No issue |
| 44 | HTTPS not enforced | Closed in 1.7.2 (this PR) | v1 refuses a Bearer token and `oauth/token` over plain HTTP; unversioned sends `Deprecation`. Schema 568 |
| 45 | Client protocol paths still move an owned extra MAC | Open | Out of scope of #2798. No issue |
| 46 | The owned-MAC 409 is not site-scoped | By design | The scorecard row says "Open by design". The MAC index is global |
| 47 | The owned-MAC check is check-then-write | Open | The unique index is the last guard. No issue |
| 48 | `oauth/token` writes one audit row per bad request | Open | Recorded by ADR 0054 D7; audit retention bounds it. No issue |
| 49 | A client token can mint enrollment tokens, PINs, webhook secrets | By design | Decided 2026-12-14; the scope is the control. #2812, 2550df8f11 |
| 50 | Problem logger printed argument values | Closed | #2812, 2550df8f11 |
| 51 | Site catch-all outside conflict detection | Open | #2813 added gates and an audit row, not a baseline hash. No issue |
| 52 | User edit page shows the legacy `uAPIToken` | Open | #2776 |
| 53 | Restricted host import reads all rows into memory | Open | Not changed. No issue |
| 54 | API Documentation page renders the 3.0.3 document | By design | 3.1 resolver took 1798 ms against 156 ms per expand. #2816, 2f81620b58 |
| 55 | OpenAPI 3.1 on v1 | Closed on v1 | #2816, 2f81620b58. Unversioned stays 3.0.3 |
| 56 | Fixed-route tags missing from `tags` | Closed on v1 | #2816, 2f81620b58. Unversioned is frozen and still lacks six tags |

### Still open

- Row 12: token management over REST needs its own ADR.
- Row 13: names, ids, unisearch and `system/savedfilters` type their values on v1. `count` and the rest of `system/*` keep 1.x bodies.
- Row 14: plugin objects keep raw 1.x values on v1.
- Row 15: the v1 412 problem names no fields.
- Row 16: the edit-field ratchet cannot see some inputs.
- Row 17: the host level radios sit outside any form.
- Row 18: CI has no database, so `*-db` tests skip.
- Row 19: an update onto a taken unique value answers 500.
- Row 20: plugin creates that relied on the upsert are not audited.
- Row 22: `createwithfile` replaces a same-name file before it answers 409.
- Row 23: four text fields appear in a 409 entry without redaction.
- Row 24: the StorageNode page renders its secrets (#2765).
- Row 25: secrets stay outside conflict detection until #2765 ships.
- Row 29: `POST /hostdirectory` cannot succeed.
- Row 30: `POST /task` always answers `validation.required`.
- Row 40: `/{class}/names` logs a warning (#2773).
- Row 43: `POST /group/join` throws on a non-array `hosts`.
- Row 44: the API does not enforce HTTPS.
- Row 45: client-protocol paths still move an owned extra MAC.
- Row 47: the owned-MAC check is check-then-write.
- Row 48: `oauth/token` writes one audit row per bad request.
- Row 51: the Site catch-all is outside conflict detection.
- Row 52: the User page shows the legacy API token (#2776).
- Row 53: a restricted host import reads every row into memory.
- Not a scorecard row: #2818. Two v1 webhook delivery times are raw database strings without `format: date-time`.

### Downstream

FogApi and fog-sdk follow-ups from the pull request bodies, not done here:

- fog-sdk: regenerate from `/fog/api/v1/system/openapi` with a 3.1-capable generator (#2816).
- fog-sdk: add `oauth2` scheme and `/oauth/token` (#2812), webhook routes, models and signature helper (#2747), `patch` and the v1 task create response (#2746), v1 clients from the v1 document (#2743).
- fog-sdk: add the query parameters, `nextCursor`, `validation.unknown_field` (#2742) and `auth.token_expired` (#2739).
- fog-sdk: add the 409 `resource.duplicate` on creates, host create, PUT, PATCH and join, `/group/join` and `createwithfile` (#2766, #2798). Regenerate both prefixes (#2778).
- fog-sdk: add `NamedIdList`, `UnisearchResult` and `NamedId` (`id` is an integer), and the nullable date-time `savedFilter.modified` (scorecard row 13).
- FogApi: a v1 `names` or `unisearch` id is an integer, not text. Check code that compares an id as text (scorecard row 13).
- FogApi: `Set-FogInventory` and the generated `New-Fog*` wrappers relied on the create overwrite and now get 409 (#2766).
- FogApi: `Set-FogHost` and `Add-FogHost` callers that relied on a MAC move now get 409 (#2798).
- FogApi: check the timestamp and `pct` parsers, unisearch paths, v1 `prefs` and multicast `image` (#2778).
- FogApi: optional additions are PATCH (#2746), sort, fields, cursor and operators (#2742), webhook routes (#2747) and a client-credentials helper (#2812).
