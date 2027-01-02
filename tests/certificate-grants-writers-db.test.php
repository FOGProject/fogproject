<?php
/**
 * Who may change which computers get a client certificate (#4440, ADR 0073).
 *
 * THE RISK. A computer that trusts a CA accepts every site that the CA signs.
 * One writer that skips the check lets a user with a page's right give a CA to
 * computers.
 *
 * WHAT THIS PINS. The table below lists each writer of the association tables.
 * Each one runs twice against a real scratch database:
 *  - as a user with every right but certificate.edit: nothing changes;
 *  - as a user with that right too: the grant, or the removal, happens. So the
 *    first pass cannot pass only because the request was wrong.
 * The bodies that write no grant refuse one with the right also.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/certificate-grants-writers-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGCore;
use FOG\Base\FOGPage;
use FOG\Items\Bundle;
use FOG\Items\Group;
use FOG\Items\HardwareModel;
use FOG\Items\Host;
use FOG\Items\User;
use FOG\Items\Certificate;
use FOG\Pages\BundleManagement;
use FOG\Pages\CertificateManagement;
use FOG\Pages\GroupManagement;
use FOG\Pages\HardwareModelManagement;
use FOG\Pages\HostManagement;
use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/certificate-maker.php';

/**
 * A page with its object, and no constructor.
 */
function grantsPage($class, $object)
{
    $page = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(FOGPage::class, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, $object);

    return $page;
}

/**
 * The writers that are not a REST request, each as the code behind a page or
 * a model call.
 */
function grantsAction($action)
{
    switch ($action) {
        case 'host.addCertificate':
            return (new Host(1))->addCertificate([1])->save();
        case 'host.removeCertificate':
            return (new Host(1))->removeCertificate([1])->save();
        case 'host.addBundles':
            return (new Host(1))->addBundles([1])->save();
        case 'host.removeBundles':
            return (new Host(1))->removeBundles([1])->save();
        case 'group.addCertificate':
            return (new Group(1))->addCertificate([1])->save();
        case 'group.removeCertificate':
            return (new Group(1))->removeCertificate([1])->save();
        case 'group.addBundles':
            return (new Group(1))->addBundles([1])->save();
        case 'group.removeBundles':
            return (new Group(1))->removeBundles([1])->save();
        case 'bundle.addItems':
            return (new Bundle(2))->addItems('certificate', [1]);
        case 'bundle.removeItems':
            return (new Bundle(1))->removeItems('certificate', [1]);
        case 'deletemass.host':
            return Route::deletemass('certificateassociation', ['hostID' => 1]);
        case 'deletemass.group':
            return Route::deletemass('groupcertificateassociation', ['groupID' => 1]);
        case 'deletemass.bundleitem':
            return Route::deletemass('bundleitem', ['bundleID' => 1]);
        case 'page.host.certificates':
        case 'page.host.bundles':
            $host = new Host(1);
            $page = grantsPage(HostManagement::class, $host);
            'page.host.certificates' === $action ? $page->hostCertificatePost() : $page->hostBundlePost();
            return $host->save();
        case 'page.group.certificates':
        case 'page.group.bundles':
            $group = new Group(1);
            $page = grantsPage(GroupManagement::class, $group);
            'page.group.certificates' === $action ? $page->groupCertificatePost() : $page->groupBundlePost();
            return $group->save();
        case 'page.bundle.certificates.add':
            return grantsPage(BundleManagement::class, new Bundle(2))->bundleCertificatePost();
        case 'page.bundle.certificates.remove':
            return grantsPage(BundleManagement::class, new Bundle(1))->bundleCertificatePost();
        case 'page.certificate.host':
        case 'page.certificate.group':
        case 'page.certificate.bundle':
            $post = new \ReflectionMethod(CertificateManagement::class, '_grantPost');
            $post->setAccessible(true);
            return $post->invoke(
                grantsPage(CertificateManagement::class, new Certificate(1)),
                substr($action, strlen('page.certificate.'))
            );
        case 'page.model.add':
            return grantsPage(HardwareModelManagement::class, new HardwareModel(1))->addbundlePost();
        case 'page.model.remove':
            return grantsPage(HardwareModelManagement::class, new HardwareModel(1))->deletebundlePost();
    }
    throw new \RuntimeException('unknown action ' . $action);
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    $action = (string)getenv('GRANT_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('certificate-grants');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', (string)getenv('SNAP_PERMS'))]);
    $_SESSION['_csrf_token'] = 'test-token';
    try {
        grantsAction($action);
        echo "\nDONE";
    } catch (\Throwable $e) {
        echo "\nREFUSED " . $e->getCode() . ' ' . $e->getMessage();
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP certificate grant writers: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the certificate grant requests did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (1, ?, ?, 1)')
    ->execute(['grants', hash('sha256', 'fog_grants_v2')]);

$every = [];
foreach (Authorization::coreRegistry() as $node => $actions) {
    foreach ($actions as $action) {
        $every[] = $node . '.' . $action;
    }
}
$without = implode(',', array_diff($every, ['certificate.edit']));
$with = implode(',', $every);

$call = static function ($perms, $method, $path, $body = null) use ($db) {
    $v2 = 0 === strpos($path, 'api/v2/');
    $headers = $v2 ? ['HTTP_AUTHORIZATION' => 'Bearer fog_grants_v2', 'HTTPS' => 'on'] : [];

    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : json_encode($body),
        ['SNAP_PERMS' => $perms] + $headers,
        !$v2
    );
};
$run = static function ($perms, $action, array $post = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', http_build_query($post), [
        'GRANT_ACTION' => $action,
        'SNAP_PERMS' => $perms,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ], false);
};
$rows = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$tables = [
    'certificateAssoc' => 'caID',
    'groupCertificateAssoc' => 'gcaID',
    'bundleItems' => 'biID',
    'bundleAssoc' => 'baID',
    'groupBundleAssoc' => 'gbaID',
    'hardwareModelBundleAssoc' => 'hmbaID'
];
$state = static function () use ($rows, $tables) {
    $all = [];
    foreach ($tables as $table => $key) {
        $all[$table] = $rows("SELECT * FROM `$table` ORDER BY `$key`");
    }

    return $all;
};

