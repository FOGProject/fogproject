<?php
/**
 * No write puts a snapin in a storage group that the user cannot see (#4165).
 *
 * The twin of image-hidden-group-edit-db.test.php: the check is the same code.
 * Checks, on the pages, the unversioned routes, v1 and v2, that:
 *  - a write that adds a snapin to such a group, or makes it the primary one,
 *    is refused, changes nothing and does not name the node;
 *  - a create, an upload and an import are refused too, and no node is asked;
 *  - a write that does not change the groups works, also with a hidden group;
 *  - with no such plugin every write works.
 *
 * Needs FOG_TEST_DSN and php-cgi. The scratch database is per run: wsafeSetup()
 * names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/snapin-hidden-group-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP snapin hidden group: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/hidden-group-rig.php';

use FOG\Pages\SnapinManagement;
use FOG\Pages\StorageGroupManagement;
use FOG\Router\Route;

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the snapin storage group requests did not run');
    $t->skip('snapin hidden group: no php-cgi binary');
}
list($db, $pdo) = hiddenGroupBoot('snapin-hidden-group-db');

/** One snapin, in these groups: id => primary. */
$reset = static function (array $groups) use ($pdo): void {
    HiddenGroupPlugin::set('');
    foreach (['snapinGroupAssoc', 'snapins', 'history', 'auditChange', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO snapins (sID, sName, sFilePath, sArgs) VALUES (1, 'Tool', 'tool.ps1', '')");
    foreach ($groups as $group => $primary) {
        $pdo->exec("INSERT INTO snapinGroupAssoc (sgaID, sgaSnapinID, sgaStorageGroupID, sgaPrimary) VALUES (50$group, 1, $group, $primary)");
    }
};
/** Every link as snapin:group:primary, with 1 for the snapin of $reset. */
$links = static function (string $where = '1') use ($pdo): array {
    return $pdo->query('SELECT CONCAT_WS(":", IF(sgaSnapinID = 1, 1, "new"), sgaStorageGroupID, IF(sgaPrimary = 1, 1, 0))'
        . " FROM snapinGroupAssoc WHERE $where ORDER BY 1")->fetchAll(\PDO::FETCH_COLUMN);
};
$groupsOf = static function (array $links): array {
    return array_map(static function ($link) {
        return substr($link, 0, -2);
    }, $links);
};
$snapins = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM snapins')->fetchColumn();
};
$api = static function (string $method, string $path, $body, string $what, array $headers = []) use ($db): array {
    return hiddenGroupApi($db, $method, $path, $body, $what, $headers);
};
$pages = [
    'snapin' => static function () {
        return new class extends SnapinManagement {
            use EfdPageStub;
        };
    },
    'storagegroup' => static function () {
        return new class extends StorageGroupManagement {
            use EfdPageStub;
        };
    }
];
$post = static function (string $node, int $id, string $tab, array $fields, string $what, string $method = 'editPost') use ($pages): array {
    return hiddenGroupPost($pages[$node], $node, $id, $tab, $fields, $what, $method);
};
$legacy = ['unversioned' => 'snapin', 'v1' => 'api/v1/snapin'];
$say = static function (array $got): string {
    return ', got ' . substr((string)json_encode($got), 0, 420);
};

// name => [groups before, the write, the refusal: status and field or code]
$adds = [];
foreach ($legacy as $version => $path) {
    $adds["$version PATCH, a group more"] = [[3 => 1], static function ($what) use ($api, $path) {
        return $api('PATCH', "$path/1", ['storagegroups' => [3, 2]], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version PUT, another group"] = [[3 => 1], static function ($what) use ($api, $path) {
        return $api('PUT', "$path/1", ['storagegroups' => [2]], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version POST of an association"] = [[3 => 1], static function ($what) use ($api, $path) {
        return $api('POST', "{$path}groupassociation", ['snapinID' => 1, 'storagegroupID' => 2], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version PATCH of an association, primary"] = [[2 => 0, 3 => 1], static function ($what) use ($api, $path) {
        return $api('PATCH', "{$path}groupassociation/502", ['primary' => 1], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version PATCH of an association, no longer primary"] = [[2 => 0, 3 => 1], static function ($what) use ($api, $path) {
        return $api('PATCH', "{$path}groupassociation/503", ['primary' => 0], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version PUT of an association, another group"] = [[3 => 1], static function ($what) use ($api, $path) {
        return $api('PUT', "{$path}groupassociation/503", ['storagegroupID' => 2], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version bulk update"] = [[3 => 1], static function ($what) use ($api, $path) {
        return $api('PUT', "$path/join", ['ids' => [1], 'storagegroups' => [2]], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version bulk update of an association, primary"] = [[2 => 0, 3 => 1], static function ($what) use ($api, $path) {
        return $api('PUT', "{$path}groupassociation/join", ['ids' => [502], 'primary' => 1], $what);
    }, [404, 'storage_pool.not_found']];
}
$adds['v2 PATCH, a group more'] = [[3 => 1], static function ($what) use ($api) {
    return $api('PATCH', 'api/v2/snapins/1', ['storageGroupIds' => [3, 2]], $what);
}, [422, 'storageGroupIds']];
$adds['v2 PATCH of an association, primary'] = [[2 => 0, 3 => 1], static function ($what) use ($api) {
    return $api('PATCH', 'api/v2/snapin-group-associations/502', ['primary' => true], $what);
}, [422, 'primary']];
$adds['v2 PATCH of an association, no longer primary'] = [[2 => 0, 3 => 1], static function ($what) use ($api) {
    return $api('PATCH', 'api/v2/snapin-group-associations/503', ['primary' => false], $what);
}, [422, 'primary']];
foreach ([
    'snapin, Storage Groups, add' => [[3 => 1], 'snapin', 1, 'snapin-storagegroup', ['confirmadd' => '1', 'additems' => ['2']]],
    'snapin, Storage Groups, primary' => [[2 => 0, 3 => 1], 'snapin', 1, 'snapin-storagegroup', ['confirmprimary' => '1', 'primary' => '2']],
    'snapin, Storage Groups, no primary' => [[2 => 0, 3 => 1], 'snapin', 1, 'snapin-storagegroup', ['confirmprimary' => '1', 'primary' => '']],
    'storage group, Snapins, add' => [[3 => 1], 'storagegroup', 2, 'storagegroup-snapin', ['confirmadd' => '1', 'additems' => ['1']]],
    'storage group, Snapins, add and make primary' => [[3 => 1], 'storagegroup', 2, 'storagegroup-snapin', ['confirmaddprimary' => '1', 'additems' => ['1']]],
    'storage group, Snapins, make primary' => [[2 => 0, 3 => 1], 'storagegroup', 2, 'storagegroup-snapin', ['confirmaddprimary' => '1', 'additems' => ['1']]],
    'storage group, Snapins, no longer primary' => [[2 => 0, 3 => 1], 'storagegroup', 3, 'storagegroup-snapin', ['confirmdelprimary' => '1', 'remitems' => ['1']]]
] as $name => list($before, $node, $id, $tab, $fields)) {
    $adds["page: $name"] = [$before, static function ($what) use ($post, $node, $id, $tab, $fields) {
        return $post($node, $id, $tab, $fields, $what);
    }, [400, '']];
}
foreach ($adds as $name => list($before, $write, list($status, $mark))) {
    $reset($before);
    $was = $links();
    list($sent, $code) = [$status, $mark];
    foreach (HiddenGroupPlugin::SECOND as $what) {
        $isGroup = 0 === strpos($what, 'storagegroup');
        $text = $isGroup ? 'This storage group was not found.' : 'This storage node was not found.';
        list($status, $mark) = [$sent, $code];
        if ($isGroup && hiddenGroupIsNamed($name)) {
            list($status, $mark, $text) = [0 === strpos($name, 'v1') ? 422 : 400,'validation.invalid', 'A referenced object does not exist.'];
        }
        $reset($before);
        $got = $write($what);
        $t->check("$name: refused with a hidden $what" . $say($got), $status === $got[0]
            && ('' === $mark || false !== strpos($got[1], '"' . $mark . '"')));
        // v2 says of a hidden group that there is no object with that ID.
        $t->check("$name: hidden $what: the text says what is not found" . $say($got), false !== strpos($got[1], $text)
            || (422 === $status && $isGroup && false !== strpos($got[1], 'There is no object with the id 2.')));
        $t->check("$name: hidden $what: the answer does not name the node" . $say($got), 0 === preg_match('/store7|\b72\b/', $got[1]));
        $t->check("$name: hidden $what: nothing is written" . $say($links()), $was === $links());
    }
    foreach (['', 'storagenode:71', 'storagegroup:1:lists'] as $what) {
        $reset($before);
        $got = $write($what);
        $t->check("$name: works, hidden: " . ($what ?: 'nothing') . $say($got), $got[0] >= 200 && $got[0] < 300 && $was !== $links());
    }
}

// ---- The groups do not change: each write works with a hidden one there.
$edits = [
    'unversioned PATCH that names the groups' => static function ($what) use ($api) {
        return $api('PATCH', 'snapin/1', ['storagegroups' => [2, 3], 'description' => 'sent'], $what);
    },
    'v1 PUT without the groups' => static function ($what) use ($api) {
        return $api('PUT', 'api/v1/snapin/1', ['description' => 'sent'], $what);
    },
    'v2 PUT of what was read' => static function ($what) use ($api) {
        $read = (array)json_decode($api('GET', 'api/v2/snapins/1', null, $what)[1], true);
        unset($read['etag']);
        return $api('PUT', 'api/v2/snapins/1', ['description' => 'sent'] + $read, $what);
    }
];
foreach ($edits as $name => $write) {
    foreach ([[2 => 0, 3 => 1], [2 => 1, 3 => 0]] as $before) {
        foreach (HiddenGroupPlugin::SECOND as $what) {
            $reset($before);
            $was = $links();
            $got = $write($what);
            $t->check("$name: works with a hidden $what in " . json_encode($before) . $say($got), 200 === $got[0]
                && $groupsOf($was) === $groupsOf($links()) && 'sent' === $pdo->query('SELECT sDesc FROM snapins')->fetchColumn());
        }
    }
}

// ---- The last group is removed. The snapin then uses group 1.
$empties = [
    'v2' => [static function ($what) use ($api) {
        return $api('PATCH', 'api/v2/snapins/1', ['storageGroupIds' => []], $what);
    }, 422],
    'page: snapin' => [static function ($what) use ($post) {
        return $post('snapin', 1, 'snapin-storagegroup', ['confirmdel' => '1', 'remitems' => ['3']], $what);
    }, 400],
    'page: storage group' => [static function ($what) use ($post) {
        return $post('storagegroup', 3, 'storagegroup-snapin', ['confirmdel' => '1', 'remitems' => ['1']], $what);
    }, 400]
];
foreach ($legacy as $version => $path) {
    $empties["$version PATCH"] = [static function ($what) use ($api, $path) {
        return $api('PATCH', "$path/1", ['storagegroups' => []], $what);
    }, 404];
    $empties["$version DELETE of the association"] = [static function ($what) use ($api, $path) {
        return $api('DELETE', "{$path}groupassociation/503", null, $what);
    }, 404];
}
foreach ($empties as $name => list($write, $status)) {
    foreach (HiddenGroupPlugin::FIRST as $what) {
        $reset([3 => 1]);
        $got = $write($what);
        $t->check("$name: no group left, and a hidden $what: refused" . $say($got), $status === $got[0] && ['1:3:1'] === $links());
    }
    foreach (['', 'storagenode:72'] as $what) {
        $reset([3 => 1]);
        $got = $write($what);
        $t->check("$name: no group left works, hidden: $what" . $say([$got, $links()]), $got[0] < 300 && [] === array_diff($links(), ['1:1:1']));
    }
    // The snapin was in the hidden group already.
    if ('v2' !== $name && false === strpos($name, 'PATCH')) {
        $reset([2 => 0, 3 => 1]);
        $got = $write('storagenode:72');
        $t->check("$name: a group beside a hidden one is removed" . $say([$got, $links()]), $got[0] < 300 && ['1:2'] === $groupsOf($links()));
    }
}

// ---- A create.
foreach ($legacy + ['v2' => 'api/v2/snapins'] as $version => $path) {
    $body = ['name' => 'New', 'file' => 'new.ps1', 'v2' === $version ? 'storageGroupIds' : 'storagegroups' => [1, 2]];
    foreach (array_merge(HiddenGroupPlugin::FIRST, HiddenGroupPlugin::SECOND) as $what) {
        $reset([3 => 1]);
        $got = $api('POST', $path, $body, $what);
        $t->check("$version: a create in groups 1 and 2, hidden $what: refused" . $say($got), hiddenGroupCreateStatus($version, $what) === $got[0]
            && 0 === preg_match('/store7|\b7[12]\b/', $got[1]) && ['1:3:1'] === $links() && 1 === $snapins());
    }
    foreach (['', 'storagenode:73'] as $what) {
        $reset([3 => 1]);
        $got = $api('POST', $path, $body, $what);
        $t->check("$version: a create in groups 1 and 2 works, hidden: $what" . $say($got), $got[0] >= 200 && $got[0] < 300 && 2 === $snapins() && 3 === count($links()));
    }
}
// The page, with a file that is on the node already.
$create = static function (string $group, string $what) use ($post): array {
    return $post('snapin', 0, '', ['snapin' => 'New', 'snapinfileexist' => 'new.ps1', 'storagegroup' => $group], $what, 'addPost');
};
foreach (['2' => HiddenGroupPlugin::SECOND, '' => ['storagenode:71', 'storagenode:71:lists']] as $group => $hidden) {
    $group = (string)$group;
    foreach ($hidden as $what) {
        $reset([3 => 1]);
        $got = $create($group, $what);
        // A hidden group is answered as a missing one.
        $text = 0 === strpos($what, 'storagegroup') ? 'A referenced object does not exist.' : 'This storage node was not found.';
        $t->check("page: a create in group '$group', hidden $what: refused" . $say($got), 400 === $got[0] && false !== strpos($got[1], $text)
            && 0 === preg_match('/store7|\b7[12]\b/', $got[1]) && 1 === $snapins());
    }
    $reset([3 => 1]);
    $got = $create($group, 'storagenode:73');
    $t->check("page: a create in group '$group' works" . $say($got), 201 === $got[0] && ['new:' . ($group ?: 1) . ':1'] === $links('sgaSnapinID <> 1'));
}
// The page takes the lowest group that the user can see (#4155).
$reset([3 => 1]);
$got = $create('', 'storagegroup:1');
$t->check('page: a create in no group, the first group hidden: in the next one' . $say($got), 201 === $got[0] && ['new:2:1'] === $links('sgaSnapinID <> 1'));
// An upload is refused before the node is asked: the rig has no SSH.
$part = "--rig\r\nContent-Disposition: form-data; name=\"";
$upload = "{$part}snapin\"\r\n\r\nNew\r\n{$part}storagegroup\"\r\n\r\n2\r\n{$part}snapinfile\"; filename=\"new.ps1\"\r\n"
    . "Content-Type: application/octet-stream\r\n\r\npayload\r\n--rig--\r\n";
foreach ($legacy as $version => $path) {
    foreach (HiddenGroupPlugin::SECOND as $what) {
        $reset([3 => 1]);
        $got = $api('POST', "$path/createwithfile", $upload, $what, ['CONTENT_TYPE' => 'multipart/form-data; boundary=rig']);
        $isGroup = 0 === strpos($what, 'storagegroup');
        $t->check("$version: an upload to a hidden $what is refused" . $say($got), ($isGroup ? 400 : 404) === $got[0]
            && false !== strpos($got[1], $isGroup ? 'A referenced object does not exist.' : '"storage_pool.not_found"') && 1 === $snapins());
    }
}

// ---- An import. A hidden group is an unknown name there, so the snapin goes
// to the default group.
foreach ([
    'a named group' => ['storagegroups:second', ['storagenode:72', 'storagenode:72:lists'], ['new:2:1']],
    'the default group' => ['', ['storagenode:71', 'storagegroup:1'], ['new:1:1']]
] as $name => list($cell, $hidden, $groups)) {
    foreach (array_merge($hidden, ['']) as $what) {
        $reset([3 => 1]);
        HiddenGroupPlugin::set($what);
        list(, $body) = Route::importExportPage('snapin', 'import')->importText("name,file,associations\nNew,new.ps1,$cell\n", false);
        $got = (string)json_encode($body);
        $made = $links('sgaSnapinID <> 1');
        $t->check("import, $name, hidden: $what" . $say([$got, $made]), '' === $what
            ? $groups === $made
            : [] === $made && 1 === $snapins() && false !== strpos($got, 'was not found.') && false === strpos($got, 'store7'));
    }
}

$t->finish();
