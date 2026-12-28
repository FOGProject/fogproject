<?php
/**
 * No write puts an image in a storage group that the user cannot see (#4165).
 *
 * A plugin can hide a storage group, or its master node, from a user. Checks,
 * on the pages, the unversioned routes, v1 and v2, that:
 *  - a write that adds an image to such a group, or makes it the primary one,
 *    is refused, changes nothing and does not name the node;
 *  - a write that does not change the groups works, also with a hidden group;
 *  - the user can remove an image from a group;
 *  - a create and an import check every group;
 *  - a restore names the node of the archive only to a user who can see it;
 *  - with no such plugin every write works.
 *
 * The plugin here answers OBJECT_SCOPE_CHECK only. The page methods run in this
 * process, and the requests of the API in php-cgi children, on one database.
 *
 * Needs FOG_TEST_DSN and php-cgi. The scratch database is per run: wsafeSetup()
 * names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-hidden-group-edit-db.test.php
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
    echo "SKIP image hidden group edit: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

use FOG\Items\Image;
use FOG\Pages\ImageManagement;
use FOG\Pages\StorageGroupManagement;
use FOG\Router\Route;

/** The plugin that hides one record: `class:id`, or `class:id:lists` when it filters lists too. */
class HiddenGroupPlugin
{
    const PERMS = ['image.*', 'storagegroup.*', 'storagenode.*'];
    /** Storage group 1 or its master node. */
    const FIRST = ['storagenode:71', 'storagegroup:1', 'storagenode:71:lists', 'storagegroup:1:lists'];
    /** Storage group 2 or its master node. */
    const SECOND = ['storagenode:72', 'storagegroup:2', 'storagenode:72:lists', 'storagegroup:2:lists'];
    /** @var string */
    public static $what = '';

    public static function set(string $what): void
    {
        self::$what = $what;
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => '' === $what ? ['*'] : self::PERMS]);
    }

    public static function register(): void
    {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
            if (0 === strpos(self::$what . ':', $arguments['node'] . ':' . $arguments['id'] . ':')) {
                $arguments['allowed'] = false;
            }
        });
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register('API_SCOPE_WHERE', static function ($arguments) {
            list($class, $id, $lists) = explode(':', self::$what . '::');
            if ('lists' === $lists && $class === $arguments['classname']) {
                $arguments['where'] = $arguments['idExpr'] . ' <> ' . (int)$id;
            }
        });
    }
}

/** A read of a storage group asks whether its nodes answer: no. */
class HiddenGroupOffline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [false];
    }
}

/** The child of a request calls this before the route runs. */
function apiRouteRigHook($db)
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new HiddenGroupOffline());
    if ('' !== (string)getenv('GROUP_HIDE')) {
        HiddenGroupPlugin::$what = (string)getenv('GROUP_HIDE');
        HiddenGroupPlugin::register();
    }
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the image storage group requests did not run');
    $t->skip('image hidden group edit: no php-cgi binary');
}
FogTestHarness::boot('image-hidden-group-edit-db');
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$own = efdConnect($db);
$own->exec("SET SESSION sql_mode = ''");
efdBind($own, $db);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new HiddenGroupOffline());
HiddenGroupPlugin::register();

$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) VALUES (1, 'Everything', 'all')");
// Group 1 is the default one: an image in no group uses it. The node of a
// group has another number, so an answer that names it is found.
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'first'), (2, 'second'), (3, 'third')");
foreach ([71 => 1, 72 => 2, 73 => 3] as $id => $group) {
    $pdo->exec('INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath,'
        . " ngmFTPPath, ngmUser, ngmPass, ngmMaxClients) VALUES ($id, 'store$id', $group, '1', '1', '192.0.2.$id', '/images', '/images', 'fog', 'x', 10)");
}
/**
 * One image, in these groups: id => primary. Its archive is on node 73.
 */
