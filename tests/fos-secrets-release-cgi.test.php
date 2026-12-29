<?php
/**
 * service/fossecrets.php releases a task's secrets once, to the first IP that
 * booted the task, and logs every request (#2607).
 *
 * THE RISK. A computer that copies a host's MAC can get the task's report
 * token, so a token and a source rule are not enough. The release is bound
 * to the IP that armed the task. A copier who boots first takes the release,
 * but the real host's fetch is then refused and the log shows two IPs for one
 * task. A copier who boots second changes nothing.
 *
 * WHAT THIS PINS, by running the real service/fossecrets.php in php-cgi
 * children, with the way tests/fos-secrets-endpoint-cgi.test.php does it.
 * The children share one `tasks` stand-in (tests/lib/boot-arm-table.php) in a
 * state file. The stand-in READS the SQL and evaluates its WHERE, so a guard
 * left out of a statement changes the answer. A child in `arm` mode calls
 * TaskBootArm::arm() with the same arguments that BootMenuBase::getTasking(),
 * BootToken::issue() and service/hostinfo.php pass. (Those call sites are
 * pinned in tests/boot-arm-call-sites.test.php and
 * tests/task-save-keeps-token-hashes.test.php.)
 *
 *   - the boot IP fetches: the values, once. A second fetch: nothing;
 *   - a copier arms second: refused and logged; the real host still gets the
 *     values;
 *   - a copier arms first: the real host's arm is refused and logged, its
 *     fetch gets nothing, and the copier's fetch gets the values (the log
 *     shows both IPs);
 *   - a same-IP new boot re-arms: the values again. A hostinfo arm (not a
 *     new boot) does not;
 *   - a task that no boot armed: nothing, logged `refused: no boot`;
 *   - a hostless task (boot token): the same rules;
 *   - two fetches at once: one gets the values;
 *   - FOG_FOS_SECRETS_REQUIRE_BOOT_IP = 0: FOS at another IP gets the values
 *     once, a second fetch from any IP is refused, an unarmed task gets
 *     nothing, and the log says so. A 1, a stray value, an empty value and a
 *     missing row all keep the IP match;
 *   - the log holds the host, the task, the IP and the result of each request
 *     that passed the source rule, and no token and no value; a caller
 *     outside the sources is not logged.
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/fos-secrets-release-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\FosSecret;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\TaskBootArm;

// Before boot, so init.php's own default does not take the names: the key
// file and the log directory live in a directory this test owns. A child
// gets them from its case.
$case = [];
if ('cli' === PHP_SAPI) {
    $root = sys_get_temp_dir() . '/fog-fosrelease-' . getmypid();
    mkdir($root . '/secrets', 0700, true);
    mkdir($root . '/log/faults', 0700, true);
    file_put_contents(
        $root . '/secrets/bootpin.key',
        str_repeat('0123456789abcdef', 4) . "\n"
    );
    register_shutdown_function(function () use ($root) {
        foreach (glob($root . '/{,log/faults/}*', GLOB_BRACE) as $f) {
            is_file($f) && @unlink($f);
        }
        @unlink($root . '/secrets/bootpin.key');
        @rmdir($root . '/secrets');
        @rmdir($root . '/log/faults');
        @rmdir($root . '/log');
        @rmdir($root);
    });
    define('FOG_PKI_DIR', $root);
} else {
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
    define('FOG_PKI_DIR', (string)$case['pki']);
    define('FOG_LOG_DIR', (string)$case['pki'] . '/log');
}

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';
require __DIR__ . '/lib/boot-arm-table.php';

const FSR_MAC = 'aa:bb:cc:dd:ee:ff';
const FSR_MARK = "\n@@FSR ";
const FSR_REPORT = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';
const FSR_BOOT = 'c0c1c2c3c4c5c6c7c8c9cacbcccdcecfc0c1c2c3c4c5c6c7c8c9cacbcccdcecf';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('fos-secrets-release');
    error_reporting(E_ERROR | E_PARSE);
    $db = FogTestHarness::fakeDb();
    $table = new BootArmTable((string)$case['state']);
    $manifest = require dirname(__DIR__)
        . '/packages/web/commons/schema-expected.php';
    $hostRow = [];
    foreach ($manifest['tables']['hosts']['columns'] as $column => $type) {
        $hostRow[$column] = '';
    }
    $hostRow['hostID'] = 12;
    $hostRow['hostName'] = 'lab-12';
    $task = hostlessRow([
        'taskID' => 7,
        'taskHostID' => 12,
        'taskStateID' => TaskState::getProgressState(),
        'taskTypeID' => TaskType::DEPLOY,
        'taskReportTokenHash' => hash('sha256', FSR_REPORT),
    ]);
    $tasks = [
        8 => hostlessRow([
            'taskID' => 8,
            'taskHostID' => null,
            'taskStateID' => TaskState::getProgressState(),
            'taskMAC' => FSR_MAC,
            'taskTokenHash' => hash('sha256', FSR_BOOT),
        ]),
    ];
    $seen = [];
    $hostless = hostlessResponder($tasks, $seen);
    $db->responder = function ($sql, $params) use (
        $case,
        $hostRow,
        $task,
        $hostless,
        $table,
        $db
    ) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        $armed = $table->answer($sql, $params, $db);
        if (null !== $armed) {
            return $armed;
        }
        if (false !== strpos($sql, 'FROM `globalSettings`')) {
            $settings = [
                [
                    'settingKey' => 'FOG_HOSTKEY_ALLOWED_SOURCES',
                    'settingValue' => (string)$case['sources'],
                ],
            ];
            // No 'bootIp' in the case = the row is missing.
            if (isset($case['bootIp'])) {
                $settings[] = [
                    'settingKey' => 'FOG_FOS_SECRETS_REQUIRE_BOOT_IP',
                    'settingValue' => (string)$case['bootIp'],
                ];
            }
            return $settings;
        }
        if (false !== strpos($sql, 'FROM `fosSecrets`')) {
            $rows = [];
            foreach ((array)$case['secrets'] as $name => $sealed) {
                $rows[] = ['fsName' => $name, 'fsValue' => $sealed];
            }
            return $rows;
        }
        if ('boot' === $case['mode']) {
            if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
                return [];
            }
            return $hostless($sql, $params);
        }
        if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
            return [['hmHostID' => 12]];
        }
        if (0 === strpos($sql, 'SELECT `hosts`.*')) {
            return $hostRow;
        }
        if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
            return [['taskID' => 7]];
        }
        if (0 === strpos($sql, 'SELECT `tasks`.*')) {
            return $task;
        }
        return null;
    };
    $db->nextInsertId = 1;
    register_shutdown_function(function () {
        echo FSR_MARK . json_encode(headers_list()) . "\n";
    });
    if ('arm' === $case['act']) {
        // What getTasking(), BootToken::issue() and hostinfo.php do.
        $out = TaskBootArm::arm(
            (int)$case['task'],
            (string)$case['remote'],
            (bool)$case['newBoot'],
            'lab-12'
        );
        header('Content-Type: text/plain');
        echo $out;
        exit;
    }
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/fossecrets.php'
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    $src = str_replace(
        "filter_input(INPUT_SERVER, 'REMOTE_ADDR')",
        "\$_SERVER['REMOTE_ADDR']",
        $src
    );
    eval('?>' . $src);
    exit;
}

/**
 * Starts one request in a php-cgi child.
 *
 * @param array $case the case: act, mode, sources, remote, state, ...
 * @param array $post the posted fields
 *
 * @return array process, pipes
 */
