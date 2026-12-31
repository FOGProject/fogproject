<?php
/**
 * Recently Deleted for iPXE menu items (#2445, unit B).
 *
 * The REAL RecycleBin runs over the harness's fake database, which this
 * test fills with an in-memory pxeMenu, pxeMenuScopes, pxeMenuPasswords and
 * deletedObjects. What it pins:
 *
 *   A  captureMenus(): one row per item, with the pxeMenu row, the scopes and
 *      the password hash as JSON; an unknown id is skipped; a failed read
 *      throws and leaves no copy; it writes no audit row, because the delete
 *      has not happened yet; recordDeleted() writes ipxemenu.deleted
 *   B  listMenus(): newest first, and never the snapshot or the hash
 *   C  restore(): the original id, scopes and password come back and the
 *      copy goes; it refuses on a name clash, a taken id, a missing parent
 *      and a missing network, and writes nothing then; the default rule;
 *      a password set by a user who is gone; a failed write rolls back
 *   D  purge() and discard()
 *   E  the delete paths: Route::deletemass() copies at depth 0 and not at
 *      depth > 0, and takes the copy out again when the delete fails;
 *      IpxeManagement::delete() copies after its checks and discards on
 *      IPXE_DELETE_FAIL
 *   F  the registry, the setting and the permission map
 *
 * DB-free: the harness's fake connection answers the tables.
 *
 * Usage: php tests/recycle-bin.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('recycle-bin');
$db = FogTestHarness::fakeDb();

use FOG\Audit\Retention;
use FOG\Auth\Authorization;
use FOG\Items\RecycleBin;
use FOG\Router\Route;

$t = new FogChecks();
$root = dirname(__DIR__);

/**
 * The fake tables, in memory.
 */
class BinWorld
{
    /** @var array pxeID => pxeMenu row */
    public $menu = [];
    /** @var array [menuID, scopeID] pairs */
    public $limits = [];
    /** @var array menuID => [pmpHash, pmpSetBy, pmpSetAt] */
    public $passwords = [];
    /** @var int[] the networkScopes ids that exist */
    public $networks = [];
    /** @var int[] the ids in $networks whose scope has no network (#3688) */
    public $noNetwork = [];
    /** @var array uId => uName */
    public $users = [];
    /** @var array doID => deletedObjects row */
    public $bin = [];
    /** @var int the last doID */
    public $lastDoID = 0;
    /** @var array the bound values of each audit row */
    public $audits = [];
    /** @var array every statement, in order */
    public $sql = [];
    /** @var string|null a statement prefix the database refuses */
    public $refuse = null;
    /** @var int the MySQL error code of that refusal */
    public $refuseCode = 1064;
    /** @var array a saved copy of the tables, for ROLLBACK */
    public $saved = null;
    /** @var int[] the ids a Route delete matches */
    public $matched = [];
}
$world = new BinWorld();