foreach (['Grants One', 'Grants Two'] as $i => $name) {
    $cert = certMake($name);
    $r = $call($with, 'POST', 'certificate', ['name' => $name, 'der' => $cert['pem']]);
    $t->check("the certificate $name is stored ({$r['status']})", 2 === intdiv($r['status'], 100));
}
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'alpha'), (2, 'beta')");
$pdo->exec(
    'INSERT INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPrimary`) VALUES '
    . "(1, 1, '02:00:00:00:00:01', 1), (2, 2, '02:00:00:00:00:02', 1)"
);
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'staff')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (2, 1)');
$pdo->exec("INSERT INTO `bundles` (`bID`, `bName`) VALUES (1, 'with'), (2, 'empty')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'model')");

// The rows a writer can meet. Bundle 1 holds certificate 1 in every case.
$seeds = [
    'host' => 'INSERT INTO `certificateAssoc` (`caID`, `caHostID`, `caCertificateID`) VALUES (1, 1, 1)',
    'group' => 'INSERT INTO `groupCertificateAssoc` (`gcaID`, `gcaGroupID`, `gcaCertificateID`) VALUES (1, 1, 1)',
    'item' => "INSERT INTO `bundleItems` (`biID`, `biBundleID`, `biType`, `biItemID`) VALUES (2, 2, 'certificate', 1)",
    'hostBundle' => 'INSERT INTO `bundleAssoc` (`baID`, `baHostID`, `baBundleID`) VALUES (1, 1, 1)',
    'groupBundle' => 'INSERT INTO `groupBundleAssoc` (`gbaID`, `gbaGroupID`, `gbaBundleID`) VALUES (1, 1, 1)',
    'modelBundle' => 'INSERT INTO `hardwareModelBundleAssoc` (`hmbaID`, `hmbaModelID`, `hmbaBundleID`) VALUES (1, 1, 1)'
];
$probes = [
    'host' => 'SELECT COUNT(*) FROM `certificateAssoc` WHERE `caHostID` = 1 AND `caCertificateID` = 1',
    'group' => 'SELECT COUNT(*) FROM `groupCertificateAssoc` WHERE `gcaGroupID` = 1 AND `gcaCertificateID` = 1',
    'item' => "SELECT COUNT(*) FROM `bundleItems` WHERE `biBundleID` = 2 AND `biType` = 'certificate' AND `biItemID` = 1",
    // The removal of a certificate from bundle 1.
    'held' => "SELECT COUNT(*) FROM `bundleItems` WHERE `biBundleID` = 1 AND `biType` = 'certificate'",
    'hostBundle' => 'SELECT COUNT(*) FROM `bundleAssoc` WHERE `baHostID` = 1 AND `baBundleID` = 1',
    'groupBundle' => 'SELECT COUNT(*) FROM `groupBundleAssoc` WHERE `gbaGroupID` = 1 AND `gbaBundleID` = 1',
    'modelBundle' => 'SELECT COUNT(*) FROM `hardwareModelBundleAssoc` WHERE `hmbaModelID` = 1 AND `hmbaBundleID` = 1'
];
$reset = static function (array $names) use ($pdo, $tables, $seeds) {
    foreach (array_keys($tables) as $table) {
        $pdo->exec("TRUNCATE `$table`");
    }
    $pdo->exec("INSERT INTO `bundleItems` (`biID`, `biBundleID`, `biType`, `biItemID`) VALUES (1, 1, 'certificate', 1)");
    foreach ($names as $name) {
        $pdo->exec($seeds[$name]);
    }
};

