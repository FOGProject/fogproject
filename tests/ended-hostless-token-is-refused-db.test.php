<?php
/**
 * A report with the boot token of an ended or deleted deploy acts on no other
 * task (#3877, #3898).
 *
 * THE BUG. A deploy to an unregistered computer reports with a boot token.
 * When that deploy was canceled, its token found no active task, and the
 * server went on to the host with that MAC. If the computer was registered in
 * the meantime, a late error marked the task of that host Failed, and a late
 * check-out marked it Complete. #3877 found the ended deploy by its row, so
 * the same happened when that row was deleted (#3898).
 *
 * Each request here is one php-cgi process that does what Pre_Stage1.php,
 * Post_Stage3.php, taskerror.php and progress.php do, with a real POST.
 *
 *  1. The token of an ended deploy: a check-in, a check-out, an error report
 *     and a progress report are refused, and nothing is written or notified.
 *  2. The same when the row of the ended deploy is deleted, when the token
 *     comes from another address, and when the read of the deploy fails.
 *  3. A check-out is not acknowledged for a finished deploy of the host. It
 *     is acknowledged for the token's own finished deploy.
 *  4. Unchanged: no token, a value that is no token, and the token of an
 *     active deploy.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/ended-hostless-token-is-refused-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\TaskHandling\TaskError;
use FOG\TaskHandling\TaskQueue;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP ended hostless token DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/no-rand-wait.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const MAC = '02:00:00:00:00:01';
const MAC2 = '02:00:00:00:00:02';
const HOST_TASK = 1;
const HOSTLESS_TASK = 2;

// One request of FOS: ?case=checkin, checkout, taskerror or progress.
if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('ended-hostless-token-child');
    $link = efdConnect((string)getenv('EHT_DB'));
    $link->exec("SET SESSION sql_mode = ''");
    efdBind($link, (string)getenv('EHT_DB'));
    /** Fails each read by a token, when EHT_FAIL asks for it. */
    class EhtDb extends PDODB
    {
        public function query($sql, $data = [], $paramvals = [])
        {
            if ('1' === getenv('EHT_FAIL')
                && false !== strpos($sql, '`taskTokenHash` = :hash')
            ) {
                return parent::query('SELECT `nothing` FROM `no_such_table`');
            }
            return parent::query($sql, $data, $paramvals);
        }
    }
    /** Writes the name of each notification to the log of the request. */
    class EhtNotes
    {
        public function notify($event, $data = [])
        {
            error_log('NOTIFIED ' . $event);
            return true;
        }
    }
    // Kept: a PDODB that is destroyed closes the connection they share.
    $bound = FogTestHarness::getStatic('FOGBase', 'DB');
    FogTestHarness::setStatic('FOGBase', 'DB', new EhtDb());
    FogTestHarness::setStatic('FOGBase', 'EventManager', new EhtNotes());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    // The node is at an address of this machine: online, unasked.
    FogTestHarness::setStatic('FOGBase', 'ips', ['10.9.0.1']);
    FogTestHarness::markVerdict();
    switch ($_GET['case']) {
        case 'checkin':
            (new TaskQueue())->checkIn();
            break;
        case 'checkout':
            TaskQueue::ackIfAlreadyComplete();
            (new TaskQueue())->checkout();
            break;
        case 'taskerror':
            new TaskError();
            break;
        case 'progress':
            // The whole script. Only its boot is done already, above.
            $boot = "require '../commons/base.inc.php';";
            $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/progress.php');
            if (1 !== substr_count($src, $boot)) {
                echo 'progress.php has no boot line to replace';
                exit;
            }
            eval('?>' . str_replace($boot, '', $src));
            break;
    }
    exit;
}

$pdo = efdBoot('endedtoken');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the late report cases did not run');
    $t->skip('no php-cgi binary');
}
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");

foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed', 7 => 'No Report'] as $id => $label) {
    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES ($id, '$label')");
}
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES (1, 'Deploy', 'bug', 'type=down')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
    . " `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmIsEnabled`)"
    . " VALUES (1, 'node1', 1, '1', '/images', '/images', '10.9.0.1', 'u', 'p', 10, '1')"
);
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`)'
    . " VALUES (1, 'image1', 'image1', 1, 9)"
);
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)');
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '" . MAC . "', '1')");

$raw = hash('sha256', 'the boot token');

// The registered host with its task, and the hostless deploy of its MAC.
$fresh = static function ($hostState, $hostlessState, array $hostless = [], array $host = []) use ($pdo, $raw) {
    foreach (['tasks', 'taskLog', 'auditLog', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'h1')");
    $common = ['taskTypeID' => 1, 'taskImageID' => 1, 'taskNFSGroupID' => 1, 'taskNFSMemberID' => 1];
    foreach ([
        $host + ['taskID' => HOST_TASK, 'taskName' => 'host', 'taskHostID' => 1, 'taskStateID' => $hostState],
        $hostless + [
            'taskID' => HOSTLESS_TASK, 'taskName' => 'hostless', 'taskHostID' => null, 'taskStateID' => $hostlessState,
            'taskMAC' => MAC, 'taskTokenHash' => hash('sha256', $raw)
        ]
    ] as $row) {
        $row += $common;
        $pdo->prepare(
            'INSERT INTO `tasks` (`' . implode('`, `', array_keys($row)) . '`)'
            . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
    }
};
// All that a report can write.
$stored = static function () use ($pdo) {
    $all = [];
    foreach (['tasks', 'taskLog', 'auditLog', 'hosts'] as $table) {
        $all[$table] = $pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
$fields = [
    'checkin' => ['type' => 'down'],
    'checkout' => ['type' => 'down'],
    'taskerror' => ['type' => 'error', 'text' => 'the disk is gone'],
    'progress' => ['status' => base64_encode(' 13.11GB@00:10@00:20@1G@2G@50')]
];
$ask = static function ($case, $token, $fail = '', $mac = MAC) use ($database, $fields) {
    $env = [
        'REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'EHT_DB' => $database, 'EHT_FAIL' => $fail
    ];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    $post = $fields[$case] + ['mac' => $mac] + ('' === $token ? [] : ['fogtoken' => $token]);
    $got = problemCgi(__FILE__, $case, $env, http_build_query($post));
    $got['body'] = trim($got['body']);
    preg_match_all('/NOTIFIED (\S+)/', $got['log'], $m);
    $got['notified'] = $m[1];
    return $got;
};
// The answer to each report when there is no active task.
$answers = static function ($mac = MAC) {
    $refused = 'No Active Task found for Host:  (' . $mac . ')';
    return ['checkin' => $refused, 'checkout' => $refused, 'taskerror' => '##', 'progress' => $refused];
};
$cases = array_keys($answers());
// The host's task waits for its own check-in, and runs for the other reports.
$hostState = ['checkin' => 1, 'checkout' => 3, 'taskerror' => 3, 'progress' => 3];

$refusal = static function ($what, $case, $fail = '', $mac = MAC) use ($t, $ask, $stored, $raw, $answers) {
    $before = $stored();
    $got = $ask($case, $raw, $fail, $mac);
    $t->check("$what: $case is refused ({$got['body']})", $answers($mac)[$case] === $got['body']);
    $t->check("$what: $case answers 200 ({$got['status']})", 200 === $got['status']);
    $after = $stored();
    foreach (array_keys($before) as $table) {
        $t->check("$what: $case leaves `$table` unchanged", $before[$table] === $after[$table]);
    }
    $t->check("$what: $case notifies nobody (" . implode(' ', $got['notified']) . ')', [] === $got['notified']);
};

// ------------------------------------------- 1. The token of an ended deploy

foreach ([5 => 'a canceled deploy', 4 => 'a deploy completed long ago', 6 => 'a failed deploy',
    7 => 'a deploy with no report'] as $state => $what) {
    foreach ($cases as $case) {
        $fresh($hostState[$case], $state);
        $refusal($what, $case);
    }
}

// ------------------- 2. A deleted deploy, another address, a read that fails

// The same host, by a second address.
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '" . MAC2 . "', '0')");
foreach ($cases as $case) {
    $fresh($hostState[$case], 5);
    $pdo->exec('DELETE FROM `tasks` WHERE `taskID` = ' . HOSTLESS_TASK);
    $refusal('a canceled deploy that was deleted', $case);

    $fresh($hostState[$case], $hostState[$case]);
    $refusal('the token of an active deploy from another address', $case, '', MAC2);

    // Active, so only the failed read can refuse it.
    $fresh($hostState[$case], $hostState[$case]);
    $refusal('the read of the active deploy fails', $case, '1');
}

// ----------------------------------------- 3. A check-out that is sent again

$now = FOGBase::niceDate()->format('Y-m-d H:i:s');
$fresh(4, 5, [], ['taskCheckIn' => $now, 'taskShutdown' => '1']);
$refusal('the host has just finished a deploy of its own', 'checkout');
$pdo->exec('DELETE FROM `tasks` WHERE `taskID` = ' . HOSTLESS_TASK);
$refusal('the same, and the deploy of the token was deleted', 'checkout');
$got = $ask('checkout', $raw);
$t->check('and its shutdown flag is not sent', !isset($got['headers']['x-fog-shutdown']));
$got = $ask('checkout', '');
$t->check("the host itself is acknowledged ({$got['body']})", '##' === $got['body']);
$t->check('with its shutdown flag', '1' === ($got['headers']['x-fog-shutdown'] ?? ''));

$fresh(3, 4, ['taskCheckIn' => $now]);
$before = $stored();
$got = $ask('checkout', $raw);
$t->check("the token's own finished deploy is acknowledged ({$got['body']})", '##' === $got['body']);
$t->check('and nothing is written', $before === $stored());

// The token's own deploy still runs, and the host finished one today.
$fresh(4, 3, [], ['taskCheckIn' => $now]);
$before = $stored()['tasks'];
$got = $ask('checkout', $raw);
$after = array_column($stored()['tasks'], null, 'taskID');
$t->check(
    "the check-out of an active deploy completes it ({$got['body']})",
    '##' === $got['body'] && '4' === (string)$after[HOSTLESS_TASK]['taskStateID']
);
$t->check(
    'and not the finished deploy of the host',
    array_column($before, null, 'taskID')[HOST_TASK] === $after[HOST_TASK]
);

// -------------------------------------------------------------- 4. Unchanged

// What each report does to the task it is about: the answer, the state and the
// percent it leaves, and the notification.
$does = [
    'checkin' => ['##@GO', '3', 0, []],
    'checkout' => ['##', '4', 100, ['HOST_IMAGE_COMPLETE']],
    'taskerror' => ['##', '6', 0, ['HOST_IMAGE_FAIL']],
    'progress' => ['', '3', 50, []]
];
$task = static function ($id) use ($stored) {
    return array_column($stored()['tasks'], null, 'taskID')[$id];
};
foreach ([
    ['no token', '', 5, HOST_TASK, HOSTLESS_TASK],
    ['a value that is no token', 'not-a-token', 5, HOST_TASK, HOSTLESS_TASK],
    ['the token of an active deploy', $raw, 0, HOSTLESS_TASK, HOST_TASK]
] as list($what, $token, $hostlessState, $mine, $theirs)) {
    foreach ($does as $case => list($answer, $state, $percent, $events)) {
        $fresh($hostState[$case], $hostlessState ?: $hostState[$case]);
        $before = $task($theirs);
        $got = $ask($case, $token);
        $t->check("$what: $case is answered ({$got['body']})", $answer === $got['body']);
        $row = $task($mine);
        $t->check(
            "$what: $case acts on its task: " . json_encode([$row['taskStateID'], $row['taskPCT']]),
            $state === (string)$row['taskStateID'] && $percent === (int)$row['taskPCT']
        );
        $t->check("$what: $case leaves the other task unchanged", $before === $task($theirs));
        $t->check(
            "$what: $case notifies as before (" . implode(' ', $got['notified']) . ')',
            $events === array_values(array_intersect($got['notified'], ['HOST_IMAGE_COMPLETE', 'HOST_IMAGE_FAIL']))
        );
    }
}

$t->finish();