$db->responder = function ($sql, $p) use ($world, $db) {
    $p = (array)$p;
    $flat = preg_replace('/\s+/', ' ', trim($sql));
    $world->sql[] = $flat;
    // PDODB clears the last error at each statement; the fake does not.
    $db->error = false;
    $db->errorCode = false;
    if (null !== $world->refuse && 0 === strpos($flat, $world->refuse)) {
        $db->error = 'simulated refusal';
        $db->errorCode = $world->refuseCode;
        return [];
    }
    if ('START TRANSACTION' === $flat) {
        $world->saved = [
            $world->menu, $world->limits, $world->passwords, $world->bin
        ];
        return [];
    }
    if ('ROLLBACK' === $flat && null !== $world->saved) {
        list($world->menu, $world->limits, $world->passwords, $world->bin)
            = $world->saved;
        return [];
    }
    if (false !== strpos($flat, 'INSERT INTO `auditLog`')) {
        $world->audits[] = $p;
        return [];
    }
    if (0 === strpos($flat, 'SELECT * FROM `pxeMenu` WHERE `pxeID` = :id')) {
        $r = $world->menu[(int)$p[':id']] ?? null;
        return null === $r ? [] : [$r];
    }
    // PXEMenuOptions::load(), for the audit row's label.
    if (false !== strpos($flat, 'SELECT `pxeMenu`.* FROM')) {
        return $world->menu[(int)reset($p)] ?? [];
    }
    if (0 === strpos($flat, 'SELECT `pmsScopeID` FROM `pxeMenuScopes`')
        || 0 === strpos($flat, 'SELECT * FROM `pxeMenuScopes`')
    ) {
        $out = [];
        foreach ($world->limits as $pair) {
            if ($pair[0] === (int)reset($p)) {
                $out[] = ['pmsMenuID' => $pair[0], 'pmsScopeID' => $pair[1]];
            }
        }
        return $out;
    }
    if (0 === strpos($flat, 'SELECT `pmpHash`,`pmpSetBy`,`pmpSetAt` FROM')
        || 0 === strpos($flat, 'SELECT * FROM `pxeMenuPasswords`')
    ) {
        $r = $world->passwords[(int)reset($p)] ?? null;
        return null === $r
            ? []
            : [['pmpMenuID' => (int)reset($p), 'pmpHash' => $r[0], 'pmpSetBy' => $r[1], 'pmpSetAt' => $r[2]]];
    }
    if (0 === strpos($flat, 'INSERT INTO `deletedObjects`')) {
        $world->lastDoID++;
        $db->nextInsertId = $world->lastDoID;
        $world->bin[$world->lastDoID] = [
            'doID' => $world->lastDoID,
            'doType' => $p[':type'],
            'doObjectID' => $p[':oid'],
            'doName' => $p[':name'],
            'doSnapshot' => $p[':snap'],
            'doDeletedBy' => $p[':by'],
            'doDeletedAt' => $p[':at']
        ];
        return [];
    }
    if (0 === strpos($flat, 'SELECT `doObjectID`,`doName`,`doSnapshot` FROM')) {
        $r = $world->bin[(int)$p[':id']] ?? null;
        return null === $r ? [] : [$r];
    }
    if (0 === strpos($flat, 'SELECT `doObjectID`,`doName` FROM')) {
        $r = $world->bin[(int)$p[':id']] ?? null;
        return null === $r ? [] : [$r];
    }
    if (0 === strpos($flat, 'SELECT `doName` FROM `deletedObjects`')) {
        foreach (array_reverse($world->bin, true) as $r) {
            if ($r['doObjectID'] === (int)$p[':id']) {
                return [['doName' => $r['doName']]];
            }
        }
        return [];
    }
    if (0 === strpos($flat, 'SELECT d.`doID`')) {
        $rows = array_values($world->bin);
        usort($rows, function ($a, $b) {
            return [$b['doDeletedAt'], $b['doID']]
                <=> [$a['doDeletedAt'], $a['doID']];
        });
        $out = [];
        foreach ($rows as $r) {
            $r['uName'] = $world->users[(int)$r['doDeletedBy']] ?? null;
            $out[] = $r;
        }
        return $out;
    }
    // PXEMenuOptions::_childIDs(), for assertNoItemsLeftBehind().
    if (0 === strpos($flat, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeParentID`')) {
        $out = [];
        foreach ($world->menu as $r) {
            if (null !== $r['pxeParentID'] && (int)$r['pxeParentID'] === (int)$p[':id']) {
                $out[] = ['pxeID' => $r['pxeID']];
            }
        }
        return $out;
    }
    if (0 === strpos($flat, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName`')) {
        foreach ($world->menu as $r) {
            if ($r['pxeName'] === $p[':name']) {
                return [['pxeID' => $r['pxeID']]];
            }
        }
        return [];
    }
    if (0 === strpos($flat, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeID` = :id')) {
        return isset($world->menu[(int)$p[':id']])
            ? [['pxeID' => (int)$p[':id']]]
            : [];
    }
    // RecycleBin::restore()'s check of a WinPE entry's media (#2914): no
    // media row exists in this world.
    if (0 === strpos($flat, 'SELECT `wpmID` FROM `winpeMedia`')) {
        return [];
    }
    if (0 === strpos($flat, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeDefault`')) {
        foreach ($world->menu as $r) {
            if (1 === (int)$r['pxeDefault']) {
                return [['pxeID' => $r['pxeID']]];
            }
        }
        return [];
    }
    if (0 === strpos($flat, 'SELECT `nsID`,`nsNetwork` FROM `networkScopes`')) {
        $out = [];
        foreach ($p as $v) {
            if (in_array((int)$v, $world->networks, true)) {
                $out[] = [
                    'nsID' => (int)$v,
                    'nsNetwork' => in_array((int)$v, $world->noNetwork, true) ? null : '10.0.' . (int)$v . '.0'
                ];
            }
        }
        return $out;
    }
    if (0 === strpos($flat, 'SELECT `uId` FROM `users`')) {
        return isset($world->users[(int)$p[':id']])
            ? [['uId' => (int)$p[':id']]]
            : [];
    }
    if (0 === strpos($flat, 'INSERT INTO `pxeMenu` (')) {
        preg_match('/^INSERT INTO `pxeMenu` \((.*?)\) VALUES/', $flat, $m);
        $cols = array_map(function ($c) {
            return trim($c, '`');
        }, explode(',', $m[1]));
        $row = [];
        foreach ($cols as $n => $col) {
            $row[$col] = $p[':p' . $n];
        }
        $world->menu[(int)$row['pxeID']] = $row;
        return [];
    }
    if (0 === strpos($flat, 'INSERT INTO `pxeMenuScopes`')) {
        $world->limits[] = [(int)$p[':p0'], (int)$p[':p1']];
        return [];
    }
    if (0 === strpos($flat, 'INSERT INTO `pxeMenuPasswords`')) {
        $world->passwords[(int)$p[':p0']] = [
            $p[':p1'], $p[':p2'], $p[':p3']
        ];
        return [];
    }
    if (0 === strpos($flat, 'DELETE FROM `deletedObjects`')) {
        unset($world->bin[(int)$p[':id']]);
        return [];
    }
    return null;
};

/**
 * A pxeMenu row.
 *
 * @param int    $id     the pxeID
 * @param string $name   the pxeName
 * @param array  $extra  columns that differ from the defaults
 *
 * @return array
 */
function binMenuRow($id, $name, array $extra = [])
{
    return $extra + [
        'pxeID' => (string)$id, 'pxeName' => $name, 'pxeDesc' => 'd',
        'pxeParams' => 'chain http://x', 'pxeRegOnly' => '0',
        'pxeArgs' => null, 'pxeDefault' => '0', 'pxeHotKeyEnable' => '0',
        'pxeKeySequence' => '', 'pxeOrder' => '3', 'pxeParentID' => null,
        'pxeSubmenu' => '0', 'pxeWinpeID' => null
    ];
}
/**
 * Puts the world back to its start: item 11 "Tools" with networks 1 and 2 and
 * a password set by user 5, item 12 "Plain" with nothing, item 13 "Child"
 * under 12.
 *
 * @return void
 */
function binReset()
{
    global $world, $db;
    $world->menu = [
        11 => binMenuRow(11, 'Tools'),
        12 => binMenuRow(12, 'Plain', ['pxeSubmenu' => '1']),
        13 => binMenuRow(13, 'Child', ['pxeParentID' => '12'])
    ];
    $world->limits = [[11, 1], [11, 2]];
    $world->passwords = [11 => ['$2y$10$hashhashhash', 5, '2026-11-01 10:00:00']];
    $world->networks = [1, 2, 3];
    $world->noNetwork = [];
    $world->users = [5 => 'ann'];
    $world->bin = [];
    $world->lastDoID = 0;
    $world->audits = [];
    $world->sql = [];
    $world->refuse = null;
    $world->refuseCode = 1064;
    $world->saved = null;
    $db->error = false;
    $db->errorCode = false;
    $db->fetchError = false;
}
/**
 * The audit types written, in order.
 *
 * @return string[]
 */
function binAuditTypes()
{
    global $world;
    $types = [];
    foreach ($world->audits as $row) {
        foreach ($row as $v) {
            if (is_string($v) && 0 === strpos($v, 'ipxemenu.')) {
                $types[] = $v;
            }
        }
    }
    return $types;
}
/**
 * Sets one table of the world. A function, so a static analyzer does not
 * narrow the property to the literal and then call every later read a
 * constant.
 *
 * @param string $name  the property
 * @param mixed  $value its new value
 *
 * @return void
 */
function binSet($name, $value)
{
    global $world;
    $world->$name = $value;
}
/**
 * Reads one table of the world, for the same reason as binSet().
 *
 * @param string $name the property
 *
 * @return mixed
 */
function binGet($name)
{
    global $world;
    return $world->$name;
}
/**
 * Removes one row of a table of the world.
 *
 * @param string $name the property
 * @param int    $key  the row key
 *
 * @return void
 */
function binDrop($name, $key)
{
    global $world;
    $rows = $world->$name;
    unset($rows[$key]);
    $world->$name = $rows;
}
/**
 * Does any statement in the log start with this text?
 *
 * @param string $prefix the start of the statement
 *
 * @return bool
 */
function binRan($prefix)
{
    global $world;
    foreach ($world->sql as $s) {
        if (0 === strpos($s, $prefix)) {
            return true;
        }
    }
    return false;
}

// ---- A: captureMenus() ----------------------------------------------------
binReset();
$ids = RecycleBin::captureMenus([11]);
$t->check('capture: one copy, and it returns the bin id', [1] === $ids && 1 === count($world->bin));
$row = $world->bin[1] ?? [];
$snap = json_decode($row['doSnapshot'] ?? '', true);
$t->check(
    'capture: the type, the original id and the name are stored',
    'pxemenuoptions' === ($row['doType'] ?? '') && 11 === ($row['doObjectID'] ?? 0)
        && 'Tools' === ($row['doName'] ?? '')
);
$t->check(
    'capture: the snapshot has the pxeMenu row by column name',
    is_array($snap) && 'Tools' === ($snap['row']['pxeName'] ?? '')
        && '11' === (string)($snap['row']['pxeID'] ?? '')
        && 'chain http://x' === ($snap['row']['pxeParams'] ?? '')
);
$t->check('capture: the snapshot has the network ids', [1, 2] === ($snap['scopes'] ?? null));
$t->check(
    'capture: the snapshot has the password hash, who set it and when',
    ['hash' => '$2y$10$hashhashhash', 'setBy' => 5, 'setAt' => '2026-11-01 10:00:00']
        === ($snap['password'] ?? null)
);
$t->check('capture: nobody signed in stores no deleter', array_key_exists('doDeletedBy', $row) && null === $row['doDeletedBy']);
$t->check(
    'capture: the time is written in the storage zone',
    1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string)($row['doDeletedAt'] ?? ''))
);
$t->check('capture: writes no audit row, the delete has not happened yet', [] === binAuditTypes());
RecycleBin::recordDeleted($ids);
$t->check('recordDeleted: audits ipxemenu.deleted once', ['ipxemenu.deleted'] === binAuditTypes());
$flatAudit = json_encode($world->audits);
$t->check(
    'recordDeleted: the audit row names the permission, the text and the item',
    false !== strpos($flatAudit, 'ipxe.delete')
        && false !== strpos($flatAudit, 'moved to Recently Deleted')
        && false !== strpos($flatAudit, 'Tools')
);
$t->check('capture: the item itself is not deleted by the capture', isset($world->menu[11]));

