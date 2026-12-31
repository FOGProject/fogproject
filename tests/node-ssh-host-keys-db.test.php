<?php
/**
 * How the main server learns the SSH host keys of a node, and what
 * nodesshkey.php says about the pool read key (#3995, ADR 0070).
 *
 * Runs the real NodeReportEndpoint::handle(), NodeIdentity and NodeSshHostKeys
 * against a scratch database with signed requests, and a copy of
 * service/nodesshkey.php behind php's own web server. Checks that:
 *  - an approved key stores the host keys of its own records, and no others;
 *  - a pending key, an unknown key, a wrong signature and a report that names
 *    the record of another node change nothing;
 *  - one wrong host key, 9 keys or more than 8 KB refuse the whole list;
 *  - the approval of another node key empties the column, also while a report of
 *    the old key runs;
 *  - maintenance/node_creds.php sends that report, and each failure has its own
 *    exit status;
 *  - a storage node reads no host key through its view of the table;
 *  - nodesshkey.php signs poolKey with its own first word, sends no comment and
 *    no private key, and answers 403 to an address that is not registered;
 *  - the schema step runs twice.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_hostkeys_<pid>.
 *
 * Usage: php tests/node-ssh-host-keys-db.test.php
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
    echo "SKIP node SSH host keys DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Db\NodeReadSchema;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Net\NodeSshHostKeys;
use FOG\Service\DbArchiveWrites;

$pdo = nodeReportRigOpen('hostkeys');
$t = new FogChecks();

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-hostkeys-');
unlink($dir);
mkdir($dir . '/www/service', 0700, true);
mkdir($dir . '/www/commons', 0700, true);
register_shutdown_function(static function () use ($dir): void {
    exec('rm -rf ' . escapeshellarg($dir));
});

const NSHK_PATH = '/fog/service/nodereport.php';
$GLOBALS['clock'] = 1800000000;

/**
 * A public key text of a type, with a body of some length.
 */
function nshkKey(string $type, int $bytes = 32, string $fill = 'x'): string
{
    return $type . ' ' . base64_encode(pack('N', strlen($type)) . $type . str_repeat($fill, $bytes));
}
/**
 * Sends one operation; returns its result, or the HTTP code as the error.
 */
function nshkSend(array $key, array $op, ?array $nodeIDs = null, ?string $fp = null): array
{
    $now = ++$GLOBALS['clock'];
    $doc = ['ops' => [$op]] + (null === $nodeIDs ? [] : ['nodeIDs' => $nodeIDs]);
    list($headers, $body) = nodeReportRigRequest($key[0], $fp ?? $key[2], NSHK_PATH, $doc, $now);
    list($code, $out) = NodeReportEndpoint::handle($headers, 'POST', NSHK_PATH, $body, $now);
    return 200 === $code ? $out['results'][0] : ['ok' => false, 'error' => 'HTTP ' . $code];
}
/**
 * The host keys by node record.
 */
function nshkRows(\PDO $pdo): array
{
    return $pdo->query('SELECT `niNodeID`, `niSshHostKeys` FROM `nodeIdentities` ORDER BY `niNodeID`')
        ->fetchAll(\PDO::FETCH_KEY_PAIR);
}

// Node 1 has key A, node 2 key B. Nodes 3 and 7 are one machine, key C.
foreach ([1, 2, 3, 7] as $id) {
    nodeReportRigNode($pdo, $id, 1, 1 === $id, '10.254.0.' . $id);
}
$keys = [];
foreach (['A' => [1], 'B' => [2], 'C' => [3, 7]] as $who => $ids) {
    $keys[$who] = nodeReportRigKey($dir, $who . '.key');
    NodeIdentity::enroll($ids, $keys[$who][1]);
}
$keys['new'] = nodeReportRigKey($dir, 'new.key');
$keys['unknown'] = nodeReportRigKey($dir, 'unknown.key');

