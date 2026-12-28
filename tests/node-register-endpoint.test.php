<?php
/**
 * Who may register a storage node, change its credentials or move its address
 * through service/noderegister.php (#2987, ADR 0061).
 *
 * Runs the real FOG\Net\NodeRegisterEndpoint::handle() against a scratch
 * database. The test checks that:
 *  - newNode works with a good HMAC, and is refused for a replayed nonce, a
 *    stale or future time, a bad HMAC, a changed body, a missing storage
 *    password, a GET, an oversize body and a bad command;
 *  - a newNode for any address but the source address is refused, a record
 *    already at the address is a repeat that changes nothing, and no storage
 *    group is a 409;
 *  - isMaster, the group's master flag, the key and the TLS pin of a body are
 *    ignored, a group that does not exist falls back to the lowest, and a name
 *    that is taken falls back to the address;
 *  - the nonce of an HMAC request is stored with the marker hmac:<address>;
 *  - nodePass changes only the user and password of the records at the source
 *    address, and refuses another address, and answers no stored password;
 *  - nodeIp needs the approved report key (the storage password alone is
 *    refused), moves only the records of the key's set, only to the source
 *    address, and refuses an address another record holds, a reserved address
 *    and an unknown key;
 *  - every refusal logs one line, and no answer is a 404.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_register_<pid>.
 *
 * Usage: php tests/node-register-endpoint.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node register endpoint: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\NodeIdentity;
use FOG\Net\NodeRegisterEndpoint;

$pdo = nodeReportRigOpen('register');
$t = new FogChecks();

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-noderegister-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});

const REG_PATH = '/fog/service/noderegister.php';
const REG_SECRET = 'storage-secret-value';
$now = 1800000000;

/**
 * Every code the endpoint answered and every line it logged.
 */
class RegSeen
{
    /** @var array */
    public static $codes = [];
    /** @var array */
    public static $lines = [];
}

/**
 * One HMAC request: [headers, body].
 */
function regMac($command, array $fields, $time, $nonce = '', $secret = REG_SECRET, $path = REG_PATH)
{
    $nonce = '' === $nonce ? NodeIdentity::newNonce() : $nonce;
    $body = (string)json_encode(['command' => $command, 'fields' => $fields], JSON_UNESCAPED_SLASHES);
    return [
        [
            'x-fog-node-time' => (string)$time,
            'x-fog-node-nonce' => $nonce,
            'x-fog-node-mac' => NodeRegisterEndpoint::mac($secret, $command, $path, $time, $nonce, $body),
        ],
        $body
    ];
}

/**
 * One key-signed request: [headers, body].
 */
function regKey($file, $fp, array $fields, $time, $nonce = '', $path = REG_PATH)
{
    $nonce = '' === $nonce ? NodeIdentity::newNonce() : $nonce;
    $body = (string)json_encode(['command' => 'nodeIp', 'fields' => $fields], JSON_UNESCAPED_SLASHES);
    return [
        [
            'x-fog-node-key' => $fp,
            'x-fog-node-time' => (string)$time,
            'x-fog-node-nonce' => $nonce,
            'x-fog-node-sig' => (string)NodeIdentity::sign($file, $path, $time, $nonce, $body),
        ],
        $body
    ];
}

/**
 * Does one request, and returns [code, payload]. Every code and log line is
 * kept.
 */
function regCall(array $headers, $body, $now, $remote, $method = 'POST', $secret = REG_SECRET, $path = REG_PATH)
{
    $out = NodeRegisterEndpoint::handle(
        $headers,
        $method,
        $path,
        $body,
        $now,
        $remote,
        $secret,
        static function ($line) {
            RegSeen::$lines[] = $line;
        }
    );
    RegSeen::$codes[] = $out[0];
    return $out;
}

/**
 * The rows of nfsGroupMembers at an address.
 */
function regRows(\PDO $pdo, $ip)
{
    $st = $pdo->prepare('SELECT * FROM `nfsGroupMembers` WHERE `ngmHostname` = ? ORDER BY `ngmID`');
    $st->execute([$ip]);
    return $st->fetchAll(\PDO::FETCH_ASSOC);
}