// ---------------------------------------------------------------------------
// THE WRITERS. [name, rows before, probe, rows of the probe after, writer]
// ---------------------------------------------------------------------------
$writers = [];
$api = static function ($method, $path, $body = null) use ($call) {
    return static function ($perms) use ($call, $method, $path, $body) {
        return $call($perms, $method, $path, $body);
    };
};
$act = static function ($action, array $post = []) use ($run) {
    return static function ($perms) use ($run, $action, $post) {
        return $run($perms, $action, $post);
    };
};
// The REST routes of the three prefixes.
$classes = [
    // probe => [unversioned and v1 class, v2 path, v1 body, v2 body]
    'host' => ['certificateassociation', 'certificate-associations', ['hostID' => 1, 'certificateID' => 1], ['hostId' => 1, 'certificateId' => 1]],
    'group' => ['groupcertificateassociation', 'group-certificate-associations', ['groupID' => 1, 'certificateID' => 1], ['groupId' => 1, 'certificateId' => 1]],
    'item' => ['bundleitem', 'bundle-items', ['bundleID' => 2, 'type' => 'certificate', 'itemID' => 1], ['bundleId' => 2, 'type' => 'certificate', 'itemId' => 1]],
    'hostBundle' => ['bundleassociation', 'bundle-associations', ['hostID' => 1, 'bundleID' => 1], ['hostId' => 1, 'bundleId' => 1]],
    'groupBundle' => ['groupbundleassociation', 'group-bundle-associations', ['groupID' => 1, 'bundleID' => 1], ['groupId' => 1, 'bundleId' => 1]],
    'modelBundle' => ['hardwaremodelbundleassociation', 'hardware-model-bundle-associations', ['modelID' => 1, 'bundleID' => 1], ['modelId' => 1, 'bundleId' => 1]]
];
foreach ($classes as $probe => list($class, $v2, $body, $v2Body)) {
    $id = 'item' === $probe ? 2 : 1;
    foreach (['unversioned' => $class, 'v1' => "api/v1/$class", 'v2' => "api/v2/$v2"] as $label => $path) {
        $writers[] = [
            "$label create $class", [], $probe, 1,
            $api('POST', $path, 'v2' === $label ? $v2Body : $body)
        ];
        $writers[] = ["$label delete $class", [$probe], $probe, 0, $api('DELETE', "$path/$id")];
    }
}
// An edit that moves a row is a removal and a new grant.
$writers[] = [
    'edit certificateassociation', ['host'], 'host', 0,
    $api('PUT', 'certificateassociation/1', ['certificateID' => 2])
];
$writers[] = [
    'edit groupcertificateassociation', ['group'], 'group', 0,
    $api('PUT', 'groupcertificateassociation/1', ['certificateID' => 2])
];
$writers[] = [
    'edit bundleitem', ['item'], 'item', 0,
    $api('PUT', 'bundleitem/2', ['itemID' => 2])
];
$writers[] = [
    'edit bundleassociation', ['hostBundle'], 'hostBundle', 0,
    $api('PUT', 'bundleassociation/1', ['bundleID' => 2])
];
$writers[] = [
    'bulk edit certificateassociation', ['host'], 'host', 0,
    $api('PUT', 'certificateassociation/join', ['ids' => [1], 'certificateID' => 2])
];
// The models, and Route::deletemass() as every bulk delete calls it.
foreach (
    [
        ['host.addCertificate', [], 'host', 1],
        ['host.removeCertificate', ['host'], 'host', 0],
        ['host.addBundles', [], 'hostBundle', 1],
        ['host.removeBundles', ['hostBundle'], 'hostBundle', 0],
        ['group.addCertificate', [], 'group', 1],
        ['group.removeCertificate', ['group'], 'group', 0],
        ['group.addBundles', [], 'groupBundle', 1],
        ['group.removeBundles', ['groupBundle'], 'groupBundle', 0],
        ['bundle.addItems', [], 'item', 1],
        ['bundle.removeItems', [], 'held', 0],
        ['deletemass.host', ['host'], 'host', 0],
        ['deletemass.group', ['group'], 'group', 0],
        ['deletemass.bundleitem', [], 'held', 0]
    ] as list($action, $before, $probe, $after)
) {
    $writers[] = [$action, $before, $probe, $after, $act($action)];
}
// The page posts.
$add = static function (array $ids) {
    return ['confirmadd' => 1, 'additems' => $ids];
};
$remove = static function (array $ids) {
    return ['confirmdel' => 1, 'remitems' => $ids];
};
foreach (
    [
        ['page.host.certificates', [], 'host', 1, $add([1])],
        ['page.host.certificates', ['host'], 'host', 0, $remove([1])],
        ['page.host.bundles', [], 'hostBundle', 1, $add([1])],
        ['page.host.bundles', ['hostBundle'], 'hostBundle', 0, $remove([1])],
        ['page.group.certificates', [], 'group', 1, $add([1])],
        ['page.group.certificates', ['group'], 'group', 0, $remove([1])],
        ['page.group.bundles', [], 'groupBundle', 1, $add([1])],
        ['page.group.bundles', ['groupBundle'], 'groupBundle', 0, $remove([1])],
        ['page.bundle.certificates.add', [], 'item', 1, $add([1])],
        ['page.bundle.certificates.remove', [], 'held', 0, $remove([1])],
        ['page.certificate.host', [], 'host', 1, $add([1])],
        ['page.certificate.host', ['host'], 'host', 0, $remove([1])],
        ['page.certificate.group', [], 'group', 1, $add([1])],
        ['page.certificate.group', ['group'], 'group', 0, $remove([1])],
        ['page.certificate.bundle', [], 'item', 1, $add([2])],
        ['page.certificate.bundle', [], 'held', 0, $remove([1])],
        ['page.model.add', [], 'modelBundle', 1, ['modelID' => 1, 'bundleID' => 1]],
        ['page.model.remove', ['modelBundle'], 'modelBundle', 0, $remove([1])]
    ] as list($action, $before, $probe, $after, $post)
) {
    $writers[] = [$action . ($after ? ' add' : ' remove'), $before, $probe, $after, $act($action, $post)];
}

