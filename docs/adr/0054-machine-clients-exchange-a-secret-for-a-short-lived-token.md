# Machine clients exchange a secret for a short-lived token

## Status

accepted, 2026-12-14, on the maintainer's approval of 2026-12-12

The maintainer approved a new credential path for this phase on 2026-12-12:

> Phase 6: still write the ADR first, but this message is Tom's approval of a new
> credential path ... Build it after the ADR merges unless the ADR finds a security
> reason not to. Reuse Phase 1 scopes and expiry; clients bind to an API-only user;
> short-lived tokens only; client secrets hashed; revocation via the UI.

This ADR records how. The approval covers the OAuth 2.0 client credentials grant
only. It does not cover consent, refresh tokens, authorization codes or
third-party delegation.

## Supersedes and amends

- **ADR 0027** (proposed) rejected "Full OAuth 2.0, FOG as authorization server" as
  disproportionate: token issuance, refresh, client registration and consent.
  This ADR builds a narrow part of that: client registration and token issuance
  for the client credentials grant, with no refresh and no consent. The
  delegation problems that 0027 says are not FOG's stay out of scope. 0027's
  "Alternatives rejected" row is amended in the same PR to point here.
- **ADR 0052** (accepted) rejected "OAuth 2.0 scopes through an IdP". That stays
  rejected: this ADR uses 0052's own scopes, not an IdP's. Its row is amended in
  the same PR to say so.
- **ADR 0049** (accepted) and **ADR 0050 §3** say every v1 error is
  `application/problem+json`. The token endpoint is the one exception (D1). Both
  are amended in the same PR to name it.

## Context

Since ADR 0052, a Bearer token (`apiTokens`) carries a scope list and an optional
expiry. A person mints it in the UI only (ADR 0052 D3; `apitoken` is kept off
REST on purpose, `Authorization.php` ~914 and ~1068). The integration then holds
that token for as long as it lives, often with no expiry.

What the code provides today, checked on `dev-branch`:

- `APIToken::hashToken()` is SHA-256 (`APIToken.php:179`). `APIToken::lookup()`
  refuses a disabled row, a row whose owner is missing, and an expired row
  (`APIToken.php:713-760`). It does not read `uAllowAPI` or `uAPIOnly`.
- `Route::_testBearer()` binds the owner as the acting user and narrows the
  owner's permissions with `TokenScope::bind()` (`Route.php:4857-4874`).
- `User::isAPIOnly()` (`User.php:252`, column `uAPIOnly`) marks an account that
  cannot sign in to the UI.
- `APIToken::_checkScopes()` (`APIToken.php:476`, private) refuses a scope that the
  owner, or the issuer, does not hold.
- `FOG\Router\RateLimit` has a failed-credential bucket. It applies only to
  authenticated routes: an unauthenticated route calls `countAnonymous()` alone
  (`Route.php:1727-1733`), and `refuseBlockedSource()` does not run.

## Verdict: does it add enough over Phase 1 tokens?

Yes, for a narrow and real gain, stated with its limit.

- **The gain.**
  - The long-lived value (the client secret) cannot call the API. It must go
    through one endpoint that is rate limited and audited.
  - The value that travels in every request, and so lands in proxy logs, debug
    output and process lists, expires within an hour.
  - Every standard OAuth 2.0 client library works: Postman, Insomnia, Python
    `authlib`, .NET `IdentityModel` and API gateways. None of them can call a
    FOG-specific mint route.
- **The limit.** A leaked client secret is as bad as a leaked long-lived token:
  the attacker mints tokens until the client is revoked. OAuth does not defend
  against a leak of the config file that holds the secret.
- **The cost.**
  - one table, one column, one setting;
  - one UI card and four permission nodes;
  - one unauthenticated endpoint on every install;
  - one change to `APIToken::lookup()`.

## Decision

### D1. One endpoint: `POST /fog/api/v1/oauth/token`, the client credentials grant only

- RFC 6749 §4.4 and §5 govern the endpoint.
- **Request.**
  - The method is POST only. Another method answers 405 with an ADR 0049 problem document.
  - The body is `application/x-www-form-urlencoded`. Any other content type is `invalid_request`.
  - The fields are `grant_type=client_credentials` and an optional `scope`, space-separated (§3.3).
  - A parameter given twice is `invalid_request` (§3.2).
  - Credentials in the query string are refused with `invalid_request`, because the web server logs query strings.