$reset = static function (array $groups) use ($pdo): void {
    HiddenGroupPlugin::set('');
    foreach (['imageGroupAssoc', 'imageRestore', 'imageArchive', 'images', 'history', 'auditChange', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageOSID, imageTypeID, imagePartitionTypeID, imageEnabled)
        VALUES (1, 'Win11', 'Win11', 1, 1, 1, 1)");
    foreach ($groups as $group => $primary) {
        $pdo->exec("INSERT INTO imageGroupAssoc (igaID, igaImageID, igaStorageGroupID, igaPrimary) VALUES (50$group, 1, $group, $primary)");
    }
    $pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaBytes, iaCreated)
        VALUES (1, 1, 73, 'archived', 10, '2026-12-14 08:00:00')");
};
/** Every link as image:group:primary, without the image that a restore made. */
$links = static function () use ($pdo): array {
    return $pdo->query('SELECT CONCAT_WS(":", igaImageID, igaStorageGroupID, IF(igaPrimary = 1, 1, 0)) FROM imageGroupAssoc ORDER BY 1')
        ->fetchAll(\PDO::FETCH_COLUMN);
};
/** The groups only: a read sets the primary flag when no group has it. */
$groupsOf = static function (array $links): array {
    return array_map(static function ($link) {
        return substr($link, 0, -2);
    }, $links);
};
$images = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM images')->fetchColumn();
};

// ---- The writes. Each answers [status, body as text].
$api = static function (string $method, string $path, ?array $body, string $what) use ($db): array {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : (string)json_encode($body),
        ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER]
        + ('' === $what ? [] : ['GROUP_HIDE' => $what, 'SNAP_PERMS' => implode(',', HiddenGroupPlugin::PERMS)]),
        false
    );
    return [$r['status'], $r['body']];
};
$imagePage = static function () {
    return new class extends ImageManagement {
        use EfdPageStub;
    };
};
$groupPage = static function () {
    return new class extends StorageGroupManagement {
        use EfdPageStub;
    };
};
/** Posts one tab of an edit page, or a method of the image page. */
$post = static function (string $node, int $id, string $tab, array $fields, string $what, string $method = 'editPost') use ($imagePage, $groupPage): array {
    HiddenGroupPlugin::set($what);
    efdRequest($node, $tab, $fields);
    $GLOBALS['filter_input_array_fixture'] = $fields;
    $GLOBALS['id'] = $id;
    $page = 'image' === $node ? $imagePage() : $groupPage();
    try {
        $page->$method();
    } catch (EfdSent $e) {
        return [$e->status, (string)json_encode($e->body)];
    }
    return [0, ''];
};
$legacy = ['unversioned' => 'image', 'v1' => 'api/v1/image'];
/** The whole object as this user reads it on v2, with changes. */
$whole = static function (array $change, string $what) use ($api): array {
    $read = (array)json_decode($api('GET', 'api/v2/images/1', null, $what)[1], true);
    unset($read['etag']);
    return $change + $read;
};