foreach ($writers as list($name, $before, $probe, $after, $writer)) {
    $reset($before);
    $held = $state();
    $r = $writer($without);
    $t->check(
        "$name: without certificate.edit nothing changes ({$r['status']} " . substr(trim($r['body']), 0, 200) . ')',
        $held === $state()
    );
    $r = $writer($with);
    $t->check(
        "$name: with certificate.edit it happens ({$r['status']} " . substr(trim($r['body']), 0, 300) . ')',
        $after === $count($probes[$probe])
    );
}

// --- a bundle takes no certificate that is deleted ------------------------------
$reset([]);
$held = $state();
$r = $act('page.bundle.certificates.add', $add([999]))($with);
$t->check("a bundle takes no certificate that is deleted ({$r['status']} " . substr(trim($r['body']), 0, 200) . ')', $held === $state());

// --- the bodies that write no grant, also with the right -------------------------
$reset([]);
$held = $state();
foreach (
    [
        'unversioned host' => ['PUT', 'host/1', ['certificates' => [1]]],
        'unversioned group' => ['PUT', 'group/1', ['certificates' => [1]]],
        'v1 host' => ['PUT', 'api/v1/host/1', ['certificates' => [1]]],
        'v1 group' => ['PUT', 'api/v1/group/1', ['certificates' => [1]]],
        'v2 host' => ['PUT', 'api/v2/hosts/1', ['certificates' => [1]]],
        'v2 group' => ['PUT', 'api/v2/groups/1', ['certificates' => [1]]],
        'host create' => ['POST', 'host', ['name' => 'gamma', 'macs' => ['02:00:00:00:00:03'], 'certificates' => [1]]],
        'group create' => ['POST', 'group', ['name' => 'gamma', 'certificates' => [1]]],
        'host join' => ['PUT', 'host/join', ['ids' => [1], 'certificates' => [1]]],
        'group join' => ['POST', 'group/join', ['names' => ['gamma'], 'hosts' => [1], 'certificates' => [1]]]
    ] as $name => list($method, $path, $body)
) {
    $r = $call($with, $method, $path, $body);
    $t->check(
        "$name: a certificates list is refused ({$r['status']} " . substr(trim($r['body']), 0, 200) . ')',
        4 === intdiv($r['status'], 100) && $held === $state()
    );
}
$r = $call($with, 'POST', 'certificateassociation/import', ['hostID' => 1, 'certificateID' => 1]);
$t->check("there is no import of grants ({$r['status']})", 4 === intdiv($r['status'], 100) && $held === $state());

