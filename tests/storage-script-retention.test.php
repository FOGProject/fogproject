<?php
/**
 * The retention sweep ages the script history (#2322 phase 2).
 *
 * Retention::sweep() is run for real against the harness's fake database
 * with an in-memory storageScriptRevisions table. A revision older than
 * FOG_STORAGESCRIPT_HISTORY_RETENTION_DAYS goes and a newer one stays; the
 * audit row is written before the delete; with no audit row nothing is
 * deleted; 0 keeps everything.
 *
 * Usage: php tests/storage-script-retention.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Audit\Retention;

FogTestHarness::boot('storage-script-retention');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$days = '30';
// $fresh() below sets the real rows before each case.
$rows = [['ssrID' => 0, 'ssrCreatedTime' => '2000-01-01 00:00:00']];
$sequence = [''];
$db->responder = function ($sql, $params) use (&$days, &$rows, &$sequence, $db) {
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return [['settingKey' => 'FOG_STORAGESCRIPT_HISTORY_RETENTION_DAYS', 'settingValue' => $days]];
    }
    if (false !== strpos($sql, '`auditLog`') && 0 === strpos($sql, 'INSERT')) {
        $sequence[] = 'audit';
        return null;
    }
    if (false === strpos($sql, '`storageScriptRevisions`')) {
        return null;
    }
    // The fake ages rows by ssrCreatedTime only, so a registry entry that
    // names another column finds nothing.
    $old = array_filter($rows, function ($r) use ($params, $sql) {
        return false !== strpos($sql, '`ssrCreatedTime` < :cutoff')
            && $r['ssrCreatedTime'] < $params[':cutoff']
            && (!isset($params[':maxid']) || $r['ssrID'] <= $params[':maxid']);
    });
    if (0 === strpos($sql, 'SELECT COUNT(*)')) {
        return [
            'c' => count($old),
            'm' => count($old) ? max(array_column($old, 'ssrID')) : null,
        ];
    }
    if (0 === strpos($sql, 'DELETE')) {
        $sequence[] = 'delete';
        $gone = array_column($old, 'ssrID');
        $rows = array_filter($rows, function ($r) use ($gone) {
            return !in_array($r['ssrID'], $gone, true);
        });
        $db->affected = count($gone);
        return [];
    }
    return null;
};

$fresh = function () use (&$rows, &$sequence, $db) {
    $rows = [
        ['ssrID' => 1, 'ssrCreatedTime' => gmdate('Y-m-d H:i:s', time() - 40 * 86400)],
        ['ssrID' => 2, 'ssrCreatedTime' => gmdate('Y-m-d H:i:s', time() - 10 * 86400)],
    ];
    $sequence = [];
    $db->nextInsertId = 1;
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
};

$t->check(
    'the sweep reads the script history from the registry',
    isset(Retention::registry()['storageScriptRevisions'])
);

$fresh();
$out = Retention::sweep();
$t->check(
    'with a 30 day window a 40 day old revision goes and a 10 day old one stays',
    [2] === array_column($rows, 'ssrID') && 1 === ($out['storageScriptRevisions'] ?? null)
);
$t->check(
    'the audit row is written before the delete',
    ['audit', 'delete'] === $sequence
);

$fresh();
$db->nextInsertId = 0;
$out = Retention::sweep();
$t->check(
    'when the audit row cannot be written nothing is deleted',
    2 === count($rows) && false === ($out['storageScriptRevisions'] ?? null)
        && !in_array('delete', $sequence, true)
);

$fresh();
$days = '0';
$out = Retention::sweep();
$t->check(
    '0 keeps everything forever and writes no audit row',
    2 === count($rows) && [] === $sequence && !isset($out['storageScriptRevisions'])
);

$t->finish();
