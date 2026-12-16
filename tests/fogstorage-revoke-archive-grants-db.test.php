<?php
/**
 * The installer's REVOKE logic removes the five #2964 archive grants from the
 * fogstorage account and touches nothing else (#2974).
 *
 * Builds a scratch database and a scratch user in the shape fogstorage had
 * after #2964: SELECT on the whole database, per-table INSERT,UPDATE grants on
 * other tables, the five column-level and table-level grants, and one older
 * table-level form. Then it runs the installer's own shell function
 * fogstorageStaleGrantRevokes (lib/common/functions.sh, extracted and run in
 * bash) on the user's SHOW GRANTS output and runs the statements it prints.
 *
 * Requires: SHOW GRANTS lists none of the five tables afterward; SELECT on
 * the database and the other table grants remain; a second run prints no
 * REVOKE and so raises no error (1147 or 1141 is what a REVOKE of a right not
 * held raises).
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
    file_put_contents($fnFile, $tm[0] . "\n" . $fm[0] . "\n");
    $pdo = new \PDO($dsn, getenv('FOG_TEST_USER') ?: 'root', getenv('FOG_TEST_PASS') ?: '');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec("DROP DATABASE IF EXISTS `$db`");
    $pdo->exec("DROP USER IF EXISTS $acct");
    $pdo->exec("CREATE DATABASE `$db`");
    $tables = [
        'imageRestore' => 'irState INT, irMessage INT, irChecked INT',
        'imageArchive' => 'iaState INT, iaBytes INT, iaPendingPath INT',
        'imageArchiveStats' => 'x INT',
        'imageManifestFiles' => 'x INT',
        'images' => 'imageEnabled INT',
        'hosts' => 'x INT',
        'multicastSessionsAssoc' => 'x INT',
    ];
    foreach ($tables as $t => $cols) {
        $pdo->exec("CREATE TABLE `$db`.`$t` ($cols)");
    }
    $pdo->exec("CREATE USER $acct IDENTIFIED BY 'x'");
    foreach ([
        "SELECT ON `$db`.*",
        "INSERT,UPDATE ON `$db`.hosts",
        "INSERT,UPDATE,DELETE ON `$db`.multicastSessionsAssoc",
        // The five #2964 grants, as the installer wrote them.
        "UPDATE(irState,irMessage,irChecked) ON `$db`.imageRestore",
        "UPDATE(iaState,iaBytes,iaPendingPath),DELETE ON `$db`.imageArchive",
        "INSERT,DELETE ON `$db`.imageArchiveStats",
        "INSERT,DELETE ON `$db`.imageManifestFiles",
        "UPDATE(imageEnabled) ON `$db`.images",
        // An older table-level form on one of the five.
        "INSERT,UPDATE ON `$db`.imageRestore",
    ] as $g) {
        $pdo->exec("GRANT $g TO $acct");
    }

    $before = $grants($pdo);
    foreach (array_keys($tables) as $t) {
        $check("before: $t is granted", $mentions($before, $t));
    }

    $stmts = $revokes($before);
    $check('the function prints a REVOKE for each of the five tables', count($stmts) >= 5);
    $check('every printed statement is a REVOKE on one of the five tables', 0 === count(array_filter(
        $stmts,
        function ($s) {
            return !preg_match('#^REVOKE .* ON `[^`]+`\.`(imageRestore|imageArchive|imageArchiveStats|imageManifestFiles|images)` FROM #', $s);
        }
    )));
    foreach ($stmts as $s) {
        $pdo->exec($s);
    }
    $pdo->exec('FLUSH PRIVILEGES');

    $after = $grants($pdo);
    foreach (['imageRestore', 'imageArchive', 'imageArchiveStats', 'imageManifestFiles', 'images'] as $t) {
        $check("after: SHOW GRANTS no longer lists $t", !$mentions($after, $t));
    }
    $check('after: SELECT on the whole database remains', (bool) array_filter(
        $after,
        function ($l) use ($db) {
            return (bool) preg_match('#^GRANT SELECT.* ON `' . preg_quote($db, '#') . '`\.\* TO #', $l);
        }
    ));
    $check('after: the hosts grant remains', $mentions($after, 'hosts'));
    $check('after: the multicastSessionsAssoc grant remains', $mentions($after, 'multicastSessionsAssoc'));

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
    $check('a grant to fogstorage@% prints the REVOKE', 1 === count($revokes([
        'GRANT UPDATE (`imageEnabled`) ON `' . $db . '`.`images` TO `fogstorage`@`%`',
    ])));
    $check("a single-quoted grantee 'fogstorage'@'%' is matched", 1 === count($revokes([
        "GRANT INSERT, DELETE ON `$db`.`imageArchiveStats` TO 'fogstorage'@'%' WITH GRANT OPTION",
    ])));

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
} catch (\Throwable $e) {
    $check('no exception: ' . $e->getMessage(), false);
} finally {
    if (null !== $pdo) {
        $pdo->exec("DROP USER IF EXISTS $acct");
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
echo "ok: the installer's REVOKE removes the five archive grants and nothing else\n";
exit(0);
