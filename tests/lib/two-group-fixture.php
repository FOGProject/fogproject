<?php
/**
 * A fake database with two storage groups, for tests of where a task goes.
 *
 * Shared by tests/host-task-storage-resolution.test.php and
 * tests/multicast-split-by-storage-group.test.php (#2313). Include it after
 * FogTestHarness::boot() and FogTestHarness::fakeDb(). It installs its own
 * responder and PDO on the fake database and registers one
 * HOST_NEW_SETTINGS listener that reads $GLOBALS['hookMap'].
 *
 * The world it models:
 *
 *   storage group 3 "Building 1", master node 5 and image 7's primary group
 *   storage group 4 "Building 2", master node 6, and node 7 (not master)
 *   image 7, held by group 3 always and by group 4 when $GLOBALS['holds4']
 *   hosts 1 to 4, each assigned image 7
 *
 * Each row of a model the fixture reads is built by row() from that model's
 * $databaseFields. row() throws on a key that is not a declared column, so a
 * column rename in a model breaks the fixture instead of passing quietly. That
 * is the whole guarantee: the fixture does not check column types, and it
 * does not model any table other than the ones row() builds. An INSERT into
 * multicastSessions is added to the active list, as the real table would
 * answer the next read.
 *
 * hostImagingRates and hostDiskHealth (#2391) are answered from the rows a
 * test puts in $GLOBALS['rates'] and $GLOBALS['diskHealth'], for the reads of
 * HostImagingRate::suggestSplit() and HostDiskHealthManager::currentWorst().
 * $GLOBALS['rateReads'] counts the rate reads. A rate row may carry
 * hirLinkMbps; a row without it reads as an unknown link (#2469).
 *
 * The session insert records msPredictedSecs on the active session row, and
 * insertedRows('multicastSessions') returns it as bound. setImageSize() sets
 * image 7's size, which the predictions read (#2469).
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only, so a helper in tests/lib/ is invisible to it.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGCore;
use FOG\Router\Route;

/**
 * Stands in for FOGURLRequests: the node lookups ask whether a node is
 * reachable, and the answer here is always yes.
 */
class AlwaysOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new AlwaysOnline());

/**
 * One database row for $class: every column the model declares, '' unless
 * $values names it. A load runs arrayChangeKey() over the whole field map, so
 * a row missing a column warns on every read.
 *
 * @param string $class  The model.
 * @param array  $values The columns to set.
 *
 * @return array
 */
function row($class, array $values)
{
    $obj = FOGCore::getClass($class);
    $p = new \ReflectionProperty($obj, 'databaseFields');
    if (PHP_VERSION_ID < 80100) {
        $p->setAccessible(true);
    }
    $row = [];
    foreach ($p->getValue($obj) as $column) {
        $row[$column] = '';
    }
    // A key that is not a declared column is a typo or a renamed column.
    $unknown = array_diff_key($values, $row);
    if ($unknown) {
        throw new \InvalidArgumentException(
            $class . ' has no column ' . implode(', ', array_keys($unknown))
        );
    }
    return array_merge($row, $values);
}

/**
 * A storage group row.
 *
 * @param int    $id   The group id.
 * @param string $name Its name.
 *
 * @return array
 */
function groupRow($id, $name)
{
    return row('StorageGroup', ['ngID' => $id, 'ngName' => $name]);
}

/**
 * A storage node row.
 *
 * The node query LEFT JOINs its group, so a real row carries the group's
 * columns too.
 *
 * @param int  $id     The node id.
 * @param int  $group  Its group.
 * @param bool $master Is it the master.
 *
 * @return array
 */
