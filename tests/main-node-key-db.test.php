<?php
/**
 * The main server makes and trusts its own node key (#3128, ADR 0063 D15).
 *
 * Runs the real maintenance/main_node_key.php in a child process, against a
 * scratch database and a scratch PKI folder:
 *  - the key is made once, in a 0700 folder with mode 0600, and is trusted
 *    for each node record at an address of this machine, and for no other;
 *  - a second run changes nothing, and the script never prints a key;
 *  - a key file that a former storage node install left keeps its key, and
 *    only root can read it after the run;
 *  - a different key that is trusted already stays, and the new one waits;
 *  - an address of another machine, a value that is not an address, an
 *    address with no node record and a storage node install trust nothing;
 *  - a node record that moves to another address keeps its trusted key;
 *  - the SSH host keys of this machine are stored for a trusted key only, and a
 *    failure of that does not fail the node key (#3995);
 *  - the signed file check of a copied image accepts the enrolled key, and
 *    refuses it before it is enrolled.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_mainkey_<pid>.
 *
 * Usage: php tests/main-node-key-db.test.php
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
    echo "SKIP main node key: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\ContentEndpoint;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeSshHostKeys;

$pdo = nodeReportRigOpen('mainkey');
$t = new FogChecks();

$tmp = (string)tempnam(sys_get_temp_dir(), 'fog-mainkey-');
unlink($tmp);
foreach (['maintenance', 'commons', 'store/path7', 'spool/queue', 'spool/results'] as $dir) {
    mkdir($tmp . '/' . $dir, 0700, true);
}
register_shutdown_function(static function () use ($tmp): void {
    exec('rm -rf ' . escapeshellarg($tmp));
});

// The script loads ../commons/base.inc.php, so a copy of it runs beside a
// stub that boots the application against the scratch database.
$src = dirname(__DIR__) . '/packages/web/maintenance/main_node_key.php';
if (!is_file($src)) {
    $t->check('maintenance/main_node_key.php exists', false);
    $t->finish();
    exit(1);
}
copy($src, $tmp . '/maintenance/main_node_key.php');
file_put_contents(
    $tmp . '/commons/base.inc.php',
    '<?php
define("FOG_PKI_DIR", getenv("MAINKEY_PKI"));
define("DATABASE_USERNAME", getenv("MAINKEY_DBUSER"));
require getenv("MAINKEY_LIB") . "/directory-db-connect.php";
FogTestHarness::boot("main-node-key-child");
// The exit status of the child is the one of the script.
FogTestHarness::markVerdict();
directoryTestBindPdodb(directoryTestPdo());
'
);
/**
 * Runs the script once.
 *
 * @param string   $pki    The PKI folder.
 * @param string[] $args   The arguments.
 * @param string   $dbUser The database user: fogstorage is a storage node.
 *
 * @return array{0: int, 1: string} exit status and stdout
 */
$run = static function (string $pki, array $args, string $dbUser = 'fogmaster') use ($tmp): array {
    $cmd = 'MAINKEY_PKI=' . escapeshellarg($pki) . ' MAINKEY_DBUSER=' . escapeshellarg($dbUser)
        . ' MAINKEY_LIB=' . escapeshellarg(__DIR__ . '/lib') . ' ' . escapeshellarg(PHP_BINARY)
        . ' -d display_errors=stderr ' . escapeshellarg($tmp . '/maintenance/main_node_key.php');
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg($arg);
    }
    exec($cmd, $out, $status);
    return [$status, implode("\n", $out)];
};
$mode = static function (string $path): int {
    clearstatcache();
    return is_link($path) || !file_exists($path) ? -1 : fileperms($path) & 0777;
};
$trusted = static function () use ($pdo): array {
    return array_map('intval', $pdo->query(
        'SELECT `niNodeID` FROM `nodeIdentities` ORDER BY `niNodeID`'
    )->fetchAll(\PDO::FETCH_COLUMN));
};

// Two addresses that this machine holds: loopback, and one of a real NIC.
$here = '127.0.0.1';
$other = '';
foreach (net_get_interfaces() ?: [] as $interface) {
    foreach ((array)($interface['unicast'] ?? []) as $entry) {
        $address = (string)($entry['address'] ?? '');
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && 0 !== strpos($address, '127.')) {
            $other = $address;
        }
    }
}

// Records 1 and 3 are this machine, 2 is another node of the group.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
nodeReportRigNode($pdo, 1, 1, true, $here);
nodeReportRigNode($pdo, 2, 1, false, '192.0.2.2');
nodeReportRigNode($pdo, 3, 1, false, $here);

