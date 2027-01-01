<?php
/**
 * Image post-download script assignments (#4608) on a real scratch database.
 *
 * It checks:
 *
 *  - a storage group that moves to another group's copy leaves stale rows: an
 *    editor still sees them and can remove them, cannot add or keep enabled
 *    ones, and a task is refused while one is enabled;
 *  - the edit needs postdownload.edit, image.edit, all sites and the storage
 *    group in scope;
 *  - a storage group that gains an image asks for the same permissions;
 *  - the delete protection names only the images in the caller's scope;
 *  - Recently Deleted keeps the assignments, and a restore brings them back;
 *  - the API answers each refusal with its catalog problem code.
 *
 * Usage: php tests/image-post-download-scripts-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Items\StorageGroup;
use FOG\Items\Task;
use FOG\Items\User;
use FOG\Base\FOGCore;
use FOG\Exception\DeployRefused;
use FOG\Util\FosScriptStore;
use FOG\Util\ImagePostDownloadScripts as Scripts;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Storage group 3, or a new one with ID 0. Typed as object: the StorageGroup
 * stubs of other tests hide the real class from PHPStan.
 */
function imageScriptsSpareGroup(int $id = 3): object
{
    return new StorageGroup($id);
}

if ('1' === getenv('SNAP_CHILD')) {
    // The script store of the parent.
    define('FOG_BASE_DIR', (string)getenv('SCRIPT_BASE'));
    apiRouteChild();
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image post-download scripts: FOG_TEST_DSN not set\n";
    exit(0);
}

FogTestHarness::boot('image-post-download-scripts');
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$base = sys_get_temp_dir() . '/fog-image-scripts-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($base . '/fos-scripts', 0700, true)) {
    exit(1);
}
$creator = getmypid();
register_shutdown_function(static function () use ($base, $creator) {
    if (getmypid() === $creator) {
        exec('rm -rf ' . escapeshellarg($base));
    }
});
FosScriptStore::useRoot($base . '/fos-scripts');
foreach ([1, 2, 3] as $group) {
    FosScriptStore::ensureGroup($group);
    foreach (['a.sh', 'b.sh'] as $name) {
        file_put_contents($base . '/fos-scripts/' . $group . '/postdownload/' . $name, "true\n");
    }
}

foreach (
    [
        "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'main'), (2, 'branch'), (3, 'spare')",
        "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n')",
        "INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`,"
            . " `imagePartitionTypeValue`) VALUES (1, 'Everything', 'all')",
        "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`)"
            . " VALUES (1, 'win-a', 'wina', 1, 1, 1), (2, 'win-b', 'winb', 1, 1, 1)",
        'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 2, 1), (2, 1, 1)',
        "INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`) VALUES (7, 'post', 'postdownloadscripts')",
        "INSERT INTO `imagePostDownloadScripts` VALUES (1, 2, 'a.sh', 1, 1), (2, 1, 'a.sh', 1, 1)",
        // The keys that end a reference with its owner, as the reconciler
        // installs them.
        'ALTER TABLE `imagePostDownloadScripts` ADD FOREIGN KEY (`imageID`)'
            . ' REFERENCES `images` (`imageID`) ON DELETE CASCADE',
        'ALTER TABLE `deletedImagePostDownloadScriptRefs` ADD FOREIGN KEY (`deletedObjectID`)'
            . ' REFERENCES `deletedObjects` (`doID`) ON DELETE CASCADE',
    ] as $sql
) {
    $pdo->exec($sql);
}

apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));

$as = static function (array $grants) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
};
// The exception a call throws, or null.
$thrown = static function (callable $work) {
    try {
        $work();
    } catch (\Exception $e) {
        return $e;
    }
    return null;
};
$rows = static function ($image) use ($pdo) {
    return $pdo->query(
        'SELECT CONCAT(`ownerGroupID`, \':\', `scriptName`, \':\', `enabled`) FROM `imagePostDownloadScripts`'
        . ' WHERE `imageID` = ' . (int)$image . ' ORDER BY 1'
    )->fetchAll(\PDO::FETCH_COLUMN);
};
$view = static function () {
    return Scripts::view(new Image(1));
};
$replace = static function (array $assignments) use ($view) {
    $current = $view();
    return Scripts::replace(new Image(1), $assignments, Scripts::revision($current));
};
$row = static function ($owner, $name, $position, $enabled) {
    return ['ownerGroupId' => $owner, 'scriptName' => $name, 'position' => $position, 'enabled' => $enabled];
};
$editor = ['image.view', 'image.edit', 'postdownload.edit'];
$as(['*']);

