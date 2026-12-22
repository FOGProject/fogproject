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

$t->finish();
