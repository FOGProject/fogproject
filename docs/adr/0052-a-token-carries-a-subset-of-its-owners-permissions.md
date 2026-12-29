# A token carries a subset of its owner's permissions

## Status

accepted, 2026-12-12 (proposed 2026-12-10)

Accepted as written, for 1.7.2. The 1.x build carries every part tagged
`1.x-additive`: D1 scopes, D2 the NULL grandfather, D3 the read-only
shorthand, D4 the optional expiry `atExpires` with the
`FOG_API_TOKEN_MAX_DAYS` setting, D6 and D7. D8 shipped in 1.7.1. D9 is
documentation. The parts tagged `2.0` stay deferred. D4 is amended for
the expired-token response (see D4).

## Context

A Bearer token (ADR 0027) acts with the full permissions of its owner. The
`apiTokens` table has no scope, read-only or expiry column. The schema comment
says "Every token acts with this user's roles" (`commons/schema.php:7567-7597`).
A CI job that only reads hosts must hold a token that can also delete them.
The API review of 2026-12-10 (`docs/reviews/api-review-2026-12-10.md`,
sections 7 and 10) records this and one related gap: the OpenAPI document is
public.

Facts in the code today:

- `APIToken::resolve()` loads the owner and returns the `User`. It refuses a
  disabled token and a deleted owner. It then calls `touch()`
  (`src/Items/APIToken.php`, `resolve()`).
- `touch()` writes `atLastUsed` at most once per 300 s (`LAST_USED_TTL`,
  `APIToken.php:55`). Last-used tracking therefore exists. This ADR adds none.
- `_testBearer()` binds the owner as `Route::$FOGUser`
  (`src/Router/Route.php`, `_testBearer`). Nothing else about the token
  reaches the authorization layer.
- Every API permission check ends in `Authorization::can()`
  (`src/Auth/Authorization.php:1144`). It reads
  `Authorization::getPermissions($userID)`, the union of the owner's role
  grants. A grant has the form `<node>.<action>`, `<node>.*` or `*`.
- `requireApiPermission()` (`Authorization.php`, ~1995) calls `can()`.
  `resolveApiPermission()` (`Authorization.php:1869`) maps a route to its
  string. `OpenAPI::_permission()` (`src/Router/OpenAPI.php:2065`) emits the
  same string as `x-fog-permission` (`OpenAPI.php:1916`).
- The action words for the generic routes are `view`, `create`, `edit`,
  `delete` and `task` (`Authorization::API_ROUTE_ACTIONS`). The word for
  a read is `view`, not `read`. A plugin node adds its own words.
- `resolve()` does not read `uAllowAPI`. ADR 0027 chose this on purpose, so a
  token has its own enabled flag.
- The OIDC plugin is a browser sign-in only. It creates accounts and sets
  `uAllowAPI`. It does not issue tokens. An account that OIDC created can hold
  a Bearer token, because `resolve()` ignores `uAllowAPI`.
- The site boundary (`SiteScope`, ADR 0006, ADR 0019) is a property of the
  request's acting user. It lives in the query.
- `system/openapi` and `swagger.json` are in `$unauthexact`
  (`Route.php`, ~1169-1187). `API_VALID_CLASSES` runs before dispatch, so the
  document lists every installed plugin class. Only `FOG_API_ENABLED` gates it.
  (State on 2026-12-10. D8, amended 2026-12-11, moved both behind a login.)

## Decision

**A token may narrow its owner. A token may never widen its owner.**

Each decision below carries a tag. `1.x-additive` means the 1.6 line can ship
it with no behavior change for an existing token. `2.0` means it waits for the
Node.js rewrite.

### D1. Scopes are a subset in the `x-fog-permission` vocabulary (1.x-additive)

- A scope is a permission string in the grammar `can()` already reads:
  `host.view`, `host.*`, `image.edit`. The strings are the ones the OpenAPI
  document prints in `x-fog-permission`. One vocabulary serves roles, tokens and
  the published spec.
- The scope list is stored on the token as a JSON array of strings in a new
  column `atScopes` (`TEXT NULL`).
- The global `*` is a valid scope. It means "no narrowing".
- A scope must name a node and action that the permission registry declares.
  The create path rejects any other string. An unknown scope never fails open.