$current = $view();
$t->check(
    'a group with its own copy is not stale',
    true === $current['editable'] && false === $current['groups'][0]['stale']
);
$t->check('its enabled script is in the task plan', false !== strpos((string)Scripts::snapshot(new Image(1)), 'a.sh'));

// Group 2 now uses group 1's copy.
$pdo->exec('INSERT INTO `syncPathGroupAssoc` (`spgaSyncPathID`, `spgaStorageGroupID`, `spgaPrimary`)'
    . ' VALUES (7, 1, 1), (7, 2, 0)');

$e = $thrown(static function () {
    Scripts::snapshot(new Image(1));
});
$t->check(
    'an enabled stale row refuses the task',
    $e instanceof DeployRefused && false !== strpos($e->getMessage(), 'storage group 2')
);

$as($editor);
$current = $view();
$groups = array_column($current['groups'], null, 'id');
$t->check(
    'the stale row is shown, marked, with no script to add',
    !empty($groups[2]['stale']) && [] === $groups[2]['scripts'] && false === $groups[1]['stale']
    && [2] === array_column($current['assignments'], 'ownerGroupId')
);
$t->check('an editor can still change the list', true === $current['editable']);

$as(['image.view', 'image.edit']);
$current = $view();
$t->check(
    'without postdownload.edit the stale row is read only',
    false === $current['editable'] && 1 === count($current['assignments'])
);
$e = $thrown(static function () use ($replace) {
    $replace([]);
});
$t->check('without postdownload.edit nothing is removed', null !== $e && ['2:a.sh:1'] === $rows(1));

$as(['image.view', 'postdownload.edit']);
$t->check('without image.edit there is no view', null !== $thrown($view));
$e = $thrown(static function () {
    Scripts::replace(new Image(1), [], '""');
});
$t->check('without image.edit nothing is removed', null !== $e && ['2:a.sh:1'] === $rows(1));

// A storage group outside the caller's scope stays hidden.
$hidden = ['storagegroup' => 0, 'image' => 0];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($args) use (&$hidden) {
        if ((int)$args['id'] === ($hidden[$args['node']] ?? 0)) {
            $args['allowed'] = false;
        }
    }
);
$as($editor);
$hidden['storagegroup'] = 2;
$current = $view();
$t->check(
    'a stale group outside the scope is hidden, and the list is read only',
    false === $current['editable'] && [] === $current['assignments']
);
$hidden['storagegroup'] = 0;

$e = $thrown(static function () use ($replace, $row) {
    $replace([$row(2, 'a.sh', 1, true)]);
});
$t->check('a stale row cannot stay enabled', $e && 409 === $e->getCode() && ['2:a.sh:1'] === $rows(1));
$e = $thrown(static function () use ($replace, $row) {
    $replace([$row(2, 'b.sh', 1, false)]);
});
$t->check('no row is added for a stale group', $e && 409 === $e->getCode() && ['2:a.sh:1'] === $rows(1));

$replace([$row(2, 'a.sh', 1, false)]);
$t->check('a stale row can stay disabled', ['2:a.sh:0'] === $rows(1));
$t->check('a disabled stale row refuses no task', null === Scripts::snapshot(new Image(1)));
$replace([]);
$t->check('a stale row can be removed', [] === $rows(1));

// Group 3 has its own copy and does not have image 1.
$pdo->exec("INSERT INTO `imagePostDownloadScripts` VALUES (1, 3, 'b.sh', 1, 1)");
$current = $view();
$groups = array_column($current['groups'], null, 'id');
$t->check(
    'a group the image does not use is marked, with no script to add',
    true === $current['editable'] && !empty($groups[3]['unused']) && [] === $groups[3]['scripts']
    && false === $groups[3]['stale'] && false === $groups[1]['unused']
);
$e = $thrown(static function () use ($replace, $row) {
    $replace([$row(3, 'b.sh', 1, true)]);
});
$t->check(
    'a row of an unused group cannot be kept, and the refusal says so',
    $e && 422 === $e->getCode() && false !== strpos($e->getMessage(), 'does not use storage group 3')
);
$replace([]);
$t->check('a row of an unused group can be removed', [] === $rows(1));