binReset();
$ids = RecycleBin::captureMenus([12, 99, 12, 0, -3]);
$t->check(
    'capture: an unknown id, a repeat and a bad id make no copy',
    [1] === $ids && 1 === count($world->bin) && 12 === $world->bin[1]['doObjectID']
);
$snap = json_decode($world->bin[1]['doSnapshot'], true);
$t->check(
    'capture: an item with no networks and no password has [] and null',
    [] === $snap['scopes'] && null === $snap['password']
);

binReset();
$world->refuse = 'SELECT `pmpHash`';
$threw = false;
try {
    RecycleBin::captureMenus([12, 11]);
} catch (\Exception $e) {
    $threw = true;
}
$t->check('capture: a failed password read throws', $threw);
$t->check('capture: and the copy of an earlier item is taken out again', [] === $world->bin);

binReset();
$world->refuse = 'INSERT INTO `deletedObjects`';
$threw = false;
try {
    RecycleBin::captureMenus([11]);
} catch (\Exception $e) {
    $threw = true;
}
$t->check('capture: a failed write of the copy throws', $threw && [] === $world->bin);

binReset();
$world->refuse = 'SELECT `pmsScopeID`';
$world->refuseCode = 1146;
$threw = false;
$ids = [];
try {
    $ids = RecycleBin::captureMenus([12]);
} catch (\Exception $e) {
    $threw = true;
}
$t->check(
    'capture: a missing pxeMenuScopes table reads as no networks',
    !$threw && [1] === $ids
);

