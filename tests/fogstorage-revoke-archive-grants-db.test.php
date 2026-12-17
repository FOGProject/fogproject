<?php
/**
 * The installer's REVOKE logic leaves the fogstorage account with SELECT only
 * (#2974, #2988).
 *
 * Builds a scratch database and a scratch user in the shape fogstorage had
 * before #2988: SELECT on the whole database, the five #2964 column-level and
 * table-level grants, one older table-level form, and the INSERT,UPDATE
 * (INSERT,UPDATE,DELETE on multicastSessionsAssoc) grants on the fourteen node
 * tables. Then it runs the installer's own shell functions
 * fogstorageStaleGrantRevokes and fogstorageHasSelect (lib/common/functions.sh,
 * extracted and run in bash) on the user's SHOW GRANTS output and runs the
 * statements it prints.
 *
 * Requires: the account ends as USAGE and SELECT on the database; the
 * installer's skip test then holds; a second run prints no REVOKE and so
 * raises no error (1147 or 1141 is what a REVOKE of a right not held raises);
 * another user's grants on the same database are unchanged. An account with
 * SELECT,INSERT,UPDATE on the whole database, and one with ALL PRIVILEGES (and
 * one with a grant option), also end as USAGE and SELECT, and a second run is
 * a no-op.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS), an account that may
 * create users and grant. Skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' FOG_TEST_USER=root \
 *        php tests/fogstorage-revoke-archive-grants-db.test.php
 */

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP fogstorage revoke: FOG_TEST_DSN not set\n";
    exit(0);
}

$fails = [];
$check = function ($label, $ok) use (&$fails) {
    if ($ok) {
        echo "  ok    $label\n";
    } else {
        echo "  FAIL  $label\n";
        $fails[] = $label;
    }
};

$funcs = file_get_contents(dirname(__DIR__) . '/lib/common/functions.sh');
if (false === $funcs
    || !preg_match('#^fogstorageStaleGrantTables\(\) \{.*?\n\}$#ms', $funcs, $tm)
    || !preg_match('#^fogstorageStaleGrantRevokes\(\) \{.*?\n\}$#ms', $funcs, $fm)
    || !preg_match('#^fogstorageHasSelect\(\) \{.*?\n\}$#ms', $funcs, $hm)
) {
    fwrite(STDERR, "FAIL: cannot extract fogstorageStaleGrantRevokes from functions.sh\n");
    exit(1);
}
$fnFile = '';

$db = 'fog_fsrevoke_' . getmypid();
$user = 'fsrv_' . getmypid();
$acct = "'$user'@'%'";

/**
 * The statements the installer function prints for these SHOW GRANTS lines.
 * The scratch user stands in for fogstorage in the printed text.
 */
