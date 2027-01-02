<?php
/**
 * Which certificates a host gets, what a restore brings back, and where a
 * site limit stops a grant (#4440, ADR 0073).
 *
 * WHAT THIS PINS, against a real scratch database:
 *  - the Resolver gives a host its own certificates, those of its groups, its
 *    bundles and the bundles of its hardware model, each one once;
 *  - a restore from Recently Deleted is a grant. Without certificate.edit the
 *    object comes back without its certificate rows, and the answer says
 *    what it left out. With the right everything comes back;
 *  - a user bounded to a site cannot grant to a host or a group outside it,
 *    and cannot delete a certificate that one of them has;
 *  - the delete question names the certificates and counts the hosts.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/certificate-grants-rules-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Assign\Resolver;
use FOG\Auth\Authorization;
use FOG\Base\FOGCore;
use FOG\Base\FOGPage;
use FOG\Items\Certificate;
use FOG\Items\Group;
use FOG\Items\User;
use FOG\Pages\CertificateManagement;
use FOG\Pages\RecycleBinManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/certificate-maker.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    $action = (string)getenv('RULE_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('certificate-rules');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', (string)getenv('SNAP_PERMS'))]);
    $_SESSION['_csrf_token'] = 'test-token';
    try {
        switch ($action) {
            case 'restore':
                (new \ReflectionClass(RecycleBinManagement::class))
                    ->newInstanceWithoutConstructor()
                    ->recyclebinrestorePost();
                break;
            case 'resolve':
                echo json_encode(Resolver::resolveCertificates([1, 2, 3]));
                break;
            case 'names':
                $names = [];
                foreach (['host', 'group', 'bundle', 'hardwaremodel'] as $type) {
                    $names[$type] = Certificate::namesGivenBy($type, 1);
                }
                $names['reached'] = Certificate::hostsReached([1]);
                echo json_encode($names);
                break;
            case 'group.remove':
                (new Group((int)getenv('RULE_ID')))->removeCertificate([1]);
                echo 'DONE';
                break;
            case 'tab.host':
            case 'tab.group':
            case 'tab.bundle':
            case 'tab.hostBundles':
                list($class, $item, $method) = [
                    'tab.host' => ['HostManagement', 'Host', 'hostCertificates'],
                    'tab.group' => ['GroupManagement', 'Group', 'groupCertificates'],
                    'tab.bundle' => ['BundleManagement', 'Bundle', 'bundleCertificates'],
                    'tab.hostBundles' => ['HostManagement', 'Host', 'hostBundles']
                ][$action];
                $class = "FOG\\Pages\\$class";
                $item = "FOG\\Items\\$item";
                $page = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
                $obj = new \ReflectionProperty(FOGPage::class, 'obj');
                $obj->setAccessible(true);
                $obj->setValue($page, new $item(1));
                $page->$method();
                break;
            case 'page.host':
            case 'page.group':
                $page = (new \ReflectionClass(CertificateManagement::class))->newInstanceWithoutConstructor();
                $obj = new \ReflectionProperty(FOGPage::class, 'obj');
                $obj->setAccessible(true);
                $obj->setValue($page, new Certificate(1));
                $post = new \ReflectionMethod(CertificateManagement::class, '_grantPost');
                $post->setAccessible(true);
                $post->invoke($page, substr($action, 5));
                echo 'DONE';
                break;
        }
    } catch (\Throwable $e) {
        echo 'REFUSED ' . $e->getCode() . ' ' . $e->getMessage();
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP certificate grant rules: FOG_TEST_DSN not set\n";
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
// The keys a server has. A hardware model's grants reach its saved copy
// through them.
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if (empty($rel['enabled']) || is_string($rel['group'] ?? null)
        || !in_array($rel['parent'], ['bundles', 'hardwareModels', 'certificates'], true)
    ) {
        continue;
    }
    $pdo->exec(sprintf(
        'ALTER TABLE `%s` ADD CONSTRAINT `fk_%s_%s` FOREIGN KEY (`%s`) REFERENCES `%s` (`%s`) ON DELETE %s',
        $rel['child'],
        $rel['child'],
        $rel['column'],
        $rel['column'],
        $rel['parent'],
        $rel['pcolumn'],
        $rel['action']
    ));
}

$every = [];
foreach (Authorization::coreRegistry() as $node => $actions) {
    foreach ($actions as $action) {
        $every[] = $node . '.' . $action;
    }
}
$without = implode(',', array_diff($every, ['certificate.edit']));
$with = implode(',', $every);

$call = static function ($perms, $method, $path, $body = null) use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : json_encode($body),
        ['SNAP_PERMS' => $perms]
    );
};
$run = static function ($perms, $action, array $post = [], array $more = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', http_build_query($post), [
        'RULE_ACTION' => $action,
        'SNAP_PERMS' => $perms,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ] + $more, false);
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$entry = static function ($type, $id) use ($count) {
    return $count("SELECT `doID` FROM `deletedObjects` WHERE `doType` = '$type' AND `doObjectID` = $id ORDER BY `doID` DESC LIMIT 1");
};

foreach (['Alpha', 'Bravo', 'Charlie', 'Delta'] as $name) {
    $cert = certMake($name);
    $r = $call($with, 'POST', 'certificate', ['name' => $name, 'der' => $cert['pem']]);
    $t->check("the certificate $name is stored ({$r['status']})", 2 === intdiv($r['status'], 100));
}

// --- the Resolver ------------------------------------------------------------------
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'model')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`) VALUES (1, 'alpha', 1), (2, 'beta', NULL), (3, 'gamma', NULL)");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'staff'), (2, 'other')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 1)');
$pdo->exec("INSERT INTO `bundles` (`bID`, `bName`) VALUES (1, 'b1'), (2, 'b2'), (3, 'b3')");
$pdo->exec(
    'INSERT INTO `bundleItems` (`biBundleID`, `biType`, `biItemID`) VALUES '
    . "(1, 'certificate', 3), (2, 'certificate', 4), (3, 'certificate', 1)"
);
// Host 1: its own 1, group 1 gives 2, its bundle 1 gives 3, its model's
// bundle 2 gives 4, and bundle 3 of its group gives 1 again.
$grants = [
    'INSERT INTO `certificateAssoc` (`caHostID`, `caCertificateID`) VALUES (1, 1)',
    'INSERT INTO `groupCertificateAssoc` (`gcaGroupID`, `gcaCertificateID`) VALUES (1, 2)',
    'INSERT INTO `bundleAssoc` (`baHostID`, `baBundleID`) VALUES (1, 1)',
    'INSERT INTO `groupBundleAssoc` (`gbaGroupID`, `gbaBundleID`) VALUES (1, 3)',
    'INSERT INTO `hardwareModelBundleAssoc` (`hmbaModelID`, `hmbaBundleID`) VALUES (1, 2)'
];
foreach ($grants as $sql) {
    $pdo->exec($sql);
}
$got = json_decode($run($with, 'resolve')['body'], true);
$mine = (array)($got[1] ?? []);
sort($mine);
$t->check(
    'a host gets its own, group, bundle and model certificates once each: ' . json_encode($got),
    [1, 2, 3, 4] === $mine
);
$t->check('a member gets those of the group: ' . json_encode($got[2] ?? null), [2, 1] === ($got[2] ?? null));
$t->check('a host with nothing gets an empty list', [] === ($got[3] ?? null));

// The tabs: buttons for a user with the right, and the reason for one without it.
foreach (['tab.host', 'tab.group', 'tab.bundle'] as $tab) {
    $can = $run($with, $tab)['body'];
    $cannot = $run($without, $tab)['body'];
    $t->check("$tab: a user with the right can add", false !== strpos($can, '-send"') && false === strpos($can, '-locked="1"'));
    $t->check(
        "$tab: for a user without it the buttons are off, with the reason: " . substr(strip_tags($cannot), 0, 300),
        false !== strpos($cannot, 'data-add-locked="1"') && false !== strpos($cannot, 'data-remove-locked="1"')
            && false !== strpos($cannot, 'This needs the right to edit client certificates.')
    );
}
$cannot = $run($without, 'tab.hostBundles')['body'];
$t->check(
    'the bundles that hold a certificate are named, with the reason: ' . substr(strip_tags($cannot), 0, 400),
    1 === preg_match('/certificate\.edit: [^<]*b1/', $cannot)
);
$t->check('a user with the right does not read that', 0 === preg_match('/certificate\.edit: /', $run($with, 'tab.hostBundles')['body']));
$names = json_decode($run($with, 'names')['body'], true);
$t->check('the delete question names the certificates: ' . json_encode($names), ['Alpha', 'Bravo', 'Charlie', 'Delta'] === ($names['host'] ?? null)
    && ['Alpha', 'Bravo'] === ($names['group'] ?? null) && ['Charlie'] === ($names['bundle'] ?? null)
    && ['Delta'] === ($names['hardwaremodel'] ?? null));
$t->check('the delete question counts the hosts: ' . json_encode($names['reached'] ?? null), 2 === ($names['reached'] ?? null));

// --- a restore is a grant ------------------------------------------------------------
$pdo->exec('DELETE FROM `bundleItems` WHERE `biBundleID` = 3');
$pdo->exec("INSERT INTO `bundleItems` (`biBundleID`, `biType`, `biItemID`) VALUES (3, 'certificate', 1)");
$seed = static function () use ($pdo, $grants) {
    foreach (['certificateAssoc', 'groupCertificateAssoc', 'bundleAssoc', 'groupBundleAssoc', 'hardwareModelBundleAssoc'] as $table) {
        $pdo->exec("TRUNCATE `$table`");
    }
    foreach ($grants as $sql) {
        $pdo->exec($sql);
    }
};
// [class, id, type in the bin, rows that the delete takes: sql => count]
$cases = [
    'host' => [
        'host/1', 'host', 1,
        [
            'SELECT COUNT(*) FROM `certificateAssoc` WHERE `caHostID` = 1' => 1,
            'SELECT COUNT(*) FROM `bundleAssoc` WHERE `baHostID` = 1' => 1
        ],
        'SELECT COUNT(*) FROM `hosts` WHERE `hostID` = 1'
    ],
    'group' => [
        'group/1', 'group', 1,
        [
            'SELECT COUNT(*) FROM `groupCertificateAssoc` WHERE `gcaGroupID` = 1' => 1,
            'SELECT COUNT(*) FROM `groupBundleAssoc` WHERE `gbaGroupID` = 1' => 1
        ],
        'SELECT COUNT(*) FROM `groups` WHERE `groupID` = 1'
    ],
    'bundle' => [
        'bundle/1', 'bundle', 1,
        ["SELECT COUNT(*) FROM `bundleItems` WHERE `biBundleID` = 1 AND `biType` = 'certificate'" => 1],
        'SELECT COUNT(*) FROM `bundles` WHERE `bID` = 1'
    ],
    'hardware model' => [
        'hardwaremodel/1', 'hardwaremodel', 1,
        ['SELECT COUNT(*) FROM `hardwareModelBundleAssoc` WHERE `hmbaModelID` = 1' => 1],
        'SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` = 1'
    ],
    'certificate' => [
        'certificate/1', 'certificate', 1,
        [
            'SELECT COUNT(*) FROM `certificateAssoc` WHERE `caCertificateID` = 1' => 1,
            "SELECT COUNT(*) FROM `bundleItems` WHERE `biType` = 'certificate' AND `biItemID` = 1" => 1
        ],
        'SELECT COUNT(*) FROM `certificates` WHERE `certID` = 1'
    ]
];
foreach ($cases as $label => list($path, $type, $id, $rows, $object)) {
    foreach (['certificate' === $type ? null : $without, $with] as $perms) {
        if (null === $perms) {
            continue;
        }
        $seed();
        $full = $perms === $with;
        $who = $full ? 'with certificate.edit' : 'without certificate.edit';
        $r = $call($with, 'DELETE', $path);
        $t->check("$label: deleted ({$r['status']} $who)", 2 === intdiv($r['status'], 100) && 0 === $count($object));
        $r = $run($perms, 'restore', ['remitems' => [$entry($type, $id)]]);
        $t->check("$label $who: restored ({$r['status']} " . substr(trim($r['body']), 0, 400) . ')', 1 === $count($object));
        foreach ($rows as $sql => $had) {
            $t->check("$label $who: " . ($full ? 'comes back: ' : 'is left out: ') . $sql, ($full ? $had : 0) === $count($sql));
        }
        if (!$full) {
            $t->check("$label: the answer says what it left out: " . substr(trim($r['body']), 0, 400), false !== stripos($r['body'], 'certificate'));
            // The next case starts from the full rows again.
            foreach (["INSERT IGNORE INTO `bundleItems` (`biBundleID`, `biType`, `biItemID`) VALUES (1, 'certificate', 3)"] as $sql) {
                $pdo->exec($sql);
            }
        }
    }
}

// --- site limits ---------------------------------------------------------------------
$seed();
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'north')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 1)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (10, 1), (10, 2)');
// Group 1 has host 2, outside the site. Group 2 has host 1 only.
$pdo->exec('TRUNCATE `groupMembers`');
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 1), (1, 2)');
$held = static function () use ($pdo) {
    return [
        $pdo->query('SELECT * FROM `certificateAssoc` ORDER BY `caID`')->fetchAll(\PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM `groupCertificateAssoc` ORDER BY `gcaID`')->fetchAll(\PDO::FETCH_ASSOC)
    ];
};
$before = $held();
$r = $call($with, 'POST', 'certificateassociation', ['hostID' => 2, 'certificateID' => 2]);
$t->check("a host outside the site gets no grant by API ({$r['status']})", 4 === intdiv($r['status'], 100) && $before === $held());
$r = $call($with, 'POST', 'groupcertificateassociation', ['groupID' => 1, 'certificateID' => 3]);
$t->check("a group with a member outside gets no grant by API ({$r['status']})", 4 === intdiv($r['status'], 100) && $before === $held());
$r = $run($with, 'page.host', ['confirmadd' => 1, 'additems' => [1, 2]]);
$t->check('the certificate page writes no host when one is outside: ' . trim($r['body']), false !== strpos($r['body'], 'REFUSED 404') && $before === $held());
$r = $run($with, 'page.group', ['confirmadd' => 1, 'additems' => [2, 1]]);
$t->check('the certificate page writes no group when one has a member outside: ' . trim($r['body']), false !== strpos($r['body'], 'REFUSED 403') && $before === $held());
$r = $run($with, 'group.remove', [], ['RULE_ID' => '1']);
$t->check('the group keeps a certificate a host outside has: ' . trim($r['body']), false !== strpos($r['body'], 'REFUSED 403') && $before === $held());
$r = $run($with, 'page.host', ['confirmadd' => 1, 'additems' => [1]]);
$t->check('a host inside the site takes the grant: ' . trim($r['body']), false !== strpos($r['body'], 'DONE'));
// Certificate 2 reaches host 2, outside, through group 1.
$before = $count('SELECT COUNT(*) FROM `certificates`');
$r = $call($with, 'DELETE', 'certificate/2');
$t->check("a certificate a group outside has is not deleted ({$r['status']})", 403 === $r['status'] && $before === $count('SELECT COUNT(*) FROM `certificates`'));
$pdo->exec('INSERT INTO `certificateAssoc` (`caHostID`, `caCertificateID`) VALUES (2, 4)');
$r = $call($with, 'DELETE', 'certificate/4');
$t->check("a certificate a host outside has is not deleted ({$r['status']})", 403 === $r['status'] && $before === $count('SELECT COUNT(*) FROM `certificates`'));
$got = json_decode($run($with, 'names')['body'], true);
$t->check('a bounded user counts their own hosts only: ' . json_encode($got['reached'] ?? null), 1 === ($got['reached'] ?? null));

$t->finish();