$ed = nshkKey('ssh-ed25519');
$rsa = nshkKey('ssh-rsa', 512);
$report = static function ($list) use (&$keys): array {
    return nshkSend($keys['A'], ['op' => 'sshHostKeys', 'keys' => $list]);
};
$none = [1 => null, 2 => null, 3 => null, 7 => null];

// ---- who the keys belong to ---------------------------------------------------
$t->check('no record has host keys at first', $none === nshkRows($pdo));
$r = nshkSend($keys['C'], ['op' => 'sshHostKeys', 'keys' => [$ed, $rsa]]);
$t->check(
    'an approved key stores them for each of its records, and for no other: ' . json_encode($r),
    true === $r['ok'] && [1 => null, 2 => null, 3 => "$ed\n$rsa", 7 => "$ed\n$rsa"] === nshkRows($pdo)
);
$pdo->exec('UPDATE `nodeIdentities` SET `niSshHostKeys` = NULL');
$mine = ['op' => 'sshHostKeys', 'keys' => [$ed]];
$r = nshkSend($keys['A'], $mine, [2]);
$t->check('a report for the record of another node is refused: ' . json_encode($r), false === $r['ok'] && $none === nshkRows($pdo));
$r = nshkSend($keys['A'], $mine + ['node' => 2]);
$t->check('and so is one that names a node in the operation', false === $r['ok'] && $none === nshkRows($pdo));
$r = nshkSend($keys['A'], $mine, [1, 2]);
$t->check('a report that names both reaches its own record only', true === $r['ok'] && [1 => $ed] + $none === nshkRows($pdo));
$pdo->exec('UPDATE `nodeIdentities` SET `niSshHostKeys` = NULL');
$r = nshkSend($keys['unknown'], $mine);
$t->check('an unknown key is refused: ' . json_encode($r), 'HTTP 401' === ($r['error'] ?? '') && $none === nshkRows($pdo));
$r = nshkSend($keys['unknown'], $mine, null, $keys['A'][2]);
$t->check('a key that says it is another one is refused', 'HTTP 401' === ($r['error'] ?? '') && $none === nshkRows($pdo));

// ---- a node with a new key ----------------------------------------------------
$t->check('the host keys of node 1 are there', true === $report([$ed])['ok'] && $ed === nshkRows($pdo)[1]);
$t->check('a rebuilt node waits for approval', 'pending' === NodeIdentity::enroll([1], $keys['new'][1]));
$r = nshkSend($keys['new'], ['op' => 'sshHostKeys', 'keys' => [$rsa]]);
$t->check('a pending key is refused: ' . json_encode($r), 'HTTP 401' === ($r['error'] ?? '') && $ed === nshkRows($pdo)[1]);
$t->check('a wrong approval changes nothing', false === NodeIdentity::approvePending(1, $keys['B'][2]) && $ed === nshkRows($pdo)[1]);
$t->check('the approval empties the host keys', true === NodeIdentity::approvePending(1, $keys['new'][2]) && null === nshkRows($pdo)[1]);
$r = nshkSend($keys['A'], $mine);
$t->check('the old key stores nothing any more', 'HTTP 401' === ($r['error'] ?? '') && null === nshkRows($pdo)[1]);
$keys['A'] = $keys['new'];
$t->check('the new key does', true === $report([$rsa])['ok'] && $rsa === nshkRows($pdo)[1]);
$t->check('and may send the same keys again', true === $report([$rsa])['ok'] && $rsa === nshkRows($pdo)[1]);
// An admin approves another key while the request of the old key still runs.
$next = nodeReportRigKey($dir, 'next.key');
NodeIdentity::enroll([1], $next[1]);
$approves = new class ($next[2]) extends DbArchiveWrites {
    /**
     * @var string
     */
    private $_next;
    /**
     * @var bool
     */
    public $approved = false;
    public function __construct(string $next)
    {
        $this->_next = $next;
    }
    public function stats(array $nodeIDs, array $stats, ?int $poolID = null)
    {
        $this->approved = NodeIdentity::approvePending(1, $this->_next);
    }
};
$now = ++$GLOBALS['clock'];
list($headers, $body) = nodeReportRigRequest($keys['A'][0], $keys['A'][2], NSHK_PATH, ['ops' => [
    ['op' => 'stats', 'nodeIDs' => [1], 'chunks' => 1, 'bytes' => 1, 'logical' => 1, 'at' => 1],
    ['op' => 'sshHostKeys', 'keys' => [$rsa]]
]], $now);
list($code, $out) = NodeReportEndpoint::handle($headers, 'POST', NSHK_PATH, $body, $now, $approves);
$t->check(
    'an approval inside the request of the old key: nothing is stored: ' . json_encode($out),
    200 === $code && $approves->approved && true === $out['results'][0]['ok']
        && false === $out['results'][1]['ok'] && null === nshkRows($pdo)[1]
);
$keys['A'] = $next;