- **Effective permission = owner's role permissions ∩ token scopes.**
  Authorization evaluates it on every request. It does not copy the owner's
  permissions into the token at issue time. A role change therefore narrows
  every existing token at once. A role change that widens the owner never
  widens a token, because the token lists what it allows.
- The create path refuses a scope the owner does not hold at that moment. This
  is a usability check. The intersection at request time is the security
  control.

How it is enforced (design only):

- `_testBearer()` keeps the resolved token row, not only the owner. It stores
  the scope list in a request-scoped holder next to `Route::$FOGUser`.
- `Authorization::can()` and `getPermissions()` consult the holder. When a
  token scope list is set for the acting user, a permission passes only if the
  owner holds it and a scope covers it. A scope covers `host.view` if it is
  `*`, `host.*` or `host.view`.
- One change in `can()` covers the route gate and every inline `can()` and
  `assertCan()` check. The router is not the only caller, so the filter lives
  in `Authorization` and not in `Route`.
- A route whose permission is `null` ("authenticated is enough", for example
  `whoami` and `userprefs`) stays reachable by every token. The route cannot
  address any object other than the caller's.
- A token never holds `apitoken.create` unless the scope list names it. A scoped
  token cannot mint a token with a wider scope. The create path applies the
  subset check against the calling token's own scopes, not only the owner's.

### D2. Existing tokens are grandfathered as full-scope (1.x-additive)

`atScopes IS NULL` means unrestricted. The upgrade adds the column with
`DEFAULT NULL` and touches no row. Every existing token keeps working with the
owner's full permissions.

| Option | For | Against |
|---|---|---|
| Grandfather: NULL = full scope (chosen) | No integration breaks on upgrade. No admin action. Matches ADR 0027's "no migration" stance. | Old tokens stay broad until an admin narrows or replaces them. |
| Force re-issue | Every token gets a reviewed scope. | Breaks every integration on the upgrade. Admins have no list of which scopes each integration needs. FOG ships updates through `updatefog.sh` with no hook for the admin to act first. |
| Migrate to an explicit `["*"]` | The stored value is explicit. | Same behavior as NULL, plus a data migration, plus a second spelling of "unrestricted". |

The decision follows your leaning. NULL carries one more property: an old
token that the admin edits gets an explicit list, and the UI shows NULL as
"Full access (all of the owner's permissions)". The token list also marks it
with a visible flag, so an admin can find every unrestricted token.
Reversal is easy: clear the column and the token is unrestricted again.

### D3. Read-only is a shorthand, not a second mechanism (1.x-additive)

- The create form and the create API accept `readonly: true`. The server
  expands it to one `<node>.view` scope for every node the registry declares
  with a `view` action. The result is stored as an ordinary scope list.
- The expansion happens once, at create time. A plugin installed later adds a
  node that the stored list does not name. The read-only token cannot read it.
  This fails closed.
- No `atReadOnly` column exists. One enforcement path (D1) serves both shapes.
- `*.view` is not a grant syntax. The vocabulary has no wildcard on the action
  side, because a `*.view` string would give a future plugin action named
  `view` meaning that no role author chose.
- **Amended 2026-12-12 (build).** The expansion names only the `<node>.view`
  scopes that the owner holds. A literal "every node" list would contradict
  D1: the create path refuses a scope the owner lacks. So a read-only token
  for any owner without `*` would always be refused. The 1.x build has no
  create API: tokens are issued only from the web UI
  (`FOGConfigurationPage::issueAPITokenForPost()` and the user API tab).
  Every rule in D1, D3 and D4 is applied in `APIToken::generate()`, the one
  function both forms call. A future REST create route inherits it.
