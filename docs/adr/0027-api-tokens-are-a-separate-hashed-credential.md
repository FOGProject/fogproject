# API tokens are a separate, hashed credential

## Status

proposed

## Context

FOG has authenticated its REST API with two headers since the API was written:
`fog-api-token`, a server-wide shared secret from FOG Configuration, and
`fog-user-token`, a per-user secret from the API tab. Both are required
together. HTTP basic auth substitutes for the user half, never for the server
half.

The reasoning behind the pair is sound and worth stating, because it is easy to
read the design as belt-and-braces and miss the actual argument: **to obtain
either token you already had to be authenticated to the web UI.** Neither is a
standalone way in, and rotating the global one requires the same UI access. An
attacker holding one token holds half a credential.

GH-1324 then added `Authorization: Bearer`, carrying the *same* per-user token,
standalone. That is a better transport — one header, RFC 6750, what every
client and generated SDK expects — and it is correct that a 512-bit CSPRNG
secret does not need a chaperone. But it changed the value of a leaked
`uAPIToken` from half a credential to a whole one, and two disclosure paths
were found immediately afterward (GH-1325, GH-1326): the management export
emitted `uAPIToken` and the password hash in the clear, and a single-entity
`GET /fog/user/{id}` returned both.

Those are fixed. What is not fixed is the underlying property: **`uAPIToken` is
stored in plaintext and re-displayed in the UI forever.** Every future emitter
is one oversight away from being the next disclosure, and a database backup is
a set of working credentials. FOG has shipped this defect shape three times now
(GH-1323, GH-1325, GH-1326), which is evidence about the shape rather than
about any one emitter.

There are two further problems the pair cannot solve, independent of secrecy:

- **One token per user.** Rotating it breaks every integration that user owns
  simultaneously, which is why nobody rotates.
- **No service accounts.** A token belongs to a person who can also sign in.

## Decision

A Bearer token is a **new and separate credential**, not a new spelling of
`uAPIToken`.

- **`fog-api-token` and `fog-user-token` are untouched.** Same storage, same UI
  display, same `User API Enable` gate, same requirement to send both. Existing
  integrations are unaffected and nothing is deprecated.
- **`Authorization: Bearer` accepts only the new tokens.** When the new store
  lands it stops accepting `uAPIToken`, so each credential has exactly one
  spelling and there is no ambiguity about what a Bearer token *is*. This
  un-ships part of GH-1324 while it is days old on a beta branch, which is the
  cheapest moment it will ever be un-shipped.
- **New tokens are hashed at rest and shown once**, at creation.
- **N tokens per user**, each with a label, so one integration can be rotated
  without touching the others.
- **Each token carries its own enabled/disabled flag**, independent of the
  user-level `User API Enable`, which continues to govern only
  `fog-user-token`.
- **Every token is owned by a user** and acts with that user's roles. A service
  account is a user row that cannot sign in to the UI, not a token without an
  owner.

### Consequences

The pair keeps its original security property — a leaked `uAPIToken` is once
again half a credential, because Bearer no longer accepts it. The new path is
protected by a different property: the server does not hold the secret at all.
Both are sound, for different reasons, and neither depends on the other.

**There is no migration.** No existing token changes, no install has to do
anything, and show-once applies only to tokens created after the change. This
is the decisive practical advantage over hashing `uAPIToken` in place, which
would have forced a choice between "nobody ever gets a show-once" and
"everybody re-issues on upgrade".

The cost is two token systems to maintain and document.

## Hashing: unsalted SHA-256

Store `SHA-256(token)`, indexed, and look up by hash. **No salt, no pepper.**

A salt defeats *precomputation* — one rainbow table or one dictionary pass
cracking many hashes at once. That requires a guessable input. These tokens are
`bin2hex(random_bytes(64))`: 512 bits from a CSPRNG, no dictionary, and no
constructible table. Salt therefore buys nothing here, while costing the
ability to look a token up: with a per-row salt you cannot compute the hash
until you know which row you are checking, so you must either scan every token
and compare (O(n) per request, growing without bound) or embed a lookup id in
the token itself.

A pepper — HMAC with a key held outside the database — is the same story with
an added key-rotation problem: rotating it invalidates every token at once.

bcrypt is wrong for a different reason: it is deliberately slow, and that cost
would be paid on every API request rather than once per login.

**The invariant this rests on, which must be stated because it is what a future
change would silently break:** the token must remain CSPRNG-generated and at
least 256 bits. If it is ever shortened, made user-choosable, or derived from
anything predictable, this decision is void and salting becomes necessary.

## Deleting a user must destroy its tokens

Tokens live in a child table, so this has to be explicit. `Route::delete()`
funnels to `deletemass()` and skips `destroy()` cascades — the defect class
already recorded for API deletes — so a token row not deliberately destroyed
with its owner becomes a live credential belonging to nobody.

This is also the answer to the one thing the per-token flag gives up: with no
user-level gate over Bearer tokens, there is no single switch that revokes
everything an account holds. Offboarding disables or deletes the *account*, and
that must reach the tokens.

