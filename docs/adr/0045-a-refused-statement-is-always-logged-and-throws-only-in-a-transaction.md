# A refused statement is always logged, and throws only inside a transaction

## Status

accepted

## Context

`PDODB::query()` returns itself whether the server ran the statement or
refused it. A refusal sets `->error` and is passed to `error()`, which writes
only when `FOG_LOG_ERROR` is on. Schema step 280 ships that setting off. So on
a stock server, a caller that did not read `->error` failed with no trace.

That is how two dev-branch bugs hid (forum 18341, #2317). The WinGet cache
bound one placeholder twice, the server refused the row, and the cache then
deleted every installer it had just downloaded. Closed user sessions were
never stored, for the same reason. Neither left a line in any log.

An audit of every write found the same shape in more places. Some callers
cast the result to bool, or compared it with `false`. Both always succeed,
because the result is an object:

- Saved filters and user preferences reported refused writes as saved.
- `BootPin::revoke()` reported, and audited, a refused revoke as done, and
  the PIN kept working.
- `Schema::enumToTinyint()` returned true after a refused `ALTER`, so the
  updater recorded a schema step as applied with its column half-converted.
- The database import reported success after any refused statement.

Seven places wrote `START TRANSACTION; try { ...; COMMIT } catch { ROLLBACK }`.
Nothing in the `try` threw for a SQL error, so the `ROLLBACK` never ran, and a
failure halfway through committed whatever came before it. `Seat::remove()`
was the only one whose helper checked `->error` and threw.

`PDODB::$throwOnQueryError` has existed for a long time, and nothing sets it.
Turning it on everywhere would make every refused statement an uncaught
exception. The web tier has no top-level exception handler, and
`api/index.php`, `management/index.php`, iPXE `boot.php`, and the FOS stage
endpoints have no catch of their own. A refused history row would then stop a
PXE boot or a deploy that works today.

## Decision

**Every refused statement writes one line to the fault log.** `query()` calls
`logFault()`, which is unconditional, never queries, and drops bound values.
The line names the file, line, and method the statement came from (and the
first caller outside the ORM, when the ORM ran it), the server's error code and
message, and the statement with its quoted literals blanked. The same failure
from the same line is written once per five minutes, with a count of the
repeats, so a loop or a busy page cannot fill the log.

**`PDODB::transaction(callable)` is the only way to write a transaction.**
Every statement inside it throws. Any exception rolls the transaction back and
is rethrown. A call inside another call is part of the outer one.
`throwOnQueryError` is restored however the call ends. The logging in `query()`
runs with throwing off, so a failing logger query cannot replace the error
that is being reported.

**Everywhere else, `query()` does not throw, as before.** A caller that must
know whether a write landed checks `false !== $res->error`. Never cast the
result, and never compare it with `false`.

**Making `query()` throw by default is deferred, not rejected.** First, the
fault log shows how often statements are refused on real servers, and from
where. A later change can then switch the default, after it adds a handler at
each entry point: a page, a JSON 500 for the API, a text error for
`service/`, a fallback script for iPXE, and the FOS stage endpoints.

## Consequences

- `faults-web.log` and `faults-service.log` gain a line for every refused
  statement, including refusals that callers already handle on purpose (the
  schema reconciler's tolerated duplicate errors). They show up once per five
  minutes per line, at most.
- A refused agent report rolls back and answers 503. The agent retries on its
  next poll. `_agentErrorCode()` maps every `PDOException` to 503, because the
  exception's code is a SQLSTATE, not an HTTP status.
- `BootPin::isLocked()` fails closed: if the lockout table cannot be read, the
  key counts as locked. Before, a lockout table that could not be read meant
  unlimited guesses.
- The database import still cannot roll back tables that were already rebuilt,
  because `DROP TABLE` and `CREATE TABLE` commit implicitly in MySQL. Now it
  says that it failed.
- The test stub `FogFakeDb` refuses the statements that a native prepare
  refuses (HY093), and its `transaction()` throws on a refused statement like
  the real one does. `tests/pdodb-transaction-and-faults-db.test.php` runs the
  real one against a server.