// ---- the form of the list -----------------------------------------------------
$types = array_map('nshkKey', NodeSshHostKeys::TYPES);
$t->check('each known type is taken', true === $report($types)['ok'] && implode("\n", $types) === nshkRows($pdo)[1]);
$eight = [];
for ($i = 0; $i < 9; $i++) {
    $eight[] = nshkKey('ssh-ed25519', 32, chr(97 + $i));
}
$last = array_pop($eight);
$t->check('8 keys are taken', true === $report($eight)['ok']);
$have = nshkRows($pdo);
foreach ([
    '9 keys' => array_merge($eight, [$last]),
    'more than 8 KB' => [nshkKey('ssh-rsa', 7000)],
    'no key' => [],
    'no list' => $ed,
    'nothing' => null,
    'a comment' => [$ed . ' root@node'],
    'a host name' => ['node ' . $ed],
    'a marker' => ['@cert-authority * ' . $ed],
    'two lines' => [$ed . "\n" . $rsa],
    'a line end' => [$ed . "\n"],
    'an unknown type' => [nshkKey('ssh-dss')],
    'a certificate' => [nshkKey('ssh-ed25519-cert-v01@openssh.com')],
    'a type that the key does not have' => [str_replace('ssh-ed25519', 'ssh-rsa', $ed)],
    'no base64' => ['ssh-ed25519 AAAA!'],
    'a list in the list' => [[$ed]],
    'one wrong key among good ones' => [$ed, 'x', $rsa],
] as $label => $list) {
    $r = $report($list);
    $t->check("$label is refused and changes nothing", false === $r['ok'] && $have === nshkRows($pdo));
}

// ---- the files of a machine ---------------------------------------------------
file_put_contents($dir . '/h1.pub', $ed . " root@node\n");
file_put_contents($dir . '/h2.pub', nshkKey('ssh-dss') . "\n");
$t->check(
    'read() sends the type and the key, and leaves out an unknown type and a missing file',
    [$ed] === NodeSshHostKeys::read([$dir . '/h1', $dir . '/h2', $dir . '/h3', $dir . '/h1'])
);
$own = NodeSshHostKeys::ofThisMachine();
$t->check(
    count($own) . ' host keys of this machine, each of a good form',
    count($own) < 1 || null !== NodeSshHostKeys::parse($own)
);