- **Amended 2026-12-12 (#2737).** When an administrator issues a token for
  another user, every scope must also be held by the issuer. A full-access
  token (NULL scopes) for another user needs the owner's permissions to nest
  inside the issuer's, the same rule as impersonation (ADR 0033). Before this,
  a holder of `apitoken.create` could issue a full token for a `*` account.

### D4. Expiry is a nullable timestamp (1.x-additive)

- New column `atExpires DATETIME NULL DEFAULT NULL`. NULL means no expiry. This
  keeps every existing token valid.
- `resolve()` refuses a token whose `atExpires` is in the past. It records the
  refusal through the existing `TOKEN_REJECTED` audit type.
- The write path puts a real datetime or NULL in the column, never `''`. This
  avoids the `0000-00-00` defect class that the schema comment on `atLastUsed`
  records.
- A new setting `FOG_API_TOKEN_MAX_DAYS` (default 0 = no limit) lets an admin
  cap the lifetime of new tokens. It never changes an existing token. The
  default install behaves as today. (Build, 2026-12-12: with a cap set, a new
  token with no expiry gets now plus the cap. A requested expiry past the cap
  is refused. The web form takes a date and stores 23:59:59 of that day in
  the viewer's display zone, the same zone the token list shows it in. On the
  last day the cap allows, the form stores now plus the cap instead, so the
  picker's last day is accepted.)
- ~~The refusal response is the same 401 as any other bad token. The response
  does not say "expired". An expiry message would tell a caller that the token
  was once valid, which is an oracle (see the comment in `_testBearer()`).~~
- **Amended 2026-12-12 (maintainer).** An expired token answers 401 with the
  problem code `auth.token_expired` and the header
  `WWW-Authenticate: Bearer error="invalid_token", error_description="The access token expired"`
  (RFC 6750 section 3). A disabled token and an unknown token keep
  `auth.token_invalid`, unchanged. The overrule covers expiry only.
- Why: expiry is a planned event that the integrator must act on. RFC 6750
  names this response, and a generated OAuth-aware client recognizes it. The
  oracle is narrow: the caller already holds the token, and an expired token
  grants nothing. A disabled or unknown token still says nothing about its
  history.

### D5. Last-used tracking stays as it is (1.x-additive, no change)

`atLastUsed` and the 300 s `touch()` interval already exist. This ADR adds no
column. The token list shows `atLastUsed` beside the scope summary so an admin
can narrow or delete a token that nothing uses. Resolution of five minutes
stays enough for the question "was this used this month".

### D6. OIDC accounts and tokens (1.x-additive)

- The OIDC plugin needs no code change. It never issues or reads a token.
- A token owned by an OIDC-sourced account follows the same rule as any
  token: owner permissions ∩ scopes. OIDC group-to-role mapping (ADR 0007)
  changes the owner's permissions on each sign-in. The token follows, because
  the intersection runs on every request.
- Gap: an account that the IdP disables or removes keeps working through its
  Bearer token. FOG learns of the removal only at the next browser sign-in or
  sync. A scope does not close this gap. `resolve()` ignores `uAllowAPI` by
  design (ADR 0027). Provisional decision: leave `resolve()` as it is. Offboarding
  must disable or delete the account, and the user delete path must destroy
  the tokens (ADR 0027). The ADR names the gap so the plugin docs can say it.
- A plugin that registers a permission node gets scope support for free. The
  node enters the registry through `PERMISSION_REGISTRY_DATA`, and the scope
  validator reads the registry. An unregistered plugin class resolves to
  `unmapped.<class>`, which no scope can name (`resolveApiPermission()`).
  A token never reaches an unmapped route, even with scope `*`, unless the
  owner holds `*`.

### D7. Scopes never widen the site boundary (1.x-additive)

- The site boundary comes from the acting user. A token's acting user is its
  owner, so the owner's site membership applies to every token request. Scopes
  do not touch it.
- A scope has no site field. A token cannot name a site the owner is not in.
- The scope intersection runs first, as a verb check. `SiteScope` then runs
  inside the query as before (ADR 0019). A scope narrows the verbs and a site
  narrows the objects. Neither widens the other.
- `Authorization::isUnrestricted()` treats a holder of `*` as unrestricted by
  site. A token with a narrower scope list must not inherit this. The holder
  that carries the scope list also makes `isUnrestricted()` answer false for
  any token whose scope list is not `*`. This is the one place a scope
  change reaches the site code. It is a trust-check hunk, flagged below.
- 2.0: a token may carry its own site subset, a strict subset of the owner's
  sites. It stays out of 1.x because `SiteScope` answers "which sites does
  this user hold" with a per-request cache keyed by user id. A per-token answer
  needs a second key.

### D8. `system/openapi` and `swagger.json`: require a login (amended 2026-12-11)

Decision (maintainer, 2026-12-11): both paths require a login, with no
setting. Any signed-in caller may read them. They left `$unauthexact` and
stay on the router's normal auth path. This replaces the earlier
recommendation below (a setting, default open), which this ADR proposed on
2026-12-10.

| Option | For | Against |
|---|---|---|
| Keep open, no setting | No change. Generators fetch anonymously. | Lists every plugin class, every route, the build and the server address to anyone who reaches the server. No way to close it. |
| Authenticate always (chosen) | Closes the inventory leak on every install, the default included. An integrator already holds a token. | A tool that fetched the spec with no credentials must now send the token headers. The fog-docs API reference and the release notes say so. |
| Setting, default open (proposed 2026-12-10, not taken) | No upgrade change. | The default install still discloses the inventory, and few admins would find the setting. |

The details below describe the setting that was not built. They are kept
for the record.

Details:

- The Swagger UI page in the FOG web UI loads the document with a session
  cookie. A closed document still serves it, because `$sessionAuthed` is true
  (`Route.php`, ~1213). The setting never breaks the built-in page.
- A scoped token that wants the document needs no scope. The document carries no
  object data. When the setting is `0`, any valid credential may fetch it.
- Plugin class disclosure: the open document names every installed plugin
  class and route. That tells an anonymous caller which plugins run. This is the
  cost of the default. The setting is the mitigation. The default stays open
  because 1.6 shipped it open and external generators depend on it.
- The response for a closed document is the same 401 as any other route.
- Provisional: ship the setting in 1.x. In 2.0 the default flips to closed,
  and an admin who wants it open sets `1`.

### D9. The legacy credentials stay full-scope, and the gap is named (1.x-additive for the doc; 2.0 for any change)

A scope limits only a Bearer token. Every other way in carries the owner's
full permissions. The table lists each path that skips the token check.

| Path | Where | What it does today | Gap | Provisional decision |
|---|---|---|---|---|
| `fog-api-token` + `fog-user-token` headers | `Route::_testToken()`, `_testAuth()` | Binds the owner with full permissions. Needs `users.uAllowAPI`. | A holder of the plaintext `uAPIToken` has the owner's full access. No scope applies. | Leave as is in 1.x (ADR 0027 keeps it untouched). Document that scopes apply only to Bearer tokens. Deprecate in 2.0. |
| HTTP basic auth | `_testAuth()` | Password check, then `uAllowAPI`. Needs the server-wide token. | A password is an unscoped, full credential. | Leave as is in 1.x. Remove in 2.0 for API use. |
| Session cookie | `Route::$sessionAuthed`, ~1213 | Browser session. CSRF applies to changes. | A scope never applies. A session is a person, not an integration. | Leave as is. This is correct: a token scope narrows a machine credential. |
| Unauthenticated routes | `$unauthexact`, `$unauthprefixes` | `system/status`, `system/info`, `bandwidth`, `agent/v1/enroll`, public plugin routes. `system/openapi` and `swagger.json` were here until D8 (amended 2026-12-11) moved them behind a login. | They need no token, so a scope never applies. | They stay open for the reason their comments give. |
| fog-agent client certificate | `Route::_agentPrincipal()` | A bound host. No user. | Outside the token model. | Out of scope. A scope never applies. |
| Impersonation (ADR 0033) | `_assertImpersonationPermits()` | A second identity inside a span. | A scoped token may start a span only if it holds the permission that starts one. | The scope check runs in `can()`, so it already applies. Confirm in the build with a test. |

Plain statement of the consequence: **a scoped token narrows only that
token.** The owner's `uAPIToken`, the owner's password and the owner's session
stay full. An attacker who steals the owner's basic-auth password ignores every
scope. The control helps when the leaked secret is a Bearer token, which is the
case that shows up in a CI log or a pasted config.

### D10. Agent credential routes need an explicit `agent.*` scope on a scoped token (amended 2026-12-14, 1.x-additive)

A scoped or client token can mint an agent enrollment token, decide an
enrollment, or revoke an agent credential only when its scope list names the
action. The scopes are `agent.enroll`, `agent.approve` and `agent.revoke`, and
`agent.*` covers all three. A scope of `*` or `host.*` does not satisfy this
rule, and `host.*` no longer implies it.

| Route | Route name | Permission, unchanged | Also needs on a scoped token |
|---|---|---|---|
| `POST /agent/token` | `agenttokenmint` | `host.create` | `agent.enroll` |
| `POST /agent/enrollment/{id}/approve` and `deny` | `agentenrollmentdecide` | `host.edit` | `agent.approve` |
| `DELETE /agent/token/{id}` | `agenttokenrevoke` | `host.delete` | `agent.revoke` |
| `POST /host/{id}/seat/remove` | `agentseatremove` | `host.edit` | `agent.revoke` |

- The route permission check is unchanged. A session, basic auth, the
  `fog-api-token` and `fog-user-token` headers, and a Bearer token with no
  scope list behave as before.
- The second test runs after the first passes, and only for a bound token with
  a scope list. The owner must hold the scope too (`Authorization::covers()` of
  the narrowed owner permissions), so a token never exceeds its owner.
- A miss answers 403 `auth.forbidden` and writes a denied audit row that names
  the missing scope.
- `agent` is a registry node, so a role can hold `agent.*`. In a role it only
  allows putting the scope on a token. It changes no session check.
- A client token always has a scope list: `OAuthClient::create` refuses an
  empty one. So a client token never takes the no-scope-list pass.
- Schema step 567 seeds only the roles that exist at upgrade. A role created
  later needs `agent.*` ticked before its users can put those scopes on a token.
- Schema step 567 gives `agent.enroll` to each role that holds `host.create` or
  `host.*`, `agent.approve` to each that holds `host.edit` or `host.*`, and
  `agent.revoke` to each that holds `host.delete`, `host.edit` or `host.*`. A role
  with `*` needs nothing.
- The OpenAPI operations carry `x-fog-token-scope`.
- Token scopes and OAuth clients are unreleased (1.7.2), so no released
  install loses access.
- Out of scope: the read routes (`host.view`), the boot PIN routes, the webhook
  routes and the `/agent/v1` device routes.

### Trust-check hunks this design adds

These hunks are inside functions that return a trust or permission decision.
Each one narrows access. None grants new access.

- `Authorization::can()` and `getPermissions()`: a permission now needs a
  covering scope when the request came from a scoped token. Before, the owner's
  grant alone was enough.
- `Authorization::isUnrestricted()`: returns false for a scoped token, even when
  the owner holds `*`. Before, `*` always meant unrestricted.
- `APIToken::resolve()`: refuses an expired token. Before, no token expired.
- The token create path: refuses a scope the owner or the calling token does
  not hold.
- `Authorization::requireApiPermission()` (D10, amended 2026-12-14): on the four
  agent credential routes, a bound scoped token must also name `agent.enroll`,
  `agent.approve` or `agent.revoke` (or `agent.*`) and its owner must hold it.
  Before, `host.create`, `host.edit` or `host.delete` was enough. It narrows
  access only.

## Consequences

**Schema change, 1.x.** Two nullable columns on `apiTokens`: `atScopes TEXT NULL`
and `atExpires DATETIME NULL`. D8 needs no settings row (amended 2026-12-11).
One optional settings row, `FOG_API_TOKEN_MAX_DAYS`. Both columns default to
NULL, so every row that exists keeps its behavior. The schema step must be
guarded like the neighboring steps, because `working-1.6` and `dev-branch`
numbered the same migration differently.

**Silent failure, named.** The scope list takes effect only when the code that
binds the token carries it into `Authorization`. If `_testBearer()` fails to
set the holder, the token acts with the owner's full permissions and no error
appears. The test that catches it drives a real Bearer request with a
`host.view` token and expects a 403 on `DELETE /host/{id}`. A default install
sets no scope on any token, so a default install behaves as today.

**Old-version case.** A 1.6 server that lacks the column ignores the feature. A
FogApi or script that sends `scopes` on a server without the feature gets a
token with full permissions, not an error, unless the create endpoint rejects
unknown fields. The create path must reject an unknown field so a client does
not believe it holds a narrow token. A client library must read back the
created token's scopes and compare.

**Cost per request.** The intersection runs on the cached permission list.
It adds no query.

**What a role change does.** The owner loses `host.edit`: every token loses it
on the next request. The owner gains `image.edit`: no token gains it.

**Two token systems remain** until 2.0 (ADR 0027). Scopes make the new one
the better one, which is the intended pressure.

**Downstream.** FogApi (`darksidemilk/FogApi`) keeps its own copy of the class
list and has no token-creation helper. A scope field on the token API adds a
parameter it may want. List this in the PR body.

### Part tags

| Part | Tag | Schema change |
|---|---|---|
| D1 scopes and intersection | 1.x-additive | `atScopes` |
| D2 grandfather NULL | 1.x-additive | none (default NULL) |
| D3 read-only shorthand | 1.x-additive | none (uses `atScopes`) |
| D4 expiry | 1.x-additive | `atExpires`, optional `FOG_API_TOKEN_MAX_DAYS` row |
| D5 last-used | exists | none |
| D6 OIDC | 1.x-additive | none; docs only |
| D7 site boundary | 1.x-additive (no per-token site); 2.0 (per-token site subset) | none in 1.x |
| D8 OpenAPI visibility | 1.x, shipped 2026-12-11: login required, no setting | none |
| D9 legacy credentials | 1.x documents; 2.0 retires | none |
| D10 agent credential scopes | 1.x, amended 2026-12-14: explicit `agent.*` scope on a scoped token | Schema step 567 seeds roles |

### Amendment, 2026-12-22: a token issued for another user

A token with no scope list follows its owner, so it also gains what the owner
gains later. When the issuer is not the owner and does not hold `*`, the token
now stores the issuer's own permissions at issue time as its scope list. A
permission that is not a valid scope is left out. A token that a user issues
for themselves, and one that a user with full access issues, still store NULL.

The list holds only what the issuer's roles grant. The `agent.*` scopes are
explicit (D10), so such a token does not hold them unless a role of the issuer
names them.

## Alternatives rejected

| Alternative | Why not |
|---|---|
| Copy the owner's permissions into the token at issue time. | A role change would not narrow the token. A removed grant would live on in the token. |
| A separate role object for tokens. | A second permission model. ADR 0027 rejected an ownerless token for the same reason. |
| Per-route allow list on the token. | Duplicates the registry vocabulary. A new route needs a new entry in two places. |
| A `*.view` wildcard on the action side. | Gives a future plugin action called `view` a meaning no role author chose. |
| `atReadOnly` flag beside scopes. | Two enforcement paths for one idea. |
| Force every token to re-issue on upgrade. | Breaks every integration. See D2. |
| Make `resolve()` honor `uAllowAPI`. | Reverses ADR 0027 and breaks tokens for accounts whose `uAllowAPI` is off today. Needs its own decision. |
| Authenticate the OpenAPI document with no setting. | Rejected on 2026-12-10, then chosen on 2026-12-11. See D8. |
| OAuth 2.0 scopes through an IdP. | ADR 0027 rejected FOG as an authorization server. Revisit with a 2.0 resource-server design. Still rejected: ADR 0054 (2026-12-14) issues tokens with these scopes, not an IdP's. |
| Scope filter in `Route` only. | Misses the inline `can()` and `assertCan()` checks in handlers. |

## Open questions

| Question | Provisional call |
|---|---|
| Does the 1.x token-create API reject unknown fields, so a `scopes` field sent to an older server fails loudly? | Yes on the new server. An older server cannot be fixed. Document that a client reads back the created token's scopes. |
| Should the owner's `uAPIToken` and basic auth accept scopes too? | No. A user has one `uAPIToken` and no label to attach a scope list to. Retire both for API use in 2.0. |
| Should a scoped token be able to issue a new token at all? | Only with an explicit `apitoken.create` scope, and never wider than itself. |
| Should `FOG_API_OPENAPI_PUBLIC` default to closed in 1.x? | Superseded: D8 (amended 2026-12-11) requires a login with no setting. |
| Does a token expiry need an admin-set maximum in the first release? | Ship the setting with default 0 (no limit). It changes nothing until an admin sets it. |
| Should a per-token site subset ship in 1.x? | No. 2.0, after `SiteScope` carries a second cache key. |
| Should an IdP-disabled OIDC account's tokens stop working at once? | Not in this ADR. Name the gap in the plugin docs. Revisit with a periodic account re-check in 2.0. |
| What does a token with an empty scope list `[]` mean? | No access at all (not full). The create path rejects `[]`. A stored `[]` denies every permissioned route. NULL is the only spelling of "unrestricted". |
