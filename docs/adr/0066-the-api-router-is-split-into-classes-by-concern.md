# The API router is split into classes by concern

## Status

accepted. Written 2026-12-21. Amended 2026-12-21: the read core and the
webhooks left `Route.php` (D4 and D5), and the services return data (D6).

## Context

`src/Router/Route.php` was one class of 20,529 lines when the split began. It
served both API prefixes (`/fog/...` and `/fog/api/v1/...`), held every
handler, and kept its request state in static properties. A second API
version (`/api/v2`) needs the service logic without the v1 HTTP shapes, and a
reader needs to find one concern without reading the whole file.

Three constraints shaped the split:

- **No behavior change.** The generated OpenAPI documents (unversioned and
  v1) stay byte-identical, and the route table keeps its entries and order.
- **Plugins and tests call `Route::x`.** A public entry point must keep
  working under its old name.
- **Some tests lift a method body and run it against a stub class** (for
  example `networkLeaseImport` and `imageVerify`).
  A lifted body that names another class bypasses the stub. Such a method
  cannot move, and code it calls through `self::` must keep resolving there.
  `listem`, `names`, `ids` and `_applySettingValueScope` were lifted too.
  Their tests call the service with a stub `ReadScope` now, so those moved
  (D4).

## Decision

**D1. One class per concern, flat in `src/Router/`.** FOG's PSR-4 layout is
one level deep (`src/<Bucket>/<Class>.php` is `FOG\<Bucket>\<Class>`), so
each concern is `FOG\Router\Route<Concern>`. Each is a `final class` that
extends `FOGBase` and has static members only.

| File | Lines | Concern |
|---|---|---|
| `Route.php` | 4,431 | Route table and dispatch; the handlers and forwarders (D2, D6) |
| `ReadScope.php` | 518 | The state of one read, passed to the read core (D4) |
| `RouteRead.php` | 4,186 | The read core: list, single read, getter, relations, counts |
| `RouteProblem.php` | 349 | A refusal or a failure a service throws (D6) |
| `RouteWebhooks.php` | 365 | The webhook handlers (D5) |
| `RouteAuth.php` | 1,342 | Credential parsing and the auth dispatch for each request |
| `RoutePrefixShim.php` | 545 | The unversioned-prefix shim and the v1 shapes |
| `RouteRequest.php` | 203 | Request body and query parsing |
| `RouteResponse.php` | 389 | Response headers, bodies, error shapes and status codes |
| `RouteFieldPolicy.php` | 708 | Sensitive and server-owned field policy |
| `RouteQuery.php` | 1,476 | Stateless query building: filters, sort, site scope SQL |
| `RouteListing.php` | 698 | Search, paging and counts |
| `RouteEntityWrite.php` | 2,748 | Create and edit, body validation, idempotency, If-Match |
| `RouteEntityDelete.php` | 1,417 | Single and mass delete, the cascade, the recycle bin |
| `RouteTasking.php` | 684 | Task start and cancel, and their host-id lookups |
| `RouteJoining.php` | 579 | Association create, update and remove |
| `RouteSystem.php` | 660 | Status, the OpenAPI document, settings cache, kernels, logs, bandwidth, plugin install |
| `RouteImages.php` | 717 | Image pins, integrity, generations, transfer grants |
| `RouteAgent.php` | 682 | Agent enrollment, polling, tokens and peer approval |
| `RoutePreferences.php` | 427 | User preferences and saved filters |
| `RouteImportExport.php` | 318 | SQL backup, fog-export JSON export, JSON or CSV import |

**D2. A forwarder keeps each original public entry point.** A moved method
that was public in the original `Route.php` leaves a forwarder of the same
signature in `Route`. A method that only forwards is tagged
`@route-split-forwarder`. One that also stores the output, catches a problem
or sends a header is a handler (D6) and has no tag. The route table still
names `[__CLASS__, 'x']`, so dispatch is unchanged. A method that was private
or protected gets no forwarder; its callers name the owner class. `Route`'s
own calls to a forwarded method stay `self::x`, so a lifted body still
resolves against its stub.

**D3. No public request state.** A static that steers scope, a guard or
field stripping does not become public. It moves as a private static with
the only class that uses it (`RouteEntityDelete::$_deleteDepth`, the
lockout guard's depth; `RouteSystem::$_sysClassNet`; the field-policy
caches), it is a private member of `ReadScope` (D4), or it sits behind a
read-only accessor: `RouteAuth::bearerTokenID()`, `requireApiCredential()`
and `basicAuthUser()`. A private method that another
class calls becomes public only when it reads, classifies or refuses. Each
such widening is named in its commit message. PHP visibility does not stop
an in-process plugin (Reflection, `Closure::bind`), so the bar is "no new
public state that steers a trust decision", not "no new public method".

