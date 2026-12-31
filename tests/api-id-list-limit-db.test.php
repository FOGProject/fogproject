<?php
/**
 * A list of ids in a request body takes at most Route::EXPAND_MAX_ITEMS ids,
 * on every version of the REST API.
 *
 * Each case is one request through the real router (a php-cgi child) against
 * a scratch database (tests/lib/api-write-safety-db.php):
 *
 *  - one id too many is a 400 on the unversioned routes and a 422 on /api/v1
 *    and /api/v2. errors[] names the field, and the text has the limit;
 *  - nothing is written then;
 *  - the most ids are not refused for their number: they name no object, so
 *    the text is another one;
 *  - an edit of the hosts or the users of an object counts only the ids that
 *    it adds, so a group with more hosts can still get or lose one.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-id-list-limit-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api id list limit: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$limit = \FOG\Router\Route::EXPAND_MAX_ITEMS;
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'one'), (2, 'two')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g')");
$pdo->exec('INSERT INTO `groupMembers` (`gmGroupID`, `gmHostID`) VALUES (1, 1)');
$pdo->exec("INSERT INTO `savedFilters` (`sfID`, `sfUserID`, `sfTable`, `sfName`, `sfValue`) VALUES (1, 1, 'host', 'f', '{}')");

$req = static function ($method, $uri, array $body, array $env = []) use ($db) {
    $v2 = 0 === strpos($uri, '/fog/api/v2/');
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        $uri,
        (string)json_encode($body),
        $env + ($v2 ? ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER] : []),
        !$v2
    );
    $r['json'] = json_decode($r['body'], true) ?: [];

    return $r;
};
$dump = static function () use ($pdo) {
    $rows = [];
    foreach (['hosts', 'groups', 'groupMembers', 'savedFilters', 'savedFilterUserAssoc'] as $table) {
        $rows[] = $pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC);
    }

    return json_encode($rows);
};
// Ids that no row has.
$ids = static function ($count) {
    return range(100001, 100000 + $count);
};
$says = "at most $limit ids";

// [method, path, field, body with the list]
$old = [
    ['PUT', '/group/1/edit', 'hosts', static function ($list) {
        return ['hosts' => $list];
    }],
    ['PUT', '/host/1/edit', 'snapins', static function ($list) {
        return ['snapins' => $list];
    }],
    ['POST', '/group/create', 'hosts', static function ($list) {
        return ['name' => 'new', 'hosts' => $list];
    }],
    ['PUT', '/host/join', 'ids', static function ($list) {
        return ['ids' => $list, 'description' => 'x'];
    }],
    ['PUT', '/group/join', 'hosts', static function ($list) {
        return ['ids' => [1], 'hosts' => $list];
    }],
    ['POST', '/group/join', 'hosts', static function ($list) {
        return ['names' => ['joined'], 'hosts' => $list];
    }],
    ['PUT', '/system/savedfilter/1', 'shares.users', static function ($list) {
        return ['name' => 'renamed', 'shares' => ['users' => $list]];
    }],
    // The writers take an object as a list, so it has the same limit.
    ['PUT', '/group/1/edit', 'hosts', static function ($list) {
        return ['hosts' => (object)array_combine($list, $list)];
    }],
    ['POST', '/group/create', 'hosts', static function ($list) {
        return ['name' => 'new', 'hosts' => (object)array_combine($list, $list)];
    }],
    ['GET', '/software', 'installSnapin', static function ($list) {
        return ['installSnapin' => $list];
    }],
    ['GET', '/host', 'id', static function ($list) {
        return ['id' => $list];
    }],
];
$new = [
    ['PATCH', '/groups/1', 'hostIds', static function ($list) {
        return ['hostIds' => $list];
    }],
    ['POST', '/groups', 'hostIds', static function ($list) {
        return ['name' => 'new', 'hostIds' => $list];
    }],
    ['PATCH', '/hosts/1', 'snapinIds', static function ($list) {
        return ['snapinIds' => $list];
    }],
];
foreach (['/fog' => [400, $old], '/fog/api/v1' => [422, $old], '/fog/api/v2' => [422, $new]] as $prefix => list($status, $cases)) {
    foreach ($cases as list($method, $path, $field, $body)) {
        $label = "$method $prefix$path";
        $before = $dump();
        $r = $req($method, $prefix . $path, $body($ids($limit + 1)));
        $text = substr($r['body'], 0, 300);
        $t->check("$label: one too many is a $status, got {$r['status']} $text", $status === $r['status']);
        $t->check("$label: the text has the limit: $text", false !== strpos($r['body'], $says));
        $t->check(
            "$label: errors[] names $field: $text",
            [$field] === array_column($r['json']['errors'] ?? [], 'field')
            && false !== strpos($r['json']['errors'][0]['message'] ?? '', $says)
        );
        $t->check("$label: nothing is written", $before === $dump());

        $r = $req($method, $prefix . $path, $body($ids($limit)));
        $t->check(
            "$label: $limit ids are not too many: {$r['status']} " . substr($r['body'], 0, 300),
            false === strpos($r['body'], $says) && $r['status'] < 500
        );
        $pdo->exec("DELETE FROM `groups` WHERE `groupID` > 1");
    }
}

// A list in another field of a body filter has the same limit.
foreach (['/fog' => 400, '/fog/api/v1' => 422] as $prefix => $status) {
    $names = array_map('strval', $ids($limit + 1));
    $r = $req('GET', $prefix . '/host', ['name' => $names]);
    $t->check(
        "GET $prefix/host: one name too many is a $status: " . substr($r['body'], 0, 200),
        $status === $r['status'] && ['name'] === array_column($r['json']['errors'] ?? [], 'field')
        && false !== strpos($r['body'], "at most $limit items")
    );
    $r = $req('GET', $prefix . '/host', ['name' => array_slice($names, 1)]);
    $t->check("GET $prefix/host: $limit names are not too many: {$r['status']}", 200 === $r['status']);
}

// A group that already has more hosts than that.
$pdo->exec('DELETE FROM `groupMembers`');
foreach (array_chunk(range(10, 10 + $limit), 500) as $chunk) {
    $pdo->exec('INSERT INTO `hosts` (`hostID`, `hostName`) VALUES ' . implode(',', array_map(static function ($id) {
        return "($id, 'h$id')";
    }, $chunk)));
    $pdo->exec('INSERT INTO `groupMembers` (`gmGroupID`, `gmHostID`) VALUES ' . implode(',', array_map(static function ($id) {
        return "(1, $id)";
    }, $chunk)));
}
$r = $req('GET', '/fog/api/v2/groups/1', []);
$group = $r['json'];
$t->check('v2: the answer has every host of the group, ' . count($group['hostIds'] ?? []), $limit + 1 === count($group['hostIds'] ?? []));
$r = $req('PATCH', '/fog/api/v2/groups/1', ['name' => 'renamed', 'hostIds' => $group['hostIds'] ?? []]);
$t->check('v2: the stored list can be sent back: ' . substr($r['body'], 0, 200), 200 === $r['status'] && 'renamed' === ($r['json']['name'] ?? ''));

$pdo->exec('INSERT INTO `hosts` (`hostID`, `hostName`) VALUES ' . implode(',', array_map(static function ($id) {
    return "($id, 'n$id')";
}, range(20001, 20001 + $limit))));
$count = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `groupMembers` WHERE `gmGroupID` = 1')->fetchColumn();
};
foreach (['/fog/group/1/edit', '/fog/api/v1/group/1', '/fog/api/v2/groups/1'] as $path) {
    $v2 = false !== strpos($path, 'v2');
    $edit = static function (array $list) use ($req, $path, $v2) {
        return $req($v2 ? 'PATCH' : 'PUT', $path, [$v2 ? 'hostIds' : 'hosts' => $list]);
    };
    $all = array_map('intval', $pdo->query('SELECT `gmHostID` FROM `groupMembers` WHERE `gmGroupID` = 1')->fetchAll(\PDO::FETCH_COLUMN));
    $r = $edit(array_merge($all, [20001]));
    $t->check("$path: a large group gets one host: {$r['status']} " . substr($r['body'], 0, 200), count($all) + 1 === $count());
    $r = $edit($all);
    $t->check("$path: and loses it: {$r['status']} " . substr($r['body'], 0, 200), count($all) === $count());
    $r = $edit(array_merge($all, range(20001, 20001 + $limit)));
    $t->check(
        "$path: one too many new ones is refused: {$r['status']} " . substr($r['body'], 0, 200),
        (0 === strpos($path, '/fog/api/') ? 422 : 400) === $r['status']
        && false !== strpos($r['body'], "add at most $limit ids") && count($all) === $count()
    );
    $r = $edit(array_merge($all, array_fill(0, $limit + 1, $all[0])));
    $t->check("$path: a repeated id counts: {$r['status']}", $r['status'] >= 400 && $r['status'] < 500 && count($all) === $count());
}

// A join adds to the stored list, so it works on such a group too.
$r = $req('PUT', '/fog/api/v1/group/join', ['ids' => [1], 'hosts' => [2]]);
$joined = 1 === (int)$pdo->query('SELECT COUNT(*) FROM `groupMembers` WHERE `gmHostID` = 2')->fetchColumn();
$t->check("v1: a join adds to it: {$r['status']} " . substr($r['body'], 0, 200), $joined);
// An association adds and removes one member too.
$r = $req('POST', '/fog/api/v1/groupassociation/create', ['groupID' => 1, 'hostID' => 1]);
$t->check('v1: one more host can join it: ' . $r['status'] . ' ' . substr($r['body'], 0, 200), in_array($r['status'], [200, 201], true));
$link = (int)$pdo->query('SELECT `gmID` FROM `groupMembers` WHERE `gmHostID` = 1')->fetchColumn();
$r = $req('DELETE', '/fog/api/v1/groupassociation/' . $link, []);
$gone = 0 === (int)$pdo->query('SELECT COUNT(*) FROM `groupMembers` WHERE `gmHostID` = 1')->fetchColumn();
$t->check("v1: one host can leave it: {$r['status']} " . substr($r['body'], 0, 200), $link > 0 && $gone);
$r = $req('PATCH', '/fog/api/v1/group/1', ['description' => 'edited']);
$t->check('v1: an edit without the list is accepted: ' . $r['status'], 200 === $r['status']);

// The users of a role and of a user group.
// FOG refuses to take a user away when no administrator would be left.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (50, 'large'), (51, 'admins')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (51, '*')");
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (51, 2)');
$pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (50, 'large')");
$users = range(1001, 1001 + $limit);
foreach (array_chunk(array_merge($users, [9000]), 500) as $chunk) {
    $pdo->exec('INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES ' . implode(',', array_map(static function ($id) {
        return "($id, 'u$id', 'x')";
    }, $chunk)));
}
foreach (array_chunk($users, 500) as $chunk) {
    foreach (['`roleUserAssoc` (`ruaRoleID`, `ruaUserID`)', '`userGroupMembers` (`ugmGroupID`, `ugmUserID`)'] as $into) {
        $pdo->exec("INSERT INTO $into VALUES " . implode(',', array_map(static function ($id) {
            return "(50, $id)";
        }, $chunk)));
    }
}
foreach (['roles', 'user-groups'] as $path) {
    foreach (['gets' => array_merge($users, [9000]), 'loses' => $users] as $verb => $list) {
        $r = $req('PATCH', "/fog/api/v2/$path/50", ['userIds' => $list]);
        $t->check(
            "v2: a large one of $path $verb one user: {$r['status']} " . substr($r['body'], 0, 200),
            200 === $r['status'] && count($list) === count($r['json']['userIds'] ?? [])
        );
    }
}

// A caller of one site, and a group full of hosts of another one. Not '*':
// that has no site limit.
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'A'), (2, 'B')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (1, 1)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (1, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (1, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) SELECT 2, `hostID` FROM `hosts` WHERE `hostID` > 2');
foreach (['/fog/api/v1/group/1', '/fog/api/v2/groups/1'] as $path) {
    $pdo->exec('DELETE FROM `groupMembers` WHERE `gmHostID` = 1');
    $hidden = $count();
    $v2 = false !== strpos($path, 'v2');
    $r = $req($v2 ? 'PATCH' : 'PUT', $path, [$v2 ? 'hostIds' : 'hosts' => [1]], ['SNAP_PERMS' => 'host.view,host.edit,group.view,group.edit']);
    $t->check("$path: a caller of one site adds a host: {$r['status']} " . substr($r['body'], 0, 200), 200 === $r['status']);
    $t->check("$path: the hidden members stay ($hidden, then " . $count() . ')', $hidden > $limit && $hidden + 1 === $count());
}

$t->finish();