- **Client authentication (§2.3).**
  - HTTP Basic is preferred. The id and the secret are form-urlencoded before base64 (§2.3.1), so they are decoded after base64.
  - `client_id` and `client_secret` in the body are accepted for a client that cannot send Basic.
  - Both methods in one request is `invalid_request`: a body `client_secret`, or a body `client_id` that differs from the Basic id. A body `client_id` equal to the Basic id is accepted, because several client libraries send it with the header.
  - A parameter sent with an empty value is treated as omitted (§3.2). It is dropped before the duplicate check.
  - The secret is read from the parsed raw body, never from `$_POST` (the boot trims it) and never with `rawRequestParam()`. PHP turns `.` and a space in a parameter name into `_`, so `client.secret` is the parameter `client_secret` to PHP. The endpoint applies the same mapping to every name check (the query-string refusal, the duplicate check and the two-methods check), so no spelling of the name passes a check and is then read as the secret.
- **Success (§5.1).**
  - `200` with `{"access_token", "token_type": "Bearer", "expires_in", "scope"}`.
  - `Cache-Control: no-store` and `Pragma: no-cache`.
- **Errors (§5.2).**
  - The body is `{"error", "error_description"}` as `application/json`, with `Cache-Control: no-store`.
  - The codes are `invalid_request`, `invalid_client`, `unsupported_grant_type` and `invalid_scope`. `unauthorized_client` is never sent.
  - `invalid_client` answers 401 with `WWW-Authenticate: Basic realm="fog"` only when the client used an `Authorization: Basic` header. Any other case, a Bearer header included, answers 400.
  - Every client-authentication failure is the same `invalid_client`, so the answer tells a caller nothing. That covers an unknown client id, a wrong secret, a disabled client, and a bound user who is missing, disabled or no longer API-only.
  - 404, 405, 429 and 5xx keep the ADR 0049 problem document.
  - Why the RFC shape here: OAuth client libraries parse exactly this shape. ADR 0049's legacy `error` key is a human string, so it cannot also be the RFC's `error` code. A published standard outranks the ADR, so ADR 0049 and ADR 0050 §3 are amended to name this one route.
- **Scope.**
  - No other grant is supported: no authorization code, no refresh token (§4.4.3), no password grant.
  - The route exists on `/api/v1` only. The unversioned `/fog/oauth/token` answers 404 (ADR 0050). A test pins that.
  - The endpoint obeys `FOG_API_ENABLED`, as every API route does.

### D2. An issued token is an ordinary `apiTokens` row

- The endpoint writes one `apiTokens` row:
  - the owner is the client's bound user;
  - `atScopes` is the scopes granted;
  - `atExpires` is the issue time plus the TTL;
  - `atName` is `oauth:<client_id>`;
  - a new nullable column, `atClientID`, names the client.
- Only the SHA-256 hash is stored.
- An API request with that token goes through the existing `_testBearer()` and `APIToken::lookup()`. Scope narrowing, expiry, `auth.token_expired`, the site boundary (ADR 0052 D7), last-used tracking and the audit all apply.
- One check is added to `lookup()` (D6). Apart from it, request checking is unchanged: there is no second credential check to keep correct.

### D3. A client is bound to one API-only user, with a named, safe scope list

- A new table, `oauthClients`:
  - `ocID`;
  - `ocClientID`: public, random, unique;
  - `ocSecretHash`: `char(64)`;
  - `ocUserID`, `ocName`;
  - `ocScopes`: a JSON array;
  - `ocEnabled`, `ocCreatedTime`, `ocCreatedBy`, `ocLastUsed`.
- **The bound user must be API-only** (`uAPIOnly = 1`). A client for any other user is refused. A UI password would be a second way into the same permissions.
- **A client always names its scopes.**
  - NULL (full scope) is refused.
  - A scope that equals, or lies under, `*`, `apitoken`, `oauthclient`, `user`, `usergroup` or `role` is refused. So a client can never manage an API token, a client or a user, or change who holds which permission. (Group membership grants roles, so `usergroup` is on the list.)
  - The check is a new public wrapper over `APIToken::_checkScopes()`. The bound user and the creating user must both hold each scope (ADR 0052 D1 and D3).
- **At issue.**
  - A request may name a subset of the client's scopes. With no `scope`, the token gets all of them. A scope that the client's list does not cover (`Authorization::covers()`) is `invalid_scope`.
  - The scopes are checked again against the bound user only. The creator may have left since.
  - A scope the user no longer holds is dropped. The response's `scope` names what was granted (§3.3). If nothing is left, the answer is `invalid_scope`.
  - That is not the main control: `TokenScope::bind()` still narrows by the owner's permissions on every request.
