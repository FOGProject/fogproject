<?php
/**
 * A host write with a MAC another host owns answers 409 and moves nothing (#2763).
 *
 * Until #2763, Host::addMAC() wrote through insertBatch(), an upsert on the
 * unique hmMAC, and Host::save() wrote the primary MAC the same way. So POST
 * /host, PUT or PATCH /host/{id} and PUT /host/join moved a MAC that another
 * host owned to the host being written, and answered 200. Each now answers 409
 * resource.duplicate with the field that carried the MAC, before any write.
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php), on both prefixes:
 *
 *  - create with `macs`, `mac` or `primac` that another host owns: 409, the
 *    field is named, no host row is written, the owner keeps the MAC;
 *  - create, and another request stores the MAC after the check: the same;
 *  - edit that adds an owned MAC, or sets an owned `primac`: 409, the owner
 *    and the edited host are unchanged (no partial write);
 *  - join (PUT /host/join) that adds an owned MAC: 409;
 *  - controls: the host's OWN MAC is a no-op that answers 2xx, and a free MAC
 *    is added.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-host-mac-owned-409-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api host mac owned 409: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$req = static function ($method, $uri, $body, array $headers = []) use ($db) {
    // v2 takes a Bearer token over HTTPS only.
    $v2 = 0 === strpos($uri, '/fog/api/v2/');
    $headers += $v2 ? ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER] : [];

    return wsafeRequest(__FILE__, $db, $method, $uri, $body, $headers, !$v2);
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};
$dump = static function ($table) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC));
};
$fieldsOf = static function ($body) {
    return array_column((array)($body['errors'] ?? []), 'field');
};
$seq = 0;
// A fresh MAC per call, so no case reads another case's rows.
$mac = static function () use (&$seq) {
    $seq++;

    return sprintf('02:00:00:00:%02x:%02x', intdiv($seq, 256), $seq % 256);
};
$addHost = static function ($name, array $macs) use ($pdo) {
    $pdo->prepare('INSERT INTO `hosts` (`hostName`) VALUES (?)')->execute([$name]);
    $id = (int)$pdo->lastInsertId();
    foreach ($macs as $i => $m) {
        $pdo->prepare('INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (?, ?, ?)')
            ->execute([$id, $m, 0 === $i ? 1 : 0]);
    }

    return $id;
};
$macsOf = static function ($id) use ($pdo) {
    $s = $pdo->prepare('SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = ? ORDER BY `hmMAC`');
    $s->execute([$id]);

    return $s->fetchAll(\PDO::FETCH_COLUMN);
};
$is409 = static function ($r, $field) use ($fieldsOf) {
    $body = json_decode($r['body'], true) ?: [];

    return 409 === $r['status']
        && 'resource.duplicate' === ($body['code'] ?? '')
        && [$field] === $fieldsOf($body)
        && isset($body['error']) && $body['error'] === ($body['detail'] ?? null);
};
// The read that looks for a reserved MAC (#3146) before the host row is
// written. It locks the range of the MAC, so no other request can store one
// between it and the COMMIT: a race has to win before it.
$lockRead = '/FROM hostMAC m JOIN hosts h .* FOR UPDATE/s';
$is409v2 = static function ($r) use ($fieldsOf) {
    $body = json_decode($r['body'], true) ?: [];

    return 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? '') && ['macs'] === $fieldsOf($body);
};

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $pdo->exec('DELETE FROM `hostMAC`');
    $pdo->exec('DELETE FROM `hosts`');
    $ownerMac = $mac();
    $owner = $addHost('owner-' . ($v1 ? 'v1' : 'u'), [$ownerMac]);
    $hostsBefore = $count('hosts');
    $ownerRows = $dump('hostMAC');

    // create ----------------------------------------------------------------
    foreach (['macs' => [$ownerMac], 'mac' => $ownerMac, 'primac' => $ownerMac] as $field => $value) {
        $r = $req('POST', $prefix . '/host', json_encode(['name' => 'new-' . $field, $field => $value]));
        $t->check("$label create: an owned $field answers 409 resource.duplicate naming $field", $is409($r, $field));
        $t->check("$label create: an owned $field writes no host row", $hostsBefore === $count('hosts'));
        $t->check("$label create: an owned $field leaves the owner's MAC rows unchanged", $ownerRows === $dump('hostMAC'));
        $t->check("$label create: the body holds no MAC", false === stripos($r['body'], $ownerMac));
    }
    // An owned MAC among free ones is still refused as a whole.
    $r = $req('POST', $prefix . '/host', json_encode(['name' => 'new-mixed', 'primac' => $mac(), 'macs' => [$mac(), $ownerMac]]));
    $t->check("$label create: one owned MAC among free ones answers 409 naming macs", $is409($r, 'macs'));
    $t->check("$label create: and writes no host row", $hostsBefore === $count('hosts'));

    // Another request stores the MAC after the check, on its own connection,
    // just before the create locks and writes its MACs (#4508): the same answer.
    $rows = $dump('hosts') . $dump('hostMAC');
    foreach (['primac', 'mac', 'macs', 'macs beside primac', 'mac beside primac'] as $case) {
        $field = explode(' ', $case)[0];
        $raced = $mac();
        $sent = [$field => 'macs' === $field ? [$raced, $mac()] : $raced];
        if ($field !== $case) {
            $sent['primac'] = $mac();
        }
        $r = $req('POST', $prefix . '/host', json_encode(['name' => 'race'] + $sent), [
            'SNAP_RACE_MATCH' => $lockRead,
            'SNAP_RACE_SQL' => "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($owner, '$raced')",
            'SNAP_RACE_OWN_CONN' => '1',
        ]);
        $t->check("$label create, race for $case: answers 409 naming $field (got {$r['status']})", $is409($r, $field));
        $t->check("$label create, race for $case: the other host keeps it", in_array($raced, $macsOf($owner), true));
        $pdo->exec("DELETE FROM `hostMAC` WHERE `hmMAC` = '$raced'");
        $t->check("$label create, race for $case: no host is left behind", $rows === $dump('hosts') . $dump('hostMAC'));
        $pdo->exec("DELETE FROM `hosts` WHERE `hostName` = 'race'");
        $pdo->exec('DELETE FROM `hostMAC` WHERE `hmHostID` NOT IN (SELECT `hostID` FROM `hosts`)');
    }
    // One MAC sent in two fields, in two spellings, is not taken.
    $twice = $mac();
    $r = $req('POST', $prefix . '/host', json_encode(['name' => 'twice', 'primac' => $twice, 'macs' => [strtoupper($twice)]]));
    $t->check("$label create: the same MAC twice answers 2xx (got {$r['status']})", $r['status'] >= 200 && $r['status'] < 300);
    $id = (int)$pdo->query("SELECT `hostID` FROM `hosts` WHERE `hostName` = 'twice'")->fetchColumn();
    $t->check("$label create: the same MAC twice is stored once", [$twice] === $macsOf($id));
    $pdo->exec("DELETE FROM `hostMAC` WHERE `hmHostID` = $id");
    $pdo->exec("DELETE FROM `hosts` WHERE `hostID` = $id");

    // edit ------------------------------------------------------------------
    $editMac = $mac();
    $edited = $addHost('edited-' . ($v1 ? 'v1' : 'u'), [$editMac]);
    $snapshot = $dump('hosts') . $dump('hostMAC');
    foreach (['PUT', 'PATCH'] as $verb) {
        $r = $req($verb, $prefix . '/host/' . $edited, json_encode(['macs' => [$editMac, $ownerMac]]));
        $t->check("$label $verb: adding an owned MAC answers 409 naming macs", $is409($r, 'macs'));
        $t->check("$label $verb: the owner and the edited host are unchanged", $snapshot === $dump('hosts') . $dump('hostMAC'));
        $r = $req($verb, $prefix . '/host/' . $edited, json_encode(['description' => 'changed', 'primac' => $ownerMac]));
        $t->check("$label $verb: an owned primac answers 409 naming primac", $is409($r, 'primac'));
        $t->check("$label $verb: and no field of the edit is written", $snapshot === $dump('hosts') . $dump('hostMAC'));
    }

    // join ------------------------------------------------------------------
    $r = $req('PUT', $prefix . '/host/join', json_encode(['ids' => [$edited], 'macs' => [$ownerMac]]));
    $t->check("$label join: adding an owned MAC answers 409 naming macs", $is409($r, 'macs'));
    $t->check("$label join: the owner and the joined host are unchanged", $snapshot === $dump('hosts') . $dump('hostMAC'));

    // join with two ids: one MAC belongs to one host, so even a free MAC is
    // refused, and neither host is written.
    $second = $addHost('second-' . ($v1 ? 'v1' : 'u'), [$mac()]);
    $snapshot2 = $dump('hosts') . $dump('hostMAC');
    $r = $req('PUT', $prefix . '/host/join', json_encode(['ids' => [$edited, $second], 'macs' => [$mac()]]));
    $t->check("$label join: two ids with one free MAC answer 409 naming macs", $is409($r, 'macs'));
    $t->check("$label join: and neither host is changed", $snapshot2 === $dump('hosts') . $dump('hostMAC'));

    // an owned MAC in uppercase is still owned
    $upper = strtoupper($ownerMac);
    foreach (['mac' => $upper, 'primac' => $upper, 'macs' => [$upper]] as $field => $value) {
        $r = $req('POST', $prefix . '/host', json_encode(['name' => 'up-' . $field, $field => $value]));
        $t->check("$label create: an uppercase owned $field answers 409 naming $field", $is409($r, $field));
    }
    $t->check("$label create: the uppercase cases write no host row", $snapshot2 === $dump('hosts') . $dump('hostMAC'));

    // swapping the primary to the host's own additional MAC
    $oldPrimary = $mac();
    $newPrimary = $mac();
    $swap = $addHost('swap-' . ($v1 ? 'v1' : 'u'), [$oldPrimary, $newPrimary]);
    $r = $req('PUT', $prefix . '/host/' . $swap, json_encode(['primac' => $newPrimary]));
    $t->check("$label swap: a primac that is the host's own additional MAC answers 2xx", $r['status'] >= 200 && $r['status'] < 300);
    $s = $pdo->prepare('SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = ? AND `hmPrimary` = 1');
    $s->execute([$swap]);
    $t->check("$label swap: exactly one primary row, the new MAC", [$newPrimary] === $s->fetchAll(\PDO::FETCH_COLUMN));
    $t->check("$label swap: the old primary is still an additional MAC", [$oldPrimary, $newPrimary] === $macsOf($swap));

    // controls --------------------------------------------------------------
    // The hosts added above are part of the baseline now.
    $snapshot = $dump('hosts') . $dump('hostMAC');
    $r = $req('PUT', $prefix . '/host/' . $edited, json_encode(['macs' => [$editMac]]));
    $t->check("$label control: re-sending the host's own MAC answers 2xx", $r['status'] >= 200 && $r['status'] < 300);
    $t->check("$label control: and changes nothing", $snapshot === $dump('hosts') . $dump('hostMAC'));
    $r = $req('PUT', $prefix . '/host/join', json_encode(['ids' => [$edited], 'macs' => [$editMac]]));
    $t->check("$label control: joining the host's own MAC answers 2xx", $r['status'] >= 200 && $r['status'] < 300);
    $t->check("$label control: and changes nothing", $snapshot === $dump('hosts') . $dump('hostMAC'));
    $free = $mac();
    $r = $req('PUT', $prefix . '/host/' . $edited, json_encode(['macs' => [$editMac, $free]]));
    $t->check("$label control: a free MAC on an edit answers 2xx", $r['status'] >= 200 && $r['status'] < 300);
    $t->check("$label control: and is added", [$editMac, $free] === $macsOf($edited));
    $free2 = $mac();
    $r = $req('PUT', $prefix . '/host/join', json_encode(['ids' => [$edited], 'macs' => [$free2]]));
    $t->check("$label control: a free MAC on a join answers 2xx", $r['status'] >= 200 && $r['status'] < 300);
    $t->check("$label control: and is added", in_array($free2, $macsOf($edited), true));
    $free3 = $mac();
    $r = $req('POST', $prefix . '/host', json_encode(['name' => 'fresh-' . ($v1 ? 'v1' : 'u'), 'macs' => [$free3, $mac()]]));
    $t->check("$label control: a create with free MACs answers 2xx", $r['status'] >= 200 && $r['status'] < 300);
    $t->check(
        "$label control: and the host holds the primary MAC",
        1 === (int)$pdo->query('SELECT COUNT(*) FROM `hostMAC` WHERE `hmMAC` = ' . $pdo->quote($free3))->fetchColumn()
    );
    $t->check("$label control: the owner still holds its MAC", [$ownerMac] === $macsOf($owner));
}

// v2 has one list, and its first MAC is the primary one. A taken MAC, stored
// before the check or in the race after it, is refused by the name `macs`.
$ownerMac = $mac();
$owner = $addHost('owner-v2', [$ownerMac]);
$rows = $dump('hosts') . $dump('hostMAC');
foreach (['primary' => 0, 'extra' => 1] as $which => $index) {
    $sent = [$mac(), $mac(), $mac()];
    $sent[$index] = $ownerMac;
    $r = $req('POST', '/fog/api/v2/hosts', json_encode(['name' => 'v2-owned', 'macs' => $sent]));
    $t->check("v2 create: an owned $which MAC answers 409 naming macs (got {$r['status']} {$r['body']})", $is409v2($r));
    $t->check("v2 create: an owned $which MAC writes nothing", $rows === $dump('hosts') . $dump('hostMAC'));
    $sent = [$mac(), $mac(), $mac()];
    $r = $req('POST', '/fog/api/v2/hosts', json_encode(['name' => 'v2-race', 'macs' => $sent]), [
        'SNAP_RACE_MATCH' => $lockRead,
        'SNAP_RACE_SQL' => "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($owner, '{$sent[$index]}')",
        'SNAP_RACE_OWN_CONN' => '1',
    ]);
    $t->check("v2 create, race for the $which MAC: answers 409 naming macs (got {$r['status']} {$r['body']})", $is409v2($r));
    $t->check("v2 create, race for the $which MAC: the other host keeps it", in_array($sent[$index], $macsOf($owner), true));
    $pdo->exec("DELETE FROM `hostMAC` WHERE `hmMAC` = '{$sent[$index]}'");
    $t->check("v2 create, race for the $which MAC: no host is left behind", $rows === $dump('hosts') . $dump('hostMAC'));
}
$sent = [$mac(), $mac()];
$r = $req('POST', '/fog/api/v2/hosts', json_encode(['name' => 'v2-free', 'macs' => $sent]));
$id = (int)$pdo->query("SELECT `hostID` FROM `hosts` WHERE `hostName` = 'v2-free'")->fetchColumn();
$t->check("v2 create, control: free MACs are stored (got {$r['status']})", 201 === $r['status'] && $sent === $macsOf($id));

$t->finish();
