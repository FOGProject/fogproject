<?php
/**
 * The sync path model (#2322, schema step 502).
 *
 * A sync path is an opt-in group-to-group item with the model of an image:
 * it has storage groups, one of them primary. This pins three things. The
 * field maps name real columns of the manifest. The association keys what
 * FOGController::assocSetter() derives from the class name. And
 * getPrimaryGroup() answers from the association rows through the real
 * Route lookups, with a database that keeps the rows in memory: no row
 * means no group and creates no row, and a missing primary is never
 * promoted. save() keeps the primary of a group that stays associated and
 * never puts back one that was removed.
 *
 * Usage: php tests/syncpath-model.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/sync-path-assoc-where.php';

FogTestHarness::boot('syncpath-model');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();
$root = dirname(__DIR__);

// ---------------------------------------------------------------------------
// The field maps name columns that the manifest declares.
// ---------------------------------------------------------------------------
$manifest = require $root . '/packages/web/commons/schema-expected.php';
$tables = $manifest['tables'] ?? $manifest;

$columnsOf = function ($class) {
    $ref = new \ReflectionProperty($class, 'databaseFields');
    $ref->setAccessible(true);
    $obj = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    return $ref->getValue($obj);
};
$tableOf = function ($class) {
    $ref = new \ReflectionProperty($class, 'databaseTable');
    $ref->setAccessible(true);
    $obj = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    return $ref->getValue($obj);
};

foreach (['FOG\Items\SyncPath', 'FOG\Items\SyncPathAssociation'] as $class) {
    $table = $tableOf($class);
    $fields = $columnsOf($class);
    $declared = array_keys($tables[$table]['columns'] ?? []);
    $t->check(
        "$table is in the manifest",
        isset($tables[$table])
    );
    $t->check(
        "every field of $class is a column of $table, and the reverse",
        array_values($fields) === $declared
    );
}
$t->check(
    'SyncPath maps the replicator fields: isEnabled, toReplicate, deleteOnTarget',
    ['spIsEnabled', 'spToReplicate', 'spDeleteOnTarget']
        === array_values(array_intersect_key(
            $columnsOf('FOG\Items\SyncPath'),
            array_flip(['isEnabled', 'toReplicate', 'deleteOnTarget'])
        ))
);
// assocSetter() builds the item key as lowercase(short name) . 'ID'. The
// association must name its item column that way, or saving the groups of a
// sync path inserts rows with no item id.
$assocFields = $columnsOf('FOG\Items\SyncPathAssociation');
$t->check(
    "the association names its item key 'syncpathID', as assocSetter() builds it",
    isset($assocFields['syncpathID'])
);
$t->check(
    'the sync path has an additional field for its storage groups',
    in_array(
        'storagegroups',
        (new \ReflectionClass('FOG\Items\SyncPath'))
            ->getDefaultProperties()['additionalFields'],
        true
    )
);

// ---------------------------------------------------------------------------
// The route classes and the schema step.
// ---------------------------------------------------------------------------
$valid = (new \ReflectionClass('FOG\Router\Route'))
    ->getDefaultProperties()['validClasses'];
$t->check(
    'syncpath and syncpathassociation are route classes',
    in_array('syncpath', $valid, true)
        && in_array('syncpathassociation', $valid, true)
);

$schema = file_get_contents($root . '/packages/web/commons/schema.php');
$step = substr($schema, strpos($schema, "// 502\n"));
$step = substr($step, 0, strpos($step, "\n];") + 3);
$t->check(
    'step 502 creates both tables and seeds the two paths',
    false !== strpos($step, 'CREATE TABLE IF NOT EXISTS `syncPaths`')
    && false !== strpos($step, 'CREATE TABLE IF NOT EXISTS `syncPathGroupAssoc`')
    && false !== strpos($step, "'Post-download scripts','postdownloadscripts',1,1,0")
    && false !== strpos($step, "'Post-init scripts','dev/postinitscripts',1,1,0")
);
$t->check(
    'step 502 associates the seed with the lowest group only, as primary',
    false !== strpos($step, 'MIN(`ngID`)')
    && false !== strpos($step, 'IS NOT NULL')
    && false !== strpos($step, ',1 FROM `syncPaths`')
);
$t->check(
    'step 502 no longer writes the one-group setting',
    false === strpos($step, 'FOG_SCRIPTS_STORAGE_GROUP')
);

// ---------------------------------------------------------------------------
// getPrimaryGroup(), through the real Route lookups.
//
// $rows is the table: [spgaID, spgaSyncPathID, spgaStorageGroupID, primary].
// The responder reads the WHERE of a SELECT, applies an UPDATE of the
// primary flag, and answers nothing else, so a write the code makes is seen
// in $rows and a row it should not make is a failure.
// ---------------------------------------------------------------------------
/**
 * The rows of syncPathGroupAssoc, and the INSERTs the code tried.
 */