function fsrStart(array $case, array $post = [])
{
    $body = http_build_query($post);
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => http_build_query(['case' => json_encode($case)]),
        'REMOTE_ADDR' => (string)$case['remote'],
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    return [$proc, $pipes];
}

/**
 * Reads the answer of a started request.
 *
 * @param array $started what fsrStart() returned
 *
 * @return string|null the body, or null when the child gave no answer
 */
function fsrFinish(array $started)
{
    [$proc, $pipes] = $started;
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, FSR_MARK);
    if (false === $at) {
        return null;
    }
    $split = preg_split('/\r?\n\r?\n/', substr($out, 0, $at), 2);
    return (string)($split[1] ?? '');
}

FogTestHarness::boot('fos-secrets-release-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the release cases did not run');
    echo "SKIP: no php-cgi binary, so the release cases were not run\n";
    $t->finish();
}

$plain = ['SMB_PASS' => 'hunter2-not-for-the-log'];
$sealed = ['SMB_PASS' => FosSecret::seal($plain['SMB_PASS'])];
$want = FosSecret::wireLine('SMB_PASS', $plain['SMB_PASS']);
$base = [
    'act' => 'fetch',
    'mode' => 'report',
    'sources' => '10.0.0.0/8',
    'remote' => '10.0.0.5',
    'pki' => FOG_PKI_DIR,
    'secrets' => $sealed,
    'task' => 7,
    'newBoot' => true,
];
$logFile = FOG_PKI_DIR . '/log/faults/faults-web.log';

/**
 * A fresh state file with task 7 (a host's) and task 8 (hostless), no boot.
 */
