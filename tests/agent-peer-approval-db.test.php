<?php

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent peer approval DB: FOG_TEST_DSN not set\n";
    exit(0);
}

$scratch = sys_get_temp_dir() . '/fog-peer-' . bin2hex(random_bytes(6));
mkdir($scratch, 0700);
mkdir($scratch . '/secrets', 0700);
mkdir($scratch . '/nodecert-staging', 0700);
define('FOG_PKI_DIR', $scratch);
define('FOG_BASE_DIR', $scratch);
file_put_contents($scratch . '/secrets/remote.key', bin2hex(random_bytes(32)));
register_shutdown_function(static function () use ($scratch) {
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($scratch, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($scratch);
});

require __DIR__ . '/lib/edit-field-db.php';
require __DIR__ . '/lib/agent-peer-approval-clock.php';

use FOG\Agent\Enrollment;
use FOG\Agent\PeerApproval;
use FOG\Agent\PeerApprovalTestClock;
use FOG\Agent\Seat;
use FOG\Auth\TokenScope;
use FOG\Db\SchemaReconciler;
use FOG\Service\ImagePull;
use FOG\Service\RemotePull;
use FOG\Util\RemoteSecret;

$pdo = efdBoot('peerapproval');
$t = new FogChecks();
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (10,'source-host'), (20,'target-host')");
$pdo->exec("INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary,hmPending) VALUES (20,'02:00:00:30:89:05',1,0)");
$pdo->exec("INSERT INTO globalSettings (settingKey,settingValue) VALUES ('FOG_HOST_IDENTIFY_SMBIOS','off')");
$pdo->exec("INSERT INTO apiTokens (atID,atUserID,atName,atHash,atEnabled) VALUES (11,1,'peer-token','fixture',1)");
$pin = str_repeat('A', 43) . '=';
$pair = $pdo->prepare(
    'INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin,rsTokenCipher,rsPeerApprovalTokenID)'
    . ' VALUES (3,?,?,?,?,11)'
);
$pair->execute(['Server A', 'https://server-a.example.test/fog', $pin, RemoteSecret::encrypt('test-peer-token')]);

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_csr_export(openssl_csr_new(['commonName' => 'test-device'], $key, ['digest_alg' => 'sha256']), $csr);
openssl_pkey_export($key, $testSigningKey);
file_put_contents($scratch . '/signing.key', $testSigningKey, LOCK_EX);
$fingerprint = Enrollment::fingerprint($csr);
$query = ['key' => $fingerprint, 'os' => 'linux', 'nonce' => str_repeat('b', 32)];

$enroll = $pdo->prepare(
    'INSERT INTO agentEnrollment (aeHostID,aeFingerprint,aeCSR,aeOS,aeState,aeDecidedVia)'
    . " VALUES (10,?,?,'linux','issued','admin')"
);
$enroll->execute([$fingerprint, $csr]);
Seat::bind(10, 'linux', $fingerprint, gmdate('Y-m-d H:i:s', time() + 3600), '0.1.50', gmdate('Y-m-d H:i:s'));
TokenScope::bind(1, [PeerApproval::PERMISSION]);
$t->check('the paired credential reads the current locally approved key', PeerApproval::approved(11, $query));
$t->check('an unpaired token ID is refused', !PeerApproval::approved(12, $query));
$t->check('an unknown key is refused', !PeerApproval::approved(11, ['key' => str_repeat('a', 64)] + $query));
TokenScope::bind(1, ['*']);
$t->check('a general API scope is insufficient', !PeerApproval::approved(11, $query));
TokenScope::bind(1, ['host.view']);
$t->check('an explicit unrelated permission is insufficient', !PeerApproval::approved(11, $query));
TokenScope::bind(1, [PeerApproval::PERMISSION]);
$pdo->exec("INSERT INTO users (uId,uName,uPass) VALUES (2,'pair-reader','fixture')");
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (1,'Allowed'),(2,'Other')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (1,2)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (2,10)');
$pdo->exec('UPDATE apiTokens SET atUserID=2 WHERE atID=11');
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(2));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => [PeerApproval::PERMISSION]]);
foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $prop => $value) {
    FogTestHarness::setStatic('SiteScope', $prop, $value);
}
TokenScope::bind(2, [PeerApproval::PERMISSION]);
$t->check('a source host outside the token owner site is refused', !PeerApproval::approved(11, $query));
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (1,10)');
$t->check('a source host inside the token owner site can be approved', PeerApproval::approved(11, $query));
$match = PeerApproval::lookup(11, $query);
$t->check('the source lookup names the pairing, enrollment and host', $match !== null
    && (int)$match['rsID'] === 3 && (int)$match['hostID'] === 10 && $match['hostName'] === 'source-host' && (int)$match['aeID'] > 0);