// --- a save that changes no grant needs no right ---------------------------------
$reset(['host', 'group', 'hostBundle', 'groupBundle', 'modelBundle']);
// The grants without their place in a list, which a save may number.
$grants = static function () use ($state) {
    $all = $state();
    foreach ($all as &$table) {
        foreach ($table as &$row) {
            unset($row['biSequence'], $row['baSequence'], $row['gbaSequence']);
        }
    }

    return $all;
};
$held = $grants();
foreach (
    [
        'the host keeps its lists' => ['page.host.certificates', $add([1])],
        'the group keeps its list' => ['page.group.certificates', $add([1])],
        'the bundle keeps its certificate' => ['page.bundle.certificates.remove', $add([])],
        'the host keeps its bundle' => ['host.addBundles', []]
    ] as $name => list($action, $post)
) {
    $r = $run($without, $action, $post);
    $t->check(
        "$name: " . substr(trim($r['body']), 0, 200),
        false !== strpos($r['body'], 'DONE') && $grants() === $held
    );
}
$r = $call($without, 'PUT', 'bundleassociation/1', ['bundleID' => 1, 'hostID' => 1]);
$t->check("an edit that sends the same row passes ({$r['status']})", 2 === intdiv($r['status'], 100) && $grants() === $held);

// --- the audit rows --------------------------------------------------------------
$sha = (string)$pdo->query('SELECT `certSha256` FROM `certificates` WHERE `certID` = 1')->fetchColumn();
foreach (['certificate.granted', 'certificate.removed'] as $type) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM `auditLog` WHERE `alType` = ? AND `alSubjectID` = 1 AND `alText` LIKE ?');
    $q->execute([$type, '%SHA-256 ' . $sha . '%']);
    $t->check("$type has audit rows with the SHA-256", (int)$q->fetchColumn() > 0);
}

// --- a delete of the whole object needs only its own right -----------------------
$reset(['host', 'group', 'hostBundle', 'groupBundle', 'modelBundle']);
foreach (
    [
        'host/1' => 'SELECT COUNT(*) FROM `certificateAssoc` WHERE `caHostID` = 1',
        'group/1' => 'SELECT COUNT(*) FROM `groupCertificateAssoc`',
        'hardwaremodel/1' => 'SELECT COUNT(*) FROM `hardwareModelBundleAssoc`',
        'bundle/1' => 'SELECT COUNT(*) FROM `bundleItems` WHERE `biBundleID` = 1'
    ] as $path => $left
) {
    $r = $call($without, 'DELETE', $path);
    $t->check("$path is deleted without certificate.edit ({$r['status']})", 2 === intdiv($r['status'], 100) && 0 === $count($left));
}

$t->finish();