class SyncPathFakeTable
{
    /** @var array<int, array<string, int>> */
    public $rows = [];
    /** @var int */
    public $inserts = 0;

    /**
     * The INSERTs the code tried. A method, so a test reads the live value.
     *
     * @return int
     */
    public function insertCount()
    {
        return $this->inserts;
    }

    /**
     * The group ids of one sync path, ascending.
     *
     * @param int $path The sync path id.
     *
     * @return int[]
     */
    public function groupsOf($path)
    {
        $g = [];
        foreach ($this->rows as $row) {
            if ((int)$row['path'] === $path) {
                $g[] = (int)$row['group'];
            }
        }
        sort($g);
        return $g;
    }
}
$store = new SyncPathFakeTable();
$db->responder = function ($sql, $params) use ($store) {
    if (false === strpos($sql, 'syncPathGroupAssoc')) {
        return null;
    }
    $colOf = SyncPathAssocWhere::COLS;
    // `col` = :where_N, `col` IN (:where_N_0, ...), or `table`.`col`=:name
    // for an UPDATE.
    $match = function ($row) use ($sql, $params) {
        return SyncPathAssocWhere::matches($row, $sql, $params);
    };
    if (0 === strpos($sql, 'INSERT')) {
        ++$store->inserts;
        return [];
    }
    if (0 === strpos($sql, 'UPDATE')) {
        // SET primary = :update_primary WHERE (path [AND group])
        foreach ($store->rows as $i => $row) {
            if ($match($row)) {
                $store->rows[$i]['primary'] = (int)$params['update_primary'];
            }
        }
        return [];
    }
    if (0 === strpos($sql, 'SELECT')) {
        preg_match('/^SELECT\s+(.*?)\s+FROM/', $sql, $c);
        $out = [];
        foreach ($store->rows as $row) {
            if (!$match($row)) {
                continue;
            }
            // The model load also joins the item and the group, and it reads
            // one row, not a list of rows.
            if (0 === strpos($c[1], '`syncPathGroupAssoc`.*')) {
                return [
                    'spgaID' => $row['id'],
                    'spgaSyncPathID' => $row['path'],
                    'spgaStorageGroupID' => $row['group'],
                    'spgaPrimary' => $row['primary'],
                ];
            }
            $one = [];
            foreach ($colOf as $col => $key) {
                if (false !== strpos($c[1], "`$col`")) {
                    $one[$col] = $row[$key];
                }
            }
            $out[] = $one;
        }
        return $out;
    }
    return null;
};

$primaryOf = function ($path) use ($store) {
    $p = [];
    foreach ($store->rows as $row) {
        if ($row['path'] == $path && $row['primary']) {
            $p[] = $row['group'];
        }
    }
    return $p;
};

// No row: no group, and no row is made to give it one.
$store->rows = [];
$db->log = [];
$t->check(
    'a sync path with no association has no primary group',
    false === FOG\Items\SyncPath::getPrimaryGroup(1, 7)
);
$writesIn = function ($log) {
    return count(array_filter(
        $log,
        function ($sql) {
            return preg_match('/^(INSERT|UPDATE)\s.*syncPathGroupAssoc/s', $sql);
        }
    ));
};
$t->check(
    'and asking wrote nothing to the association table',
    0 === $writesIn($db->log)
);
$t->check(
    'a missing sync path id is never primary',
    false === FOG\Items\SyncPath::getPrimaryGroup(1, 0)
);