// ---- B: listMenus() -------------------------------------------------------
binReset();
RecycleBin::captureMenus([11]);
$world->bin[1]['doDeletedBy'] = 5;
$world->bin[1]['doDeletedAt'] = '2026-12-01 09:00:00';
RecycleBin::captureMenus([12]);
$world->bin[2]['doDeletedAt'] = '2026-12-02 09:00:00';
$list = RecycleBin::listMenus();
$t->check('list: newest first', [2, 1] === array_column($list, 'id'));
$t->check(
    'list: the two booleans and the deleter',
    false === $list[0]['hasPassword'] && false === $list[0]['hasNetworks']
        && true === $list[1]['hasPassword'] && true === $list[1]['hasNetworks']
        && 'ann' === $list[1]['deletedBy'] && '' === $list[0]['deletedBy']
);
$t->check(
    'list: no snapshot and no hash anywhere in the answer',
    false === strpos(json_encode($list), 'hashhash')
        && !isset($list[0]['doSnapshot']) && !isset($list[0]['snapshot'])
);

// ---- C: restore() ---------------------------------------------------------
binReset();
RecycleBin::captureMenus([11]);
binDrop('menu', 11);
binSet('limits', []);
binSet('passwords', []);
binSet('audits', []);
$r = RecycleBin::restore(1);
$t->check('restore: ok, with the original id', true === $r['ok'] && 11 === $r['id']);
$t->check(
    'restore: the pxeMenu row is back with every column',
    binMenuRow(11, 'Tools') === (binGet('menu')[11] ?? null)
);
$t->check('restore: the networks are back', [[11, 1], [11, 2]] === binGet('limits'));
$t->check(
    'restore: the password is back with the same hash and setter',
    ['$2y$10$hashhashhash', 5, '2026-11-01 10:00:00'] === (binGet('passwords')[11] ?? null)
);
$t->check('restore: the copy is gone from the bin', [] === binGet('bin'));
$t->check('restore: audits ipxemenu.restored', ['ipxemenu.restored'] === binAuditTypes());
$t->check(
    'restore: the audit row names ipxe.create',
    false !== strpos(json_encode($world->audits), 'ipxe.create')
);
$t->check(
    'restore: the write ran inside a transaction',
    binRan('START TRANSACTION') && binRan('COMMIT') && !binRan('ROLLBACK')
);