function nodeRow($id, $group, $master)
{
    return array_merge(groupRow($group, 'Building ' . ($group - 2)), row('StorageNode', [
        'ngmID' => $id,
        'ngmMemberName' => 'node' . $id,
        'ngmGroupID' => $group,
        'ngmIsMasterNode' => $master ? 1 : 0,
        'ngmIsEnabled' => 1,
        'ngmHostname' => '10.0.0.' . $id,
        'ngmInterface' => 'eth' . $id,
        'ngmRootPath' => '/images',
        'ngmFTPPath' => '/images',
        'ngmUser' => 'fog',
        'ngmPass' => 'x',
        'ngmMaxClients' => 10,
        // Distinct per node, so a test can tell whose settings were read.
        'ngmMaxBitrate' => 'rate' . $id,
        'ngmHelloInterval' => 100 + $id
    ]));
}

// Does group 4 hold image 7? Read live by the responder.
$GLOBALS['holds4'] = false;
// hostID => ['node' => id|null, 'group' => id|null], what the listener sets.
$GLOBALS['hookMap'] = [];
// The HOST_NEW_SETTINGS payloads seen, as hostID list.
$GLOBALS['hookSeen'] = [];
// Active multicast session rows, and the cap on them (0 is no cap).
$GLOBALS['mcSessions'] = [];
$GLOBALS['mcMax'] = 0;
// Active tasks, as rows.
$GLOBALS['activeTasks'] = [];
// hostImagingRates rows (#2391), and how many statements read the table.
$GLOBALS['rates'] = [];
$GLOBALS['rateReads'] = 0;
// hostDiskHealth rows: hdhHostID, hdhTaskID, hdhResult, hdhDisk.
$GLOBALS['diskHealth'] = [];

/**
 * The host ids of the first `IN (...)` list of literal integers in $sql.
 *
 * @param string $sql The statement.
 *
 * @return array<int>
 */
function inListIds($sql)
{
    if (!preg_match('/IN \(([\d,\s]+)\)/', $sql, $m)) {
        return [];
    }
    return array_map('intval', explode(',', $m[1]));
}

/**
 * Answers HostImagingRate::suggestSplit()'s read from $GLOBALS['rates']:
 * the rows of the listed hosts, ordered by host, then newest first, as the
 * statement's ORDER BY asks.
 *
 * @param string $sql The statement.
 *
 * @return array
 */
function imagingRateRows($sql)
{
    $GLOBALS['rateReads']++;
    $ids = inListIds($sql);
    $rows = array_values(array_filter($GLOBALS['rates'], function ($r) use ($ids) {
        return in_array((int)$r['hirHostID'], $ids, true);
    }));
    usort($rows, function ($a, $b) {
        return [(int)$a['hirHostID'], $b['hirRecordedAt'], (int)$b['hirID']]
            <=> [(int)$b['hirHostID'], $a['hirRecordedAt'], (int)$a['hirID']];
    });
    return $rows;
}

/**
 * Answers HostDiskHealthManager::currentWorst()'s read from
 * $GLOBALS['diskHealth']: the rows of each listed host's highest task id,
 * under the statement's column aliases.
 *
 * @param string $sql The statement.
 *
 * @return array
 */
function diskHealthRows($sql)
{
    $ids = inListIds($sql);
    $latest = [];
    foreach ($GLOBALS['diskHealth'] as $r) {
        $h = (int)$r['hdhHostID'];
        if (in_array($h, $ids, true)) {
            $latest[$h] = max($latest[$h] ?? 0, (int)$r['hdhTaskID']);
        }
    }
    $out = [];
    foreach ($GLOBALS['diskHealth'] as $r) {
        $h = (int)$r['hdhHostID'];
        if (isset($latest[$h]) && $latest[$h] === (int)$r['hdhTaskID']) {
            $out[] = ['hostID' => $h, 'result' => $r['hdhResult'],
                'disk' => $r['hdhDisk'], 'model' => '', 'serial' => '',
                'date' => '2026-12-01 00:00:00'];
        }
    }
    return $out;
}

