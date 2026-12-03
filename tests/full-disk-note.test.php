<?php
/**
 * DatabaseManager::fullDiskNote() names a nearly full filesystem under a
 * local database (forum topic 18345).
 *
 * A full disk stops MariaDB, and FOG then reported only "Connection refused".
 * status/dbrunning.php and the agent API append this note when the database
 * connection fails. This drives the real method with a stubbed space probe,
 * because a CI runner has no full filesystem to point at.
 *
 * Usage: php tests/full-disk-note.test.php
 * Exit status 0 = pass, 1 = fail.
 */
require __DIR__ . '/lib/fog-test-harness.php';
require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';

use FOG\Db\DatabaseManager;

$t = new FogChecks();

$mb = 1000 ** 2;
$gb = 1000 ** 3;
// Each path maps to its free bytes. A path not in the map cannot be read.
$disks = function (array $map) {
    return function ($path) use ($map) {
        return $map[$path] ?? false;
    };
};

$note = DatabaseManager::fullDiskNote(
    $disks(['/var/lib/mysql' => 0, '/' => 0])
);
$t->check(
    'a full datadir filesystem is named',
    false !== strpos(
        $note,
        'the filesystem holding /var/lib/mysql is nearly full (under 1 GB free)'
    )
);
$t->check(
    'the note names only the fixed threshold, never a measurement',
    '1' === preg_replace('/\D/', '', $note)
);

$t->check(
    'under 1 GB free is named',
    '' !== DatabaseManager::fullDiskNote($disks(['/var/lib/mysql' => 500 * $mb]))
);
$t->check(
    'exactly 1 GB free gives no note',
    '' === DatabaseManager::fullDiskNote($disks(['/var/lib/mysql' => $gb]))
);
// The case a percentage got wrong: 1% of a 4 TB image disk is 40 GB, plenty
// for MariaDB, so a database that stopped for another reason must not be
// blamed on the disk.
$t->check(
    '40 GB free on a large disk gives no note',
    '' === DatabaseManager::fullDiskNote(
        $disks(['/var/lib/mysql' => 40 * $gb, '/' => 40 * $gb])
    )
);

$t->check(
    'a separate nearly full / is named when the datadir has room',
    false !== strpos(
        DatabaseManager::fullDiskNote(
            $disks(['/var/lib/mysql' => 40 * $gb, '/' => 100 * $mb])
        ),
        'the filesystem holding / is nearly full'
    )
);

$t->check(
    'a missing datadir falls through to /',
    false !== strpos(
        DatabaseManager::fullDiskNote($disks(['/' => 0])),
        'holding / is nearly full'
    )
);

$t->check(
    'nothing readable gives no note',
    '' === DatabaseManager::fullDiskNote($disks([]))
);

// The default probe runs against this machine: it gives no note, or a
// well-formed one. It guards against the real probe erroring, not the rule.
$real = DatabaseManager::fullDiskNote();
$t->check(
    'the default probe gives no note or a well-formed one',
    '' === $real || 0 === strpos($real, 'the filesystem holding ')
);

// Only a database on this machine can be checked by this machine's disks.
foreach (['', 'localhost', 'p:localhost', '127.0.0.1;port=3306', '::1'] as $h) {
    $t->check("'$h' is a local database host", DatabaseManager::isLocalDatabaseHost($h));
}
foreach (['db.example.com', '10.0.0.5', 'p:10.0.0.5;port=3306'] as $h) {
    $t->check("'$h' is not a local database host", !DatabaseManager::isLocalDatabaseHost($h));
}
// Last, because a constant cannot be undefined: a remote database gets no
// note even when this machine's disk is full.
define('DATABASE_HOST', 'db.example.com');
$t->check(
    'a remote database host gives no note',
    '' === DatabaseManager::fullDiskNote($disks(['/' => 0]))
);

// Both callers append the note only when the database link failed. These two
// pin the wiring in the source, not the output: the output needs Apache with
// an unreachable database, which this test cannot stage. That was checked by
// hand against a real full filesystem when this landed (PR body).
$web = dirname(__DIR__) . '/packages/web/';
$dbrunning = (string)file_get_contents($web . 'status/dbrunning.php');
$t->check(
    'dbrunning.php appends the note when there is no link',
    1 === preg_match(
        '/if \(!\$link\) \{[^}]*DatabaseManager::fullDiskNote\(\)/s',
        $dbrunning
    )
);
$dbm = (string)file_get_contents($web . 'src/Db/DatabaseManager.php');
$t->check(
    'the agent API appends the note to database_unavailable only',
    1 === preg_match(
        "/if \('database_unavailable' === \\\$body\['status'\]\) \{"
            . "[^}]*self::fullDiskNote\(\)/s",
        $dbm
    )
);

$t->finish();