- **At request time.**
  - `Authorization` denies the credential-management routes to any token that has `atClientID` set, whatever its scopes. The refusal covers writes only: the `view` permission of those nodes is not refused. Those routes are the API token, OAuth client, user, user group and role writes.
  - Machine credentials outside those nodes are open to a client token that holds their scope (decided 2026-12-14). The agent credential actions are the exception (amended 2026-12-14, ADR 0052 D10). To mint an agent enrollment token, decide an enrollment, or revoke a token or a seat, a client token needs an explicit `agent.enroll`, `agent.approve` or `agent.revoke` scope on top of the `host.*` permission the route checks. `host.*` and `*` do not include it. With `task.task`, a client token may mint a boot PIN. With `webhook.create` or `webhook.edit`, it may create a webhook or rotate its signing secret. A person token with the same scopes can do the same. The scope is the control, so there is no route deny list.
  - A new request-scoped flag in `TokenScope` carries this. `Route::_testBearer()` sets it from `atClientID` when it calls `bind()`. `TokenScope::clear()` resets it. `Authorization` reads it. The flag is never written to a shared cache.
  - This rule backs up the create-time scope rule, so a stored scope list edited by hand still cannot reach the credential-management nodes.

### D4. The secret is random, shown once, stored hashed

- The server generates the secret: 32 random bytes, base64url. It is shown once at create or rotate. It is never stored or logged in plain text, and never put in an audit row or an event payload.
- It is stored as SHA-256, the same reasoning as `APIToken::hashToken()`. A 256-bit random secret cannot be guessed, so a slow hash costs every token request and adds nothing. A client never chooses its own secret.
- `OAuthClient::authenticate()` compares with `hash_equals()`. Every path, an unknown id included, does one hash compare and one user load (a dummy id for an unknown client). It combines the results after both, so neither the hash nor the user lookup shows whether an id exists.

### D5. The token lifetime is short and capped, and the table cannot flood

- A new setting, `FOG_OAUTH_TOKEN_TTL`: seconds, default 3600, minimum 60, maximum 86400.
- `FOG_API_TOKEN_MAX_DAYS` is a last day (`APIToken::expiryLimit()`), not seconds. So the TTL is `min(FOG_OAUTH_TOKEN_TTL, limit − now)`. Under 60 s, the answer is `invalid_request`.
- A client holds at most 100 live tokens. "Live" means enabled and not expired. Over the cap, the answer is 429 with an ADR 0049 problem document (code `rate_limit.exceeded`) and `Retry-After`, set to the soonest live expiry.
- On each issue, rows that have `atClientID` set and expired more than one day ago are deleted: `ORDER BY atExpires LIMIT 100`, compared in the storage time zone (`APIToken::storageNow`). The cleanup is best-effort: a failed delete never fails an issue. A minted token is never touched.

### D6. Revocation is atomic and fails closed, in the UI only

- **UI only.** A user's API tab gains an "OAuth clients" card: create (it shows the id and the secret once), list, enable or disable, rotate secret, and delete. Nothing else changes.
- **No REST class in this phase.** `apitoken` is kept off REST for the same reason: a generic class would expose the hash on GET and let PUT mass-assign the user, the hash and the scopes. A REST class needs its own decision.
- **Permissions.** New nodes `oauthclient.view`, `.create`, `.edit` and `.delete`, through the permission registry. A user manages clients for a user only when they may issue tokens for that user (ADR 0052 D3).
- **Rotate and enable follow the issuer rule of D3.** The acting user must hold every scope of the client (`Authorization::covers()`), and the bound user's permissions must nest inside the acting user's, the rule of `APIToken::_checkScopes()` rule 5. A refusal answers 403 and writes an `access.inline` audit row. Disable and delete stay open to `oauthclient.edit` and `oauthclient.delete`, because they hand nothing over.
- **Rotate and issue are serialized.** The token request re-reads the secret hash and the enabled flag under its lock on the client row. A rotate or disable that committed after `authenticate()` makes the old secret answer `invalid_client`.
- **Disable, delete and rotate.** Each runs in one transaction. Disabling or deleting a client also disables every `apiTokens` row with its `atClientID`. Rotating the secret also disables every token already issued, since a leaked secret means the holder already has tokens.
- **The foreign key.** `atClientID` references `oauthClients(ocID)` `ON DELETE CASCADE` (ADR 0031), so deleting a client deletes its tokens.
- **The lookup net.** This is the fail-closed backstop. `APIToken::lookup()` refuses a row with `atClientID` set when:
  - its client is missing or disabled; or
  - its owner is no longer API-only.
  The refusal is `auth.token_invalid`. A revoke therefore works even if the cascade or the transaction was skipped, and so does clearing `uAPIOnly`.