// --- 1. Refusals: no key is trusted, and no key is made --------------------
$pki = $tmp . '/pki-refused';
foreach ([
    'the address of another node' => ['--ip=192.0.2.2'],
    'an address that no interface holds' => ['--ip=192.0.2.77'],
    'a host name' => ['--ip=localhost'],
    'an empty address' => ['--ip=']
] as $label => $args) {
    list($status, $out) = $run($pki, $args);
    $t->check(
        "$label is refused with one line (exit $status, got: $out)",
        1 === $status && '' !== $out && false === strpos($out, "\n")
            && [] === $trusted() && !file_exists($pki . '/node/identity.key')
    );
}
foreach (['no argument' => [], 'an unknown argument' => ['--address=' . $here], 'two arguments' => ['--ip=' . $here, '--ip=' . $here]] as $label => $args) {
    list($status) = $run($pki, $args);
    $t->check("$label is bad usage (exit $status)", 2 === $status && [] === $trusted());
}
list($status, $out) = $run($pki, ['--ip=' . $here], 'fogstorage');
$t->check(
    "a storage node install does nothing (exit $status, got: $out)",
    0 === $status && '' === $out && [] === $trusted() && !file_exists($pki . '/node/identity.key')
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '192.0.2.9' WHERE `ngmID` IN (1, 3)");
$nodeCount = (int)$pdo->query('SELECT COUNT(*) FROM `nfsGroupMembers`')->fetchColumn();
list($status, $out) = $run($pki, ['--ip=' . $here]);
$t->check(
    "an address with no node record is reported, and no record is made (exit $status, got: $out)",
    1 === $status && false !== strpos($out, $here) && [] === $trusted()
        && $nodeCount === (int)$pdo->query('SELECT COUNT(*) FROM `nfsGroupMembers`')->fetchColumn()
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '$here' WHERE `ngmID` IN (1, 3)");

// --- 2. The first run makes the key and trusts it --------------------------
$pki = $tmp . '/pki';
$keyFile = $pki . '/node/identity.key';
list($status, $out) = $run($pki, ['--ip=' . $here]);
$t->check("the first run succeeds with one line (exit $status, got: $out)", 0 === $status && '' !== $out && false === strpos($out, "\n"));
$t->check('no key is printed', false === strpos($out, 'KEY') && false === strpos($out, 'BEGIN'));
$t->check('the folder is 0700', 0700 === $mode($pki . '/node'));
$t->check('the key is 0600', 0600 === $mode($keyFile));
$fp = NodeIdentity::fingerprint((string)NodeIdentity::publicKeyOf($keyFile));
$found = NodeIdentity::lookup($fp);
$t->check(
    'the key is trusted for the records of this machine only',
    [1, 3] === ($found['nodeIDs'] ?? null) && [1, 3] === $trusted()
);

// --- 3. A second run changes nothing ---------------------------------------
$bytes = (string)@file_get_contents($keyFile);
$rows = $pdo->query('SELECT * FROM `nodeIdentities`')->fetchAll(\PDO::FETCH_ASSOC);
list($status) = $run($pki, ['--ip=' . $here]);
$t->check(
    "a second run keeps the key and the rows (exit $status)",
    0 === $status && '' !== $bytes && $bytes === file_get_contents($keyFile)
        && $rows === $pdo->query('SELECT * FROM `nodeIdentities`')->fetchAll(\PDO::FETCH_ASSOC)
);

// --- 4. A former storage node: the web user's group could read the key -----
chmod($pki . '/node', 0750);
chmod($keyFile, 0640);
list($status) = $run($pki, ['--ip=' . $here]);
$t->check(
    "a key that a storage node install left is kept, and is root only now (exit $status)",
    0 === $status && $bytes === (string)@file_get_contents($keyFile)
        && 0700 === $mode($pki . '/node') && 0600 === $mode($keyFile)
        && 'enrolled' === NodeIdentity::stateOf(1)['state']
);

// --- 5. The address of this server changes ---------------------------------
if ('' === $other) {
    echo "  --    no second address on this machine: the move is not tested\n";
} else {
    // As updateStorageNodeAddress does: the same record, a new address.
    $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmHostname` = ? WHERE `ngmID` = 1')->execute([$other]);
    list($status) = $run($pki, ['--ip=' . $other]);
    $state = NodeIdentity::stateOf(1);
    $t->check(
        "a record that moved keeps its trusted key (exit $status)",
        0 === $status && 'enrolled' === $state['state'] && $fp === $state['fingerprint']
    );

    // #4065: the installer's address is not the one the record holds.
    $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmHostname` = ? WHERE `ngmID` IN (1, 3)')->execute([$other]);
    $pdo->exec('DELETE FROM `nodeIdentities`');
    // A name that resolves to this machine, and an external node at its address.
    nodeReportRigNode($pdo, 4, 1, false, 'localhost');
    nodeReportRigNode($pdo, 5, 1, false, $other);
    $pdo->exec('UPDATE `nfsGroupMembers` SET `ngmIsExternal` = 1 WHERE `ngmID` = 5');
    list($status, $out) = $run($pki, ['--ip=' . $here]);
    $t->check(
        "a record at another address of this machine gets the key, and a node with another address, a name or a NAS does not (exit $status, got: $out)",
        0 === $status && [1, 3] === $trusted()
    );
    $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` IN (4, 5)');
    $filter = static function (string $dbUser) use ($tmp, $pki): array {
        exec(
            'MAINKEY_PKI=' . escapeshellarg($pki) . ' MAINKEY_DBUSER=' . $dbUser . ' MAINKEY_LIB=' . escapeshellarg(__DIR__ . '/lib')
            . ' ' . escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r '
            . escapeshellarg('require "' . $tmp . '/commons/base.inc.php"; echo json_encode(FOG\\Service\\FOGService::installerNodeFilter("192.0.2.50"));'),
            $lines
        );
        return (array)(json_decode(implode('', $lines), true)['ip'] ?? []);
    };
    $t->check('a storage node install matches the given address only', ['192.0.2.50'] === $filter('fogstorage'));
    $t->check('the main server matches its other addresses too', in_array($other, $filter('fogmaster'), true));
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '$here' WHERE `ngmID` IN (1, 3)");
}

// --- 6. A different key never replaces a trusted one -----------------------
$lost = $tmp . '/pki-lost';
list($status, $out) = $run($lost, ['--ip=' . $here]);
$newFp = NodeIdentity::fingerprint((string)NodeIdentity::publicKeyOf($lost . '/node/identity.key'));
$state = NodeIdentity::stateOf(1);
$t->check(
    "the trusted key stays and the new one waits for an admin (exit $status, got: $out)",
    0 === $status && 'pending' === $state['state'] && $fp === $state['fingerprint']
        && '' !== $newFp && $newFp === $state['pending'] && false !== strpos($out, 'approve')
);
$t->check('the key that waits is not trusted', null === NodeIdentity::lookup($newFp));

// --- The SSH host keys of this machine (#3995) -----------------------------
$hostKeys = static function () use ($pdo): array {
    return $pdo->query('SELECT `niNodeID`, `niSshHostKeys` FROM `nodeIdentities` ORDER BY `niNodeID`')
        ->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$pdo->exec('UPDATE `nodeIdentities` SET `niSshHostKeys` = NULL');
$run($lost, ['--ip=' . $here]);
$t->check('a key that waits stores no SSH host keys', [1 => null, 3 => null] === $hostKeys());
$own = NodeSshHostKeys::parse(NodeSshHostKeys::ofThisMachine());
$pdo->exec("UPDATE `nodeIdentities` SET `niFingerprint` = '$newFp' WHERE `niNodeID` = 3");
$run($pki, ['--ip=' . $here]);
$t->check('a record that waits does not stop the SSH host keys of the others', [1 => $own, 3 => null] === $hostKeys());
$pdo->exec("UPDATE `nodeIdentities` SET `niFingerprint` = '$fp', `niPendingKey` = NULL, `niPendingFingerprint` = NULL WHERE `niNodeID` = 3");
list($status, $out) = $run($pki, ['--ip=' . $here]);
$t->check(
    (null === $own ? 'no SSH host keys on this machine: the line says so' : 'the trusted key stores those of this machine')
        . " (exit $status, got: $out)",
    0 === $status && [1 => $own, 3 => $own] === $hostKeys() && (null === $own) === (false !== strpos($out, 'were not found'))
);
$pdo->exec('ALTER TABLE `nodeIdentities` RENAME COLUMN `niSshHostKeys` TO `niAway`');
list($status, $out) = $run($pki, ['--ip=' . $here]);
$pdo->exec('ALTER TABLE `nodeIdentities` RENAME COLUMN `niAway` TO `niSshHostKeys`');
$t->check(
    "SSH host keys that cannot be stored do not fail the node key (exit $status, got: $out)",
    0 === $status && 0 === strpos($out, 'The node key of this server is trusted.')
        && false === strpos($out, 'node key was not stored') && (null === $own || false !== strpos($out, 'were not stored'))
);

// --- 7. The signed file check of a copied image ----------------------------
nodeReportRigImage($pdo, 7, 3);
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (7, 1, 1)');
file_put_contents($tmp . '/store/path7/data.img', 'copied data');
$io = [
    'isLocal' => static function (string $host): bool {
        return '192.0.2.2' === $host;
    },
    'replicaPool' => static function () use ($tmp): string {
        return (string)realpath($tmp . '/store');
    },
    'replicaHashDir' => static function () use ($tmp): string {
        return $tmp . '/spool';
    }
];
$ask = static function (string $key) use ($io, $here): int {
    $time = (string)time();
    $op = ContentEndpoint::REPLICA_FILE_INFO;
    return (int)ContentEndpoint::handle(
        null,
        ['op' => $op, 'imageid' => '7', 'nodeid' => '2', 'path' => 'data.img'],
        $io,
        [
            'id' => '1',
            'time' => $time,
            'addr' => $here,
            'sig' => (string)NodeIdentity::signText(
                $key,
                ContentEndpoint::nodeText($op, '7', '2', 'data.img', '1', $time)
            )
        ]
    )['status'];
};
$got = $ask($keyFile);
$t->check("the signed file check of the main server is accepted (got $got)", in_array($got, [200, 202], true));
$got = $ask($lost . '/node/identity.key');
$t->check("a key that waits for an admin is refused (got $got)", 401 === $got);
$pdo->exec('DELETE FROM `nodeIdentities`');
$got = $ask($keyFile);
$t->check("the same request with no enrolled key is refused (got $got)", 401 === $got);

$t->finish();