// A primary row: it is primary, another group of the same path is not.
$store->rows = [
    ['id' => 1, 'path' => 7, 'group' => 2, 'primary' => 0],
    ['id' => 2, 'path' => 7, 'group' => 3, 'primary' => 1],
    ['id' => 3, 'path' => 8, 'group' => 2, 'primary' => 1],
];
$t->check(
    'the flagged group is the primary group',
    true === FOG\Items\SyncPath::getPrimaryGroup(3, 7)
);
$t->check(
    'another group of the same path is not primary',
    false === FOG\Items\SyncPath::getPrimaryGroup(2, 7)
);
$t->check(
    'the primary of one path does not leak into another path',
    true === FOG\Items\SyncPath::getPrimaryGroup(2, 8)
    && false === FOG\Items\SyncPath::getPrimaryGroup(3, 8)
);

// Groups but no primary: nothing is promoted and nothing is written. A
// primary is never chosen automatically.
$store->rows = [
    ['id' => 1, 'path' => 7, 'group' => 5, 'primary' => 0],
    ['id' => 2, 'path' => 7, 'group' => 4, 'primary' => 0],
];
$db->log = [];
$t->check(
    'with no primary, no group is promoted and nothing is written',
    false === FOG\Items\SyncPath::getPrimaryGroup(4, 7)
    && false === FOG\Items\SyncPath::getPrimaryGroup(5, 7)
    && [] === $primaryOf(7)
    && 0 === $store->inserts
    && 0 === $writesIn($db->log)
);
$t->check(
    'with no primary, getPrimaryStorageGroup() has no id',
    0 === (int)(new FOG\Items\SyncPath(7))->getPrimaryStorageGroup()->get('id')
);
$store->rows[1]['primary'] = 1;
$t->check(
    'with a primary, getPrimaryStorageGroup() is the flagged group',
    4 === (int)(new FOG\Items\SyncPath(7))->getPrimaryStorageGroup()->get('id')
);

// setPrimaryGroup() moves the flag and leaves one primary.
FOG\Items\SyncPath::setPrimaryGroup(5, 7);
$t->check(
    'setPrimaryGroup() leaves exactly the named group primary',
    [5] === $primaryOf(7)
);

// The groups of a sync path are the association rows, with no fallback to
// the lowest storage group that an image has.
$store->rows = [];
$none = new FOG\Items\SyncPath(7);
$t->check(
    'a sync path with no association row has no storage groups',
    [] === array_values((array)$none->get('storagegroups'))
);
$store->rows = [
    ['id' => 1, 'path' => 7, 'group' => 5, 'primary' => 0],
    ['id' => 2, 'path' => 7, 'group' => 4, 'primary' => 1],
];
$some = new FOG\Items\SyncPath(7);
$t->check(
    'the storage groups are the associated groups',
    [4, 5] === array_map('intval', (function ($g) {
        sort($g);
        return $g;
    })((array)$some->get('storagegroups')))
);

