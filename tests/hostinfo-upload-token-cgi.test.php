<?php
/**
 * service/hostinfo.php mints the upload token of a capture and marks a later
 * call of the PC (#4130).
 *
 * THE RISK. FOS sends contentup=1 only when it can upload over HTTPS. A boot
 * over NFS does not send it. A post-init script that calls fetchHostInfo
 * during an HTTPS capture does not send it either, and that capture still
 * needs its token.
 *
 * WHAT THIS PINS, by running the real service in a php-cgi child with a fake
 * database that answers the rows and records the writes:
 *
 *   - with contentup=1: the reply has the three values, and one write binds
 *     the sha256 of the token to the address of the caller;
 *   - without it: the three values are empty, one write sets the mark, and
 *     the token of the first call still opens the task;
 *   - when a write fails: the answer is the one that FOS always gets.
 *
 * The WHERE of the write is tested on a real database in
 * tests/upload-token-new-boot-db.test.php. The cases SKIP without php-cgi.
 *
 * Usage: php tests/hostinfo-upload-token-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\UploadToken;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';

const HUT_MAC = 'aa:bb:cc:dd:ee:ff';
const HUT_IP = '10.0.0.50';
const HUT_MARK = "\n@@HUT ";
const HUT_TOKEN = 'the host token';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('hostinfo-upload-token');
    error_reporting(E_ERROR | E_PARSE);
    $db = FogTestHarness::fakeDb();
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
    $manifest = require dirname(__DIR__)
        . '/packages/web/commons/schema-expected.php';
    $hostRow = array_fill_keys(array_keys($manifest['tables']['hosts']['columns']), '');
    $hostRow = array_merge($hostRow, [
        'hostID' => 12,
        'hostName' => 'lab-12',
        'hostImage' => 5,
        'hostInfoKey' => hash('sha256', HUT_TOKEN),
        'hostInfoLock' => 1,
        'hostInfoLockTime' => time(),
        // The joined primary MAC.
        'hmID' => 1,
        'hmHostID' => 12,
        'hmMAC' => HUT_MAC,
        'hmPrimary' => 1,
    ]);
    $nodeRow = array_fill_keys(array_keys($manifest['tables']['nfsGroupMembers']['columns']), '');
    $nodeRow = array_merge($nodeRow, [
        'ngmID' => 3,
        'ngmMemberName' => 'node3',
        'ngmGroupID' => 2,
        'ngmIsMasterNode' => 1,
        'ngmIsEnabled' => 1,
        'ngmHostname' => '192.0.2.5',
        'ngmUser' => 'fogproject',
        'ngmPass' => 'x',
        'ngmRootPath' => '/images',
        'ngmFTPPath' => '/images',
        'ngmWebroot' => 'fog',
        'ngmServeHttps' => 1,
        'ngmAcceptUpload' => 1,
        'ngmTlsPin' => base64_encode(hash('sha256', 'node key', true)),
    ]);
    $type = ['ttID' => TaskType::CAPTURE, 'ttName' => 'Capture', 'ttIcon' => 'upload'];
    $task = array_merge($nodeRow, $type, hostlessRow([
        'taskID' => 7,
        'taskHostID' => 12,
        'taskStateID' => TaskState::getProgressState(),
        'taskTypeID' => TaskType::CAPTURE,
        'taskUploadTokenHash' => $case['earlier'],
    ]));
    // The binds of every write of the upload token, and the hash after them.
    $writes = [];
    $hash = $case['earlier'];
    $db->affected = 1;
    $db->responder = function ($sql, $params) use ($db, $case, $hostRow, $nodeRow, $type, $task, &$writes, &$hash) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        $db->error = false;
        if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
            return [['hmHostID' => 12]];
        }
        // The primary MAC of the host, not the lists of ignored MACs.
        if (0 === strpos($sql, 'SELECT `hmMAC` FROM `hostMAC`') && false !== strpos($sql, '`hmPrimary`')) {
            return [['hmMAC' => HUT_MAC]];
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
        if (0 === strpos($sql, 'SELECT `nfsGroupMembers`.*')) {
            return $nodeRow;
        }
        if (0 === strpos($sql, 'SELECT `taskTypes`.*')) {
            return $type;
        }
        if (0 === strpos($sql, 'UPDATE `tasks`') && false !== strpos($sql, 'taskUploadTokenHash')) {
            $writes[] = $params;
            if ($case['fails']) {
                $db->error = 'the write failed';
            } elseif (0 === strpos($sql, 'UPDATE `tasks` SET `taskUploadTokenHash` = :hash')) {
                $hash = $params[':hash'];
            } elseif (0 === strpos($sql, "UPDATE `tasks` SET `taskUploadTokenHash` = ''")) {
                $hash = '';
            }
        }
        return null;
    };
    // The node: its staging folder is there and empty.
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class {
        /** @var string */
        public $username = '';
        /** @var string */
        public $password = '';
        /** @var string */
        public $host = '';

        public function connect()
        {
            return $this;
        }

        public function exists()
        {
            return true;
        }

        public function listDir()
        {
            return [];
        }

        public function disconnect()
        {
            return true;
        }
    });
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', $_SERVER['REMOTE_ADDR']);
    $DB = $db;
    $HookManager = FogTestHarness::getStatic('FOGBase', 'HookManager');
    // The service calls exit, so the marker goes out from a shutdown function.
    register_shutdown_function(function () use (&$writes, &$hash) {
        echo HUT_MARK . json_encode([$writes, $hash]) . "\n";
    });
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/hostinfo.php');
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}

