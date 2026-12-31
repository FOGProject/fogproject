<?php
/**
 * A hidden storage group looks like a missing one, and no other way leads an
 * image or a snapin to it (#4165).
 *
 * Checks that:
 *  - a write that names a hidden storage group gets the exact answer of a group
 *    that does not exist, on the unversioned routes, v1, v2 and the pages;
 *  - a delete of storage groups that would move an item to a hidden default
 *    group is refused before anything goes;
 *  - a restore from Recently Deleted brings an item back to the groups it had,
 *    and refuses when it would fall to a hidden default group;
 *  - a bulk update is all or nothing;
 *  - a v2 PUT does not refuse after its first write;
 *  - a user with no such plugin, or a plugin for another class, is not refused,
 *    and with no plugin the check asks the database nothing;
 *  - a hidden master node that is disabled refuses nothing.
 *
 * Needs FOG_TEST_DSN and php-cgi. The scratch database is per run: wsafeSetup()
 * names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/hidden-group-is-missing-db.test.php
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
    echo "SKIP hidden group is missing: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/hidden-group-rig.php';

use FOG\Items\RecycleBin;
use FOG\Pages\ImageManagement;
use FOG\Pages\SnapinManagement;
use FOG\Pages\StorageGroupManagement;
use FOG\Util\StoragePools;

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the storage group requests did not run');
    $t->skip('hidden group is missing: no php-cgi binary');
}
list($db, $pdo) = hiddenGroupBoot('hidden-group-is-missing-db');
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) VALUES (1, 'Everything', 'all')");

const HGM = [
    'image' => ['table' => 'imageGroupAssoc', 'link' => 'iga', 'item' => 'igaImageID', 'v2' => 'images'],
    'snapin' => ['table' => 'snapinGroupAssoc', 'link' => 'sga', 'item' => 'sgaSnapinID', 'v2' => 'snapins']
];
/** Two images and two snapins, each in these groups: item => [group => primary]. */
$reset = static function (array $items) use ($pdo): void {
    HiddenGroupPlugin::set('');
    foreach (['imageGroupAssoc', 'snapinGroupAssoc', 'images', 'snapins', 'deletedObjects', 'history', 'auditChange', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT IGNORE INTO nfsGroups (ngID, ngName) VALUES (1, 'first'), (2, 'second'), (3, 'third')");
    $pdo->exec("UPDATE nfsGroupMembers SET ngmGroupID = ngmID - 70, ngmIsEnabled = '1'");
    $pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageOSID, imageTypeID, imagePartitionTypeID, imageEnabled)
        VALUES (1, 'one', 'one', 1, 1, 1, 1), (2, 'two', 'two', 1, 1, 1, 1)");
    $pdo->exec("INSERT INTO snapins (sID, sName, sFilePath, sArgs) VALUES (1, 'one', 'one.ps1', ''), (2, 'two', 'two.ps1', '')");
    foreach ($items as $id => $groups) {
        foreach ($groups as $group => $primary) {
            foreach (HGM as $c) {
                $pdo->exec("INSERT INTO `{$c['table']}` ({$c['link']}ID, {$c['item']}, {$c['link']}StorageGroupID, {$c['link']}Primary)
                    VALUES (5$id$group, $id, $group, $primary)");
            }
        }
    }
};
$links = static function (string $class) use ($pdo): array {
    $c = HGM[$class];
    return $pdo->query("SELECT CONCAT_WS(':', {$c['item']}, {$c['link']}StorageGroupID) FROM `{$c['table']}` ORDER BY 1")
        ->fetchAll(\PDO::FETCH_COLUMN);
};
$count = static function (string $sql) use ($pdo): int {
    return (int)$pdo->query($sql)->fetchColumn();
};
$api = static function (string $method, string $path, $body, string $what, array $headers = []) use ($db): array {
    return hiddenGroupApi($db, $method, $path, $body, $what, $headers);
};
$pages = [
    'image' => static function () {
        return new class extends ImageManagement {
            use EfdPageStub;
        };
    },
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
$say = static function ($got): string {
    return ', got ' . substr((string)json_encode($got), 0, 600);
};

// ---- Hidden and missing get one answer. Each write takes the group.
$hidden = ['storagegroup:2', 'storagegroup:2:lists'];
foreach (HGM as $class => $c) {
    $new = 'image' === $class
        ? ['name' => 'New', 'path' => 'New', 'osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1]
        : ['name' => 'New', 'file' => 'new.ps1'];
    $link = 'image' === $class ? 'imageassociation' : 'snapingroupassociation';
    $writes = [];
    foreach (['unversioned' => '', 'v1' => 'api/v1/'] as $version => $base) {
        $writes["$version PATCH"] = static function (int $group, $what) use ($api, $base, $class) {
            return $api('PATCH', "$base$class/1", ['storagegroups' => [3, $group]], $what);
        };
        $writes["$version PUT"] = static function (int $group, $what) use ($api, $base, $class) {
            return $api('PUT', "$base$class/1", ['storagegroups' => [$group]], $what);
        };
        $writes["$version create"] = static function (int $group, $what) use ($api, $base, $class, $new) {
            return $api('POST', "$base$class", $new + ['storagegroups' => [3, $group]], $what);
        };
        $writes["$version bulk update"] = static function (int $group, $what) use ($api, $base, $class) {
            return $api('PUT', "$base$class/join", ['ids' => [1, 2], 'storagegroups' => [$group]], $what);
        };
        $writes["$version POST of an association"] = static function (int $group, $what) use ($api, $base, $class, $link) {
            return $api('POST', "$base$link", ["{$class}ID" => 1, 'storagegroupID' => $group], $what);
        };
        $writes["$version PUT of an association"] = static function (int $group, $what) use ($api, $base, $link) {
            return $api('PUT', "$base$link/513", ['storagegroupID' => $group], $what);
        };
    }
    $writes['v2 PATCH'] = static function (int $group, $what) use ($api, $c) {
        return $api('PATCH', "api/v2/{$c['v2']}/1", ['storageGroupIds' => [3, $group]], $what);
    };
    $writes['page: the tab of the item'] = static function (int $group, $what) use ($post, $class) {
        return $post($class, 1, "$class-storagegroup", ['confirmadd' => '1', 'additems' => [(string)$group]], $what);
    };
    $writes['page: a create'] = static function (int $group, $what) use ($post, $class) {
        return $post($class, 0, '', 'image' === $class
            ? ['image' => 'New', 'path' => 'New', 'storagegroup' => (string)$group, 'os' => '1', 'imagetype' => '1',
                'imagepartitiontype' => '1', 'imagemanage' => '5', 'compression' => '6']
            : ['snapin' => 'New', 'snapinfileexist' => 'new.ps1', 'storagegroup' => (string)$group], $what, 'addPost');
    };
    // An upload: the rig has no SSH, so a node that is asked fails.
    if ('snapin' === $class) {
        foreach (['unversioned' => '', 'v1' => 'api/v1/'] as $version => $base) {
            $upload = static function (int $group, $what) use ($api, $base) {
                $part = "--rig\r\nContent-Disposition: form-data; name=\"";
                return $api('POST', "{$base}snapin/createwithfile", "{$part}snapin\"\r\n\r\nNew\r\n{$part}storagegroup\"\r\n\r\n$group\r\n"
                    . "{$part}snapinfile\"; filename=\"new.ps1\"\r\nContent-Type: application/octet-stream\r\n\r\npayload\r\n--rig--\r\n",
                    $what, ['CONTENT_TYPE' => 'multipart/form-data; boundary=rig']);
            };
            $reset([]);
            $missing = $upload(99, $hidden[0]);
            $t->check("$version upload: a missing group is refused" . $say($missing), 400 === $missing[0] && $missing === $upload(99, ''));
            foreach ($hidden as $what) {
                $t->check("$version upload: hidden $what: the answer of a missing group", $missing === $upload(2, $what));
            }
        }
    }
    foreach ($writes as $name => $write) {
        $reset([1 => [3 => 1], 2 => [3 => 1]]);
        $isPage = 0 === strpos($name, 'page');
        $missing = $write(99, $hidden[0]);
        $plain = $write(99, '');
        $t->check("$class, $name: a missing group is refused" . $say([$missing, $plain]), $missing === $plain
            && (0 === strpos($name, 'v') ? 422 : 400) === $missing[0]
            && (!$isPage || 1 === preg_match('/This storage group was not found|A referenced object does not exist/', $missing[1])));
        foreach ($hidden as $what) {
            $got = $write(2, $what);
            $got[1] = str_replace('the id 2.', 'the id 99.', $got[1]);
            $t->check("$class, $name: hidden $what: the answer of a missing group" . $say([$got, $missing]), $got === $missing);
        }
        $t->check("$class, $name: nothing is written", ['1:3', '2:3'] === $links($class) && 2 === $count('SELECT COUNT(*) FROM ' . $c['v2']));
    }
    // ---- A second thing is wrong with the request. The answer is still the one
    // of a missing group.
    foreach (['unversioned' => '', 'v1' => 'api/v1/', 'v2' => 'api/v2/'] as $version => $base) {
        $path = $base . ('v2' === $version ? $c['v2'] : $class);
        $field = 'v2' === $version ? 'storageGroupIds' : 'storagegroups';
        $send = 'v2' === $version ? array_combine(array_map([\FOG\Router\V2Name::class, 'field'], array_keys($new)), $new) : $new;
        $wrong = [
            'a create with no name' => ['POST', $path, array_diff_key($send, ['name' => 1])],
            'a create with a name in use' => ['POST', $path, ['name' => 'one'] + $send],
            'an edit with a name in use' => ['PATCH', "$path/1", ['name' => 'two']]
        ];
        if ('image' === $class) {
            $wrong += [
                'a create with a bad path' => ['POST', $path, ['path' => '../x'] + $send],
                'an edit with a bad path' => ['PATCH', "$path/1", ['path' => '../x']],
                'an edit with the path of another image' => ['PATCH', "$path/1", ['path' => 'two']]
            ];
        }
        if ('v2' !== $version) {
            $wrong += [
                'a second bad list' => ['PATCH', "$path/1", ['hosts' => [9999]]],
                'a bulk update with a missing item' => ['PUT', "$path/join", ['ids' => [1, 9999]]],
                'an association of a missing item' => ['POST', "$base$link", ["{$class}ID" => 9999]],
                'an association that is there' => ['POST', "$base$link", ["{$class}ID" => 2]],
                'a change to an association that is there' => ['PUT', "$base$link/523", []]
            ];
        }
        foreach ($wrong as $name => list($method, $uri, $body)) {
            $key = false !== strpos($uri, $link) ? 'storagegroupID' : $field;
            $ask = static function (int $group, $what) use ($api, $reset, $method, $uri, $body, $key) {
                $reset([1 => [3 => 1], 2 => [2 => 0, 3 => 1]]);
                return $api($method, $uri, $body + [$key => 'storagegroupID' === $key ? $group : [$group]], $what);
            };
            $missing = $ask(99, $hidden[0]);
            $t->check("$class, $version, $name, and a missing group: refused" . $say($missing), in_array($missing[0], false !== strpos($name, 'a name in use') ? [409, 422] : [400, 422], true)
                && ('a second bad list' !== $name || (false !== strpos($missing[1], '"storagegroups"') && false !== strpos($missing[1], '"hosts"'))));
            foreach ($hidden as $what) {
                $got = $ask(2, $what);
                $got[1] = str_replace('the id 2.', 'the id 99.', $got[1]);
                $t->check("$class, $version, $name, and hidden $what: the answer of a missing group" . $say([$got, $missing]), $got === $missing);
            }
        }
    }

    // ---- A group that the item has already is no new place.
    foreach (['', 'api/v1/'] as $base) {
        foreach ([
            'an edit' => ['PATCH', "$base$class/2", ['storagegroups' => [2, 3]]],
            'a bulk update' => ['PUT', "$base$class/join", ['ids' => [2], 'storagegroups' => [2]]],
            'its association' => ['PUT', "$base$link/522", ['storagegroupID' => 2]]
        ] as $name => list($method, $uri, $body)) {
            $reset([1 => [3 => 1], 2 => [2 => 0, 3 => 1]]);
            $got = $api($method, $uri, $body, 'storagegroup:2');
            $t->check("$class, $base: $name that names its hidden group works" . $say($got), $got[0] < 300 && ['1:3', '2:2', '2:3'] === $links($class));
        }
    }

    // ---- A bulk update that names a hidden object and a hidden group: the
    // answer does not tell whether the object is in the group, or exists.
    foreach (['unversioned' => ['', 400], 'v1' => ['api/v1/', 422]] as $version => list($base, $refused)) {
        foreach ([$class => [1, 1, 2, 2], $link => [512, 513, 522, 523]] as $target => list($seenIn, $seenOut, $hiddenIn, $hiddenOut)) {
            foreach (['no visible one' => null, 'a visible one in the group' => true, 'a visible one in another group' => false] as $beside => $seen) {
                $answers = [];
                foreach (['in the group' => $hiddenIn, 'in another group' => $hiddenOut, 'missing' => 9999] as $which => $id) {
                    $items = [1 => $seen ? [2 => 1] : [3 => 1], 2 => 'in the group' === $which ? [2 => 1] : [3 => 1]];
                    $reset($items);
                    $before = $links($class);
                    $got = $api('PUT', "$base$target/join", ['ids' => array_merge(null === $seen ? [] : [$seen ? $seenIn : $seenOut], [$id])]
                        + ($target === $link ? ['storagegroupID' => 2] : ['storagegroups' => [2]]), "storagegroup:2:lists,$target:" . ('missing' === $which ? 0 : $id) . ':lists');
                    $answers[$which] = $got;
                    $t->check("$target, $version, a bulk update of $beside and a hidden one $which: nothing moves" . $say($got),
                        ($seen ? 202 : $refused) === $got[0] && $before === $links($class));
                }
                $t->check("$target, $version, a bulk update of $beside: one answer for hidden and missing" . $say($answers), 1 === count(array_unique($answers, SORT_REGULAR)));
            }
        }
    }

    // The user can see the group, so its hidden node has its own answer.
    $got = $writes['v1 PATCH'](2, 'storagenode:72');
    $t->check("$class: a visible group with a hidden node keeps its answer" . $say($got), 404 === $got[0] && false !== strpos($got[1], '"storage_pool.not_found"'));

    // ---- A user or a plugin that has nothing to do with groups; a node that
    // FOG does not use.
    foreach (['no plugin' => [HiddenGroupPlugin::NO_PLUGIN, '1'], 'a plugin for hosts' => ['host:2:lists', '1'],
        'a disabled hidden node' => ['storagenode:72', '0']] as $who => list($what, $enabled)) {
        foreach (['v1 PATCH', 'v1 create', 'v1 bulk update', 'v2 PATCH'] as $name) {
            $reset([1 => [3 => 1], 2 => [3 => 1]]);
            $pdo->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '$enabled' WHERE ngmID = 72");
            $got = $writes[$name](2, $what);
            $t->check("$class, $name: works with $who" . $say($got), $got[0] >= 200 && $got[0] < 300 && false !== strpos(json_encode($links($class)), ':2"'));
        }
    }

    // ---- All or nothing: item 1 was in group 2, item 2 was not.
    foreach (['', 'api/v1/'] as $base) {
        $reset([1 => [2 => 1, 3 => 0], 2 => [3 => 1]]);
        $body = ['ids' => [1, 2], 'storagegroups' => [2], 'description' => 'sent'];
        $got = $api('PUT', "$base$class/join", $body, 'storagenode:72');
        $desc = 'image' === $class ? 'imageDesc' : 'sDesc';
        $t->check("$class, $base: the refused second item takes back the first" . $say([$got, $links($class)]), 404 === $got[0]
            && ['1:2', '1:3', '2:3'] === $links($class) && 0 === $count("SELECT COUNT(*) FROM {$c['v2']} WHERE $desc = 'sent'"));
        $got = $api('PUT', "$base$class/join", ['ids' => [1]] + $body, 'storagenode:72');
        $t->check("$class, $base: the first item alone works" . $say($got), $got[0] < 300 && 1 === $count("SELECT COUNT(*) FROM {$c['v2']} WHERE $desc = 'sent'"));
    }

    // ---- A v2 PUT writes twice when another user changes the item between.
    foreach (['storagenode:72', 'storagegroup:2', ''] as $what) {
        $reset([1 => [2 => 0, 3 => 1]]);
        $read = (array)json_decode($api('GET', "api/v2/{$c['v2']}/1", null, $what)[1], true);
        unset($read['etag']);
        $table = $c['table'];
        $got = $api('PUT', "api/v2/{$c['v2']}/1", ['description' => 'sent'] + $read, $what, [
            'SNAP_RACE_MATCH' => "/^\\s*UPDATE `{$c['v2']}`/",
            'SNAP_RACE_SQL' => "DELETE FROM `$table` WHERE {$c['link']}StorageGroupID = 2"
        ]);
        $t->check("$class: a v2 PUT does not refuse after its first write, hidden: $what" . $say([$got, $links($class)]), 200 === $got[0]
            && ('' === $what ? ['1:2', '1:3'] : ['1:3']) === $links($class));
    }

    // ---- Recently Deleted.
    $trash = static function (array $groups) use ($reset, $api, $class, $pdo): int {
        $reset([1 => $groups]);
        $api('DELETE', "$class/1", null, '');
        return (int)$pdo->query("SELECT doID FROM deletedObjects WHERE doType = '$class'")->fetchColumn();
    };
    $restore = static function (int $id, string $what): array {
        HiddenGroupPlugin::set($what);
        try {
            RecycleBin::changeObject($id, true);
            return [200, ''];
        } catch (\Exception $e) {
            return [$e->getCode(), $e->getMessage()];
        }
    };
    $id = $trash([2 => 1]);
    $got = $restore($id, 'storagenode:72');
    $t->check("$class: a restore to its own group works with a hidden node" . $say($got), $id > 0 && 200 === $got[0] && ['1:2'] === $links($class));
    foreach (['storagegroup:1', 'storagenode:71'] as $what) {
        $id = $trash([3 => 1]);
        $pdo->exec('UPDATE nfsGroupMembers SET ngmGroupID = 2 WHERE ngmID = 73');
        $pdo->exec('DELETE FROM nfsGroups WHERE ngID = 3');
        $got = $restore($id, $what);
        $t->check("$class: its group is gone, and a hidden $what: refused" . $say($got), 409 === $got[0]
            && 0 === preg_match('/store7|first|\b71\b/', $got[1]) && 0 === $count("SELECT COUNT(*) FROM {$c['v2']} WHERE " . ('image' === $class ? 'imageID' : 'sID') . ' = 1')
            && 1 === $count("SELECT COUNT(*) FROM deletedObjects WHERE doID = $id"));
        $got = $restore($id, 'storagenode:72');
        $t->check("$class: its group is gone, and the default one is visible" . $say($got), 200 === $got[0]);
        $reset([]);
        $id = $trash([]);
        $got = $restore($id, $what);
        $t->check("$class: an item with no group comes back to none, hidden $what" . $say($got), 200 === $got[0]);
    }
    // Its own group is the hidden one, and so is the default one.
    $id = $trash([1 => 1]);
    $got = $restore($id, 'storagegroup:1');
    $t->check("$class: its hidden group is skipped, and it is the default one: refused" . $say($got), 409 === $got[0]);
}

// ---- The delete of storage groups.
$groups = static function () use ($pdo): string {
    return implode(',', $pdo->query('SELECT ngID FROM nfsGroups ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN));
};
$deletes = [
    'unversioned' => static function (array $ids, $what) use ($api) {
        return $api('DELETE', 'storagegroup/' . $ids[0], null, $what);
    },
    'v1' => static function (array $ids, $what) use ($api) {
        return $api('DELETE', 'api/v1/storagegroup/' . $ids[0], null, $what);
    },
    'v2' => static function (array $ids, $what) use ($api) {
        return $api('DELETE', 'api/v2/storage-groups/' . $ids[0], null, $what);
    },
    'page' => static function (array $ids, $what) use ($api) {
        return $api('POST', 'management/index.php', '', $what, ['GROUP_DELETE' => implode(',', $ids)]);
    }
];
foreach ($deletes as $name => $delete) {
    foreach (['Images' => 'snapinGroupAssoc', 'Snapins' => 'imageGroupAssoc'] as $kind => $other) {
        foreach (['storagegroup:1', 'storagenode:71', 'storagegroup:1:lists'] as $what) {
            $reset([1 => [3 => 1], 2 => [2 => 1]]);
            // Only one of the two classes moves.
            $pdo->exec("DELETE FROM `$other`");
            $got = $delete([3], $what);
            $t->check("$name: delete of the last group of $kind, hidden $what: refused" . $say($got), 409 === $got[0]
                && false !== strpos($got[1], "$kind would lose their last storage group.") && false !== strpos($got[1], 'ask an administrator') && 0 === preg_match('/store7|\b71\b/', $got[1])
                && '1,2,3' === $groups() && 2 === count(array_merge($links('image'), $links('snapin'))));
        }
    }
    foreach ([
        'nothing uses it' => [[2 => [2 => 1]], 'storagegroup:1'],
        'the items have another group' => [[1 => [2 => 0, 3 => 1]], 'storagegroup:1'],
        'the default group is visible' => [[1 => [3 => 1]], 'storagenode:72'],
        'there is no plugin' => [[1 => [3 => 1]], '']
    ] as $why => list($items, $what)) {
        $reset($items);
        $got = $delete([3], $what);
        $t->check("$name: a delete works when $why" . $say($got), $got[0] < 300 && '1,2' === $groups());
    }
    // Group 2 is the next default one for an item that is in no group.
    $reset([]);
    $got = $delete([1], 'storagenode:72');
    $t->check("$name: the default group goes, and the next one is hidden: refused" . $say($got), 409 === $got[0] && '1,2,3' === $groups());
}
$reset([1 => [2 => 1, 3 => 0]]);
$got = $deletes['page']([2, 3], 'storagegroup:1');
$t->check('page: a bulk delete of every group of an item is refused' . $say($got), 409 === $got[0] && '1,2,3' === $groups() && ['1:2', '1:3'] === $links('image'));

// ---- With no plugin the check asks nothing.
$reset([1 => [3 => 1]]);
$manager = FogTestHarness::getStatic('FOGBase', 'HookManager');
$data = $manager->data;
unset($manager->data['OBJECT_SCOPE_CHECK'], $manager->data['API_SCOPE_WHERE']);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => HiddenGroupPlugin::PERMS]);
$asked = static function (callable $call): int {
    $status = static function (): int {
        return (int)FogTestHarness::getStatic('FOGBase', 'DB')->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch()->get('Value');
    };
    $status();
    $before = $status();
    $call();
    return $status() - $before - 1;
};
$t->check('the count sees a query', 0 < $asked(static function () {
    StoragePools::groupsAndMaster(1);
}));
// A log line in the count asks for the storage epoch, which this database does
// not have. FOG reads it again each 60 seconds, so hold that pause (#4529).
FogTestHarness::setStatic('FOGBase', '_nextRead', ['storageEpoch' => PHP_INT_MAX]);
$spent = $asked(static function () {
    foreach (['image', 'snapin'] as $class) {
        StoragePools::assertPlacesSeen(StoragePools::places([1], $class));
        StoragePools::assertItemSeen(1, $class);
        StoragePools::assertRestoredPlace($class, 1, ['tables' => ['imageGroupAssoc' => [[]], 'snapinGroupAssoc' => [[]]]]);
        StoragePools::writePlaces([1], static function () {
        }, $class);
    }
    StoragePools::assertGroupsSeen([1, 2]);
    StoragePools::assertGroupsDeletable([3]);
});
$t->check("a restricted user with no plugin costs no query, got $spent", 0 === $spent);
$manager->data = $data;

$t->finish();