- **User delete.** Deleting the bound user deletes their `oauthclient` rows, through the user-delete cascade.
- **The token grid.** Client-issued tokens are listed read-only, marked `OAuth`. They cannot be enabled, edited or re-scoped from the grid.

### D7. Failures are limited and audited

- An unauthenticated route gets no failed-credential limit from the router (`Route.php:1727-1733`). So the endpoint applies it itself:
  - it calls `RateLimit::refuseBlockedSource()` with the caller's address and a new identity kind, `oauth:<client_id>`, before `authenticate()`;
  - it calls `RateLimit::authFailed()` on every `invalid_client`.
- The new identity kind goes into `_presentedIdentities()` and `_failIdentity()`.
- A limiter read error lets the request through. That is RateLimit's documented behavior, and it never skips the credential test.
- **The network rule.** The role's allowed-networks check (`Route.php` ~1750) never runs on an unauthenticated route. So the endpoint calls it for the bound user at issue. A network the user's role refuses answers `invalid_client`.
- `uAllowAPI` is not read, which is consistent with ADR 0052.
- **The audit.** Every issued token writes an audit row, with the result and the client id, never the secret. A refusal also writes one, including a request the failed-credential limit answers 429 (`auth_failures`), but refusals are deduplicated as the next item says. The anonymous-bucket 429 writes no row (scorecard row 48). A presented id that matches no client is not written down.
- **Audit dedupe (2026-12-14).** A refusal row is written once per source address, client, reason and minute. The endpoint is unauthenticated, so one caller could otherwise write one row for every bad request, bounded only by the anonymous rate limit. Each refusal is counted in the existing `apiRateLimits` store, never by reading the audit log. The window row key is `a:<ip>:<hash of the reason and the client's row id>:<window start>`, so each minute has its own window row. The request whose atomic count on its window row is 1 writes the audit row. A later window's writer for the same address, client and reason collects the older window rows. It adds their unwritten requests to its audit row as `suppressed=<n>`. It counts a window row only when its own delete of that window row, at the count it read, succeeds. So no window row is counted twice. A database error part way through returns the count so far. If no later refusal for the same address, client and reason arrives within `PRUNE_AGE` (3600 s), the final suppressed count is lost. While the limiter database fails, every refusal writes an audit row. An empty address is keyed as `-`. An address over 45 characters is keyed as `h` plus 32 hex of its SHA-256. A request that reads the clock just before a minute ends can write one extra audit row. The dedupe is per address: an IPv6 /64 that rotates addresses gets a row per address. It runs even when the rate limiter is disabled, because the audit flood risk does not depend on the limiter. The address is `User::requestAddress()`, the same one the rate limiter uses. The store holds no client id, secret or credential.

### D8. OpenAPI

- The v1 document gains an `oauth2` security scheme, with the `clientCredentials` flow and `tokenUrl` `/fog/api/v1/oauth/token`. Bearer stays the first scheme.
- The flow's scopes are the registry's permission strings, minus the D3 exclusions. From 2026-12-14 that includes `agent.enroll`, `agent.approve` and `agent.revoke` (ADR 0052 D10), which D3 does not exclude.
- The endpoint is documented with its form body, its 200 body and its RFC error body.
- The contract walk covers it on both prefixes and every method, including DELETE. Its RFC error body is a named exemption in the error-body check, with a ratchet row.

### Trust-check hunks this design adds

The maintainer gets one line for each:

- **`Route` unauthenticated entry `oauth/token`:** an exact v1 path. It must not match the unversioned `/fog/oauth/token`, and a test pins the 404.
- **`OAuthClient::authenticate()`:** new. It matches when the client id exists and is enabled, the bound user is valid and API-only, and the secret's hash is equal. Every path does one hash compare and one user load (D4).
- **`APIToken::lookup()`:** it newly refuses a client-issued row whose client is missing or disabled, or whose owner is no longer API-only.
- **`Authorization`:** a token with `atClientID` set is denied the credential-management routes, whatever its scopes.
- **The `RateLimit` pre-check and the new identity kind on the token endpoint.**
- **The allowed-networks check at issue.**

## Consequences

- An integration can use any OAuth 2.0 client library against FOG.
- A leaked access token lasts one hour at most by default. A leaked secret is revoked in one click, and that also ends every token it issued.
- The schema gains one table, one nullable column (`DEFAULT NULL`), a foreign key and one settings row. All are additive. `schema-expected.php` is regenerated.
- A default install changes nothing. The endpoint answers `invalid_client` until an admin creates a client.
- **An older server** answers `/api/v1/oauth/token` with a 404 problem document, not an RFC error, so an OAuth library reports an unclear failure there.
- **Downstream.** A new `oauth2` security scheme changes clients that fog-sdk generates. Bearer stays first, so existing calls are unchanged. FogApi keeps working with minted tokens.
- The release notes gain a line for the endpoint and the setting.

