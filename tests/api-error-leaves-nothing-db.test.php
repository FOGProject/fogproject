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
 * Records every ASSOCIATION_UPDATED the child fires, and points the script
 * store at a folder of the test.
 *
 * The events go to a table of the scratch database, on a connection of their
 * own: a rollback does not take them, and a full /tmp does not lose them (a
 * file there made the event checks fail for a time in a review run). After
 * each event a statement fails, as a listener's can: the listener goes on.
 *
 * @param object $db The rig's database.
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $scripts = (string)getenv('SNAP_SCRIPT_ROOT');
    if ('' !== $scripts) {
        FogTestHarness::setStatic('FosScriptStore', '_root', $scripts);
    }
    if ('1' !== (string)getenv('SNAP_EVENTS')) {
        return;
    }
    $log = wsafePdo((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        new class ($log) {
            private $_log;

            public function __construct($log)
            {
                $this->_log = $log;
                $this->_add('installed');
            }

            private function _add($item)
            {
                $this->_log->prepare('INSERT INTO `zzEvents` (`item`) VALUES (?)')->execute([$item]);
            }

            public function processEvent($event, $args = [])
            {
                if ('ASSOCIATION_UPDATED' !== $event) {
                    return;
                }
                $this->_add($args['item']);
                $app = \Closure::bind(
                    static function () {
                        return self::$DB;
                    },
                    null,
                    \FOG\Base\FOGBase::class
                )();
                $app->query('SELECT `nothing` FROM `zzEvents`');
                $this->_add('after-' . $args['item']);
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
$pdo->exec('CREATE TABLE `zzEvents` (`id` INT AUTO_INCREMENT PRIMARY KEY, `item` VARCHAR(60) NOT NULL)');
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
            "INSERT INTO `groups` (`groupID`,`groupName`) VALUES (1,'group1'),(2,'group2')",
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
$run = static function ($method, $uri, $body, array $env = [], $pre = null) use ($db, $pdo, $seed, $dump, $changed) {
    $seed();
    if ($pre) {
        $pre();
    }
    $pdo->exec('DELETE FROM `zzEvents`');
    $before = $dump();
    $r = wsafeRequest(__FILE__, $db, $method, $uri, json_encode((object)$body), $env + ['SNAP_EVENTS' => '1']);
    $r['changed'] = $changed($before, $dump());
    $fired = $pdo->query('SELECT `item` FROM `zzEvents` ORDER BY `id`')->fetchAll(\PDO::FETCH_COLUMN);
    // Without this, "no event" would pass when the listener never ran.
    $r['listening'] = in_array('installed', $fired, true);
    $r['events'] = array_values(array_diff($fired, ['installed']));
    $r['json'] = json_decode($r['body'], true) ?: [];
    return $r;
};
$refused = static function ($label, $r, $status) use ($t) {
    $t->check("$label: answers $status (got {$r['status']} {$r['body']})", $status === $r['status']);
    $t->check("$label: no row changes (got " . implode(',', $r['changed']) . ')', [] === $r['changed']);
    $t->check("$label: no association event (got " . implode(',', $r['events']) . ')', $r['listening'] && [] === $r['events']);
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
    $t->check("$label host edit: a failed statement does not stop the listener", in_array('after-snapin', $r['events'], true));
    $r = $run('POST', "$p/group/join", ['names' => ['a', 'b'], 'hosts' => [2]]);
    $t->check("$label group join: 201 (got {$r['status']})", 201 === $r['status']);
    $t->check("$label group join: two groups are stored", 4 === (int)$one('SELECT COUNT(*) FROM `groups`'));
    $t->check("$label group join: events fire", [] !== $r['events']);

    // No value here sets or clears an image. The answers are the ones of
    // before the transaction: '' and false were refused by the database,
    // and only the group join reported it.
    $ok = $v1 ? [201] : [200];
    foreach (
        [
            'empty' => [['imageID' => ''], [200], $v1 ? 422 : 406],
            'false' => [['imageID' => false], [200], $v1 ? 422 : 406],
            'null' => [['imageID' => null], [200], 202],
            '0' => [['imageID' => 0], [$invalid], $invalid],
            '"0"' => [['imageID' => '0'], [$invalid], $invalid],
            'missing' => [[], [200], 202],
        ] as $how => list($extra, $edit, $join)
    ) {
        $create = 200 === $edit[0] ? $ok : $edit;
        foreach (
            [
                'edit' => ['PUT', "$p/group/1", ['description' => 'd'] + $extra, $edit[0]],
                'join' => ['PUT', "$p/group/join", ['ids' => [1], 'description' => 'd'] + $extra, $join],
                'create' => ['POST', "$p/group", ['name' => 'g9', 'hosts' => [1]] + $extra, $create[0]],
            ] as $route => list($method, $uri, $body, $status)
        ) {
            $r = $run($method, $uri, $body);
            $t->check("$label group $route, imageID $how: $status (got {$r['status']})", $status === $r['status']);
            $t->check("$label group $route, imageID $how: the image is kept", 1 === (int)$one('SELECT `hostImage` FROM `hosts` WHERE `hostID` = 1'));
        }
    }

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

    // POST /group/join: the second name is taken between the lookup and its
    // INSERT, so the request fails after the first group was written.
    $rival = [
        'SNAP_RACE_MATCH' => '/^\s*INSERT INTO `groups`/',
        'SNAP_RACE_SKIP' => '1',
        'SNAP_RACE_OWN_CONN' => '1',
        'SNAP_RACE_SQL' => "INSERT INTO `groups` (`groupName`) VALUES ('b')",
    ];
    $r = $run('POST', "$p/group/join", ['names' => ['a', 'b'], 'hosts' => [2]], $rival);
    $t->check("$label group join, second name taken: 409 (got {$r['status']})", 409 === $r['status']);
    $t->check("$label group join, second name taken: the first group is not stored", 0 === (int)$one("SELECT COUNT(*) FROM `groups` WHERE `groupName` = 'a'"));
    $t->check("$label group join, second name taken: no event", $r['listening'] && [] === $r['events']);

    // A refusal after the host has joined a group: the snapin goes away
    // between the reference check and its row. No event fires.
    $r = $run('PUT', "$p/host/1", ['groups' => [1, 2], 'snapins' => [2]], [
        'SNAP_RACE_MATCH' => '/INSERT.*INTO `snapinAssoc`/s',
        'SNAP_RACE_OWN_CONN' => '1',
        'SNAP_RACE_SQL' => 'DELETE FROM `snapins` WHERE `sID` = 2',
    ]);
    $t->check("$label host edit, snapin deleted midway: an error (got {$r['status']})", $r['status'] >= 400);
    $t->check("$label host edit, snapin deleted midway: the group is not joined", 1 === (int)$one('SELECT COUNT(*) FROM `groupMembers` WHERE `gmHostID` = 1'));
    $t->check("$label host edit, snapin deleted midway: no event", $r['listening'] && [] === $r['events']);

    // save() itself fails: the image goes away before the row is written.
    // The "failed to save" history row stays.
    $failed = "SELECT COUNT(*) FROM `history` WHERE `hText` LIKE '%has failed to save%'";
    $was = (int)$one($failed);
    $r = $run('PUT', "$p/host/1", ['imageID' => 2], [
        'SNAP_RACE_MATCH' => '/^\s*(INSERT INTO|UPDATE) `hosts`/',
        'SNAP_RACE_OWN_CONN' => '1',
        'SNAP_RACE_SQL' => 'DELETE FROM `images` WHERE `imageID` = 2',
    ]);
    $t->check("$label host save fails: an error (got {$r['status']})", $r['status'] >= 400);
    $t->check("$label host save fails: the history row stays", (int)$one($failed) === $was + 1);

    // A statement the database refuses outside save() answers 500, not 406.
    $pdo->exec('RENAME TABLE `os` TO `os_hidden`');
    $r = $run('POST', "$p/os", ['name' => 'n1']);
    $pdo->exec('RENAME TABLE `os_hidden` TO `os`');
    $t->check("$label POST with the table gone: 500 (got {$r['status']})", 500 === $r['status']);

    // A row that does not read back: 404 and nothing stored.
    $r = $run('POST', "$p/module", ['name' => 'z', 'shortName' => '0']);
    $t->check("$label module that does not load: an error (got {$r['status']})", $r['status'] >= 400);
    $t->check("$label module that does not load: nothing stored", 0 === (int)$one("SELECT COUNT(*) FROM `modules` WHERE `name` = 'z'"));

    // A new storage group gets its script folders after the COMMIT only.
    $root = tempnam(sys_get_temp_dir(), 'fog-scripts-');
    unlink($root);
    mkdir($root);
    $store = ['SNAP_SCRIPT_ROOT' => $root];
    $r = $run('POST', "$p/storagegroup", ['name' => 'sg-refused'], $store + [
        'SNAP_RACE_MATCH' => '/FROM `nfsGroups`\s+WHERE `nfsGroups`\.`ngID`|FROM `nfsGroups`.*`ngID`=:/s',
        'SNAP_RACE_SQL' => "DELETE FROM `nfsGroups` WHERE `ngName` = 'sg-refused'",
    ]);
    $t->check("$label storage group refused after save: an error (got {$r['status']})", $r['status'] >= 400);
    $t->check("$label storage group refused after save: no folder", [] === array_values(array_diff(scandir($root), ['.', '..'])));
    $r = $run('POST', "$p/storagegroup", ['name' => 'sg-made'], $store);
    $id = (int)$one("SELECT `ngID` FROM `nfsGroups` WHERE `ngName` = 'sg-made'");
    $t->check("$label storage group: its folders are made (got {$r['status']})", is_dir("$root/$id/postinit"));
    exec('rm -rf ' . escapeshellarg($root));
    $pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` <> 1');

    // A name sent to a class with no name field is ignored.
    foreach (['groupassociation' => ['hostID' => 2, 'groupID' => 2], 'snapinassociation' => ['hostID' => 2, 'snapinID' => 1]] as $class => $body) {
        $r = $run('POST', "$p/$class", $body + ['name' => 'n']);
        $t->check("$label $class with a name: created (got {$r['status']} {$r['body']})", ($v1 ? 201 : 200) === $r['status']);
    }

    // The three fields with a rule of their own answer request.invalid.
    foreach (['hardwareModelID', 'siteScopeID'] as $field) {
        $r = $run('PUT', "$p/host/1", [$field => 999999]);
        $t->check("$label host.$field: $invalid or 400 (got {$r['status']})", in_array($r['status'], [400, 422], true));
        $t->check("$label host.$field: request.invalid (got " . ($r['json']['code'] ?? '') . ')', 'request.invalid' === ($r['json']['code'] ?? 'request.invalid'));
        $t->check("$label host.$field: no row changes", [] === $r['changed']);
    }
}
// Every API class: a `name` it has no field for changes no answer.
$route = file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/Route.php');
preg_match('/\$validClasses\s*=\s*\[(.*?)\];/s', $route, $m);
preg_match_all("/'([a-z0-9]+)'/", $m[1], $found);
FogTestHarness::boot('api-error-leaves-nothing');
$checked = 0;
foreach (array_unique($found[1]) as $class) {
    if (isset(\FOG\Base\FOGCore::getClass($class, '', true)['databaseFields']['name'])) {
        continue;
    }
    foreach (['/fog', '/fog/api/v1'] as $p) {
        foreach (['POST' => "$p/$class", 'PUT' => "$p/$class/1"] as $method => $uri) {
            $plain = wsafeRequest(__FILE__, $db, $method, $uri, '{}');
            $named = wsafeRequest(__FILE__, $db, $method, $uri, '{"name":"n"}');
            $t->check("$method $uri with a name answers {$plain['status']} as without (got {$named['status']})", $plain['status'] === $named['status']);
            ++$checked;
        }
    }
}
$t->check('classes with no name field were checked', $checked > 40);

// The row of the request itself says what became of the request. A row that
// the rollback removed must not take its place (#3392).
$key = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('k', 32)) . ' me [';
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` IN ('FOG_DEBUG_SSH_KEYS', 'FOG_FIRMWARE_APPROVAL')");
$pdo->exec("INSERT INTO `globalSettings` (`settingID`, `settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES (900, 'FOG_DEBUG_SSH_KEYS', '', '', 'x'), (901, 'FOG_FIRMWARE_APPROVAL', '', '', 'x')");
$last = (int)$one('SELECT MAX(`alID`) FROM `auditLog`');
$r = $run('PUT', '/fog/setting/join', ['ids' => [900, 901], 'value' => $key]);
$t->check("setting join, the second value is refused: 400 (got {$r['status']} {$r['body']})", 400 === $r['status']);
$t->check('setting join: nothing is stored', '' === $one('SELECT `settingValue` FROM `globalSettings` WHERE `settingID` = 900'));
$row = (string)$one("SELECT `alOutcome` FROM `auditLog` WHERE `alID` > $last ORDER BY `alID` LIMIT 1");
$t->check("setting join: the row of the request says that it failed (got $row)", 'failed' === $row);

// An upgraded database can lack the foreign key. The images stay there too.
$fk = $one("SELECT `CONSTRAINT_NAME` FROM `information_schema`.`KEY_COLUMN_USAGE` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'hosts' AND `COLUMN_NAME` = 'hostImage' AND `REFERENCED_TABLE_NAME` IS NOT NULL");
$t->check('the image of a host has a foreign key', false !== $fk);
$pdo->exec("ALTER TABLE `hosts` DROP FOREIGN KEY `$fk`");
foreach (['/fog', '/fog/api/v1'] as $p) {
    foreach (['empty' => '', 'false' => false] as $how => $value) {
        foreach (
            [
                'edit' => ['PUT', "$p/group/1", ['description' => 'd']],
                'join' => ['PUT', "$p/group/join", ['ids' => [1], 'description' => 'd']],
                'create' => ['POST', "$p/group", ['name' => 'g9', 'hosts' => [1]]],
            ] as $route => list($method, $uri, $body)
        ) {
            $r = $run($method, $uri, $body + ['imageID' => $value]);
            $t->check("$p group $route with no key, imageID $how: the image is kept ({$r['status']})", 1 === (int)$one('SELECT `hostImage` FROM `hosts` WHERE `hostID` = 1'));
        }
    }
}

$t->finish();