// The image query LEFT JOINs the type tables, so a real row carries their
// columns too. They are merged outside row(), which accepts declared columns.
$imageRow = array_merge(row('Image', [
    'imageID' => 7, 'imageName' => 'win', 'imagePath' => 'win',
    'imageEnabled' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1,
    'imageOSID' => 9, 'imageFormat' => 0, 'imageProtect' => 0
]), [
    'imageTypeName' => 'Single Disk', 'imageTypeValue' => 1,
    'imagePartitionTypeName' => 'Everything', 'imagePartitionTypeValue' => 1
]);
$macRow = row('MACAddressAssociation', [
    'hmID' => 1, 'hmHostID' => 1, 'hmMAC' => '00:11:22:33:44:55',
    'hmPrimary' => 1
]);
$hostRows = [];
foreach ([1, 2, 3, 4] as $hid) {
    $hostRows[] = array_merge(
        $imageRow,
        $macRow,
        row('Host', [
            'hostID' => $hid, 'hostName' => 'host' . $hid,
            'hostImage' => 7, 'hostPending' => 0
        ])
    );
}
$fixture = [
    'hosts' => $hostRows,
    'hostMAC' => [$macRow],
    'images' => [$imageRow],
    'nfsGroups' => [
        groupRow(3, 'Building 1'),
        groupRow(4, 'Building 2'),
    ],
    'nfsGroupMembers' => [
        nodeRow(5, 3, true),
        nodeRow(6, 4, true),
        nodeRow(7, 4, false),
    ],
    'taskTypes' => [
        row('TaskType', ['ttID' => 1, 'ttName' => 'Deploy', 'ttIcon' => 'd.png',
            'ttType' => 'down', 'ttIsAccess' => 'both']),
        row('TaskType', ['ttID' => 2, 'ttName' => 'Capture', 'ttIcon' => 'c.png',
            'ttType' => 'up', 'ttIsAccess' => 'host']),
        row('TaskType', ['ttID' => 8, 'ttName' => 'Multicast', 'ttIcon' => 'm.png',
            'ttType' => 'down', 'ttIsAccess' => 'both']),
    ],
];

/**
 * The imageGroupAssoc rows right now.
 *
 * @return array
 */
function imageGroupRows()
{
    $rows = [row('ImageAssociation', ['igaID' => 1, 'igaImageID' => 7,
        'igaStorageGroupID' => 3, 'igaPrimary' => 1])];
    if ($GLOBALS['holds4']) {
        $rows[] = row('ImageAssociation', ['igaID' => 2, 'igaImageID' => 7,
            'igaStorageGroupID' => 4, 'igaPrimary' => 0]);
    }
    return $rows;
}

/**
 * Narrows $rows by every `col` = v and `col` IN (...) of the statement's
 * WHERE clause, whether the values are literals (the raw PDO handle) or bound
 * (query()). A condition on a column the rows do not carry is ignored, so a
 * join's other table never empties the answer.
 *
 * @param array  $rows   The table's rows.
 * @param string $sql    The statement.
 * @param array  $params The bound values.
 *
 * @return array
 */
function whereFilter(array $rows, $sql, array $params)
{
    if (!preg_match('/WHERE(.+?)(?:ORDER BY|LIMIT|GROUP BY|$)/s', $sql, $w)) {
        return $rows;
    }
    preg_match_all(
        '/`(\w+)`\s*(=|IN)\s*(\([^)]*\)|\'[^\']*\'|:\w+)/',
        $w[1],
        $conds,
        PREG_SET_ORDER
    );
    foreach ($conds as $c) {
        $vals = [];
        preg_match_all('/\'([^\']*)\'|(:\w+)/', $c[3], $tokens, PREG_SET_ORDER);
        foreach ($tokens as $t) {
            if (!empty($t[2])) {
                $vals[] = (string)($params[$t[2]] ?? $params[ltrim($t[2], ':')] ?? '');
            } else {
                $vals[] = $t[1];
            }
        }
        if (!$vals) {
            $vals[] = trim($c[3], "'");
        }
        $rows = array_values(array_filter($rows, function ($r) use ($c, $vals) {
            return !array_key_exists($c[1], $r)
                || in_array((string)$r[$c[1]], $vals, true);
        }));
    }
    return $rows;
}

/**
 * The table a fixture read answers for.
 *
 * @param string $table The table.
 *
 * @return array
 */
