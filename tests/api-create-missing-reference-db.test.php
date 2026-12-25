<?php
/**
 * An API create that leaves out a NOT NULL reference is refused (#3392).
 *
 * POST /image with its four documented fields answered 500: the column
 * imagePartitionTypeID is NOT NULL with a foreign key, the model does not
 * require it, so save() wrote a 0 that no row has. The same held for the
 * storage group of a storage node and of a multicast session, and for the
 * state of a snapin task and of a queued file delete. Route::create() now
 * answers each like any other missing required field. The model's required
 * list is not changed, so no other caller of save() moves. An update without
 * the field stays as it was.
 *
 * A reference that is sent and is 0 or names no row was a 500 too, on a
 * create and on an update. It is now validation.invalid on the field the
 * client sent, and the body holds no SQL. A row that the client did not send
 * stays a 500.
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database with the declared foreign keys
 * (tests/lib/api-write-safety-db.php).
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-create-missing-reference-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api create missing reference: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// The manifest builds the tables with no foreign keys. Add the declared
// core ones, or a bad id is stored and nothing here fails.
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
// The parent rows. User 1 is an administrator by role.
$pdo->exec("SET SESSION sql_mode = ''");
foreach (
    [
        "INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'admin')",
        "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*')",
        "INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1)",
        "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 't', 't')",
        "INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'Everything', 'all')",
        "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')",
        "INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES (1, 'Queued')",
        "INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'host1')",
        "INSERT INTO `snapins` (`sID`, `sName`) VALUES (1, 'snapin1')",
        "INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (1, 1, 1)",
    ] as $sql
) {
    $pdo->exec($sql);
}

$req = static function ($method, $uri, $body) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body);
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};

// class => [table, the required fields only, reference field, its column,
// the value sent with it]. $n keeps each create unique.
$cases = static function ($n) {
    return [
        'image' => ['images', ['name' => "img$n", 'path' => "img$n", 'imageTypeID' => 1, 'osID' => 1], 'imagePartitionTypeID', 'imagePartitionTypeID', 1],
        'storagenode' => ['nfsGroupMembers', ['ip' => "192.0.2.$n", 'path' => '/images', 'ftppath' => '/images', 'user' => 'fogproject', 'pass' => 'pw'], 'storagegroupID', 'ngmGroupID', 1],
        'multicastsession' => ['multicastSessions', [], 'storagegroupID', 'msNFSGroupID', 1],
        'snapintask' => ['snapinTasks', ['jobID' => 1, 'snapinID' => 1], 'stateID', 'stState', 1],
        'filedeletequeue' => ['fileDeleteQueue', ['path' => "gone$n", 'pathtype' => 'image', 'storagegroupID' => 1], 'stateID', 'fdqState', 1],
    ];
};

$n = 0;
foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $refused = $v1 ? 422 : 400;
    foreach ($cases(++$n) as $class => list($table, $body, $field, $column, $value)) {
        // The second prefix repeats each create on the same unique keys.
        // Image::save() links the new image to a storage group.
        $pdo->exec('SET SESSION foreign_key_checks = 0');
        $pdo->exec('DELETE FROM `' . $table . '`');
        $pdo->exec('SET SESSION foreign_key_checks = 1');
        $before = $count($table);
        // Left out, null and empty are all "not sent".
        foreach (['left out' => [], 'null' => [$field => null], 'empty' => [$field => '']] as $how => $extra) {
            $r = $req('POST', $prefix . '/' . $class, json_encode((object)($body + $extra)));
            $out = json_decode($r['body'], true) ?: [];
            $t->check("$label $class, $field $how: answers $refused (got {$r['status']} {$r['body']})", $refused === $r['status']);
            $t->check("$label $class, $field $how: validation.required", 'validation.required' === ($out['code'] ?? ''));
            $t->check(
                "$label $class, $field $how: errors[] names only $field",
                [['field' => $field, 'code' => 'validation.required', 'message' => "Required database field is empty: $field"]] === ($out['errors'] ?? null)
            );
            $t->check("$label $class, $field $how: the text names the field", "Required database field is empty: $field" === ($out['error'] ?? null));
            $t->check("$label $class, $field $how: no row is added", $before === $count($table));
        }

        $r = $req('POST', $prefix . '/' . $class, json_encode((object)($body + [$field => $value])));
        $out = json_decode($r['body'], true) ?: [];
        $t->check("$label $class with $field: created (got {$r['status']} {$r['body']})", ($v1 ? 201 : 200) === $r['status']);
        $t->check("$label $class with $field: one row is added", $before + 1 === $count($table));
        $id = (int)($out['id'] ?? 0);
        $t->check("$label $class with $field: the body is the new object", $id > 0 && $value === (int)($out[$field] ?? 0));

        // An update that leaves the field out is not a create.
        $change = 'image' === $class ? ['description' => 'changed'] : [];
        if ($change) {
            $r = $req('PUT', $prefix . '/' . $class . '/' . $id, json_encode($change));
            $t->check("$label $class: an update without $field answers 200 (got {$r['status']})", 200 === $r['status']);
        }
    }

    // Beside another missing field, both are named.
    $r = $req('POST', $prefix . '/image', json_encode(['name' => "two$n", 'imageTypeID' => 1, 'osID' => 1]));
    $out = json_decode($r['body'], true) ?: [];
    $t->check(
        "$label image without path and partition type: both are named",
        $refused === $r['status']
        && ['path', 'imagePartitionTypeID'] === array_column((array)($out['errors'] ?? []), 'field')
    );
}

// ------------------------------------------ a sent id that names no object
$noRow = 'A referenced object does not exist.';
$leaks = static function ($body) {
    return 1 === preg_match('/SQLSTATE|INSERT |UPDATE `|CONSTRAINT|FOREIGN KEY|`/', $body);
};
$dump = static function ($table) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1, 2')->fetchAll(\PDO::FETCH_ASSOC));
};
$refusal = static function ($label, $r, $field, $status) use ($t, $leaks, $noRow) {
    $out = json_decode($r['body'], true) ?: [];
    $t->check("$label: answers $status (got {$r['status']} {$r['body']})", $status === $r['status']);
    $t->check("$label: validation.invalid", 'validation.invalid' === ($out['code'] ?? ''));
    $t->check("$label: errors[] names $field", [['field' => $field, 'code' => 'validation.invalid', 'message' => $noRow]] === ($out['errors'] ?? null));
    $t->check("$label: the body holds no SQL", !$leaks($r['body']));
};

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $refused = $v1 ? 422 : 400;
    $pdo->exec('SET SESSION foreign_key_checks = 0');
    foreach (['images', 'hosts', 'snapins', 'inventory', 'nfsGroupMembers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('SET SESSION foreign_key_checks = 1');
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'host1')");
    $pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (1, 'snapin1', 'f')");
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES (1, 'kept', 'kept', 1, 1, 1)");
    $pdo->exec("INSERT INTO `inventory` (`iID`, `iHostID`) VALUES (1, 1)");
    $pdo->exec("INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`) VALUES (1, 'n1', 1, '192.0.2.50', '/i', '/i', 'u', 'p')");

    $image = ['path' => 'bad', 'imageTypeID' => 1, 'osID' => 1, 'imagePartitionTypeID' => 1, 'name' => 'bad'];
    // class => [table, create body, id to update, field].
    $columns = [
        ['image', 'images', $image, 1, 'imagePartitionTypeID'],
        ['image', 'images', $image, 1, 'imageTypeID'],
        ['image', 'images', $image, 1, 'osID'],
        ['image', 'images', $image, 1, 'archID'],
        ['host', 'hosts', ['name' => 'badhost'], 1, 'imageID'],
        ['inventory', 'inventory', [], 1, 'hostID'],
        ['storagenode', 'nfsGroupMembers', ['name' => 'n2', 'ip' => '192.0.2.51', 'path' => '/i', 'ftppath' => '/i', 'user' => 'u', 'pass' => 'p'], 1, 'storagegroupID'],
    ];
    foreach ($columns as list($class, $table, $body, $id, $field)) {
        // 0 means "no reference" in a column that takes NULL.
        $values = in_array($field, ['archID', 'imageID'], true) ? [999999] : [999999, 0];
        foreach ($values as $value) {
            $before = $dump($table);
            $r = $req('POST', $prefix . '/' . $class, json_encode([$field => $value] + $body));
            $refusal("$label create $class $field=$value", $r, $field, $refused);
            $t->check("$label create $class $field=$value: nothing is added", $before === $dump($table));
            $r = $req('PUT', $prefix . '/' . $class . '/' . $id, json_encode([$field => $value]));
            $refusal("$label update $class $field=$value", $r, $field, $refused);
            $t->check("$label update $class $field=$value: the row is unchanged", $before === $dump($table));
        }
    }

    // The bulk update is the same write.
    $before = $dump('images');
    $r = $req('PUT', $prefix . '/image/join', json_encode(['ids' => [1], 'osID' => 999999]));
    $refusal("$label bulk update image osID", $r, 'osID', $refused);
    $t->check("$label bulk update image osID: the row is unchanged", $before === $dump('images'));

    // A list of links. The answer held the SQL text and the values.
    foreach (
        [
            ['host', 1, 'snapins'],
            ['image', 1, 'storagegroups'],
            ['snapin', 1, 'hosts'],
        ] as list($class, $id, $field)
    ) {
        $r = $req('PUT', $prefix . '/' . $class . '/' . $id, json_encode([$field => [999999]]));
        $refusal("$label update $class $field", $r, $field, $refused);
    }
    $r = $req('POST', $prefix . '/host', json_encode(['name' => 'listhost', 'snapins' => [999999]]));
    $refusal("$label create host snapins", $r, 'snapins', $refused);
    $r = $req('PUT', $prefix . '/host/join', json_encode(['ids' => [1], 'snapins' => [999999]]));
    $refusal("$label bulk update host snapins", $r, 'snapins', $refused);
}

// A caller bound to a site gets the same answer for a hidden host and for no
// host, as before: the scope check answers first.
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (2, 'A'), (3, 'B')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (3, 1)');
$bound = static function ($hostID) use ($db) {
    $r = wsafeRequest(__FILE__, $db, 'POST', '/fog/inventory', json_encode(['hostID' => $hostID]), ['SNAP_PERMS' => 'host.view,host.create,host.edit']);
    $out = json_decode($r['body'], true) ?: [];

    return [$r['status'], $out['code'] ?? null, $out['error'] ?? null];
};
$hidden = $bound(1);
$t->check('site-bound: a hidden host is 404 (got ' . json_encode($hidden) . ')', 404 === $hidden[0]);
$t->check('site-bound: no such host reads the same', $hidden === $bound(999999));

// A row the client did not send is the server's fault: still a 500. A trigger
// puts a bad architecture on each new image.
$pdo->exec('CREATE TRIGGER `bad_arch` BEFORE INSERT ON `images` FOR EACH ROW SET NEW.`imageArchID` = 999999');
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $r = $req('POST', $prefix . '/image', json_encode(['name' => 'trig', 'path' => 'trig', 'imageTypeID' => 1, 'osID' => 1, 'imagePartitionTypeID' => 1]));
    $t->check("$prefix: a reference the client did not send stays 500 (got {$r['status']})", 500 === $r['status']);
    $t->check("$prefix: and holds no SQL", !$leaks($r['body']));
}
$pdo->exec('DROP TRIGGER `bad_arch`');

// ------------------------------------- the references are checked first
// A refused request changes nothing: no link is removed, no object is left
// behind. Each case compares the stored state before and after.
$tables = [
    'hosts', 'hostMAC', 'groups', 'groupMembers', 'snapinAssoc', 'printerAssoc',
    'moduleStatusByHost', 'groupSnapinAssoc', 'groupPrinterAssoc',
    'groupModuleAssoc', 'images', 'imageGroupAssoc', 'snapins',
    'snapinGroupAssoc', 'printers', 'scheduledTasks', 'nfsGroupMembers',
    'multicastSessions', 'snapinTasks', 'fileDeleteQueue',
];
$state = static function () use ($dump, $tables) {
    return array_map($dump, array_combine($tables, $tables));
};
$seed = static function () use ($pdo, $tables) {
    $pdo->exec('SET SESSION foreign_key_checks = 0');
    foreach (array_merge($tables, ['inventory', 'siteHostMembers', 'siteGroupMembers', 'siteUserMembers', 'sites']) as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('SET SESSION foreign_key_checks = 1');
    foreach (
        [
            "INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'host1'), (2, 'host2')",
            "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'group1'), (3, 'group3')",
            "INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (1, 'snapin1', 'f')",
            // A printer with no known type reads as no printer.
            "INSERT INTO `printers` (`pID`, `pAlias`, `pConfig`) VALUES (1, 'printer1', 'Local')",
            "INSERT IGNORE INTO `modules` (`id`, `name`, `short_name`) VALUES (1, 'm1', 'm1')",
            "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES (1, 'kept', 'kept', 1, 1, 1)",
            "INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1)",
            "INSERT INTO `snapinAssoc` (`saHostID`, `saSnapinID`) VALUES (1, 1)",
            "INSERT INTO `printerAssoc` (`paHostID`, `paPrinterID`) VALUES (1, 1)",
            "INSERT INTO `moduleStatusByHost` (`msHostID`, `msModuleID`, `msState`) VALUES (1, 1, 1)",
            "INSERT INTO `groupSnapinAssoc` (`gsaGroupID`, `gsaSnapinID`) VALUES (1, 1)",
            "INSERT INTO `groupPrinterAssoc` (`gpaGroupID`, `gpaPrinterID`) VALUES (1, 1)",
            "INSERT INTO `groupModuleAssoc` (`gmaGroupID`, `gmaModuleID`) VALUES (1, 1)",
            "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (1, 1)",
            "INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`) VALUES (1, 1)",
            "INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`) VALUES (1, 'host task', 'S', 1, 0, 2), (2, 'orphan', 'S', 1, 0, 888888)",
        ] as $sql
    ) {
        $pdo->exec($sql);
    }
};
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttType`, `ttIsAdvanced`, `ttIsAccess`) VALUES (1, 'Deploy', 'fog', '0', 'both')");

$newImage = ['path' => 'new', 'imageTypeID' => 1, 'osID' => 1, 'imagePartitionTypeID' => 1, 'name' => 'new'];
// class => [create body, id to update, lists].
$lists = [
    'host' => [['name' => 'newhost'], 1, ['snapins', 'printers', 'modules', 'groups']],
    'group' => [['name' => 'newgroup'], 1, ['hosts', 'snapins', 'printers', 'modules']],
    'image' => [$newImage, 1, ['hosts', 'storagegroups']],
    'snapin' => [['name' => 'newsnapin', 'file' => 'f', 'storagegroups' => [1]], 1, ['hosts', 'storagegroups']],
    'printer' => [['name' => 'newprinter'], 1, ['hosts']],
];
foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $refused = $v1 ? 422 : 400;
    $atomic = static function ($what, $method, $uri, array $body, $field) use ($req, $state, $refusal, $t, $seed, $label, $prefix, $refused) {
        $seed();
        $before = $state();
        $r = $req($method, $prefix . '/' . $uri, json_encode((object)$body));
        $refusal("$label $what", $r, $field, $refused);
        $changed = array_keys(array_diff_assoc($state(), $before));
        $t->check("$label $what: nothing changes (changed: " . implode(',', $changed) . ')', [] === $changed);
    };
    foreach ($lists as $class => list($body, $id, $fields)) {
        foreach ($fields as $field) {
            // A good id beside the bad one is not added either.
            $atomic("update $class $field", 'PUT', "$class/$id", [$field => [999999]], $field);
            $atomic("create $class $field", 'POST', $class, [$field => [999999]] + $body, $field);
        }
    }
    $atomic('update group imageID', 'PUT', 'group/1', ['imageID' => 999999], 'imageID');
    $atomic('update group imageID 0', 'PUT', 'group/1', ['imageID' => 0], 'imageID');
    $atomic('update group imageID beside empty grants', 'PUT', 'group/1', ['imageID' => 999999, 'snapins' => [], 'hosts' => [2]], 'imageID');
    $atomic('create group imageID', 'POST', 'group', ['name' => 'newgroup', 'hosts' => [1], 'imageID' => 999999], 'imageID');
    $atomic('bulk update group imageID', 'PUT', 'group/join', ['ids' => [1], 'imageID' => 999999], 'imageID');
    $atomic('bulk update group hosts', 'PUT', 'group/join', ['ids' => [1], 'hosts' => [999999]], 'hosts');
    $atomic('bulk update image hosts', 'PUT', 'image/join', ['ids' => [1], 'hosts' => [999999]], 'hosts');
    $atomic('bulk update host snapins', 'PUT', 'host/join', ['ids' => [1, 2], 'snapins' => [999999]], 'snapins');
    $atomic('group join by name', 'POST', 'group/join', ['names' => ['joined'], 'hosts' => [999999]], 'hosts');

    // A scheduled task names a host, or a group when isGroupTask is set. The
    // column has no foreign key.
    $task = ['name' => 'new task', 'type' => 'S', 'taskTypeID' => 1];
    $atomic('create scheduledtask host', 'POST', 'scheduledtask', ['hostID' => 999999] + $task, 'hostID');
    $atomic('create scheduledtask group', 'POST', 'scheduledtask', ['hostID' => 2, 'isGroupTask' => 1] + $task, 'hostID');
    $atomic('update scheduledtask host', 'PUT', 'scheduledtask/1', ['hostID' => 999999], 'hostID');
    $atomic('update scheduledtask made a group task', 'PUT', 'scheduledtask/1', ['isGroupTask' => 1], 'hostID');
    $atomic('bulk update scheduledtask host', 'PUT', 'scheduledtask/join', ['ids' => [1], 'hostID' => 999999], 'hostID');

    // What works today still works.
    $ok = static function ($what, $method, $uri, array $body) use ($req, $t, $seed, $label, $prefix, $v1) {
        $seed();
        $r = $req($method, $prefix . '/' . $uri, json_encode((object)$body));
        $want = 'POST' === $method && $v1 ? [201] : [200, 201, 202, 204];
        $t->check("$label $what: accepted (got {$r['status']} {$r['body']})", in_array($r['status'], $want, true));
    };
    foreach ($lists as $class => list($body, $id, $fields)) {
        foreach ($fields as $field) {
            $good = 'storagegroups' === $field || 'hosts' !== $field ? 1 : 2;
            $ok("update $class $field with strings and duplicates", 'PUT', "$class/$id", [$field => [(string)$good, $good, $good]]);
            $ok("update $class $field empty", 'PUT', "$class/$id", [$field => []]);
        }
    }
    $ok('update group imageID', 'PUT', 'group/1', ['imageID' => '1']);
    $ok('update group imageID empty', 'PUT', 'group/1', ['imageID' => '']);
    $ok('create scheduledtask', 'POST', 'scheduledtask', ['hostID' => '1'] + $task);
    $ok('create scheduledtask for a group', 'POST', 'scheduledtask', ['hostID' => 1, 'isGroupTask' => 1] + $task);
    $ok('update a scheduledtask, its missing host re-sent', 'PUT', 'scheduledtask/2', ['hostID' => 888888, 'name' => 'renamed']);
}

// A required reference that is not a whole number of 1 or more.
// class => [table, create body, field].
$required = [
    ['image', $newImage, 'imagePartitionTypeID'],
    ['image', $newImage, 'imageTypeID'],
    ['image', $newImage, 'osID'],
    ['storagenode', ['name' => 'n9', 'ip' => '192.0.2.60', 'path' => '/i', 'ftppath' => '/i', 'user' => 'u', 'pass' => 'p'], 'storagegroupID'],
    ['multicastsession', [], 'storagegroupID'],
    ['snapintask', ['jobID' => 1, 'snapinID' => 1], 'stateID'],
    ['filedeletequeue', ['path' => 'gone9', 'pathtype' => 'image', 'storagegroupID' => 1], 'stateID'],
    ['filedeletequeue', ['path' => 'gone9', 'pathtype' => 'image', 'stateID' => 1], 'storagegroupID'],
    ['scheduledtask', ['name' => 'new task', 'type' => 'S', 'taskTypeID' => 1], 'hostID'],
];
foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $refused = $v1 ? 422 : 400;
    foreach ($required as list($class, $body, $field)) {
        foreach (['abc', '5.6', '', true, [1]] as $value) {
            $seed();
            $what = "$label create $class $field=" . json_encode($value);
            $before = $state();
            $r = $req('POST', $prefix . '/' . $class, json_encode([$field => $value] + $body));
            $out = json_decode($r['body'], true) ?: [];
            $t->check("$what: answers $refused (got {$r['status']} {$r['body']})", $refused === $r['status']);
            $t->check("$what: errors[] names $field", in_array($field, array_column((array)($out['errors'] ?? []), 'field'), true));
            $t->check("$what: nothing changes", $before === $state() && !$leaks($r['body']));
        }
    }
    foreach (['imagePartitionTypeID', 'imageTypeID', 'osID'] as $field) {
        foreach (['abc', '5.6', '', true, [1]] as $value) {
            $seed();
            $what = "$label update image $field=" . json_encode($value);
            $before = $state();
            $r = $req('PUT', $prefix . '/image/1', json_encode([$field => $value]));
            $out = json_decode($r['body'], true) ?: [];
            $t->check("$what: answers $refused (got {$r['status']} {$r['body']})", $refused === $r['status']);
            $t->check("$what: errors[] names $field", in_array($field, array_column((array)($out['errors'] ?? []), 'field'), true));
            $t->check("$what: nothing changes", $before === $state() && !$leaks($r['body']));
        }
    }
}

// A caller bound to a site: a hidden object and a missing one read the same,
// on every list. The user is in site 2. Host 1 and group 1 are in it; host 2
// and group 3 are in site 3.
$perms = [];
foreach (['host', 'group', 'image', 'snapin', 'printer', 'scheduledtask', 'storagenode', 'task'] as $node) {
    foreach (['view', 'create', 'edit', 'deploy'] as $verb) {
        $perms[] = "$node.$verb";
    }
}
$perms = implode(',', $perms);
$sited = static function () use ($pdo, $seed) {
    $seed();
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (2, 'A'), (3, 'B')");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
    $pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (2, 1), (3, 2)');
    $pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (2, 1), (3, 3)');
};
$as = static function ($method, $uri, array $body) use ($db, $sited, $state, $perms) {
    $sited();
    $before = $state();
    $r = wsafeRequest(__FILE__, $db, $method, '/fog/' . $uri, json_encode((object)$body), ['SNAP_PERMS' => $perms]);
    $out = json_decode($r['body'], true) ?: [];

    return [$r['status'], $out['error'] ?? null, $before === $state()];
};
$pairs = [];
foreach ($lists as $class => list($body, $id, $fields)) {
    foreach (array_intersect($fields, ['hosts', 'groups']) as $field) {
        $hiddenID = 'hosts' === $field ? 2 : 3;
        $pairs["update $class $field"] = ['PUT', "$class/$id", [$field => [$hiddenID]], [$field => [999999]]];
        $pairs["create $class $field"] = ['POST', $class, [$field => [$hiddenID]] + $body, [$field => [999999]] + $body];
    }
}
$task = ['name' => 'new task', 'type' => 'S', 'taskTypeID' => 1];
$pairs['create scheduledtask host'] = ['POST', 'scheduledtask', ['hostID' => 2] + $task, ['hostID' => 999999] + $task];
$pairs['create scheduledtask group'] = ['POST', 'scheduledtask', ['hostID' => 3, 'isGroupTask' => 1] + $task, ['hostID' => 999999, 'isGroupTask' => 1] + $task];
$pairs['group join by name hosts'] = ['POST', 'group/join', ['names' => ['joined'], 'hosts' => [2]], ['names' => ['joined'], 'hosts' => [999999]]];
foreach ($pairs as $what => list($method, $uri, $hiddenBody, $missingBody)) {
    $hidden = $as($method, $uri, $hiddenBody);
    $missing = $as($method, $uri, $missingBody);
    $t->check("site-bound $what: hidden is 404 and changes nothing (got " . json_encode($hidden) . ')', 404 === $hidden[0] && $hidden[2]);
    $t->check("site-bound $what: missing reads the same (got " . json_encode($missing) . ')', $hidden === $missing);
}

// A caller without full access who leaves out the storage group of a node is
// told which field is missing. It is the order of every class.
$seed();
$before = $state();
$r = wsafeRequest(
    __FILE__,
    $db,
    'POST',
    '/fog/storagenode',
    json_encode(['name' => 'n9', 'ip' => '192.0.2.60', 'path' => '/i', 'ftppath' => '/i', 'user' => 'u', 'pass' => 'p']),
    ['SNAP_PERMS' => 'storagenode.view,storagenode.create']
);
$out = json_decode($r['body'], true) ?: [];
$t->check("limited caller, storagenode without storagegroupID: 400 (got {$r['status']} {$r['body']})", 400 === $r['status']);
$t->check('... and errors[] names storagegroupID', ['storagegroupID'] === array_column((array)($out['errors'] ?? []), 'field'));
$t->check('... and no node is added', $before === $state());

// The API document names the checked fields, and only those.
$doc = json_decode($req('GET', '/fog/system/openapi', '')['body'], true) ?: [];
$note = static function ($path, $verb, $status = '400') use ($doc) {
    $text = (string)($doc['paths'][$path][$verb]['responses'][$status]['description'] ?? '');
    preg_match('/names no object: ([^.]*)\./', $text, $m);

    return isset($m[1]) ? explode(', ', $m[1]) : [];
};
foreach (
    [
        ['/group/{id}', 'put', ['imageID', 'hosts', 'modules', 'printers', 'snapins']],
        ['/group/join', 'put', ['imageID', 'hosts', 'modules', 'printers', 'snapins']],
        ['/group/join', 'post', ['hosts']],
        ['/group', 'post', ['imageID (with hosts)', 'hosts', 'modules', 'printers', 'snapins']],
        ['/scheduledtask/{id}', 'put', ['imageID', 'hostID']],
        ['/printer/{id}', 'put', ['hosts']],
        ['/rolepermission', 'post', []],
    ] as list($path, $verb, $fields)
) {
    $got = $note($path, $verb);
    $t->check("document: $verb $path lists " . json_encode($fields) . ' (got ' . json_encode($got) . ')', $fields === $got);
}

// v2 writes reach the same services. A missing reference is a 422 problem
// document on the v2 name of the field, and stores nothing.
$v2 = static function ($method, $path, array $body, array $env = []) use ($db) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/api/v2' . $path,
        json_encode((object)$body),
        $env + ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'HTTPS' => 'on'],
        false
    );

    return $r + ['json' => json_decode($r['body'], true) ?: []];
};
$v2Refused = static function ($what, $method, $path, array $body, $field, array $env = []) use ($t, $v2, $seed, $state, $leaks) {
    $seed();
    $before = $state();
    $r = $v2($method, $path, $body, $env);
    $t->check("v2 $what: 422 problem (got {$r['status']} {$r['body']})", 422 === $r['status'] && 'application/problem+json' === $r['type']);
    $t->check("v2 $what: errors[] names $field", [$field] === array_column((array)($r['json']['errors'] ?? []), 'field'));
    $t->check("v2 $what: nothing changes", $before === $state() && !$leaks($r['body']));
};
$v2Host = ['name' => 'v2host', 'macs' => ['00:11:22:33:44:99']];
$v2Image = ['name' => 'v2img', 'path' => 'v2img', 'imageTypeId' => 1, 'osId' => 1, 'imagePartitionTypeId' => 1];
$v2Refused('create a host, imageId', 'POST', '/hosts', ['imageId' => 999999] + $v2Host, 'imageId');
$v2Refused('update a host, imageId', 'PATCH', '/hosts/1', ['imageId' => 999999], 'imageId');
$v2Refused('create an image, osId', 'POST', '/images', ['osId' => 999999] + $v2Image, 'osId');
$v2Refused('update an image, imageTypeId', 'PATCH', '/images/1', ['imageTypeId' => 999999], 'imageTypeId');
// The row goes away after the v2 check and before the write, so the write
// service answers. It names the field as v1 does; the answer must not.
$gone = [
    'SNAP_RACE_MATCH' => '/^\s*(INSERT INTO|UPDATE) `hosts`/',
    'SNAP_RACE_OWN_CONN' => '1',
    'SNAP_RACE_SQL' => 'DELETE FROM `images` WHERE `imageID` = 2',
];
$seed();
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES (2, 'gone', 'gone', 1, 1, 1)");
$before = $count('hosts');
$r = $v2('POST', '/hosts', ['imageId' => 2] + $v2Host, $gone);
$t->check("v2 create a host, image deleted midway: 422 (got {$r['status']} {$r['body']})", 422 === $r['status']);
$t->check('... on imageId', ['imageId'] === array_column((array)($r['json']['errors'] ?? []), 'field'));
$t->check('... and no host is added', $before === $count('hosts') && !$leaks($r['body']));

$t->finish();