$revokes = function (array $lines) use (&$fnFile, $db, $user) {
    $p = proc_open(
        ['bash', '-c', 'source "$1"; fogstorageStaleGrantRevokes "$2"', '_', $fnFile, $db],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    // SHOW GRANTS names the scratch user; the function matches fogstorage.
    fwrite($pipes[0], str_replace("`$user`@", '`fogstorage`@', implode("\n", $lines)) . "\n");
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    proc_close($p);
    if ('' !== $err) {
        fwrite(STDERR, $err);
    }
    $out = str_replace("'fogstorage'@'%'", "'$user'@'%'", $out);
    return array_values(array_filter(explode("\n", (string) $out), function ($l) {
        return '' !== $l;
    }));
};
/**
 * Does the installer's fogstorageHasSelect() say the grants hold SELECT on
 * the whole database?
 */
$hasSelect = function (array $lines) use (&$fnFile, $db, $user) {
    $p = proc_open(
        ['bash', '-c', 'source "$1"; fogstorageHasSelect "$2"', '_', $fnFile, $db],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    fwrite($pipes[0], str_replace("`$user`@", '`fogstorage`@', implode("\n", $lines)) . "\n");
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    return 0 === proc_close($p);
};
$grants = function (PDO $pdo) use ($acct) {
    return $pdo->query("SHOW GRANTS FOR $acct")->fetchAll(\PDO::FETCH_COLUMN);
};
$mentions = function (array $lines, $table) {
    foreach ($lines as $l) {
        if (false !== stripos($l, '.`' . $table . '`')) {
            return true;
        }
    }
    return false;
};

$pdo = null;
try {
    $fnFile = tempnam(sys_get_temp_dir(), 'fsrevoke');
    file_put_contents($fnFile, $tm[0] . "\n" . $fm[0] . "\n" . $hm[0] . "\n");
    $pdo = new \PDO($dsn, getenv('FOG_TEST_USER') ?: 'root', getenv('FOG_TEST_PASS') ?: '');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec("DROP DATABASE IF EXISTS `$db`");
    $pdo->exec("DROP USER IF EXISTS $acct");
    $pdo->exec("CREATE DATABASE `$db`");
    // The five #2964 tables, then the fourteen node tables of #2988: every
    // table fogstorage was ever granted write rights on.
    $tables = [
        'imageRestore' => 'irState INT, irMessage INT, irChecked INT',
        'imageArchive' => 'iaState INT, iaBytes INT, iaPendingPath INT',
        'imageArchiveStats' => 'x INT',
        'imageManifestFiles' => 'x INT',
        'images' => 'imageEnabled INT',
    ];
    $nodeTables = [
        'hosts', 'inventory', 'multicastSessions', 'multicastSessionsAssoc', 'nfsGroupMembers',
        'tasks', 'taskStates', 'taskLog', 'snapinTasks', 'snapinJobs', 'imageVerifications',
        'fileHashes', 'syncStates', 'softwareCacheNodes',
    ];
    foreach ($nodeTables as $nt) {
        $tables[$nt] = 'x INT';
    }
    // A table the account never held write rights on: it stays as it is.
    $tables['globalSettings'] = 'x INT';
    foreach ($tables as $t => $cols) {
        $pdo->exec("CREATE TABLE `$db`.`$t` ($cols)");
    }
    $pdo->exec("CREATE USER $acct IDENTIFIED BY 'x'");
    $old = [
        "SELECT ON `$db`.*",
        // The five #2964 grants, as the installer wrote them.
        "UPDATE(irState,irMessage,irChecked) ON `$db`.imageRestore",
        "UPDATE(iaState,iaBytes,iaPendingPath),DELETE ON `$db`.imageArchive",
        "INSERT,DELETE ON `$db`.imageArchiveStats",
        "INSERT,DELETE ON `$db`.imageManifestFiles",
        "UPDATE(imageEnabled) ON `$db`.images",
        // An older table-level form on one of the five.
        "INSERT,UPDATE ON `$db`.imageRestore",
    ];
    // The fourteen node grants of the heredoc before #2988.
    foreach ($nodeTables as $nt) {
        $old[] = ('multicastSessionsAssoc' === $nt ? 'INSERT,UPDATE,DELETE' : 'INSERT,UPDATE') . " ON `$db`.`$nt`";
    }
    foreach ($old as $g) {
        $pdo->exec("GRANT $g TO $acct");
    }
    // From 1.5.8 on, an install granted imagingLog too. ADR 0022 dropped the
    // table, and the grant outlives it: no list can name it, so it must go
    // because it is a table-level right on the main database.
    $pdo->exec("CREATE TABLE `$db`.`imagingLog` (x INT)");
    $pdo->exec("GRANT INSERT,UPDATE ON `$db`.`imagingLog` TO $acct");
    $pdo->exec("DROP TABLE `$db`.`imagingLog`");
    // Another user on another database: nothing here may touch it.
    $other = "'fsrv2_" . getmypid() . "'@'%'";
    $pdo->exec("DROP USER IF EXISTS $other");
    $pdo->exec("CREATE USER $other IDENTIFIED BY 'x'");
    $pdo->exec("GRANT INSERT, UPDATE ON `$db`.`hosts` TO $other");
    $otherBefore = $pdo->query("SHOW GRANTS FOR $other")->fetchAll(\PDO::FETCH_COLUMN);

    $before = $grants($pdo);
    foreach (array_keys($tables) as $t) {
        if ('globalSettings' !== $t) {
            $check("before: $t is granted", $mentions($before, $t));
        }
    }
    $check('before: the account holds SELECT on the whole database', $hasSelect($before));
    $check('before: the dropped imagingLog table is still granted', $mentions($before, 'imagingLog'));

    $stmts = $revokes($before);
    $check('the function prints a REVOKE for each of the 19 tables and imagingLog', count($stmts) >= 20);
    $check('every printed statement is a REVOKE on one of the 19 tables or imagingLog', 0 === count(array_filter(
        $stmts,
        function ($s) use ($tables) {
            return !preg_match('#^REVOKE .* ON `[^`]+`\.`(' . implode('|', array_keys($tables)) . '|imagingLog)` FROM #', $s)
                || preg_match('#`globalSettings`#', $s);
        }
    )));
    foreach ($stmts as $s) {
        $pdo->exec($s);
    }
    $pdo->exec('FLUSH PRIVILEGES');

    $after = $grants($pdo);
    foreach (array_merge(array_keys($tables), ['imagingLog']) as $t) {
        $check("after: SHOW GRANTS no longer lists $t", !$mentions($after, $t));
    }
    // The account ends as USAGE and SELECT on the database: two lines.
    $check('after: the account holds USAGE and SELECT on the whole database only', 2 === count($after)
        && $hasSelect($after)
        && 1 === count(array_filter($after, function ($l) {
            return 0 === strpos($l, 'GRANT USAGE ON *.*');
        })));
    $check('after: the installer would skip (SELECT held, nothing to revoke)', $hasSelect($after) && [] === $revokes($after));
    $check('other users and databases are untouched', $otherBefore === $pdo->query("SHOW GRANTS FOR $other")->fetchAll(\PDO::FETCH_COLUMN));
    $check('a user with no SELECT is told to be granted it', !$hasSelect([
        'GRANT USAGE ON *.* TO `fogstorage`@`%`',
        "GRANT INSERT, UPDATE ON `$db`.`hosts` TO `fogstorage`@`%`",
    ]));
    $check('a SELECT on one table is not SELECT on the database', !$hasSelect([
        "GRANT SELECT ON `$db`.`hosts` TO `fogstorage`@`%`",
    ]));
    $check('a SELECT on another database does not count', !$hasSelect([
        'GRANT SELECT ON `some_other_db`.* TO `fogstorage`@`%`',
    ]));
    $check('a SELECT for another host of the account does not count', !$hasSelect([
        "GRANT SELECT ON `$db`.* TO `fogstorage`@`localhost`",
    ]));
    $check('a column-level SELECT is not SELECT on the database', !$hasSelect([
        "GRANT SELECT (`x`) ON `$db`.* TO `fogstorage`@`%`",
    ]));
    $check('a SELECT in an ANSI_QUOTES grant counts', $hasSelect([
        'GRANT SELECT ON "' . $db . '".* TO "fogstorage"@"%"',
    ]));

    // A second run: the function prints nothing on the post-revoke grants,
    // and what it printed (nothing) runs through the database without error.
    $again = $revokes($after);
    $check('a second run prints no REVOKE', [] === $again);
    $errored = false;
    try {
        $pdo->exec(implode("\n", $again) . "\nFLUSH PRIVILEGES");
    } catch (\PDOException $e) {
        $errored = true;
    }
    $check('a second run raises no error', !$errored);

    // Another database's grant on a table of the same name is not touched.
    $check('a grant on another database is ignored', [] === $revokes([
        'GRANT UPDATE (`imageEnabled`) ON `some_other_db`.`images` TO `fogstorage`@`%`',
        'GRANT SELECT ON `' . $db . '`.* TO `fogstorage`@`%`',
    ]));

    // The REVOKE names 'fogstorage'@'%', so a grant to another host of the
    // account is not matched: it would raise 1141 and re-run on every upgrade.
    $check('a grant to fogstorage@localhost prints nothing', [] === $revokes([
        'GRANT UPDATE (`imageEnabled`) ON `' . $db . '`.`images` TO `fogstorage`@`localhost`',
        "GRANT INSERT, DELETE ON `$db`.`imageArchiveStats` TO 'fogstorage'@'localhost'",
    ]));
    // A table line that holds only the grant option prints as USAGE. REVOKE
    // USAGE removes nothing, so the option is revoked by name, run for real.
    $pdo->exec("GRANT SELECT ON `$db`.`globalSettings` TO $acct WITH GRANT OPTION");
    $pdo->exec("REVOKE SELECT ON `$db`.`globalSettings` FROM $acct");
    $optStmts = $revokes($grants($pdo));
    $check('a grant-option-only table line prints only REVOKE GRANT OPTION', [
        "REVOKE GRANT OPTION ON `$db`.`globalSettings` FROM '$user'@'%' ;",
    ] === $optStmts);
    foreach ($optStmts as $s) {
        $pdo->exec($s);
    }
    $check('after it, SHOW GRANTS no longer lists globalSettings', !$mentions($grants($pdo), 'globalSettings'));
    $check('a grant to fogstorage@% prints the REVOKE', 1 === count($revokes([
        'GRANT UPDATE (`imageEnabled`) ON `' . $db . '`.`images` TO `fogstorage`@`%`',
    ])));
    // Matched, and the grant option goes too: a REVOKE of the rights alone
    // leaves it held.
    $check("a single-quoted grantee 'fogstorage'@'%' is matched", [
        "REVOKE INSERT, DELETE ON `$db`.`imageArchiveStats` FROM '$user'@'%' ;",
        "REVOKE GRANT OPTION ON `$db`.`imageArchiveStats` FROM '$user'@'%' ;",
    ] === $revokes([
        "GRANT INSERT, DELETE ON `$db`.`imageArchiveStats` TO 'fogstorage'@'%' WITH GRANT OPTION",
    ]));

    // ANSI_QUOTES: the server prints double quotes. The REVOKE gets backticks
    // and runs on a server in the default mode.
    $ansi = $revokes([
        'GRANT UPDATE ("imageEnabled") ON "' . $db . '"."images" TO "fogstorage"@"%"',
    ]);
    $check('an ANSI_QUOTES grant prints a REVOKE with backticks', [
        'REVOKE UPDATE (`imageEnabled`) ON `' . $db . '`.`images` FROM \'' . $user . '\'@\'%\' ;',
    ] === $ansi);
    $check('an ANSI_QUOTES grant to another host prints nothing', [] === $revokes([
        'GRANT UPDATE ("imageEnabled") ON "' . $db . '"."images" TO "fogstorage"@"localhost"',
    ]));

    // Write rights on the whole database (db.*): an account with SELECT and
    // more, and one with ALL PRIVILEGES. Both end as USAGE and SELECT.
    $wide = [
        'SELECT,INSERT,UPDATE' => ['SELECT,INSERT,UPDATE ON `' . $db . '`.*'],
        'ALL PRIVILEGES' => ['ALL PRIVILEGES ON `' . $db . '`.*'],
        'ALL PRIVILEGES with grant option' => ['ALL PRIVILEGES ON `' . $db . '`.* WITH GRANT OPTION'],
    ];
    $n = 0;
    foreach ($wide as $label => $list) {
        $n++;
        $name = 'fsrw' . $n . '_' . getmypid();
        $who = "'$name'@'%'";
        $pdo->exec("DROP USER IF EXISTS $who");
        $pdo->exec("CREATE USER $who IDENTIFIED BY 'x'");
        foreach ($list as $g) {
            // WITH GRANT OPTION goes after the TO clause.
            if (false !== strpos($g, ' WITH GRANT OPTION')) {
                $pdo->exec('GRANT ' . str_replace(' WITH GRANT OPTION', '', $g) . " TO $who WITH GRANT OPTION");
            } else {
                $pdo->exec("GRANT $g TO $who");
            }
        }
        $show = static function () use ($pdo, $who) {
            return $pdo->query("SHOW GRANTS FOR $who")->fetchAll(\PDO::FETCH_COLUMN);
        };
        $run = function (array $lines) use (&$fnFile, $db, $name) {
            $p = proc_open(
                ['bash', '-c', 'source "$1"; fogstorageStaleGrantRevokes "$2"', '_', $fnFile, $db],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            fwrite($pipes[0], str_replace("`$name`@", '`fogstorage`@', implode("\n", $lines)) . "\n");
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            proc_close($p);
            $out = str_replace("'fogstorage'@'%'", "'$name'@'%'", $out);
            return array_values(array_filter(explode("\n", (string)$out), static function ($l) {
                return '' !== $l;
            }));
        };
        $before = $show();
        $stmts = $run($before);
        $check("$label on db.*: the function prints a REVOKE, so the installer does not skip", count($stmts) >= 1);
        foreach ($stmts as $s) {
            $pdo->exec($s);
        }
        $pdo->exec('FLUSH PRIVILEGES');
        $after = $show();
        $check(
            "$label on db.*: the account ends as USAGE and SELECT",
            2 === count($after) && 1 === count(array_filter($after, static function ($l) {
                return 0 === strpos($l, 'GRANT USAGE ON *.*') && false === strpos($l, 'GRANT OPTION');
            })) && 1 === count(array_filter($after, static function ($l) use ($db) {
                return 0 === strpos($l, 'GRANT SELECT ON `' . $db . '`.*') && false === strpos($l, 'GRANT OPTION');
            }))
        );
        $check("$label on db.*: a second run is a no-op", [] === $run($after));
        $pdo->exec("DROP USER IF EXISTS $who");
    }
    $check('SELECT alone on db.* prints nothing', [] === $revokes(["GRANT SELECT ON `$db`.* TO `fogstorage`@`%`"]));
    $check('a whole-database right of another host of the account prints nothing', [] === $revokes([
        "GRANT ALL PRIVILEGES ON `$db`.* TO `fogstorage`@`localhost`",
    ]));
    $check('a whole-database right on another database prints nothing', [] === $revokes([
        'GRANT ALL PRIVILEGES ON `some_other_db`.* TO `fogstorage`@`%`',
    ]));
    $check('the other user is still untouched after the whole-database cases', $otherBefore === $pdo->query("SHOW GRANTS FOR $other")->fetchAll(\PDO::FETCH_COLUMN));
} catch (\Throwable $e) {
    $check('no exception: ' . $e->getMessage(), false);
} finally {
    if (null !== $pdo) {
        $pdo->exec("DROP USER IF EXISTS $acct");
        $pdo->exec("DROP USER IF EXISTS 'fsrv2_" . getmypid() . "'@'%'");
        $pdo->exec("DROP DATABASE IF EXISTS `$db`");
    }
    if ('' !== $fnFile && file_exists($fnFile)) {
        unlink($fnFile);
    }
}

if ($fails) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s)\n");
    exit(1);
}
echo "ok: the installer's REVOKE leaves fogstorage with SELECT only, and nothing else changes\n";
exit(0);