$fresh = function () {
    $file = FOG_PKI_DIR . '/state-' . bin2hex(random_bytes(4)) . '.json';
    $table = new BootArmTable($file);
    $table->addTask(7);
    $table->addTask(8);
    @unlink(FOG_PKI_DIR . '/log/faults/faults-web.log');
    return [$file, $table];
};
$fetch = function (array $over = []) use (&$base) {
    $case = $over + $base;
    $post = 'boot' === $case['mode']
        ? ['mac' => FSR_MAC, 'fogtoken' => FSR_BOOT]
        : ['mac' => FSR_MAC, 'fogreporttoken' => FSR_REPORT];
    return fsrFinish(fsrStart($case, $post));
};
$arm = function (array $over = []) use (&$base) {
    return fsrFinish(fsrStart(['act' => 'arm'] + $over + $base));
};
$log = function () use ($logFile): string {
    return (string)@file_get_contents($logFile);
};

// --- the boot IP: once ----------------------------------------------------------
[$state, $table] = $fresh();
$s = ['state' => $state];
$t->check('arm: the first IP owns the task', 'owned' === $arm($s));
$t->check('the boot IP gets the values', $want === $fetch($s));
$t->check('a second fetch of one boot gets nothing', '' === $fetch($s));
$t->check(
    'the log holds released and refused: already released',
    false !== strpos($log(), 'FOG fossecrets: host lab-12 task 7 ip 10.0.0.5: released')
    && false !== strpos($log(), 'FOG fossecrets: host lab-12 task 7 ip 10.0.0.5: refused: already released')
);
$t->check(
    'the log holds no token and no value',
    false === strpos($log(), FSR_REPORT) && false === strpos($log(), FSR_BOOT)
    && false === strpos($log(), $plain['SMB_PASS'])
    && false === strpos($log(), base64_encode($plain['SMB_PASS']))
);

// --- a copier who boots second --------------------------------------------------
[$state, $table] = $fresh();
$s = ['state' => $state];
$arm($s);
$t->check(
    'a copier arming second is refused',
    'refused' === $arm($s + ['remote' => '10.0.0.9'])
);
$t->check(
    'the log names the real owner: arm refused: task owned by 10.0.0.5',
    false !== strpos($log(), 'ip 10.0.0.9: arm refused: task owned by 10.0.0.5')
);
$t->check(
    'the copier fetching gets nothing',
    '' === $fetch($s + ['remote' => '10.0.0.9'])
);
$t->check(
    'the log holds refused: not the boot IP (owner 10.0.0.5) for the copier',
    false !== strpos($log(), 'ip 10.0.0.9: refused: not the boot IP (owner 10.0.0.5)')
);
$t->check('the real host still gets the values', $want === $fetch($s));

// --- a copier who boots first ---------------------------------------------------
[$state, $table] = $fresh();
$s = ['state' => $state];
$arm($s + ['remote' => '10.0.0.9']);
$t->check(
    'the real host arming second is refused',
    'refused' === $arm($s)
    && false !== strpos($log(), 'ip 10.0.0.5: arm refused: task owned by 10.0.0.9')
);
$t->check('the real host fetch gets nothing', '' === $fetch($s));
$t->check(
    'the log shows both IPs for task 7',
    false !== strpos($log(), 'task 7 ip 10.0.0.5: refused: not the boot IP (owner 10.0.0.9)')
);
$t->check(
    'the copier took the release, and the log has it',
    $want === $fetch($s + ['remote' => '10.0.0.9'])
    && false !== strpos($log(), 'task 7 ip 10.0.0.9: released')
);

// --- a new boot of the same IP re-arms; a hostinfo arm does not -----------------
[$state, $table] = $fresh();
$s = ['state' => $state];
$arm($s);
$fetch($s);
$t->check(
    'a hostinfo arm (not a new boot) does not reset a release',
    'same' === $arm($s + ['newBoot' => false]) && '' === $fetch($s)
);
$t->check(
    'a same-IP new boot (the capsule reboot) re-arms',
    'rearmed' === $arm($s)
    && false !== strpos($log(), 'arm: re-armed')
);
$t->check('after the re-arm the values go out again', $want === $fetch($s));
$t->check('and once only', '' === $fetch($s));

// --- no boot --------------------------------------------------------------------
[$state, $table] = $fresh();
$t->check('a task that no boot armed: nothing', '' === $fetch(['state' => $state]));
$t->check(
    'the log says refused: no boot',
    false !== strpos($log(), 'task 7 ip 10.0.0.5: refused: no boot')
);

