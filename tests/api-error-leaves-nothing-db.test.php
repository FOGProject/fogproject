<?php
/**
 * An API write that answers an error leaves no change (#3392).
 *
 * The writes of one edit or one create ran one by one, so a rule that refused
 * late left the earlier rows: a group edit answered 406 and had already
 * changed the grants, a host edit had already changed the MACs, a create
 * without a name had already changed the hosts, and POST /group/join kept the
 * first group when the second failed. Route::edit(), Route::create() and the
 * group join now run in one transaction. ASSOCIATION_UPDATED fires after the
 * COMMIT, and a refusal's audit row is written again after the ROLLBACK.
 *
 * A printer of an unknown type answered 404 "No such printer" and was stored.
 * It is now refused on `config`.
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php). The stored rows are
 * compared before and after.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-error-leaves-nothing-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Records every ASSOCIATION_UPDATED the child fires.
 *
 * @param object $db The rig's database.
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $log = (string)getenv('SNAP_EVENT_LOG');
    if ('' === $log) {
        return;
    }
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        new class ($log) {
            private $_log;

            public function __construct($log)
            {
                $this->_log = $log;
            }

            public function processEvent($event, $args = [])
            {
                if ('ASSOCIATION_UPDATED' === $event) {
                    file_put_contents($this->_log, $args['item'] . "\n", FILE_APPEND);
                }
            }

            public function __call($name, $args)
            {
                return null;
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api error leaves nothing: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$constraints = require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php';
foreach ($constraints as $key) {
    if (empty($key['enabled']) || !isset($manifest['tables'][$key['child']], $manifest['tables'][$key['parent']])) {
        continue;
    }
    $pdo->exec(
        "ALTER TABLE `{$key['child']}` ADD FOREIGN KEY (`{$key['column']}`) "
        . "REFERENCES `{$key['parent']}` (`{$key['pcolumn']}`)"
    );
}
$pdo->exec("SET SESSION sql_mode = ''");
foreach (
    [
        "INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'admin')",
        "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*')",
        "INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1)",
        "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 't', 't')",
        "INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'Everything', 'all')",
        "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')",
        "INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES (1, 'Queued'), (3, 'In-Progress')",
        "INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttType`, `ttIsAdvanced`, `ttIsAccess`) VALUES (1, 'Deploy', 'fog', '0', 'both')",
        "UPDATE `globalSettings` SET `settingValue` = '0' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_ENABLED'",
    ] as $sql
) {
    $pdo->exec($sql);
}

$tables = [
    'hosts', 'hostMAC', 'groups', 'groupMembers', 'snapinAssoc', 'printerAssoc',
    'moduleStatusByHost', 'groupSnapinAssoc', 'groupPrinterAssoc', 'groupModuleAssoc',
    'images', 'imageGroupAssoc', 'snapins', 'snapinGroupAssoc', 'printers',
    'scheduledTasks', 'tasks',
];
$seed = static function () use ($pdo, $tables) {
    $pdo->exec('SET SESSION foreign_key_checks = 0');
    foreach (array_merge($tables, ['modules']) as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('SET SESSION foreign_key_checks = 1');
    foreach (
        [
            "INSERT INTO `images` (`imageID`,`imageName`,`imagePath`,`imageTypeID`,`imagePartitionTypeID`,`imageOSID`) VALUES (1,'i1','i1',1,1,1),(2,'i2','i2',1,1,1)",
            "INSERT INTO `hosts` (`hostID`,`hostName`,`hostImage`) VALUES (1,'host1',1),(2,'host2',1)",
            "INSERT INTO `hostMAC` (`hmHostID`,`hmMAC`,`hmPrimary`) VALUES (1,'00:00:00:00:00:01','1'),(1,'00:00:00:00:00:11','0'),(2,'00:00:00:00:00:02','1')",
            "INSERT INTO `groups` (`groupID`,`groupName`) VALUES (1,'group1')",
            "INSERT INTO `snapins` (`sID`,`sName`,`sFilePath`) VALUES (1,'s1','f'),(2,'s2','g')",
            "INSERT INTO `printers` (`pID`,`pAlias`,`pConfig`) VALUES (1,'p1','Local'),(2,'p2','Local')",
            "INSERT INTO `modules` (`id`,`name`,`short_name`) VALUES (1,'m1','m1')",
            "INSERT INTO `groupMembers` (`gmHostID`,`gmGroupID`) VALUES (1,1)",
            "INSERT INTO `groupSnapinAssoc` (`gsaGroupID`,`gsaSnapinID`) VALUES (1,1)",
            "INSERT INTO `groupModuleAssoc` (`gmaGroupID`,`gmaModuleID`) VALUES (1,1)",
            "INSERT INTO `imageGroupAssoc` (`igaImageID`,`igaStorageGroupID`) VALUES (1,1),(2,1)",
            "INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`,`sgaStorageGroupID`) VALUES (1,1),(2,1)",
            "INSERT INTO `scheduledTasks` (`stID`,`stName`,`stType`,`stTaskTypeID`,`stIsGroup`,`stGroupHostID`) VALUES (1,'ht','S',1,0,2)",
        ] as $sql
    ) {
        $pdo->exec($sql);
    }
};
$busy = static function () use ($pdo) {
    $pdo->exec('SET SESSION foreign_key_checks = 0');
    $pdo->exec("INSERT INTO `tasks` (`taskID`,`taskName`,`taskHostID`,`taskStateID`,`taskTypeID`) VALUES (1,'t',1,3,1)");
    $pdo->exec('SET SESSION foreign_key_checks = 1');
};
$dump = static function () use ($pdo, $tables) {
    $out = [];
    foreach ($tables as $table) {
        $out[$table] = array_map('json_encode', $pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC));
        sort($out[$table]);
    }
    return $out;
};
$changed = static function ($before, $after) {
    return array_keys(array_filter($before, static function ($rows, $table) use ($after) {
        return $rows !== $after[$table];
    }, ARRAY_FILTER_USE_BOTH));
};
$one = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};
$eventLog = tempnam(sys_get_temp_dir(), 'fog-events-');
$run = static function ($method, $uri, $body, array $env = [], $pre = null) use ($db, $seed, $dump, $changed, $eventLog) {
    $seed();
    if ($pre) {
        $pre();
    }
    file_put_contents($eventLog, '');
    $before = $dump();
    $r = wsafeRequest(__FILE__, $db, $method, $uri, json_encode((object)$body), $env + ['SNAP_EVENT_LOG' => $eventLog]);
    $r['changed'] = $changed($before, $dump());
    $r['events'] = array_values(array_filter(explode("\n", (string)file_get_contents($eventLog))));
    $r['json'] = json_decode($r['body'], true) ?: [];
    return $r;
};
$refused = static function ($label, $r, $status) use ($t) {
    $t->check("$label: answers $status (got {$r['status']} {$r['body']})", $status === $r['status']);
    $t->check("$label: no row changes (got " . implode(',', $r['changed']) . ')', [] === $r['changed']);
    $t->check("$label: no association event (got " . implode(',', $r['events']) . ')', [] === $r['events']);
};
$mac = static function ($n) {
    return '00:00:00:00:00:' . $n;
};

foreach (['/fog' => false, '/fog/api/v1' => true] as $p => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    // v1 answers a refused field 422 and a refused state 409.
    $invalid = $v1 ? 422 : 400;
    $state = $v1 ? 422 : 406;
    $lists = ['snapins' => [], 'printers' => [2], 'modules' => [], 'imageID' => 2];

    $refused("$label group edit, host in a task", $run('PUT', "$p/group/1", $lists, [], $busy), $state);
    $refused("$label group join edit, host in a task", $run('PUT', "$p/group/join", ['ids' => [1]] + $lists, [], $busy), $state);
    $refused("$label host edit, macs then a bad image", $run('PUT', "$p/host/1", ['macs' => [$mac('01'), $mac('22')], 'imageID' => 999999]), $invalid);
    $refused("$label host edit, primac then a bad image", $run('PUT', "$p/host/1", ['primac' => $mac('33'), 'imageID' => 999999]), $invalid);
    $r = $run('PUT', "$p/host/1", ['macs' => [$mac('01')], 'primac' => 'zz']);
    $t->check("$label host edit, bad primac: an error (got {$r['status']})", $r['status'] >= 400 && $r['status'] < 500);
    $t->check("$label host edit, bad primac: no row changes", [] === $r['changed']);
    $pdo->exec("UPDATE `globalSettings` SET `settingValue` = '1' WHERE `settingKey` = 'FOG_SNAPIN_LIMIT'");
    $pdo->exec("INSERT IGNORE INTO `globalSettings` (`settingKey`,`settingDesc`,`settingValue`,`settingCategory`) VALUES ('FOG_SNAPIN_LIMIT','','1','x')");
    $r = $run('PUT', "$p/host/1", ['macs' => [$mac('01'), $mac('22')], 'snapins' => [1, 2]]);
    $t->check("$label host edit over the snapin limit: an error (got {$r['status']})", $r['status'] >= 400 && $r['status'] < 500);
    $t->check("$label host edit over the snapin limit: no row changes", [] === $r['changed']);
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_SNAPIN_LIMIT'");

    $r = $run('POST', "$p/group", ['hosts' => [2], 'imageID' => 2]);
    $t->check("$label group create without a name: an error (got {$r['status']})", $r['status'] >= 400 && $r['status'] < 500);
    $t->check("$label group create without a name: no row changes (got " . implode(',', $r['changed']) . ')', [] === $r['changed']);
    $t->check("$label group create without a name: no association event", [] === $r['events']);

    $r = $run('POST', "$p/group/join", ['names' => ['a', str_repeat('b', 300)], 'hosts' => [2]]);
    $refused("$label group join, a long name", $r, $invalid);
    $t->check("$label group join, a long name: errors[] names `names`", ['names'] === array_column((array)($r['json']['errors'] ?? []), 'field'));

    // A successful write still commits, and its events fire.
    $r = $run('PUT', "$p/host/1", ['macs' => [$mac('01'), $mac('22')], 'imageID' => 2, 'snapins' => [2]]);
    $t->check("$label host edit: 200 (got {$r['status']} {$r['body']})", 200 === $r['status']);
    $t->check("$label host edit: the image is stored", 2 === (int)$one('SELECT `hostImage` FROM `hosts` WHERE `hostID` = 1'));
    $t->check("$label host edit: the MAC is stored", 1 === (int)$one("SELECT COUNT(*) FROM `hostMAC` WHERE `hmMAC` = '{$mac('22')}'"));
    $t->check("$label host edit: the snapin event fires", in_array('snapin', $r['events'], true));
    $r = $run('POST', "$p/group/join", ['names' => ['a', 'b'], 'hosts' => [2]]);
    $t->check("$label group join: 201 (got {$r['status']})", 201 === $r['status']);
    $t->check("$label group join: two groups are stored", 3 === (int)$one('SELECT COUNT(*) FROM `groups`'));
    $t->check("$label group join: events fire", [] !== $r['events']);

    // An empty imageID clears the image, as null does. It was bound as '',
    // which a strict server refuses.
    $r = $run('PUT', "$p/group/1", ['imageID' => '']);
    $t->check("$label group imageID empty: 200 (got {$r['status']} {$r['body']})", 200 === $r['status']);
    $t->check("$label group imageID empty: the member has no image", null === $one('SELECT `hostImage` FROM `hosts` WHERE `hostID` = 1'));

    // A printer of no known type is refused, with nothing stored.
    foreach (['no type' => [], 'bad type' => ['config' => 'zz']] as $how => $extra) {
        $r = $run('POST', "$p/printer", ['name' => 'n1'] + $extra);
        $refused("$label printer create, $how", $r, $invalid);
        $t->check("$label printer create, $how: errors[] names config", ['config'] === array_column((array)($r['json']['errors'] ?? []), 'field'));
    }
    foreach (['iPrint', 'Network', 'local', 'CUPS'] as $type) {
        $r = $run('POST', "$p/printer", ['name' => 'n1', 'config' => $type]);
        $t->check("$label printer create $type: created (got {$r['status']} {$r['body']})", ($v1 ? 201 : 200) === $r['status']);
        $t->check("$label printer create $type: it reads back", 'n1' === ($r['json']['name'] ?? ''));
    }
    $refused("$label printer edit to a bad type", $run('PUT', "$p/printer/1", ['config' => 'zz']), $invalid);

    // A permission refusal inside the write keeps its audit row.
    $denied = "SELECT COUNT(*) FROM `auditLog` WHERE `alOutcome` = 'denied' AND `alType` = 'access.task'";
    $perms = ['SNAP_PERMS' => 'scheduledtask.view,scheduledtask.create,scheduledtask.edit,task.view,task.create,task.edit'];
    foreach (['PUT' => ["$p/scheduledtask/1", ['name' => 'x']], 'POST' => ["$p/scheduledtask", ['name' => 'x', 'type' => 'S', 'taskTypeID' => 1, 'hostID' => 2]]] as $method => $case) {
        $was = (int)$one($denied);
        $r = $run($method, $case[0], $case[1], $perms);
        $refused("$label $method scheduledtask without the task type", $r, 403);
        $t->check("$label $method scheduledtask: a denied audit row stays", (int)$one($denied) > $was);
    }

    // The three fields with a rule of their own answer request.invalid.
    foreach (['hardwareModelID', 'siteScopeID'] as $field) {
        $r = $run('PUT', "$p/host/1", [$field => 999999]);
        $t->check("$label host.$field: $invalid or 400 (got {$r['status']})", in_array($r['status'], [400, 422], true));
        $t->check("$label host.$field: request.invalid (got " . ($r['json']['code'] ?? '') . ')', 'request.invalid' === ($r['json']['code'] ?? 'request.invalid'));
        $t->check("$label host.$field: no row changes", [] === $r['changed']);
    }
}
@unlink($eventLog);

$t->finish();
