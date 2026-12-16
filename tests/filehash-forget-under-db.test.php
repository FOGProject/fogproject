<?php
/**
 * FileHashManager::forgetUnder() drops a path and what is below it (#3007).
 *
 * FileDeleter removes an image directory or a file, and the fileHashes rows of
 * that path must go with it. This runs the real manager and the real
 * FileHashCache wrapper against a scratch database and asserts:
 *
 *  - the path itself and every row below it are gone for that node;
 *  - a sibling that only shares the text prefix (/images/test2) stays;
 *  - a % in a stored path is not a wildcard, so it never widens the match;
 *  - another node's row of the same path stays;
 *  - an empty path and / delete nothing.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/filehash-forget-under-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP filehash forgetUnder DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('filehash-under');
$t = new FogChecks();

/**
 * Seed the fileHashes rows the checks read.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function fhSeed(\PDO $pdo)
{
    $pdo->exec('DELETE FROM `fileHashes`');
    $rows = [
        [1, '/images/test/a'],
        [1, '/images/test/sub/b'],
        [1, '/images/test'],
        [1, '/images/test2/c'],
        [1, '/images/te%t/d'],
        [2, '/images/test/a'],
        // Another image whose folder differs only in case: the table's
        // collation ignores case, so a plain = or LIKE would take it.
        [1, '/images/TEST/e'],
        [1, '/images/TEST'],
    ];
    $st = $pdo->prepare(
        'INSERT INTO `fileHashes` (`fhNodeID`,`fhPath`,`fhPathHash`,`fhSize`,'
        . '`fhMtime`,`fhCtime`,`fhSha256`,`fhHashedAt`)'
        . " VALUES (?,?,?,1,1,1,'x','2000-01-01 00:00:00')"
    );
    foreach ($rows as $row) {
        $st->execute([$row[0], $row[1], hash('sha256', $row[1])]);
    }
}

/**
 * The remaining rows as "node path" strings, sorted.
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function fhLeft(\PDO $pdo)
{
    $left = [];
    foreach ($pdo->query('SELECT `fhNodeID`,`fhPath` FROM `fileHashes`') as $row) {
        $left[] = $row['fhNodeID'] . ' ' . $row['fhPath'];
    }
    sort($left);
    return $left;
}

fhSeed($pdo);
$n = \FOG\Service\FileHashCache::forgetUnder(1, '/images/test/');
$t->check('(a) three rows are reported deleted', 3 === $n);
$t->check(
    '(a) only the path, its children and its own node go',
    [
        '1 /images/TEST',
        '1 /images/TEST/e',
        '1 /images/te%t/d',
        '1 /images/test2/c',
        '2 /images/test/a',
    ] === fhLeft($pdo)
);

fhSeed($pdo);
// '/images/te%t' unescaped would also match /images/test/... and /images/test2.
$n = \FOG\Service\FileHashCache::forgetUnder(1, '/images/te%t');
$t->check('(b) a % in the path deletes only its own child', 1 === $n && 7 === count(fhLeft($pdo)));

fhSeed($pdo);
$t->check('(c) / deletes nothing', 0 === \FOG\Service\FileHashCache::forgetUnder(1, '/') && 8 === count(fhLeft($pdo)));
$t->check('(c) an empty path deletes nothing', 0 === \FOG\Service\FileHashCache::forgetUnder(1, '') && 8 === count(fhLeft($pdo)));

$t->finish();
