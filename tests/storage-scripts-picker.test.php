<?php
/**
 * The storage group picker rule of the script editor (#2322).
 *
 * The editor may write the primary group of the sync path and every group
 * that is not associated with it. A group that is associated and not primary
 * has its copy replaced by the primary's, so an edit there would be lost.
 * With associations and no primary, only the unassociated groups are allowed.
 * With no association at all every group is allowed.
 *
 * This runs the shipped functions, StorageScripts::allowedFrom() (the rule),
 * picker() (the rule over the sync path's rows) and requireGroup()
 * (the check every handler of PostDownloadManagement calls before it reads or
 * writes), against a fake database holding the two seeded sync paths.
 *
 * Usage: php tests/storage-scripts-picker.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/assoc-where.php';

FogTestHarness::boot('storage-scripts-picker');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

use FOG\Util\StorageScripts;

// ---------------------------------------------------------------------------
// The rule, from plain ids.
// ---------------------------------------------------------------------------
$t->check(
    'the primary and the unassociated groups are listed',
    [1, 2, 4] === StorageScripts::allowedFrom([1, 2, 3, 4], [2, 3], 2)
);
$t->check(
    'an associated group that is not primary is excluded',
    !in_array(3, StorageScripts::allowedFrom([1, 2, 3, 4], [2, 3], 2), true)
);
$t->check(
    'with no association every group is allowed',
    [1, 2, 3, 4] === StorageScripts::allowedFrom([4, 3, 2, 1], [], 0)
);
$t->check(
    'a primary that is not associated changes nothing: every group uses its own set',
    [1, 2, 3, 4] === StorageScripts::allowedFrom([1, 2, 3, 4], [2, 3], 9)
);
$t->check(
    'associated groups with no primary each use their own set, so every group is allowed',
    [1, 2, 3, 4] === StorageScripts::allowedFrom([1, 2, 3, 4], [2, 3], 0)
);

// ---------------------------------------------------------------------------
// The rule over the rows, and the check the handlers call.
//
// Sync path 7 is postdownloadscripts: groups 2 (primary) and 3 take part.
// Sync path 8 is dev/postinitscripts: no association. Groups 1 to 4 exist.
// ---------------------------------------------------------------------------
$assoc = [
    ['id' => 1, 'path' => 7, 'group' => 3, 'primary' => 0],
    ['id' => 2, 'path' => 7, 'group' => 2, 'primary' => 1],
];
$groupIds = [1, 2, 3, 4];
$db->responder = function ($sql, $params) use (&$assoc, &$groupIds) {
    if (false !== strpos($sql, 'syncPathGroupAssoc')) {
        if (0 !== strpos($sql, 'SELECT')) {
            return null;
        }
        preg_match('/^SELECT\s+(.*?)\s+FROM/', $sql, $c);
        $out = [];
        foreach ($assoc as $row) {
            if (!AssocWhere::matches($row, $sql, $params)) {
                continue;
            }
            $one = [];
            foreach (AssocWhere::COLS as $col => $k) {
                if (false !== strpos($c[1], "`$col`")) {
                    $one[$col] = $row[$k];
                }
            }
            $out[] = $one;
        }
        return $out;
    }
    if (false !== strpos($sql, '`syncPaths`')) {
        $paths = [
            7 => 'postdownloadscripts',
            8 => 'dev/postinitscripts',
        ];
        $row = function ($id) use ($paths) {
            return [
                'spID' => $id,
                'spName' => 'item ' . $id,
                'spPath' => $paths[$id],
                'spIsEnabled' => 1,
                'spToReplicate' => 1,
                'spDeleteOnTarget' => 0,
                'spCreatedTime' => '2026-12-02 00:00:00',
                'spCreatedBy' => '',
            ];
        };
        if (preg_match('/WHERE `spID`/', $sql)) {
            $id = (int)reset($params);
            return isset($paths[$id]) ? $row($id) : null;
        }
        // The by-path lookup of syncPathFor().
        $id = (int)array_search((string)reset($params), $paths, true);
        return $id ? [['spID' => $id]] : [];
    }
    if (false !== strpos($sql, '`nfsGroups`')) {
        if (preg_match('/WHERE `ngID`/', $sql)) {
            $id = (int)reset($params);
            return ($id >= 1 && $id <= 4)
                ? [
                    'ngID' => $id,
                    'ngName' => 'group ' . $id,
                    'ngDesc' => '',
                    'ngTrustedCIDRs' => '',
                ]
                : null;
        }
        return array_map(
            function ($id) {
                return ['ngID' => $id];
            },
            $groupIds
        );
    }
    return null;
};

$picker = StorageScripts::picker('postdownload');
$t->check(
    'picker() lists the primary and the unassociated groups',
    [1, 2, 4] === $picker['allowed']
);
$t->check(
    'picker() excludes an opted-in group that is not primary',
    !in_array(3, $picker['allowed'], true)
);
$t->check(
    'picker() allows every group for a sync path with no association',
    [1, 2, 3, 4] === StorageScripts::picker('postinit')['allowed']
);
$t->check(
    'the default is the primary group',
    2 === $picker['default'] && 2 === $picker['primary']
);
$picker = StorageScripts::picker('postinit');
$t->check(
    'with no primary the default is the lowest allowed group',
    1 === $picker['default'] && 0 === $picker['primary']
);

$outcome = function ($root, $requested) {
    try {
        return 'ok:' . StorageScripts::requireGroup($root, $requested)->get('id');
    } catch (\Exception $e) {
        return 'refused:' . $e->getCode();
    }
};
$t->check(
    'requireGroup() accepts the primary group',
    'ok:2' === $outcome('postdownload', '2')
);
$t->check(
    'requireGroup() accepts a group that is not associated',
    'ok:4' === $outcome('postdownload', '4')
);
$t->check(
    'requireGroup() refuses an opted-in group that is not primary with 403',
    'refused:403' === $outcome('postdownload', '3')
);
$t->check(
    'requireGroup() refuses a missing or malformed group with 400',
    'refused:400' === $outcome('postdownload', '')
        && 'refused:400' === $outcome('postdownload', null)
        && 'refused:400' === $outcome('postdownload', 'abc')
        && 'refused:400' === $outcome('postdownload', '0')
        && 'refused:400' === $outcome('postdownload', '-2')
);
$t->check(
    'requireGroup() refuses a group that does not exist with 403',
    'refused:403' === $outcome('postinit', '99')
);
$t->check(
    'requireGroup() refuses an unknown root',
    'refused:0' === $outcome('../etc', '2')
);

// Associations but no primary (the primary group was deleted or removed, or
// none was chosen): nothing is promoted, and each associated group uses its
// own set. effectiveGroup(3, 'postinit') is 3, so requireGroup() accepts 3.
$kept = $assoc;
$assoc = [
    ['id' => 1, 'path' => 7, 'group' => 3, 'primary' => 0],
    ['id' => 2, 'path' => 7, 'group' => 2, 'primary' => 0],
];
$picker = StorageScripts::picker('postdownload');
$t->check(
    'with associations and no primary, the picker has no primary, lists every group and defaults to the lowest',
    [1, 2, 3, 4] === $picker['allowed'] && 0 === $picker['primary']
        && 1 === $picker['default']
);
$t->check(
    'with associations and no primary, requireGroup() accepts both associated groups',
    'ok:2' === $outcome('postdownload', '2')
        && 'ok:3' === $outcome('postdownload', '3')
        && 'ok:1' === $outcome('postdownload', '1')
);
// The brief's case: the post-init item is associated with groups 2 and 3, no
// primary. Sync path 8 is dev/postinitscripts.
$assoc = [
    ['id' => 1, 'path' => 8, 'group' => 3, 'primary' => 0],
    ['id' => 2, 'path' => 8, 'group' => 2, 'primary' => 0],
];
$t->check(
    'post-init associated to groups 2 and 3 with no primary: effectiveGroup(3) is 3 and requireGroup() accepts 3',
    3 === FOG\Util\FosScriptStore::effectiveGroup(3, 'postinit')
        && 2 === FOG\Util\FosScriptStore::effectiveGroup(2, 'postinit')
        && 'ok:3' === $outcome('postinit', '3')
);
$assoc = [
    ['id' => 1, 'path' => 8, 'group' => 3, 'primary' => 0],
    ['id' => 2, 'path' => 8, 'group' => 2, 'primary' => 1],
];
$t->check(
    'post-init associated to groups 2 (primary) and 3: effectiveGroup(3) is 2 and requireGroup() refuses 3',
    2 === FOG\Util\FosScriptStore::effectiveGroup(3, 'postinit')
        && 'refused:403' === $outcome('postinit', '3')
);
// A read that failed is not a missing item (#4530). PDODB answers no rows for
// it, and counts it.
$works = $db->responder;
$whileFails = function ($failTable, $code, $call) use ($db, $works) {
    $db->responder = function ($sql, $params) use ($db, $works, $failTable, $code) {
        if (false === strpos($sql, $failTable)) {
            return $works($sql, $params);
        }
        FOG\Db\PDODB::$failedQueries++;
        $db->error = 'failed';
        $db->errorCode = $code;
        return [];
    };
    try {
        return $call();
    } catch (\RuntimeException $e) {
        return 'not read';
    } catch (\Exception $e) {
        return 'missing';
    } finally {
        $db->responder = $works;
        $db->error = false;
        $db->errorCode = false;
    }
};
$effective = function ($failTable, $code) use ($whileFails) {
    return $whileFails($failTable, $code, function () {
        return FOG\Util\FosScriptStore::effectiveGroup(3, 'postinit');
    });
};
// The editor must not take a failed read for "every group is allowed". Group
// 3 uses the set of group 2, so a save to it would be lost.
foreach (['`syncPaths`', '`syncPathGroupAssoc`', '`nfsGroups`'] as $table) {
    $t->check(
        "requireGroup() refuses with 503 when $table could not be read",
        'refused:503' === $whileFails($table, 2006, function () use ($outcome) {
            return $outcome('postinit', '3');
        })
    );
    $t->check(
        "picker() offers no group when $table could not be read",
        'not read' === $whileFails($table, 2006, function () {
            return StorageScripts::picker('postinit');
        })
    );
}
$t->check(
    'effectiveGroup() gives no group when the sync item could not be read',
    'not read' === $effective('`syncPaths`', 2006)
);
$t->check(
    'effectiveGroup() gives no group when the groups of the item could not be read',
    'not read' === $effective('`syncPathGroupAssoc`', 1205)
);
$t->check(
    'effectiveGroup() gives the own set on a database without the table',
    3 === $effective('`syncPaths`', 1146)
);
$t->check(
    'effectiveGroup() gives the primary again after the failure',
    2 === FOG\Util\FosScriptStore::effectiveGroup(3, 'postinit')
);
// Every group associated and none primary: every group uses its own set, so
// every group is allowed.
$assoc = [
    ['id' => 1, 'path' => 7, 'group' => 1, 'primary' => 0],
    ['id' => 2, 'path' => 7, 'group' => 2, 'primary' => 0],
    ['id' => 3, 'path' => 7, 'group' => 3, 'primary' => 0],
    ['id' => 4, 'path' => 7, 'group' => 4, 'primary' => 0],
];
$t->check(
    'with every group associated and no primary, every group is allowed',
    [1, 2, 3, 4] === StorageScripts::picker('postdownload')['allowed']
);
// The page asks for picker()['default'], which is 0 when nothing is allowed,
// so the "no group" check must come before the malformed-id check. Nothing is
// allowed only when no storage group exists.
$groupIds = [];
$messageFor = function ($requested) {
    try {
        StorageScripts::requireGroup('postdownload', $requested);
    } catch (\Exception $e) {
        return $e->getCode() . ':' . $e->getMessage();
    }
    return 'accepted';
};
$t->check(
    'with no storage group at all, a default of 0 or an empty id gets the no-group message',
    [] === StorageScripts::picker('postdownload')['allowed']
        && 0 === strpos($messageFor('0'), '400:No storage group can be edited')
        && 0 === strpos($messageFor(''), '400:No storage group can be edited')
);
$groupIds = [1, 2, 3, 4];
$assoc = $kept;

// The rule follows the rows: opting group 4 in excludes it on the next call.
$assoc[] = ['id' => 3, 'path' => 7, 'group' => 4, 'primary' => 0];
$t->check(
    'a group that opts in is refused on the next request',
    'refused:403' === $outcome('postdownload', '4')
);

$t->finish();