**D4. The state of a read is a `ReadScope` object, passed in.** `listem`,
`indiv`, the getter and relation layer, the embed caches, `count`, `ids` and
`names` live in `RouteRead`. Each takes the scope as its first argument; a
helper that needs no read state does not. `getIds()`, `getList()`,
`getNames()` and `getItem()` stay in `Route` as in-process facades.
`ReadScope` holds what these shared as statics: the class whose
owner scope applies, the narrow-read flag, the internal-read depth, the emit
class, the nested-class map, the expansion state, the v1 shaping state and
the entity tag. The members that steer scope or field stripping are private
to it. `Route` holds the one scope of the request in a private static and
its facades pass it on. There is no public way to it, so D3 holds: a plugin
that could reach the scope could widen a read. A new API version makes its
own `ReadScope`.

**D5. The webhook print path takes the emit class as an argument.**
`RouteResponse::printer()` and `RouteFieldPolicy::stripSensitivePayload()`
take the class the secret strip reads. Null means the class the scope
recorded. The webhook handlers are in `RouteWebhooks`. One that prints a webhook row
names its class; delete, test and redeliver print no row and pass none. Their logic was in `FOG\Webhook\Endpoints` before the split.

**D6. A service returns data or throws; a handler prints.** A concern class
returns rows, an id or a small result array. It does not write
`Route::$data`, send a header or end the request. A refusal is a thrown
`RouteProblem`, which carries the status, the body with its problem code, the
extra headers and the scope a token lacks. `Route::x` is the handler for both
prefixes: it starts the idempotency record, calls the service, arms the v1
shape, sends `201`, `Location`, `ETag` and the cache headers, and prints.
`RouteResponse::sendProblem()` turns a problem into a response for every
handler. `Authorization::requireApiObjectScope()` sends its own, for callers
that are not services.
`RouteProblem` extends `\RuntimeException`, so a service with a broad `catch`
needs an arm for it first. The exceptions are `RouteAuth`, `RateLimit`,
`Idempotency` and `RouteWebhooks`, which are handler-side: they answer before
a service runs, or they are the handler. `RouteImportExport::export()`
streams the SQL backup, and an agent payload is streamed by its class.

## Consequences

- A second API version adds handlers that call the concern classes with their
  own `ReadScope` and catch `RouteProblem`. These parts it cannot reuse yet:
  - `RouteProblem` builds the unversioned error body. `Problem::build()`
    turns that into the v1 problem document. A new version maps the status,
    the code and the message in the same place.
  - `Problem::$strict` still selects v1 behavior inside some services (which
    keys are refused, which statuses are used). A new version sets it, or
    those reads become an argument.
  - A service that reads another class in process calls the `Route::getIds()`,
    `getList()`, `getItem()` and `getCount()` facades. They use the request's own scope and
    answer in the v1 or unversioned shape when they fail at the top level.
  - `RouteAuth`, `RateLimit` and `Idempotency` print their refusals, and the
    body and query readers use the request globals.
  - The v1 list shape (`V1Shape`, `RoutePrefixShim`) runs in the print path,
    from what the read armed on the scope.
- `Route::$data` is the output buffer of the handlers. The dispatcher prints
  it, and callers in the web UI read it with `Route::getData()`. No service
  writes it.
- A listener on `API_MASSDATA_MAPPING` or `API_INDIVDATA_MAPPING` gets its
  payload by reference, as before. One that wrote `Route::$data` in place of
  that reference has no effect now. No shipped plugin does.
- Stack traces and phpstan baseline paths now name `Route<Concern>` files.
  Log labels keep their old text (`Route::_applySiteScope: ...`,
  `Route::_buildSql: ...`, `Route::ids: ...` and `_sendCaught`), because they are log output that operators may
  search for.
- A test that reads router source uses `tests/lib/route-source.php`
  (`fogRouteSource()`, `fogRouteFileOf()`, `fogRouteClassOf()`), which reads
  every `Route*.php` file.
- A new `src/Router` class needs its classmap lines and its
  `bin/psr4-scan.php` row, as any new `src/` class does.

## Alternatives considered

- **Sub-namespace `FOG\Router\Api\...`.** Rejected: the one-level PSR-4 layout
  and the test shim's namespace-local `filter_input()` both require
  `FOG\Router`.
- **Instance classes with an injected context now.** Rejected for this step:
  it changes every call site and every test that calls `Route::x`, so it is
  not a pure refactor. D4's `ReadScope` is the injected part.
- **Move the read core with its statics.** Rejected: it widens about ten
  statics that steer scope (D3). It moved after the statics became
  `ReadScope` members.
- **Return a result object with a status from each service.** Rejected for
  D6: every caller must then check it, and a forgotten check turns a refusal
  into a success. A thrown problem cannot be ignored, and
  `PDODB::transaction()` already rolls back on one.
