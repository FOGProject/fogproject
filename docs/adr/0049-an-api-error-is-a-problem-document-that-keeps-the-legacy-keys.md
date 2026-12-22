# An API error is a problem document that keeps the legacy keys

## Status

proposed, 2026-12-10. Implemented on `feat/api-error-envelope`. The
decisions marked **provisional** wait for review.

Amended 2026-12-22: on `/api/v2` the body has no legacy `error` key, and the
status rules of the versioned prefix apply (ADR 0050).

## Amended 2026-12-21 — a caller's trace id is echoed beside the request id (#3216)

The maintainer asked for this on 2026-12-21, as "accept a valid `traceparent`
or `X-Request-Id`, use it as the request id". The maintainer then asked for
the practice that keeps the id unforgeable. So rule 6 stands and gains a
second, labeled id:

- The router still makes the 128-bit request id. `FOG-Request-Id`,
  `instance` and the first id of every `FOG API` log line are always that
  id. A caller cannot choose it.
- A caller may send a W3C Trace Context `traceparent` (its trace-id is used)
  or an `X-Request-Id` of 1 to 128 characters from `[A-Za-z0-9._:-]`. When
  both are sent, a valid `traceparent` wins. The response echoes a valid
  value in `FOG-Trace-Id`. A problem document also carries it in a new
  member, `traceId`. A valid `X-Request-Id` also comes back in
  `X-Request-Id`. Log lines write it as `<request id> trace=<id>`.
- A malformed value is ignored. The request runs and answers as it would
  without the header. It is never refused for it.