// ---------------------------------------------------------------------------
// save() refuses a new row and a changed path: the REST routes reach this
// model, and the path names the folder FOG copies to other nodes.
// Row 7 of syncPaths is postdownloadscripts; nothing may be written.
// ---------------------------------------------------------------------------
$assocResponder = $db->responder;
$db->responder = function ($sql) {
    if (preg_match('/FROM `syncPaths`\s+WHERE `spID`/', $sql)) {
        return [
            'spID' => 7,
            'spName' => 'Post-download scripts',
            'spPath' => 'postdownloadscripts',
            'spIsEnabled' => 1,
            'spToReplicate' => 1,
            'spDeleteOnTarget' => 0,
            'spCreatedTime' => '2026-12-02 00:00:00',
            'spCreatedBy' => '',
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
    'save() refuses to create a sync path',
    false !== strpos(
        $refusal(function () {
            (new FOG\Items\SyncPath())
                ->set('name', 'Everything')
                ->set('path', 'ssl')
                ->save();
        }),
        'cannot be created'
    )
);
$t->check(
    'save() refuses to change the path of a sync path',
    false !== strpos(
        $refusal(function () {
            (new FOG\Items\SyncPath(7))->set('path', 'ssl')->save();
        }),
        'cannot be changed'
    )
);
$t->check(
    'save() with the path unchanged reaches the write',
    'wrote' === $refusal(function () {
        (new FOG\Items\SyncPath(7))->set('isEnabled', 0)->save();
    })
);

// ---------------------------------------------------------------------------
// save() and the primary group, through the real save().
//
// The responder answers the sync path row, keeps the association rows in
// $store, and also applies a DELETE and an INSERT, so the rows after save()
// show what the code wrote. assocSetter() inserts a missing row and
// setPrimaryGroup() inserts a missing row, so a primary group that the admin
// removed must not come back.
// ---------------------------------------------------------------------------
$db->responder = function ($sql, $params) use ($assocResponder, $store) {
    if (preg_match('/FROM `syncPaths`\s+WHERE `spID`/', $sql)) {
        return [
            'spID' => 7,
            'spName' => 'Post-download scripts',
            'spPath' => 'postdownloadscripts',
            'spIsEnabled' => 1,
            'spToReplicate' => 1,
            'spDeleteOnTarget' => 0,
            'spCreatedTime' => '2026-12-02 00:00:00',
            'spCreatedBy' => '',
        ];
    }
    if (false === strpos($sql, 'syncPathGroupAssoc')) {
        return null;
    }
    if (0 === strpos($sql, 'DELETE')) {
        // Remove the rows of the path whose group is in the bound values.
        $gone = array_map('intval', array_values(array_filter(
            $params,
            'is_numeric'
        )));
        foreach ($store->rows as $i => $row) {
            if (in_array((int)$row['group'], $gone, true)
                && in_array((int)$row['path'], $gone, true)
            ) {
                unset($store->rows[$i]);
            }
        }
        $store->rows = array_values($store->rows);
        return [];
    }
    if (0 === strpos($sql, 'INSERT')) {
        // INSERT (spgaSyncPathID, spgaStorageGroupID) VALUES (:a, :b), ...
        $values = array_values($params);
        for ($i = 0; $i + 1 < count($values); $i += 2) {
            $store->rows[] = [
                'id' => count($store->rows) + 100,
                'path' => (int)$values[$i],
                'group' => (int)$values[$i + 1],
                'primary' => 0,
            ];
        }
        ++$store->inserts;
        return [];
    }
    return $assocResponder($sql, $params);
};

// Removing the primary group: the row stays gone and nothing is promoted.
$store->rows = [
    ['id' => 1, 'path' => 7, 'group' => 2, 'primary' => 1],
    ['id' => 2, 'path' => 7, 'group' => 3, 'primary' => 0],
];
$store->inserts = 0;
$path = new FOG\Items\SyncPath(7);
$path->removeGroup([2]);
$path->save();
$t->check(
    'removing the primary group leaves it removed, with no primary row put back',
    [3] === $store->groupsOf(7) && [] === $primaryOf(7) && 0 === $store->insertCount()
);

// Removing another group: the primary stays.
$store->rows = [
    ['id' => 1, 'path' => 7, 'group' => 2, 'primary' => 1],
    ['id' => 2, 'path' => 7, 'group' => 3, 'primary' => 0],
];
$store->inserts = 0;
$path = new FOG\Items\SyncPath(7);
$path->removeGroup([3]);
$path->save();
$t->check(
    'removing another group keeps the primary',
    [2] === $store->groupsOf(7) && [2] === $primaryOf(7)
);

// Adding a group: the primary stays and the new group is not primary.
$store->rows = [
    ['id' => 1, 'path' => 7, 'group' => 2, 'primary' => 1],
];
$path = new FOG\Items\SyncPath(7);
$path->addGroup([4]);
$path->save();
$t->check(
    'adding a group keeps the primary and the new group is not primary',
    [2, 4] === $store->groupsOf(7) && [2] === $primaryOf(7)
);

$t->finish();
