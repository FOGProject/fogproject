<?php
/**
 * Storage Sync -> Overview: the request of a Sync now, and the storage nodes
 * that each user sees, against a scratch database (#3848, #3864).
 *
 * The dialog posts item, path and nodes[<node ID>] = <source ID> to
 * ?node=syncpath&sub=syncnow. This test sends that through the REAL dispatch,
 * with the REAL permission, scope and CSRF gates, in a php-cgi child for each
 * request. A plugin that limits the storage nodes is a listener on the scope
 * events, as a real one.
 *
 * THE RISK. The request makes a service replace files on storage nodes. One
 * that the user may not make, or that is not what the dialog showed, must
 * write no row. A row must never be there without its audit row. A user whom a
 * plugin limits must not read the name of another node, and must not reach one.
 *
 *  - who asks: view only, edit, a node or an item out of scope, no CSRF token,
 *    a wrong one, and a GET;
 *  - two at once: two people start the same node, and two start different ones;
 *  - the item is edited, disabled or deleted, or a node is disabled or gets
 *    another source, while the dialog is open. Replicate off changes nothing;
 *  - an error: a write that fails after the first row, and an audit log that
 *    cannot be written;
 *  - edge input: no node, the same node twice, an ID that is not a number, a
 *    built-in item, a snapin ID, an item with no storage group, 200 nodes, and
 *    a name and a message with <;
 *  - the scope: the list, the filters, the tiles, the table, the dialog and
 *    the answers.
 *
 * FOG_TEST_SERIAL: it holds a row lock in one connection until two others wait
 * for it.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi. It skips
 * without them. It makes its own scratch database, fog_editfield_syncnow_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/syncpath-sync-now-page-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP syncpath sync now page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// One request, in a php-cgi child: ?case=<base64 JSON>.
if (isset($_GET['case'])) {
    $case = (array)json_decode((string)base64_decode((string)$_GET['case']), true);
    $post = 'POST' === $_SERVER['REQUEST_METHOD'];
    FogTestHarness::boot('syncpath-sync-now-page-db-child');
    $pdo = efdConnect($case['database']);
    $pdo->exec("SET SESSION sql_mode = ''");
    efdBind($pdo, $case['database']);
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $post ? 'POST' : 'GET');
    FogTestHarness::setStatic('FOGBase', 'post', $post);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    // The settings of the scratch database, not a cache file of this machine.
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User($case['user']));
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [$case['user'] => $case['perms']]);
    $hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
    // A plugin that hides storage nodes, and one item.
    if ($case['hidden'] && 'list' !== $case['scope']) {
        $hooks->register('OBJECT_SCOPE_CHECK', static function ($arguments) use ($case) {
            if ('storagenode' === $arguments['node'] && in_array((int)$arguments['id'], $case['hidden'], true)) {
                $arguments['allowed'] = false;
            }
        });
    }
    if ($case['hidden']) {
        $hooks->register('API_SCOPE_WHERE', static function ($arguments) use ($case) {
            if ('storagenode' === $arguments['classname']) {
                $arguments['where'] = 'broken' === $case['scope']
                    ? '`noSuchColumn` = 1'
                    : $arguments['idExpr'] . ' NOT IN (' . implode(',', $case['hidden']) . ')';
            }
        });
    }
    if ($case['hiddenItem']) {
        $hooks->register('OBJECT_SCOPE_CHECK', static function ($arguments) use ($case) {
            if ('syncpath' === $arguments['node'] && $case['hiddenItem'] === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        });
    }
    unset($_GET['case'], $GLOBALS['id'], $GLOBALS['tab']);
    $_GET += ['node' => 'syncpath', 'sub' => $case['sub']];
    $GLOBALS['node'] = 'syncpath';
    $GLOBALS['sub'] = $case['sub'];
    session_save_path(sys_get_temp_dir());
    @session_start();
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'snp-token';
    register_shutdown_function('session_destroy');
    FogTestHarness::markVerdict();
    (new \FOG\Base\FOGPageManager())->render();
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the Sync now requests did not run');
    echo "SKIP syncpath sync now page DB: no php-cgi binary\n";
    exit(0);
}

$pdo = efdBoot('syncnow');
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");
ini_set('error_log', '/dev/null');
$database = 'fog_editfield_syncnow_' . getmypid();
$t = new FogChecks();

const SNP_VIEW = ['syncpath.view'];
const SNP_EDIT = ['syncpath.view', 'syncpath.edit'];
const SNP_CHANGED = 'The item or its storage nodes changed. Look at the list again.';
const SNP_HIDDEN = 'A storage node that you cannot see';
// What the plugin hides: the master of group 2, and a second record of node 7.
const SNP_SECRET = [4, 8];

$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'second', 'x')");
/** Puts the world back. */
$seed = static function () use ($pdo) {
    efdClear($pdo, ['syncPaths', 'syncPathGroupAssoc', 'syncStates', 'syncNow', 'snapins', 'nfsGroups', 'nfsGroupMembers', 'auditLog', 'globalSettings']);
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'Default'), (2, 'Branch')");
    // Nodes 7 and 8 are two records of one place.
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmIsExternal`, `ngmHostname`, `ngmFTPPath`) VALUES'
        . " (1, 'A', 1, '1', '1', 0, '10.0.0.1', '/images'), (2, 'B', 1, '0', '1', 0, '10.0.0.2', '/images'),"
        . " (3, 'C <i>', 1, '0', '1', 0, '10.0.0.3', '/images'), (4, 'secret-D', 2, '1', '1', 0, '10.0.0.4', '/images'),"
        . " (5, 'E', 2, '0', '1', 0, '10.0.0.5', '/images'), (7, 'I', 1, '0', '1', 0, '10.0.0.7', '/images'),"
        . " (8, 'secret-J', 1, '0', '1', 0, '10.0.0.7', '/images')"
    );
    $pdo->exec(
        'INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`, `spIsEnabled`, `spToReplicate`) VALUES'
        . " (1, 'Scripts', 'postdownloadscripts', 1, 1), (2, 'Tools', 'tools', 1, 1), (3, 'Hand', 'hand', 1, 0), (5, 'Alone', 'alone', 1, 1)"
    );
    $pdo->exec('INSERT INTO `syncPathGroupAssoc` (`spgaSyncPathID`, `spgaStorageGroupID`, `spgaPrimary`) VALUES (1, 1, 1), (2, 1, 1), (2, 2, 0), (3, 1, 1)');
    $pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (9, 'snap', 'a.msi')");
    $pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('SYNCREPLICATORGLOBALENABLED', '1'), ('SYNCREPLICATORSYNCPATHSENABLED', '1')");
};
/** The rows of syncNow, as "item:node from source state by". */
$rows = static function () use ($pdo) {
    return $pdo->query(
        "SELECT CONCAT(`snItemID`, ':', `snNodeID`, ' from ', `snSourceID`, ' ', `snState`, ' ', `snBy`) FROM `syncNow` ORDER BY `snItemID`, `snNodeID`"
    )->fetchAll(\PDO::FETCH_COLUMN);
};
/** The audit rows of the requests, and empties the log. */
$audits = static function () use ($pdo) {
    $out = $pdo->query("SELECT * FROM `auditLog` WHERE `alType` = 'syncpath.syncnow.requested' ORDER BY `alID`")->fetchAll(\PDO::FETCH_ASSOC);
    $pdo->exec('DELETE FROM `auditLog`');
    return $out;
};