function fixtureRows($table)
{
    global $fixture;
    if ('imageGroupAssoc' === $table) {
        return imageGroupRows();
    }
    if ('multicastSessions' === $table) {
        return $GLOBALS['mcSessions'];
    }
    if ('tasks' === $table) {
        return $GLOBALS['activeTasks'];
    }
    if ('nfsGroupMembers' === $table) {
        // A test sets $GLOBALS['disabledNodes'] to disable some nodes.
        $rows = $fixture[$table];
        foreach ($rows as &$node) {
            if (in_array((int)$node['ngmID'], (array)($GLOBALS['disabledNodes'] ?? []), true)) {
                $node['ngmIsEnabled'] = 0;
            }
        }
        unset($node);
        return $rows;
    }
    return $fixture[$table] ?? [];
}

// The fake database the test installed with FogTestHarness::fakeDb().
/** @var FogFakeDb $db */
$db = FogTestHarness::getStatic('FOGBase', 'DB');

// Route::listem() prepares on the raw PDO handle, not on query(). Answer
// those from the same fixture, narrowed by any `where` conditions.
$db->pdo = new class extends FogFakePdo {
    public function prepare($sql)
    {
        $placement = $this->legacyPlacementStatement($sql);
        if (null !== $placement) {
            return $placement;
        }
        $this->log[] = $sql;
        $lock = $this->lockStatement($sql);
        if (null !== $lock) {
            return $lock;
        }
        preg_match('/FROM `(\w+)`/', $sql, $m);
        $rows = whereFilter(fixtureRows($m[1] ?? ''), $sql, []);
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            $n = count($rows);
            return new FogFakeStatement([[0 => $n, 'cnt' => $n, 'total' => $n]]);
        }
        if (preg_match_all('/JOIN `(\w+)`/', $sql, $j)) {
            foreach ($j[1] as $joined) {
                foreach ($rows as &$r) {
                    $r = array_merge(fixtureRows($joined)[0] ?? [], $r);
                }
                unset($r);
            }
        }
        return new FogFakeStatement($rows);
    }
};

$inserts = [];
$updates = [];
$db->responder = function ($sql, $params) use ($db, &$inserts, &$updates) {
    if (preg_match('/^\s*INSERT INTO `(\w+)`/i', $sql, $m)) {
        $inserts[] = ['table' => $m[1], 'sql' => $sql, 'params' => $params];
        if ('multicastSessions' === $m[1]) {
            // The next read of the active sessions sees this one, and the
            // next insert id is a new one, as on the real table.
            $port = 0;
            $predicted = null;
            foreach ($params as $key => $val) {
                if (preg_match('/^:?msBasePort_/', $key)) {
                    $port = (int)$val;
                }
                if (preg_match('/^:?msPredictedSecs_/', $key)) {
                    $predicted = $val;
                }
            }
            $db->nextInsertId = 100 + count($GLOBALS['mcSessions']);
            $GLOBALS['mcSessions'][] = row('MulticastSession', [
                'msID' => $db->nextInsertId,
                'msBasePort' => $port,
                'msState' => 1,
                'msPredictedSecs' => $predicted
            ]);
        }
        if ('tasks' === $m[1]) {
            $n = 0;
            foreach ($params as $key => $val) {
                if (preg_match('/^:?hostID_\d+$/', $key)) {
                    $n++;
                }
            }
            $db->nextInsertId = 500 + count($inserts);
            $db->affected = max(1, $n);
        }
        return [];
    }
    if (preg_match('/^\s*(UPDATE|DELETE)/i', $sql)) {
        $updates[] = ['sql' => $sql, 'params' => $params];
        return [];
    }
    if (false !== stripos($sql, 'information_schema')) {
        return [];
    }
    // SiteScope::sitesInUse() reads one row with a cnt key. A fixture with
    // no sites in use answers 0 (#2661), not the list shape COUNT gets below.
    if (false !== strpos($sql, 'FROM `sites` WHERE `siteCatchAll` IS NULL')) {
        return ['cnt' => 0];
    }
    if (!preg_match('/FROM `(\w+)`/i', $sql, $m)) {
        return null;
    }
    $table = $m[1];
    if ('hostImagingRates' === $table) {
        return imagingRateRows($sql);
    }
    if ('hostDiskHealth' === $table) {
        return diskHealthRows($sql);
    }
    if (preg_match('/SELECT\s+COUNT/i', $sql)) {
        $n = count(fixtureRows($table));
        return [['total' => $n, 'cnt' => $n, 0 => $n]];
    }
    if ('globalSettings' === $table) {
        $settings = [];
        if (false !== strpos($sql, 'FOG_MULTICAST_MAX_SESSIONS')) {
            $settings[] = ['settingKey' => 'FOG_MULTICAST_MAX_SESSIONS',
                'settingValue' => (string)$GLOBALS['mcMax']];
        }
        return $settings;
    }
    $rows = whereFilter(fixtureRows($table), $sql, $params);
    // A single-entity load reads fetch()->get() as ONE row; a manager find
    // reads a list. Tell them apart by the load's shape.
    if (preg_match('/WHERE `(\w+)`=:id\b/', $sql, $m)) {
        $id = $params[':id'] ?? $params['id'] ?? null;
        foreach ($rows as $row) {
            if ((string)($row[$m[1]] ?? '') === (string)$id) {
                return $row;
            }
        }
        return [];
    }
    return $rows;
};

