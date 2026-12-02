<?php
/**
 * The base folder of a sync path (#2336 step 1, schema step 505).
 *
 * ssl/CA moves from the snapin replicator onto the Storage Sync model. It
 * lives under a node's snapinpath, so a sync path now names the node path
 * field it is relative to (spBase). This pins the schema step and its seed,
 * the manifest, the model's list of bases, and the two refusals in save():
 * a base outside the list, and a changed base.
 *
 * Usage: php tests/syncpath-base.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('syncpath-base');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();
$root = dirname(__DIR__);
$web = $root . '/packages/web';

// ---------------------------------------------------------------------------
// Schema step 505 and FOG_SCHEMA.
// ---------------------------------------------------------------------------
$schema = (string)file_get_contents($web . '/commons/schema.php');
$system = (string)file_get_contents($web . '/src/Base/System.php');
preg_match_all('/^\/\/ (\d+)$/m', $schema, $labels);
$highest = max(array_map('intval', $labels[1]));
$t->check(
    'FOG_SCHEMA is the highest step label of schema.php, and that step is 505 or later',
    1 === preg_match("/define\\('FOG_SCHEMA', $highest\\);/", $system) && $highest >= 505
);
$t->check(
    'step 505 exists once',
    1 === preg_match_all('/^\/\/ 505$/m', $schema)
);
$step = [];
if (preg_match('/\n\/\/ 505\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    $step = eval('return ' . $m[1] . ';');
}
$t->check(
    'step 505 has three statements: the column, the seed row, the association',
    3 === count($step)
);
$t->check(
    'the column is spBase varchar(16) NOT NULL DEFAULT ftppath, so the rows of step 502 stay on ftppath',
    "ALTER TABLE `syncPaths` ADD COLUMN `spBase` varchar(16) NOT NULL DEFAULT 'ftppath'"
        === ($step[0] ?? '')
);
$seed = $step[1] ?? '';
$t->check(
    'the seed is SSL CA certificate, ssl/CA, base snapinpath, enabled, replicate on, deleteOnTarget 0',
    0 === strpos($seed, 'INSERT IGNORE INTO `syncPaths`')
        && false !== strpos($seed, "('SSL CA certificate','ssl/CA','snapinpath',1,1,0)")
        && false !== strpos($seed, '`spBase`')
);
$assoc = $step[2] ?? '';
$t->check(
    'the seed belongs to the lowest storage group only, as primary, and to no group when there is none',
    0 === strpos($assoc, 'INSERT IGNORE INTO `syncPathGroupAssoc`')
        && false !== strpos($assoc, 'MIN(`ngID`)')
        && false !== strpos($assoc, '`g`.`firstGroup` IS NOT NULL')
        && false !== strpos($assoc, ',1 FROM `syncPaths`')
        && false !== strpos($assoc, "`sp`.`spPath` = 'ssl/CA'")
);

// ---------------------------------------------------------------------------
// The manifest and the model.
// ---------------------------------------------------------------------------
$manifest = require $web . '/commons/schema-expected.php';
$tables = $manifest['tables'] ?? $manifest;
$t->check(
    'the manifest declares syncPaths.spBase',
    "varchar(16) NOT NULL DEFAULT 'ftppath'"
        === ($tables['syncPaths']['columns']['spBase'] ?? null)
        && false !== strpos(
            (string)($tables['syncPaths']['create'] ?? ''),
            "`spBase` varchar(16) NOT NULL DEFAULT 'ftppath'"
        )
);
$t->check(
    'SyncPath maps base to spBase',
    'spBase' === ((new \ReflectionClass('FOG\Items\SyncPath'))
        ->getDefaultProperties()['databaseFields']['base'] ?? null)
);
$t->check(
    'the bases are ftppath and snapinpath, and no other',
    ['ftppath', 'snapinpath']
        === (new \ReflectionClassConstant('FOG\Items\SyncPath', 'BASES'))->getValue()
);

// ---------------------------------------------------------------------------
// save() refuses a base outside the list and a changed base. Row 9 of
// syncPaths is ssl/CA on snapinpath; nothing may be written on a refusal.
// ---------------------------------------------------------------------------
$db->responder = function ($sql) {
    if (preg_match('/FROM `syncPaths`\s+WHERE `spID`/', $sql)) {
        return [
            'spID' => 9,
            'spName' => 'SSL CA certificate',
            'spPath' => 'ssl/CA',
            'spIsEnabled' => 1,
            'spToReplicate' => 1,
            'spDeleteOnTarget' => 0,
            'spCreatedTime' => '2026-12-02 00:00:00',
            'spCreatedBy' => '',
            'spBase' => 'snapinpath',
        ];
    }
    return null;
};
$refusal = function (callable $save) use ($db) {
    $db->log = [];
    try {
        $save();
        $message = '';
    } catch (\InvalidArgumentException $e) {
        $message = $e->getMessage();
    }
    $wrote = (bool)preg_grep('/^\s*(INSERT|UPDATE|REPLACE)\b.*syncPaths/is', $db->log);
    return $wrote ? 'wrote' : $message;
};
$t->check(
    'save() refuses a base that is not in the list',
    false !== strpos(
        $refusal(function () {
            (new FOG\Items\SyncPath(9))->set('base', '../etc')->save();
        }),
        'not valid'
    )
);
$t->check(
    'save() refuses an empty base',
    false !== strpos(
        $refusal(function () {
            (new FOG\Items\SyncPath(9))->set('base', '')->save();
        }),
        'not valid'
    )
);
$t->check(
    'save() refuses to change the base to another one of the list',
    false !== strpos(
        $refusal(function () {
            (new FOG\Items\SyncPath(9))->set('base', 'ftppath')->save();
        }),
        'cannot be changed'
    )
);
$t->check(
    'save() with the base unchanged reaches the write',
    'wrote' === $refusal(function () {
        (new FOG\Items\SyncPath(9))->set('isEnabled', 0)->save();
    })
);
$t->check(
    'the list labels the two bases',
    'Snapin folder' === FOG\Items\SyncPath::baseLabel('snapinpath')
        && 'Storage folder' === FOG\Items\SyncPath::baseLabel('ftppath')
);
$t->check(
    'a value outside the list is labelled invalid, never as the storage folder',
    'Not a valid folder' === FOG\Items\SyncPath::baseLabel('bogus')
        && 'Not a valid folder' === FOG\Items\SyncPath::baseLabel('')
);
// save() reads the stored row once for the path and the base together.
$loaded = new FOG\Items\SyncPath(9);
$loaded->set('base', 'ftppath');
$db->log = [];
try {
    $loaded->save();
} catch (\InvalidArgumentException $e) {
    // the refusal under test
}
$t->check(
    'save() loads the stored row once',
    1 === count(preg_grep('/FROM `syncPaths`\s+WHERE `spID`/', $db->log))
);

$t->finish();
