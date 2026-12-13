<?php
/**
 * Every tag on a sync item edit input names the column the input writes
 * (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time, with
 * the enabled and replicate boxes checked and unchecked:
 *
 * - the General form as rendered writes nothing;
 * - each declared element, changed alone, writes exactly its column;
 * - a built-in item renders its name and path with no name attribute and no
 *   declaration, so only the two boxes post, and each writes its column;
 * - a stale baseline is refused with a 409 that writes nothing.
 *
 * Sync item has no opt-out. The page reads no write before save().
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_syncpath_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-syncpath-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field syncpath DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('syncpath');
$t = new FogChecks();

/**
 * The real sync item page, stubbed as EfdPageStub says.
 */
class EfyPage extends \FOG\Pages\SyncPathManagement
{
    use EfdPageStub;
}

// A custom item.
$cfg = [
    'label' => 'syncpath',
    'class' => EfyPage::class,
    'node' => 'syncpath',
    'tab' => 'syncpath-general',
    'model' => 'SyncPath',
    'optClass' => 'SyncPath',
    'table' => 'syncPaths',
    'idCol' => 'spID',
    'names' => ['syncpath', 'path', 'isEnabled', 'toReplicate'],
    // The page stores the path in its normal form.
    'known' => ['path' => 'efsync-changed'],
    'conflictKey' => 'path',
    'conflictInput' => 'path',
    'conflictOther' => 'efsync-other',
    'conflictMine' => 'efsync-mine',
    // true: enabled and replicated; false: neither.
    'seed' => function (\PDO $pdo, $checked) {
        $pdo->exec('DELETE FROM `syncPaths`');
        $q = $pdo->prepare(
            'INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`, `spIsEnabled`, `spToReplicate`)'
            . " VALUES (1, 'efsync', 'efsync', ?, ?)"
        );
        $q->execute([$checked ? 1 : 0, $checked ? 1 : 0]);
    }
];
efdGeneralChecks($t, $pdo, $cfg);

// A built-in item (its path is a script store root): no name, no path inputs.
$builtin = [
    'label' => 'syncpath built-in',
    'names' => ['isEnabled', 'toReplicate'],
    'seed' => function (\PDO $pdo, $checked) {
        $pdo->exec('DELETE FROM `syncPaths`');
        $q = $pdo->prepare(
            'INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`, `spIsEnabled`, `spToReplicate`)'
            . " VALUES (1, 'Post Download', 'postdownloadscripts', ?, ?)"
        );
        $q->execute([$checked ? 1 : 0, $checked ? 1 : 0]);
    }
] + $cfg;
efdGeneralChecks($t, $pdo, $builtin);

// A stale baseline: another admin changes the path, this user changes it too.
// The save is refused and nothing is written. The form holds no secret.
efdConflictChecks($t, $cfg, efdStaleConflict($pdo, $cfg));

$t->finish();