// The Location plugin's seat: set the node and/or group a host is sent to.
// A real listener receives the payload by reference and assigns through it.
$hookManager = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hookManager->register(
    'HOST_NEW_SETTINGS',
    function (array $args) {
        $hostID = (int)$args['Host']->get('id');
        $GLOBALS['hookSeen'][] = $hostID;
        $set = $GLOBALS['hookMap'][$hostID] ?? null;
        if (null === $set) {
            return;
        }
        if (!empty($set['node'])) {
            $args['StorageNode'] = new \FOG\Items\StorageNode($set['node']);
        }
        if (!empty($set['group'])) {
            $args['StorageGroup'] = new \FOG\Items\StorageGroup($set['group']);
        }
    }
);

/**
 * Sets FOG_MULTICAST_MAX_SESSIONS. The settings cache lasts the whole
 * process, so the value is written into it as well as into the fixture.
 *
 * @param int $max The cap; 0 is no cap.
 *
 * @return void
 */
function setMaxSessions($max)
{
    $GLOBALS['mcMax'] = $max;
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        ['FOG_MULTICAST_MAX_SESSIONS' => ['value' => (string)$max, 'ts' => time()]]
    );
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
}

/**
 * Sets image 7's size column: one size per partition, joined by colons.
 *
 * @param string $size The column value, such as "10737418240:10737418240".
 *
 * @return void
 */
function setImageSize($size)
{
    $GLOBALS['fixture']['images'][0]['imageSize'] = (string)$size;
}

/**
 * The object the callers pass: the tasktype getter's output, not a TaskType.
 *
 * Named for this fixture: other tests define a taskTypeObject() of their
 * own, and PHPStan resolves a function name across every test it analyzes.
 *
 * @param int $id The task type.
 *
 * @return mixed
 */
function twoGroupTaskType($id)
{
    Route::indiv('tasktype', $id);
    return json_decode(Route::getData());
}

/**
 * Rows (as the INSERT's bound values) written to $table, one per row number.
 *
 * @param string $table The table.
 *
 * @return array
 */
function insertedRows($table)
{
    global $inserts;
    $rows = [];
    foreach ($inserts as $ins) {
        if ($table !== $ins['table']) {
            continue;
        }
        $byRow = [];
        foreach ($ins['params'] as $key => $val) {
            // A batch insert names hostID_0 ...; a save() names
            // taskHostID_insert.
            if (preg_match('/^:?(\w+?)_(\d+|insert)$/', $key, $m)) {
                $byRow[(int)$m[2]][$m[1]] = $val;
            }
        }
        foreach ($byRow as $r) {
            $rows[] = $r;
        }
    }
    return $rows;
}