// ---- maintenance/node_creds.php -----------------------------------------------
// A copy of the script beside stubs of what it calls. The report that it sends
// goes to the real endpoint here.
mkdir($dir . '/creds/maintenance', 0700, true);
mkdir($dir . '/creds/commons');
copy(dirname(__DIR__) . '/packages/web/maintenance/node_creds.php', $dir . '/creds/maintenance/node_creds.php');
file_put_contents($dir . '/creds/commons/base.inc.php', '<?php
namespace FOG\Service;
class FOGService {
    public static function onStorageNodeInstall() { return true; }
}
class NodeCredsCache {
    public static function refresh($client, $now) { return getenv("NSHK_STATE"); }
}
class NodeReportClient {
    public function __construct(array $nodeIDs) {}
    public function send(array $ops) {
        file_put_contents(getenv("NSHK_SENT"), json_encode($ops));
        return json_decode(getenv("NSHK_ANSWER"), true);
    }
}
namespace FOG\Net;
class NodeSshHostKeys {
    public static function ofThisMachine() { return json_decode(getenv("NSHK_KEYS"), true); }
}
');
$creds = static function (array $hostKeys, $answer, string $state = 'ok') use ($dir): array {
    @unlink($dir . '/sent');
    $env = '';
    foreach (['STATE' => $state, 'SENT' => $dir . '/sent', 'ANSWER' => json_encode($answer), 'KEYS' => json_encode($hostKeys)] as $k => $v) {
        $env .= "NSHK_$k=" . escapeshellarg((string)$v) . ' ';
    }
    exec($env . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/creds/maintenance/node_creds.php'), $out, $status);
    return [$status, implode("\n", $out), json_decode((string)@file_get_contents($dir . '/sent'), true)];
};
list($status, $said, $sent) = $creds([$ed, $rsa], [['ok' => true]]);
$t->check("node_creds.php reports the host keys (exit $status, $said)", 0 === $status && is_array($sent) && 1 === count($sent));
$t->check('and the main server stores that report', true === nshkSend($keys['A'], $sent[0] ?? [])['ok'] && "$ed\n$rsa" === nshkRows($pdo)[1]);
foreach ([
    'no answer' => [3, null],
    'a refusal' => [3, [['ok' => false, 'error' => 'refused']]],
    'an old main server' => [5, [\FOG\Net\NodeReportOps::no('unknown operation')]],
] as $label => list($want, $answer)) {
    list($status, $said) = $creds([$ed], $answer);
    $t->check("$label ends with status $want (got $status, $said)", $want === $status && '' !== $said);
}
list($status, $said, $sent) = $creds([], [['ok' => true]]);
$t->check("no host key on this node: status 4, and nothing is sent (got $status, $said)", 4 === $status && null === $sent);
list($status, , $sent) = $creds([$ed], [['ok' => true]], 'no answer');
$t->check("no credentials: status 1, and nothing is sent (got $status)", 1 === $status && null === $sent);

// ---- the view of a storage node -----------------------------------------------
$t->check('the view of a storage node masks the column', NodeReadSchema::masked('nodeIdentities', 'niSshHostKeys'));

// ---- the schema step ----------------------------------------------------------
$pdo->exec('ALTER TABLE `nodeIdentities` DROP COLUMN `niSshHostKeys`');
$run = \Closure::bind(static function (): array {
    $step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3995-node-ssh-host-keys.php';
    \FOG\Db\DatabaseManager::forgetTableColumns();
    return array_map(static function (callable $do) {
        return $do();
    }, $step['run']());
}, null, \FOG\Items\Schema::class);
$t->check('the step adds the column', [true] === $run());
$t->check('a second run changes nothing', [true] === $run() && $none === nshkRows($pdo));

// ---- nodesshkey.php -----------------------------------------------------------
$secret = 'p&ss"w>rd$x';
$pdo->prepare('REPLACE INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES (?, ?, ?, ?)')
    ->execute(['FOG_STORAGENODE_MYSQLPASS', '', $secret, 'x']);
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/nodesshkey.php');
$copy = str_replace('FOGSSH::keyPath()', "getenv('NSHK_DIR') . '/fog_ssh_key'", $source, $count);
$t->check('the endpoint takes the folder of the keys from FOGSSH once', 1 === $count);
// php's own web server has no REMOTE_ADDR in INPUT_SERVER.
$copy = str_replace("filter_input(INPUT_SERVER, 'REMOTE_ADDR')", "\$_SERVER['REMOTE_ADDR']", $copy);
file_put_contents($dir . '/www/service/nodesshkey.php', $copy);
file_put_contents(
    $dir . '/www/commons/base.inc.php',
    '<?php
define("DATABASE_USERNAME", "fogmaster");
require getenv("NSHK_LIB") . "/directory-db-connect.php";
FogTestHarness::boot("nodesshkey-child");
FogTestHarness::markVerdict();
directoryTestBindPdodb(directoryTestPdo());
'
);
$main = 'ssh-rsa AAAAmain fog@main';
$pool = nshkKey('ecdsa-sha2-nistp256', 80);
file_put_contents($dir . '/fog_ssh_key.pub', $main . "\n");
file_put_contents($dir . '/fog_pool_read_key', "-----BEGIN SECRET-----\n");
file_put_contents($dir . '/fog_pool_read_key.pub', $pool . " fog-pool-read\n");

$socket = stream_socket_server('tcp://127.0.0.1:0');
if (false === $socket) {
    throw new \RuntimeException('Cannot reserve a loopback port');
}
$address = (string)stream_socket_get_name($socket, false);
fclose($socket);
putenv('NSHK_DIR=' . $dir);
putenv('NSHK_LIB=' . __DIR__ . '/lib');
$server = proc_open(
    [PHP_BINARY, '-d', 'display_errors=0', '-S', $address, '-t', $dir . '/www'],
    [['file', '/dev/null', 'r'], ['file', $dir . '/server.log', 'a'], ['file', $dir . '/server.log', 'a']],
    $pipes
);
if (!is_resource($server)) {
    throw new \RuntimeException('Cannot start the web server of php');
}
$ask = static function (string $nonce, string $mac) use ($address): array {
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['nonce' => $nonce, 'hmac' => $mac]),
        'ignore_errors' => true,
        'timeout' => 30
    ]]);
    $body = (string)@file_get_contents('http://' . $address . '/service/nodesshkey.php', false, $context);
    return [(int)substr($http_response_header[0] ?? '', 9, 3), $body, (array)json_decode($body, true)];
};
try {
    for ($i = 0; $i < 100 && !($up = @fsockopen('tcp://' . $address)); $i++) {
        usleep(100000);
    }
    $nonce = str_repeat('0a', 16);
    $good = hash_hmac('sha256', "sshkey\n" . $nonce, $secret);
    list($code, $body, $r) = $ask($nonce, $good);
    $t->check("an address that is not registered gets 403 (got $code)", 403 === $code && !isset($r['poolKey']));
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '127.0.0.1' WHERE `ngmID` = 2");
    list($code, , $r) = $ask($nonce, hash_hmac('sha256', "sshkey\n" . $nonce, 'wrong'));
    $t->check("a wrong signature gets 403 (got $code)", 403 === $code && !isset($r['poolKey']));
    list($code, $body, $r) = $ask($nonce, $good);
    $t->check(
        "a node gets both keys, each with its own signature (got $code: $body)",
        200 === $code && [
            'key' => $main,
            'hmac' => hash_hmac('sha256', $nonce . "\n" . $main, $secret),
            'poolKey' => $pool,
            'poolHmac' => hash_hmac('sha256', "poolkey\n" . $nonce . "\n" . $pool, $secret),
        ] === $r
    );
    $t->check('and nothing of the private key', false === strpos($body, 'SECRET'));
    file_put_contents($dir . '/fog_pool_read_key.pub', 'command="sh" ' . $pool . "\n");
    list($code, , $r) = $ask($nonce, $good);
    $t->check('a .pub file of another form is not sent', 200 === $code && ['key', 'hmac'] === array_keys($r));
    unlink($dir . '/fog_pool_read_key.pub');
    list($code, , $r) = $ask($nonce, $good);
    $t->check('with no pool read key the answer is as before', 200 === $code && ['key', 'hmac'] === array_keys($r));
} finally {
    proc_terminate($server);
    proc_close($server);
}

$t->finish();