// A refusal writes nothing: the menu, the bin and the log of writes stay.
$refusal = function ($label, $setup, $needle) use ($world) {
    global $t;
    binReset();
    RecycleBin::captureMenus([11]);
    binDrop('menu', 11);
    binSet('limits', []);
    binSet('passwords', []);
    $setup($world);
    $tables = function () {
        return [binGet('menu'), binGet('limits'), binGet('passwords'), binGet('bin')];
    };
    $before = $tables();
    binSet('sql', []);
    binSet('audits', []);
    $r = RecycleBin::restore(1);
    $t->check($label . ': refused', false === $r['ok'] && 0 === $r['id']);
    $t->check($label . ': the message says why', false !== strpos($r['message'], $needle));
    $t->check(
        $label . ': nothing was written and nothing audited',
        $before === $tables()
            && !binRan('INSERT') && !binRan('DELETE') && [] === binAuditTypes()
    );
};
$refusal('name clash', function ($w) {
    $w->menu[40] = binMenuRow(40, 'Tools');
}, 'item 40 already has the name Tools');
$refusal('id taken', function ($w) {
    $w->menu[11] = binMenuRow(11, 'Other');
}, 'another item now has the id 11');
$refusal('missing parent', function ($w) {
    // Item 11 was under 12; 12 is gone, but the bin holds a copy of it.
    $snap = json_decode($w->bin[1]['doSnapshot'], true);
    $snap['row']['pxeParentID'] = '12';
    $w->bin[1]['doSnapshot'] = json_encode($snap);
    $w->bin[2] = ['doID' => 2, 'doType' => 'pxemenuoptions', 'doObjectID' => 12,
        'doName' => 'Plain', 'doSnapshot' => '{}', 'doDeletedBy' => null,
        'doDeletedAt' => '2026-12-01 00:00:00'];
    unset($w->menu[12]);
}, 'restore its parent menu Plain first');
$refusal('missing WinPE media', function ($w) {
    // The entry booted media 7; the media row was deleted while it sat in
    // the bin (#2914). The INSERT would fail on the foreign key.
    $snap = json_decode($w->bin[1]['doSnapshot'], true);
    $snap['row']['pxeWinpeID'] = '7';
    $w->bin[1]['doSnapshot'] = json_encode($snap);
}, 'the WinPE media of Tools no longer exists');
$refusal('missing network', function ($w) {
    $w->networks = [1, 3];
}, 'network(s) 2 no longer exist');
$refusal('a limit whose scope has no network now (#3688)', function ($w) {
    $w->noNetwork = [2];
}, 'scope(s) 2 have no network');

// The default rule.
binReset();
$menus = binGet('menu');
$menus[11]['pxeDefault'] = '1';
binSet('menu', $menus);
RecycleBin::captureMenus([11]);
$menus = binGet('menu');
unset($menus[11]);
$menus[12]['pxeDefault'] = '1';
binSet('menu', $menus);
$r = RecycleBin::restore(1);
$t->check(
    'restore: another default exists, so it comes back as not default, and says so',
    true === $r['ok'] && '0' === (string)binGet('menu')[11]['pxeDefault']
        && false !== strpos($r['message'], 'not the default')
);
binReset();
$menus = binGet('menu');
$menus[11]['pxeDefault'] = '1';
binSet('menu', $menus);
RecycleBin::captureMenus([11]);
binDrop('menu', 11);
$r = RecycleBin::restore(1);
$t->check(
    'restore: no other default, so it keeps the default flag',
    true === $r['ok'] && '1' === (string)binGet('menu')[11]['pxeDefault']
        && false === strpos($r['message'], 'not the default')
);

// A password set by a user who is gone.
binReset();
RecycleBin::captureMenus([11]);
binDrop('menu', 11);
binDrop('users', 5);
binSet('limits', []);
binSet('passwords', []);
$r = RecycleBin::restore(1);
$t->check(
    'restore: a password set by a user who is gone comes back with no setter',
    true === $r['ok'] && '$2y$10$hashhashhash' === binGet('passwords')[11][0]
        && null === binGet('passwords')[11][1]
);

// A submenu and its item restore in one batch, whatever order they are posted
// in: restoreOrder() puts the parent first.
binReset();
RecycleBin::captureMenus([12, 13]);
binDrop('menu', 12);
binDrop('menu', 13);
$t->check('restoreOrder: the parent comes before its child', [1, 2] === RecycleBin::restoreOrder([2, 1]));
$t->check('restoreOrder: an unrelated pair keeps doID ascending', [1, 2] === RecycleBin::restoreOrder([1, 2]));
$both = [];
foreach (RecycleBin::restoreOrder([2, 1]) as $doID) {
    $both[] = RecycleBin::restore($doID)['ok'];
}
$t->check(
    'restore: parent and child in one call, child posted first, both come back',
    [true, true] === $both && isset(binGet('menu')[12]) && isset(binGet('menu')[13])
        && [] === binGet('bin')
);
// The page calls restoreOrder() before restore().
$t->check(
    'recentlydeletedrestorePost() restores in restoreOrder()',
    false !== strpos(
        (string)file_get_contents($root . '/packages/web/src/Pages/IpxeManagement.php'),
        'RecycleBin::restoreOrder(self::postedRemItems())'
    )
);

// A failed write rolls back and leaves the copy.
binReset();
RecycleBin::captureMenus([11]);
binDrop('menu', 11);
binSet('limits', []);
binSet('passwords', []);
binSet('refuse', 'INSERT INTO `pxeMenuPasswords`');
binSet('audits', []);
$r = RecycleBin::restore(1);
$db->error = false;
$t->check('restore: a refused write is reported', false === $r['ok']);
$t->check(
    'restore: it was rolled back, so no row and no scope, and the copy stays',
    !isset(binGet('menu')[11]) && [] === binGet('limits') && isset(binGet('bin')[1])
        && binRan('ROLLBACK')
);
$t->check('restore: a refused write is not audited', [] === binAuditTypes());
$r = RecycleBin::restore(77);
$t->check('restore: an id that is not in the bin is refused', false === $r['ok']);
binSet('refuse', null);

