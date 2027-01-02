<?php
/**
 * A report of FOS gets an answer that FOS knows when the MACs fit two hosts,
 * and when a database read fails (#4547).
 *
 * THE BUG THIS GUARDS. service/secureboot.report.php and service/perftest.php
 * looked for the host with no error handling. The MACs of a computer can fit
 * two hosts equally well. The lookup then throws, and the page ended with an
 * uncaught error.
 *
 * What has to hold:
 *
 *   - a tie writes nothing, and the answer is the one for an unknown host. An
 *     enrollment from the boot menu has no task, and FOS sends the MACs of all
 *     cards. After ##unknownhost, FOS does not try to complete a task;
 *   - a failed read is never ##unknownhost or ##notasking. FOS would leave a
 *     scheduled task open and run it again at the next boot;
 *     The performance test says that the database could not be read;
 *   - status/hostgetkey.php gives no key for a tie;
 *   - the check-in of the FOG Client answers HTTP 200 and a word of the client:
 *     "ih" for a tie, "im" for no valid MAC, "db" for a failed write;
 *   - a page for a caller with no sign-in does not name the tied hosts. The
 *     error log does. The lookup of the host import keeps its text.
 *
 * Each case is a real request in a php-cgi child on a scratch database.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/secureboot-report-mac-tie-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
$file = (string)getenv('SB_TIE_CHILD');
if ('' !== $file) {
    // commons/init.php does this for a real request.
    $sub = (string)filter_input(INPUT_GET, 'sub');
    FogTestHarness::boot('secureboot-report-tie-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    if ('' !== (string)getenv('SB_TIE_FAIL')) {
        // Each statement that matches fails, as a real query error.
        $args = new \ReflectionProperty(ApiRouteSlowPdo::class, '_connArgs');
        $args->setAccessible(true);
        $link = new \ReflectionProperty(\FOG\Db\PDODB::class, '_link');
        $link->setAccessible(true);
        $link->setValue(null, new class(...$args->getValue($link->getValue())) extends ApiRouteSlowPdo {
            #[\ReturnTypeWillChange]
            public function prepare($statement, $options = [])
            {
                if (preg_match((string)getenv('SB_TIE_FAIL'), (string)$statement)) {
                    $statement = 'SELECT 1 FROM `zz_failed_read`';
                }
                return parent::prepare($statement, $options);
            }
        });
    }
    if ('lookup' === $file) {
        // As the host import calls it, for a person who is signed in.
        try {
            (new \FOG\Managers\HostManager())->getHostByMacAddresses(explode('|', (string)filter_input(INPUT_POST, 'mac')));
        } catch (\Exception $e) {
            echo $e->getMessage();
        }
        exit;
    }
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $file);
    // Without the open tag: strict_types must be the first statement.
    eval(substr(preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src), strlen('<?php')));
    exit;
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP reports of a MAC tie: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the reports of a MAC tie did not run');
    echo "SKIP reports of a MAC tie: no php-cgi binary\n";
    exit(0);
}

const FIRST = '02:45:47:00:00:01';
const SECOND = '02:45:47:00:00:02';
const FREE = '02:45:47:00:00:0a';
const TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// FIRST is the primary MAC of host 1, and SECOND of host 2. Host 1 has a task
// in progress, of the type given, or none.
$reset = static function (int $type) use ($pdo): void {
    foreach (['hostPerfTests', 'tasks', 'hostMAC', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    $pdo->exec("INSERT INTO hosts (hostID, hostName, hostCreateDate) VALUES (1, 'zz-first', '2026-01-01'), (2, 'zz-second', '2026-01-01')");
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '" . FIRST . "', '1', '0'), (2, '" . SECOND . "', '1', '0')");
    if ($type > 0) {
        // State 3 is In-Progress
        $pdo->prepare('INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskReportTokenHash) VALUES (7, ?, 1, 3, ?, ?)')
            ->execute(['zz-task', $type, hash('sha256', TOKEN)]);
    }
};
$send = static function (string $file, array $fields, string $fail = '', string $query = '') use ($db): array {
    $r = problemCgi(__FILE__, '', wsafeEnv($db, [
        'SB_TIE_CHILD' => $file,
        'SB_TIE_FAIL' => $fail,
        'REQUEST_METHOD' => $fields ? 'POST' : 'GET',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => $query,
    ]), http_build_query($fields));
    $r['answer'] = $r['status'] . ' ' . trim($r['body']);
    return $r;
};
$enroll = static function (string $mac, string $fail = '', string $token = TOKEN) use ($send): array {
    return $send('service/secureboot.report.php', [
        'mac' => $mac, 'result' => 'db', 'cert' => str_repeat('ab', 32), 'fogreporttoken' => $token,
    ], $fail);
};
$perf = static function (string $mac, string $fail = '') use ($send): array {
    return $send('service/perftest.php', [
        'mac' => $mac, 'disk' => '/dev/nvme0n1', 'diskmbps' => '1800', 'netmbps' => '110',
        'cpumbps' => '650', 'ratio' => '250', 'format' => 'zstd', 'sample' => base64_encode('win11/d1p2.img'),
        'bottleneck' => 'network', 'kernel' => '6.18.59', 'initversion' => '20261027', 'fogreporttoken' => TOKEN,
    ], $fail);
};
$enrolled = static function () use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM hosts WHERE hostSbEnrollCert <> ''")->fetchColumn();
};
$show = static function (array $r): string {
    return ' [' . substr($r['answer'], 0, 200) . ' | ' . substr($r['log'], -500) . ']';
};
$tie = FIRST . '|' . SECOND;

// --- service/secureboot.report.php -------------------------------------------
$type = \FOG\Items\TaskType::ENROLL_SECUREBOOT;
$reset($type);
$r = $enroll(FIRST);
$t->check('enroll: the host of the task is recorded' . $show($r), '200 ##ok' === $r['answer'] && 1 === $enrolled());

$reset(0);
$r = $enroll($tie, '', '');
$t->check('enroll from the menu, MACs of two hosts: ##unknownhost' . $show($r), '200 ##unknownhost' === $r['answer']);
$reset($type);
$r = $enroll($tie);
$t->check('enroll: a tie records nothing, also with the token of one of the hosts' . $show($r), '200 ##unknownhost' === $r['answer'] && 0 === $enrolled());

$r = $enroll(FREE);
$t->check('enroll: a MAC of no host is still ##unknownhost' . $show($r), '200 ##unknownhost' === $r['answer']);
$reset(0);
$r = $enroll(FIRST);
$t->check('enroll: a host with no task is still ##notasking' . $show($r), '200 ##notasking' === $r['answer']);

$reset($type);
$reads = [
    'the owner of the MAC' => [FIRST, '/SELECT\s+`hmHostID`\s+FROM\s+`hostMAC`/i'],
    'the MACs of a tie' => [$tie, '/FROM\s+`hostMAC`.*hmPrimary/is'],
    'the host' => [FIRST, '/^\s*SELECT.*FROM\s+`hosts`/is'],
    'the task' => [FIRST, '/FROM\s+`tasks`/i'],
];
foreach ($reads as $what => $case) {
    $r = $enroll($case[0], $case[1]);
    $t->check("enroll: a failed read of $what is ##dberror" . $show($r), '200 ##dberror' === $r['answer'] && 0 === $enrolled());
}

// The router answers a failed count itself. FOS takes an HTTP error as "not
// recorded", and completes the task.
$r = $enroll(FIRST, '/COUNT\(.*FROM\s+`hostMAC`/is');
$t->check('enroll: a failed count of the MACs is an HTTP error' . $show($r), $r['status'] >= 400 && 0 === $enrolled());

// --- service/perftest.php ----------------------------------------------------
$reset(\FOG\Items\TaskType::PERF_TEST);
$r = $perf(FIRST);
$rows = 'SELECT COUNT(*) FROM hostPerfTests';
$t->check('perftest: the host of the task is recorded' . $show($r), '200 ##' === $r['answer'] && 1 === (int)$pdo->query($rows)->fetchColumn());
$reset(\FOG\Items\TaskType::PERF_TEST);
$r = $perf($tie);
$t->check('perftest: a tie gives a reason and records nothing' . $show($r), '200 Unknown host' === $r['answer'] && 0 === (int)$pdo->query($rows)->fetchColumn());

foreach ($reads as $what => $case) {
    $r = $perf($case[0], $case[1]);
    $t->check(
        "perftest: a failed read of $what is named, and nothing is recorded" . $show($r),
        '200 The database could not be read' === $r['answer'] && 0 === (int)$pdo->query($rows)->fetchColumn()
    );
}
$reset(0);
$r = $perf(FIRST);
$t->check('perftest: a host with no task still gets that reason' . $show($r), '200 No active Performance Test task for this host' === $r['answer']);

// --- status/hostgetkey.php ---------------------------------------------------
$reset(\FOG\Items\TaskType::PERF_TEST);
$r = $send('status/hostgetkey.php', ['mac' => base64_encode(FIRST)]);
$t->check('hostgetkey: the host of the task gets a key' . $show($r), 1 === preg_match('/^200 [0-9a-f]{128}$/', $r['answer']));
$reset(\FOG\Items\TaskType::PERF_TEST);
$r = $send('status/hostgetkey.php', ['mac' => base64_encode($tie)]);
$t->check(
    'hostgetkey: a tie gets a text and no key' . $show($r),
    200 === $r['status'] && '' !== trim($r['body']) && 0 === preg_match('/[0-9a-f]{128}/', $r['body'])
    && 0 === (int)$pdo->query('SELECT SUM(hostInfoLock) FROM hosts')->fetchColumn()
);

// --- no page names the tied hosts --------------------------------------------
$pdo->exec("INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) VALUES ('FOG_REGISTRATION_ENABLED', '', '1', 'test') ON DUPLICATE KEY UPDATE settingValue = '1'");
$text = 'FOG cannot tell which host this computer is. Its MAC addresses belong to more than one host.'
    . ' An administrator must correct the MAC addresses. The error log of the FOG server names the hosts.';
foreach (
    [
        'status/hostgetkey.php', 'service/hostinfo.php', 'service/progress.php', 'service/snapcheck.php',
        'service/inventory.php', 'service/Pre_Stage1.php', 'service/mc_checkin.php', 'service/Post_Wipe.php',
        'service/Post_Stage2.php', 'service/Post_Stage3.php', 'service/blame.php', 'service/auto.register.php',
        'service/man.hostexists.php', 'service/servicemodule-active.php',
    ] as $page
) {
    $r = $send($page, ['mac' => base64_encode($tie)]);
    $t->check("$page: a tie gives the public text" . $show($r), $text === trim($r['body']));
    $t->check(
        "$page: the error log names each host once" . $show($r),
        1 === substr_count($r['log'], 'Host ID: 1, Hostname: zz-first') && 1 === substr_count($r['log'], 'Host ID: 2, Hostname: zz-second')
    );
}
$r = $send('lookup', ['mac' => $tie]);
$t->check('the lookup of the host import still names the hosts' . $show($r), 1 === preg_match('/\[1\] => 1\s+\[2\] => 1/', $r['body']));

// --- the check-in of the FOG Client ------------------------------------------
// Service/FOGSystemService.cs of fog-client sends this GET. The client reads
// "ih" as an invalid host, and it reads no body with an HTTP error.
$checkIn = static function (string $mac, string $fail = '') use ($send): array {
    return $send('management/index.php', [], $fail, 'sub=requestClientInfo&mac=' . rawurlencode($mac) . '&newService&json');
};
$error = static function (array $r): string {
    return $r['status'] . ' ' . (json_decode($r['body'], true)['error'] ?? '');
};
foreach (
    ['AUTOLOGOFF', 'HOSTNAMECHANGER', 'HOSTREGISTER', 'POWERMANAGEMENT', 'PRINTERMANAGER', 'SNAPIN', 'SOFTWARE', 'TASKREBOOT', 'USERTRACKER', 'CERTIFICATES'] as $module
) {
    $pdo->exec("INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) VALUES ('FOG_CLIENT_{$module}_ENABLED', '', '0', 'test') ON DUPLICATE KEY UPDATE settingValue = '0'");
}
$reset(0);
$r = $checkIn(FIRST);
$t->check('client check-in: a host with no session key is told to sign in' . $show($r), '200 #!ihc' === $r['answer']);
$r = $checkIn(FREE);
$t->check('client check-in: a MAC of no host is ih' . $show($r), '200 ih' === $error($r));
$r = $checkIn($tie);
$t->check('client check-in: a tie is ih' . $show($r), '200 {"error":"ih"}' === $r['answer']);
$t->check(
    'client check-in: the error log names each host of the tie once' . $show($r),
    1 === substr_count($r['log'], 'Host ID: 1, Hostname: zz-first') && 1 === substr_count($r['log'], 'Host ID: 2, Hostname: zz-second')
    && 1 === substr_count($r['log'], 'Error multiple hosts returned')
);
$r = $checkIn('');
$t->check('client check-in: no valid MAC is im' . $show($r), '200 {"error":"im"}' === $r['answer']);
$pdo->exec("INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) VALUES ('FOG_QUICKREG_MAX_PENDING_MACS', '', '4', 'test') ON DUPLICATE KEY UPDATE settingValue = '4'");
$r = $checkIn(FIRST . '|' . FREE, '/INSERT\s+INTO\s+`hostMAC`/i');
$t->check('client check-in: a failed write of a new MAC is db' . $show($r), '200 {"error":"db"}' === $r['answer']);
$t->check(
    'client check-in: the log has the cause of the failed write' . $show($r),
    1 === substr_count($r['log'], 'FOG: client check-in failed: ') && false !== strpos($r['log'], 'zz_failed_read')
);

$t->finish();
