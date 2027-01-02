<?php
/**
 * What the agent gets for client certificates, and what it reports (#4440,
 * ADR 0073).
 *
 * WHAT THIS PINS, against a real scratch database:
 *  - the module names of getGlobalModuleStatus() pair with the right
 *    settings, by position;
 *  - the state block: complete, by ID, before snapins and software; empty
 *    only when nothing is granted; no block when the module is off, when a
 *    certificate cannot be read, when a read fails, or above 256 KiB of DER;
 *    the task of the host still arrives, and the reason is logged once;
 *  - the revision moves when the list changes, and not otherwise;
 *  - each report case of ADR 0073, for the reporting host and system only;
 *  - a deleted host or certificate takes its results, and a restore does not
 *    bring them back;
 *  - the API reads results with certificate.view, writes none, and keeps a
 *    bounded user to their own hosts;
 *  - the host tab and the certificate page show them.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/certificate-state-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Agent\Seat;
use FOG\Agent\State;
use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Base\FOGPage;
use FOG\Items\Certificate;
use FOG\Items\Host;
use FOG\Items\User;
use FOG\Pages\CertificateManagement;
use FOG\Pages\HostManagement;
use FOG\Pages\RecycleBinManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    $action = (string)getenv('STATE_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('certificate-state');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    $asUser = static function () {
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', (string)getenv('SNAP_PERMS'))]);
        $_SESSION['_csrf_token'] = 'test-token';
    };
    // An agent request: no user, and the seat that the certificate bound.
    $asAgent = static function () {
        $Host = new Host((int)getenv('STATE_HOST'));
        Seat::load($Host, [
            'hostID' => (int)$Host->get('id'),
            'os' => (string)getenv('STATE_OS'),
            'fingerprint' => 'f',
            'notAfter' => null,
            'version' => '1',
            'updateState' => '',
            'checkin' => null
        ]);
        return $Host;
    };
    $faults = static function () {
        $text = '';
        foreach (glob(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR . '/faults-*.log') ?: [] as $file) {
            $text .= file_get_contents($file);
        }
        return substr_count($text, 'gets no list');
    };
    try {
        switch ($action) {
            case 'modules':
                $method = new \ReflectionMethod(FOGBase::class, 'getGlobalModuleStatus');
                $method->setAccessible(true);
                echo json_encode($method->invoke(null));
                break;
            case 'state':
                @mkdir(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR, 0700, true);
                $Host = $asAgent();
                $first = State::desired($Host);
                // The next poll of the same agent.
                $second = State::desired($Host);
                echo json_encode(['state' => $first, 'again' => $second['revision'], 'logged' => $faults()]);
                break;
            case 'report':
                $outcome = State::result($asAgent(), json_decode((string)getenv('STATE_BODY'), true));
                echo json_encode(['outcome' => $outcome]);
                break;
            case 'tab.host':
            case 'tab.certificate':
                $asUser();
                list($class, $item, $method) = 'tab.host' === $action
                    ? [HostManagement::class, new Host(1), 'hostCertificateResults']
                    : [CertificateManagement::class, new Certificate(1), 'getResultsList'];
                $page = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
                $obj = new \ReflectionProperty(FOGPage::class, 'obj');
                $obj->setAccessible(true);
                $obj->setValue($page, $item);
                $page->$method();
                break;
            case 'restore':
                $asUser();
                (new \ReflectionClass(RecycleBinManagement::class))
                    ->newInstanceWithoutConstructor()
                    ->recyclebinrestorePost();
                break;
        }
    } catch (\Throwable $e) {
        echo 'REFUSED ' . $e->getCode() . ' ' . $e->getMessage();
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP certificate state: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the certificate state requests did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if (empty($rel['enabled']) || is_string($rel['group'] ?? null) || 'certificateStatus' !== $rel['child']) {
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
foreach (\FOG\Auth\Authorization::coreRegistry() as $node => $actions) {
    foreach ($actions as $action) {
        $every[] = $node . '.' . $action;
    }
}
$all = implode(',', $every);

// The schema's own module steps, so the module row and the setting are the
// real ones.
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-named/gh4440-certificates-module.php' as $key => $value) {
    if ('run' === $key) {
        foreach ($value() as $sql) {
            $pdo->exec($sql);
        }
    }
}
$pdo->exec(
    'INSERT INTO `modules` (`name`, `short_name`, `description`) VALUES '
    . "('Task Reboot', 'taskreboot', ''), ('Snapin', 'snapinclient', ''), ('Software', 'software', '')"
);
$setting = $pdo->prepare(
    'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) '
    . "VALUES (?, '', ?, 'FOG Client') ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)"
);
$shorts = [
    'autologout' => 'AUTOLOGOFF', 'certificates' => 'CERTIFICATES', 'hostnamechanger' => 'HOSTNAMECHANGER',
    'hostregister' => 'HOSTREGISTER', 'powermanagement' => 'POWERMANAGEMENT', 'printermanager' => 'PRINTERMANAGER',
    'snapinclient' => 'SNAPIN', 'software' => 'SOFTWARE', 'taskreboot' => 'TASKREBOOT', 'usertracker' => 'USERTRACKER'
];
$switch = static function (array $on) use ($setting, $shorts) {
    foreach ($shorts as $short => $name) {
        $setting->execute(["FOG_CLIENT_{$name}_ENABLED", in_array($short, $on, true) ? '1' : '0']);
    }
};

$run = static function ($action, array $more = [], array $post = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', http_build_query($post), [
        'STATE_ACTION' => $action,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ] + $more, false);
};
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
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};

// --- the module names pair with the right settings ------------------------------------
$got = [];
foreach (array_keys($shorts) as $short) {
    $switch([$short]);
    $values = json_decode($run('modules')['body'], true);
    $got[$short] = array_keys(array_filter((array)$values));
    $t->check("only the setting of $short turns $short on: " . json_encode($got[$short]), [$short] === $got[$short]);
}
$switch(['certificates', 'taskreboot', 'software', 'snapinclient']);

// --- the fixtures ------------------------------------------------------------------------
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'alpha'), (2, 'beta')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'staff')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1)');
$pdo->exec("INSERT INTO `bundles` (`bID`, `bName`) VALUES (1, 'office')");
// The list reads bytes, not X.509, so a certificate here is any bytes.
$insert = $pdo->prepare(
    'INSERT INTO `certificates` (`certID`, `certName`, `certKind`, `certSha256`, `certDer`) VALUES (?, ?, ?, ?, ?)'
);
$der = [];
$sha = [];
$make = static function ($id, $bytes, $kind = 'root') use ($insert, &$der, &$sha) {
    $der[$id] = base64_encode($bytes);
    $sha[$id] = hash('sha256', $bytes);
    $insert->execute([$id, "CA $id", $kind, $sha[$id], $der[$id]]);
};
$make(1, 'one');
$make(2, 'two', 'intermediate');
$make(3, 'three');
$make(4, 'four');
$pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES (1, 'Queued'), (2, 'Checked In'), (3, 'In-Progress'), (4, 'Complete'), (5, 'Canceled')");
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`) VALUES (1, 'Deploy', 'download')");
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (1, 1, 1, 1)');

$state = static function ($host = 1) use ($run) {
    $body = $run('state', ['STATE_HOST' => (string)$host, 'STATE_OS' => 'linux'])['body'];
    $got = json_decode($body, true);

    return is_array($got) ? $got : ['state' => [], 'error' => substr($body, 0, 500)];
};
$ids = static function (array $got) {
    return array_column((array)($got['state']['certificates']['certificates'] ?? []), 'id');
};
$noBlock = static function ($label, array $got) use ($t) {
    $t->check(
        "$label: no block: " . substr(json_encode($got), 0, 400),
        isset($got['state']['capabilities']) && !array_key_exists('certificates', $got['state'])
    );
    $t->check("$label: the task still arrives", 1 === (int)($got['state']['task']['id'] ?? 0));
};

// --- the block -----------------------------------------------------------------------------
$got = $state();
$t->check(
    'nothing granted is an empty list: ' . substr(json_encode($got), 0, 400),
    [] === ($got['state']['certificates']['certificates'] ?? null)
);
$t->check(
    'certificates comes before software and snapin',
    ['taskreboot', 'certificates', 'software', 'snapin'] === ($got['state']['capabilities'] ?? null)
);
$emptyRevision = $got['state']['revision'] ?? '';

$pdo->exec('INSERT INTO `certificateAssoc` (`caHostID`, `caCertificateID`) VALUES (1, 3)');
$pdo->exec('INSERT INTO `groupCertificateAssoc` (`gcaGroupID`, `gcaCertificateID`) VALUES (1, 2)');
$pdo->exec("INSERT INTO `bundleItems` (`biBundleID`, `biType`, `biItemID`) VALUES (1, 'certificate', 1), (1, 'certificate', 3)");
$pdo->exec('INSERT INTO `bundleAssoc` (`baHostID`, `baBundleID`) VALUES (1, 1)');
$got = $state();
$want = [];
foreach ([1 => 'root', 2 => 'intermediate', 3 => 'root'] as $id => $kind) {
    $want[] = ['id' => $id, 'name' => "CA $id", 'kind' => $kind, 'sha256' => $sha[$id], 'der' => $der[$id]];
}
$t->check(
    'the block is each certificate once, by ID: ' . substr(json_encode($got), 0, 600),
    $want === ($got['state']['certificates']['certificates'] ?? null)
);
$keys = array_keys((array)($got['state'] ?? []));
$t->check(
    'the block comes before snapins and software: ' . json_encode($keys),
    array_search('certificates', $keys, true) < array_search('snapins', $keys, true)
        && array_search('certificates', $keys, true) < array_search('software', $keys, true)
);
$full = $got['state']['revision'] ?? '';
$t->check('the revision moves when the list changes', '' !== $full && $full !== $emptyRevision);
$t->check('the revision does not move when the list does not', $full === ($got['again'] ?? null));
// The same set through other rows is the same list.
$pdo->exec('DELETE FROM `certificateAssoc`');
$t->check('the same list from other grants keeps the revision', $full === ($state()['state']['revision'] ?? null));
$pdo->exec('DELETE FROM `bundleAssoc`');
$got = $state();
$t->check('a removed grant moves the revision', [2] === $ids($got) && $full !== $got['state']['revision']);
$pdo->exec('INSERT INTO `certificateAssoc` (`caHostID`, `caCertificateID`) VALUES (1, 3)');
$pdo->exec('INSERT INTO `bundleAssoc` (`baHostID`, `baBundleID`) VALUES (1, 1)');
$t->check('the list back again has its revision back', $full === ($state()['state']['revision'] ?? null));

// --- no block ------------------------------------------------------------------------------
$switch(['taskreboot', 'software', 'snapinclient']);
$got = $state();
$noBlock('module off for the server', $got);
$t->check('and no capability', !in_array('certificates', $got['state']['capabilities'], true));
$switch(['certificates', 'taskreboot', 'software', 'snapinclient']);
$module = $count("SELECT `id` FROM `modules` WHERE `short_name` = 'certificates'");
$pdo->exec("INSERT INTO `moduleStatusByHost` (`msHostID`, `msModuleID`, `msState`) VALUES (1, $module, 0)");
$noBlock('module off for the host', $state());
$pdo->exec('DELETE FROM `moduleStatusByHost`');

foreach (
    [
        'bytes that are not base64' => "`certDer` = '!!!'",
        'no bytes' => "`certDer` = ''",
        'a hash that does not fit' => "`certDer` = '" . base64_encode('other') . "'",
    ] as $label => $set
) {
    $pdo->exec("UPDATE `certificates` SET $set WHERE `certID` = 2");
    $got = $state();
    $noBlock("one certificate with $label", $got);
    $t->check("$label: the reason is logged once for two polls: " . json_encode($got['logged'] ?? null), 1 === ($got['logged'] ?? null));
    $pdo->prepare('UPDATE `certificates` SET `certDer` = ? WHERE `certID` = 2')->execute([$der[2]]);
}
$pdo->exec("INSERT INTO `bundleItems` (`biBundleID`, `biType`, `biItemID`) VALUES (1, 'certificate', 99)");
$noBlock('a bundle item with no certificate', $state());
$pdo->exec('DELETE FROM `bundleItems` WHERE `biItemID` = 99');
// The software block reads bundleItems too, and a failure there is its own.
$switch(['certificates', 'taskreboot']);
foreach (['certificates', 'certificateAssoc', 'groupCertificateAssoc', 'bundleItems'] as $table) {
    $pdo->exec("RENAME TABLE `$table` TO `{$table}Gone`");
    $noBlock("a read of $table fails", $state());
    $pdo->exec("RENAME TABLE `{$table}Gone` TO `$table`");
}
$switch(['certificates', 'taskreboot', 'software', 'snapinclient']);
$t->check('the list is back after the failures', [1, 2, 3] === $ids($state()));

// --- the limit -----------------------------------------------------------------------------
for ($id = 100; $id < 116; $id++) {
    $make($id, str_pad((string)$id, 16384, 'x'));
    $pdo->exec("INSERT INTO `certificateAssoc` (`caHostID`, `caCertificateID`) VALUES (2, $id)");
}
$got = $state(2);
$t->check('256 KiB of DER is sent: ' . count($ids($got)), 16 === count($ids($got)));
$make(116, 'y');
$pdo->exec('INSERT INTO `certificateAssoc` (`caHostID`, `caCertificateID`) VALUES (2, 116)');
$got = $state(2);
$t->check(
    'one byte more sends no block: ' . substr(json_encode($got), 0, 300),
    isset($got['state']['capabilities']) && !array_key_exists('certificates', $got['state'])
);

// --- the reports ---------------------------------------------------------------------------
$report = static function ($id, $status, $fingerprint, $details = '', $os = 'linux', $host = 1, array $more = []) use ($run) {
    return $run('report', [
        'STATE_HOST' => (string)$host,
        'STATE_OS' => $os,
        'STATE_BODY' => json_encode([
            'capability' => 'certificates',
            'status' => 'applied',
            'item' => ['id' => $id, 'status' => $status, 'sha256' => $fingerprint, 'details' => $details] + $more
        ])
    ])['body'];
};
$rows = static function () use ($pdo) {
    return $pdo->query(
        'SELECT `cstHostID`, `cstCertificateID`, `cstOS`, `cstStatus`, `cstReason` FROM `certificateStatus` '
        . 'ORDER BY `cstHostID`, `cstCertificateID`, `cstOS`'
    )->fetchAll(\PDO::FETCH_NUM);
};
$audits = static function () use ($pdo) {
    return $pdo->query("SELECT `alText` FROM `auditLog` WHERE `alType` = 'agent.result' ORDER BY `alID`")
        ->fetchAll(\PDO::FETCH_COLUMN);
};
$ok = static function ($body) {
    return false !== strpos($body, '"outcome"');
};
$r = $report(1, 'installed', strtoupper($sha[1]), 'ignored');
$t->check("installed is stored, with no reason: $r", $ok($r) && [[1, 1, 'linux', 'installed', '']] == $rows());
$r = $report(1, 'converged', $sha[1], '', 'windows');
$t->check("another system has its own result: $r", $ok($r) && 2 === count($rows()));
$before = count($audits());
$report(1, 'converged', $sha[1], '', 'windows');
$t->check('a converged report writes no audit line', $before === count($audits()));
$long = "line one\nline two \xF0\x9F\x98\x80 " . str_repeat('é', 400);
$r = $report(2, 'failed', $sha[2], $long);
$reason = (string)$pdo->query('SELECT `cstReason` FROM `certificateStatus` WHERE `cstCertificateID` = 2')->fetchColumn();
$t->check(
    'a failed report keeps one line of 255 characters: ' . mb_substr($reason, 0, 40),
    $ok($r) && 255 === mb_strlen($reason, 'UTF-8') && 0 === strpos($reason, 'line one line two')
);
$r = $report(2, 'unsupported', $sha[2], '<script>x</script>');
$t->check('the next report replaces the result', 3 === count($rows()) && $ok($r));

$before = $rows();
$r = $report(4, 'installed', $sha[4]);
$t->check("a certificate that is not the host's is refused: $r", false !== strpos($r, 'REFUSED 404') && $before == $rows());
$r = $report(1, 'installed', $sha[2]);
$t->check("another fingerprint is refused: $r", false !== strpos($r, 'REFUSED 404') && $before == $rows());
$r = $report(1, 'removed', $sha[2]);
$t->check("removed with another fingerprint removes nothing: $r", $ok($r) && $before == $rows());
$r = $report(1, 'bogus', $sha[1]);
$t->check("an unknown status is refused: $r", false !== strpos($r, 'REFUSED 400') && $before == $rows());
foreach (['removed', 'held'] as $status) {
    $n = count($audits());
    $r = $report(4, $status, '<b>' . $sha[4], 'why');
    $all_ = $audits();
    $t->check(
        "$status for an unknown certificate is answered ok and stored nowhere: $r",
        $ok($r) && $before == $rows() && $n + 1 === count($all_) && false === strpos((string)end($all_), '<')
    );
}
$r = $report(9999, 'removed', 'abc');
$t->check("removed for a certificate that is gone is answered ok: $r", $ok($r) && $before == $rows());

// Host 2 has no grant of certificate 1 and no result: its report touches nothing.
$r = $report(1, 'installed', $sha[1], '', 'linux', 2, ['hostID' => 1, 'host_id' => 1]);
$t->check("a host reports only for itself: $r", false !== strpos($r, 'REFUSED 404') && $before == $rows());
$r = $report(1, 'removed', $sha[1], '', 'linux', 2);
$t->check('and cannot remove the result of another host', $ok($r) && $before == $rows());

// Certificate 1 leaves the list. Its result row still takes reports.
$pdo->exec('DELETE FROM `bundleItems` WHERE `biItemID` = 1');
$r = $report(1, 'held', $sha[1], 'the server did not answer');
$t->check(
    "held is stored for a certificate with a result row: $r",
    [1, 1, 'linux', 'held', 'the server did not answer'] == $rows()[0]
);
$r = $report(1, 'removed', $sha[1]);
$t->check(
    "removed deletes the row of this system only: $r",
    $ok($r) && 0 === $count("SELECT COUNT(*) FROM `certificateStatus` WHERE `cstCertificateID` = 1 AND `cstOS` = 'linux'")
        && 1 === $count("SELECT COUNT(*) FROM `certificateStatus` WHERE `cstCertificateID` = 1 AND `cstOS` = 'windows'")
);

// --- the pages -------------------------------------------------------------------------------
$report(3, 'failed', $sha[3], '<img src=x>');
$page = $run('tab.host', ['SNAP_PERMS' => $all])['body'];
$t->check(
    'the host tab names the certificates and where they come from: ' . substr(strip_tags($page), 0, 600),
    false !== strpos($page, 'CA 2') && false !== strpos($page, 'staff') && false !== strpos($page, 'office')
        && false !== strpos($page, 'This host') && false !== strpos($page, 'Not granted')
);
$t->check('a reason is text, not markup', false !== strpos($page, '&lt;img src=x&gt;') && false === strpos($page, '<img src=x>'));
$t->check('no warning while the list goes', false === strpos($page, 'alert-warning'));
$pdo->exec("UPDATE `certificates` SET `certDer` = '!!!' WHERE `certID` = 2");
$page = $run('tab.host', ['SNAP_PERMS' => $all])['body'];
$t->check('the tab says why there is no list', false !== strpos($page, 'Certificate 2 cannot be read.'));
$pdo->prepare('UPDATE `certificates` SET `certDer` = ? WHERE `certID` = 2')->execute([$der[2]]);
for ($id = 100; $id < 117; $id++) {
    $pdo->exec("INSERT INTO `certificateAssoc` (`caHostID`, `caCertificateID`) VALUES (1, $id)");
}
$page = $run('tab.host', ['SNAP_PERMS' => $all])['body'];
$t->check('the tab says when the list is over the limit', false !== strpos($page, 'The limit is 262144 bytes'));
$pdo->exec('DELETE FROM `certificateAssoc` WHERE `caHostID` = 1 AND `caCertificateID` >= 100');
$without = implode(',', array_diff($every, ['certificate.view']));
$t->check('the card needs certificate.view', '' === trim($run('tab.host', ['SNAP_PERMS' => $without])['body']));
$page = $run('tab.certificate', ['SNAP_PERMS' => $all])['body'];
$t->check('the certificate page shows the result of its host: ' . substr($page, 0, 300), false !== strpos($page, 'alpha'));
$page = $run('tab.certificate', ['SNAP_PERMS' => implode(',', array_diff($every, ['host.view']))])['body'];
$t->check('and not without host.view', false === strpos($page, 'alpha'));
$pdo->exec('RENAME TABLE `certificateStatus` TO `certificateStatusAway`');
$page = $run('tab.host', ['SNAP_PERMS' => $all])['body'];
$pdo->exec('RENAME TABLE `certificateStatusAway` TO `certificateStatus`');
$t->check('a failed read leaves the host page, with the reason', false !== strpos($page, 'could not read its database'));

// --- the API ---------------------------------------------------------------------------------
$r = $call($all, 'GET', 'certificatestatus');
$t->check("the results are read with certificate.view ({$r['status']})", 200 === $r['status'] && false !== strpos($r['body'], $sha[3]));
$r = $call($without, 'GET', 'certificatestatus');
$t->check("and not without it ({$r['status']})", 403 === $r['status']);
$before = $rows();
$first = $count('SELECT MIN(`cstID`) FROM `certificateStatus`');
foreach (
    [
        ['POST', 'certificatestatus', ['hostID' => 2, 'certificateID' => 3, 'status' => 'installed']],
        ['PUT', "certificatestatus/$first", ['status' => 'installed']],
        ['DELETE', "certificatestatus/$first", null],
        ['POST', 'certificatestatus/join', ['ids' => [$first]]]
    ] as list($method, $path, $body)
) {
    $r = $call($all, $method, $path, $body);
    $t->check("no client writes a result: $method $path ({$r['status']})", 4 === intdiv($r['status'], 100) && $before == $rows());
}
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'north')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 2)');
$r = $call($all, 'GET', 'certificatestatus');
$t->check("a bounded user reads no result of another site: {$r['body']}", 200 === $r['status'] && false === strpos($r['body'], $sha[3]));
$t->check('nor on the certificate page', false === strpos($run('tab.certificate', ['SNAP_PERMS' => $all])['body'], 'alpha'));
$pdo->exec('DELETE FROM `sites`');
$pdo->exec('DELETE FROM `siteUserMembers`');
$pdo->exec('DELETE FROM `siteHostMembers`');

// --- the deletes -------------------------------------------------------------------------------
$held = $count('SELECT COUNT(*) FROM `certificateStatus` WHERE `cstCertificateID` = 2');
$r = $call($all, 'DELETE', 'certificate/2');
$t->check(
    "a deleted certificate takes its results ({$r['status']})",
    1 === $held && 0 === $count('SELECT COUNT(*) FROM `certificateStatus` WHERE `cstCertificateID` = 2')
);
$entry = static function ($type, $id) use ($count) {
    return $count("SELECT `doID` FROM `deletedObjects` WHERE `doType` = '$type' AND `doObjectID` = $id ORDER BY `doID` DESC LIMIT 1");
};
$run('restore', ['SNAP_PERMS' => $all], ['remitems' => [$entry('certificate', 2)]]);
$t->check(
    'a restore brings the certificate back without results',
    1 === $count('SELECT COUNT(*) FROM `certificates` WHERE `certID` = 2')
        && 0 === $count('SELECT COUNT(*) FROM `certificateStatus` WHERE `cstCertificateID` = 2')
);
$held = $count('SELECT COUNT(*) FROM `certificateStatus` WHERE `cstHostID` = 1');
$r = $call($all, 'DELETE', 'host/1');
$t->check(
    "a deleted host takes its results ({$r['status']})",
    $held > 0 && 0 === $count('SELECT COUNT(*) FROM `certificateStatus` WHERE `cstHostID` = 1')
);
$r = $run('restore', ['SNAP_PERMS' => $all], ['remitems' => [$entry('host', 1)]]);
$t->check(
    'a restore brings the host back without results: ' . substr(trim($r['body']), 0, 300),
    1 === $count('SELECT COUNT(*) FROM `hosts` WHERE `hostID` = 1')
        && 0 === $count('SELECT COUNT(*) FROM `certificateStatus` WHERE `cstHostID` = 1')
);

$t->finish();
