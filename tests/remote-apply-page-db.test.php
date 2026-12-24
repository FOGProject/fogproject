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
ImagePull::$fetcher = static function ($url, $options, $onBody) use (&$wire, &$requests, $source) {
    ++$requests;
    $path = (string)parse_url($url, PHP_URL_PATH);
    foreach ($wire as $type => $rows) {
        if ('/fog/api/v2' . V2PeerExport::pathOf($type) === $path) {
            $onBody((string)json_encode(['version' => 1, 'serverId' => $source, 'data' => $rows,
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
$t->finish();