PeerApproval::auditAnswer($match);
$sourceAudit = $pdo->query("SELECT alText FROM auditLog WHERE alText LIKE 'approval answered for peer%'")->fetchAll(\PDO::FETCH_COLUMN);
$t->check('a positive source answer writes one audit row naming the pairing, user, enrollment and host', count($sourceAudit) === 1
    && strpos($sourceAudit[0], 'Server A (remote server 3, token user pair-reader, enrollment ' . $match['aeID'] . ', host source-host)') !== false);
$pdo->exec('RENAME TABLE auditLog TO auditLogHidden');
PeerApproval::auditAnswer($match);
$pdo->exec('RENAME TABLE auditLogHidden TO auditLog');
$t->check('a failed audit write does not change the source answer', PeerApproval::approved(11, $query));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
TokenScope::bind(1, [PeerApproval::PERMISSION]);
$pdo->exec('UPDATE apiTokens SET atUserID=1 WHERE atID=11');
$pdo->exec('UPDATE apiTokens SET atEnabled=0 WHERE atID=11');
$t->check('a revoked credential is refused', !PeerApproval::approved(11, $query));
$pdo->exec('UPDATE apiTokens SET atEnabled=1 WHERE atID=11');
$pdo->exec("UPDATE agentEnrollment SET aeDecidedVia='peer' WHERE aeHostID=10");
$t->check('a peer-backed decision cannot be reused transitively', !PeerApproval::approved(11, $query));
$pdo->exec("UPDATE agentEnrollment SET aeDecidedVia='admin' WHERE aeHostID=10");
Seat::remove(10, 'linux', 'tester');
$t->check('source revocation invalidates the approval', !PeerApproval::approved(11, $query));
$pdo->exec('DELETE FROM agentEnrollment WHERE aeHostID=10');
SchemaReconciler::applyConstraints(24);
$pdo->exec('DELETE FROM apiTokens WHERE atID=11');
$t->check('deleting a bearer clears its binding and preserves its paired server', $pdo->query(
    'SELECT rsPeerApprovalTokenID FROM remoteServers WHERE rsID=3'
)->fetchColumn() === null);
TokenScope::bind(1, null);

RemotePull::$resolver = static function () {
    return ['192.0.2.10'];
};
$request = [
    'protocol' => 1,
    'csr_pem' => $csr,
    'hostname' => 'test-device',
    'agent_version' => '0.1.50',
    'os' => 'linux',
    'identity' => ['macs' => ['02:00:00:30:89:05']]
];
$calls = 0;
$transport = new class {
    public string $mode = 'offline';

    /** @var array<string, list<string>> */
    public array $attempts = [];

    public function currentMode(): string
    {
        return $this->mode;
    }

    public function firstNonce(string $host): ?string
    {
        return $this->attempts[$host][0] ?? null;
    }
};
ImagePull::$fetcher = static function ($url, $options, $receive) use (&$calls, $transport, $t) {
    $calls++;
    $t->check('the request uses the pinned directed pairing token', in_array(
        'Authorization: Bearer test-peer-token',
        $options[CURLOPT_HTTPHEADER],
        true
    ) && substr($url, -strlen('/api/v1/agent-peer-approval')) === '/api/v1/agent-peer-approval');
    if ($transport->currentMode() === 'offline') {
        return ['status' => 0, 'error' => 'timeout'];
    }
    $q = json_decode($options[CURLOPT_POSTFIELDS], true);
    if ($transport->currentMode() === 'stale') {
        $q['nonce'] = str_repeat('c', 32);
    }
    $receive(json_encode(['approved' => $transport->currentMode() !== 'unapproved'] + $q), 200);
    return ['status' => 200, 'error' => ''];
};
$t->check('opt-in is off by default and creates native pending', Enrollment::handle($request, '192.0.2.20')[0] === 202);
$t->check('disabled pairing makes no peer request', $calls === 0);
$pdo->exec('UPDATE remoteServers SET rsPeerApprovalPull=1 WHERE rsID=3');
$t->check('invalid CSR is rejected before contacting the peer', Enrollment::handle(['csr_pem' => 'invalid'] + $request, '192.0.2.20')[0] === 400 && $calls === 0);
$t->check('offline source preserves native pending', Enrollment::handle($request, '192.0.2.20')[0] === 202 && $calls === 1);
$transport->mode = 'stale';
$t->check('an approval for another query is ignored', Enrollment::handle($request, '192.0.2.20')[0] === 202);
$transport->mode = 'unapproved';
$t->check('a peer without approval for the key leaves the request pending', Enrollment::handle($request, '192.0.2.20')[0] === 202);
$pdo->prepare(
    'INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin,rsTokenCipher,rsPeerApprovalPull) VALUES (4,?,?,?,?,1)'
)->execute(['Server C', 'https://server-c.example.test/fog', $pin, RemoteSecret::encrypt('test-peer-token')]);
$singlePeerFetcher = ImagePull::$fetcher;
$sourceA = 'approved';
$sourceC = 'approved';
$transport->mode = 'approved';
ImagePull::$fetcher = static function ($url, $options, $receive) use ($transport, &$sourceA, &$sourceC, $singlePeerFetcher) {
    $host = parse_url($url, PHP_URL_HOST);
    $transport->attempts[$host][] = json_decode($options[CURLOPT_POSTFIELDS], true)['nonce'];
    $transport->mode = $host === 'server-a.example.test' ? $sourceA : $sourceC;
    return $singlePeerFetcher($url, $options, $receive);
};
$selected = PeerApproval::request($fingerprint, 'linux');
$t->check('multiple eligible approvals produce one deterministic origin', $selected['rsName'] === 'Server A' && count($transport->attempts) === 1);
$transport->attempts = [];
$sourceA = 'offline';
$selected = PeerApproval::request($fingerprint, 'linux');
$t->check('unavailable first source does not veto an approved second source', $selected['rsName'] === 'Server C');
$nonceA = $transport->firstNonce('server-a.example.test');
$nonceC = $transport->firstNonce('server-c.example.test');
$t->check('each queried pairing gets a separate nonce', $nonceA !== null && $nonceC !== null && $nonceA !== $nonceC);
$pdo->exec('UPDATE remoteServers SET rsPeerApprovalPull=0 WHERE rsID=4');
$t->check('disabling the selected pair invalidates its evidence before issuance', !PeerApproval::stillEnabled($selected));
$pdo->exec('UPDATE remoteServers SET rsPeerApprovalPull=1 WHERE rsID=4');
PeerApprovalTestClock::$now += PeerApproval::TIMEOUT * 1000000000 + 1;
$t->check('expired evidence cannot be used even while its pairing is enabled', !PeerApproval::stillEnabled($selected));
$sourceC = 'unapproved';
$t->check('no reachable positive source preserves the pending path', PeerApproval::request($fingerprint, 'linux') === null);
$sourceC = 'approved';

