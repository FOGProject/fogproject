# FOG 1.7.1 REST API scorecard, 2026-12-12

Base: the `1.7.1` tag (schema 554). Checked against `packages/web/src/Router/*`,
the `apiTokens` schema, ADRs 0049-0052 and
`docs/reviews/api-review-2026-12-10.md`. No live server was called.

The benchmark is common practice across large commercial REST APIs plus the
relevant IETF documents, not any one vendor.

## Summary

1.7.1 closed the gaps that make the API unsafe to automate against: error
shape, versioning, lost updates, duplicate creates, unbounded credential
guessing and unstable paging. The 2026-12-10 review upheld 9 of its 11 claims;
1.7.1 fixed 7 of those 9. The protocol layer is close to commercial practice.
The data layer is not: timestamps carry no zone, booleans and empty values are
mixed, creates answer 200 without `Location`, and lists have no sort, field
selection or cursor. Tokens cannot be scoped or expired, and there is no push
channel.

## Scorecard

| Standard | 1.7.0 | 1.7.1 | Evidence in 1.7.1 |
| --- | --- | --- | --- |
| Error format (RFC 9457) | Eight shapes, empty 401/404/500 bodies, SQL in a 200 | Met. Problem document plus a stable `code`, `errors[]`, legacy `error` kept | `Router/Problem.php`, `Router/ProblemCode.php` |
| No internals in errors | PDO text, SQL, node IPs leaked | Met. 5xx carries a request reference only | ADR 0049 rule 5 |
| Request correlation | None | Met. `FOG-Request-Id` on every response | #2666 |
| Versioning | None on REST | Met. `/api/v1/` path prefix; unversioned routes frozen | ADR 0050 |
| Deprecation signaling (RFC 9745, 8594) | None | Met. `Deprecation`, `Sunset`, `Link` helper; column-spelled keys flagged instead of silently dropped | `Router/Deprecation.php` |
| Correct status codes | 406 for refusals, 501 for misses, no 422 | Met on v1. 422 for field errors, 412, 409, 429, 403 for unviewable classes. Unversioned keeps 400 by design | 1.7.1 release notes, API table |
| A create never overwrites a row | A duplicate unique key replaced the stored row and answered 200, or answered a bare 500 | Met on both prefixes in 1.7.2 (#2756): 409 `resource.duplicate`, the clashing fields in `errors[]`, nothing written. The name check keeps 409 `request.conflict` | `Base/FOGController.php` plain INSERT mode (`plainInsert()`), `Exception/DuplicateKey.php`, `Route::create()` |
| An update onto a taken unique value | `PUT` renamed a row onto a value another row holds and answered a bare 500 | Missing. Same swallowed-error chain as the create had; not changed by #2756 | `Route::edit()` answers `false` as 500 (open gap 19) |
| Optimistic concurrency | Last writer wins silently | Met. `ETag` on GET and PUT, `If-Match` gives 412, opt-in | `Router/ETag.php` |
| Idempotent POST | None | Met. `Idempotency-Key`, 24 h, replay header, 422 on key reuse, 409 in flight | `Router/Idempotency.php` |
| Rate limiting | None | Met. Per principal, per IP, failed-auth limit; `Retry-After`, `RateLimit-Policy` | `Router/RateLimit.php` |
| Stable pagination order | No tie-breaker | Met. Falls back to `id` | #2678 |
| Spec published, auth-gated | Public, leaks plugin inventory | Met. Login required | #2705 |
| Spec version | OpenAPI 3.0.3 | Partial. Still 3.0.3 | `OpenAPI::OAS_VERSION` |
| Token auth | Hashed Bearer tokens | Partial. No scopes, no expiry | `apiTokens` has no scope or expiry column |
| Machine credentials (OAuth2 client credentials) | No | Missing | No OAuth code under `src/Router`, `src/Auth` |
| Events or webhooks | Polling only | Missing. Catalog designed, deferred to 2.0 | ADR 0051 |
| Async job handle | No | Missing. Task create returns success; the task is found by polling the list. Closed in 1.7.2 on v1 (#2746): the answer names the tasks | ADR 0051 context; ADR 0050 section 9 |
| Create returns 201 and `Location` | 200, no `Location` | Missing, except `POST /snapin/createwithfile`. Closed in 1.7.2 on v1 (#2743) | `Route::create()` |
| PATCH for partial update | No route | Missing. PUT already means partial update, which is non-standard. Closed in 1.7.2 (#2746): PATCH is the same route as PUT | No PATCH route registered; only `Auth/CSRF.php` lists the verb. ADR 0050 section 9 |
| Timestamps (RFC 3339 with zone) | `Y-m-d H:i:s`, no zone, declared `date-time` | Missing. Unchanged | `OpenAPI.php` SQL-type map; `Base/StorageEpoch.php` for the zone boundary |
| Consistent booleans and nulls | `"0"`/`0`, `''`/`null` mixed | Missing. Unchanged | Review, "Other things an integrator trips on" |
| Consistent casing, clean envelope | camelCase plus `DT_RowId`, `_lang`, `recordsTotal` | Missing. DataTables fields still in the API envelope | `OpenAPI.php` list schema |
| Resource-style paths | Verbs optional (`/create`, `/edit`, `/delete`) | Mostly met. `POST /host`, `PUT /host/1`, `DELETE /host/1` work; `/join`, `/cancel`, `/count`, `/names`, `/ids` stay RPC-style | Route table in `Route.php` |
| Pagination style | Offset | Partial. Offset with `nextUrl`; no cursor | `start`, `length`; `FOGManagerController::MAX_ROWS` |
| Sorting, field selection | `expand` only | Missing. No `sort` or `fields` parameter | Documented query parameters |
| Filtering | Equality, comma for OR | Partial. No ranges, no comparison operators, no date windows | `filter` parameter in `OpenAPI.php` |

## Open gaps, ranked

Ranked by how soon a real integration hits them.

| # | Gap | Why it matters | Fix type | Size |
| --- | --- | --- | --- | --- |
| 1 | Token scopes and expiry | A read-only CI job holds a token that can delete hosts, forever | Additive (ADR 0052; NULL means full scope) | 4-6 files; schema yes; reversible; lab run |
| 2 | Timestamps without a zone | A `date-time` value that is not RFC 3339 breaks generated clients | Doc fix additive; value change v1 or v2 | Doc: 1 file. Value: emitter-wide |
| 3 | No push for task outcomes | Every integration polls; cancel and non-imaging failure fire nothing in-process | Fire points additive; delivery per ADR 0051 | Fire points: 3-4 files, no schema |
| 4 | No job handle for tasks | Starting a deploy gives no handle to watch it | Additive: return the task id and a `Location`. Closed in 1.7.2 on v1 (#2746); the unversioned body stays a placeholder | 2-3 files, no schema |
| 5 | Create answers 200 without `Location` | Codegen and HTTP libraries expect 201 | Breaking on unversioned; fine on v1 | 1-2 files |
| 6 | Mixed booleans and `''` vs `null` | Typed clients need per-field coercion | Breaking; v1 or v2 | Emitter-wide |
| 7 | No `sort` or `fields`, equality-only filters | Over-fetching; "changed since" queries impossible | Additive | 2-3 files, no schema |
| 8 | DataTables fields in the API envelope | UI concerns in the contract | Breaking; v1 or v2 | Moderate |
| 9 | No PATCH; PUT is partial | Surprises clients sending a full PUT | Additive: PATCH as the partial alias, document PUT. Closed in 1.7.2 (#2746) | 1-2 files |
| 10 | No OAuth2 client credentials | Enterprise tooling expects it | Additive, larger | Several files; schema yes |
| 11 | OpenAPI 3.0.3 | 3.1 aligns with JSON Schema | Additive | Generator change |
| 12 | Token management over REST (list, self-revoke, rotation): UI-only by decision 2026-12-12; needs its own ADR. | An integration cannot rotate its own token | A new credential path; open | Its own ADR first |
| 13 | v1 shaping covers entity lists and bodies only (list, search, current, pendingmacs and single GETs); count, names, ids, unisearch and system/* keep 1.x bodies | A client sees typed values on a list and raw values on a unisearch hit | Additive on v1 until frozen; breaking after | One arm per route in `Route.php`; no schema |
| 14 | pluginItems on v1 keeps raw 1.x values | A plugin object has `"0"` and zone-less times beside a typed host | Needs a plugin-side column type; additive until v1 is frozen | `Route.php` plus the plugin manifest |
| 15 | The v1 412 problem document names no fields. The web UI's edit 409 lists each field, both values and who changed it (#2749) | A client that gets 412 re-reads the object and diffs it by hand | Additive on v1. `If-Match` is one ETag for the whole object, so the server cannot tell the client's changes from the other writer's. The client must also send what it loaded, per field | `Route.php` 412 arm, `Router/Problem.php`, and a per-field base in the request; no schema |
| 16 | Edit inputs that the declared-column ratchet (#2748, `tests/edit-field-ratchet.test.php`) cannot see: posts the page script builds (association `additems[]`, and similar), modals whose action JS sets, inputs outside any form, `ServiceConfigurationPage` (has `edit()`, no `handleEditPost`), and mass edit (`tabFields(..., false)`). The test prints, per class, each form it leaves out because its action names another node or sub (none today). The count is a lower bound: it is the union over the states the test renders, and a branch no state reaches is not counted. Named inputs outside any form are listed per class and not counted: Host `level`, `softwarelevel` and the `inventory-*` fields (the level radios post to `sub=edit` through JS), and User `newtokenname`, `newtokenmode`, `newtokenexpires` and `newtokenscopes[]` | The client prefilter keys on the URL, so these reach the same 409 path, but they carry no `data-fog-field` and still resolve by hash match | Additive. Declare in the emitter where one exists; otherwise leave on the hash match | Per page; no schema |
| 17 | Host edit inputs that the page script posts and that sit outside any form (#2748 slice 2): the printer level radios `level` and the software level radios `softwarelevel`. Each carries `data-fog-field` (`printerLevel`, `softwareLevel`), so the client's page-wide search finds them. The ratchet cannot see them, and `tests/edit-field-host-db.test.php` posts each directly (`confirmlevelup=1&level=1`, `confirmlevel=1&softwarelevel=exclusive`) and asserts the one column written. A radio set shares one tag, so the client sees several matches and refuses a radio input in any case: the conflict dialog names the field and the form keeps its value | A 409 on these two columns does not move the radio | Additive. Needs a client rule for a radio set before the declaration can drive it | `fog.common.js`; no schema |
| 18 | The CI suite job has no database, so `tests/edit-field-host-db.test.php` (and every `*-db` test) skips there. It is the only proof that a host tag names the column its input writes, and it is run by hand: `FOG_TEST_DSN`, `FOG_TEST_USER` and `FOG_TEST_PASS` against a scratch MariaDB. The ratchet runs in CI and proves only that a declaration exists | A wrong tag (for example `kernel` and `kernelDevice` swapped) passes CI | Additive. A CI job with a database service would run it | `fog-workflows`; no schema |
| 19 | An update onto a unique key another row holds (for example `PUT` of a setting to an existing name) answers a bare 500 `server.internal`. `FOGController::save()` swallows the 1062 and returns `false`, which `Route::edit()` answers as 500. The create path is fixed in 1.7.2 (#2756); the update path is not | A client cannot tell a clash from a server fault | Additive: the same `DuplicateKey` answer for an UPDATE, as 409 `resource.duplicate`. Updates keep their path until that is decided | `FOGController::save()` update branch, `Route::edit()` |
| 20 | A plugin REST create that relied on the old upsert. #2756 makes `Route::create()` a plain INSERT for every class, plugin classes included. The plugins repo is not audited here; several plugin schemas were built around `ON DUPLICATE KEY UPDATE` | A plugin client that re-POSTed to refresh a row now gets 409 and must `PUT` | Audit each plugin's POST callers; a plugin that needs an upsert uses its own route | The plugins repo, outside this tree |
| 21 | `POST /host` with `macs` (`Host::addMAC`, an `insertBatch` upsert) and the primary `mac` write in `Host::save()` (`Host.php` ~415) re-point a MAC that another host owns. Fixed in 1.7.2 (#2763): a host create, edit or join with a MAC another host owns answers 409 `resource.duplicate` on both prefixes, approved by Tom on 2026-12-13 | A POST to one host could take a MAC from another host with no 409 | Changed who owns a MAC, so it needed a decision; made | `Host::addMAC`, `Host::save()` |
| 22 | `POST /snapin/createwithfile` replaces a file with the same basename before it answers 409, so the existing snapin's file stays replaced | A refused create still changes an existing snapin's file | Additive: check the unique keys before the upload, or upload to a temporary name | `Snapin::uploadAndCreate()` |
| 23 | The Ipxe `params` text, the Snapin `args` and `runWithArgs` text, and the Printer `uri` are returned in a 409 conflict entry (found in slice 3a; Ipxe and StorageNode are declared in 3b). A device URI can embed credentials, such as `ipp://user:pass@host`. The four keys do not match the redaction pattern, so the entry carries their values as plain text. No new disclosure: the same user can read the same text on the edit page | A command line or device URI that holds a secret shows in the 409 body and in the dialog | Additive. Add the four keys (Ipxe `params`, Snapin `args` and `runWithArgs`, Printer `uri`) to the redaction pattern, or mark them secret per model | `Redaction` (read by `FOGController::_editConflictEntry()`); no schema |
| 24 | The StorageNode edit page renders the stored FTP password and the node key in its HTML (the `pass` and `apikey` inputs hold the stored value). Found in slice 3a; Ipxe and StorageNode are declared in 3b; filed as #2765 | Anyone who can open the page, or read its source, sees both. A browser saves the page in its history | Additive. Render a placeholder and write only on change, as the user password form does | `StorageNodeManagement.php`; no schema |
| 25 | `pass`, `apikey` and the Ipxe menu password are excluded from edit conflict detection; a concurrent change is overwritten silently. To be fixed with #2765 (write only on change) | Two admins who change the same secret: the last save wins, with no 409 | Additive. Declare the secret once it writes only on change, so a 409 can name it without a value | `StorageNodeManagement.php`, `IpxeManagement.php`; no schema |
| 26 | Duplicate `operationId` `System_SearchAll` on `GET /unisearch` and `GET /unisearch/{item}` | A generated client cannot name two methods with one id | Additive doc fix. Found by the contract test and fixed in 1.7.2: the path form is `System_SearchPath` | `OpenAPI.php` only |
| 27 | `POST /unisearch/{item}` served and not in the OpenAPI document | A client generated from the document has no method for a served route | Additive doc fix. Found by the contract test and fixed in 1.7.2: `System_SearchPathPost`, no body | `OpenAPI.php` only |
| 28 | `HEAD /system/status` and `HEAD /system/info` served and not in the document | None for a client: HEAD is the `GET` without a body | None. Served, undocumented and allow-listed in `tests/openapi-contract-routes.test.php` | Test allow-list only |
| 29 | `POST /hostdirectory` cannot succeed: the router refuses `hostID` as server-owned and the model requires it | No REST create of a host directory row exists; the document marks `hostID` readOnly, which matches the router | Documented in 1.7.2 (the create text says so; 400 unversioned, 422 on v1). Open: the router and the model still contradict each other | `Route::$serverOwnedFields`, `HostDirectory::$databaseFieldsRequired` |
| 30 | `POST /task` always answers `validation.required` because `Task` requires `id` | A client that reads the generic create finds a route that never works | Documented in 1.7.2: create a task through `POST /{host,group}/{id}/task`. Open: the generic create is unchanged | `Items/Task.php` `$databaseFieldsRequired` |
| 31 | The v1 document listed `/agent/enrollments`, `/agent/tokens`, `/agent/token`, `/agent/token/{id}` and `/agent/enrollment/{id}/{action}`, which `/api/v1` answers 404 | A client generated from the v1 document gets five methods that never work | Fixed in 1.7.2 in the v1 document. The routes did not change; `/api/v1` never served them. 7 paths (8 operations) under `/agent/v1/` are still listed on v1 and refused; the contract test pins them | `OpenAPI.php` `_paths()`; `Route.php` agent guard |
| 32 | Unversioned timestamps were declared `format: date-time` but are `YYYY-MM-DD HH:MM:SS`, and a NULL is `null` or `''` | Every unversioned value failed the declared format | Fixed in the unversioned document: a `string` with a `pattern` and a description. The routes did not change | `OpenAPI.php` `_columnSchema()` |
| 33 | Unversioned `multicastsession` sends an Image with every field null for a session with no image, and `GET /system/userprefs` sends `[]` for no preferences | The document said a digit string, or an object | Documented in the unversioned document (an extra arm each). The routes did not change | `OpenAPI.php` `_getterShape()` and the userprefs path |
| 34 | v1 `GET /system/userprefs` and v1 `multicastsession` shapes (`{}` for no preferences, `''` for no image) | The v1 body must match its own document | Fixed in v1 code, found by the response walk (S3) | `Route.php` |
| 35 | The frozen routes send driver-dependent integer types: PHP 7.4 and PHP 8.3 return a different PHP type for the same integer column, and a zerofill column such as `task.pct` is padded text on one of them | A client sees `"0000000050"` or `50` for the same field, by server PHP version | v1 fixed: every integer column is a number (ADR 0050 section 9). Unversioned: documented as `oneOf` string or integer. The route is frozen, so reported, not changed | `V1Shape::value()`; `OpenAPI.php` `_columnSchema()` |
| 36 | `POST /imagetype` with a `type` that already exists overwrote that row | A create answers 201 and destroys the first row | Fixed in #2766 (#2756): a duplicate create answers 409 `resource.duplicate`. The contract walk still sends a new `type` | `ImageType` model, unique key on `type` |
| 37 | A create that repeated a unique key answered 500 on 20 classes (the association classes, `hostautologout`, `hostfactstate`, `hostspooler`, `hostusersession`, `nodefailure`, `powermanagement`, `snapintask`, `softwarestatus`) | A client could not tell a duplicate from a server fault | Fixed in #2766 (#2756): a duplicate create answers 409 `resource.duplicate`. The contract walk retries a 409 with a new value, and its 5xx allow-list (`CFW_5XX_ALLOWED`) is empty | `FOGController::save()` |
| 38 | `GET /{class}/ids` documented its items as `object` | The route sends integers, or strings or objects when `fields` is set | Fixed in the document on both prefixes: the item type is open (an integer, a string or an object) | `OpenAPI.php` `ValueList` |
| 39 | `POST /settings/cache/flush` and `/refresh` documented a `msg` body | The routes send `status` (and `count` for refresh) | Fixed in the document on both prefixes. The routes did not change | `OpenAPI.php` `_fixedPaths()` |
| 40 | `GET /{class}/names` on a class with no name field logs a PHP warning (`Undefined array key "name"`) and answers `{"data": []}` | A silent empty list for a class that has no names | Open, #2773, not changed: the unversioned route is frozen. The contract walk pins it (`CFW_LOG_ALLOWED`) | `Route::names()` |
| 41 | `GET /logfiles/{id}` was documented as an object. It sends the node's log file paths, or `""` for an offline node | A generated client fails on every answer | Fixed in the document on both prefixes (`oneOf`: array of strings, or string). The route did not change | `OpenAPI.php` `_fixedPaths()` |
| 42 | `?expand` on a to-many token adds `<token>_total` and `<token>_truncated`, which the schema did not name | A closed v1 object failed on a documented request | Fixed in the document on both prefixes: the counters are `readOnly` computed properties | `OpenAPI.php` `_getterShape()` |
| 43 | `POST /group/join` with a truthy `hosts` that is not an array (for example `"abc"`) throws a `TypeError` on PHP 8 that `catch (\Exception)` misses | The request answers 500 instead of a 400 | Open, not changed: the unversioned route is frozen, and this predates the contract tests | `Route::_joiningCreate()` |
| 44 | The API does not enforce HTTPS: a Bearer token, and from ADR 0054 a client secret at `oauth/token`, is accepted over plain HTTP | A credential can cross the network in clear text when a site serves the API over HTTP | Open, recorded by ADR 0054; same as Bearer today | `Route` (no scheme check) |
| 45 | The agent enrollment, `RegisterClient`, `Boot/Registration`, the CSV import and `addPendMAC` still move an MAC that another host owns, silently (gap 21 fixed only the REST host routes) | A host registered through the client protocol, `/agent/v1` or an import can take a MAC from another host with no refusal | Open and out of scope of #2763: `/agent/v1` and the client protocol are not the REST host routes, and a refusal there needs its own decision | `Agent/Enrollment.php`, `Client/RegisterClient.php`, `Boot/Registration.php`, `FOGPage::import`, `Host::addPendMAC` |

Items 1, 3 (fire points), 4, 7 and 9 can ship in 1.7.x without breaking
anyone. Items 2, 5, 6 and 8 need `/api/v1/` (while it has no consumers) or a v2.