// The saved copy has data of a plugin that is off or gone. The answer says so
// and does not blame the database (#4501).
binReset();
RecycleBin::captureMenus([11]);
$copies = binGet('bin');
$copies[1]['doSnapshot'] = json_encode(['extra' => ['gone' => ['x' => 1]]] + json_decode($copies[1]['doSnapshot'], true));
binSet('bin', $copies);
binDrop('menu', 11);
$r = RecycleBin::restore(1);
$t->check(
    'restore: data that no plugin takes is refused with that reason (got: ' . $r['message'] . ')',
    false === $r['ok'] && 'A plugin is unavailable to restore saved data.' === $r['message']
        && !isset(binGet('menu')[11]) && isset(binGet('bin')[1])
);
// The foreign keys cannot be read for the plugin rows of a copy (#4520): the
// statement is refused, or it has no answer.
$copies = binGet('bin');
$copies[1]['doSnapshot'] = json_encode(
    ['pluginRows' => [['constraint' => 'fk_none', 'row' => [], 'children' => []]]] + json_decode($copies[1]['doSnapshot'], true)
);
binSet('bin', $copies);
$inner = $db->responder;
foreach (['a refused read' => 'simulated refusal', 'a read with no answer' => false] as $label => $error) {
    $db->responder = static function ($sql, $p) use ($inner, $db, $error) {
        $answer = $inner($sql, $p);
        if (false === strpos($sql, 'REFERENTIAL_CONSTRAINTS')) {
            return $answer;
        }
        $db->error = $error;
        return false;
    };
    $lines = FogTestHarness::errorLogOf(static function () use (&$r) {
        $r = RecycleBin::restore(1);
    });
    $t->check(
        "restore: $label of the foreign keys says so, restores nothing and logs the cause (got: {$r['message']})",
        false === $r['ok'] && 'The database could not be read. Nothing was restored.' === $r['message']
            && !isset(binGet('menu')[11]) && isset(binGet('bin')[1])
            && 1 === count(preg_grep('/foreign keys could not be read for a restore: ' . ($error ?: 'no rows') . '/', $lines))
    );
}
$db->responder = $inner;
$db->error = false;
// Any other error keeps its details out of the answer and puts them in the log.
binSet('refuse', 'INSERT INTO `pxeMenu` (');
$lines = FogTestHarness::errorLogOf(static function () use (&$r) {
    $r = RecycleBin::restore(1);
});
$db->error = false;
binSet('refuse', null);
$t->check(
    'restore: an error of the database gives the general text, and the log names the copy',
    'The database refused the write. Nothing was restored.' === $r['message']
        && 1 === count(preg_grep('/Deleted menu item 1 could not be restored: ./', $lines))
);

// A snapshot that is not readable.
binReset();
RecycleBin::captureMenus([11]);
$copies = binGet('bin');
$copies[1]['doSnapshot'] = 'not json';
binSet('bin', $copies);
$r = RecycleBin::restore(1);
$t->check('restore: a snapshot that is not JSON is refused', false === $r['ok']);
$snap = json_decode(json_encode(['row' => ['pxeID' => 11, 'pxeName' => 'Tools', 'x`; DROP' => 1], 'scopes' => [], 'password' => null]), true);
$copies[1]['doSnapshot'] = json_encode($snap);
binSet('bin', $copies);
binDrop('menu', 11);
binSet('sql', []);
$r = RecycleBin::restore(1);
$t->check(
    'restore: a column name that is not an identifier is refused before any write',
    false === $r['ok'] && !binRan('INSERT')
);

// ---- D: purge() and discard() ---------------------------------------------
binReset();
RecycleBin::captureMenus([11, 12]);
binSet('audits', []);
$t->check('purge: removes the copy', true === RecycleBin::purge(1) && !isset(binGet('bin')[1]) && isset(binGet('bin')[2]));
$t->check('purge: audits ipxemenu.purged with ipxe.delete', ['ipxemenu.purged'] === binAuditTypes()
    && false !== strpos(json_encode(binGet('audits')), 'ipxe.delete'));
$t->check('purge: the item itself is not touched', isset(binGet('menu')[11]));
binSet('audits', []);
$t->check('purge: an id that is not there is false and not audited', false === RecycleBin::purge(1) && [] === binAuditTypes());
// A delete that fails is not "not there": the page tells the two apart (#4501).
binSet('refuse', 'DELETE FROM `deletedObjects`');
$answer = false;
$lines = FogTestHarness::errorLogOf(static function () use (&$answer) {
    $answer = RecycleBin::purge(2);
});
$db->error = false;
binSet('refuse', null);
$t->check('purge: a delete that the database refuses is null, and the copy stays', null === $answer && isset(binGet('bin')[2]));
$t->check('purge: a delete that fails is not audited', [] === binAuditTypes());
$t->check(
    'purge: the log names the copy that was not deleted',
    1 === count(preg_grep('/Deleted menu item 2 could not be deleted for good: ./', $lines))
);
RecycleBin::discard([2]);
$t->check('discard: removes the copy with no audit row', [] === binGet('bin') && [] === binAuditTypes());