// name => [groups before, the write, the refusal: status and field or code]
$adds = [];
foreach (['PATCH', 'PUT'] as $method) {
    foreach ($legacy as $version => $path) {
        $adds["$version $method, a group more"] = [[3 => 1], static function ($what) use ($api, $method, $path) {
            return $api($method, "$path/1", ['storagegroups' => [3, 2]], $what);
        }, [404, 'storage_pool.not_found']];
        $adds["$version $method, another group"] = [[3 => 1], static function ($what) use ($api, $method, $path) {
            return $api($method, "$path/1", ['storagegroups' => [2]], $what);
        }, [404, 'storage_pool.not_found']];
        $adds["$version $method of an association, primary"] = [[2 => 0, 3 => 1], static function ($what) use ($api, $method, $path) {
            return $api($method, "{$path}association/502", ['primary' => 1], $what);
        }, [404, 'storage_pool.not_found']];
        $adds["$version $method of an association, another group"] = [[3 => 1], static function ($what) use ($api, $method, $path) {
            return $api($method, "{$path}association/503", ['storagegroupID' => 2], $what);
        }, [404, 'storage_pool.not_found']];
    }
    foreach (['a group more' => [3, 2], 'another group' => [2]] as $name => $groups) {
        $adds["v2 $method, $name"] = [[3 => 1], static function ($what) use ($api, $method, $groups, $whole) {
            $body = ['storageGroupIds' => $groups];
            return $api($method, 'api/v2/images/1', 'PUT' === $method ? $whole($body, $what) : $body, $what);
        }, [422, 'storageGroupIds']];
    }
}
foreach ($legacy as $version => $path) {
    $adds["$version POST of an association"] = [[3 => 1], static function ($what) use ($api, $path) {
        return $api('POST', "{$path}association", ['imageID' => 1, 'storagegroupID' => 2], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version bulk update"] = [[3 => 1], static function ($what) use ($api, $path) {
        return $api('PUT', "$path/join", ['ids' => [1], 'storagegroups' => [2]], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version bulk update of an association, primary"] = [[2 => 0, 3 => 1], static function ($what) use ($api, $path) {
        return $api('PUT', "{$path}association/join", ['ids' => [502], 'primary' => 1], $what);
    }, [404, 'storage_pool.not_found']];
    $adds["$version restore as a new image"] = [[2 => 0, 3 => 1], static function ($what) use ($api, $path) {
        return $api('POST', "$path/1/generations/1/restore", null, $what);
    }, [404, 'storage_pool.not_found']];
}
$adds['v2 PATCH of an association, primary'] = [[2 => 0, 3 => 1], static function ($what) use ($api) {
    return $api('PATCH', 'api/v2/image-associations/502', ['primary' => true], $what);
}, [422, 'primary']];
$adds['v2 PUT of an association, primary'] = [[2 => 0, 3 => 1], static function ($what) use ($api) {
    return $api('PUT', 'api/v2/image-associations/502', ['primary' => true], $what);
}, [422, 'primary']];
$adds['v2 restore as a new image'] = [[2 => 0, 3 => 1], static function ($what) use ($api) {
    return $api('POST', 'api/v2/image-restores', ['sourceImageId' => 1, 'generation' => 1], $what);
}, [422, 'sourceImageId']];
$adds['page: image, Storage Groups, add'] = [[3 => 1], static function ($what) use ($post) {
    return $post('image', 1, 'image-storagegroup', ['confirmadd' => '1', 'additems' => ['2']], $what);
}, [400, '']];
$adds['page: image, Storage Groups, primary'] = [[2 => 0, 3 => 1], static function ($what) use ($post) {
    return $post('image', 1, 'image-storagegroup', ['confirmprimary' => '1', 'primary' => '2'], $what);
}, [400, '']];
$adds['page: storage group, Images, add'] = [[3 => 1], static function ($what) use ($post) {
    return $post('storagegroup', 2, 'storagegroup-image', ['confirmadd' => '1', 'additems' => ['1']], $what);
}, [400, '']];
$adds['page: storage group, Images, add and make primary'] = [[3 => 1], static function ($what) use ($post) {
    return $post('storagegroup', 2, 'storagegroup-image', ['confirmaddprimary' => '1', 'additems' => ['1']], $what);
}, [400, '']];
$adds['page: storage group, Images, make primary'] = [[2 => 0, 3 => 1], static function ($what) use ($post) {
    return $post('storagegroup', 2, 'storagegroup-image', ['confirmaddprimary' => '1', 'additems' => ['1']], $what);
}, [400, '']];
$adds['page: restore as a new image'] = [[2 => 0, 3 => 1], static function ($what) use ($post) {
    return $post('image', 1, '', ['imageid' => '1', 'generation' => '1'], $what, 'restoregenerationPost');
}, [404, '']];
// The flag is only cleared: group 2 is the lowest one, so it takes over.
foreach ($legacy as $version => $path) {
    $adds["$version PATCH of an association, no longer primary"] = [[2 => 0, 3 => 1], static function ($what) use ($api, $path) {
        return $api('PATCH', "{$path}association/503", ['primary' => 0], $what);
    }, [404, 'storage_pool.not_found']];
}
$adds['v2 PATCH of an association, no longer primary'] = [[2 => 0, 3 => 1], static function ($what) use ($api) {
    return $api('PATCH', 'api/v2/image-associations/503', ['primary' => false], $what);
}, [422, 'primary']];
$adds['page: image, Storage Groups, no primary'] = [[2 => 0, 3 => 1], static function ($what) use ($post) {
    return $post('image', 1, 'image-storagegroup', ['confirmprimary' => '1', 'primary' => ''], $what);
}, [400, '']];
$adds['page: storage group, Images, no longer primary'] = [[2 => 0, 3 => 1], static function ($what) use ($post) {
    return $post('storagegroup', 3, 'storagegroup-image', ['confirmdelprimary' => '1', 'remitems' => ['1']], $what);
}, [400, '']];

$say = static function (array $got): string {
    return ', got ' . substr((string)json_encode($got), 0, 420);
};
foreach ($adds as $name => list($before, $write, list($status, $mark))) {
    $reset($before);
    $was = $links();
    foreach (HiddenGroupPlugin::SECOND as $what) {
        $isGroup = 0 === strpos($what, 'storagegroup');
        $text = $isGroup ? 'This storage group was not found.' : 'This storage node was not found.';
        $reset($before);
        $got = $write($what);
        $t->check("$name: refused with a hidden $what" . $say($got), $status === $got[0]);
        $t->check("$name: hidden $what: the answer has its code or field" . $say($got), '' === $mark || false !== strpos($got[1], '"' . $mark . '"'));
        // v2 says of a hidden group that there is no object with that ID.
        $t->check("$name: hidden $what: the text says what is not found" . $say($got), false !== strpos($got[1], $text)
            || (422 === $status && $isGroup && false !== strpos($got[1], 'There is no object with the id 2.')));
        $t->check("$name: hidden $what: the answer does not name the node" . $say($got), 0 === preg_match('/store7|\b72\b/', $got[1]));
        $t->check("$name: hidden $what: nothing is written" . $say($links()), $was === $links() && 1 === $images());
    }
    foreach (array_merge([''], HiddenGroupPlugin::FIRST) as $what) {
        $reset($before);
        $got = $write($what);
        $t->check("$name: works, hidden: " . ($what ?: 'nothing') . $say($got), $got[0] >= 200 && $got[0] < 300 && ($was !== $links() || $images() > 1));
    }
}

// ---- The groups do not change: each write works with a hidden one there.
$edits = [];
foreach ($legacy as $version => $path) {
    foreach (['PATCH', 'PUT'] as $method) {
        $edits["$version $method that names the groups"] = static function ($what) use ($api, $method, $path) {
            return $api($method, "$path/1", ['storagegroups' => [2, 3], 'description' => 'sent'], $what);
        };
        $edits["$version $method without the groups"] = static function ($what) use ($api, $method, $path) {
            return $api($method, "$path/1", ['description' => 'sent'], $what);
        };
    }
}
// v2 leaves out a group that a plugin hides in lists, so the user names the rest.
$edits['v2 PATCH that names the groups'] = static function ($what) use ($api, $whole) {
    $groups = array_reverse($whole([], $what)['storageGroupIds']);
    return $api('PATCH', 'api/v2/images/1', ['storageGroupIds' => $groups, 'description' => 'sent'], $what);
};
$edits['v2 PATCH without the groups'] = static function ($what) use ($api) {
    return $api('PATCH', 'api/v2/images/1', ['description' => 'sent'], $what);
};
$edits['v2 PUT of what was read'] = static function ($what) use ($api, $whole) {
    return $api('PUT', 'api/v2/images/1', $whole(['description' => 'sent'], $what), $what);
};
foreach ($edits as $name => $write) {
    foreach ([[2 => 0, 3 => 1], [2 => 1, 3 => 0], [2 => 0, 3 => 0]] as $before) {
        foreach (HiddenGroupPlugin::SECOND as $what) {
            $reset($before);
            $was = $links();
            $got = $write($what);
            $t->check(
                "$name: works with a hidden $what in " . json_encode($before) . $say($got),
                200 === $got[0] && $groupsOf($was) === $groupsOf($links()) && 'sent' === $pdo->query('SELECT imageDesc FROM images')->fetchColumn()
            );
        }
    }
}
foreach ($legacy as $version => $path) {
    foreach (HiddenGroupPlugin::SECOND as $what) {
        $reset([2 => 1, 3 => 0]);
        $got = $api('PUT', "{$path}association/502", ['imageID' => 1, 'storagegroupID' => 2, 'primary' => 1], $what);
        $t->check("$version: an association sent back as it is works, hidden $what" . $say($got), 200 === $got[0] && ['1:2:1', '1:3:0'] === $links());
    }
}
// A visible group beside a hidden one can be added, and made the primary one.
$reset([2 => 1, 3 => 0]);
$got = $post('image', 1, 'image-storagegroup', ['confirmprimary' => '1', 'primary' => '3'], 'storagenode:72');
$t->check('page: a visible group takes the place of a hidden primary one' . $say($got), 202 === $got[0] && ['1:2:0', '1:3:1'] === $links());
$reset([2 => 1]);
$got = $api('PATCH', 'api/v2/images/1', ['storageGroupIds' => [2, 3]], 'storagenode:72');
$t->check('v2: a visible group is added beside a hidden one' . $say($got), 200 === $got[0] && 2 === count($links()));

// ---- A group that the user sees is removed. The hidden one had the image
// already, so it becomes the primary one.
$removes = [
    'unversioned' => static function ($what) use ($api) {
        return $api('PATCH', 'image/1', ['storagegroups' => [2]], $what);
    },
    'v1' => static function ($what) use ($api) {
        return $api('PATCH', 'api/v1/image/1', ['storagegroups' => [2]], $what);
    },
    'v2' => static function ($what) use ($api, $whole) {
        $groups = array_values(array_diff($whole([], $what)['storageGroupIds'], [3]));
        return $api('PATCH', 'api/v2/images/1', ['storageGroupIds' => $groups], $what);
    },
    'page: image' => static function ($what) use ($post) {
        return $post('image', 1, 'image-storagegroup', ['confirmdel' => '1', 'remitems' => ['3']], $what);
    },
    'page: storage group' => static function ($what) use ($post) {
        return $post('storagegroup', 3, 'storagegroup-image', ['confirmdel' => '1', 'remitems' => ['1']], $what);
    }
];
foreach ($removes as $name => $write) {
    foreach (HiddenGroupPlugin::SECOND as $what) {
        $reset([2 => 0, 3 => 1]);
        $got = $write($what);
        $left = $links();
        $t->check("$name: a visible group is removed, hidden $what" . $say([$got, $left]), $got[0] < 300 && 1 === count($left) && 0 === strpos($left[0], '1:2:'));
        $t->check("$name: ...and the group that is left is the primary one", 2 === (int)(new Image(1))->getPrimaryStorageGroup()->get('id'));
    }
}

// ---- The last group is removed. The image then uses group 1, as a create that
// names no group does, so a hidden group 1 refuses it too.
$empties = [
    'unversioned' => [static function ($what) use ($api) {
        return $api('PATCH', 'image/1', ['storagegroups' => []], $what);
    }, 404],
    'v2' => [static function ($what) use ($api) {
        return $api('PATCH', 'api/v2/images/1', ['storageGroupIds' => []], $what);
    }, 422],
    'page: image' => [static function ($what) use ($post) {
        return $post('image', 1, 'image-storagegroup', ['confirmdel' => '1', 'remitems' => ['3']], $what);
    }, 400]
];
foreach ($empties as $name => list($write, $status)) {
    foreach (HiddenGroupPlugin::FIRST as $what) {
        $reset([3 => 1]);
        $got = $write($what);
        $t->check("$name: no group left, and a hidden $what: refused" . $say($got), $status === $got[0] && ['1:3:1'] === $links());
    }
    $reset([3 => 1]);
    $got = $write('storagenode:72');
    // The answer reads the primary group, which can write the row of group 1.
    $t->check("$name: no group left, and the default one is visible" . $say([$got, $links()]), $got[0] < 300 && [] === array_diff($links(), ['1:1:1']));
}
foreach ($legacy as $version => $path) {
    $delete = static function ($what) use ($api, $path) {
        return $api('DELETE', "{$path}association/503", null, $what);
    };
    foreach (HiddenGroupPlugin::FIRST as $what) {
        $reset([3 => 1]);
        $got = $delete($what);
        $t->check("$version: DELETE of the last association, hidden $what: refused" . $say($got), 404 === $got[0]
            && false !== strpos($got[1], '"storage_pool.not_found"') && 0 === preg_match('/store7|\b71\b/', $got[1]) && ['1:3:1'] === $links());
    }
    foreach (['', 'storagenode:72'] as $what) {
        $reset([3 => 1]);
        $got = $delete($what);
        $t->check("$version: DELETE of the last association works, hidden: $what" . $say($got), $got[0] < 300 && [] === $links());
    }
    // The image was in the hidden group already.
    foreach (HiddenGroupPlugin::SECOND as $what) {
        $reset([2 => 0, 3 => 1]);
        $got = $delete($what);
        $t->check("$version: DELETE of an association beside a hidden $what works" . $say([$got, $links()]), $got[0] < 300 && ['1:2'] === $groupsOf($links()));
    }
}

// ---- A create checks every group that it names, not only the primary one.
$new = ['name' => 'New', 'path' => 'New', 'osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'storagegroups' => [1, 2]];
foreach ($legacy + ['v2' => 'api/v2/images'] as $version => $path) {
    $body = 'v2' === $version
        ? ['name' => 'New', 'path' => 'New', 'osId' => 1, 'imageTypeId' => 1, 'imagePartitionTypeId' => 1, 'storageGroupIds' => [1, 2]]
        : $new;
    foreach (array_merge(HiddenGroupPlugin::FIRST, HiddenGroupPlugin::SECOND) as $what) {
        $reset([3 => 1]);
        $got = $api('POST', $path, $body, $what);
        $t->check("$version: a create in groups 1 and 2, hidden $what: refused" . $say($got), ('v2' === $version ? 422 : 404) === $got[0]
            && 0 === preg_match('/store7|\b7[12]\b/', $got[1]) && ['1:3:1'] === $links() && 1 === $images());
    }
    foreach (['', 'storagenode:73', 'storagegroup:3'] as $what) {
        $reset([3 => 1]);
        $got = $api('POST', $path, $body, $what);
        $t->check("$version: a create in groups 1 and 2 works, hidden: $what" . $say($got), $got[0] >= 200 && $got[0] < 300 && 2 === $images() && 3 === count($links()));
    }
}

// ---- An import. A hidden group is an unknown name there, so the image goes
// to the default group.
$import = static function (string $cell, string $what): string {
    HiddenGroupPlugin::set($what);
    list(, $body) = Route::importExportPage('image', 'import')->importText(
        "name,path,osID,imageTypeID,imagePartitionTypeID,associations\nNew,New,1,1,1,$cell\n",
        false
    );
    return (string)json_encode($body);
};
foreach ([
    'a named group' => ['storagegroups:second', ['storagenode:72', 'storagenode:72:lists'], 'not found', ['2:1']],
    'a second named group' => ['storagegroups:third|second', ['storagenode:72', 'storagenode:72:lists'], 'not found', ['2:0', '3:1']],
    'the default group' => ['', ['storagenode:71', 'storagenode:71:lists', 'storagegroup:1'], 'not found', ['1:1']],
    'the default group, for a hidden name' => ['storagegroups:first', ['storagenode:71', 'storagegroup:1'], 'not found', ['1:1']]
] as $name => list($cell, $hidden, $text, $groups)) {
    $made = static function () use ($pdo): array {
        return $pdo->query('SELECT CONCAT_WS(":", igaStorageGroupID, IF(igaPrimary = 1, 1, 0)) FROM imageGroupAssoc WHERE igaImageID <> 1 ORDER BY 1')
            ->fetchAll(\PDO::FETCH_COLUMN);
    };
    foreach ($hidden as $what) {
        $reset([3 => 1]);
        $got = $import($cell, $what);
        $t->check("import, $name, hidden $what: the row fails" . $say([$got]), false !== strpos($got, $text)
            && false !== strpos($got, 'Failed: 1.') && false === strpos($got, 'store7') && [] === $made() && 1 === $images());
    }
    $reset([3 => 1]);
    $got = $import($cell, '');
    $t->check("import, $name, works" . $say([$got, $made()]), 2 === $images() && $groups === $made());
}

// ---- The refusal of a restore names the node of the archive only to a user
// who can see it.
foreach ([
    'unversioned' => static function ($what) use ($api) {
        return $api('POST', 'image/1/generations/1/restore', null, $what);
    },
    'v1' => static function ($what) use ($api) {
        return $api('POST', 'api/v1/image/1/generations/1/restore', null, $what);
    },
    'v2' => static function ($what) use ($api) {
        return $api('POST', 'api/v2/image-restores', ['sourceImageId' => 1, 'generation' => 1], $what);
    },
    'page' => static function ($what) use ($post) {
        return $post('image', 1, '', ['imageid' => '1', 'generation' => '1'], $what, 'restoregenerationPost');
    }
] as $name => $write) {
    foreach (['' => true, 'storagenode:71' => true, 'storagenode:73' => false, 'storagenode:73:lists' => false] as $what => $isNamed) {
        $reset([2 => 1]);
        $got = $write((string)$what);
        $t->check("$name: a restore from a node outside the groups, hidden: $what" . $say($got), 409 === $got[0]
            && false !== strpos($got[1], 'The archive is ') && $isNamed === (false !== strpos($got[1], 'store73')) && 1 === $images());
    }
}

$t->finish();
