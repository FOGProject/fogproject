<?php
/**
 * Shared rig for the /api/v1 data-layer tests (ADR 0050 section 9).
 *
 * Builds on tests/lib/api-route-cgi.php: the real Route runs in a php-cgi
 * child on the fake database. This file shapes what the fake answers: a list
 * returns rows whose columns carry the values in v1GoldenOverrides(), and a
 * single GET (or the load before an update) returns one row built from the
 * same values. A test file requires this file, and the child calls
 * apiRouteRigHook() through apiRouteChild().
 *
 * Child environment read by the hook: SNAP_V1_CLASS (the class under test),
 * SNAP_V1_ROWS (how many rows a list returns, default 2), SNAP_V1_DEPLOYED (a
 * host's DATETIME), SNAP_V1_LASTPING (a host's server-owned DATETIME), SNAP_V1_CREATED (a host's TIMESTAMP), SNAP_EPOCH (`<zone>|<boundary UTC>`: the install crossed
 * the UTC storage boundary), SNAP_V1_SQL=1 (the error log names every
 * statement), SNAP_V1_TASKTYPES=1 (task type 1 exists), SNAP_V1_WRITES=1 (the error log names the bound values of every
 * INSERT and UPDATE) and SNAP_V1_BINDS=1 (the error log names every value a
 * list query bound). SNAP_V1_TEXTIDS=1 makes an integer column arrive as
 * text. SNAP_V1_SAVEDFILTERS=1 gives the user two saved filters, the first
 * modified at SNAP_V1_SFMODIFIED. SNAP_V1_CLEANBOOT is an image's stored
 * cleanBootEntries.
 *
 * DB-free. Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

require_once __DIR__ . '/api-route-cgi.php';

/**
 * The column values the fake serves, by class. A column not named here keeps
 * the fake's own marker value.
 *
 * @return array
 */
function v1GoldenOverrides()
{
    $all = [
        'host' => [
            'hostCreateDate' => '2026-12-12 14:03:00',
            'hostLastDeploy' => '0000-00-00 00:00:00',
            'hostLastPing' => '2026-12-10 08:00:00',
            'hostLastCheckin' => '',
            'hostPending' => '1',
            'hostEnforce' => '0',
            'hostImage' => '',
            'hostDesc' => '',
        ],
        'image' => [
            'imageDateTime' => '2026-11-01 09:15:30',
            'imageLastDeploy' => '',
            'imageEnabled' => '1',
            'imageReplicate' => '0',
            'imageProtect' => '0',
            'imageEngine' => 'partclone',
            'imageWimCompress' => 'max',
            'imageCleanBootEntries' => '0',
            'imageWimIndex' => '1',
            'imageWimAppliedBytes' => '0',
            'imageWimRecovery' => '0',
            'imageWimSourceID' => null,
            'imageDataState' => '0',
            'imageWimFastStartupOff' => '0',
        ],
        'snapin' => [
            'sCreateDate' => '2026-10-05 22:00:00',
            'sEnabled' => '1',
            'sShutdown' => '0',
            'sHideLog' => '1',
            'sPackType' => '0',
            'sReturnCodes' => '',
            'sTimeout' => 0,
        ],
        'group' => [
            'groupDateTime' => '2026-09-09 01:02:03',
            'groupAutoSpeedSplit' => '1',
        ],
        'storagenode' => [
            'ngmGraphEnabled' => '1',
            'ngmServeHttps' => '0',
            'ngmPullHttps' => '1',
            'ngmGraphColor' => '',
            'ngmMaxClients' => 0,
        ],
        'task' => [
            'taskCreateTime' => '2026-12-01 10:00:00',
            'taskCheckIn' => '',
            'taskScheduledStartTime' => '2026-12-13 01:00:00',
            'taskStateChangedTime' => '0000-00-00 00:00:00',
            'taskWOL' => '1',
            'taskFirmwareFirst' => '0',
            'taskHostID' => '',
        ],
        'user' => [
            'uCreateDate' => '2026-08-01 12:30:00',
            'uAllowAPI' => '1',
            'uAPIOnly' => '0',
            'uDisabled' => '0',
            'uAPIOffBy' => '',
        ],
        'setting' => [
            'settingValue' => 'plain',
        ],
    ];
    // SNAP_V1_DEPLOYED=<value>: a host's DATETIME the case chooses.
    if ('' !== (string)getenv('SNAP_V1_DEPLOYED')) {
        $all['host']['hostLastDeploy'] = (string)getenv('SNAP_V1_DEPLOYED');
    }

    // SNAP_V1_LASTPING=<value>: a host's server-owned DATETIME.
    if ('' !== (string)getenv('SNAP_V1_LASTPING')) {
        $all['host']['hostLastPing'] = (string)getenv('SNAP_V1_LASTPING');
    }

    // SNAP_V1_CREATED=<value>: a host's TIMESTAMP the case chooses.
    if ('' !== (string)getenv('SNAP_V1_CREATED')) {
        $all['host']['hostCreateDate'] = (string)getenv('SNAP_V1_CREATED');
    }

    // SNAP_V1_CLEANBOOT=<value>: an image's boot entry cleanup.
    if ('' !== (string)getenv('SNAP_V1_CLEANBOOT')) {
        $all['image']['imageCleanBootEntries'] = (string)getenv('SNAP_V1_CLEANBOOT');
    }

    return $all;
}