// ---- E: the delete paths --------------------------------------------------
$web = $root . '/packages/web';
$routeSrc = fogRouteSource();
$ipxeSrc = (string)file_get_contents($web . '/src/Pages/IpxeManagement.php');
$blockAfter = function ($src, $needle) {
    $at = strpos($src, $needle);
    return false === $at ? '' : substr($src, $at, 6000);
};

// Route::deletemass(): the real method, over the fake database. The ids the
// delete matches are the bound ones in the id lookup.
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$inner = $db->responder;
$restDelete = function (array $ids, $failDelete = false) use ($world, $db, &$inner) {
    binReset();
    $world->matched = $ids;
    $db->responder = function ($sql, $p) use ($world, $db, $inner, $failDelete) {
        $flat = preg_replace('/\s+/', ' ', trim($sql));
        if (0 === strpos($flat, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeID` IN (')) {
            $world->sql[] = $flat;
            $out = [];
            foreach ($world->matched as $id) {
                $out[] = ['pxeID' => $id];
            }
            return $out;
        }
        if (0 === strpos($flat, 'SELECT * FROM `pxeMenu` WHERE `pxeID` IN (')) {
            return array_values(array_intersect_key($world->menu, array_flip($world->matched)));
        }
        if (0 === stripos($flat, 'DELETE FROM `pxeMenu`')) {
            $world->sql[] = $flat;
            if ($failDelete) {
                $db->error = 'simulated refusal';
                return [];
            }
            foreach ($world->matched as $id) {
                unset($world->menu[$id]);
            }
            return [];
        }
        return call_user_func($inner, $sql, $p);
    };
    try {
        Route::asValue(
            function () use ($ids) {
                Route::deletemass('pxemenuoptions', ['id' => $ids]);
            }
        );
    } catch (\Throwable $e) {
        // A refused delete is the point of one case.
    }
    $db->responder = $inner;
    $db->error = false;
};
$restDelete([11]);
$t->check(
    'deletemass: a REST delete of a menu item keeps a copy, and deletes it',
    isset(binGet('bin')[1]) && 11 === binGet('bin')[1]['doObjectID'] && !isset(binGet('menu')[11])
);
$t->check('deletemass: the copy is audited as deleted', ['ipxemenu.deleted'] === binAuditTypes());
$restDelete([11], true);
$t->check(
    'deletemass: a delete the database refuses takes the copy out again',
    [] === binGet('bin') && isset(binGet('menu')[11])
);
$t->check('deletemass: a refused delete writes no ipxemenu.deleted audit', [] === binAuditTypes());
$restDelete([12]);
$t->check(
    'deletemass: a submenu with items is refused, so no copy and no audit',
    [] === binGet('bin') && isset(binGet('menu')[12]) && [] === binAuditTypes()
);
$restDelete([11, 13]);
$t->check('deletemass: two items, two copies', 2 === count(binGet('bin')));
$t->check(
    'deletemass: a successful delete audits ipxemenu.deleted once per item',
    ['ipxemenu.deleted', 'ipxemenu.deleted'] === binAuditTypes()
);

$massMethod = new \ReflectionMethod(\FOG\Router\RouteEntityDelete::class, 'deletemass');
$massBody = implode('', array_slice(
    explode("\n", (string)file_get_contents($massMethod->getFileName())),
    $massMethod->getStartLine() - 1,
    $massMethod->getEndLine() - $massMethod->getStartLine() + 1
));
$captureAt = strpos($massBody, 'RecycleBin::capture(');
$guardAt = strpos($massBody, 'PXEMenuOptions::assertNoItemsLeftBehind');
$txAt = strpos($massBody, 'self::$DB->transaction(');
$t->check(
    'deletemass: top-level capture runs inside the transaction and after the submenu guard',
    false !== $captureAt && false !== $guardAt && false !== $txAt
        && $txAt < $guardAt && $guardAt < $captureAt
        && false !== strpos($massBody, 'self::$_deleteDepth === 0')
);

// A cascade level (depth > 0) makes no copy: run deletemass() inside another
// deletemass() call, as the regprofile cascade does.
binReset();
binSet('matched', [11]);
$depth = new \ReflectionProperty('FOG\Router\RouteEntityDelete', '_deleteDepth');
$depth->setAccessible(true);
$depth->setValue(null, 1);
$db->responder = function ($sql, $p) use ($inner) {
    $flat = preg_replace('/\s+/', ' ', trim($sql));
    if (0 === strpos($flat, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeID` IN (')) {
        return [['pxeID' => 11]];
    }
    return call_user_func($inner, $sql, $p);
};
try {
    Route::asValue(
        function () {
            Route::deletemass('pxemenuoptions', ['id' => [11]]);
        }
    );
} catch (\Throwable $e) {
    // The cascade level may refuse; only the copy matters here.
}
$depth->setValue(null, 0);
$db->responder = $inner;
$db->error = false;
$t->check('deletemass: a cascade level (depth > 0) makes no copy', [] === binGet('bin'));

// The page still enforces a managed-profile refusal and uses FOGPage's
// authenticated model-delete path, which now archives under the same lock.
$delBody = $blockAfter($ipxeSrc, 'public function delete()');
$delBody = substr($delBody, 0, (int)strpos($delBody, 'public function deletemulti'));
$authAt = strpos($delBody, 'self::checkAuthAndCSRF();');
$refuseAt = strpos($delBody, 'self::_refuseManagedDelete(');
$parentAt = strpos($delBody, 'parent::delete();');
$t->check(
    'iPXE single delete authenticates, refuses a managed item and delegates to FOGPage',
    false !== $authAt && false !== $refuseAt && false !== $parentAt
        && $authAt < $refuseAt && $refuseAt < $parentAt
);
$restDelete([11]);
binSet('limits', []);
binSet('passwords', []);
$restored = RecycleBin::restore(1);
$t->check(
    'the new route snapshot restores the original menu, networks and password',
    $restored['ok'] && isset(binGet('menu')[11], binGet('passwords')[11])
        && 2 === count(binGet('limits')) && [] === binGet('bin')
);
$page = new \ReflectionClass(\FOG\Pages\IpxeManagement::class);
$t->check(
    'IPXE_DELETE_FAIL is the event FOGPage::delete() fires for node ipxe',
    'ipxe' === $page->getDefaultProperties()['node']
        && false !== strpos(
            (string)file_get_contents($web . '/src/Base/FOGPage.php'),
            '$hook = "{$ucnode}_DELETE_FAIL";'
        )
);

// ---- F: the registry, the setting and the permission map ------------------
$core = Retention::coreRegistry();
$t->check(
    'retention: deletedObjects is registered with its setting and columns',
    isset($core['deletedObjects'])
        && 'FOG_RECYCLEBIN_RETENTION_DAYS' === $core['deletedObjects']['setting']
        && 'doDeletedAt' === $core['deletedObjects']['date']
        && 'doID' === $core['deletedObjects']['id']
);
$schemaSrc = (string)file_get_contents($web . '/commons/schema.php');
$t->check(
    'schema 520: creates deletedObjects and inserts the setting at 30 days',
    false !== strpos($schemaSrc, "// 520\n\$this->schema[] = [")
        && false !== strpos($schemaSrc, 'CREATE TABLE IF NOT EXISTS `deletedObjects`')
        && false !== strpos($schemaSrc, "'FOG_RECYCLEBIN_RETENTION_DAYS'")
        && false !== strpos($schemaSrc, "'30','Logging Settings')")
);
// At least 520, not exactly: a later step moves the constant on.
$t->check(
    'the schema constant is at or past step 520',
    1 === preg_match(
        "/define\\('FOG_SCHEMA', (\\d+)\\);/",
        (string)file_get_contents($web . '/src/Base/System.php'),
        $schemaConst
    ) && (int)$schemaConst[1] >= 520
);
$map = (new \ReflectionClass(Authorization::class))->getConstants()['GLOBAL_SUB_OVERRIDES'];
$t->check(
    'permissions: view, restore and delete map onto the ipxe.* keys',
    'ipxe.view' === ($map['recentlydeleted'] ?? '')
        && 'ipxe.view' === ($map['recentlydeletedlist'] ?? '')
        && 'ipxe.create' === ($map['recentlydeletedrestore'] ?? '')
        && 'ipxe.delete' === ($map['recentlydeletedpurge'] ?? '')
);
$ipxeSrc = (string)file_get_contents($web . '/src/Pages/IpxeManagement.php');
$methodBody = function ($name) use ($ipxeSrc) {
    $at = strpos($ipxeSrc, 'public function ' . $name . '()');
    return false === $at ? '' : substr($ipxeSrc, $at, 2500);
};
$t->check(
    'each Post method checks the permission itself',
    false !== strpos($methodBody('recentlydeletedlistPost'), "Authorization::refuses('ipxe.view')")
        && false !== strpos($methodBody('recentlydeletedrestorePost'), "Authorization::refuses('ipxe.create')")
        && false !== strpos($methodBody('recentlydeletedpurgePost'), "Authorization::refuses('ipxe.delete')")
);
$t->check(
    // Under the ipxe node's sub menu now. SubMenuData::subMenu() has no ipxe
    // case, so the menu that runs is the only copy, and neither About list
    // offers the page any more.
    'the menu label is in the ipxe sub menu and in no About list',
    false !== strpos((string)file_get_contents($web . '/src/Base/FOGPage.php'), "\$menu['recentlydeleted'] = _('Deleted Menu Items');")
        && false === strpos((string)file_get_contents($web . '/src/Base/FOGPage.php'), "'recentlydeleted' => _(")
        && false === strpos((string)file_get_contents($web . '/src/Hooks/SubMenuData.php'), "'recentlydeleted'")
);
$t->check(
    'the buttons follow the house rule: both left, delete in danger, restore in secondary',
    false !== strpos($methodBody('recentlydeleted'), "'btn btn-danger float-start'")
        && false !== strpos($methodBody('recentlydeleted'), "'btn btn-secondary float-start'")
);

$t->finish();
