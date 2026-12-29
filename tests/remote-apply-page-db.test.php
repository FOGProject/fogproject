<?php
/**
 * The page action of the manual Remote FOG apply, on a scratch database.
 *
 * The real handler of FOG\Pages\RemoteServerManagement. Only the source
 * server is replaced, at ImagePull::$fetcher. What the apply writes is in
 * remote-apply-db.test.php. This holds the gates in front of it, and that a
 * deleted pairing can be made again.
 *
 * Needs FOG_TEST_DSN; the CSRF check runs without it.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Items\User;
use FOG\Pages\HostManagement;
use FOG\Pages\RemoteServerManagement;
use FOG\Router\V2PeerExport;
use FOG\Service\ImagePull;
use FOG\Service\RemoteApply;
use FOG\Util\RemoteSecret;

// The CSRF refusal ends the process, so a child of this file runs the handler.
if ('1' === (string)getenv('RAP_CHILD')) {
    FogTestHarness::boot('remote-apply-page-child');
    FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'FOGUser', (new User())->set('id', 1)->set('name', 'admin'));
    $_SERVER['REQUEST_METHOD'] = 'POST';
    (new \ReflectionClass(RemoteServerManagement::class))->newInstanceWithoutConstructor()->applyexportPost();
    echo 'HANDLER RAN';
    exit(0);
}
$t = new FogChecks();
$child = proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['RAP_CHILD' => '1'] + getenv());
$out = (string)stream_get_contents($pipes[1]);
fclose($pipes[1]);
proc_close($child);
$t->check('a POST without a CSRF token is refused: ' . trim(substr($out, 0, 160)),
    false !== strpos($out, 'Forbidden (invalid CSRF token)') && false === strpos($out, 'HANDLER RAN'));
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP the rest of remote apply page: FOG_TEST_DSN not set\n";
    $t->finish();
}

$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-rap-key-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
mkdir($keyRoot . '/secrets', 0700, true);
file_put_contents($keyRoot . '/secrets/remote.key', str_repeat('0123456789abcdef', 4));
register_shutdown_function(static function () use ($keyRoot) {
    @unlink($keyRoot . '/secrets/remote.key');
    @rmdir($keyRoot . '/secrets');
    @rmdir($keyRoot);
});
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/remote-pull-fixture.php';
$pdo = rpfBoot('rapply')['pdo'];
require_once __DIR__ . '/lib/remote-server-page-classes.php';

$source = str_repeat('b', 32);
$pdo->prepare('INSERT INTO peerExportIdentity VALUES (1, ?)')->execute([str_repeat('a', 32)]);
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
$pair = static function (int $id, string $key = 'A') use ($pdo): void {
    $pdo->prepare('INSERT INTO remoteServers (rsID, rsName, rsURL, rsPin, rsTokenCipher) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, 'peer', 'https://src.example.test/fog', str_repeat($key, 43) . '=', RemoteSecret::encrypt('test-token')]);
};
$wire = array_fill_keys(array_keys(V2PeerExport::KEYS), []);
$wire['group'] = [['id' => 5, 'name' => 'from-source']];
$requests = 0;
/** @var bool $imageVersion */
$imageVersion = false;
/** @var bool $settingsVersion */
$settingsVersion = false;
ImagePull::$fetcher = static function ($url, $options, $onBody) use (&$wire, &$requests, &$imageVersion, &$settingsVersion, $source) {
    ++$requests;
    $path = (string)parse_url($url, PHP_URL_PATH);
    foreach ($wire as $type => $rows) {
        if ('/fog/api/v2' . V2PeerExport::pathOf($type) === $path) {
            $capability = $imageVersion && 'host' === $type ? ['imageAssignments' => 1] : [];
            $capability += $settingsVersion && 'host' === $type ? ['hostSettings' => 1] : [];
            // A source sends the settings only when it is asked for them.
            if ('host' === $type && false === strpos($url, 'hostSettings=1')) {
                $rows = array_map(static function (array $row): array {
                    return array_diff_key($row, ['settings' => 0]);
                }, $rows);
            }
            $onBody((string)json_encode($capability + ['version' => 1, 'serverId' => $source, 'data' => $rows,
                'page' => ['returned' => count($rows), 'total' => count($rows), 'nextCursor' => null]]), 200);
            return ['status' => 200, 'error' => '', 'errno' => 0, 'headers' => []];
        }
    }
    return ['status' => 404, 'error' => '', 'errno' => 0, 'headers' => []];
};
$call = static function (string $method, array $post): array {
    efdRequest('remoteserver', '', $post);
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post;
    ob_start();
    try {
        (new RspPage())->{$method}();
        return [0, []];
    } catch (RspSent $sent) {
        return [$sent->status, $sent->body];
    } finally {
        ob_end_clean();
    }
};
$as = static function (int $id, array $perms): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => $perms]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($id));
};
$groups = static function () use ($pdo): array {
    return $pdo->query('SELECT groupID, groupName FROM `groups`')->fetchAll(\PDO::FETCH_KEY_PAIR);
};

$pair(1);
$as(2, ['remoteserver.view', 'group.create', 'group.edit']);
[$status] = $call('applyexportPost', ['id' => 1]);
$t->check("a user without remoteserver.edit is refused before a request ($status)", 403 === $status && 0 === $requests);
$as(1, []);
$pdo->exec('UPDATE remoteServers SET rsEnabled = 0');
[$status] = $call('applyexportPost', ['id' => 1]);
$t->check("a pairing that is turned off is refused before a request ($status)", 409 === $status && 0 === $requests);
$pdo->exec('UPDATE remoteServers SET rsEnabled = 1');
[$status, $body] = $call('applyexportPost', ['id' => 1]);
$first = $groups();
$t->check("an administrator applies the export ($status) " . json_encode($body),
    202 === $status && ['from-source'] === array_values($first) && $source === RemoteApply::expected(1));

[$status] = $call('deleteserverPost', ['id' => 1, 'confirmdel' => 1]);
$t->check("deleting the pairing frees its server ID and keeps the bindings ($status)",
    202 === $status && '' === RemoteApply::expected(1)
    && 1 === (int)$pdo->query('SELECT COUNT(*) FROM remoteApplyObjects')->fetchColumn());
$pair(2);
$wire['group'][0]['name'] = 'renamed';
$wire['groupassociation'] = [['id' => 9, 'ownerServerId' => $source,
    'group' => ['serverId' => $source, 'type' => 'group', 'id' => 5],
    'host' => ['serverId' => str_repeat('c', 32), 'type' => 'host', 'id' => 77]]];
[$status, $body] = $call('applyexportPost', ['id' => 2]);
$t->check("the same server can be paired again and finds its objects ($status) " . json_encode($body),
    202 === $status && [array_key_first($first) => 'renamed'] === $groups() && $source === RemoteApply::expected(2));
$t->check('the report shows both references of a pending membership',
    1 === count(preg_grep('/9 .*5 .*' . $source . '.*77 .*' . str_repeat('c', 32) . '/', $body['details'] ?? [])));