/**
 * The primary key column and table of each class, for the single GET.
 *
 * @return array class => [table, key column]
 */
function v1GoldenKeys()
{
    return [
        'host' => ['hosts', 'hostID'],
        'image' => ['images', 'imageID'],
        'snapin' => ['snapins', 'sID'],
        'group' => ['groups', 'groupID'],
        'storagenode' => ['nfsGroupMembers', 'ngmID'],
        'task' => ['tasks', 'taskID'],
        'setting' => ['globalSettings', 'settingID'],
    ];
}

/**
 * Shapes what the fake database answers, in the child.
 *
 * @param object $db The fake database.
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $class = (string)getenv('SNAP_V1_CLASS');
    $over = v1GoldenOverrides()[$class] ?? [];
    // A host's MAC load logs through it.
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    // The fake answers no LIMIT: a paged case names how many rows it returns.
    $db->pdo->rowCount = '' !== (string)getenv('SNAP_V1_ROWS') ? (int)getenv('SNAP_V1_ROWS') : 2;
    // SNAP_V1_TEXTIDS=1: an integer column arrives as text, as the PDO
    // driver answers it on PHP 7.4. The names, ids and unisearch cases need
    // it: without it the fake already answers an int and no test can fail.
    $textIds = '1' === (string)getenv('SNAP_V1_TEXTIDS');
    $db->pdo->rowFactory = function ($cols, $n) use ($over, $textIds) {
        $row = FogFakePdo::defaultRow($cols, $n);
        foreach ($over as $col => $value) {
            if (array_key_exists($col, $row)) {
                $row[$col] = $value;
            }
        }
        if ($textIds) {
            foreach ($row as $col => $value) {
                if (is_int($value)) {
                    $row[$col] = (string)$value;
                } elseif (1 === preg_match('/^(\w*ID|\w*Id|id)$/', (string)$col)) {
                    // A key column the default row marks as text (users.uId).
                    $row[$col] = (string)$n;
                }
            }
        }

        return $row;
    };
    // SNAP_V1_SQL=1: the child's error log names every statement it ran.
    if ('1' === (string)getenv('SNAP_V1_SQL')) {
        register_shutdown_function(function () use ($db) {
            foreach (array_merge($db->log, $db->pdo->log) as $sql) {
                error_log('SQL: ' . preg_replace('/\s+/', ' ', (string)$sql));
            }
        });
    }
    // SNAP_V1_BINDS=1: the error log names every value a list query bound.
    if ('1' === (string)getenv('SNAP_V1_BINDS')) {
        register_shutdown_function(function () use ($db) {
            foreach ($db->pdo->bindLog as $bound) {
                error_log('BIND ' . json_encode($bound['val']));
            }
        });
    }
    $base = $db->responder;
    $keys = v1GoldenKeys()[$class] ?? null;
    $epoch = (string)getenv('SNAP_EPOCH');
    $writes = '1' === (string)getenv('SNAP_V1_WRITES');
    $taskTypes = '1' === (string)getenv('SNAP_V1_TASKTYPES');
    $db->responder = function ($sql, $params) use ($db, $base, $over, $keys, $epoch, $writes, $taskTypes, $textIds) {
        // A bulk update's row query: the class holds ids 1 to rowCount.
        $asked = null === $keys
            ? null
            : fogFakeJoinIds($sql, $params, $keys[0], $keys[1]);
        if (null !== $asked) {
            $rows = [];
            foreach ($asked as $id) {
                if ($id >= 1 && $id <= $db->pdo->rowCount) {
                    $rows[] = [$keys[1] => $id];
                }
            }

            return $rows;
        }
        // SNAP_V1_TASKTYPES=1: task type 1 exists, so the task-type gate
        // (a permission per ttID) lets a task row through.
        if ($taskTypes && false !== strpos($sql, 'FROM `taskTypes`')) {
            return [['ttID' => 1, 'ttName' => 'Deploy']];
        }
        // SNAP_V1_SAVEDFILTERS=1: the caller's saved filters. The first
        // was modified at SNAP_V1_SFMODIFIED, the second never (NULL).
        if ('1' === (string)getenv('SNAP_V1_SAVEDFILTERS')
            && false !== strpos($sql, 'FROM `savedFilters` f')
        ) {
            $stamp = '' !== (string)getenv('SNAP_V1_SFMODIFIED')
                ? (string)getenv('SNAP_V1_SFMODIFIED')
                : '2026-12-10 09:30:00';
            $row = [
                'sfID' => '1', 'sfUserID' => '1', 'sfName' => 'mine',
                'sfValue' => 'v', 'sfModifiedTime' => $stamp,
                'creatorName' => 'tom', 'viaUser' => '0', 'viaGroup' => '0',
                'viaRole' => '0'
            ];

            return [
                $row,
                ['sfID' => '2', 'sfName' => 'never', 'sfModifiedTime' => null]
                    + $row
            ];
        }
        // SNAP_EPOCH: the row StorageEpoch reads.
        if ('' !== $epoch && false !== strpos($sql, 'FROM `storageEpoch`')) {
            list($zone, $boundary) = explode('|', $epoch, 2);

            return [
                'seBoundary' => $boundary,
                'seZone' => $zone,
                'seDbZone' => '+00:00',
                'seSchema' => 396,
            ];
        }
        // SNAP_V1_WRITES: what a save() would write, once per statement.
        if ($writes
            && 1 === preg_match('/^\s*(INSERT|UPDATE)\b/i', $sql)
            && 1 !== preg_match('/`(hookEvents|auditLog|auditChange)`/', $sql)
        ) {
            error_log('WRITE ' . json_encode($params));
        }
        // SNAP_V1_TEXTIDS=1: the id and name (or one column) selects of
        // names(), ids() and unisearch() answer two rows. The fake answers
        // nothing for them otherwise. A configuration read puts a space
        // after its comma and does not match.
        if ($textIds
            && 1 === preg_match('/^\s*SELECT\s+((?:`\w+`,?)+)\s+FROM\s+`(\w+)`/i', FogFakePdo::plainColumns($sql), $m)
            && 'hookEvents' !== $m[2]
            && false === strpos($sql, 'COUNT(')
        ) {
            $rows = [];
            $cols = explode(',', str_replace('`', '', $m[1]));
            for ($n = 1; $n <= 2; $n++) {
                $rows[] = call_user_func($db->pdo->rowFactory, $cols, $n);
            }

            return $rows;
        }
        // The storage nodes of a list, loaded in one statement.
        if ('nfsGroupMembers' === ($keys[0] ?? '')
            && false !== strpos($sql, 'FROM `nfsGroupMembers`')
            && false !== strpos($sql, ':loadmany')
        ) {
            $rows = [];
            foreach ((array)$params as $id) {
                $rows[] = ['ngmID' => (int)$id] + (array)$over + v1GoldenMarkerRow('nfsGroupMembers');
            }

            return $rows;
        }
        if (null !== $keys
            && false !== strpos($sql, 'FROM `' . $keys[0] . '`')
            && false !== strpos($sql, ':id')
            && false === strpos($sql, 'COUNT(')
        ) {
            $row = [];
            foreach ((array)$over as $col => $value) {
                $row[$col] = $value;
            }
            $row[$keys[1]] = 1;

            return $row + v1GoldenMarkerRow($keys[0]);
        }

        return call_user_func($base, $sql, $params);
    };
}

/**
 * A full row for a table: every column of the class that owns it, filled.
 *
 * @param string $table The table.
 *
 * @return array
 */
