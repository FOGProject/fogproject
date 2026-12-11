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