// A missing script is a refusal, not a server fault.
$pdo->exec("INSERT INTO `imagePostDownloadScripts` VALUES (1, 1, 'gone.sh', 1, 1)");
$e = $thrown(static function () {
    Scripts::snapshot(new Image(1));
});
$t->check(
    'a missing script is a DeployRefused',
    $e instanceof DeployRefused && 409 === $e->getCode() && false !== strpos($e->getMessage(), 'gone.sh')
);
$pdo->exec('DELETE FROM `imagePostDownloadScripts` WHERE `imageID` = 1');

// A queued plan that no longer matches the group is a refusal.
$plan = json_encode(['imageId' => 1, 'groups' => [2 => 2], 'lists' => [2 => ['a.sh']]]);
$task = (new Task())->set('imageID', 1)->set('imageScriptPlan', $plan);
$e = $thrown(static function () use ($task) {
    Scripts::names($task, 2);
});
$t->check('a changed script owner is a DeployRefused', $e instanceof DeployRefused);
$task->set('imageID', 2);
$e = $thrown(static function () use ($task) {
    Scripts::names($task, 2);
});
$t->check('a changed image is a DeployRefused', $e instanceof DeployRefused);

// A storage group that gains an image widens where its scripts run.
$add = static function () {
    $group = imageScriptsSpareGroup();
    $group->set('images', array_merge((array)$group->get('images'), [2]))->save();
};
$linked = static function () use ($pdo) {
    return (int)$pdo->query(
        'SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaImageID` = 2 AND `igaStorageGroupID` = 3'
    )->fetchColumn();
};
foreach (['postdownload.edit', 'image.edit'] as $missing) {
    $as(array_merge(array_values(array_diff($editor, [$missing])), ['storagegroup.view', 'storagegroup.edit']));
    $e = $thrown($add);
    $t->check("adding the image to a group needs $missing", null !== $e && 0 === $linked());
}
$as($editor);
$hidden['storagegroup'] = 3;
$e = $thrown($add);
$t->check('adding the image to a group needs the group in scope', null !== $e && 0 === $linked());
$hidden['storagegroup'] = 0;
$add();
$t->check('an editor adds the image to the group', 1 === $linked());

// A new storage group that starts with the image asks for the same.
$create = static function () {
    imageScriptsSpareGroup(0)->set('name', 'new')->set('images', [2])->save();
};
$created = static function () use ($pdo) {
    return (int)$pdo->query(
        'SELECT COUNT(*) FROM `nfsGroups` INNER JOIN `imageGroupAssoc` ON `igaStorageGroupID` = `ngID`'
        . " WHERE `ngName` = 'new' AND `igaImageID` = 2"
    )->fetchColumn();
};
$groupAdmin = ['storagegroup.view', 'storagegroup.create', 'storagegroup.edit'];
$as(array_merge(['image.view', 'image.edit'], $groupAdmin));
$e = $thrown($create);
$t->check('a new group with the image needs postdownload.edit', null !== $e && 0 === $created());
$as(array_merge($editor, $groupAdmin));
$e = $thrown($create);
$t->check('an editor creates a group with the image' . ($e ? ': ' . $e->getMessage() : ''), null === $e && 1 === $created());

// The delete protection.
$refusal = static function () use ($thrown) {
    $e = $thrown(static function () {
        Scripts::assertRemovable(1, 'a.sh');
    });
    return $e && 409 === $e->getCode() ? $e->getMessage() : '';
};
$t->check('the refusal names the image', false !== strpos($refusal(), 'win-b'));
$deleted = false;
$thrown(static function () use (&$deleted) {
    Scripts::deleteFile(1, 'a.sh', static function () use (&$deleted) {
        $deleted = true;
    });
});
$t->check('an assigned script is not deleted', false === $deleted);
$as(['postdownload.edit']);
$message = $refusal();
$t->check('without image.view no image is named', '' !== $message && false === strpos($message, 'win-b'));
$as($editor);
$hidden['image'] = 2;
$message = $refusal();
$t->check('an image outside the scope is not named', '' !== $message && false === strpos($message, 'win-b'));
$hidden['image'] = 0;

