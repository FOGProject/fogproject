# Reverting a 1.6 upgrade back to 1.5

> For an update that stayed on 1.6, see **Going back from a 1.6 → 1.6 update**
> at the end of this document; `revertfog.sh` refuses a 1.6-era dump by design.

`bin/revertfog.sh` puts a server that upgraded to 1.6 back onto its pre-upgrade
1.5 database, web tree and FOS kernels. It restores **data**, not code: the last
thing it prints is a reminder to re-run `bin/installfog.sh` from a 1.5 checkout,
which is what rebuilds the vhost, TFTP tree and services against 1.5.

```
bin/revertfog.sh --list        # what is stored, and why anything is unusable
bin/revertfog.sh --dry-run     # every check, every action, nothing changed
bin/revertfog.sh               # do it, with a confirmation prompt
bin/revertfog.sh --yes         # do it unattended
```

**The 1.5 backups do not stay forever.** An install that succeeds ends with
`pruneInstallBackups()` (#3796). It keeps the 3 most recent database dumps and
the 3 most recent web copies, and removes the older ones. A run that installs
the same version again makes a new dump. So does a run that fails after the
dump. The 1.5 dump goes when there are three newer dumps. The 1.5 web copy goes
when there are three newer web copies. `revertfog.sh` then says that it found
none. Copy both to another folder to keep them longer. The web copy of a run
that stopped is the exception: it is never removed and does not count (#3824).

## What it does, in order

Every precondition is checked **before** the first destructive act, so the
script can never stop a daemon or drop a table and only then discover there is
nothing to restore.

| # | Step | Skippable |
|---|---|---|
| 1 | Dump the current 1.6 database to `fog_sql_pre-revert_*.sql` | only if `mysqldump` is missing |
| 2 | Stop the FOG daemons (`stopInitScript`, so systemd and OpenRC alike) | no |
| 3 | Drop every table in the FOG database and restore the 1.5 dump | **no — this is the hard precondition** |
| 4 | Move the 1.6 web tree aside and restore the 1.5 one | yes, reported |
| 5 | Append the pre-GH-1120 key spellings to `.fogsettings` | yes, reported |
| 6 | Restore FOS kernels via `bin/restorekernel.sh --generation 1` | yes, reported |
| 7 | Remove the code folder of the root daemons (`/opt/fog/lib/web`, [ADR 0069](../adr/0069-the-services-of-root-run-a-copy-of-the-code.md)) and write the `etc/config.php` of 1.5 | reported on failure |

The daemons stay stopped. The daemon scripts on the server are still those of
1.6, which cannot load a 1.5 web tree. `bin/installfog.sh` from the 1.5 checkout
replaces them and starts them.

Nothing else is deleted: the copy in step 7 is built from the installer's
source, and holds nothing of yours. The 1.6 web tree is **moved** to
`fog_web_pre-revert_<timestamp>`, `.fogsettings` is copied to
`.fogsettings.pre-revert_<timestamp>` before a line is appended, and the 1.6
database is dumped before it is dropped.

## The three cases

**1. Clean revert after a successful upgrade.** Everything is present, every
step runs.

**2. Revert after an upgrade that failed partway.** This is the case the script
exists for. The schema updater does `break 2` on the first hard failure and
still stamps the version it reached, so the database is a valid but
half-migrated one and the web tree has already been replaced. Nothing in the
script requires a consistent schema: it drops the tables it finds and restores
the dump over the top, so a database stopped at step N of the remaining steps
reverts exactly like a complete one.

**3. No dump present.** `backupDB()` has silently skipped in the field before
(GH-314, and GH-1146 where a symlinked webroot meant it never ran). The
installer also removes the 1.5 dump when there are three newer ones. With no
usable dump the script **refuses and does nothing** — no daemon stopped, no
table dropped, no directory moved. It prints where it looked and, if candidate
files were found, why each was rejected.

## How it decides a dump is 1.5-era

Neither of the two obvious tests works, and both look like they should.

**The filename lies.** `backupDB()` names the file
`fog_sql_${version}_<timestamp>.sql`, and `$version` is read out of the
*checkout being installed* (`bin/installfog.sh`, the awk over
`packages/web/commons/version.php`). The pre-upgrade dump taken on the way to
1.6 therefore carries a **1.6 version in its name and a 1.5 database in its
body**. The filename is used to order candidates, newest first, and for nothing
else.

**The schema number does not separate the branches.** `schemaVersion`.`vValue`
is a count of applied elements of `$this->schema`, and the ranges overlap in
both directions:

- a fully patched 1.5.10 arrives carrying **287** — `count($this->schema)` on
  `dev-branch`, which is what `FOG_SCHEMA` equals there;
- working-1.6 counts 398 (`packages/web/src/Base/System.php`, `FOG_SCHEMA`),
  but a 1.6 upgrade that died early sits *below* 287.

There is no "1.6 range" to test against. See `SchemaReconciler`'s docstring for
the same fact from the other direction: the two branches fill the same schema
positions with different migrations, which is why that class exists at all.
`revertfog.sh` **reports** the count (it belongs in a bug report) and does not
gate on it.

**What actually separates them is structure only 1.6 creates.** The branches
share every schema position up to 263 and diverge from 264 on, so the earliest
trace a 1.6 upgrade can leave is step 264's `groups`.`groupInit`. A dump is
rejected if it carries any of:

- a 1.6-only table: `userAuths`, `roles`, `sites`, `userPrefs`, `savedFilters`,
  `savedFilterUserAssoc`;
- a 1.6-only column: `groupInit`, `pIcon`, `pDescription`, `msShutdown`;
- any `CONSTRAINT ... FOREIGN KEY` — 1.5 declares none, they arrived with
  ADR 0031.

It is also rejected if it is empty, has no `schemaVersion` table (not a FOG
dump), or is missing mysqldump-php's closing statement block (truncated).

A 1.6 database that died *before* step 264 has none of these markers and is
accepted — correctly, because such a database is structurally a 1.5 one. That
is the only residual ambiguity and it is benign by construction.

`--dump <path>` picks a specific file but is checked identically. **There is no
`--force`.** A 1.6 dump restored onto 1.5 code is a server that boots to a
schema page it can never satisfy.

The web-tree backup is checked the same way and for the same reason. The
directory name carries the version being *installed*, so it does not say what
the copy holds. A second `installfog.sh` run renames a copy of another release
after its own version (GH-2000). The backup of a run that stopped gets a dated
name, and FOG does not delete it (GH-3824). Both names still match
`fog_web_*.BACKUP`. A server upgraded before that change may hold
only the 1.6 copy. A backup counts as 1.5 only if it has
`lib/fog/system.class.php` and no `src/Base/System.php`.

## Why there is no down-migration, and why nobody should propose one

Walking `commons/schema.php` backwards cannot work:

- **Steps are lossy by design.** Step 331 onward moves the site plugin's rows
  into core's `sites` and then drops `site`, `siteHostAssoc`, `siteUserAssoc`,
  `siteGroupAssoc` and `siteUserGroupAssoc`. Nothing records what was in them,
  so "undo" has nothing to read.
- **A step is a position, not an identity.** `vValue` is a count, and
  working-1.6 and dev-branch fill the same positions with different migrations
  from index 264 on. "Undo step 270" names two different migrations depending
  on which branch you ask.
- **The dump already covers everything a down-migration would**, including the
  rows, which no schema walk restores — at a fraction of the cost.

## What an admin must do BEFORE upgrading

The revert is only possible because of things that happen during the upgrade
itself. Check these first, and stop if any is missing.

1. **Confirm the pre-upgrade dump was written.** `backupDB()` prints
   `Backing up database....Done`. `Skipped` means there were no tables to dump;
   `Failed` means there is **no dump to roll back to**, and the installer says
   so and asks before continuing. Do not press Enter past that.
2. **Confirm it landed.** `ls -lt $DB_backup_path/fogDBbackups/` — the newest
   `fog_sql_*.sql` should be from this run and should not be zero bytes.
   `bin/revertfog.sh --list` answers the stronger question of whether it is
   restorable.
3. **Do not re-run `installfog.sh` after a failed upgrade before reverting.**
   Each run adds a 1.6-era dump. The script still picks the newest *usable*
   one, not simply the newest. But a run that succeeds keeps only the 3 most
   recent dumps, so three more runs can remove the 1.5 one. Nothing else on the
   server holds that database.
4. **Keep a 1.5 checkout.** `revertfog.sh` restores data; only 1.5's own
   `installfog.sh` puts 1.5 code back in service.
5. **Take your own backup as well.** `DB_backup_path` defaults to `/home/`, on
   the same machine and often the same disk as the database it is protecting.

## Going back from a 1.6 → 1.6 update: `bin/revertupdate.sh`

`revertfog.sh` is the 1.5 crossing and refuses a 1.6-era dump on purpose.
An update that stayed on 1.6 and then turned out to be broken -- or failed
after `updateDB()` had already migrated the schema -- is `bin/revertupdate.sh`
(GH-1659). It reads two things the update already recorded and surfaces them
on demand rather than only from the installer's failure trap:

| record | written by | used for |
|---|---|---|
| `FOG_last_good_commit` in `.fogsettings` | `markInstallCommit()`, on every completed install | `--checkout` |
| `fog_sql_<ver>_<ts>.sql` under `${DB_backup_path}/fogDBbackups/` | `backupDB()`, immediately before the migration | `--restore-db` |

Run with no action it **reports and changes nothing**: where the checkout is
against where the last completed install ran from, what schema the database
is on, and for each dump on disk whether it fits the code checked out now,
the code the record names, or neither.

The proof between a dump and the database is a different one from
`_dumpNotFifteenReason()`: not "is this dump 1.5" but **"does this dump's
`schemaVersion` row equal the `FOG_SCHEMA` of the code that is checked out"**.
Both numbers are readable without touching the database -- the row from the
dump, the constant from `git show <commit>:packages/web/src/Base/System.php` --
so a mismatch is refused before anything is connected to, stopped or dropped.
Since #2894 both sides also carry the named schema steps, as
`570+gh1-a,gh2-b`: the IDs in that commit's `commons/schema-named.php` and `commons/schema-named/` (#3193), and
the dump's `schemaNamedSteps` rows. A named step never moves the number, so
the number alone would match a dump taken after another line's step ran.
That is also the recovery for an update refused because the database holds a
step the new line does not carry: restore a dump from before that step ran.
That is what stops the script creating the state it exists to undo: old code
at a newer schema, or new code at an older one. `--checkout` first, then
`--restore-db`, or both flags together, is the order that makes a
pre-migration dump fit.

`--restore-db` takes its own safety dump first (`fog_sql_prerevert_<ts>.sql`,
beside the others), stops the daemons, drops the tables by name and restores.
Neither action touches the deployed web tree: re-running `installfog.sh` from
the checked-out code is what puts it back in service, and the script says so.
`tests/revertupdate.test.sh` pins the refusals, the order, and that a refusal
invokes nothing.

## Related

- `bin/revertupdate.sh` — the 1.6 → 1.6 way back, above.
- `bin/restorekernel.sh` — the FOS kernel/init generations, reused as step 6.
- `docs/development/upgrade-rehearsal.md` — rehearsing the upgrade before you
  run it for real.
- `docs/SUPPORTED_CUSTOMIZATIONS.md` — what survives an install either way.