// Use a normal denial on another host, so the seat-removed reason cannot
// independently block the peer approval under test.
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (30,'reopen-host')");
$pdo->exec("INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary,hmPending) VALUES (30,'02:00:00:41:71:05',1,0)");
$thirdKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_csr_export(openssl_csr_new(['commonName' => 'reopen-host'], $thirdKey, ['digest_alg' => 'sha256']), $thirdCSR);
$reopenRequest = ['csr_pem' => $thirdCSR, 'identity' => ['macs' => ['02:00:00:41:71:05']]] + $request;
$pdo->exec('UPDATE remoteServers SET rsPeerApprovalPull=0');
$t->check('the new host initially waits without peer approval', Enrollment::handle($reopenRequest, '192.0.2.20')[0] === 202);
$reopenID = (int)$pdo->query('SELECT aeID FROM agentEnrollment WHERE aeHostID=30')->fetchColumn();
$deniedRow = Enrollment::deny($reopenID, 'tester');
Enrollment::allowAgain($reopenID, 'tester', Enrollment::decisionVersion($reopenID, (string)$deniedRow->get('decisionVersion')));
$pdo->exec('UPDATE remoteServers SET rsPeerApprovalPull=1 WHERE rsID=4');
$before = $calls;
$t->check('the reopened key does not contact the peer', Enrollment::handle($reopenRequest, '192.0.2.20')[0] === 202 && $calls === $before);
$fourthKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_csr_export(openssl_csr_new(['commonName' => 'reopen-host'], $fourthKey, ['digest_alg' => 'sha256']), $fourthCSR);
$t->check('the reopened host and OS still block a different key with positive peer evidence', Enrollment::handle(
    ['csr_pem' => $fourthCSR] + $reopenRequest,
    '192.0.2.20'
)[0] === 202 && $calls > $before && (int)$pdo->query('SELECT COUNT(*) FROM hostAgents WHERE haHostID=30')->fetchColumn() === 0);

$pdo->exec('UPDATE remoteServers SET rsPeerApprovalPull=1 WHERE rsID IN (3,4)');

// A disposable signer stands in for the installer's privileged helper.
file_put_contents($scratch . '/sudo', "#!/bin/sh\n"
    . 'case "$4" in *[!0-9a-f]*|\'\') exit 2;; esac' . "\n"
    . 'root=$(dirname "$(dirname "$2")")' . "\n"
    . 's="$root/nodecert-staging/$4"' . "\n"
    . 'openssl x509 -req -in "$s.csr" -signkey "$root/signing.key" -out "$s.pem" -days 1 2>/dev/null' . "\n");