/** Starts one request, and returns what $answer() reads. */
$start = static function ($method, $sub, array $case, $query, $body) use ($database) {
    $case += ['database' => $database, 'sub' => $sub, 'user' => 1, 'perms' => SNP_EDIT, 'hidden' => [], 'hiddenItem' => 0, 'scope' => ''];
    $pipes = [];
    $process = proc_open(
        array_merge([problemCgiBinary(), '-q', '-d', 'display_errors=0', '-d', 'log_errors=0'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => $method,
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => (string)strlen($body),
            'QUERY_STRING' => 'case=' . rawurlencode(base64_encode((string)json_encode($case))) . '&' . $query,
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
        ] + array_filter(['FOG_TEST_USER' => getenv('FOG_TEST_USER'), 'FOG_TEST_PASS' => getenv('FOG_TEST_PASS')], 'is_string')
    );
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    return [$process, $pipes[1]];
};
/** The answer of a request: [status, body as an array, body as text]. */
$answer = static function (array $run) {
    $out = (string)stream_get_contents($run[1]);
    fclose($run[1]);
    proc_close($run[0]);
    $parts = preg_split("/\r?\n\r?\n/", $out, 2);
    $code = preg_match('/^Status: (\d+)/mi', $parts[0], $m) ? (int)$m[1] : 200;
    $body = (string)($parts[1] ?? '');
    return [$code, (array)json_decode($body, true), $body];
};
/** The request of the dialog. $nodes: [nodeID => sourceID]. */
$ask = static function ($item, array $nodes, array $case = [], $path = 'tools', $token = 'snp-token') use ($start) {
    return $start('POST', 'syncnow', $case, '', http_build_query(['item' => $item, 'path' => $path, 'nodes' => $nodes, '_csrf' => $token]));
};
/** One GET of the page. */
$get = static function ($sub, array $case = [], $query = 'item=2&kind=syncpath') use ($start, $answer) {
    return $answer($start('GET', $sub, $case, $query, ''));
};
$show = static function (array $got) {
    return json_encode(array_slice($got, 0, 2));
};

// ------------------------------------------------------------------ who asks

$seed();
// At the same time: none of them writes.
$refused = [
    'syncpath.view only' => $ask(2, [2 => 1], ['perms' => SNP_VIEW]),
    'every right but syncpath.edit' => $ask(2, [2 => 1], ['perms' => ['syncpath.view', 'syncpath.create', 'syncpath.delete', 'storagenode.edit', 'snapin.edit']]),
    'no CSRF token' => $ask(2, [2 => 1], [], 'tools', ''),
    'a wrong CSRF token' => $ask(2, [2 => 1], [], 'tools', 'other')
];
foreach ($refused as $who => $run) {
    $got = $answer($run);
    $t->check("$who: 403 (" . $show($got) . ')', 403 === $got[0]);
}
$t->check('a refused request writes no row', [] === $rows());
$t->check(
    'the refusals of the permission are in the audit log',
    2 === (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alOutcome` = 'denied' AND `alPermission` = 'syncpath.edit'")->fetchColumn()
);
$got = $get('syncnow', [], 'item=2&path=tools&nodes[2]=1&_csrf=snp-token');
$t->check('a GET: 405, and no row (' . $show($got) . ')', 405 === $got[0] && [] === $rows());

$seed();
$got = $answer($ask(2, [2 => 1, 5 => 4], ['user' => 2]));
$t->check('syncpath.edit: ' . $show($got), 202 === $got[0]);
$t->check('one row for each node, with its source and the user: ' . json_encode($rows()), ['2:2 from 1 waiting second', '2:5 from 4 waiting second'] === $rows());
$t->check('the answer names the nodes that wait, in the order of the dialog', 'These storage nodes wait for the copy now: E, B.' === ($got[1]['msg'] ?? ''));
$log = $audits();
$t->check(
    'one audit row: the user, the item, the folder and the nodes: ' . json_encode($log),
    1 === count($log) && 'second' === $log[0]['alCreatedBy'] && 'allowed' === $log[0]['alOutcome']
    && ['syncpath', 2, 'Tools', 'syncpath.edit', 2] === [
        $log[0]['alSubjectType'], (int)$log[0]['alSubjectID'], $log[0]['alSubjectLabel'], $log[0]['alPermission'], (int)$log[0]['alAffectedCount']
    ] && 'Sync now of the folder tools. Nodes: E, B. Already active: none.' === $log[0]['alText']
);
$got = $answer($ask(2, [2 => 1, 3 => 1]));
$t->check(
    'a second person: the node that is active stays as it is, and the answer says so: ' . $show($got),
    202 === $got[0] && ['2:2 from 1 waiting second', '2:3 from 1 waiting field-tester', '2:5 from 4 waiting second'] === $rows()
    && 'These storage nodes wait for the copy now: C <i>. A Sync now already runs on: B.' === $got[1]['msg']
);
$log = $audits();
$t->check('the audit row tells them apart', 'Sync now of the folder tools. Nodes: C <i>. Already active: B.' === $log[0]['alText'] && 1 === (int)$log[0]['alAffectedCount']);

// ------------------------------------------------------- what the dialog showed

// [SQL while the dialog is open, item, path, status, sentence]
$changes = [
    'the path is edited' => ["UPDATE `syncPaths` SET `spPath` = 'other' WHERE `spID` = 2", 409, SNP_CHANGED],
    'the item is disabled' => ['UPDATE `syncPaths` SET `spIsEnabled` = 0 WHERE `spID` = 2', 409, 'The sync item is disabled.'],
    'the item is deleted' => ['DELETE FROM `syncPaths` WHERE `spID` = 2', 404, 'The sync item does not exist any more.'],
    'a node is disabled' => ["UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 3", 409, 'C <i>: The node is disabled.'],
    'a node is deleted' => ['DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 3', 409, SNP_CHANGED],
    'a node gets another source' => ["UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = IF(`ngmID` = 7, '1', '0') WHERE `ngmGroupID` = 1", 409, SNP_CHANGED],
    'Storage Sync is turned off' => ["UPDATE `globalSettings` SET `settingValue` = '0' WHERE `settingKey` = 'SYNCREPLICATORGLOBALENABLED'", 409, 'turned off in FOG Settings'],
    'the copy of sync items is turned off' => ["UPDATE `globalSettings` SET `settingValue` = '0' WHERE `settingKey` = 'SYNCREPLICATORSYNCPATHSENABLED'", 409, 'turned off in FOG Settings']
];
foreach ($changes as $what => list($sql, $status, $sentence)) {
    $seed();
    $pdo->exec($sql);
    // Node 2 is good each time. One bad node refuses them all.
    $got = $answer($ask(2, [2 => 1, 3 => 1]));
    $t->check("$what: $status (" . $show($got) . ')', $status === $got[0] && false !== strpos((string)($got[1]['error'] ?? ''), $sentence));
    $t->check("$what: no row", [] === $rows());
    $log = $audits();
    $t->check(
        "$what: the refusal is recorded, with the reason, the folder and the nodes: " . json_encode(array_column($log, 'alText')),
        1 === count($log) && 'failed' === $log[0]['alOutcome'] && false !== strpos($log[0]['alText'], $sentence)
        && false !== strpos($log[0]['alText'], 'Folder tools, nodes: 2, 3') && 0 === (int)$log[0]['alAffectedCount']
    );
}
$seed();
$pdo->exec('UPDATE `syncPaths` SET `spToReplicate` = 0 WHERE `spID` = 2');
$t->check('Replicate is turned off meanwhile: the copy is asked for', 202 === $answer($ask(2, [2 => 1]))[0]);
$t->check('an item with Replicate off: the copy is asked for', 202 === $answer($ask(3, [2 => 1], [], 'hand'))[0] && 2 === count($rows()));

// ------------------------------------------------------------------- two at once

/** Waits until two connections wait to write syncNow. */
$waiting = static function () use ($pdo, $database) {
    for ($i = 0; $i < 200; $i++) {
        usleep(50000);
        $found = 0;
        foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $found += (int)($database === $row['db'] && 1 === preg_match('/^\s*INSERT\b.*`syncNow`/is', (string)$row['Info']));
        }
        if ($found > 1) {
            return true;
        }
    }
    return false;
};
$lock = efdConnect($database);
foreach (
    [
        'the same node' => [[2 => 1], [2 => 1], 1],
        'different nodes' => [[2 => 1, 3 => 1], [2 => 1, 5 => 4], 3]
    ] as $what => list($first, $second, $want)
) {
    $seed();
    // Both wait for this row, so both are inside their transaction.
    $lock->beginTransaction();
    $lock->exec("INSERT INTO `syncNow` (`snItemID`, `snNodeID`, `snSourceID`, `snPath`, `snState`, `snBy`, `snTime`, `snSeen`) VALUES (2, 2, 1, 'tools', 'waiting', 'x', NOW(), NOW())");
    $runs = [$ask(2, $first), $ask(2, $second, ['user' => 2])];
    $both = $waiting();
    $lock->rollBack();
    $got = [$answer($runs[0]), $answer($runs[1])];
    $t->check("two people start $what: both waited", $both);
    $t->check("two people start $what: one row for each node: " . json_encode($rows()), $want === count($rows()));
    $already = preg_grep('/A Sync now already runs on: B\.$/', [$got[0][1]['msg'] ?? '', $got[1][1]['msg'] ?? '']);
    $t->check(
        "two people start $what: both are taken, and one reads that B already runs: " . json_encode(array_map($show, $got)),
        [202, 202] === array_column($got, 0) && 1 === count($already)
    );
    $t->check("two people start $what: one audit row each", 2 === count($audits()));
}
$lock = null;

// ------------------------------------------------------------------- an error

$seed();
$pdo->exec(
    'CREATE TRIGGER `snp_row` BEFORE INSERT ON `syncNow` FOR EACH ROW'
    . " IF NEW.`snNodeID` = 3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'disk full'; END IF"
);
$got = $answer($ask(2, [2 => 1, 3 => 1]));
$t->check('the write fails after the first row: 500, with no statement in the answer: ' . $show($got), 500 === $got[0] && false === strpos($got[2], 'disk full'));
$t->check('... and no row stays', [] === $rows());
$log = $audits();
$t->check('... and the failure is recorded: ' . json_encode(array_column($log, 'alText')), ['failed'] === array_column($log, 'alOutcome') && false !== strpos($log[0]['alText'], 'disk full'));
$pdo->exec('DROP TRIGGER `snp_row`');
$pdo->exec(
    'CREATE TRIGGER `snp_audit` BEFORE INSERT ON `auditLog` FOR EACH ROW'
    . " IF NEW.`alType` = 'syncpath.syncnow.requested' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no log'; END IF"
);
$got = $answer($ask(2, [2 => 1]));
$t->check(
    'the audit log cannot be written: nothing is asked for: ' . $show($got),
    500 === $got[0] && 'The audit log could not be written. Nothing was asked for.' === $got[1]['error'] && [] === $rows()
);
$pdo->exec('DROP TRIGGER `snp_audit`');

// ------------------------------------------------------------------- edge input

$seed();
$body = static function ($fields) use ($start) {
    return $start('POST', 'syncnow', [], '', $fields . '&_csrf=snp-token');
};
$runs = [
    'no node' => [$body('item=2&path=tools'), 400],
    'no item' => [$body('path=tools&nodes[2]=1'), 400],
    'an item that is not a number' => [$body('item=2x&path=tools&nodes[2]=1'), 400],
    'a node ID that is not a number' => [$body('item=2&path=tools&nodes[2]=1&nodes[x]=1'), 400],
    'node ID 0' => [$body('item=2&path=tools&nodes[2]=1&nodes[0]=1'), 400],
    'the same node in another spelling' => [$body('item=2&path=tools&nodes[2]=1&nodes[02]=1'), 400],
    'a source that is not a number' => [$body('item=2&path=tools&nodes[2]=A'), 400],
    'a source that is a list' => [$body('item=2&path=tools&nodes[2][]=1'), 400],
    'nodes that is no list' => [$body('item=2&path=tools&nodes=2'), 400],
    'no path' => [$body('item=2&nodes[2]=1'), 409],
    // The boot-time trim must not make it the path of the item.
    'a path with a space' => [$body('item=2&path=tools%20&nodes[2]=1'), 409],
    'a node that does not exist' => [$body('item=2&path=tools&nodes[99]=1'), 409],
    'the source itself' => [$body('item=2&path=tools&nodes[1]=0'), 409],
    'a built-in item' => [$body('item=1&path=postdownloadscripts&nodes[2]=1'), 409],
    'a snapin ID' => [$body('item=9&path=a.msi&nodes[2]=1'), 404]
];
foreach ($runs as $what => list($run, $status)) {
    $got = $answer($run);
    $t->check("$what: $status with a sentence (" . $show($got) . ')', $status === $got[0] && '' !== (string)($got[1]['error'] ?? ''));
}
$t->check('none of them wrote a row', [] === $rows());
$log = $audits();
$t->check('each refusal is recorded', count($runs) === count($log) && ['failed'] === array_values(array_unique(array_column($log, 'alOutcome'))));

$got = $answer($body('item=2&path=tools&nodes[2]=1&nodes[2]=1'));
$t->check('the same node twice: one row: ' . $show($got), 202 === $got[0] && 1 === count($rows()));
$got = $answer($ask(5, [2 => 1, 5 => 4], [], 'alone'));
$t->check(
    'an item with no storage group: each group still copies to its members: ' . $show($got),
    202 === $got[0] && ['5:2 from 1 waiting field-tester', '5:5 from 4 waiting field-tester'] === array_slice($rows(), 1)
);

$seed();
$values = [];
for ($i = 1; $i <= 200; $i++) {
    $values[] = '(' . (100 + $i) . ", 'n$i', 1, '0', '1', 0, '10.1.0.$i', '/images')";
}
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmIsExternal`, `ngmHostname`, `ngmFTPPath`) VALUES '
    . implode(',', $values)
);
$got = $answer($ask(2, array_fill_keys(range(101, 300), 1)));
$log = $audits();
$t->check('200 nodes: 200 rows and one audit row with each name', 202 === $got[0] && 200 === count($rows()) && 1 === count($log) && false !== strpos($log[0]['alText'], 'n200'));

// ------------------------------------------------------- the results on the page

$seed();
$pdo->exec("UPDATE `syncPaths` SET `spName` = 'Tools <b>' WHERE `spID` = 2");
$pdo->exec(
    'INSERT INTO `syncNow` (`snItemID`, `snNodeID`, `snSourceID`, `snPath`, `snState`, `snMessage`, `snBy`, `snTime`, `snSeen`, `snEnded`) VALUES'
    . " (2, 2, 1, 'tools', 'failed', 'no <space>', 'ann', NOW() - INTERVAL 5 MINUTE, NOW(), NOW()),"
    . " (2, 3, 1, 'tools', 'copying', '', 'ann', NOW() - INTERVAL 1 HOUR, NOW() - INTERVAL 11 MINUTE, NULL),"
    . " (2, 5, 4, 'tools', 'waiting', '', 'ann', NOW(), NOW() - INTERVAL 1 MINUTE, NULL),"
    . " (2, 7, 1, 'tools', 'copying', '', 'ann', NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 2 DAY, NULL)"
);
list($code, $data) = $get('getOverview', ['perms' => SNP_VIEW]);
$results = array_column($data['rows'] ?? [], 'syncNow', 'name');
$t->check('syncpath.view only: the results, and no plan', 200 === $code && true === $data['active'] && !isset($data['plan']) && 5 === count($results));
$t->check('a failed row has its message, as it is', ['failed', 'no <space>'] === [$results['B']['state'], $results['B']['message']]);
$t->check('11 minutes with no sign: the time of the last one. 1 minute: none', '' !== $results['C <i>']['lastSign'] && '' === $results['E']['lastSign'] && 'secret-D' === $results['E']['source']);
$t->check('a day with no sign: failed, and it says why', ['failed', false] === [$results['I']['state'], $results['I']['active']] && false !== strpos($results['I']['message'], '24 hours'));
$t->check('two records of one place show one result', $results['I'] === $results['secret-J']);
$data = $get('getOverview')[1];
$t->check('syncpath.edit: the plan too, with the name as it is', 'Tools <b>' === ($data['plan']['name'] ?? '') && ['secret-D', 'E', 'B', 'C <i>', 'I, secret-J'] === array_column($data['plan']['nodes'], 'name'));
$html = $get('overviewPane', ['perms' => SNP_VIEW])[2];
$t->check('the pane of a user who may only view has no button', false !== strpos($html, 'syncpath-overview-nodes') && false === strpos($html, 'syncpath-overview-syncnow'));
$t->check('the name is text in the pane', false !== strpos($html, 'Tools &lt;b&gt;') && false === strpos($html, 'Tools <b>'));

// ------------------------------------------------------- the scope of the nodes

$limited = ['hidden' => SNP_SECRET];
// No sign for more than 24 hours: the message is made at the read, and names the source.
$pdo->exec("UPDATE `syncNow` SET `snState` = 'copying', `snSeen` = NOW() - INTERVAL 25 HOUR WHERE `snNodeID` = 5");
$pdo->exec(
    'INSERT INTO `syncStates` (`ssKind`, `ssItemID`, `ssNodeID`, `ssState`, `ssLastCheck`, `ssLastChange`, `ssMessage`) VALUES'
    . " ('syncpath', 2, 2, 'insync', NOW(), NOW(), ''), ('syncpath', 2, 4, 'failed', NOW(), NOW(), 'Cannot connect to secret-D')"
);
$pages = [
    'overview' => 'itemtype=0', 'overviewPane' => 'item=2&kind=syncpath', 'getOverview' => 'item=2&kind=syncpath', 'getOverviewSyncItems' => 'search='
];
// overviewPane and getOverviewSyncItems have no node name for anyone. They are
// here so that a name that comes in later must obey the scope too.
foreach ($pages as $sub => $query) {
    $all = $get($sub, [], $query);
    $cut = $get($sub, $limited, $query);
    $t->check("$sub: a user whom a plugin limits reads no hidden name", 200 === $cut[0] && false === strpos($cut[2], 'secret-'));
    if ('overview' === $sub || 'getOverview' === $sub) {
        $t->check("$sub: everyone else reads it", false !== strpos($all[2], 'secret-D') && false === strpos($all[2], SNP_HIDDEN));
    }
}
$all = $get('getOverview')[1];
$cut = $get('getOverview', $limited)[1];
$t->check('the tiles count the nodes that the user can see: ' . json_encode([$cut['total'], $cut['problems']]), [6, 1, 4, 0] === [$all['total'], $all['problems'], $cut['total'], $cut['problems']]);
$badge = static function (array $case) use ($get) {
    return array_column($get('getOverviewSyncItems', $case, '')[1]['items'], 'problems', 'id')[2];
};
$t->check('and so does the badge of the list', 1 === $badge([]) && 0 === $badge($limited));
$t->check('a filter with a hidden node finds nothing', [] === $get('getOverviewSyncItems', $limited, 'storagenode=4')[1]['items'] && [] !== $get('getOverviewSyncItems', [], 'storagenode=4')[1]['items']);
$t->check('... and no row of an item', [] === $get('getOverview', $limited, 'item=2&kind=syncpath&storagenode=4')[1]['rows']);
$nodes = array_column($cut['plan']['nodes'], null, 'name');
$t->check(
    'the dialog has the visible nodes. The hidden source has no ID and no name: ' . json_encode($nodes),
    ['E', 'B', 'C <i>'] === array_keys($nodes) && [0, SNP_HIDDEN] === [$nodes['E']['source'], $nodes['E']['sourceName']]
);
$t->check(
    'a place with a hidden record is not offered: ' . json_encode($cut['plan']['refused']),
    ['I' => 'Its folder is also the folder of a storage node that you cannot see.', 'A' => 'This node is the source of the sync item.']
    == array_column($cut['plan']['refused'], 'reason', 'name')
);
$result = array_column($cut['rows'], 'syncNow', 'name')['E'];
$t->check(
    'a result does not name the hidden source: ' . json_encode($result),
    [SNP_HIDDEN, 'The sync service of ' . SNP_HIDDEN . ' did not answer for 24 hours.'] === [$result['source'], $result['message']]
);
$result = array_column($all['rows'], 'syncNow', 'name')['E'];
$t->check(
    '... and names it to everyone else: ' . json_encode($result),
    ['secret-D', 'The sync service of secret-D did not answer for 24 hours.'] === [$result['source'], $result['message']]
);
$t->check('a boundary that cannot be read hides every node', [] === $get('getOverview', ['hidden' => SNP_SECRET, 'scope' => 'broken'])[1]['rows']);

$seed();
$got = $answer($ask(2, [2 => 1, 4 => 1], $limited));
$t->check('a POST with a hidden node: 403, with no name and no row: ' . $show($got), 403 === $got[0] && false === strpos($got[2], 'secret') && [] === $rows());
$log = $audits();
$t->check('... and it is recorded: ' . json_encode(array_column($log, 'alText')), ['denied'] === array_column($log, 'alOutcome') && false !== strpos($log[0]['alText'], 'nodes: 2, 4'));
$got = $answer($ask(2, [2 => 1], ['hiddenItem' => 2]));
$t->check('a POST with an item out of scope: 403 and no row: ' . $show($got), 403 === $got[0] && [] === $rows() && ['denied'] === array_column($audits(), 'alOutcome'));
$t->check('... and its pane gives no plan, so the button stays off', !isset($get('getOverview', ['hiddenItem' => 2])[1]['plan']));
$t->check('... but the pane of another item does', isset($get('getOverview', ['hiddenItem' => 3])[1]['plan']));
$got = $answer($ask(2, [4 => 1], $limited + ['scope' => 'list']));
$t->check('a hidden node, for a plugin that answers for the lists only: 403 and no row: ' . $show($got), 403 === $got[0] && [] === $rows());
foreach (
    [
        'the real ID of a hidden source' => [[5 => 4], SNP_CHANGED],
        'a place with a hidden record' => [[7 => 1], 'I: Its folder is also the folder of a storage node that you cannot see.']
    ] as $what => list($nodes, $sentence)
) {
    $got = $answer($ask(2, $nodes, $limited));
    $t->check("$what: 409 and no row: " . $show($got), 409 === $got[0] && $sentence === $got[1]['error'] && [] === $rows());
}
$got = $answer($ask(2, [5 => 0], $limited));
$t->check(
    'a node with a hidden source: the row has the real source: ' . json_encode($rows()),
    202 === $got[0] && false === strpos($got[2], 'secret') && ['2:5 from 4 waiting field-tester'] === $rows()
);
$t->check('a user with no limit may not send 0 for a source', 409 === $answer($ask(2, [2 => 0]))[0]);

$t->finish();