// Recently Deleted keeps the assignment, and a restore brings it back. Group
// 2 is stale, so its rows come back unchanged and unchecked.
$pdo->exec("INSERT INTO `imagePostDownloadScripts` VALUES (2, 2, 'a.sh', 1, 1), (2, 2, 'gone.sh', 2, 0)");
$as(['*']);
$t->check('the image is deleted', (bool)(new Image(2))->destroy() && [] === $rows(2));
$bin = (int)$pdo->query("SELECT `doID` FROM `deletedObjects` WHERE `doType` = 'image'")->fetchColumn();
$message = $refusal();
$t->check(
    'an image in Recently Deleted still protects its script, and is named',
    false !== strpos($message, 'win-b (in Recently Deleted)')
);
$as($editor);
$hidden['image'] = 2;
$message = $refusal();
$t->check('a deleted image outside the scope is not named', '' !== $message && false === strpos($message, 'win-b'));
$hidden['image'] = 0;
$as(['image.view', 'image.create', 'image.edit', 'storagegroup.view', 'storagegroup.edit']);
$e = $thrown(static function () use ($bin) {
    RecycleBin::changeGeneric($bin, true, 'image');
});
$t->check('a restore needs postdownload.edit', null !== $e && [] === $rows(2));
$as(['*']);
RecycleBin::changeGeneric($bin, true, 'image');
$t->check(
    'the restore brings the assignments back, the stale ones unchanged',
    ['1:a.sh:1', '2:a.sh:1', '2:gone.sh:0'] === $rows(2)
);
$t->check(
    'the restore drops the archived reference',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `deletedImagePostDownloadScriptRefs`')->fetchColumn()
);
$e = $thrown(static function () {
    Scripts::snapshot(new Image(2));
});
$t->check('a deploy of the restored image stays refused', $e instanceof DeployRefused);
$pdo->exec('DELETE FROM `imagePostDownloadScripts` WHERE `imageID` = 2 AND `ownerGroupID` = 2');

// The API. Image 1 holds one stale enabled row again.
$pdo->exec("INSERT INTO `imagePostDownloadScripts` VALUES (1, 2, 'a.sh', 1, 1)");
$api = static function ($method, $body, $tag, $perms) use ($db, $base) {
    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/api/v2/images/1/post-download-scripts',
        $body,
        ['SCRIPT_BASE' => $base, 'SNAP_PERMS' => $perms, 'HTTPS' => 'on',
            'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER]
            + ('' === $tag ? [] : ['HTTP_IF_MATCH' => $tag]),
        false
    );
};
$code = static function (array $r) {
    return $r['status'] . ' ' . (json_decode($r['body'], true)['code'] ?? '');
};
$perms = implode(',', $editor);
$r = $api('GET', '', '', $perms);
$got = json_decode($r['body'], true);
$t->check('GET answers the stale mark (' . $r['status'] . ' ' . $r['body'] . ')', 200 === $r['status']
    && in_array(true, array_column($got['groups'] ?? [], 'stale'), true));
$tag = (string)($got['etag'] ?? '');
$keep = json_encode(['assignments' => [$row(2, 'a.sh', 1, true)]]);
$r = $api('PUT', $keep, '"stale"', $perms);
$t->check('a stale tag is request.precondition_failed (' . $code($r) . ')', '412 request.precondition_failed' === $code($r));
$r = $api('PUT', $keep, $tag, $perms);
$t->check('an enabled stale row is request.conflict (' . $code($r) . ')', '409 request.conflict' === $code($r));
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'one')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)');
$r = $api('GET', '', '', $perms);
$got = json_decode($r['body'], true);
$t->check('a site user reads the list only (' . $r['status'] . ')', 200 === $r['status'] && false === $got['editable']);
$r = $api('PUT', json_encode(['assignments' => []]), $tag, $perms);
$t->check(
    'a site user is auth.forbidden (' . $code($r) . ')',
    '403 auth.forbidden' === $code($r) && ['2:a.sh:1'] === $rows(1)
);

// Adding an image to a group has no all-sites rule: a site user with
// postdownload.edit can do it.
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 2 AND `igaStorageGroupID` = 3');
$admin = ['storagegroup.view', 'storagegroup.edit'];
$as(array_merge(['image.view', 'image.edit'], $admin));
// The parent read "no sites" before the site was made.
FogTestHarness::setStatic('SiteScope', '_sitesInUse', null);
$t->check('the user is site limited', null !== \FOG\Auth\Authorization::scopedSiteWhere('sites.siteID'));
$e = $thrown($add);
$t->check('a site user adds no image to a group without postdownload.edit', null !== $e && 0 === $linked());
$as(array_merge($editor, $admin));
$e = $thrown($add);
$t->check('a site user with postdownload.edit adds it' . ($e ? ': ' . $e->getMessage() : ''), null === $e && 1 === $linked());

$t->finish();