chmod($scratch . '/sudo', 0700);
putenv('PATH=' . $scratch . ':' . getenv('PATH'));
PeerApprovalTestClock::$signingTime = PeerApproval::TIMEOUT * 1000000000 + 1;
$expired = Enrollment::handle($request, '192.0.2.20');
PeerApprovalTestClock::$signingTime = 0;
$t->check('approval that expires during signing stays pending', $expired[0] === 202);
$t->check('expired issuance leaves no seat or successful peer audit', (int)$pdo->query(
    "SELECT (SELECT COUNT(*) FROM hostAgents WHERE haHostID=20)"
    . " + (SELECT COUNT(*) FROM auditLog WHERE alText LIKE 'issued via peer%')"
)->fetchColumn() === 0);
$parallel = null;
$transport->mode = 'overlap';
$fetch = ImagePull::$fetcher;
ImagePull::$fetcher = static function ($url, $options, $receive) use (&$parallel, $transport, $request, $fetch) {
    if ($transport->currentMode() === 'overlap') {
        $transport->mode = 'approved';
        $parallel = Enrollment::handle($request, '192.0.2.20');
    }
    return $fetch($url, $options, $receive);
};
$issue = Enrollment::handle($request, '192.0.2.20');
$t->check('valid online evidence issues a local certificate', ($parallel[0] ?? null) === 200 && !empty($parallel[1]['certificate_pem']));
$t->check('a request already awaiting peer evidence cannot issue a second certificate', $issue[0] === 202);
$hasSeat = $t->check('successful issuance creates exactly one seat', (int)$pdo->query(
    'SELECT COUNT(*) FROM hostAgents WHERE haHostID=20'
)->fetchColumn() === 1);
$audit = $pdo->query("SELECT alText FROM auditLog WHERE alText LIKE 'issued via peer%'")->fetchAll(\PDO::FETCH_COLUMN);
$t->check('the successful decision audits only the source that returned the evidence', count($audit) === 1 && strpos($audit[0], 'Server C (remote server 4, enrollment ') !== false);
$t->check('a repeated request preserves the existing seat without a second approval', Enrollment::handle($request, '192.0.2.20')[0] === 202 && (int)$pdo->query("SELECT COUNT(*) FROM auditLog WHERE alText LIKE 'issued via peer%'")->fetchColumn() === 1);
if (!$hasSeat) {
    // The following revocation needs a seat. Report the failed prerequisite.
    $t->finish();
}
Seat::remove(20, 'linux', 'tester');
$before = $calls;
$t->check('local seat removal takes precedence', Enrollment::handle($request, '192.0.2.20')[0] === 202 && $calls === $before);
$id = (int)$pdo->query('SELECT aeID FROM agentEnrollment WHERE aeHostID=20')->fetchColumn();
Enrollment::deny($id, 'tester');
$t->check('local denial takes precedence', Enrollment::handle($request, '192.0.2.20')[0] === 403 && $calls === $before);
$secondKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_csr_export(openssl_csr_new(['commonName' => 'test-device'], $secondKey, ['digest_alg' => 'sha256']), $secondCSR);
$t->check('a different key cannot bypass the local host denial', Enrollment::handle(
    ['csr_pem' => $secondCSR] + $request,
    '192.0.2.20'
)[0] === 202 && (int)$pdo->query('SELECT COUNT(*) FROM hostAgents WHERE haHostID=20')->fetchColumn() === 0);

// RemoteServerManagement::_editPeerApproval is private: the edit route reaches it.
$pdo->prepare(
    'INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin,rsTokenCipher) VALUES (5,?,?,?,?)'
)->execute(['Server D', 'https://server-d.example.test/fog', '', RemoteSecret::encrypt('test-peer-token')]);
$edit = new \ReflectionMethod(\FOG\Pages\RemoteServerManagement::class, '_editPeerApproval');
$edit->setAccessible(true);
$tryEdit = static function (int $rsID, array $post) use ($pdo, $edit) {
    $_POST = $post;
    $row = $pdo->query('SELECT * FROM remoteServers WHERE rsID=' . $rsID)->fetch(\PDO::FETCH_ASSOC);
    try {
        $edit->invoke(null, new \FOG\Items\RemoteServer($rsID), $row);
        return 0;
    } catch (\RuntimeException $e) {
        return $e->getCode();
    } finally {
        $_POST = [];
    }
};
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(2));
$t->check('a user without the catch-all permission cannot change peer approval', $tryEdit(5, ['peerapprovalpull' => '1']) === 403);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
$t->check('enabling the pull on a server with an unconfirmed pin is refused with 409', $tryEdit(5, ['peerapprovalpull' => '1']) === 409);
$t->check('enabling the pull on a server with a confirmed pin and token is accepted', $tryEdit(3, ['peerapprovalpull' => '1']) === 0);
$t->finish();
