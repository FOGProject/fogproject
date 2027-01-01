# Interaction rules (apply in every conversation)

1. Don't assume. Don't hide confusion. Surface tradeoffs.
2. Minimum code that solves the problem. Nothing speculative.
3. Touch only what you must. Clean up only your own mess.
4. Define success criteria. Loop until verified.

---

# FOG Project — Claude Context

## What This Is

FOG Project is an open-source network imaging and endpoint management system. It allows IT administrators to deploy OS images to computers over PXE boot, manage client hosts, schedule tasks, push snapins (software packages), manage printers, track users, and run background replication/multicast services.

- Primary language: **PHP** (7.4+, some files use `declare(strict_types=1)`)
- Frontend: **jQuery + Bootstrap + AdminLTE** (no build step — plain JS served directly)
- Background services: **PHP CLI daemons**
- ~435 PHP files, ~200 JS files
- Current working branch: `dev-branch`

---

## Feature development order

**First check: is a release candidate open?** One is open when the newest `rc-*`
branch is not in `master` yet. The branch name alone is not proof, because an
`rc-*` branch stays for a while after its release:

```
rc=$(git branch -r --list 'origin/rc-*' --sort=-version:refname | head -1 | tr -d ' ')
[ -n "$rc" ] && ! git merge-base --is-ancestor "$rc" origin/master && echo "$rc is open"
```

**Then pick the base** (Tom, 2027-01-01). `1.Z` is the version of the candidate:
for `rc-1.9.0` it is `working-1.9`.

| Change | No candidate open | A candidate is open |
|---|---|---|
| A bug fix or a minor enhancement that cannot break anything | `dev-branch` | `working-1.Z` |
| A severe fix: a security bug, data loss, or FOG cannot install, boot or image | `dev-branch` | `dev-branch`, when it has the bug. Else `working-1.Z` |
| A fix for code that exists only on a `working-*` branch | the oldest `working-*` that has the code | the same |
| A feature, a major change, a new subsystem | the newest `working-*` | the `working-*` after `1.Z`. Until that branch exists: a draft against `working-1.Z`, with the milestone of the later release. It does not merge before the new branch exists |

What each branch is:

| Branch | No candidate open | A candidate is open |
|---|---|---|
| `master` | The last full release | the same |
| `stable` | The release with its fixes. Fed from `dev-branch` on the 11th | the same |
| `dev-branch` | The patch line of the release on `stable` | Severe fixes only |
| `working-1.Z` | The Beta: the next release | The patch line of the candidate |
| `rc-1.Z.0` | | The last released candidate. It changes only when the maintainer starts the next one |
| the `working-*` after `1.Z` | | The Beta, when it exists |

