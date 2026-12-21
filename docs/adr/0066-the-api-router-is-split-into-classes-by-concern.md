# The API router is split into classes by concern

## Status

accepted. Written 2026-12-21.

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
  example `listem`, `names`, `ids`, `networkLeaseImport`,
  `_applySettingValueScope` and `imageVerify`). A lifted body that names
  another class bypasses the stub. Such a method cannot move, and code it
  calls through `self::` must keep resolving there.

## Decision

**D1. One class per concern, flat in `src/Router/`.** FOG's PSR-4 layout is
one level deep (`src/<Bucket>/<Class>.php` is `FOG\<Bucket>\<Class>`), so
each concern is `FOG\Router\Route<Concern>`. Each is a `final class` that
extends `FOGBase` and has static members only.

| File | Lines | Concern |
|---|---|---|
| `Route.php` | 8,755 | Route table and dispatch; the read core (D4); webhooks (D5); forwarders (D2) |
| `RouteAuth.php` | 1,342 | Credential parsing and the auth dispatch for each request |
| `RoutePrefixShim.php` | 536 | The unversioned-prefix shim and the v1 shapes |
| `RouteRequest.php` | 204 | Request body and query parsing |
| `RouteResponse.php` | 524 | Response headers, bodies, error shapes and status codes |
| `RouteFieldPolicy.php` | 699 | Sensitive and server-owned field policy |
| `RouteQuery.php` | 1,478 | Stateless query building: filters, sort, site scope SQL |
| `RouteListing.php` | 707 | Search, paging and counts |
| `RouteEntityWrite.php` | 2,768 | Create and edit, body validation, idempotency, If-Match |
| `RouteEntityDelete.php` | 1,247 | Single and mass delete, the cascade, the recycle bin |
| `RouteTasking.php` | 701 | Task start and cancel, and their host-id lookups |
| `RouteJoining.php` | 587 | Association create, update and remove |
| `RouteSystem.php` | 661 | Status, the OpenAPI document, settings cache, kernels, logs, bandwidth, plugin install |
| `RouteImages.php` | 757 | Image pins, integrity, generations, transfer grants |
| `RouteAgent.php` | 711 | Agent enrollment, polling, tokens and peer approval |
| `RoutePreferences.php` | 471 | User preferences and saved filters |
| `RouteImportExport.php` | 329 | SQL backup, fog-export JSON export, JSON or CSV import |

**D2. A forwarder keeps each original public entry point.** A moved method
that was public in the original `Route.php` leaves a forwarder of the same
signature in `Route`, tagged `@route-split-forwarder`. The route table still
names `[__CLASS__, 'x']`, so dispatch is unchanged. A method that was private
or protected gets no forwarder; its callers name the owner class. `Route`'s
own calls to a forwarded method stay `self::x`, so a lifted body still
resolves against its stub.

**D3. No public request state.** A static that steers scope, a guard or
field stripping does not become public. It moves as a private static with
the only class that uses it (`RouteEntityDelete::$_deleteDepth`, the
lockout guard's depth; `RouteSystem::$_sysClassNet`; the field-policy
caches), or it stays in `Route` behind a read-only accessor:
`Route::emitClass()`, `Route::nestedClassMap()`,
`Route::currentGetterDepth()`, and `RouteAuth::bearerTokenID()`,
`requireApiCredential()` and `basicAuthUser()`. A private method that another
class calls becomes public only when it reads, classifies or refuses. Each
such widening is named in its commit message. PHP visibility does not stop
an in-process plugin (Reflection, `Closure::bind`), so the bar is "no new
public state that steers a trust decision", not "no new public method".

**D4. The read core stays in `Route`.** `listem`, `indiv`, the getter and
relation layer, the embed caches, `count`, `getIds`, `getNames`, and the
read-scope state machine (`captureOwnerScopeRead`, `_beginNarrowRead`,
`_narrowRelatedIDs`, `$_ownerScopeClass`, `$_narrowRead`,
`$_internalReadDepth` and their siblings) share request state. Splitting
them would make that state public, against D3. Several tests also lift
`listem`, `names` and `ids`.

**D5. Webhooks stay in `Route`.** Their print helpers write
`$emitClassname`, which steers field stripping. Moving them would make that
state writable from outside `Route`.

## Consequences

- A second API version adds handlers that call the concern classes. The
  concern classes still write `Route::$data` and print through
  `RouteResponse`, so the HTTP shape is not yet fully out of the services.
  The next steps toward thin handlers:
  - An explicit `ReadScope` context object for the read core (D4), passed
    in rather than held in statics. That frees `listem` and `indiv` to move.
  - Services that return data instead of writing `Route::$data` and
    printing; the handler layer (v1 or v2) then shapes the response.
  - A webhook print path that takes the emit class as an argument (D5).
- Stack traces and phpstan baseline paths now name `Route<Concern>` files.
  Two log labels keep their old text (`Route::_applySiteScope: ...` and
  `Route::_buildSql: ...`), because they are log output that operators may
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
  not a pure refactor. D4's `ReadScope` is the first place to do it.
- **Move everything, including the read core.** Rejected: it widens about ten
  statics that steer scope (D3).