function regCount(\PDO $pdo)
{
    return (int)$pdo->query('SELECT COUNT(*) FROM `nfsGroupMembers`')->fetchColumn();
}

$newFields = [
    'name' => 'nodeone', 'path' => '/images', 'ftppath' => '/images', 'snapinpath' => '/opt/fog/snapins',
    'sslpath' => '/opt/fog/snapins/ssl', 'ip' => '10.0.5.1', 'maxClients' => '10', 'user' => 'fogproject',
    'pass' => 'node-ftp-pass', 'interface' => 'eth0', 'bandwidth' => '1', 'webroot' => '/fog',
];

// No storage group at all: a conflict, and nothing is written.
list($h, $b) = regMac('newNode', $newFields, $now);
list($code) = regCall($h, $b, $now, '10.0.5.1');
$t->check('no storage group is a 409', 409 === $code && 0 === regCount($pdo));

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'two'), (3, 'three')");

// A good newNode.
list($h, $b) = regMac('newNode', $newFields, $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.1');
$rows = regRows($pdo, '10.0.5.1');
$t->check('a good newNode is accepted', 200 === $code && true === ($out['changed'] ?? null) && 1 === count($rows));
$t->check(
    'the record carries the posted fields and the lowest group',
    1 === count($rows) && 'nodeone' === $rows[0]['ngmMemberName'] && '/fog' === $rows[0]['ngmWebroot']
    && '2' === (string)$rows[0]['ngmGroupID'] && 'node-ftp-pass' === $rows[0]['ngmPass']
    && '1' === $rows[0]['ngmIsEnabled']
);
$t->check(
    'the master flag, key and pin are empty',
    1 === count($rows) && '' === $rows[0]['ngmIsMasterNode'] && '' === $rows[0]['ngmKey'] && '' === $rows[0]['ngmTlsPin']
);
$t->check(
    'the nonce is stored with the hmac marker of the source address',
    'hmac:10.0.5.1' === $pdo->query(
        'SELECT `nrnFingerprint` FROM `nodeReportNonces` WHERE `nrnNonce` = ' . $pdo->quote($h['x-fog-node-nonce'])
    )->fetchColumn()
);

// The same request again: a replay.
list($code) = regCall($h, $b, $now, '10.0.5.1');
$t->check('the same request again is refused (replayed nonce)', 401 === $code && 1 === regCount($pdo));

// A record at the address is a repeat: no change, even with other values.
$again = ['pass' => 'other', 'name' => 'renamed', 'user' => 'x'] + $newFields;
list($h, $b) = regMac('newNode', $again, $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.1');
$rows = regRows($pdo, '10.0.5.1');
$t->check(
    'a second newNode at the address answers ok and changes nothing',
    200 === $code && false === $out['changed'] && 1 === regCount($pdo)
    && 'node-ftp-pass' === $rows[0]['ngmPass'] && 'nodeone' === $rows[0]['ngmMemberName']
);

// An installer upgrade reports the filesystem UUID through the same newNode request.
list($h, $b) = regMac('newNode', ['filesystemUUID' => 'ABCD-0123'] + $newFields, $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.1');
$t->check('the existing installer registration records its default UUID', 200 === $code && true === $out['changed']
    && 'abcd-0123' === $pdo->query('SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpDefault = 1')->fetchColumn());
list($h, $b) = regMac('newNode', ['filesystemUUID' => 'ABCD-5678'] + $newFields, $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.1');
$t->check('re-registration does not replace a recorded UUID', 200 === $code && false === $out['changed']
    && 'abcd-0123' === $pdo->query('SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpDefault = 1')->fetchColumn());

// Tampering of the body: the master flag, key, pin and a group that is not there.
$tamper = [
    'ip' => '10.0.5.2', 'name' => 'nodetwo', 'user' => 'u', 'pass' => 'p', 'storagegroupID' => '99',
    'isMaster' => '1', 'ngmIsMasterNode' => '1', 'key' => 'stolen', 'ngmKey' => 'stolen',
    'tlsPin' => 'pinned', 'ngmTlsPin' => 'pinned', 'master' => '1',
] + $newFields;
unset($tamper['bandwidth']);
list($h, $b) = regMac('newNode', $tamper, $now);
list($code) = regCall($h, $b, $now, '10.0.5.2');
$rows = regRows($pdo, '10.0.5.2');
$t->check(
    'isMaster, key and pin of the body are ignored',
    200 === $code && 1 === count($rows) && '' === $rows[0]['ngmIsMasterNode']
    && '' === $rows[0]['ngmKey'] && '' === $rows[0]['ngmTlsPin']
);
$t->check('a group that does not exist falls back to the lowest', 1 === count($rows) && '2' === (string)$rows[0]['ngmGroupID']);
$t->check('no bandwidth in the body is no limit (#3443)', 1 === count($rows) && '0' === (string)$rows[0]['ngmBandwidthLimit']);
$grp = $newFields;
$grp['ip'] = '10.0.5.3';
$grp['name'] = 'nodethree';
$grp['storagegroupID'] = '3';
list($h, $b) = regMac('newNode', $grp, $now);
regCall($h, $b, $now, '10.0.5.3');
$rows = regRows($pdo, '10.0.5.3');
$t->check('a group that exists is taken', 1 === count($rows) && '3' === (string)$rows[0]['ngmGroupID']);
$dup = $newFields;
$dup['ip'] = '10.0.5.4';
$dup['name'] = 'nodeone';
list($h, $b) = regMac('newNode', $dup, $now);
list($code) = regCall($h, $b, $now, '10.0.5.4');
$rows = regRows($pdo, '10.0.5.4');
$t->check(
    'a name that is taken falls back to the address, and the other record is kept',
    200 === $code && 1 === count($rows) && '10.0.5.4' === $rows[0]['ngmMemberName']
    && 'nodeone' === regRows($pdo, '10.0.5.1')[0]['ngmMemberName']
);

// The source address.
$before = regCount($pdo);
$wrong = ['ip' => '10.0.5.9'] + $newFields;
list($h, $b) = regMac('newNode', $wrong, $now);
list($code) = regCall($h, $b, $now, '10.0.5.5');
$t->check('a newNode for another address than the source is refused (403)', 403 === $code && $before === regCount($pdo));
list($h, $b) = regMac('newNode', ['ip' => '10.0.5.5'] + $newFields, $now);
list($code) = regCall($h, $b, $now, 'not-an-ip');
$t->check('a source that is not an address is refused', 403 === $code && $before === regCount($pdo));

// The proof.
$good = ['ip' => '10.0.5.6', 'name' => 'nodesix'] + $newFields;
list($h, $b) = regMac('newNode', $good, $now, '', 'a-wrong-secret');
list($code) = regCall($h, $b, $now, '10.0.5.6');
$t->check('a bad HMAC is refused', 401 === $code && $before === regCount($pdo));
list($h, $b) = regMac('newNode', $good, $now);
list($code) = regCall($h, str_replace('nodesix', 'nodesex', $b), $now, '10.0.5.6');
$t->check('a body that changed after signing is refused', 401 === $code && $before === regCount($pdo));
list($h, $b) = regMac('newNode', $good, $now, '', REG_SECRET, '/fog/service/other.php');
list($code) = regCall($h, $b, $now, '10.0.5.6');
$t->check('an HMAC for another path is refused', 401 === $code);
// The command is under the HMAC: a nodePass body with a newNode MAC.
list($h, $b) = regMac('newNode', $good, $now);
$swapped = str_replace('"command":"newNode"', '"command":"nodePass"', $b);
list($code) = regCall($h, $swapped, $now, '10.0.5.6');
$t->check('a command changed after signing is refused', 401 === $code);
list($h, $b) = regMac('newNode', $good, $now - 301);
list($code) = regCall($h, $b, $now, '10.0.5.6');
$t->check('a time 301 seconds old is refused', 401 === $code && $before === regCount($pdo));
list($h, $b) = regMac('newNode', $good, $now + 301);
list($code) = regCall($h, $b, $now, '10.0.5.6');
$t->check('a time 301 seconds ahead is refused', 401 === $code);
list($h, $b) = regMac('newNode', $good, $now, 'short');
list($code) = regCall($h, $b, $now, '10.0.5.6');
$t->check('a nonce that is not 64 hex characters is refused', 401 === $code);
list($h, $b) = regMac('newNode', $good, $now);
unset($h['x-fog-node-mac']);
list($code) = regCall($h, $b, $now, '10.0.5.6');
$t->check('a missing HMAC header is refused', 401 === $code);
list($h, $b) = regMac('newNode', $good, $now);
list($code) = regCall($h, $b, $now, '10.0.5.6', 'POST', '');
$t->check('a master with no storage password refuses everything (503)', 503 === $code && $before === regCount($pdo));
list($h, $b) = regMac('newNode', $good, $now);
list($code) = regCall($h, $b, $now, '10.0.5.6', 'GET');
$t->check('a GET is refused', 405 === $code);
list($code) = regCall($h, str_repeat('x', NodeRegisterEndpoint::MAX_BODY + 1), $now, '10.0.5.6');
$t->check('an oversize body is refused', 413 === $code);
// The entry point refuses an oversize Content-Length before it reads the body,
// so handle() never sees it. Its own 413 logs one line like the other refusals.
$entry = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/noderegister.php');
$cap = 1 === preg_match('/if \(\$length > NodeRegisterEndpoint::MAX_BODY\) \{(.*?)\n\}/s', $entry, $capBlock)
    ? $capBlock[1] : '';
$t->check(
    'the entry point logs its 413 refusal',
    false !== strpos($cap, 'http_response_code(413)') && 1 === preg_match('/error_log\(.*\(413\)/s', $cap)
);
list($h, $b) = regMac('dropEverything', $good, $now);
list($code) = regCall($h, $b, $now, '10.0.5.6');
$t->check('an unknown command is refused (400)', 400 === $code);
list($code) = regCall($h, 'not json', $now, '10.0.5.6');
$t->check('a body that is not JSON is refused (400)', 400 === $code);
list($h, $b) = regMac('newNode', $good, $now);
list($code) = regCall($h, $b, $now, '10.0.5.6');
$t->check('the true request still goes through after those refusals', 200 === $code && 1 === count(regRows($pdo, '10.0.5.6')));

// nodePass. Node 10.0.5.1 and node 10.0.5.2 are two machines.
$other = regRows($pdo, '10.0.5.2')[0];
list($h, $b) = regMac('nodePass', ['ip' => '10.0.5.1', 'user' => 'newuser', 'pass' => 'newpass'], $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.1');
$mine = regRows($pdo, '10.0.5.1')[0];
$t->check(
    'nodePass changes the user and password of the record at the source address',
    200 === $code && true === $out['changed'] && 'newuser' === $mine['ngmUser'] && 'newpass' === $mine['ngmPass']
);
$t->check(
    'nodePass touches no other column of that record',
    'nodeone' === $mine['ngmMemberName'] && '/images' === $mine['ngmRootPath'] && '' === $mine['ngmIsMasterNode']
);
$t->check('the answer carries no password', false === strpos((string)json_encode($out), 'newpass'));
$t->check('the record of another node is untouched', regRows($pdo, '10.0.5.2')[0] === $other);
list($h, $b) = regMac('nodePass', ['ip' => '10.0.5.1', 'user' => 'newuser', 'pass' => 'newpass'], $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.1');
$t->check('the same credentials again change nothing', 200 === $code && false === $out['changed']);
list($h, $b) = regMac('nodePass', ['ip' => '10.0.5.2', 'user' => 'evil', 'pass' => 'evil'], $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.1');
$t->check(
    'nodePass for the record of another node is refused (403)',
    403 === $code && regRows($pdo, '10.0.5.2')[0] === $other && false === strpos((string)json_encode($out), $other['ngmPass'])
);
list($h, $b) = regMac('nodePass', ['ip' => '10.0.5.77', 'user' => 'u', 'pass' => 'p'], $now);
list($code) = regCall($h, $b, $now, '10.0.5.77');
$t->check('nodePass at an address with no record is a conflict (409)', 409 === $code);

// nodeIp. Node 10.0.5.1 and 10.0.5.2 get a report key each.
list($fileA, $pemA, $fpA) = nodeReportRigKey($dir, 'a.key');
list($fileB, $pemB, $fpB) = nodeReportRigKey($dir, 'b.key');
list($fileX, $pemX, $fpX) = nodeReportRigKey($dir, 'x.key');
$idA = (int)regRows($pdo, '10.0.5.1')[0]['ngmID'];
$idB = (int)regRows($pdo, '10.0.5.2')[0]['ngmID'];
NodeIdentity::enroll([$idA], $pemA);
NodeIdentity::enroll([$idB], $pemB);
$move = ['oldip' => '10.0.5.1', 'ip' => '10.0.5.50', 'interface' => 'eth1'];

list($h, $b) = regMac('nodeIp', $move, $now);
list($code) = regCall($h, $b, $now, '10.0.5.50');
$t->check('the storage password alone cannot move an address (403)', 403 === $code && 1 === count(regRows($pdo, '10.0.5.1')));
list($h, $b) = regKey($fileX, $fpX, $move, $now);
list($code) = regCall($h, $b, $now, '10.0.5.50');
$t->check('a key the master has never seen is refused', 401 === $code && 1 === count(regRows($pdo, '10.0.5.1')));
list($h, $b) = regKey($fileB, $fpB, $move, $now);
list($code) = regCall($h, $b, $now, '10.0.5.50');
$t->check(
    'the key of another node cannot move this node (403)',
    403 === $code && 1 === count(regRows($pdo, '10.0.5.1')) && 0 === count(regRows($pdo, '10.0.5.50'))
);
list($h, $b) = regKey($fileA, $fpA, $move, $now);
list($code) = regCall($h, $b, $now, '10.0.5.77');
$t->check('a move to an address other than the source is refused (403)', 403 === $code && 1 === count(regRows($pdo, '10.0.5.1')));
list($h, $b) = regKey($fileA, $fpA, ['ip' => '10.0.5.2'] + $move, $now);
list($code) = regCall($h, $b, $now, '10.0.5.2');
$t->check('a move to an address another record holds is refused (409)', 409 === $code && 1 === count(regRows($pdo, '10.0.5.1')));
list($h, $b) = regKey($fileA, $fpA, ['ip' => '127.0.0.1'] + $move, $now);
list($code) = regCall($h, $b, $now, '127.0.0.1');
$t->check('a move to a loopback address is refused (400)', 400 === $code && 1 === count(regRows($pdo, '10.0.5.1')));
list($h, $b) = regKey($fileA, $fpA, ['interface' => 'eth0; x'] + $move, $now);
list($code) = regCall($h, $b, $now, '10.0.5.50');
$t->check('an interface that is not an interface name is refused (400)', 400 === $code);
list($h, $b) = regKey($fileA, $fpA, ['oldip' => '10.0.5.2'] + $move, $now);
list($code) = regCall($h, $b, $now, '10.0.5.50');
$t->check(
    'a key cannot name a record of another node as oldip (403)',
    403 === $code && 1 === count(regRows($pdo, '10.0.5.2'))
);
list($h, $b) = regKey($fileA, $fpA, $move, $now, '', '/fog/service/other.php');
list($code) = regCall($h, $b, $now, '10.0.5.50');
$t->check('a signature for another path is refused', 401 === $code);
// The new address is also one of node B, so both records are one machine, and
// the folder of node A is above an extra pool of node B (#3995).
$rootA = rtrim((string)regRows($pdo, '10.0.5.1')[0]['ngmRootPath'], '/');
$pdo->prepare('INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`) VALUES (?, ?, ?)')
    ->execute([$idB, $rootA . '/pool', $rootA . '/pool']);
$pdo->exec("INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES ($idB, '10.0.5.50', 4)");
list($h, $b) = regKey($fileA, $fpA, $move, $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.50');
$t->check(
    'a move that puts a folder above a pool of the same machine is refused (409), and the record stays: ' . json_encode($out),
    409 === $code && 1 === count(regRows($pdo, '10.0.5.1')) && 0 === count(regRows($pdo, '10.0.5.50'))
);
$t->check(
    '...and the answer names no other node and no folder',
    false !== strpos($out['error'], 'overlap') && false === strpos($out['error'], $rootA)
    && false === strpos($out['error'], (string)regRows($pdo, '10.0.5.2')[0]['ngmMemberName'])
);
// The same for a new record from an extra address of node B.
$count = regCount($pdo);
list($h, $b) = regMac('newNode', ['ip' => '10.0.5.50', 'name' => 'nodenew', 'path' => $rootA . '/pool/in'] + $newFields, $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.50');
$t->check(
    'a new node with a folder in a pool of the same machine is refused (409), with no row and no name: ' . json_encode($out),
    409 === $code && $count === regCount($pdo) && NodeRegisterEndpoint::OVERLAP === $out['error']
    && false === strpos($out['error'], $rootA)
    && false === strpos($out['error'], (string)regRows($pdo, '10.0.5.2')[0]['ngmMemberName'])
);
$pdo->exec('DELETE FROM `nodeAddresses`');
list($h, $b) = regKey($fileA, $fpA, $move, $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.50');
$moved = regRows($pdo, '10.0.5.50');
$t->check(
    'the key of the node moves its record to the source address, with the interface',
    200 === $code && true === $out['changed'] && 1 === count($moved) && (int)$moved[0]['ngmID'] === $idA
    && 'eth1' === $moved[0]['ngmInterface'] && 'nodeone' === $moved[0]['ngmMemberName']
    && 0 === count(regRows($pdo, '10.0.5.1'))
);
$t->check('the group, user and password of the moved record stay', '2' === (string)$moved[0]['ngmGroupID'] && 'newpass' === $moved[0]['ngmPass']);
list($code) = regCall($h, $b, $now, '10.0.5.50');
$t->check('the same request again is refused (replayed nonce)', 401 === $code);
list($h, $b) = regKey($fileA, $fpA, ['oldip' => '10.0.5.50'] + $move, $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.50');
$t->check('a move to the address the record has is a repeat, with no change', 200 === $code && false === $out['changed']);
// An UPDATE that changes no row (the record moved between the read and the
// write) is no move: a trigger keeps the address and the interface, as a
// concurrent move would have.
$pdo->exec(
    'CREATE TRIGGER `reg_keep_address` BEFORE UPDATE ON `nfsGroupMembers` FOR EACH ROW'
    . ' SET NEW.`ngmHostname` = OLD.`ngmHostname`, NEW.`ngmInterface` = OLD.`ngmInterface`'
);
list($h, $b) = regKey($fileA, $fpA, ['oldip' => '10.0.5.50', 'ip' => '10.0.5.60'], $now);
list($code, $out) = regCall($h, $b, $now, '10.0.5.60');
$pdo->exec('DROP TRIGGER `reg_keep_address`');
$t->check(
    'a move whose UPDATE changed no row is a conflict (409), not a success',
    409 === $code && isset($out['error']) && 1 === count(regRows($pdo, '10.0.5.50'))
);
NodeIdentity::enroll([$idA], $pemX);
list($h, $b) = regKey($fileX, $fpX, ['oldip' => '10.0.5.50', 'ip' => '10.0.5.51'], $now);
list($code) = regCall($h, $b, $now, '10.0.5.51');
$t->check('a pending key moves nothing', 401 === $code && 1 === count(regRows($pdo, '10.0.5.50')));

// Every refusal logged one line, none is a 404, and no line holds a password.
$refusals = count(array_filter(RegSeen::$codes, static function ($c) {
    return 200 !== $c;
}));
$refusalLines = array_filter(RegSeen::$lines, static function ($l) {
    return false !== strpos($l, ' refused (');
});
$doneLines = array_filter(RegSeen::$lines, static function ($l) {
    return false !== strpos($l, ' done');
});
$t->check('every refusal logged exactly one line', $refusals === count($refusalLines) && $refusals > 20);
// newNode (two or more), nodePass and the one nodeIp that landed.
$t->check(
    'a change that landed logs one done line, and every line is a refusal or a done',
    count($doneLines) >= 4 && count($doneLines) + $refusals === count(RegSeen::$lines)
);
$t->check('no answer is a 404', !in_array(404, RegSeen::$codes, true));
$joined = implode("\n", RegSeen::$lines);
$t->check(
    'no log line holds a password',
    false === strpos($joined, 'node-ftp-pass') && false === strpos($joined, 'newpass') && false === strpos($joined, REG_SECRET)
);

$t->finish();