function v1GoldenMarkerRow($table)
{
    static $byTable = [
        'hosts' => 'Host', 'images' => 'Image', 'snapins' => 'Snapin',
        'groups' => 'Group', 'nfsGroupMembers' => 'StorageNode',
        'tasks' => 'Task', 'globalSettings' => 'Setting',
    ];
    $vars = \FOG\Base\FOGCore::getClass($byTable[$table], '', true);
    $row = [];
    // The image load joins these tables' columns in; an absent one is a
    // warning and a missing relation. First, so the image's own columns win.
    if ('images' === $table) {
        foreach (['OS', 'ImagePartitionType', 'ImageType', 'Architecture'] as $joined) {
            $joinedVars = \FOG\Base\FOGCore::getClass($joined, '', true);
            foreach ($joinedVars['databaseFields'] as $column) {
                $row[$column] = '';
            }
        }
    }
    foreach ($vars['databaseFields'] as $property => $column) {
        $row[$column] = $property . '-1';
    }
    // isValid() needs every required field filled with a real value.
    foreach ((array)$vars['databaseFieldsRequired'] as $required) {
        $row[$vars['databaseFields'][$required]] = 1;
    }
    if ('images' === $table) {
        // This fixture represents a captured image with a configured operating system.
        $row['imageOSID'] = 1;
        $row['imageDetectOS'] = 0;
    }
    $row[$vars['databaseFields']['name']] = 'one';
    foreach (v1GoldenOverrides() as $over) {
        foreach ($over as $col => $value) {
            if (array_key_exists($col, $row)) {
                $row[$col] = $value;
            }
        }
    }
    // The task's host is optional: a hostless task carries a boot token.
    if ('tasks' === $table) {
        $row['taskTokenHash'] = 'token';
        $row['hmMAC'] = '00:11:22:33:44:55';
    }

    return $row;
}