## Alternatives considered

**Hash `uAPIToken` in place.** Rejected. It stops the UI re-displaying the
token, which is a behavior change to a credential people rely on being able to
re-read, and it forces the migration choice described above. It also conflates
"make the API transport modern" with "make token storage safe" — two changes
with different risk profiles.

**Keep Bearer accepting `uAPIToken` as well.** Rejected. As long as a plaintext,
UI-visible, DB-readable value is a complete standalone credential, the exposure
that motivated this ADR is still present; the fix would only be defending it
emitter by emitter, which is the game already lost three times.

**Tokens with no owner.** Rejected. FOG's authorization is entirely per-user and
role-based, so an ownerless token would need a parallel permission model, and
every `auditLog` row keys off the acting user — attribution would be lost
precisely for the automated callers where it matters most.

**Full OAuth 2.0, FOG as authorization server.** Rejected as disproportionate:
token issuance, refresh, client registration and consent is a large
security-critical subsystem, and a half-built one is worse than a random string
in a header. The problems OAuth solves — delegated authorization, third-party
apps acting for a user — are not FOG's. FOG as a *resource server*, validating
a JWT minted by an IdP it already trusts through the ADR 0014 seam, remains a
reasonable future addition and is still Bearer transport.
*Amended 2026-12-14:* ADR 0054 builds the client credentials grant only (client
registration and short-lived token issuance, with no refresh, consent or
delegation), on the maintainer's approval of 2026-12-12. The rest of this
rejection stands.

## Open questions

- Token format. A plain hex string keeps the current shape; a prefixed format
  (`fog_…`) is greppable in leaked-credential scanning and leaves room for a
  lookup id should the no-salt decision ever be revisited.
- Whether `last used` is recorded per token. It is what makes it safe to delete
  a token nobody can account for, at the cost of a write on the hot path.
- Where the management UI lives: the per-user API tab, a central pane listing
  every token on the server, or both. This is a convenience question and not a
  security property; it does not block the rest.

## Amendments

### 2026-12-14: the legacy token is write-only (#2776)

The maintainer directed this change on 2026-12-14.

- The user's API tab no longer shows the legacy token.
- The input is empty. Its placeholder says whether a token is set.
- An empty post keeps the stored token.
- The token is still stored in plaintext. It still works as before.
- An administrator who needs a value uses Reset Token and saves.
- A caller sets another user's legacy token only with `apitoken.create`.
- The target's permissions and sites must be inside the caller's.
- These are the two subset checks of the impersonation gate.
- A user's own token needs neither check.
- Issue Token on the user page and Issue Token for another user in the admin pane follow the same rule.
- OAuth client create, rotate and enable for another user follow it too.
- `APIToken::generate()` enforces the rule as a backstop.
- The REST API needs no gate. `user.token` is server-owned, so a write that changes it is refused.

### 2026-12-21: the legacy schemes are deprecated, and an administrator can refuse them (#3216)

The maintainer directed this change on 2026-12-21. It reverses "nothing is
deprecated" in the Decision for Basic auth and the legacy token pair. A Bearer
token and an OAuth client are the replacements.

- A request that presents Basic auth, `fog-api-token` or `fog-user-token` gets
  `Deprecation: @1797811200` (2026-12-21, RFC 9745) and
  `Link: <docs api#bearer-token-recommended>; rel="deprecation"`. The signal
  is sent whether or not the credential then works. Each use writes the
  `FOG API deprecated` log line (ADR 0050 section 4), so an administrator can
  find the scripts that still use it.
- No `Sunset` header: no removal date is decided.
- `FOG_API_REFUSE_LEGACY_AUTH` is a 1/0 setting in API System, off by default
  (named step `gh3216-refuse-legacy-api-auth`). Exactly `1` answers 401
  `auth.legacy_refused` on both prefixes. The unversioned prefix is included:
  a switch that left `/fog/host` open while it closed `/fog/api/v1/host`
  would turn nothing off.
- The refusal runs at the top of `Route::_testToken()`, the first test of
  both legacy callers (the constructor and `export()`). It looks up no token,
  checks no password, writes no audit row and counts no failed sign-in. So it
  is no oracle: it says only that the scheme is off.
- A request that sends a Bearer token is judged as a Bearer token. Its legacy
  headers are ignored, as before, and get no signal.
- Off, nothing changes: every existing client gets the status and body it got
  before, plus the two headers.

### 2026-12-22: the legacy token of another user needs full access

- The legacy token has no scope list, so it cannot keep to what its issuer holds.
- A caller sets another user's legacy token only with `*`. This replaces `apitoken.create` and the two subset checks for this token.
- A user's own legacy token needs no check, as before.
- Switching the API on for an account with no token still mints one. The value is never shown, so it needs no more than `user.edit`.
- `fog_` tokens keep the rule of 2026-12-14. ADR 0052 records what such a token stores.