So `working-1.Z` is to `rc-1.Z.0` what `dev-branch` is to `stable`. The Beta is
always the newest `working-*` branch, and the updater finds it by that rule
(#2043). Creating a new `working-*` branch therefore moves every Beta server to
it: only the maintainer does that.

**Fixes flow forward by a merge-up, never by a second pull request.** Fix a bug
once, on the branch that the table names. A merge carries it to the later
branches:

| Merge-up | When |
|---|---|
| `dev-branch` → the next `working-*` | After fixes land on `dev-branch`. While a candidate is open, that is only after a severe fix |
| `working-1.Z` → the `working-*` after it | After each candidate, and sooner when the later branch needs a fix |

This is the maintenance-branch model Git (`maint` → `master`) and Mercurial
(`stable` → `default`) use. Named schema steps (ADR 0064) are what make it safe:
two lines can each add steps without a number collision. Never merge a later
branch into an earlier one: that would ship Beta features to `stable`.

The merge-up is part of the fix: whoever merges the fix opens it next, not
"later". When the later branch already changed that code and does not have the
bug, the merge-up still carries the commit. If it conflicts, keep the version of
the later branch.

The one exception to "once" is a bug that blocks a `working-*` branch itself (it
cannot build, install or pass CI) while a merge-up cannot run. Wanting to test a
fix on that branch sooner is not that exception.

**The first candidate of a release also changes a label.** Before you make
`rc-1.Z.0`, set `CANDIDATE_RELEASE` to `1.Z.0` on `working-1.Z`. The constant is in
`packages/web/src/Util/VersionLabel.php`. Without it, that branch still shows as
`1.Z.0-Beta` and not as `1.Z.0-RC-Patches`. No CI runs on a push to `rc-*`. Run
`php tests/version-label.test.php` on the `rc-*` branch before each tag. The test
fails when the constant names another release.

**When the candidate becomes the release,** `master`, `stable` and `dev-branch`
move to it, and the left column applies again. `working-1.Z` is deleted.
`rc-1.Z.0` moves to the release commit and stays for a while: a server with
automatic updates on `rc` fails each night when the branch is gone (#4491).

A milestone names the release a change ships in, not its base.

The page for users and contributors is fog-docs
`docs/development/release-flow.md`. Change both together.

### History

Dated facts. They do not change.

After 1.6.0 `dev-branch` carried 1.6.x, then 1.7.x, and since 1.8.0
(2026-12-17) it carries 1.8.x.

`working-1.6` was deleted on 2026-12-16, with its `frozen after 1.6.0`
ruleset. Its last commit was `98ac5bb732`. The FOGUpdater change in #2043
(Beta finds the newest `working-*` branch) is in every release from
1.6.0.158 on. Releases 1.6.0 to 1.6.0.157 still name `working-1.6` for the
Beta channel, so their Beta update fails: update those to `stable` first.
Each beta line gets its own `working-*` name.

The older rule, "features land on `working-1.6` first, then port back", made
every feature land twice. A feature now lands once, on `working-*`. A doc or a
memory that says "all work lands on `dev-branch`" or "port features back" is
out of date.

1.8.0 was released on 2026-12-17 from `working-1.8`: `master`, `stable` and
`dev-branch` fast-forwarded to its release merge (`95c91a0aff`, tag `1.8.0`).
`working-1.9` was cut from the same commit and is the Beta line.

The ruleset `long-lived branches: pull request gate` was named `working-1.6
pull request gate`.

---

## Documentation

User docs live in [FOGProject/fog-docs](https://github.com/FOGProject/fog-docs),
published at <https://docs.fogproject.org/>. Every pull request here ships with
its docs decision. Write it as a `Docs:` line in the pull request body:

- `Docs: FOGProject/fog-docs#<n>` names the fog-docs pull request for the change.
- `Docs: none — <reason>` is for a change that a user cannot see.
- `Docs: needed — <what>` is for when you cannot open the fog-docs pull request.

Where the docs go, under fog-docs `docs/`:

| What changed | fog-docs target |
|---|---|
| An installer argument, added or changed | `installation/server/command-line-options.md` |
| A UI feature, new or changed | the page for that area under `management/web/` |
| A bug fix that a user can see | a `kb/troubleshooting/` entry: the symptom text verbatim, the cause, the fixed-in version, and a workaround |
| A behavior that a page describes | that page, corrected |

Follow fog-docs `CLAUDE.md` for the page format. Follow its `VERSIONING.md` for
the 1.5/1.6 split. An ADR in `docs/adr/` is not user docs.

---

## Development Workflow

### Sync Scripts

Two scripts sync between the **git repo** (`~/fogproject/`) and the **live web
server** (`/var/www/fog/`, symlinked to `/var/www/html/fog-1.6/`). Both live in
[`FOGProject/fog-community-scripts`](https://github.com/FOGProject/fog-community-scripts);
neither is part of this repo, and **what they are installed as locally is up to
whoever installed them** — do not assume a path. `command -v` first, and check
the machine's own notes.

**`CopyBackTrunk/copybacktrunk.sh`** — Git → Web (deploy for live testing)
- rsync's `~/fogproject/packages/web/` → `/var/www/html/fog-{ver}/`
- Copies the generated config into place, sets symlinks and permissions, and
  regenerates the SSL cert
- Use this after editing in the git repo to deploy and test changes live
- Usage: `copybacktrunk.sh "" "" "1.6"`
- The FOG services that run as root do not load this deploy (ADR 0069). After a
  change that they use, run `sudo bin/fog-service-code.sh` too

**`CopyToSVN/copytosvn.sh`** — Web → Git (pull live edits back)
- rsync's the webroot → `~/fogproject/packages/web/`
- Use this ONLY after editing files directly on the live web server
- Strips generated and runtime files: the config, cache, SSL certs, the
  published CA, compiled `.mo` files, and the Secure Boot signed artifacts
- **Do NOT run this after `copybacktrunk.sh`** — it will overwrite git with the
  web copy
- It does **not** touch the `.pot`/`.po` files, run php-cs-fixer or rewrite
  `FOG_VERSION` any more. The first two moved to `.githooks/pre-commit`, which
  does them scoped to the files staged for that one commit instead of across
  the whole live webroot; `FOG_VERSION` is no longer written locally at all
  (see below). A doc or a memory still saying otherwise is describing a copy
  from before 2026-08.

**Neither script may move a Secure Boot signed artifact in either direction.**
`installfog.sh` countersigns the deployed kernels and `refind*.efi` with the
server's own key, so pulling one into the checkout publishes that key's output
as though it were the upstream source, and deploying the repo copy over a signed
one strips the countersignature and stops Secure Boot clients booting. Both
scripts exclude them; `test-signed-artifacts-excluded.sh` in that repo pins it.

### Pre-commit hook (IMPORTANT — explains "files I didn't touch" in commits)

`core.hooksPath` is set to `.githooks/`, so `.githooks/pre-commit` runs on **every** `git commit`. It auto-modifies and `git add`s files beyond what you staged — this is expected, not a bug. Do **not** revert these changes. The hook does two things:

1. **`updateLanguage()`** — regenerates `packages/web/management/languages/messages.pot` from all `*.php` via `xgettext`, sorts with `msgcat`, then `msgmerge`-updates every `.po` file. Adds the whole `languages/` dir. (Source of the harmless `Message contains an embedded URL` warning during commits.) Skipped if `xgettext`/`msgcat`/`msgmerge` aren't installed.
2. **`psrfix()`** — runs `php-cs-fixer fix packages/web --rules=@PSR2` and adds the result. So your code may be auto-reformatted to PSR-2 on commit. Skipped if `php-cs-fixer` isn't installed.
It used to do a third — a **version bump**, `sed`-replacing `FOG_VERSION`/`FOG_CHANNEL` in `packages/web/src/Base/System.php` from the branch name and the commit count. That was removed, along with `.githooks/pre-push` (which existed only to refuse a push whose committed version had drifted). See **Why `FOG_VERSION` is not written on a branch** below.

Net effect: a typical commit will often include `messages.pot` + `.po` churn and/or PSR-2 reformatting. Expect it; don't be surprised by the extra files.

### Why `FOG_VERSION` is not written on a branch

`FOG_VERSION` ends in a commit count from `.githooks/lib/fog-version.sh`.
On `working-*` the count starts at the 1.6.0 release commit, so a release never
lowers it (#3648). It is a property of the commit graph. Anything that
writes it into a *tracked* file makes every branch open at the same time hold a
**different value on the same line**, and each merge then leaves the others with
a hand-resolved conflict on `System.php` before they can be updated (which the
ruleset requires) and re-tested. Worse, the quantity is self-perturbing: getting
a branch current adds a commit, which moves the count, which earns another
rewrite, which has to be pushed and pulled, which adds another commit.

That is structural, not a race. Evidence: #1504 needed three version commits
(4598 → 4600 → 4608) as its neighbors landed, merge `3fbacbc73` records the
conflict in its own message, and #1507/#1508 sat open together holding 4620 and
4619.

So it is a **generated file**, for the same reason `commons/config.class.php`
is:

| | |
|---|---|
| `packages/web/commons/version.php` | **generated, gitignored**. Written by `.githooks/lib/write-version-file.sh` |
| `packages/web/commons/commit.php` | **generated, gitignored**. The installed commit, by the same script, also in a shallow clone |
| `packages/web/commons/archive-commit.php` | tracked. `git archive` fills in the commit of a downloaded source (`export-subst`) |
| Written on | commit, checkout, merge (`.githooks/post-*`), and by `bin/installfog.sh` |
| `packages/web/src/Base/System.php` | includes it when readable, else falls back to the **release** constants it carries |
| Rewrites the fallback | only a release. Not a commit, not a merge, not CI |

Every reader parses the identical `define('FOG_VERSION', '...');` shape, so one
`awk` works against either file — `bin/installfog.sh`, `bin/updatefog.sh` and
`lib/common/utils.sh` all try the generated file first and fall back.

Nothing breaks without the generated file: a source zip with no `.git`, or a
checkout by someone who never enabled hooks, reports the release version —
truthful, if less precise than a build count. `tests/generated-version-file.test.sh`
pins the whole contract.

Consequence worth knowing: **there is no merge-time version sync any more.**
`.github/workflows/sync-generated-files.yml` was deleted from this branch, since
PSR-2 and the gettext catalog are already corrected on the pull request and
the version is no longer in git. fog-workflows' daily sweep still covers fork
PRs and direct pushes for those two, and skips the version on any branch
carrying `write-version-file.sh`.

### Long-lived branches are gated by a branch ruleset

The ruleset `long-lived branches: pull request gate` (see **History** under
**Feature development order** for its old name) covers `dev-branch` and the
`working-*` Beta line. This section records how the gate works. It was written
for `working-1.6`, which is deleted, so its examples name that branch.

Three rulesets gate the long-lived branches. `long-lived branches: no deletion`
covers `refs/heads/working-*`. `working-* pull request gate` covers
`refs/heads/working-*` with the pull request requirement and the required
checks. `long-lived branches: pull request gate` keeps the merge queue and
names `dev-branch` and the current Beta line by name, because GitHub refuses a
wildcard ref on a ruleset with the merge queue enabled. So a new `working-*`
branch is gated and protected from deletion the moment it is cut. Its merge
queue starts only when its name is added to `long-lived branches: pull request
gate`. That is the one step left to the release path. A required check must be
listed in both gate rulesets.

The ruleset gates a branch, so landing work there is not a plain `git push`:

- **changes arrive by pull request** — the rule that pins the merge method also
  requires one, so a direct push is rejected for everyone except the
  `fog-workflows` App and org admins;
- **merge commits only** — no squash, no rebase. This keeps the history
  linearly countable, which is what a locally generated `FOG_VERSION` is
  derived from;
- **branches need NOT be up to date** — `strict_required_status_checks_policy`
  is `false`. It used to be true, and that was the rule that made every merge
  invalidate every other open PR and force a re-run of every required check.
  The **merge queue** replaced it (2026-08-30): instead of making N-1 branches
  rebase, the queue builds one temporary `gh-readonly-queue/…` ref carrying
  base + the entry and tests that. So the queue is not a version-bump
  mechanism — the version left git in GH-1510/GH-1513 — it is the thing that
  now catches a pull request whose base moved under it;
- **eight checks must pass**: the seven `fogproject / …` contexts (tests
  (PHP 7.4), vendor, schema on mariadb:10.5, schema legs (mariadb:11.8,
  mysql:8.0.13), release pins resolve, upgrade rehearsal, upgrade from stable)
  plus `phpstan`. The `mariadb:10.5` floor also runs every `FOG_TEST_DSN`
  test. A pull request that changes the schema also runs mariadb:11.8 and
  mysql:8.0.13; `schema legs (mariadb:11.8, mysql:8.0.13)` always reports and
  fails when any schema leg fails (see **The schema legs run in CI**). PHP
  8.3, 8.4 and 8.5, mysql:8.0 and mysql:9 run nightly in fog-workflows'
  `fogproject-nightly.yml`, with README badges, and in the stable release
  gate. Which checks a pull request runs depends on its diff (see the path
  filter below). In a pull request and in the queue, the suite and each
  database leg run in parts, on several machines (see **CI runs the tests in
  parts**).
  `regenerate / …` is deliberately *not* required: it is skipped on
  fork PRs, and requiring it would leave those unmergeable.
  `fogproject / upgrade from stable` was added on 2026-10-28. It builds a real
  1.5 database with 1.5's own updater and upgrades it with the pull request's
  (`tests/upgrade-from-15-ci.test.sh`, #2000). Its sibling
  `fogproject / upgrade from dev-branch` is deliberately *not* required: it
  goes red when dev-branch adds a schema step, which is not the 1.6 pull
  request's fault, so it is a warning to act on, not a gate.
  `fogproject / upgrade rehearsal` was added on 2026-09-01, having reported
  since the day it landed without ever being required — the ruleset was last
  edited the day before. That gap is not academic: #1604 merged with the
  rehearsal RED, because the required-context list is the only thing the merge
  queue consults, and the stale baseline it left behind then failed every
  branch that came after it.
- **the queue does not test a tree twice.** The required contexts have to be
  reported against the merge-group ref as well, so `tests.yml` triggers on
  both `pull_request` and `merge_group`. When nothing else merged in between,
  the queue entry has the tree and the base of the run that passed. Then the
  queue runs only the documentation tests, and every check still reports. The
  proof is `tested_by_pr()` in the `changes` job. Without it, everything runs.
- **a path filter picks the checks that run.** The `changes` job
  in `.github/workflows/tests.yml` reads the diff (the pull request's
  base...head, or the queue entry's base...head) and holds every filter in
  one place. A check that does not apply still reports success or skipped, so
  nothing parks. If the diff cannot be computed, everything runs.

  | Changed files | What runs |
  |---|---|
  | Every file is documentation: `*.md` anywhere (not under `packages/web/vendor/`), `docs/**`, `LICENSE*`, `.github/ISSUE_TEMPLATE/**` | `tests (PHP 7.4)` runs only the tests that read documentation (`us-spelling`, `foreign-key-map`). Everything else is skipped |
  | No file: the tree is the same as the tree of the base branch (the sync of a stable release into `dev-branch`) | As for documentation |
  | A release pin only: the only file, documentation aside, is `src/Base/System.php`, and every added or removed line is a `define('FOG_<NAME>_VERSION', '<tag>');` line, where the tag is non-empty `[A-Za-z0-9._+-]` (`FOG_VERSION` itself is not a pin). `lib/common/functions.sh` is excluded: its `FOG_JPGRAPH_VERSION` define sits in a config template that a golden test pins. A file with no patch is not pin-only | `release pins resolve`, plus the pin tests (`PIN_TESTS` in the `changes` job: `installer-udpcast-ipv6`), and `DOC_TESTS` when documentation changed too. Everything else is skipped |
  | `.github/workflows/tests.yml` (the filter included) or `.github/actions/**` | everything |
  | Every other file is another file under `.github/` (`website.yml`, `automerge.yml`, `dependabot.yml`), or documentation | `tests (PHP 7.4)` runs only the tests that read those files (`WORKFLOW_TESTS` in the `changes` job: `automerge-arms-safely`, `us-spelling`). Everything else is skipped |
  | Any other change | `tests (PHP 7.4)`, `schema on mariadb:10.5`, `phpstan` |
  | The schema: `commons/schema*.php`, `commons/schema-named/**`, `src/Items/Schema.php`, `src/Db/SchemaReconciler.php`, `bin/schema-manifest.php`, `tests/*schema*`, `tests/lib/*schema*` | also mariadb:11.8 and mysql:8.0.13 |
  | The schema, `bin/**`, `lib/**`, `packages/web/commons/**`, `src/{Base,Db,Router,Auth,Exception,Util,Hooks,Events}/**`, `SchemaUpdaterPage.php`, `SchemaManager.php`, `management/index.php`, `packages/web/vendor/**`, `tests/upgrade-*`, `tests/lib/rehearsal-*`, `tests/fixtures/upgrade-*` | also `upgrade rehearsal` and `upgrade from stable` |
  | `composer.json`/`composer.lock` (root or `packages/web`), `packages/web/vendor/**`, `bin/psr4-scan.php` | also `vendor matches composer.lock` |
  | `src/Base/System.php`, `lib/fog/system.class.php`, `lib/common/functions.sh` | also `release pins resolve` |

  The nightly and the stable release gate do not use the filter: they still
  run everything on every branch. So a change the filter misses (a model
  class the upgrade gates happen to load, a database test that breaks only on
  MySQL) fails at night, not on the pull request. When a test starts to read
  a documentation file, add it to `DOC_TESTS` in the `changes` job.
- **`fogproject / upgrade from stable` starts from a PINNED 1.5 commit**,
  `tests/fixtures/upgrade-from-15-stable.ref`, not the tip of `stable`. A
  required check must change only when the pull request does: reading the tip
  would let a 1.5 release with a schema step turn every open 1.6 pull request
  red at once, and the queue would merge nothing. **Bump the pin after each
  1.5 release** (the monthly merge on the 11th included) in its own pull
  request: `git rev-parse origin/stable > tests/fixtures/upgrade-from-15-stable.ref`.
  If that pull request goes red, the 1.6 fix belongs in it. The advisory
  `fogproject / upgrade from dev-branch` leg reads the tip, so it is the
  warning that the next bump will need a fix.

No version is written into git by any of this. See **Why `FOG_VERSION` is not
written on a branch** above.

Full reasoning: `docs/development/version-sync-automation.md` in `FOGProject/fog-docs`
— note it predates GH-1510/GH-1513 and still describes the version as a synced,
tracked value.

### The schema legs run in CI

A pull request that changes the schema runs the schema leg on three servers:
the `mariadb:10.5` floor, the far side of the collation boundary
(mariadb:11.8) and the MySQL floor (mysql:8.0.13). The path filter decides it
(see the table above). Each leg executes the schema and runs every
`FOG_TEST_DSN` test. The required context
`fogproject / schema legs (mariadb:11.8, mysql:8.0.13)` always reports: it
fails when any schema leg fails, and passes when the schema did not change.

Do not run anything locally before a schema pull request. `tests/prepush.sh`
no longer checks for a local run.

`tests/schema-local.sh` stays as an optional debug tool. Use it to reproduce
a red leg, or to try another image, without a push:

```
sh tests/schema-local.sh [image ...]
```

It runs the same steps as the CI schema leg on mariadb:10.5.29, mariadb:11.8
and mysql:8.0.13 by default, each in a throwaway podman container. Run it
under a memory cap such as `capped` if you have one. Run it with `sh`: the
executable bit is not tracked.

### Tests run in parallel — every test must stand alone

`tests/run-all.sh` runs `$(nproc)` tests at the same time, in no fixed order.
CI does this on every pull request and in the merge queue. A test that passes
alone and fails beside another test is a flaky required check, and a flaky
check ejects pull requests from the queue.

Every new or changed test follows these rules:

| Rule | Why |
|---|---|
| Needs no other test to run first, and reads nothing another test writes. | The order changes on every run. |
| Makes its temporary files with `mktemp` or `tempnam()`. Never a fixed path such as `/tmp/out.txt`. | Two tests on one path overwrite each other. |
| Stops when `mktemp -d` fails: `WORK="$(mktemp -d)" \|\| exit 1`. `tests/sandbox-is-checked.test.sh` refuses a line without the check. | With an empty variable, `"$WORK/etc"` is the real `/etc`. |
| Binds port 0 if it starts a server. Never a fixed port. | Two servers on one port: the second fails. |
| Names `FOG_TEST_DSN` or `REHEARSAL_CI_DB` in its source if it touches a database. | The runner and CI find database tests by that name. A `FOG_TEST_DSN` test runs in the parallel pool, so it must name its database per run (next row). `tests/db-tests-use-a-per-run-database.test.php` fails a test that does not. A `REHEARSAL_CI_DB` test runs in the serial chain. |
| Carries the comment `FOG_TEST_SERIAL: <reason>` if two copies, or a neighbor, can make it flaky. Use it only for a test that forces a race or a deadlock between connections, holds a server-wide lock (`GET_LOCK`), or asserts a wall-clock time. | A test with the marker runs one at a time in the serial chain, so CPU load from neighbors cannot skew its timing. The marker also exempts it from the per-run database guard. Most tests do not need it. |
| Names a database it creates per run: `'fog_..._' . getmypid()`. A child process gets the parent's name through the environment, never from its own `getmypid()`. | Two runs at once on one MySQL server drop each other's database (#2532). |
| Does not read stdin. | |
| Does not capture stderr from a pipe that stops reading early (`grep -q`, `head -1`, an `awk` that calls `exit`). | GitHub runners ignore SIGPIPE, so the writer prints `write error: Broken pipe` into the captured text. Read to the end instead: `grep ... >/dev/null`, `awk 'NR == 1'`. |

To check a test, run the suite under load the way CI does:

```
(trap '' PIPE; FOG_TEST_JOBS=16 sh tests/run-all.sh)
```

Run it more than once. A test that passes only with `FOG_TEST_JOBS=1` has a
bug in the test. Fix the test; do not re-run the check until it goes green.
(#2527: `fogupdater-update-source.test.sh` failed 35 of 160 loaded runs on the
early-exit pipe rule.)

### CI runs the tests in parts

In a pull request and in the merge queue, `tests (PHP 7.4)` is two machines,
`schema on mariadb:10.5` is five, and each other schema leg is four. A part is `FOG_TEST_PART=<part>/<parts> sh
tests/run-all.sh`, and every test is in exactly one part
(`tests/run-all-parts.test.sh`). `tests (PHP 7.4)` itself only reports: it fails
unless every part succeeded. The nightly and the stable release gate run the
suite in one piece.

`tests/timings.txt` holds the seconds of each long test, without and with a
database. It decides only which part a test is in. A new test needs no line
there. When one part takes much longer than the others, copy the numbers from
the "slowest tests" list at the end of the CI logs.

The serial chain (`FOG_TEST_SERIAL`) of a part sets how long that part takes,
because it uses one core. Keep a test out of it when it does not need it, and
do not wait on a real clock in it when a hook can shorten the wait.

CI does not load the PHP extensions that FOG never uses: the list is in
fog-workflows' `fogproject-tests.yml`. If FOG or a test starts to use one of
them, take it off that list first. Otherwise the test skips and reads as a
pass.

### The `phpstan` check is two passes — run both, unscoped

One required check named `phpstan`, **two passes on two machines**. Run both
before pushing:

```
vendor/bin/phpstan analyse --memory-limit=2G --no-progress
vendor/bin/phpstan analyse -c phpstan-tests.neon --memory-limit=2G --no-progress
```

`phpstan analyse <one file>` is not a smaller version of either. Naming a path
overrides the config's own `paths`, so a scoped run skips the whole `tests/`
pass and passes for reasons the real command never touches. In CI each pass is
one leg of the `phpstan_pass` job. The job `phpstan` holds the required name
and only reports. It always runs, because a required job that is skipped counts
as success. It fails unless both legs succeeded, or were skipped on purpose
(the path filter, or a commit that `regenerate` pushed). So neither pass can
be required without the other.

The second pass analyzes `tests/` against `phpstan-tests-baseline.neon`, and
**that baseline counts occurrences, not lines.** Adding a second use of an
already-baselined pattern fails the build on an entry nobody touched:

```
Ignored error pattern ... is expected to occur 2 times, but occurred 3 times
```

Bump that entry's `count:`; don't regenerate the baseline, which would sweep up
unrelated drift. Note this is the opposite direction from
`reportUnmatchedIgnoredErrors: false`, which exists so that *fixing* a baselined
error does not fail the build — nothing guards the over-count, so it is the one
you find in CI. (#1448: one added `Route::$rows` write in
`tests/lib/bootmenu-render.php` took a count from 2 to 3.)

**A local failure CI does not show is the cache, not the code — and
`clear-result-cache` is not enough to rule that out.** PHPStan's `tmpDir` is
`/tmp/phpstan`, and it holds two separate things:

| | cleared by `phpstan clear-result-cache`? |
|---|---|
| `/tmp/phpstan/resultCache.php` | yes |
| `/tmp/phpstan/cache/` (~26 MB, reflection and container) | **no** |

So the documented clear command leaves the larger half in place, and a stale
entry there keeps reporting an error against source that no longer contains it.
It looks exactly like a real regression: same phpstan version, same config, same
pinned PHP range, reproducible on every run, and reproducible on an unmodified
checkout of the branch — which is what makes it convincing rather than obviously
wrong. Meanwhile CI, which is always cold, is green and correct.

To rule it out, remove the whole directory before believing a local-only
failure:

```
rm -rf /tmp/phpstan
vendor/bin/phpstan analyse -c phpstan-tests.neon --memory-limit=2G --no-progress
```

Worth knowing on this box specifically: `/tmp` is tmpfs, so the cache is shared
by every worktree and does not survive a reboot.

(2026-08-31: four `include.fileNotFound` errors in
`tests/lib/rehearsal-runner.php` were chased as a CI-versus-local discrepancy —
version, config, stub, baseline and PHP were all compared and matched — and
were reported in a PR body as "one of the two is wrong". `rm -rf /tmp/phpstan`
made them vanish. The code was never at fault.)

### Commit authorship

Commits are **authored by the maintainer and co-authored by the agent**, not the
other way round.

Whose name that is belongs to the clone, not to this file — several people work
on this repo, each from their own. Use whatever `git config user.name` /
`user.email` already say; never override them on the commit, and never fall back
to `Claude <noreply@anthropic.com>` as the author.

End the message with a co-author trailer, and let the agent's own tooling
name the model it ran as:

```
Co-Authored-By: Claude Opus 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_<id>
```

**The model name in the trailer is deliberate.** This file used to forbid it —
`Co-Authored-By: Claude <noreply@anthropic.com>`, no model identifier anywhere.
That rule lost on both counts. The harness emits the model-named trailer and
the session line itself, so the rule was unenforceable in practice and the
history already carried both shapes; and the name turns out to be worth having,
because which model wrote a commit is a real thing to know when reading back a
change that went wrong. Older commits with the bare trailer are equally fine —
neither shape needs correcting.

Still off limits: a model identifier in a **PR title or body**, or in a **code
comment**. Those are read by people looking at FOG, not at how FOG was written,
and the provenance question the trailer answers is not one they are asking.

---

## Directory Structure



```
fogproject/
├── bin/                        # installfog.sh installer
├── lib/                        # Shell library scripts (per-distro functions)
├── packages/
│   ├── service/                # PHP CLI background daemons
│   │   ├── FOGTaskScheduler/
│   │   ├── FOGSyncReplicator/
│   │   ├── FOGMulticastManager/
│   │   ├── FOGPingHosts/
│   │   ├── FOGImageSize/
│   │   ├── FOGImageVerify/
│   │   ├── FOGSnapinHash/
│   │   ├── FOGFileDeleter/
│   │   └── lib/service_lib.php
│   └── web/                    # The web application
│       ├── api/index.php       # REST API entry point
│       ├── commons/            # Boot/init files (loaded by ALL entry points)
│       │   ├── base.inc.php    # Security headers, starts output buffering
│       │   ├── init.php        # Initiator class: autoloader, session, sanitization
│       │   ├── schema.php      # DB schema (CREATE TABLE as PHP arrays)
│       │   └── text.php        # language display names + plugin-compat keys
│       ├── src/                # ALL core classes: PSR-4, FOG\<Bucket>\<Class>
│       │   ├── Items/          # 67 models (Host, Image, Snapin, ...)
│       │   ├── Managers/       # 66 collection/query classes
│       │   ├── Base/           # 18 FOGBase, FOGController, FOGPage, managers
│       │   ├── Pages/          # 28 UI page classes
│       │   ├── Reports/        # 13 report classes
│       │   ├── Hooks/          # 10 hook classes
│       │   ├── Events/         # 1 event class
│       │   └── Audit,Auth,Boot,Client,Db,Exception,Net,Router,Service,
│       │                       # TaskHandling,Util
│       ├── lib/                # only two things live here now
│       │   ├── router/         # altorouter/altotransformer — a FORK, kept
│       │   │                   # under upstream's name and MIT license
│       │   │                   # (ADR 0013 §3); everything else moved to src/
│       │   └── plugins/        # installed plugin artifacts, NOT repo source
│       │                       # (ADR 0009) — gitignored, root-owned
│       └── management/         # Apache/Nginx document root
│           ├── index.php       # Main UI entry point
│           ├── js/fog/         # FOG-specific JS (fog.js, fog.common.js, entity subdirs)
│           ├── css/            # Stylesheets + LESS source
│           └── languages/      # gettext .po/.mo files
└── src/ipxe/                   # iPXE source files
```

---

## PHP Architecture

### Boot Chain

Every entry point (web UI, API, background services) starts the same way:

```
commons/base.inc.php
  → commons/init.php (defines Initiator, runs autoloader registration)
    → new LoadGlobals() (bootstraps $DB, $HookManager, $EventManager, $currentUser)
```

### Autoloader

No Composer/PSR-4. `Initiator` uses `RecursiveDirectoryIterator` to scan all of `BASEPATH` for files matching:
`*.class.php`, `*.page.php`, `*.event.php`, `*.hook.php`, `*.report.php`

**Class name must exactly match filename** (case-sensitive). e.g., `HostManagement` → `HostManagement.page.php`.

### Class Hierarchy

```
FOGBase (abstract, ~2900 lines)
├── FOGCore              — static utility methods (getSetting, getClass, etc.)
├── FOGController        — single-entity ORM base
│   └── Host, Image, Snapin, StorageNode, etc.
├── FOGManagerController — collection/query base
│   └── HostManager, ImageManager, etc.
├── FOGPage              — UI page base (~3800 lines)
│   └── HostManagement, ImageManagement, etc.
├── Page                 — HTML shell renderer (title, body, CSS/JS lists)
├── Hook                 — base for all hooks
└── LoadGlobals          — bootstraps globals on construction
```

### ORM Pattern

Every entity model declares:
```php
protected $databaseTable = 'hosts';
protected $databaseFields = [
    'id'   => 'hostID',    // friendly name => DB column name
    'name' => 'hostName',
];
```

Access: `$host->get('name')`, `$host->set('name', 'foo')`, `$host->save()`, `$host->load()`, `$host->destroy()`.
Instantiate with ID to auto-load: `new Host(42)`.

### URL Routing

Everything is driven by `?node=host&sub=list&id=42`:
- `node` → maps to a page class (e.g., `host` → `HostManagement`)
- `sub` → maps to a method on that class (e.g., `list` → `HostManagement::index()`)

### REST API routes and the OpenAPI document

The REST API is routed separately from the `?node=` UI above: `Route::defineRoutes()`
(`lib/router/route.class.php`) maps the URIs, and `OpenAPI::document()`
(`lib/fog/openapi.class.php`) describes them, served at `system/openapi` and `swagger.json`
and rendered by the API Documentation page. The document is generated per request, but only
*partly* from the router — so **a route change can change behavior without changing the
document**. Treat the spec as part of the route commit, not as follow-up.

Updates itself, nothing to do:

| Changed | Covered by |
|---|---|
| `Route::$validClasses` | `_paths()` — emits the ten generic operations, a schema and a tag per class, plugin classes included |
| `$validTaskingClasses` / `$validActiveTasks` | adds `/{id}/task` and `/{id}/cancel`, or `/current` |
| a model's `$databaseFields` / `$databaseFieldsRequired` / `$databaseFieldsToIgnore` | `_entitySchema()` reflects them; column types come from `commons/schema-expected.php`, so regenerate the manifest or the field is typed `string` |
| the permission a route requires | `_op()` calls the same `Authorization::resolveApiPermission()` the router does |

Hand-edit `openapi.class.php` in the same commit:

| Changed | Also edit |
|---|---|
| added a route that is not the generic CRUD shape | `_classPaths()` for a per-class route, `_fixedPaths()` for a `system/*` or other fixed one |
| changed a hand-built response body (e.g. `Route::status()` feeding `/system/info`) | that path's literal schema in `_fixedPaths()` |
| added or renamed a route alias, or an optional trailing segment | the prose on the affected operation — aliases are collapsed to one documented path deliberately |
| added a field to a special request body (e.g. the task body) | the literal property list in `_classPaths()` |

v1 and v2 are frozen (ADR 0050). `tests/openapi-versioned-frozen.test.php` fails on
a change that is not an addition. It also fails until an addition is captured: run
`php tests/openapi-versioned-frozen.test.php --capture` and commit the fixtures in the
same pull request. A new writable model field also needs an entry in
`V2Entity::ADDED`, or every v2 `PUT` breaks.

**A change to the v2 document must also be known to fog-sdk.** On a `working-*` pull
request, the advisory check `fog-sdk knows the v2 API` runs fog-sdk's generator (branch
`dev`) on the new document. It does not block the merge. It is red in three cases:

- The generator refuses a new item.
- A new route does not reach a client (TypeScript, Python or PowerShell).
- A new field does not reach the TypeScript or Python client. PowerShell has no types for fields.

When it is red, teach `spec/generators/v2` in FOGProject/fog-sdk as part of the same work.
Merge that to fog-sdk's `dev`, then run the check again. A gap that is merged stops
fog-sdk's nightly spec update.

Two standing rules:

- If a commit touches `route.class.php` and not `openapi.class.php`, say in the message why no
  spec change was needed. "It is generated" is not the answer for a non-CRUD route.
- The unversioned document is **OAS 3.0.3** (frozen); the v1 document is **OAS 3.1.0**, produced by
  `OpenAPI::_to31()`, which is the only place `nullable` is respelled. Generator code keeps
  writing 3.0: nullable is `nullable: true` and a genuine union is `_oneOfTypes()`, never
  `type: [x, 'null']`. `_to31()` respells both for v1 only, so a schema never needs two spellings
  and the unversioned document cannot drift. The 3.1-only keywords (`webhooks`,
  `unevaluatedProperties`) are written only on v1 paths: never in a path or schema the
  unversioned document also emits. The `OAS_VERSION` docblock explains why the unversioned one
  stays 3.0.3.

**Downstream consumers of the class list.** FogApi (`darksidemilk/FogApi`, the PowerShell module)
keeps its *own* hardcoded copy of the 1.6 class list in `Private/Get-DynmicParam.ps1` for
`-coreObject` tab completion — it does not read `system/openapi`. A class added here is missing
there until someone syncs it by hand, and that list has already drifted. So when a change adds or
removes a route class, call it out in the PR body under a "Downstream" note naming FogApi, so the
sync is visible rather than discovered later.

### Settings

All app config lives in the `globalSettings` MySQL table:
- Read: `FOGBase::getSetting('FOG_SETTING_NAME')`
- Write: `FOGBase::setSetting('FOG_SETTING_NAME', $value)`
- Keys use `ALL_CAPS_WITH_UNDERSCORES`

### Schema steps are named (ADR 0064)

**Never add a step to `commons/schema.php`.** The positional list is frozen at
570, and `FOG_SCHEMA` stays 570. Two branches that each appended a positional
step gave one number to two steps, and a database that ran one silently
skipped the other (#2894).

**Never add a step to `commons/schema-named.php` either.** It is frozen too
(#3193): every branch appended at its end, so any two branches that each added
a step conflicted. A new step is its own file,
`commons/schema-named/<id>.php`, which returns one step array:

```php
<?php
return [
    'id' => 'gh1234-short-slug',
    'requires' => ['gh2651-hardware-models'],
    'run' => function (): array {
        return ["CREATE TABLE IF NOT EXISTS ..."];
    },
];
```

- `id`: `gh<issue>-<slug>`, lowercase, 64 characters or fewer, and the same
  as the file name. Write it on a line of its own: the installer reads IDs as
  text. Never rename or remove a step: databases record the ID in
  `schemaNamedSteps`.
- `requires`: the IDs it needs. The frozen file runs first, then the
  directory, each step after the steps it requires, file name as the
  tiebreak. `requires` is the only order a step can rely on. Never require a
  step from another unmerged branch.
- `run`: a closure that returns the statements. The step must guard itself:
  read `information_schema` before an `ALTER`, use `CREATE TABLE IF NOT
  EXISTS` and `INSERT IGNORE`. It must succeed whether or not another branch's
  step ran first, and a second run must change nothing.

The updater runs every ID that the table does not hold. A database that holds
an ID the code does not know ran newer code: the updater runs nothing and
says so. Run `tests/schema-named-file.test.php` and
`tests/schema-named-self-guard-db.test.php` for a new step. A new column also
needs the schema manifest regenerated (see the OpenAPI table above).

### Hook/Event System

```php
// Register (in hook constructor):
self::$HookManager->register('EVENT_NAME', [$this, 'methodName']);

// Fire (in page/base classes):
self::$HookManager->processEvent('EVENT_NAME', ['data' => &$data]);
```

---

## Sanitization and Output

### Input
- `Initiator::sanitizeItems()` at boot strips null bytes and trims all `$_GET`, `$_POST`, `$_COOKIE`, `$_SESSION` values
- Individual reads use `filter_input(INPUT_GET/POST, 'key', FILTER_*)` — not raw superglobals
- A parameter that may arrive by POST or GET is read with `FOGBase::requestParam('key', $default)` (the boot-sanitized `$_POST`, then `$_GET`; `hasRequestParam('key')` for `isset`) — never `$_REQUEST`. A credential, which must arrive exactly as sent, uses `FOGBase::rawRequestParam()` (`filter_input`, POST then GET)

### Output
- `Initiator::e($value)` — always use this when echoing user-controlled data into HTML
  ```php
  htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false)
  ```
- All output runs through `ob_start(['Initiator', 'sanitizeOutput'])` which collapses whitespace

### CSRF
- `bootstrap-csrf.js` injects tokens into AJAX requests
- `csrf.class.php` handles server-side validation

---

## JavaScript Patterns

- No build step — plain JS files served directly
- All third-party libs are vendored (jQuery, Bootstrap, AdminLTE, DataTables, Select2, etc.)
- FOG-specific JS in `management/js/fog/`:
  - `fog.js` — global vars, shared helpers
  - `fog.common.js` — `$.apiCall()`, `$.notifyFromAPI()`, Common object
  - Per-entity files: `fog.{entity}.{sub}.js` (e.g., `fog.host.edit.js`)
- AJAX hits `?node=...&sub=...` for HTML fragments or JSON, and `/api/` for REST

### Polling widgets must guard on their own widget

`doPageLoad()` cancels `setInterval` (it wraps it and clears the ids in
`clearAllIntervals()`). It does **not** cancel `setTimeout` and cannot —
`setTimeout` is also every debounce and next-tick deferral in the codebase.

So **any `setTimeout` chain that reschedules itself outlives its page**, and
every visit starts another one that runs for the life of the tab. Nothing
errors; the requests answer 200 and draw into nothing. One dashboard visit
plus 5½ minutes elsewhere used to cost 122 requests.

Guard at the top of the polling function, before the request — returning early
also ends the chain, because the reschedule lives in the `complete` handler:

```js
function poll() {
    if (!document.querySelector(SEL)) { return; }   // or document.body.contains(el)
    $.ajax({ /* ... */ complete: function() { timer = setTimeout(poll, POLL_MS); } });
}
```

Per widget, not centrally — four charts get four guards. Prefer `setInterval`
if the poll can be written that way; it is already torn down for you. Full
reasoning and the rejected alternatives:
`docs/adr/0012-self-rescheduling-polls-guard-on-their-own-widget.md`.

---

## Coding Conventions

- **Private methods**: single underscore prefix (`_init()`, `_verCheck()`)
- **PHPDoc**: present on classes and methods (`@category`, `@package`, `@author`, `@license`, `@link`)
- **Static globals**: `FOGBase::$HookManager`, `FOGBase::$DB`, etc. — set once, shared everywhere
- **Method chaining**: `Page` and `FOGPage` use fluent interface
- **Class instantiation**: `new ClassName()` with a `use` import. `getClass()` is
  only for a class named by a **variable** (see below)
- **Translation**: `_('string')` inline, with the whole phrase as one msgid. Never build a label from translated fragments. Do not read or add `$foglang` keys. `text.php` keeps only the language names and the keys old plugins read. `tests/no-foglang-reads-in-core.test.php` refuses any other use
- **Newer files**: `declare(strict_types=1)` at top; older files do not have this — don't add it retroactively
- **`getManager()`**: still the way to reach a model's manager, unchanged
- **Conditional fields**: declare a field that depends on another field with `FOGPageRender::fieldWhen()`, and enforce
  it in the model with `$databaseFieldsRequiredWhen`. No show-and-hide handler. See `docs/development/conditional-fields.md`

### Button color and alignment

Position carries the meaning, color follows it. Don't pick a color to make a
button stand out — pick the one that matches what kind of action it is.

| Action | Class | Side |
|---|---|---|
| Create / Update / Add / commit the card | `btn btn-primary float-end` | **right** |
| Destructive (Delete, Remove selected, Cancel task) | `btn btn-danger float-start` | **left** |
| Breaks something that works now, or can overload a server (Rotate secret, Apply rules now, Force start selected) | `btn btn-warning float-start` | **left**, after the destructive button. A button of its own, never in a menu |
| Acts on the ticked rows of a table (Enable, Approve, Edit selected) | `btn btn-secondary float-start` | **left**, after the amber one |
| Cancel / dismiss in a modal | `btn btn-outline-secondary float-start` | left |
| Genuinely different operation (Resume, Pause, Reset token beside its field) | `btn btn-success` / `btn-warning` | per case |
| File "Browse" prefix inside an `input-group` | `btn btn-info` (via `makeLabel`) | n/a |

**Why destructive goes left:** most people click with their right hand, so
common non-destructive actions sit under it and destroying something takes
deliberate travel. Being explicit and purposeful is the point.

**Only ONE button in a right-side cluster is `btn-primary` — the rightmost.**
Anything sitting to its left is `btn btn-secondary`. Two blues touching read as
one wide button, so the supporting action must be visibly a lesser one. The
reference pair is an association tab: `[Create New X (secondary)][Add selected
(primary)]`.

**The buttons on one side of a row are joined.** They touch, and only the outer
corners of the run are round. "Joined button rows" in `fog-default-ui.scss`
does this for every `float-start` and `float-end` button, in core and plugins,
and it skips hidden buttons. So put no `ms-*` or `me-*` on such a button
(`tests/joined-button-rows.test.php` refuses it), and do not nest one
`.btn-group` in another. Two or more grays in one run, or two or more reds,
are drawn as outlines by the same rule: keep `btn-secondary` and `btn-danger`
in the markup.

**A list groups related actions under one button.** `FOGPage::makeActionGroup()`
takes the actions that the user may use: the first is the button, the rest are its
menu. On the left: Delete selected alone, then Edit (what changes the ticked rows).
On the right: Deploy (the tasks) beside Add. Do not add one more button beside them.
Draw the row with `FOGPage::actionBox()`, which adds the "Select one or more rows
first" hint; an action that needs another selection carries its own `data-hint`.

**A table in a card or a tab follows the same rule.** The right side holds only what
makes or fetches something new. The host MAC table is the reference: `[Delete selected
(danger)][Mark selected image ignore | v (secondary group)]` on the left, `[Add New MAC
Address (primary)]` on the right. A user's OAuth Clients table has the amber button too:
`[Delete selected][Rotate secret][Enable selected | v]` and `[Create Client]`. A script that
turns these buttons off or on outside a table event calls `fogSyncActionBox(table)` after
it, which sets the arrow of the menu. `tests/card-table-buttons.test.php` pins each row.

Watch the emission order, and check what the *container* is first — **floats do
nothing inside a flex container**, and most of the containers here are flex:
- Bare `float-end` siblings in a **block** container — **first emitted lands
  rightmost**. So the primary is emitted *first* and the secondary *after* it.
- Inside `<div class="btn-group float-end">` — normal left-to-right flex order,
  floats don't apply to children. So the secondary is emitted *first*.
- Inside a **`.modal-footer`** — also flex (`justify-content: flex-end`), so
  floats are equally inert. `fog-default-ui.scss` maps `.float-start` onto
  `order: -1` **plus** `margin-right: auto` there, so a modal's dismiss button
  lands left and its commit button right whatever order they are emitted in.
  Both parts matter: `order` is the only thing that reorders flex items, and
  the auto margin only pushes the slack to one side — #919 shipped the margin
  alone and the buttons stayed in emission order, just left-packed instead of
  right-packed. Keep tagging the dismiss `float-start`; that class is what both
  the position and the plain (non type-colored) fill key off.

That flex/float mismatch has bitten twice: the task panes wrapped their buttons
in a bare `.btn-group`, which silently killed `float-start`/`float-end` and
rendered all three as one left-aligned pill (#909); and the create-tasking
modal emitted Create first, which in a flex footer put the commit button on the
*left* (#919). If buttons come out in the wrong place, check the container's
`display` before touching the classes.

Three consequences worth remembering:
- A card's primary commit button is `btn-primary` **even when the label isn't
  "Update"** — "Make primary" and "Make default" are the same kind of action.
  They were `btn-info` and read as a different one.
- Don't override `renderAssocTab()`'s `$sendClass`. Every association tab's
  "Add selected" is primary; nine tabs used to pass `btn-success` and the two
  colors got mixed inside a single page.
- Adjacent right-side buttons that are *already* distinguishable are fine as
  they are — e.g. image replication's `[Resume Reload (success)][Create
  (primary)]`, where green marks a genuinely different operation. The rule is
  "clearly different", not "always secondary".

### Lists are standard tables

A list of rows on a page is a `registerTable()` table, so that each list has the
same search, sort, column menu, header and scroll box.

A list that the server prints uses `self::listTable()` (`FOGPageRender`), and
`FOGPage::listTable()` from outside a page. `fogStartLists()` starts it on each
page load, so the page needs no script for it. A script that replaces a part of a
page destroys the old table first, and then calls `fogStartLists(root)`.

- The caller escapes `$rows`. `listTable()` escapes the headings.
- A column whose text does not sort by itself (a date, a speed, an address) has
  `data-order` in **every** cell, also an empty one: DataTables reads the first
  row only. When its cells hold markup, every cell also has `data-search` with
  the plain text.

These can be plain: a table with a fixed few label and value rows, a form, a
matrix of checkboxes, a small table in a dialog or in an Overview pane, and a
child row.

A block of code or a command to copy is `FOGPageRender::codeBlock()`, which adds
the Copy button. A page never writes `<pre><code>` by hand
(`tests/code-blocks-have-copy.test.sh`).

A click anywhere on a row selects it. Never add a checkbox column. A row that
opens something has an arrow for it.

**An action on a row is never a button in the row.** It is one button below the
list, for the selected rows (see **Button color and alignment**). These stay in a
row: a link that opens something, the arrows that change an order, the pencil that
edits a cell, and a retry that belongs to one failed run.

- For a list that the server prints, pass `true` as the fourth parameter of
  `listTable()`, only for a user who may do the action. Put the data of a row on
  its `<tr>` with `self::dataAttributes()`, and `self::actionBox()` directly after
  the table.
- `$.registerRowActions()` turns the buttons on and off, with their hints. It
  leaves out a selected row that a search hides.
- `$.postForRows()` sends one request for each row, one after another, and shows
  one message at the end. Its texts come from `self::runTexts()`.

### Create-and-associate on association tabs

Any tab that associates a thing should also let you *create* that thing without
leaving the page. `FOGPage::renderAssocCreate()` owns the button and the modal;
it is public static and takes the owner id as a parameter, so **plugin hooks
injecting a tab via `PLUGINS_INJECT_TABDATA` call the same helper** rather than
hand-rolling markup the shared JS then has to guess at.

The modal ships empty and the browser fetches the real form from
`?node={createNode}&sub=addModal`, so the fields can never drift from the create
page's own. The button is suppressed unless the user holds `{node}.create` —
which means a plugin **must** register its permissions via
`PERMISSION_REGISTRY_DATA` or the button is invisible to everyone but a `*`
holder.

Two JS entry points, by tab shape:

| Tab shape | Wire with | Associates by |
|---|---|---|
| Association grid | `$.registerCreateAndAssociate(slug, table)` | POSTing `additems[]` |
| Single dropdown | `$.registerSelectTab({slug, send, node})` | selecting the new option, then clicking the tab's own Update |

**Trap:** the single-dropdown plugin tabs wrap their card in a `<form>`. The
create modal contains its own `<form>`, and nested forms are invalid — the
browser drops the inner one and the create posts nothing. Echo `$createModal`
*after* `</form>`, not in the card-footer. Grid tabs have no wrapping form, so
the footer is fine there.

Pass the optional 5th `$noun` argument whenever `ucfirst($node)` would read
badly — `ou` and `windowskey` become "Ou" and "Windowskey" without it.

---

## Key Files

| File | Purpose |
|------|---------|
| `packages/web/commons/init.php` | Autoloader, session config, `Initiator` class |
| `packages/web/commons/base.inc.php` | Security headers, output buffering setup |
| `packages/web/commons/schema.php` | DB schema steps 1 to 570, frozen |
| `packages/web/commons/schema-named.php` | Schema steps after 570, by ID (ADR 0064). Frozen (#3193) |
| `packages/web/commons/schema-named/` | Every new schema step, one file per step: `<id>.php` (#3193) |
| `packages/web/src/Base/FOGBase.php` | Root of the class hierarchy (~2900 lines) |
| `packages/web/src/Base/LoadGlobals.php` | Bootstraps all global singletons |
| `packages/web/commons/config.class.php` | **Not in git** — generated by the installer, beside `fogpaths.php`. Was `lib/fog/config.class.php`; that directory is gone |

---

## What NOT to Do

- Do not add `declare(strict_types=1)` to files that don't already have it
- Do not call `getClass()` with a string literal -- write `new ClassName()`; `tests/getclass-literals.test.php` refuses it
- Do not use raw `$_GET`/`$_POST` — use `filter_input()` or the already-sanitized values
- Do not read `$_REQUEST` — use `FOGBase::requestParam()` / `hasRequestParam()` (a credential uses `rawRequestParam()`); `tests/no-raw-request-superglobal.test.php` refuses it
- Do not echo user data without `Initiator::e()`
- Do not remove hooks, events, or plugin integration points without explicit confirmation
- Do not add or change a REST route without checking whether `OpenAPI::document()` still describes it
- Do not touch `config.class.php` — it's generated and excluded from git
- Do not change existing `$databaseFields` key names without understanding the ORM impact

---

## Agent skills

### Issue tracker

Issues live in GitHub Issues at `FOGProject/fogproject`. See `docs/agents/issue-tracker.md`.

### Triage labels

Canonical labels: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: `CONTEXT.md` and `docs/adr/` at the repo root.
`CONTEXT.md` is the glossary and nothing else -- no implementation detail, no
decisions. A decision that is hard to reverse, surprising without context, and
the result of a real trade-off gets an ADR instead.