**Why not adopt the caller's id.** A caller can copy any id, including
another request's. If the log were keyed on the caller's value, that copy
would make its lines look like part of someone else's request. With both
ids on each line, a copied trace id still sits beside the server id of the
request that wrote the line. This is how AWS (`x-amzn-RequestId` beside the
caller's `X-Amzn-Trace-Id`) and Stripe (`Request-Id`, server-only) split the
two. Envoy adopts an inbound `x-request-id` only from its own trusted edge.

The charset keeps a log line and a header value from being split or
spoofed: no space, no quote, no control character.

## Amended 2026-12-14 — `resource.duplicate` also answers an update

The code `resource.duplicate` (409) is no longer only for a create. An update
onto a unique value that another row holds answers it too, on both prefixes.
`errors[]` names each clashing field. The body never holds the value or the
other row. A name that is taken keeps `request.conflict`. See ADR 0050,
"Amended 2026-12-14".

## Context

The review of 2026-12-10 (`docs/reviews/api-review-2026-12-10.md`, claim 1)
found these error shapes on the REST API:

- `{"error": "..."}`, the dominant shape;
- `{"error": "...", "valid": [...]}` and other extra keys;
- an empty body on every 401, on two 404 paths and on every `save()` 500;
- bare text labeled `application/json` on the snapin upload routes;
- plain text labeled `text/html` on the CSRF 403;
- a **200** carrying the SQL text, from `FOGManagerController::fatal()`;
- `{"status": "error", "reason": "..."}` on `/agent/v1/*`.

The status codes are also uneven. An exception with no HTTP code answers
406 Not Acceptable. Field validation answers 400, never 422. Several bodies
carry `PDOException` text, storage node addresses and remote paths.

One fact makes a fix cheap. Almost every REST error already leaves through
`Route::sendResponse()` (`src/Router/Route.php:2645`). Its callers build the
body. So one emitter at that choke point can reshape every body.

The clients that read error bodies today:

| Client | What it reads | Evidence |
|---|---|---|
| Web UI | `responseJSON.error`, `.title`; `conflicts`, `splits`, `speedSplit` on a 409 | `management/js/fog/fog.common.js:1301, 1361, 1470, 1559, 4593-4616` |
| fog-agent | `/agent/v1/*` only. Reads `status` as a string | fog-agent `internal/enroll/client.go` |
| FOS | `service/*.php` only. Not the REST router | fos `funcs.sh` |
| fog-sdk | Generated from the `Error` schema, `{error: string}` | fog-sdk `spec/openapi/fog-1.6.json` |
| FogApi | `Invoke-RestMethod`; throws on non-2xx. Reads no error key | FogApi `Invoke-FogApi.ps1:85-87` |

## Decision

### 1. The body is RFC 9457 plus the legacy keys

Every REST error body is a problem document. *Amended 2026-12-14:* one exception,
`POST /api/v1/oauth/token`, answers its RFC 6749 §5.2 errors in the RFC shape, so
OAuth client libraries can read them (ADR 0054 D1). Its 404, 405, 429 and 5xx
answers stay problem documents.

```json
{
  "type": "https://docs.fogproject.org/en/latest/1.6/kb/integrations/api-problems#host.not_found",
  "title": "Not found",
  "status": 404,
  "detail": "No such host.",
  "instance": "urn:fog:request:6f0c2a9e1b7d4c35a8e2f19d03b7c6aa",
  "code": "host.not_found",
  "error": "No such host."
}
```

- `code` is the stable machine key. A client branches on `code`, never on
  `detail` or `title`.
- `errors[]` is present on a field-validation failure:
  `{"field": "name", "code": "validation.required", "message": "..."}`.
- `error` mirrors `detail`. It is the legacy key, and the UI reads it.
- *Amended 2026-12-22 (#3294):* a create names every refused field in one
  answer. When `errors[]` holds more than one entry and the codes differ,
  the top-level `code` is `validation.invalid`. When they are all the same,
  `code` is that code. `error` and `detail` are the messages joined with
  `"; "`. One entry answers as before.
- Every extra key a call site sent before (`valid`, `conflicts`, `splits`,
  `speedSplit`) stays as an RFC 9457 extension member, at the top level.

### 2. Compatibility: one body, two media types

The brief offered two options. Neither is right alone.

| Option | Cost |
|---|---|
| Always emit the new shape, drop `error` | Breaks the web UI toast and every script that reads `error` |
| Negotiate the shape; legacy by default | Two body builders for ever. A new client gets the weak shape unless it knows to ask |
| **Superset body always; negotiate only the Content-Type** | Nothing breaks. A new client gets every problem member with no header |

**Decision: the superset.** The body is the same for every caller. The
Content-Type is `application/problem+json` when the request's `Accept`
names it, and on the versioned prefix (ADR 0050). Otherwise it stays
`application/json`, so a client that checks the media type exactly keeps
working. jQuery parses both media types as JSON, because its detector
matches the word `json`.

### 3. The agent channel keeps its own shape

`/agent/v1/*` is out of scope. Its `status` member is a string
(`"error"`, `"blocked"`). A problem document's `status` is an integer. The
fog-agent ships on its own cycle, and an old agent would misread the new
type. The agent channel is already versioned. A change to its body belongs
in `/agent/v2/`. Rule 5 (no leaks) still applies to it.

### 4. The code registry

- Core codes live in one class, `FOG\Router\ProblemCode`. Each entry gives
  the code, the default status and the title.
- A code is `<area>.<condition>`, in lowercase snake case:
  `auth.token_invalid`, `host.not_found`, `validation.failed`.
- An entity code is generated from the route class: `<class>.not_found`.
  The registry does not list each class.
- A plugin registers codes through the `API_PROBLEM_CODES` hook. Its codes
  must start with `plugin.<plugin>.`, where `<plugin>` is the plugin's
  installed name. This copies how `pluginItems` namespaces plugin data
  under its own key (`Route.php:9941-9968`). The registry refuses a plugin
  code outside its own namespace, and it refuses a plugin code that
  shadows a core code. It logs each refusal.
- An unregistered code falls back to the generic code for its status,
  for example `request.invalid` for a 400. It is logged once per request.
- `resource.duplicate` (409, #2756) is the code of a create that hits a unique
  key. It is the "duplicate" row of the status table in section 7. `errors[]`
  names each clashing field with the same code, and the body never holds the
  value. The name check keeps `request.conflict`, because it is a separate
  check that runs first.

### 5. Nothing internal reaches a body

- A 5xx `detail` never carries an exception message. It reads "An internal
  error occurred. Quote the reference in `instance` to the administrator."
- A `PDOException` and a PHP `\Error` are internal at any status.
- The server log gets the full record: the request id, the method and
  path, the exception class, its message, its file and line, and the
  trace.
- A 4xx `detail` keeps the message. A 4xx is a deliberate refusal, and the
  admin must read why (for example "a storage node still refers to it").
- `fatal()` stops writing the SQL to the client. It answers 500 through
  the same emitter.
- An uncaught `\Throwable` on an API request becomes a 500 problem
  document. No PHP fatal text reaches the client.

### 6. Every request has a correlation id

- The router makes a 128-bit random id at the start of each request.
- It returns the id in `instance` as `urn:fog:request:<hex>`, and in the
  `FOG-Request-Id` response header on every response, success included.
- The server log line for an error starts with the same id.
- The server ignores a request id the client sends. A client value in the
  log would let a caller forge log correlation. **Provisional.**

### 7. Status code rules

The versioned prefix (ADR 0050) applies these rules. The unversioned
routes keep today's status codes, because a status change breaks a client
that branches on it. Both get the same body.

| Case | Versioned | Unversioned (today) |
|---|---|---|
| Body is not JSON, or a query parameter is malformed | 400 | 400 |
| Body is well formed, a field value is invalid | **422** with `errors[]` | 400 |
| No credential, or a bad one | 401 | 401 |
| Valid credential, the role lacks the permission | 403 | 403 |
| Object outside the caller's site scope | **404**, same body as a missing object | 403 |
| Object does not exist | 404 | 404 |
| State conflict (duplicate, in use, not cancelable) | 409 | 409 |
| A refusal thrown with no HTTP code | **422** | 406 |
| `PDOException`, `\Error`, any unexpected failure | **500** | 500, or 406 where it was 406 |

**Why 404 for out-of-scope objects.** A 403 says "it exists, and you may
not see it". Today a site-restricted user gets 403 for a missing id too
(`Authorization::objectInScope`, `src/Auth/Authorization.php:2138`), so
the status leaks nothing now. But the 403 still reads as a permission
problem, which sends the admin to the wrong fix. A 404 with the same body
as a real miss is what GitHub and most APIs answer. The list routes
already hide out-of-scope rows silently (`Route.php:11972`).

**Why 422 for an uncoded refusal.** 406 means content negotiation failed,
which is never the case here. These refusals are well-formed requests the
server will not act on, such as removing the last admin. 409 was the other
candidate. It fits some of them and not others, so 422 is the safe
general answer. A call site that knows it is a conflict throws with 409.
**Provisional.**

### 8. The OpenAPI document

- A `Problem` component and a `ProblemFieldError` component.
- Every operation's 4xx and 5xx responses reference `Problem` under both
  `application/json` and `application/problem+json`.
- The old `Error` component stays, as `allOf: [Problem]`, so a generated
  client that names `Error` keeps compiling. It is marked deprecated.
- `info.description` documents the code registry and the correlation id.

## Consequences

- One emitter owns every REST error body. A new call site gets the shape
  for free.
- Empty-body 401, 404 and 500 responses gain a body. A client that
  asserted an empty body breaks. No such client was found.
- The CSRF 403 changes from `text/html` to JSON. The web UI already sends
  the CSRF token, so it never sees this response in normal use.
- The snapin upload routes now send JSON where they sent bare text. Their
  500 bodies no longer carry a storage node address or a path.
- A 5xx support case now starts from a request id, not from a message the
  user copied. The admin finds the record with `grep <id>` in the PHP
  error log.
- Plugins get a namespaced way to name their errors.

## Alternatives rejected

- **Negotiate the whole shape on `Accept`.** It keeps two body builders
  for ever, and new clients get the weak shape by default.
- **A custom envelope, `{error: {code, message}}`.** It moves `error` from
  a string to an object, which breaks every client that reads it.
- **`type: about:blank` with no code.** RFC 9457 allows it, but then a
  client must branch on `title`, which is a translated string.
- **Put the request id only in a header.** A user who copies a body into
  a forum post loses the header. `instance` travels with the body.

## Open questions

| Question | Provisional call |
|---|---|
| Does `type` resolve to a real page? | Yes. Phase 3 adds `docs/1.6/kb/integrations/api-problems.md` to fog-docs, with an anchor per code |
| Should the server accept a client's `X-Request-Id`? | No. Forgeable log correlation outweighs the tracing benefit |
| 422 or 409 for an uncoded refusal on the versioned prefix? | 422 |
| Should `/agent/v1/*` adopt problem documents? | Only in `/agent/v2/`, with a fog-agent release that reads them |
| Does `title` get translated? | Yes, through gettext like every other UI string. `code` is the stable key |
