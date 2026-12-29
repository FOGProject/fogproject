# A schema step after 570 is named, and the database records each ID

## Status

accepted. Implemented by #2894 (merged 2026-12-15). This ADR records the
decision after the fact. The how-to lives in the header of
`packages/web/commons/schema-named.php`.

## Context

Until #2894, every schema step was an element of the `$this->schema` array in
`packages/web/commons/schema.php`. A step had no identity except its place in
that array. The `schemaVersion` table holds one number, `vValue`: the count of
steps the database has run. The updater runs every step whose index is at or
above that number.

That works on one branch. It fails when two branches each add a step:

- `dev-branch` appends step 571, for example a fix.
- `working-1.8` appends a different step 571, for example a feature.
- A server on `dev-branch` runs its 571 and records `vValue = 571`.
- The server then updates to a release that carries the `working-1.8` step at
  571. The updater sees `vValue = 571` and skips that step. There is no error.

The database now lacks a table or a column that the code expects. The fault
shows up later, far from its cause. The same thing happens to any server that
moves between channels (`patches`, `beta`) or that a peer branch was deployed
over.

The options were:

| Option | Why it lost, or why it won |
|---|---|
| Renumber steps at each merge | Lost. A database that already ran the old number cannot be renumbered, and the merge order decides who wins. |
| One branch owns the positional list | Lost. Every fix that needs a column would wait for a release. |
| Each step has a name, and the database records the names it ran | Won. Two branches can add steps in any order, and each database runs exactly what it lacks. |

## Decision

**D1. The positional list is frozen at 570.** `FOG_SCHEMA` in
`packages/web/src/Base/System.php` is 570, and it does not change again. No
step is added to `commons/schema.php` after step 570, on any branch.

**D2. Every later step is a named step** in
`packages/web/commons/schema-named.php`. A step is an array with:

- `id`: lowercase letters, digits and single hyphens, a letter first, 64
  characters or fewer. Use `gh<issue>-<slug>`, for example
  `gh2914-winpe-media`.
- `requires` (optional): the IDs this step needs. Each one must appear earlier
  in the file.
- `run`: a closure that returns a list of statements, like one positional
  step. The closure runs when the step runs, so it can read the database
  first.

**D3. The database records each ID it ran** in the table `schemaNamedSteps`
(`snsID`, `snsFogVersion`, `snsAppliedAt`). The updater runs the positional
steps first, then every ID in the file that the table does not hold, in file
order. It records each ID after its statements succeed.

**D4. Reconciliation is a set difference.**

| Set | Meaning | What the updater does |
|---|---|---|
| In the file, not in the table | pending | Runs it |
| In both | done | Nothing |
| In the table, not in the file | unknown: the database ran newer code | Runs nothing, and says "This database ran schema steps this version does not know". Update FOG on this server |

An unknown ID does not make the database "not current" for the rest of FOG.
So an older storage node keeps working against a newer main server.

**D5. A named step guards itself.** It must succeed whether or not a step from
another branch ran first, and a second run must change nothing. It reads
before it writes: `CREATE TABLE IF NOT EXISTS`, `INSERT IGNORE`, and an
`information_schema` check before an `ALTER`. It never relies on an error such
as a duplicate column to mean "already done".
`tests/schema-named-self-guard-db.test.php` enforces this. It runs each step
on a copy of the 570 schema with only the steps it `requires`, then runs it
again, and fails a step that needs an unnamed step or that changes something
on its second run.

**D6. The file only grows.** Add a step at the end. Never reorder, rename or
remove one: databases record the ID.

**D7. Tools that compare schema states use one signature:** the number, then
`+` and the sorted IDs, for example `570+gh2914-winpe-media,gh2959-host-site-scope`.
`bin/revertupdate.sh` builds it for a commit and for a dump.
`schemaStateInDB()` in `lib/common/functions.sh` builds it for the live
database. The number alone cannot tell a database that ran a named step from
one that did not.

## Consequences

- Two branches can each add steps, and a merge in either direction needs no
  renumbering. The cost is that each step must guard itself (D5). The
  self-guard test catches a step that does not.
- `FOG_SCHEMA` and `vValue` stop at 570. "Is the schema current?" is
  `FOGBase::schemaIsCurrent()`, which also checks for pending named steps. The
  installer's `schemaIndexedStepsDone()` calls `schemaNamedStepsDone()` for the
  same reason.
- A server rolled back to older code against a database that ran newer steps
  stops at the updater with the list of unknown IDs. It does not run a step
  against a schema it does not understand.
- Plugins are not covered. A plugin's tables use the separate mechanism in
  fog-docs `development/plugin-schema-migrations.md`.

## Amendment (2026-12-20, #3193): one file per step

Every new step went at the end of `commons/schema-named.php`, so two branches
that each added a step always conflicted on the same lines. On 2026-12-20,
#3189, #3190 and #3191 conflicted with each other three times, and each
conflict dropped auto-merge and ejected a pull request from the merge queue.

`commons/schema-named.php` is now frozen, as `schema.php` was at 570. A new
step is the file `commons/schema-named/<id>.php`, returning one step array.
Two branches then add two files, and git merges them without a conflict.
Rails, Django, Laravel and Flyway keep migrations the same way.

- The loader (`Schema::_loadNamedFile()`) appends the directory's steps to
  the frozen file's list. Every check in this ADR then reads one list.
- Directory order: each step after the steps it `requires`, file name as the
  tiebreak. A cycle is reported as a `requires` of a later step.
- The file name must be the step's ID, so one directory cannot hold an ID
  twice. The loader refuses a file that disagrees.
- The text readers (the installer's `schemaNamedIds()`, `revertupdate.sh`,
  the upgrade rehearsal, the schema manifest) read the directory too.

## Where the rule is enforced

| File | What it checks |
|---|---|
| `tests/schema-named-file.test.php` | The file loads, the IDs are valid and unique, and each `requires` names an earlier ID |
| `tests/schema-named-runner-db.test.php` | Pending, done and unknown IDs; the ledger; the run order |
| `tests/schema-named-self-guard-db.test.php` | Each step runs with only what it requires, and a second run changes nothing |
| `packages/web/src/Items/Schema.php` | `namedStatus()`, `runNamedSteps()`, the ledger DDL |