// Another certificate that claims the same server ID.
$recorded = static function () use ($pdo, $source): string {
    return substr((string)$pdo->query("SELECT rapPin FROM remoteApplyPeers WHERE rapServerID = '$source'")->fetchColumn(), 0, 1);
};
$audited = static function () use ($pdo, $source): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM auditLog WHERE alText LIKE 'confirmed a new certificate for server ID $source%'")->fetchColumn();
};
$call('deleteserverPost', ['id' => 2, 'confirmdel' => 1]);
$pair(3, 'B');
$wire['group'][0]['name'] = 'other-cert';
[$status, $body] = $call('applyexportPost', ['id' => 3]);
$t->check("another certificate is refused with the server ID to confirm, and nothing is written ($status)",
    409 === $status && $source === ($body['confirmserver'] ?? null) && false !== strpos($body['error'] ?? '', 'another certificate')
    && ['renamed'] === array_values($groups()) && 'A' === $recorded() && '' === RemoteApply::expected(3));
$as(2, ['remoteserver.view', 'group.create', 'group.edit']);
[$status] = $call('applyexportPost', ['id' => 3, 'confirmserver' => $source]);
$t->check("a viewer cannot confirm it ($status)", 403 === $status && 'A' === $recorded());
$as(1, []);
$before = $audited();
FogTestHarness::setStatic('Audit', '_current', null);
\FOG\Audit\Audit::record(['type' => 'test.confirm', 'subjectType' => 'remoteserver', 'subjectID' => 3]);
[$status] = $call('applyexportPost', ['id' => 3, 'confirmserver' => $source]);
$t->check("an administrator confirms it: applied, recorded and in the audit log ($status)",
    202 === $status && ['other-cert'] === array_values($groups()) && 'B' === $recorded() && 0 === $before && 1 === $audited());

// A pin that is confirmed anew on the pairing answers the question too. A new address does not.
$key = static function (string $key): string {
    return str_repeat($key, 43) . '=';
};
$pdo->exec("UPDATE remoteServers SET rsPendingPin = '" . $key('C') . "' WHERE rsID = 3");
[$status] = $call('confirmpinPost', ['id' => 3, 'pin' => $key('C')]);
[$again] = $call('applyexportPost', ['id' => 3]);
$t->check("a new certificate confirmed on the pairing asks no second time ($status, $again)",
    202 === $status && 202 === $again && 'C' === $recorded());
$pdo->exec("UPDATE remoteServers SET rsPin = '', rsPendingPin = '" . $key('D') . "' WHERE rsID = 3");
$call('confirmpinPost', ['id' => 3, 'pin' => $key('D')]);
$pdo->exec("UPDATE remoteServers SET rsPendingPin = '" . $key('E') . "' WHERE rsID = 3");
$call('confirmpinPost', ['id' => 3, 'pin' => $key('E')]);
[$status] = $call('applyexportPost', ['id' => 3]);
$t->check("the first pin of a new address leaves the question open ($status)", 409 === $status && 'C' === $recorded());

// Bind and release one existing host. What the bind writes is in remote-host-binding-db.test.php.
$call('deleteserverPost', ['id' => 3, 'confirmdel' => 1]);
$pair(4, 'C');
$wire['groupassociation'] = [];
[$status, $body] = $call('applyexportPost', ['id' => 4]);
$t->check("the pairing for the binding is ready ($status) " . json_encode($body), $source === RemoteApply::expected(4));
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostExportOrigin) VALUES (11, 'existing', 'local'), (12, 'second', 'local')");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES
    (11, '02:00:00:00:12:01', 1, 0), (12, '02:00:00:00:12:02', 1, 0)");