### Paths around the security properties

These are named per the maintainer's rule:

- **Minted tokens stay.** An admin can still mint a long-lived token for the same API-only user. This ADR adds short-lived tokens, and it does not take the long-lived ones away. Accepted as today's behavior.
- **A scope removed from the client** takes effect at the next issue. An issued token keeps its scopes until it expires, one hour at most. A permission removed from the user takes effect on the next request (`TokenScope`). A disable, delete or rotate is immediate (D6).
- **Powerful scopes outside the exclusions can be granted**, for example `postdownload.edit`, `bootpin.reveal`, `fossecret.*`, `storagenode.*` and `webhook.*`, as a Phase 1 token can carry them today. The list is a denylist on purpose, because the approval says "reuse Phase 1 scopes". Decision for the maintainer: keep the denylist now; an allowlist would be a later change.
- **HTTPS is enforced for this endpoint** (scorecard row 44, RFC 6749 section 3.2). `/api/v1/oauth/token` over plain HTTP answers 400 `invalid_request` before any credential is read, and `FOG_API_ALLOW_HTTP` does not lift it. The same setting governs a Bearer token on the other `/api/v1` routes: over plain HTTP it answers 403 `auth.tls_required` unless an administrator sets `FOG_API_ALLOW_HTTP` to 1. A request is HTTPS when the server sets `HTTPS`, or when `REMOTE_ADDR` is in `FOG_API_TRUSTED_PROXIES` and every `X-Forwarded-Proto` value is `https`. The unversioned routes still accept plain HTTP and send a `Deprecation` header.
- **Amendment: a v1 change after `/api/v1` shipped in 1.7.1.** ADR 0050 section 9 freezes v1. The 403 `auth.tls_required` on a Bearer token over plain HTTP is accepted under that section because Tom's order of 2026-12-14 requires it. The change narrows access, and `FOG_API_ALLOW_HTTP` is an off-switch for it. Widened in 1.8 (#PRNUM, scorecard TLS row): Basic auth and the `fog-api-token` and `fog-user-token` headers on `/api/v1` get the same 403 over plain HTTP, under the same reasoning and the same off-switch. One header-only test, `Route::_presentsApiCredential()`, covers every credential type. A session cookie alone is not refused.

## Verification

The build ships these tests, each red-proved:

- The 21st bad secret answers 429. After that, the correct secret is refused too until the window ends (D7).
- A network the bound user's role refuses answers `invalid_client` at issue (D7).
- The 101st live token answers 429 with `Retry-After`; the TTL is clamped to `FOG_API_TOKEN_MAX_DAYS`; a TTL under 60 s answers `invalid_request` (D5).
- Credentials in the query string, a duplicated parameter, and Basic plus body credentials each answer `invalid_request`; a non-POST method answers 405 (D1).
- A client scope of `*`, `apitoken.create` or `usergroup.edit` is refused at create. A token with `atClientID` is denied `apitoken` and user writes even with a hand-edited scope (D3).
- A disabled client, a deleted client, a rotated secret, and a user whose `uAPIOnly` is cleared each make an issued token fail at once (D6).
- An unknown id, a disabled client and a wrong secret give the same `invalid_client` (D1). The unknown id still does a hash compare (D4).
- `/fog/oauth/token` answers 404 (D1).
- An independent client (curl and Python `authlib`) gets a token and calls the API. It parses the RFC error bodies (D1).
- The contract walk covers the endpoint (D8).

## Alternatives rejected

| Option | Why not |
|---|---|
| Do nothing; mint short-expiry tokens | A person must re-mint each time, and no standard client can fetch a token |
| A separate access-token table and lookup | A second credential check to keep correct; D2 reuses the first |
| JWT access tokens | No revocation before expiry without a deny list, and a signing key to rotate |
| Bind a client to any user | A UI password is a second way into the same permissions |
| Refresh tokens | RFC 6749 §4.4.3: a refresh token SHOULD NOT be issued for this grant |
| bcrypt or argon2 for the secret | A 256-bit random secret; a slow hash costs every request and adds nothing |
| A REST class `oauthclient` now | It would expose the hash and mass-assign the user, the hash and the scopes; it needs its own decision |

## Open questions

- A REST class for client management: deferred to its own decision (D6).
- The live-token cap of 100 per client is a constant. It becomes a setting only if a real client needs more.