FogTestHarness::boot('hostinfo-upload-token-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the hostinfo cases did not run');
    echo "SKIP: no php-cgi binary, so the hostinfo cases were not run\n";
    $t->finish();
}

/**
 * Runs one hostinfo.php request of the capture of host 12.
 *
 * @param bool   $asked   whether FOS sends contentup=1
 * @param string $earlier the hash that the task stores
 * @param bool   $fails   whether the write of the token fails
 *
 * @return array body, values (the upload values FOS gets), writes and hash
 *               (what the task stores after the request)
 */
function hutRun(bool $asked, string $earlier, bool $fails = false): array
{
    $body = http_build_query(
        ['mac' => HUT_MAC, 'hosttoken' => HUT_TOKEN, 'taskinfo' => '1'] + ($asked ? ['contentup' => '1'] : [])
    );
    $run = problemCgi(
        __FILE__,
        (string)json_encode(['earlier' => $earlier, 'fails' => $fails]),
        [
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'REMOTE_ADDR' => HUT_IP,
        ],
        $body
    );
    $parts = explode(HUT_MARK, $run['body'], 2);
    $values = [];
    foreach (UploadToken::NAMES as $name) {
        $values[$name] = preg_match("/export $name='([^']*)'/", $parts[0], $m) ? $m[1] : null;
    }
    $end = json_decode(trim($parts[1] ?? 'null'), true);
    return [
        'body' => trim($parts[0]),
        'values' => $values,
        'writes' => $end[0] ?? null,
        'hash' => $end[1] ?? null,
    ];
}

$earlier = hash('sha256', 'earlier');
$none = array_fill_keys(UploadToken::NAMES, '');

$run = hutRun(true, '');
$token = (string)$run['values']['fogcontentuptoken'];
$t->check(
    'with contentup=1 the reply has the URL, the pin and a token (got: ' . substr($run['body'], 0, 300) . ')',
    'https://192.0.2.5/fog/service/content.php' === $run['values']['fogcontentupurl']
    && '' !== (string)$run['values']['fogcontentuppin']
    && 1 === preg_match('/^[0-9a-f]{64}$/', $token)
);
$t->check(
    'one write binds the hash of the token to the address of the caller',
    [[':hash' => hash('sha256', $token), ':ip' => HUT_IP, ':id' => 7]] === $run['writes']
);

// The same PC asks again without contentup=1: a post-init script that calls
// fetchHostInfo during the capture, or a later boot over NFS.
$run = $again = hutRun(false, (string)$run['hash']);
$t->check('without contentup=1 the three values are empty', $none === $run['values']);
$t->check(
    'the token of the first call still opens the task',
    '' !== $token && hash('sha256', $token) === $run['hash']
);
$t->check(
    'one write sets the mark for the stored token and the address of the caller',
    [[':mark' => 'asked again', ':id' => 7, ':hash' => hash('sha256', $token), ':ip' => HUT_IP]] === $run['writes']
);
$run = hutRun(false, '');
$t->check('without contentup=1 and with no stored token there is no write', $none === $run['values'] && [] === $run['writes']);

$run = hutRun(false, hash('sha256', $token), true);
$t->check(
    'a failed write of the mark changes nothing in the answer (got: ' . substr($run['body'], 0, 120) . ')',
    '' !== $run['body'] && $again['body'] === $run['body'] && 1 === count((array)$run['writes'])
);
$run = hutRun(true, $earlier, true);
$t->check(
    'with contentup=1, a token that cannot be stored is not sent, and FOS gets the other values (got: ' . substr($run['body'], 0, 120) . ')',
    $none === $run['values'] && $earlier === $run['hash']
);

$t->finish();