$wire['host'] = [['id' => 31, 'name' => 'source-host'], ['id' => 32, 'name' => 'source-second']];
$wire['macaddressassociation'] = [
    ['id' => 41, 'hostId' => 31, 'mac' => '02:00:00:00:12:01', 'primary' => true, 'pending' => false],
    ['id' => 42, 'hostId' => 32, 'mac' => '02:00:00:00:12:02', 'primary' => true, 'pending' => false],
];
$asked = static function () use (&$requests): int {
    return $requests;
};
$active = static function (): bool {
    return PHP_SESSION_ACTIVE === session_status();
};
$bound = static function () use ($pdo): array {
    return array_map('intval', $pdo->query("SELECT raoLocalID FROM remoteApplyObjects WHERE raoType = 'host'")->fetchAll(\PDO::FETCH_COLUMN));
};
// The report of Apply: a source host whose MAC a local host has.
$pdo->exec("INSERT INTO sites (siteID, siteName) VALUES (10, 'Site A'), (20, 'Site B')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (10, 2)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (10, 11), (20, 12)');
\FOG\Auth\SiteScope::forgetCaches();
$as(2, ['remoteserver.view', 'remoteserver.edit', 'host.view', 'host.create', 'host.edit', 'group.create', 'group.edit']);
$pdo->exec("UPDATE remoteApplyObjects SET raoLocalID = NULL WHERE raoType = 'group'");
$wire['group'] = [];
[$status, $body] = $call('applyexportPost', ['id' => 4]);
$t->check("the conflict line names the local host, and not one that the user may not see ($status) " . json_encode($body),
    202 === $status && [
        'Conflict: host 31 source-host (mac). Local host 11 existing has the same MAC address.',
        'Conflict: host 32 source-second (mac)',
    ] === array_values(preg_grep('/^Conflict/', $body['details'] ?? []))
    && [11, null] === array_map(static function (array $item) {
        return $item['local']['id'] ?? null;
    }, $body['conflicts'] ?? []));
$t->check('no part of the answer holds the hidden host', false === strpos((string)json_encode($body), 'second"')
    && false === strpos((string)json_encode($body), '"id":12'));
$as(1, []);
$pdo->exec('DELETE FROM siteHostMembers');
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM sites');
\FOG\Auth\SiteScope::forgetCaches();
$one = ['id' => 4, 'source' => 31, 'host' => 11];
// A refused token: the text names both permissions.
$open = ImagePull::$fetcher;
ImagePull::$fetcher = static function (): array {
    return ['status' => 403, 'error' => '', 'errno' => 0, 'headers' => []];
};
foreach (['applyexportPost' => ['id' => 4], 'bindexistinghostPost' => $one] as $method => $post) {
    [$status, $body] = $call($method, $post);
    $text = (string)($body['error'] ?? '');
    $t->check("$method: a refused token names the permissions ($status) $text", 409 === $status
        && false !== strpos($text, 'refused the token (HTTP 403)') && false !== strpos($text, 'group.view, host.view'));
}
ImagePull::$fetcher = $open;
$compare = static function () use ($call, $one): string {
    [$status, $body] = $call('bindexistinghostPost', $one);
    return 200 === $status ? (string)$body['comparison']['review'] : '';
};
$confirm = static function (string $review, array $change = []) use ($call, $one): int {
    return $call('bindexistinghostPost', array_merge($one, ['review' => $review], $change))[0];
};
foreach ([['remoteserver.view', 'remoteserver.edit'], ['remoteserver.view', 'host.view', 'host.edit']] as $perms) {
    $as(2, $perms);
    $requests = 0;
    [$status] = $call('bindexistinghostPost', $one);
    [$release] = $call('releaseboundhostPost', ['id' => 4, 'host' => 11, 'confirmed' => 1]);
    $t->check('bind and release are refused before a request with only ' . implode(', ', $perms) . " ($status, $release)",
        403 === $status && 403 === $release && 0 === $asked());
}
$as(1, []);
$pdo->exec('UPDATE remoteServers SET rsEnabled = 0 WHERE rsID = 4');
$requests = 0;
[$status] = $call('bindexistinghostPost', $one);
$t->check("a pairing that is turned off cannot bind ($status)", 409 === $status && 0 === $asked());
$pdo->exec('UPDATE remoteServers SET rsEnabled = 1 WHERE rsID = 4');
$t->check('a review that this session did not make is refused', 409 === $confirm(str_repeat('0', 32)) && [] === $bound());
$compare();
$t->check('a wrong reference is refused while a review is open', 409 === $confirm(str_repeat('0', 32)) && [] === $bound());
foreach ([
    'another local host' => ['host' => 12], 'another source host' => ['source' => 32], 'another server' => ['id' => 5],
] as $what => $change) {
    $review = $compare();
    $t->check("a review is refused for $what", '' !== $review && 409 === $confirm($review, $change) && [] === $bound());
}
[$status] = $call('bindexistinghostPost', ['source' => ''] + $one);
$t->check("an empty source host is refused as such ($status)", 400 === $status);
$review = $compare();
$as(2, ['remoteserver.view', 'remoteserver.edit', 'host.view', 'host.edit']);
$t->check('a review is refused for another user', 409 === $confirm($review) && [] === $bound());
$as(1, []);
$review = $compare();
$_SESSION['FOG_HOST_BINDING_PREVIEW']['expires'] = time();
$t->check('a review expires', 409 === $confirm($review) && [] === $bound());
$review = $compare();
$pdo->exec("UPDATE hosts SET hostName = 'renamed' WHERE hostID = 11");
$t->check('a review is refused when the host changed, and it works once only',
    409 === $confirm($review) && !isset($_SESSION['FOG_HOST_BINDING_PREVIEW']) && [] === $bound());
$review = $compare();
$fetch = ImagePull::$fetcher;
ImagePull::$fetcher = static function (...$arguments) use ($fetch, $pdo) {
    $pdo->exec("UPDATE remoteServers SET rsPendingPin = 'changed' WHERE rsID = 4");
    return $fetch(...$arguments);
};
$t->check('a pairing that changes during the read cannot bind', 409 === $confirm($review) && [] === $bound());
ImagePull::$fetcher = $fetch;
$pdo->exec("UPDATE remoteServers SET rsPendingPin = '' WHERE rsID = 4");
// A long read must not hold the session, or every other page of this user waits.
$sessions = sys_get_temp_dir() . '/fog-rap-sess-' . getmypid();
mkdir($sessions, 0700);
ini_set('session.use_strict_mode', '1');
session_save_path($sessions);
@session_start(['use_cookies' => 0, 'cache_limiter' => '']);
$started = $active();
$held = false;
ImagePull::$fetcher = static function (...$arguments) use ($fetch, $active, &$held) {
    $held = $held || $active();
    return $fetch(...$arguments);
};
$review = $compare();
$t->check('the comparison does not hold the session during the read, and keeps its review',
    $started && !$held && $active() && '' !== $review && $review === ($_SESSION['FOG_HOST_BINDING_PREVIEW']['ref'] ?? ''));
ImagePull::$fetcher = $fetch;
ImagePull::$fetcher = static function (...$arguments) use ($fetch) {
    @unlink(session_save_path() . '/sess_' . session_id());
    return $fetch(...$arguments);
};
[$status] = $call('bindexistinghostPost', $one);
$t->check("a sign-out during the read leaves no session behind ($status)", 409 === $status && !$active());
ImagePull::$fetcher = $fetch;
@session_start(['use_cookies' => 0, 'cache_limiter' => '']);
$review = $compare();
$status = $confirm($review);
@session_start(['use_cookies' => 0, 'cache_limiter' => '']);
$t->check('a review that was used is gone from the stored session', !isset($_SESSION['FOG_HOST_BINDING_PREVIEW']));
session_destroy();
array_map('unlink', glob($sessions . '/sess_*') ?: []);
rmdir($sessions);
$t->check("a reviewed host is bound ($status)", 202 === $status && [11] === $bound());
$wire['inventory'] = [[
    'id' => 51,
    'hostId' => 31,
    'collectedAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600),
] + array_fill_keys(array_keys(V2PeerExport::fields('inventory')), '')];
[$status, $body] = $call('applyexportPost', ['id' => 4]);
$reason = 'The collection time is more than five minutes ahead of this server.';
$t->check("the Apply report shows the source inventory ID and clock skew reason ($status)",
    202 === $status
    && in_array('Conflict: inventory 51  (' . $reason . ')', $body['details'] ?? [], true)
    && in_array(
        ['type' => 'inventory', 'id' => 51, 'fields' => ['collectedAt'], 'reason' => $reason],
        $body['conflicts'] ?? [],
        true
    ));
$wire['inventory'] = [];
[$status, $body] = $call('bindexistinghostPost', $one);
$t->check("a comparison of a bound pair says that it is bound ($status)", 200 === $status
    && true === ($body['comparison']['bound'] ?? null) && 'These hosts are bound to each other already.' === ($body['msg'] ?? ''));
/** The real host page, as edit-field-host-db.test.php stubs it. */
class RapHostPage extends HostManagement
{
    use EfdPageStub;
}
$general = static function (int $host): string {
    efdRequest('host', '', []);
    $GLOBALS['id'] = $host;
    $page = new RapHostPage();
    ob_start();
    try {
        $page->hostGeneral();
    } finally {
        $html = (string)ob_get_clean();
    }
    return $html;
};
$line = 'Source host ID 31 on peer';
$as(2, ['host.view', 'host.edit', 'remoteserver.view']);
$t->check('the General tab of a bound host names its source', false !== strpos($general(11), $line));
$t->check('and the tab of another host has no such line', false === strpos($general(12), 'remotesource')
    && false !== strpos($general(12), 'general-send'));
$as(2, ['host.view', 'host.edit']);
$t->check('a user without remoteserver.view does not see it', false === strpos($general(11), 'remotesource')
    && false === strpos($general(11), 'peer') && false !== strpos($general(11), 'general-send'));
$as(1, []);
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (90,'Image assignment fixture')");
$pdo->exec("INSERT INTO nfsGroupMembers
    (ngmID,ngmMemberName,ngmIsMasterNode,ngmGroupID,ngmRootPath,ngmFTPPath,ngmHostname,ngmIsEnabled)
    VALUES (90,'fixture-master',1,90,'/fixture','/fixture','127.0.0.1',1)");
FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
$pdo->exec("UPDATE remoteServers SET rsStorageGroupID=90 WHERE rsID=4");
$pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageEnabled,imageGeneration)
    VALUES (404,'mapped fixture','mapped',1,34),(505,'local choice','local-choice',1,2)");
$wire['host'] = [$wire['host'][0]];
$wire['macaddressassociation'] = [$wire['macaddressassociation'][0]];
$wire['host'][0]['imageAssignment'] = ['id' => 17, 'generation' => 12, 'futureField' => 'a newer source'];
$applyImage = static fn (): array => $call('applyexportPost', ['id' => 4, 'imageAssignments' => 1]);
$hostImage = static fn (): int => (int)$pdo->query('SELECT hostImage FROM hosts WHERE hostID=11')->fetchColumn();
[$status] = $applyImage();
$t->check('an older source leaves the assignment alone', 202 === $status && 0 === $hostImage());
$unsupported = 'The source server does not support image assignments. Update it to use this option.';
[$status, $body] = $applyImage();
$t->check('an older source is named in one line: ' . json_encode($body), 202 === $status
    && 1 === count(array_keys($body['details'] ?? [], $unsupported, true)));
[$status, $body] = $call('applyexportPost', ['id' => 4]);
$t->check('without the opt-in an older source is not named: ' . json_encode($body), 202 === $status
    && !isset($body['imageAssignmentsUnsupported']) && !in_array($unsupported, $body['details'] ?? [], true));
$saved = $wire;
$wire = array_fill_keys(array_keys($wire), []);
[$status, $body] = $applyImage();
$t->check('an older source with no hosts is named too: ' . json_encode($body), 202 === $status
    && in_array($unsupported, $body['details'] ?? [], true));
$wire = $saved;
$imageVersion = true;
[$status, $body] = $applyImage();
$t->check('a source with the capability is not named as old: ' . json_encode($body), 202 === $status
    && !isset($body['imageAssignmentsUnsupported']) && !in_array($unsupported, $body['details'] ?? [], true));
$cleared = static function (string $what, int $want, bool $reported) use ($t, &$wire, $applyImage, $hostImage): void {
    $offer = $wire['host'][0]['imageAssignment'];
    $wire['host'][0]['imageAssignment'] = null;
    [$status, $body] = $applyImage();
    $t->check("$what: " . json_encode($body), 202 === $status && $want === $hostImage()
        && $reported === (false !== strpos(implode(' ', $body['details'] ?? []), 'cleared its image assignment')));
    $wire['host'][0]['imageAssignment'] = $offer;
};
$cleared('no image on either side is quiet', 0, false);
$pdo->exec('UPDATE hosts SET hostImage=505 WHERE hostID=11');
$cleared('a local image with none on the source is quiet', 505, false);
$pdo->exec('UPDATE hosts SET hostImage=NULL WHERE hostID=11');
[$status, $body] = $applyImage();
$t->check('a source image without a pick is reported: ' . json_encode($body), 202 === $status && 0 === $hostImage()
    && false !== strpos(implode(' ', $body['details'] ?? []), 'No available mapped image'));
$pdo->exec("INSERT INTO remoteImages (riRemoteServerID,riRemoteImageID,riLocalImageID,riState)
    VALUES (4,17,404,'new')");
[$status, $body] = $applyImage();
$t->check('a pick waiting for its first pull cannot assign the image', 202 === $status && 0 === $hostImage()
    && false !== strpos(implode(' ', $body['details'] ?? []), 'verified current copy'));
$pdo->exec("UPDATE remoteImages SET riState='idle',riLastSuccess=NOW(),riRemoteGeneration=12,riLocalGeneration=34,
    riManifestSha256=REPEAT('b',64) WHERE riRemoteServerID=4");
$pdo->exec("INSERT INTO imageVerifications (ivImageID,ivNodeID,ivGeneration,ivState) VALUES (404,90,34,'verified')");
$pdo->exec('UPDATE images SET imageEnabled=0 WHERE imageID=404');
[$status, $body] = $applyImage();
$t->check('a previously verified but disabled destination is held for review', 202 === $status && 0 === $hostImage()
    && false !== strpos(implode(' ', $body['details'] ?? []), 'verified current copy'));
$pdo->exec('UPDATE images SET imageEnabled=1 WHERE imageID=404');
$pdo->exec('UPDATE hosts SET hostImage=404 WHERE hostID=11');
[$status, $body] = $applyImage();
$t->check('a host that already has the right image is not reported: ' . json_encode($body), 202 === $status
    && [] === preg_grep('/image/', $body['details'] ?? []));
$cleared('an image that a person chose, then cleared on the source, is quiet', 404, false);
$pdo->exec('UPDATE hosts SET hostImage=NULL WHERE hostID=11');
$held = static function (string $what, string $reason) use ($t, $applyImage, $hostImage): void {
    [$status, $body] = $applyImage();
    $t->check("$what: " . json_encode($body), 202 === $status && 0 === $hostImage()
        && false !== strpos(implode(' ', $body['details'] ?? []), $reason));
};
$pdo->exec("UPDATE imageVerifications SET ivState='failed' WHERE ivImageID=404");
$held('a copy that is not verified is held for review', 'verified current copy');
$pdo->exec("UPDATE imageVerifications SET ivState='verified' WHERE ivImageID=404");
$pdo->exec('UPDATE nfsGroupMembers SET ngmIsEnabled=0 WHERE ngmID=90');
$held('a copy on a disabled master is held for review', 'verified current copy');
$pdo->exec('UPDATE nfsGroupMembers SET ngmIsEnabled=1 WHERE ngmID=90');
$pdo->exec("INSERT INTO remoteServers (rsID,rsName,rsURL,rsStorageGroupID)
    VALUES (6,'other peer','https://other.example.test/fog',90)");
$pdo->exec("INSERT INTO remoteImages (riRemoteServerID,riRemoteImageID,riLocalImageID,riState)
    VALUES (6,18,505,'new')");
$wire['host'][0]['imageAssignment']['id'] = 18;
$held('a link of another pairing is not used', 'No available mapped image');
$wire['host'][0]['imageAssignment']['id'] = 17;
$pdo->exec('DELETE FROM remoteImages WHERE riRemoteServerID=6');
$pdo->exec('DELETE FROM remoteServers WHERE rsID=6');
$pdo->exec('UPDATE hosts SET hostPending=1 WHERE hostID=11');
[$status, $body] = $applyImage();
$t->check('a pending host gets no assignment: ' . json_encode($body), 202 === $status && 0 === $hostImage());
$pdo->exec('UPDATE hosts SET hostPending=0 WHERE hostID=11');
$call('applyexportPost', ['id' => 4]);
$t->check('manual Apply without opt-in does not assign the image', 0 === $hostImage());
$as(2, ['remoteserver.edit', 'host.view', 'host.create', 'image.view']);
[$status] = $applyImage();
$t->check('an operator without host edit cannot assign the image', 403 === $status && 0 === $hostImage());
$as(2, ['remoteserver.edit', 'host.view', 'host.edit', 'host.create']);
[$status] = $applyImage();
$t->check('an operator without image view cannot assign the image', 403 === $status && 0 === $hostImage());
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (20,'Other'),(21,'Operator')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (21,2)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (20,11)');
\FOG\Auth\SiteScope::forgetCaches();
$as(2, ['remoteserver.edit', 'host.view', 'host.edit', 'host.create', 'image.view']);
[$status] = $applyImage();
$t->check('an operator outside the host site cannot assign the image', 403 === $status && 0 === $hostImage());
$pdo->exec('UPDATE siteHostMembers SET shmSiteID=21 WHERE shmHostID=11');
\FOG\Auth\SiteScope::forgetCaches();
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$outside = new class {
    public function processEvent($event, $arguments = [])
    {
        if ('OBJECT_SCOPE_CHECK' === $event && 'image' === $arguments['node'] && 404 === $arguments['id']) {
            $arguments['allowed'] = false;
        }
        return $this;
    }

    public function hasListeners($event)
    {
        return 'OBJECT_SCOPE_CHECK' === $event;
    }

    public function listenerCount($event)
    {
        return (int)$this->hasListeners($event);
    }
};
FogTestHarness::setStatic('FOGBase', 'HookManager', $outside);
[$status, $body] = $applyImage();
$t->check('an out-of-scope mapped image is redacted even with image view permission: ' . json_encode($body),
    202 === $status && 0 === $hostImage()
    && false !== strpos(implode(' ', $body['details'] ?? []), 'No available mapped image')
    && false === strpos(json_encode($body), '404'));
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
$as(1, []);
$pdo->exec("INSERT INTO tasks (taskName,taskHostID,taskStateID,taskTypeID) VALUES ('assignment guard',11,1,1)");
[$status, $body] = $applyImage();
$t->check('a host with a queued task retains its assignment', 202 === $status && 0 === $hostImage()
    && false !== strpos(implode(' ', $body['details'] ?? []), 'active task'));
$pdo->exec("DELETE FROM tasks WHERE taskName='assignment guard'");
[$status, $body] = $applyImage();
$t->check('manual Apply uses the verified pick after pull, translating source ID 17 to local ID 404: '
    . json_encode($body), 202 === $status && 404 === $hostImage());
[$status, $body] = $applyImage();
$t->check('retrying the same assignment is a no-op', 202 === $status && 404 === $hostImage() && 0 === $body['updated']);
$cleared('an image that Apply set, then cleared on the source, is reported', 404, true);
$pdo->exec('UPDATE hosts SET hostImage=505 WHERE hostID=11');
$cleared('a local image that replaced the Apply image is quiet', 505, false);
$pdo->exec('UPDATE hosts SET hostImage=NULL WHERE hostID=11');
$cleared('an image removed here and on the source is quiet', 0, false);
$pdo->exec('UPDATE hosts SET hostImage=404 WHERE hostID=11');
$as(2, ['remoteserver.edit', 'host.view', 'host.edit', 'host.create', 'image.view']);
FogTestHarness::setStatic('FOGBase', 'HookManager', $outside);
[$status, $body] = $applyImage();
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
$t->check('an assigned image outside the operator scope is still held, and not named: ' . json_encode($body),
    202 === $status && 404 === $hostImage()
    && false !== strpos(implode(' ', $body['details'] ?? []), 'No available mapped image')
    && false === strpos(json_encode($body), '404'));
$as(1, []);
$wire['host'][0]['imageAssignment']['generation'] = 13;
[$status, $body] = $applyImage();
$t->check('a host that has the mapped image needs no review of its copy: ' . json_encode($body), 202 === $status
    && 404 === $hostImage() && [] === preg_grep('/image/', $body['details'] ?? []));
$wire['host'][0]['imageAssignment']['generation'] = 12;
$link = (int)$pdo->query('SELECT riID FROM remoteImages WHERE riRemoteServerID=4')->fetchColumn();
$pdo->exec('UPDATE remoteImages SET riID=riID+100, riLocalImageID=505 WHERE riRemoteServerID=4');
[$status, $body] = $applyImage();
$t->check('a pick that was made again is held for review: ' . json_encode($body), 202 === $status
    && 404 === $hostImage() && false !== strpos(implode(' ', $body['details'] ?? []), 'image link changed'));
$pdo->exec("UPDATE remoteImages SET riID=$link, riLocalImageID=404 WHERE riRemoteServerID=4");
$pdo->exec('UPDATE hosts SET hostImage=NULL WHERE hostID=11');
[$status, $body] = $applyImage();
$t->check('an image that was removed here after an Apply stays removed: ' . json_encode($body), 202 === $status
    && 0 === $hostImage() && false !== strpos(implode(' ', $body['details'] ?? []), 'The image was removed from this host on this server. Apply leaves it empty.'));
$pdo->exec('UPDATE hosts SET hostImage=404 WHERE hostID=11');
unset($wire['host'][0]['imageAssignment']);
[$status, $body] = $applyImage();
$t->check('a host that the source left out is counted, not listed, and keeps its image: ' . json_encode($body),
    202 === $status && 404 === $hostImage() && 1 === ($body['unshared'] ?? null)
    && 1 === count(preg_grep('/did not share the image assignment of 1 host\./', $body['details'] ?? []))
    && 1 === count(preg_grep('/, and is not a WIM edition image,/', $body['details'] ?? []))
    && !in_array(['imageAssignment'], array_column($body['conflicts'] ?? [], 'fields'), true));
$saved = $wire;
$wire['host'][] = ['id' => $wire['host'][0]['id'] + 1, 'name' => 'left-out-too'];
$wire['macaddressassociation'][] = ['id' => $wire['macaddressassociation'][0]['id'] + 1, 'hostId' => $wire['host'][0]['id'] + 1,
    'mac' => '02:00:00:00:12:09', 'primary' => true, 'pending' => false];
[$status, $body] = $applyImage();
$t->check('the line for several hosts names the WIM edition too: ' . json_encode($body), 202 === $status
    && 1 === count(preg_grep('/of 2 hosts\..*, and is not a WIM edition image,/', $body['details'] ?? [])));
$wire = $saved;
// The later checks expect one bound host.
$pdo->exec("DELETE o FROM remoteApplyObjects o JOIN hosts h ON h.hostID=o.raoLocalID
    WHERE o.raoType='host' AND h.hostName='left-out-too'");
$pdo->exec("DELETE m FROM hostMAC m JOIN hosts h ON h.hostID=m.hmHostID WHERE h.hostName='left-out-too'");
$pdo->exec("DELETE FROM hosts WHERE hostName='left-out-too'");
$pdo->exec("DELETE FROM remoteApplyObjects WHERE raoType='macaddressassociation' AND raoLocalID NOT IN (SELECT hmID FROM hostMAC)");
[$status, $body] = $call('applyexportPost', ['id' => 4]);
$t->check('without the opt-in the left out host is not reported: ' . json_encode($body), 202 === $status
    && false === strpos(implode(' ', $body['details'] ?? []), 'did not share'));
$imageVersion = false;
[$status, $body] = $applyImage();
$t->check('a source without the capability is not counted as left out: ' . json_encode($body), 202 === $status
    && false === strpos(implode(' ', $body['details'] ?? []), 'did not share'));
$imageVersion = true;
// A new host, for an operator who may create hosts but not edit them.
$bindings = $wire;
$wire['host'] = [['id' => 33, 'name' => 'source-new', 'imageAssignment' => ['id' => 17, 'generation' => 12]]];
$wire['macaddressassociation'] = [['id' => 43, 'hostId' => 33, 'mac' => '02:00:00:00:12:03',
    'primary' => true, 'pending' => false]];
$as(2, ['remoteserver.edit', 'host.view', 'host.create', 'image.view']);
[$status, $body] = $applyImage();
$t->check('a new host is not created with an image without host edit: ' . json_encode($body), 403 === $status
    && false === $pdo->query("SELECT hostID FROM hosts WHERE hostName='source-new'")->fetchColumn());
$as(1, []);
$wire = $bindings;
$wire['host'][0]['imageAssignment'] = null;
[$status, $body] = $applyImage();
$t->check('an explicit source removal is reported without clearing the assigned image', 202 === $status && 404 === $hostImage()
    && false !== strpos(implode(' ', $body['details'] ?? []), 'cleared its image assignment'));
$pdo->exec('UPDATE hosts SET hostImage=505 WHERE hostID=11');
$wire['host'][0]['imageAssignment'] = ['id' => 17, 'generation' => 12];
[$status, $body] = $applyImage();
$t->check('a local edit wins over a source assignment', 202 === $status && 505 === $hostImage()
    && false !== strpos(implode(' ', $body['details'] ?? []), 'local image assignment'));
unset($wire['host'][0]['imageAssignment']);

// Host deployment settings (#3072).
$reserved = (string)tempnam(sys_get_temp_dir(), 'fog-rap-boot-');
$boot = $reserved . '.d';
if (!mkdir($boot, 0700)) {
    fwrite(STDERR, "cannot make the boot folder\n");
    exit(1);
}
$banner = '6.6.30 (fos@buildroot) #1 SMP';
$kernel = str_repeat("\0", 4096);
$kernel = substr_replace($kernel, 'MZ', 0, 2);
$kernel = substr_replace($kernel, pack('V', 0x40), 0x3c, 4);
$kernel = substr_replace($kernel, "PE\0\0", 0x40, 4);
$kernel = substr_replace($kernel, 'HdrS', 0x202, 4);
$kernel = substr_replace($kernel, pack('v', 0x020f), 0x206, 2);
$kernel = substr_replace($kernel, pack('v', 0x100), 0x20e, 2);
$kernel = substr_replace($kernel, $banner . "\0", 0x300, strlen($banner) + 1);
foreach (['bzImage', 'bzImage-next'] as $file) {
    file_put_contents("$boot/$file", $kernel);
}
file_put_contents("$boot/init.xz", "\xfd" . '7zXZ' . "\x00" . str_repeat('z', 512));
register_shutdown_function(static function () use ($boot, $reserved) {
    @unlink($reserved);
    foreach ([$boot, "$boot.gone"] as $dir) {
        array_map('unlink', glob("$dir/*") ?: []);
        @rmdir($dir);
    }
});
$pdo->exec("DELETE FROM globalSettings WHERE settingKey='FOG_TFTP_PXE_KERNEL_DIR'");
$pdo->prepare("INSERT INTO globalSettings (settingKey,settingDesc,settingValue,settingCategory)
    VALUES ('FOG_TFTP_PXE_KERNEL_DIR','',?,'TFTP')")->execute([$boot . '/']);
// The host tab above read the setting already, so write through the cache too.
\FOG\Base\FOGBase::setSetting('FOG_TFTP_PXE_KERNEL_DIR', $boot . '/');
$columns = ['kernel' => 'hostKernel', 'kernelArgs' => 'hostKernelArgs', 'kernelDevice' => 'hostDevice', 'init' => 'hostInit',
    'biosExit' => 'hostExitBios', 'efiExit' => 'hostExitEfi', 'adDomain' => 'hostADDomain', 'adOu' => 'hostADOU'];
$offered = ['kernel' => 'bzImage', 'kernelArgs' => 'nomodeset', 'kernelDevice' => '/dev/sda', 'init' => 'init.xz',
    'biosExit' => 'sanboot', 'efiExit' => 'refind_efi', 'adDomain' => 'example.test', 'adOu' => 'OU=Lab'];
$secrets = ['useAD' => 'sent-use-ad', 'ADUser' => 'sent-ad-user', 'ADPass' => 'sent-ad-password',
    'adPass' => 'sent-ad-password-2', 'ADPassLegacy' => 'sent-legacy', 'productKey' => 'sent-product-key'];
$wire['host'][0]['settings'] = $offered + $secrets;
$settingsOf = static function (int $host = 11) use ($pdo, $columns): array {
    $select = [];
    foreach ($columns as $field => $column) {
        $select[] = "`$column` AS `$field`";
    }
    return array_map('strval', $pdo->query('SELECT ' . implode(',', $select) . " FROM hosts WHERE hostID=$host")
        ->fetch(\PDO::FETCH_ASSOC));
};
$set = static function (string $field, string $value) use ($pdo, $columns): void {
    $pdo->prepare("UPDATE hosts SET `{$columns[$field]}`=? WHERE hostID=11")->execute([$value]);
};
$offer = static function (string $field, $value) use (&$wire): void {
    $wire['host'][0]['settings'][$field] = $value;
};
$apply = static fn (): array => $call('applyexportPost', ['id' => 4, 'hostSettings' => 1]);
$held = static function (array $body): array {
    $fields = [];
    foreach ($body['conflicts'] ?? [] as $conflict) {
        foreach (preg_grep('/^settings\./', $conflict['fields']) as $field) {
            $fields[] = substr($field, strlen('settings.'));
        }
    }
    sort($fields);
    return $fields;
};
$empty = array_fill_keys(array_keys($columns), '');
foreach (array_keys($columns) as $field) {
    $set($field, '');
}
$unsupported = 'The source server does not support host deployment settings. Update it to use this option.';
[$status, $body] = $apply();
$t->check('a source without host settings is named in one line, and nothing changes: ' . json_encode($body),
    202 === $status && $empty === $settingsOf()
    && 1 === count(array_keys($body['details'] ?? [], $unsupported, true)));
$settingsVersion = true;
[$status, $body] = $call('applyexportPost', ['id' => 4]);
$t->check('without the opt-in no setting is taken: ' . json_encode($body), 202 === $status && $empty === $settingsOf()
    && !isset($body['hostSettingsUnsupported']) && [] === $held($body));
$set('kernelArgs', 'local-argument');
[$status, $body] = $apply();
$t->check('an empty local value takes the source value, and a different one stays and is named: ' . json_encode($body),
    202 === $status && ['kernelArgs' => 'local-argument'] + $offered == $settingsOf() && ['kernelArgs'] === $held($body)
    && 1 === count(array_keys($body['details'] ?? [], 'Conflict: host 31 source-host'
        . ' (This server has another value for: Host Kernel Arguments. The local value stays.)', true))
    && !isset($body['hostSettingsUnsupported']));
$memory = (string)json_encode($pdo->query("SELECT raoSeen,raoApplied FROM remoteApplyObjects WHERE raoType='host'
    AND raoLocalID=11")->fetch(\PDO::FETCH_ASSOC));
$extra = $pdo->query('SELECT CONCAT_WS("|",hostUseAD,hostADUser,hostADPass,hostADPassLegacy,hostProductKey) FROM hosts
    WHERE hostID=11')->fetchColumn();
$t->check('a credential or product key inside settings is never written or remembered: ' . $memory,
    false === strpos((string)$extra, 'sent-') && false === strpos($memory, 'sent-')
    && false !== strpos($memory, 'settings'));
$baseline = static function () use ($pdo): array {
    $applied = json_decode((string)$pdo->query("SELECT raoApplied FROM remoteApplyObjects WHERE raoType='host'
        AND raoLocalID=11")->fetchColumn(), true);
    return $applied['settings'] ?? [];
};
$seen = (array)json_decode((string)$pdo->query("SELECT raoSeen FROM remoteApplyObjects WHERE raoType='host'
    AND raoLocalID=11")->fetchColumn(), true);
$t->check('the baseline is under one key of raoApplied, and raoSeen has no settings: ' . json_encode($baseline()),
    !isset($seen['settings']) && 'nomodeset' !== ($baseline()['kernelArgs'] ?? null)
    && array_diff_key($offered, ['kernelArgs' => 0]) == $baseline());
$t->check('the changed field is in the audit log', 0 < (int)$pdo->query("SELECT COUNT(*) FROM auditChange
    WHERE acSubjectType='host' AND acSubjectID=11 AND acField='kernelDevice'")->fetchColumn());
$set('kernelArgs', '');
[$status, $body] = $apply();
$t->check('a field that Apply never set takes the value once it is empty: ' . json_encode($body), 202 === $status
    && $offered == $settingsOf() && [] === $held($body) && 1 === $body['updated']);
[$status, $body] = $apply();
$t->check('a repeat writes nothing', 202 === $status && 0 === $body['updated'] && [] === $held($body));
$set('kernelDevice', '/dev/nvme0n1');
$offer('kernelArgs', 'quiet');
[$status, $body] = $apply();
$t->check('a local edit stays and is named, and the other fields still apply: ' . json_encode($body), 202 === $status
    && '/dev/nvme0n1' === $settingsOf()['kernelDevice'] && 'quiet' === $settingsOf()['kernelArgs']
    && ['kernelDevice'] === $held($body));
$offer('kernelDevice', '/dev/nvme0n1');
[$status, $body] = $apply();
$call('applyexportPost', ['id' => 4]);
$offer('kernelDevice', '/dev/sdb');
[$status, $body] = $apply();
$t->check('the baseline survives a run with the option off: ' . json_encode($body), 202 === $status
    && '/dev/sdb' === $settingsOf()['kernelDevice'] && [] === $held($body));
foreach ([
    'a line break' => ['kernelArgs', "quiet\nchain http://other.test/x"],
    'a carriage return' => ['adOu', "OU=Lab\rOU=Two"],
    'a tab' => ['adDomain', "example\t.test"],
    'a delete character' => ['kernelDevice', "/dev/sda\x7f"],
    'a value too long for its column' => ['kernelDevice', str_repeat('a', 251)],
    'an exit type that this server does not offer' => ['efiExit', 'chainload'],
    'a value that is no string' => ['adDomain', 7],
    'an iPXE and' => ['kernelArgs', 'quiet && chain http://x/y'],
    'an iPXE or' => ['kernelArgs', 'quiet || x'],
    'an iPXE semicolon' => ['kernelArgs', 'quiet ; x'],
    'an iPXE comment' => ['kernelArgs', 'quiet #x'],
    'a backslash at the end, which joins the next line' => ['kernelArgs', 'quiet \\'],
    'a semicolon that the boot menu uncovers' => ['kernelArgs', ';& chain http://x/y'],
    'a semicolon before a variable' => ['kernelDevice', ';${} chain http://x/y'],
    'a word that ends in a backslash' => ['kernelArgs', 'quiet x\\ fogcontent=1'],
    'a separator in the primary disk' => ['kernelDevice', '/dev/sda && reboot'],
] as $what => [$field, $value]) {
    $before = $settingsOf();
    $good = $wire['host'][0]['settings'][$field];
    $offer($field, $value);
    [$status, $body] = $apply();
    $t->check("$what is a conflict for that field only: " . json_encode($body), 202 === $status
        && $before === $settingsOf() && [$field] === $held($body));
    $offer($field, $good);
}
foreach (['a&&b', 'x=1;2', 'a#b', 'quiet'] as $value) {
    $offer('kernelArgs', $value);
    [$status, $body] = $apply();
    $t->check("$value is no separator, so it applies: " . json_encode($body), 202 === $status
        && $value === $settingsOf()['kernelArgs'] && [] === $held($body));
}
$offer('kernelArgs', 'spaced ');
$apply();
[$status, $body] = $apply();
$t->check('a value with outer space is stored trimmed, and the next run has no conflict: ' . json_encode($body),
    202 === $status && 'spaced' === $settingsOf()['kernelArgs'] && [] === $held($body));
$offer('kernelArgs', 'quiet');
[$status, $body] = $apply();
$t->check('and a later value applies', 202 === $status && 'quiet' === $settingsOf()['kernelArgs'] && [] === $held($body));
// A host that joins the domain here keeps its domain.
$joins = static function (string $value) use ($pdo): void {
    $pdo->prepare('UPDATE hosts SET hostUseAD=? WHERE hostID=11')->execute([$value]);
};
$domain = 'Conflict: host 31 source-host (This host joins the domain with an account of this server, so'
    . ' its domain stays. To change it, set it by hand. The source has "%s".)';
$joins('1');
[$status, $body] = $apply();
$t->check('a joining host with an equal domain is no conflict', 202 === $status && [] === $held($body));
$offer('adOu', 'OU=Moved');
[$status, $body] = $apply();
$t->check('a joining host takes a new OU: ' . json_encode($body), 202 === $status
    && 'OU=Moved' === $settingsOf()['adOu'] && [] === $held($body));
foreach (['other.test', 'other.test', ''] as $value) {
    $offer('adDomain', $value);
    [$status, $body] = $apply();
    $t->check("a joining host keeps its domain when the source sends '$value': " . json_encode($body), 202 === $status
        && 'example.test' === $settingsOf()['adDomain'] && ['adDomain'] === $held($body)
        && in_array(sprintf($domain, $value), $body['details'] ?? [], true) && 'example.test' === $baseline()['adDomain']
        && '1' === $pdo->query('SELECT hostUseAD FROM hosts WHERE hostID=11')->fetchColumn());
}
$offer('adDomain', 'EXAMPLE.TEST');
[$status, $body] = $apply();
$t->check('a domain in another letter case is no conflict: ' . json_encode($body), 202 === $status
    && 'example.test' === $settingsOf()['adDomain'] && [] === $held($body));
$offer('adDomain', 'other.test');
$joins('0');
[$status, $body] = $apply();
$t->check('with the join off the domain applies: ' . json_encode($body), 202 === $status
    && 'other.test' === $settingsOf()['adDomain'] && [] === $held($body));
$offer('adDomain', '');
$apply();
$joins('1');
$offer('adDomain', 'example.test');
[$status, $body] = $apply();
$t->check('a joining host also keeps an empty domain: ' . json_encode($body), 202 === $status
    && '' === $settingsOf()['adDomain'] && ['adDomain'] === $held($body));
$joins('');
[$status, $body] = $apply();
$t->check('with no join the domain applies', 202 === $status && 'example.test' === $settingsOf()['adDomain']
    && [] === $held($body));
$offer('adOu', 'OU=Lab');
$apply();
$offer('biosExit', 'grub');
unset($wire['host'][0]['settings']['adOu']);
[$status, $body] = $apply();
$t->check('a missing field is a conflict, and the others apply: ' . json_encode($body), 202 === $status
    && 'grub' === $settingsOf()['biosExit'] && 'OU=Lab' === $settingsOf()['adOu'] && ['adOu'] === $held($body));
$offer('adOu', 'OU=Lab');
$offer('biosExit', '');
[$status, $body] = $apply();
$t->check('an empty exit type is valid', 202 === $status && '' === $settingsOf()['biosExit'] && [] === $held($body));
$full = $wire['host'][0]['settings'];
$wire['host'][0]['settings'] = 'not an object';
$before = $settingsOf();
[$status, $body] = $apply();
$sorted = array_keys($columns);
sort($sorted);
$t->check('and one line names all of them, with no code name: ' . json_encode($body['details'] ?? []),
    1 === count(preg_grep('/The source sent no value that this server can use for: Host Kernel, .*Host Primary Disk/', $body['details'] ?? []))
    && [] === preg_grep('/settings\./', $body['details'] ?? []));
$t->check('settings that are no object are a conflict for each field, and nothing is written: ' . json_encode($body),
    202 === $status && $before === $settingsOf() && $sorted === $held($body));
$wire['host'][0]['settings'] = $full;
foreach (['kernel' => ['../bzImage', 'absent', 'init.xz'], 'init' => ['../init.xz', 'bzImage']] as $field => $names) {
    foreach ($names as $name) {
        $before = $settingsOf();
        $good = $wire['host'][0]['settings'][$field];
        $offer($field, $name);
        [$status, $body] = $apply();
        $t->check("$field $name is not a boot file here, so the local value stays: " . json_encode($body),
            202 === $status && $before === $settingsOf() && [$field] === $held($body)
            && 1 === count(array_keys($body['details'] ?? [], 'Conflict: host 31 source-host (Host ' . ucfirst($field)
                . ": this server has no boot file \"$name\". The local value stays.)", true)));
        $offer($field, $good);
    }
}
$offer('kernel', 'bzImage-next');
rename($boot, "$boot.gone");
[$status, $body] = $apply();
$t->check('a kernel folder that cannot be read refuses a name: ' . json_encode($body), 202 === $status
    && 'bzImage' === $settingsOf()['kernel'] && ['kernel'] === $held($body));
rename("$boot.gone", $boot);
[$status, $body] = $apply();
$t->check('a boot file that is here applies: ' . json_encode($body), 202 === $status
    && 'bzImage-next' === $settingsOf()['kernel'] && [] === $held($body));
// The list of one run is not kept for the next one: the daemon lives long.
file_put_contents("$boot/bzImage-late", $kernel);
$offer('kernel', 'bzImage-late');
[$status, $body] = $apply();
$t->check('a kernel that was added between two runs is seen: ' . json_encode($body), 202 === $status
    && 'bzImage-late' === $settingsOf()['kernel'] && [] === $held($body));
$offer('kernel', '');
[$status, $body] = $apply();
$t->check('an empty kernel name applies, and means the default', 202 === $status && '' === $settingsOf()['kernel']
    && [] === $held($body));
$offer('kernelArgs', 'held');
foreach (['hostPending', 'hostMaintenanceOnly'] as $flag) {
    $pdo->exec("UPDATE hosts SET $flag=1 WHERE hostID=11");
    [$status, $body] = $apply();
    $t->check("a host with $flag gets no settings: " . json_encode($body), 202 === $status
        && 'quiet' === $settingsOf()['kernelArgs']);
    $pdo->exec("UPDATE hosts SET $flag=0 WHERE hostID=11");
}
$pdo->exec("INSERT INTO tasks (taskName,taskHostID,taskStateID,taskTypeID) VALUES ('settings guard',11,1,1)");
[$status, $body] = $apply();
$t->check('a host with a task keeps its settings, with a reason that names them: ' . json_encode($body), 202 === $status
    && 'quiet' === $settingsOf()['kernelArgs'] && ['kernelArgs'] === $held($body)
    && 1 === count(preg_grep('/active task.*Host Kernel Arguments/', $body['details'] ?? []))
    && 'quiet' === $baseline()['kernelArgs']);
$pdo->exec("DELETE FROM tasks WHERE taskName='settings guard'");
[$status, $body] = $apply();
$t->check('after the task they apply', 202 === $status && 'held' === $settingsOf()['kernelArgs']);
$saved = $wire;
$wire['host'] = [['id' => 34, 'name' => 'source-fresh', 'settings' => $offered]];
$wire['macaddressassociation'] = [['id' => 44, 'hostId' => 34, 'mac' => '02:00:00:00:12:04',
    'primary' => true, 'pending' => false]];
// A new host is the one case where only the settings ask for host.edit.
$as(2, ['remoteserver.edit', 'host.view', 'host.create']);
[$status, $body] = $apply();
$t->check('a new host is not created with settings without host edit: ' . json_encode($body), 403 === $status
    && false === $pdo->query("SELECT hostID FROM hosts WHERE hostName='source-fresh'")->fetchColumn());
$as(1, []);
[$status, $body] = $apply();
$fresh = (int)$pdo->query("SELECT hostID FROM hosts WHERE hostName='source-fresh'")->fetchColumn();
$t->check('a new host is created with the settings: ' . json_encode($body), 202 === $status && $fresh > 0
    && $offered == $settingsOf($fresh));
$wire = $saved;
// The later checks expect one bound host.
$pdo->exec("DELETE FROM remoteApplyObjects WHERE raoType='host' AND raoLocalID=$fresh");
$pdo->exec("DELETE FROM hostMAC WHERE hmHostID=$fresh");
$pdo->exec("DELETE FROM hosts WHERE hostID=$fresh");
$pdo->exec("DELETE FROM remoteApplyObjects WHERE raoType='macaddressassociation' AND raoLocalID NOT IN (SELECT hmID FROM hostMAC)");
$settingsVersion = false;

[$status] = $call('releaseboundhostPost', ['id' => 4, 'host' => 11]);
$t->check("a release needs the confirmation ($status)", 400 === $status && [11] === $bound());
[$status] = $call('releaseboundhostPost', ['id' => 0, 'host' => 11, 'confirmed' => 1]);
$t->check("a release without a pairing is refused while the pairing exists ($status)", 409 === $status && [11] === $bound());
// Release does not contact the source, so a certificate that changed there must not block it.
$pdo->exec("UPDATE remoteServers SET rsPendingPin = 'changed', rsTokenCipher = '' WHERE rsID = 4");
[$status] = $call('releaseboundhostPost', ['id' => 4, 'host' => 11, 'confirmed' => 1]);
$t->check("a confirmed release removes the binding ($status)", 202 === $status && [] === $bound());
// A new bind has no baseline, so a setting that differs here stays.
$pdo->prepare("UPDATE remoteServers SET rsPendingPin = '', rsTokenCipher = ? WHERE rsID = 4")
    ->execute([RemoteSecret::encrypt('test-token')]);
$set('kernelArgs', 'set-here');
$settingsVersion = true;
$status = $confirm($compare());
$t->check("the released host is bound again ($status)", 202 === $status && [11] === $bound());
[$status, $body] = $apply();
$t->check('after a new bind a local setting that differs stays and is a conflict: ' . json_encode($body),
    202 === $status && 'set-here' === $settingsOf()['kernelArgs'] && in_array('kernelArgs', $held($body), true));
$t->finish();