// --- the hostless task ----------------------------------------------------------
[$state, $table] = $fresh();
$s = ['state' => $state, 'mode' => 'boot', 'task' => 8];
$arm($s);
$t->check(
    'a hostless task: another IP gets nothing',
    '' === $fetch($s + ['remote' => '10.0.0.9'])
);
$t->check('a hostless task: the boot IP gets the values', $want === $fetch($s));
$t->check(
    'a hostless task: the log names the task',
    false !== strpos($log(), 'task 8 ip 10.0.0.5: released')
);

// --- two fetches at once --------------------------------------------------------
[$state, $table] = $fresh();
$s = ['state' => $state];
$arm($s);
$bodies = [];
$runs = [];
for ($i = 0; $i < 6; $i++) {
    $runs[] = fsrStart(
        $s + $base,
        ['mac' => FSR_MAC, 'fogreporttoken' => FSR_REPORT]
    );
}
foreach ($runs as $run) {
    $bodies[] = fsrFinish($run);
}
$t->check(
    'six fetches at once: exactly one gets the values',
    1 === count(array_filter($bodies, function ($b) use ($want) {
        return $want === $b;
    }))
    && 5 === count(array_filter($bodies, function ($b) {
        return '' === $b;
    }))
);

// --- FOG_FOS_SECRETS_REQUIRE_BOOT_IP = 0: FOS has another IP than iPXE ---------
[$state, $table] = $fresh();
$s = ['state' => $state, 'bootIp' => '0'];
$arm($s);
$t->check(
    'match off: a second IP arming changes nothing, and the log is not a theft line',
    'refused' === $arm($s + ['remote' => '10.0.0.9'])
    && false !== strpos($log(), 'ip 10.0.0.9: arm: other IP 10.0.0.9, owner 10.0.0.5 (boot IP match off)')
    && false === strpos($log(), 'arm refused')
);
$t->check(
    'match off: FOS at another IP gets the values',
    $want === $fetch($s + ['remote' => '10.0.0.9'])
);
$t->check(
    'match off: the log says the IP differs from the boot IP',
    false !== strpos($log(), 'task 7 ip 10.0.0.9: released: IP differs from boot IP 10.0.0.5 (boot IP match off)')
);
$t->check(
    'match off: a second fetch from any IP is refused',
    '' === $fetch($s + ['remote' => '10.0.0.9'])
    && '' === $fetch($s + ['remote' => '10.0.0.5'])
    && '' === $fetch($s + ['remote' => '10.0.0.77'])
    && false !== strpos($log(), 'task 7 ip 10.0.0.5: refused: already released')
);
$t->check(
    'match off: the log holds no token and no value',
    false === strpos($log(), FSR_REPORT) && false === strpos($log(), $plain['SMB_PASS'])
);
[$state, $table] = $fresh();
$s = ['state' => $state, 'bootIp' => '0'];
$arm($s);
$t->check('match off: the boot IP itself gets the values', $want === $fetch($s));
$t->check(
    'match off: a same-IP release logs plain released',
    false !== strpos($log(), 'task 7 ip 10.0.0.5: released')
    && false === strpos($log(), 'IP differs')
);
[$state, $table] = $fresh();
$t->check(
    'match off: a task that no boot armed still gets nothing',
    '' === $fetch(['state' => $state, 'bootIp' => '0', 'remote' => '10.0.0.9'])
    && false !== strpos($log(), 'task 7 ip 10.0.0.9: refused: no boot')
);

// --- match on (1), missing and unreadable values: the IP is required ------------
foreach ([
    'set to 1' => ['bootIp' => '1'],
    'a stray value' => ['bootIp' => 'x'],
    'empty' => ['bootIp' => ''],
    'missing' => [],
] as $name => $extra) {
    [$state, $table] = $fresh();
    $s = ['state' => $state] + $extra;
    $arm($s);
    $t->check(
        "setting $name: FOS at another IP gets nothing",
        '' === $fetch($s + ['remote' => '10.0.0.9'])
        && false !== strpos($log(), 'ip 10.0.0.9: refused: not the boot IP (owner 10.0.0.5)')
    );
    $t->check("setting $name: the boot IP still gets the values", $want === $fetch($s));
}

// --- the source rule is first, and a refused source is not logged ---------------
[$state, $table] = $fresh();
$s = ['state' => $state];
$arm($s);
$t->check(
    'a caller outside the sources gets nothing',
    '' === $fetch($s + ['remote' => '192.0.2.9'])
);
$t->check(
    'a caller outside the sources is not logged by fossecrets',
    false === strpos($log(), 'FOG fossecrets')
);
$t->check('and the boot IP is still able to fetch', $want === $fetch($s));

$t->finish();
