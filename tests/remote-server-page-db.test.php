<?php
/**
 * The Remote FOG Servers page against a scratch database (ADR 0055, slice 3b, S4).
 *
 * The REAL page (FOG\Pages\RemoteServerManagement) and the REAL database. Its
 * two outside calls are replaced: the source server answers at
 * ImagePull::$fetcher, and the key a source presents comes from a static the
 * test sets (FosTlsPin::remotePin() has its own test, tests/fos-tls-pin.test.php).
 *
 * THE RISK. The page decides who this machine trusts and where an API token
 * goes. A token sent to a key nobody confirmed, a token stored for a source
 * that never accepted it, or a user without the node reaching a sub, would
 * each hand image bytes or a credential to the wrong party. This pins:
 *
 *  - permission: the node is in the registry and seeded to no role; every
 *    page sub has an explicit mapping, on both verbs; a user without the node
 *    is refused on EVERY sub of the map; Pick without image.create is refused
 *    and creates nothing; the generic subs of FOGPage are the page's own
 *    refusals;
 *  - the order of trust: the token is refused before the pin is confirmed (no
 *    request leaves, no cipher is stored); a wrong pin confirms nothing; with
 *    no remote.key the token is refused; the cipher is stored only after a
 *    pinned 200, is not the token, and is never in any answer or list;
 *  - the pick: the path rules, a name that exists (409 with the name), the
 *    rows (allowRemotePull 0, isEnabled 0, riWasEnabled), a primary group, the
 *    engine and the WIM values of a WIM image, and a refusal that creates
 *    nothing when they cannot be used (#3577);
 *  - the lock (decision 7): Image::save refuses isEnabled = 1 on a linked
 *    image that never pulled, through the page's save path and through a real
 *    API PUT, and allows it once the image is unlinked;
 *  - "Pull all images" (#3089): who may turn it on, who takes it over with a new
 *    token, pin or group, when it goes off, and who reads a reason.
 *
 * Needs FOG_TEST_DSN and php-cgi; skips without FOG_TEST_DSN.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13504' php tests/remote-server-page-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// The API PUT runs this file again as a php-cgi child.
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP remote server page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// The key file lives in a directory this test owns. Before boot, so init.php's
// own default does not take the name.
$rspKeyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-rsp-key-');
unlink($rspKeyRoot);
define('FOG_PKI_DIR', $rspKeyRoot);
$rspKeyFile = $rspKeyRoot . '/secrets/remote.key';
mkdir($rspKeyRoot . '/secrets', 0700, true);
file_put_contents($rspKeyFile, str_repeat('0123456789abcdef', 4));
register_shutdown_function(function () use ($rspKeyFile, $rspKeyRoot) {
    @unlink($rspKeyFile);
    @rmdir($rspKeyRoot . '/secrets');
    @rmdir($rspKeyRoot);
});

// rawRequestParam() reads filter_input(), which the CLI answers with null.
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/remote-pull-fixture.php';
require_once __DIR__ . '/lib/bin-read-hook.php';

use FOG\Auth\Authorization;
use FOG\Items\Image;
use FOG\Items\User;
use FOG\Pages\ImageManagement;
use FOG\Pages\RemoteServerManagement;
use FOG\Router\V2PeerExport;
use FOG\Service\ImagePull;
use FOG\Service\RemoteApplySchedule;
use FOG\Util\RemoteSecret;

$ctx = rpfBoot('rspage');
// RspSent, RspPage and RspImagePage extend FOG classes: declared after boot.
require_once __DIR__ . '/lib/remote-server-page-classes.php';
$t = new FogChecks();
$pdo = $ctx['pdo'];
$root = $ctx['root'];
$world = $ctx['world'];
$pdo->exec("SET SESSION sql_mode = ''");

const RSP_PIN_A = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
const RSP_PIN_B = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=';
const RSP_URL = 'https://src.example.test/fog';

// ---------------------------------------------------------------------------
// The world: a group whose master is on this machine, one that is not, a
// second user, and the source's answers.
// ---------------------------------------------------------------------------
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$member = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, '
    . '`ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`) VALUES (?, \'1\', ?, ?, ?, ?, \'1\', \'u\', \'p\')'
);
$member->execute(['master1', 1, $root, $root, '10.254.254.1']);
$member->execute(['master2', 2, '/elsewhere', '/elsewhere', '10.254.254.99']);
FogTestHarness::setStatic('FOGBase', 'ips', ['10.254.254.1']);
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (2, 'Windows')");

/**
 * The permissions each user holds.
 */
$setPerms = function (array $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => $perms]);
};
$actAs = function (int $id) {
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($id));
};
$setPerms([]);

// The source answers through the world; a grant carries the image definition.
$imageDef = [
    'name' => 'win11', 'description' => 'the source description', 'osID' => 'Windows', 'imageTypeID' => 'Single Disk',
    'imagePartitionTypeID' => 'Everything', 'format' => '0', 'compress' => '6', 'isEnabled' => '1',
];
// The requests the source saw. An object, so a reset and the fetcher's writes are one value.
$seen = new RspSeen();
ImagePull::$fetcher = function ($url, $options, $onBody) use ($world, &$imageDef, $seen) {
    $bearer = '';
    foreach ((array)($options[CURLOPT_HTTPHEADER] ?? []) as $h) {
        if (0 === strpos($h, 'Authorization: Bearer ')) {
            $bearer = substr($h, strlen('Authorization: Bearer '));
        }
    }
    $seen->add([
        'method' => (string)($options[CURLOPT_CUSTOMREQUEST] ?? 'GET'),
        'url' => $url,
        'bearer' => $bearer,
        'pin' => (string)($options[CURLOPT_PINNEDPUBLICKEY] ?? ''),
    ]);
    $path = (string)parse_url($url, PHP_URL_PATH);
    // Slice 3c: the source's group and host exports, from $world->exports.
    if (1 === preg_match('#/api/v1/(group|host)/export$#', $path, $m)) {
        if (RPF_API_TOKEN !== $bearer) {
            $onBody('x', 401);
            return ['status' => 401, 'error' => '', 'errno' => 0, 'headers' => []];
        }
        if (in_array($m[1], $world->exportDenied, true)) {
            $onBody('x', 403);
            return ['status' => 403, 'error' => '', 'errno' => 0, 'headers' => []];
        }
        if ('host' === $m[1] && $world->hostExportTimesOut) {
            return ['status' => 0, 'error' => 'Operation timed out', 'errno' => 28, 'headers' => []];
        }
        // A source on this slice answers 404 for a group it does not have.
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        if (!$world->ignoreGroupFilter && isset($query['group']) && 'lab' !== $query['group']) {
            $onBody('{"error":"No group has this name."}', 404);
            return ['status' => 404, 'error' => '', 'errno' => 0, 'headers' => []];
        }
        $ok = $onBody((string)($world->exports[$m[1]] ?? ''), 200);
        return ['status' => 200, 'error' => $ok ? '' : 'write', 'errno' => $ok ? 0 : 23, 'headers' => []];
    }
    if (1 === preg_match('#/api/v1/imagetransfer/\d+$#', $path)) {
        $captured = '';
        $answer = $world->handle(
            $url,
            $options,
            function ($chunk, $status) use (&$captured) {
                $captured .= $chunk;
                return true;
            }
        );
        if (201 === (int)$answer['status']) {
            $doc = json_decode($captured, true);
            $doc['image'] = $imageDef;
            $captured = (string)json_encode($doc);
        }
        $ok = $onBody($captured, (int)$answer['status']);
        return ['status' => $answer['status'], 'error' => $ok ? '' : 'write', 'errno' => $ok ? 0 : 23, 'headers' => []];
    }
    return $world->handle($url, $options, $onBody);
};
$world->generation = 2;
$world->files = ['A.img' => str_repeat('a2', 40), 'B.img' => str_repeat('b2', 50)];

/**
 * Calls a page method with a request, as the dispatcher would.
 *
 * @return array status, body
 */
$call = function (string $method, array $post = [], array $get = []) {
    efdRequest('remoteserver', '', $post);
    $_GET = $get;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post;
    $GLOBALS['filter_input_fixture'][INPUT_GET] = $get;
    ob_start();
    try {
        (new RspPage())->{$method}();
        ob_end_clean();
        return [0, []];
    } catch (RspSent $sent) {
        ob_end_clean();
        return [$sent->status, $sent->body];
    }
};
$server = function (int $id = 1) use ($pdo): array {
    return rpfRow($pdo, "SELECT * FROM remoteServers WHERE rsID = $id");
};
// A stored cipher is NULL or the empty text (the model writes '' for no value).
$noCipher = function (array $row): bool {
    return null === $row['rsTokenCipher'] || '' === $row['rsTokenCipher'];
};
$count = function (string $table) use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
};
// Saves the general tab of an image, as the image page's editPost() does. The
// id is the picked image's (efdPost() always names image 1).
$pickedImageID = 0;
$savePage = function (array $post) use (&$pickedImageID): array {
    efdRequest('image', 'image-general', $post);
    $GLOBALS['id'] = $pickedImageID;
    $page = new RspImagePage();
    try {
        $page->editPost();
    } catch (EfdSent $sent) {
        return [$sent->status, (string)($sent->body['error'] ?? '')];
    }
    return [0, ''];
};

// ---------------------------------------------------------------------------
// 1. Permission.
// ---------------------------------------------------------------------------
$registry = Authorization::registry();
$t->check(
    'the registry names remoteserver with view, create, edit and delete',
    ['view', 'create', 'edit', 'delete'] === ($registry['remoteserver'] ?? null)
);
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
$t->check(
    'no schema step seeds a remoteserver permission to a role',
    0 === preg_match('/[\'"]remoteserver\.[a-z*]+[\'"]/', $schema)
);

$expected = [
    '' => 'remoteserver.view', 'list' => 'remoteserver.view', 'getremoteserverlist' => 'remoteserver.view',
    'getversioninformation' => 'remoteserver.view',
    'comparesharedsettings' => 'remoteserver.view',
    'applysharedsettings' => 'settings.edit',
    'getremoteimages' => 'remoteserver.view',
    'getremotesnapins' => 'remoteserver.edit', 'picksnapin' => 'remoteserver.edit',
    'getremoteprinters' => 'remoteserver.edit', 'mapremoteprinter' => 'remoteserver.edit',
    'unlinkremoteprinter' => 'remoteserver.edit',
    'getremotegroups' => 'remoteserver.view',
    'testserver' => 'remoteserver.view',
    'pullgroup' => 'remoteserver.edit', 'applyexport' => 'remoteserver.edit',
    'applyhostsnapins' => 'remoteserver.edit', 'applyhostprinters' => 'remoteserver.edit', 'saveapplyschedule' => 'remoteserver.edit',
    'bindexistinghost' => 'remoteserver.edit', 'releaseboundhost' => 'remoteserver.edit', 'addserver' => 'remoteserver.create',
    'confirmpin' => 'remoteserver.edit', 'settoken' => 'remoteserver.edit', 'editserver' => 'remoteserver.edit',
    'pullnow' => 'remoteserver.edit', 'pullfirmware' => 'remoteserver.edit',
    'setauto' => 'remoteserver.edit', 'accept' => 'remoteserver.edit',
    'unlink' => 'remoteserver.edit', 'pick' => 'remoteserver.edit',
    // #3043: the Test Fix buttons, and the replication token card.
    'fixreplication' => 'remoteserver.edit', 'fixservehttps' => 'remoteserver.edit',
    'fixchunkindex' => 'remoteserver.edit', 'replicationtoken' => 'remoteserver.view',
    'deleteserver' => 'remoteserver.delete',
];
// By reflection, so a missing node reads as an empty map and not as a static fact.
$overrides = (array)(new \ReflectionClass(Authorization::class))->getConstant('SUB_OVERRIDES');
$map = (array)($overrides['remoteserver'] ?? []);
$t->check('the sub map holds exactly the expected subs', $expected === $map);
$wrong = [];
foreach ($expected as $sub => $perm) {
    foreach ([false, true] as $isPost) {
        if (Authorization::resolvePagePermission('remoteserver', $sub, $isPost) !== $perm) {
            $wrong[] = $sub . ($isPost ? ' POST' : ' GET');
        }
    }
}
$t->check('every sub resolves to its mapped permission on both verbs: ' . implode(',', $wrong), [] === $wrong);

// Every sub the page declares has a mapping; the rest are its refusals.
$refusals = [
    'export', 'getexportlist', 'exportall', 'exportjson', 'exportrow', 'import', 'importpost', 'importtext', 'delete',
    'deletemulti', 'adinfo', 'kernelfetch', 'initrdfetch', 'configure', 'authorize', 'requestclientinfo', 'clearaes',
    'clearpmtasks', 'wakeemup', 'newpmdisplay', 'unisearch',
];
$unmapped = [];
$inherited = [];
$harmless = [
    '__construct', 'index', 'set', 'get', '__toString', 'render', 'process', 'buildHeaderRow', 'buildRow',
    'indexDivDisplay', 'getSpecialCrons', 'getKernels', 'getInitrds', 'adFieldsToDisplay', 'orderBy',
];
foreach ((new \ReflectionClass(RemoteServerManagement::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
    $owner = $m->getDeclaringClass()->getName();
    if ($m->isStatic() || in_array($m->getName(), $harmless, true)) {
        continue;
    }
    if (RemoteServerManagement::class !== $owner) {
        $inherited[] = $m->getName();
        continue;
    }
    $sub = strtolower(preg_replace('/Post$/', '', $m->getName()));
    if (!isset($map[$sub]) && !in_array($sub, $refusals, true) && !in_array(strtolower($m->getName()), $refusals, true)) {
        $unmapped[] = $m->getName();
    }
}
$t->check('every public sub the page declares is mapped or refused: ' . implode(',', $unmapped), [] === $unmapped);
$t->check('no public FOGPage sub is inherited unrefused: ' . implode(',', $inherited), [] === $inherited);

// A user without the node is refused on EVERY sub of the map, both verbs.
$setPerms(['image.create', 'image.view', 'host.view']);
$granted = [];
foreach (array_keys($map) as $sub) {
    foreach ([false, true] as $isPost) {
        if (Authorization::can(Authorization::resolvePagePermission('remoteserver', $sub, $isPost), 2)) {
            $granted[] = $sub;
        }
    }
}
$t->check('a user without remoteserver is refused on every sub of the map: ' . implode(',', $granted), [] === $granted);
// And the grants are per action: view alone reaches the view subs only.
$setPerms(['remoteserver.view']);
$reach = [];
foreach (array_keys($map) as $sub) {
    if (Authorization::can(Authorization::resolvePagePermission('remoteserver', $sub, true), 2)) {
        $reach[] = $sub;
    }
}
sort($reach);
$t->check(
    'remoteserver.view alone reaches the view subs and no other',
    // replicationtoken (#3043): the route needs the page's own permission
    // (remoteserver.view); its handler then also needs user.create and the
    // three permissions of the role, which this user does not hold.
    ['', 'comparesharedsettings', 'getremotegroups', 'getremoteimages', 'getremoteserverlist', 'getversioninformation', 'list', 'replicationtoken', 'testserver'] === $reach
);
$t->check('a holder of "*" reaches every sub', true === Authorization::can('remoteserver.delete', 1));

// The generic subs answer 404 and write nothing.
$rowsBefore = [$count('remoteServers'), $count('remoteImages')];
$bad = [];
foreach (['export', 'getExportList', 'exportAll', 'import', 'importPost', 'delete', 'deletemulti', 'unisearch', 'clearAES'] as $method) {
    list($status) = $call($method, ['id' => 1]);
    if (404 !== $status) {
        $bad[] = $method . '=' . $status;
    }
}
$t->check('the generic subs answer 404: ' . implode(',', $bad), [] === $bad);
$t->check('and wrote nothing', $rowsBefore === [$count('remoteServers'), $count('remoteImages')]);

// ---------------------------------------------------------------------------
// 2. Add server: nothing is trusted yet.
// ---------------------------------------------------------------------------
RspPage::$pin = RSP_PIN_A;
list($status) = $call('addserverPost', ['name' => 'src', 'url' => 'http://src.example.test/fog', 'groupid' => 1]);
$t->check('add: an http address is refused', 400 === $status && 0 === $count('remoteServers'));
list($status) = $call('addserverPost', ['name' => 'src', 'url' => 'https://127.0.0.1/fog', 'groupid' => 1]);
$t->check('add: a loopback address is refused', 400 === $status && 0 === $count('remoteServers'));
list($status) = $call('addserverPost', ['name' => 'src', 'url' => RSP_URL, 'groupid' => 2]);
$t->check('add: a group whose master is not on this machine is refused', 409 === $status && 0 === $count('remoteServers'));
list($status, $body) = $call('addserverPost', ['name' => 'src', 'url' => RSP_URL, 'groupid' => '']);
$t->check(
    'add: with no storage group, the message names the storage group (#3529)',
    400 === $status && 0 === $count('remoteServers')
    && false !== strpos((string)json_encode($body), 'Choose a storage group')
);
RspPage::$pin = '';
list($status) = $call('addserverPost', ['name' => 'src', 'url' => RSP_URL, 'groupid' => 1]);
$t->check('add: a source whose key cannot be read is refused, nothing saved', 502 === $status && 0 === $count('remoteServers'));
RspPage::$pin = RSP_PIN_A;
list($status, $body) = $call('addserverPost', ['name' => 'src', 'url' => RSP_URL . '/', 'groupid' => 1]);
$s = $server();
$t->check(
    'add: the key is kept as the PENDING pin; no pin is confirmed, no token is stored',
    202 === $status && RSP_PIN_A === ($body['pin'] ?? '') && 'src' === $s['rsName'] && RSP_URL === $s['rsURL']
    && '' === $s['rsPin'] && RSP_PIN_A === $s['rsPendingPin'] && $noCipher($s) && 1 === (int)$s['rsStorageGroupID']
);
list($status) = $call('addserverPost', ['name' => 'src', 'url' => RSP_URL, 'groupid' => 1]);
$t->check('add: a second server of the same name is refused', 409 === $status && 1 === $count('remoteServers'));

// ---------------------------------------------------------------------------
// 3. The token is refused before the pin is confirmed.
// ---------------------------------------------------------------------------
$seen->reset();
list($status, $body) = $call('settokenPost', ['id' => 1, 'token' => RPF_API_TOKEN]);
$t->check('token before the pin is confirmed: refused (409)', 409 === $status);
$t->check('token before the pin is confirmed: no request left this machine', 0 === count($seen->all()));
$t->check('token before the pin is confirmed: no cipher is stored', $noCipher($server()));
$t->check('token before the pin is confirmed: the answer does not hold the token', false === strpos((string)json_encode($body), RPF_API_TOKEN));

// ---------------------------------------------------------------------------
// 4. Confirm the pin.
// ---------------------------------------------------------------------------
list($status) = $call('confirmpinPost', ['id' => 1, 'pin' => RSP_PIN_B]);
$t->check('confirm: a pin that is not the pending one confirms nothing', 409 === $status && '' === $server()['rsPin'] && RSP_PIN_A === $server()['rsPendingPin']);
list($status) = $call('confirmpinPost', ['id' => 1, 'pin' => '']);
$t->check('confirm: an empty pin confirms nothing', 409 === $status && '' === $server()['rsPin']);
list($status) = $call('confirmpinPost', ['id' => 1, 'pin' => ' ' . RSP_PIN_A . "\n"]);
$s = $server();
$t->check(
    'confirm: the pending pin (trimmed) becomes the pin, and the pending pin is cleared',
    202 === $status && RSP_PIN_A === $s['rsPin'] && '' === $s['rsPendingPin']
);
list($status) = $call('confirmpinPost', ['id' => 1, 'pin' => RSP_PIN_A]);
$t->check('confirm: with nothing pending, nothing is confirmed', 409 === $status);

// ---------------------------------------------------------------------------
// 5. Save the token.
// ---------------------------------------------------------------------------
$keyText = (string)file_get_contents($rspKeyFile);
unlink($rspKeyFile);
$seen->reset();
list($status, $body) = $call('settokenPost', ['id' => 1, 'token' => RPF_API_TOKEN]);
$t->check('token: with no remote.key it is refused, naming the file', 500 === $status && false !== strpos((string)($body['error'] ?? ''), 'remote.key is missing'));
$t->check('token: with no remote.key no request left and no cipher is stored', 0 === count($seen->all()) && $noCipher($server()));
file_put_contents($rspKeyFile, $keyText);

$seen->reset();
list($status, $body) = $call('settokenPost', ['id' => 1, 'token' => 'wrong-token']);
$t->check('token: a source that refuses it (401) stores nothing', 409 === $status && $noCipher($server()));
$t->check(
    'token: the test request is pinned to the confirmed pin and carries the token as the Bearer',
    1 === count($seen->all()) && 'sha256//' . RSP_PIN_A === $seen->all()[0]['pin'] && 'wrong-token' === $seen->all()[0]['bearer'] && 'GET' === $seen->all()[0]['method']
);
$t->check('token: the refusal does not hold the token', false === strpos((string)json_encode($body), 'wrong-token'));
$newRefused = 'The source server refused this token (HTTP 401). Check that you copied the whole token, that it is not revoked, expired or disabled, and that its user is enabled.';
$t->check('token: the refusal of a first token says what to check: ' . json_encode($body), $newRefused === ($body['error'] ?? ''));
$world->listErrno = 7;
$world->listError = 'Failed to connect to src.example.test port 443';
list($status, $body) = $call('settokenPost', ['id' => 1, 'token' => RPF_API_TOKEN]);
$t->check('token: an unreachable source stores nothing', 502 === $status && $noCipher($server()));
$world->listErrno = 0;
$world->listStatus = 500;
list($status) = $call('settokenPost', ['id' => 1, 'token' => RPF_API_TOKEN]);
$t->check('token: a 500 from the source stores nothing', 502 === $status && $noCipher($server()));
// The fixture answers that 500 as real curl does: the body callback refuses
// an answer with the wrong status, so curl adds CURLE_WRITE_ERROR (23). The
// message names the source's status, not curl's write error.
list($status, $body) = $call('settokenPost', ['id' => 1, 'token' => RPF_API_TOKEN]);
$t->check(
    'token: a refused status names the source\'s HTTP status, not curl\'s write error',
    502 === $status && false !== strpos((string)($body['error'] ?? ''), 'HTTP 500')
    && false === strpos((string)($body['error'] ?? ''), 'Failure writing')
);
// A 200 whose body runs past the cap: the callback stops it, so curl reports
// a write error on the expected status.
$world->listStatus = 200;
$world->listOversize = true;
list($status, $body) = $call('settokenPost', ['id' => 1, 'token' => RPF_API_TOKEN]);
$world->listOversize = false;
$t->check(
    'token: a write error on the expected status is an answer too large',
    502 === $status && false !== strpos((string)($body['error'] ?? ''), 'larger answer') && $noCipher($server())
);
$world->listErrno = 0;
$world->listError = '';
$world->listStatus = 200;
list($status, $body) = $call('settokenPost', ['id' => 1, 'token' => RPF_API_TOKEN]);
$cipher = (string)$server()['rsTokenCipher'];
$t->check('token: a pinned 200 stores a cipher', 202 === $status && '' !== $cipher);
$t->check('token: the cipher is not the token and decrypts to it', RPF_API_TOKEN !== $cipher && false === strpos($cipher, RPF_API_TOKEN) && RPF_API_TOKEN === RemoteSecret::decrypt($cipher));
$t->check('token: the answer does not hold the token or the cipher', false === strpos((string)json_encode($body), RPF_API_TOKEN) && false === strpos((string)json_encode($body), $cipher));
list($status, $body) = $call('settokenPost', ['id' => 1, 'token' => 'wrong-token']);
$t->check('token: the refusal of another token says that the saved one stays, and it does: ' . json_encode($body),
    409 === $status && $newRefused . ' The saved token stays.' === ($body['error'] ?? '') && $cipher === $server()['rsTokenCipher']);
list($status, $body) = $call('getRemoteServerList');
$t->check(
    'the list holds the state and no token or cipher',
    200 === $status && 'ready' === ($body['data'][0]['state'] ?? '') && true === ($body['data'][0]['hasToken'] ?? null)
    && false === strpos((string)json_encode($body), $cipher) && false === strpos((string)json_encode($body), RPF_API_TOKEN)
);
$t->check('the contact is recorded on a good test', '' !== (string)$server()['rsLastContact'] && '' === $server()['rsLastError']);
$audit = '';
foreach (['history', 'auditLog', 'auditChange'] as $table) {
    $audit .= json_encode($pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC));
}
$t->check('no history or audit row holds the token', '' !== $audit && false === strpos($audit, RPF_API_TOKEN));
$t->check('no history or audit row holds the cipher (the ORM save writes the audit)', false === strpos($audit, $cipher));

// ---------------------------------------------------------------------------
// 6. Edit, and the source's images.
// ---------------------------------------------------------------------------
list($status) = $call('editserverPost', ['id' => 1, 'name' => 'source one', 'enabled' => 1]);
$s = $server();
$t->check('edit: a new name saves and keeps the pin and the token', 202 === $status && 'source one' === $s['rsName'] && RSP_PIN_A === $s['rsPin'] && $cipher === $s['rsTokenCipher']);
list($status) = $call('editserverPost', ['id' => 1, 'receivebandwidth' => '2048']);
$t->check('edit: a positive receive bandwidth is saved', 202 === $status && 2048 === (int)$server()['rsReceiveBandwidth']);
list($status, $body) = $call('getRemoteServerList');
$t->check('the list returns the receive bandwidth', 200 === $status && 2048 === ($body['data'][0]['receiveBandwidth'] ?? null));
list($status) = $call('editserverPost', ['id' => 1]);
$t->check('edit: omitting receive bandwidth preserves the setting', 202 === $status && 2048 === (int)$server()['rsReceiveBandwidth']);
foreach (['-1', '1.5', '1e3', '2147483648', ['1']] as $invalidBandwidth) {
    list($status) = $call('editserverPost', ['id' => 1, 'receivebandwidth' => $invalidBandwidth]);
    $t->check('edit: invalid receive bandwidth leaves the stored limit alone', 400 === $status && 2048 === (int)$server()['rsReceiveBandwidth']);
}
foreach (['', '0'] as $unlimitedBandwidth) {
    $call('editserverPost', ['id' => 1, 'receivebandwidth' => '2048']);
    list($status) = $call('editserverPost', ['id' => 1, 'receivebandwidth' => $unlimitedBandwidth]);
    $t->check('edit: empty or zero saves the unlimited default', 202 === $status && 0 === (int)$server()['rsReceiveBandwidth']);
}
list($status) = $call('editserverPost', ['id' => 1, 'groupid' => 2]);
$t->check('edit: a group with no local master is refused', 409 === $status && 1 === (int)$server()['rsStorageGroupID']);

// Exercise the real read handler and the existing paired transport without
// contacting a server. The stored pairing must be byte-for-byte unchanged.
$oldFetcher = ImagePull::$fetcher;
$peerRequests = [];
$peerStatus = 200;
$peerErrno = 0;
$peerBody = '{"version":"1.9.0-beta.4","channel":"Beta","hasBuild":true,"files":[{"name":"init.xz","role":"init","version":"2026.02","release":"1.9"}]}';
ImagePull::$fetcher = static function ($url, $options, $receive) use (&$peerRequests, &$peerStatus, &$peerErrno, &$peerBody) {
    $peerRequests[] = [$url, $options];
    $receive($peerBody, $peerStatus);
    return ['status' => $peerStatus, 'errno' => $peerErrno, 'error' => '', 'headers' => []];
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$beforeVersions = $server();
list($status, $versionReply) = $call('getVersionInformation', [], ['id' => 1]);
$peerOptions = $peerRequests[0][1] ?? [];
$t->check(
    'versions: one bounded pinned GET with the saved pairing token',
    count($peerRequests) === 1 && $peerRequests[0][0] === RSP_URL . '/api/v1/imagetransfer/versions'
    && $peerOptions[CURLOPT_TIMEOUT] === 5 && $peerOptions[CURLOPT_FOLLOWLOCATION] === false
    && $peerOptions[CURLOPT_PINNEDPUBLICKEY] === 'sha256//' . RSP_PIN_A
    && in_array('Authorization: Bearer ' . RPF_API_TOKEN, $peerOptions[CURLOPT_HTTPHEADER], true)
    && !isset($peerOptions[CURLOPT_CUSTOMREQUEST])
);
$t->check(
    'versions: returns the paired build, FOS files and a live timestamp without changing the pairing',
    $status === 200 && ($versionReply['versions']['version'] ?? '') === '1.9.0-beta.4'
    && ($versionReply['versions']['files'][0]['version'] ?? '') === '2026.02'
    && !empty($versionReply['checkedAt']) && $server() === $beforeVersions
    && strpos((string)json_encode($versionReply), RPF_API_TOKEN) === false
);
foreach ([
    [0, 0, 'Server unreachable'],
    [0, CURLE_OPERATION_TIMEDOUT, 'Server request timed out'],
    [0, \FOG\Service\RemotePull::CURLE_PIN, 'Server key does not match the confirmed pin'],
    [401, 0, 'Server rejected the pairing token or its permission'],
    [403, 0, 'Server rejected the pairing token or its permission'],
    [404, 0, 'Server API does not provide version information'],
    [503, 0, 'Server returned an unsuccessful version response'],
    [200, 0, 'Server returned invalid version information'],
] as [$peerStatus, $peerErrno, $expectedStatus]) {
    $peerBody = '{"version":42}';
    list($status, $versionReply) = $call('getVersionInformation', [], ['id' => 1]);
    $t->check(
        'versions: ' . $expectedStatus . ' (' . $peerStatus . ')',
        $status === 200 && $versionReply === ['status' => $expectedStatus] && $server() === $beforeVersions
    );
}
$requestCount = count($peerRequests);
$pdo->exec('UPDATE remoteServers SET rsEnabled=0 WHERE rsID=1');
list($status, $versionReply) = $call('getVersionInformation', [], ['id' => 1]);
$t->check(
    'versions: disabled pairing is not contacted',
    $status === 200 && $versionReply === ['status' => 'Pairing disabled'] && count($peerRequests) === $requestCount
);
$pdo->exec('UPDATE remoteServers SET rsEnabled=1 WHERE rsID=1');
$pdo->exec('UPDATE remoteServers SET rsTokenCipher=NULL WHERE rsID=1');
list($status, $versionReply) = $call('getVersionInformation', [], ['id' => 1]);
$t->check(
    'versions: pairing without a token is not contacted',
    $status === 200 && $versionReply === ['status' => 'Pairing is missing a confirmed pin or a usable token']
    && count($peerRequests) === $requestCount
);
$pdo->prepare('UPDATE remoteServers SET rsTokenCipher=? WHERE rsID=1')->execute([$cipher]);
list($status) = $call('getVersionInformation', [], ['id' => 'invalid']);
$t->check('versions: rejects an invalid identifier', $status === 400 && count($peerRequests) === $requestCount);
list($status, $versionReply) = $call('getVersionInformation', [], ['id' => 987654]);
$t->check('versions: a server that does not exist is 404', $status === 404 && $versionReply === ['status' => 'No such server.']);
// #4504: a failed read is not an absent server.
$pdo->exec('RENAME TABLE `remoteServers` TO `remoteServersAway`');
$log = FogTestHarness::errorLogOf(static function () use (&$status, &$versionReply, $call) {
    list($status, $versionReply) = $call('getVersionInformation', [], ['id' => 1]);
});
$pdo->exec('RENAME TABLE `remoteServersAway` TO `remoteServers`');
$t->check(
    'versions: a failed read is 500, and does not say that the server does not exist: ' . json_encode([$status, $versionReply]),
    $status === 500 && '' !== (string)($versionReply['status'] ?? '') && 'No such server.' !== $versionReply['status']
    && false === strpos($versionReply['status'], 'SQLSTATE') && count($peerRequests) === $requestCount
);
$t->check('versions: and it is logged', false !== strpos(implode("\n", $log), 'remoteServers'));
$_SERVER['REQUEST_METHOD'] = 'POST';
list($status) = $call('getVersionInformation', [], ['id' => 1]);
$t->check('versions: rejects POST before contacting a source', $status === 405 && count($peerRequests) === $requestCount);

$firstLabel = 'FOG_OTHER_TAG_1_LABEL';
$secondLabel = 'FOG_OTHER_TAG_2_LABEL';
$settingsWrite = $pdo->prepare(
    'INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)'
    . ' ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
);
$settingsWrite->execute([$firstLabel, 'Local asset']);
$settingsWrite->execute([$secondLabel, 'Local inventory']);
$settingsWrite->execute(['FOG_SERVER_LABEL', 'Destination identity']);
$settingValue = static function (string $key) use ($pdo): string {
    $select = $pdo->prepare('SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = ?');
    $select->execute([$key]);
    return (string)$select->fetchColumn();
};
$peerStatus = 200;
$peerErrno = 0;
$sourceSettings = static function (string $first, string $second) use ($firstLabel, $secondLabel): array {
    return [
        ['key' => $firstLabel, 'type' => 'string', 'value' => $first],
        ['key' => $secondLabel, 'type' => 'string', 'value' => $second],
    ];
};
$document = static function (array $sourceRows): string {
    return (string)json_encode(['format' => 1, 'fogVersion' => '1.9.0-beta.4', 'settings' => $sourceRows]);
};
$peerBody = $document($sourceSettings('', 'Peer inventory'));
$apply = static function (array $keys, array $preview) use ($call): array {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    // The management bootstrap trims strings in the live session on the
    // next request. The direct page fixture does not run that bootstrap.
    array_walk_recursive($_SESSION, static function (&$value) {
        if (is_string($value)) {
            $value = trim(str_replace("\0", '', $value));
        }
    });
    Authorization::requirePagePermission('remoteserver', 'applysharedsettings');
    return $call('applySharedSettingsPost', ['id' => 1, 'preview' => $preview['preview'] ?? '', 'keys' => $keys]);
};
$compare = static function () use ($call): array {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    Authorization::requirePagePermission('remoteserver', 'comparesharedsettings');
    return $call('compareSharedSettings', [], ['id' => 1]);
};
$actAs(2);
$setPerms(['remoteserver.view']);
list($status) = $compare();
$t->check('settings preview also requires settings.view', $status === 403);
$setPerms(['settings.edit']);
list($status) = $apply([$firstLabel], []);
$t->check('settings apply also requires remoteserver.view', $status === 403);
$actAs(1);
$pairingBefore = $server();
list($status, $preview) = $compare();
$diff = array_column((array)($preview['rows'] ?? []), null, 'key');
$request = end($peerRequests);
$t->check(
    'settings preview uses the existing pinned pairing and offers an empty string while listing all eight keys',
    $status === 200 && count($diff) === 8 && ($diff[$firstLabel]['selectable'] ?? false)
    && ($diff[$firstLabel]['source'] ?? null) === '' && ($diff['FOG_TIME_FORMAT']['status'] ?? '') === 'Not on source'
    && $request[0] === RSP_URL . '/api/v1/imagetransfer/settings'
    && $request[1][CURLOPT_PINNEDPUBLICKEY] === 'sha256//' . RSP_PIN_A && $request[1][CURLOPT_TIMEOUT] === 10
);
list($status, $appliedSettings) = $apply([$firstLabel], $preview);
$t->check(
    'settings apply writes only the selected empty label and preserves the pairing',
    $status === 200 && ($appliedSettings['results'][$firstLabel] ?? '') === 'Applied'
    && $settingValue($firstLabel) === '' && $settingValue($secondLabel) === 'Local inventory'
    && $settingValue('FOG_SERVER_LABEL') === 'Destination identity'
    && $server() === $pairingBefore
);
$auditChange = rpfRow(
    $pdo,
    "SELECT * FROM `auditChange` JOIN `auditLog` ON `alID` = `acAuditID` WHERE `acSubjectLabel` = '$firstLabel'"
);
$t->check(
    'settings apply records the source, count, key, and committed values in one audit',
    ($auditChange['alText'] ?? '') === 'applied 1 of 1 settings from source one (' . RSP_URL . ')'
    && (int)($auditChange['alSubjectID'] ?? 0) === 1 && ($auditChange['alSubjectType'] ?? '') === 'remoteserver'
    && ($auditChange['acOldValue'] ?? '') === 'Local asset' && ($auditChange['acNewValue'] ?? null) === ''
);
list($status) = $apply([$firstLabel], $preview);
$t->check('settings apply requires a fresh comparison after use', $status === 409);

$settingsWrite->execute([$firstLabel, ' Local legacy label ']);
$peerBody = $document($sourceSettings(' Source legacy label ', 'Peer inventory'));
list(, $preview) = $compare();
list($status) = $apply([$firstLabel], $preview);
$t->check(
    'legacy padded values survive session sanitization and apply the trimmed preview value',
    $status === 200 && $settingValue($firstLabel) === 'Source legacy label'
);

$settingsWrite->execute([$firstLabel, 'Local asset']);
$peerBody = $document($sourceSettings('', 'Peer inventory'));
list(, $preview) = $compare();
$settingsWrite->execute([$firstLabel, 'Concurrent local edit']);
list($status, $conflict) = $apply([$firstLabel, $secondLabel], $preview);
$t->check(
    'a changed local baseline refuses all selected writes',
    $status === 409 && ($conflict['results'][$firstLabel] ?? '') === 'Local value changed since comparison.'
    && $settingValue($firstLabel) === 'Concurrent local edit' && $settingValue($secondLabel) === 'Local inventory'
);
list(, $preview) = $compare();
$peerBody = $document($sourceSettings('New source value', 'Peer inventory'));
list($status, $conflict) = $apply([$firstLabel, $secondLabel], $preview);
$t->check(
    'a changed source baseline refuses all selected writes',
    $status === 409 && ($conflict['results'][$firstLabel] ?? '') === 'Source value changed since comparison.'
    && $settingValue($firstLabel) === 'Concurrent local edit' && $settingValue($secondLabel) === 'Local inventory'
);
list(, $preview) = $compare();
$peerBody = $document($sourceSettings("invalid\ntext", 'Peer inventory'));
list($status, $conflict) = $apply([$firstLabel, $secondLabel], $preview);
$t->check(
    'a source value that became invalid after the comparison is a moved value and refuses all selected writes',
    $status === 409 && ($conflict['results'][$firstLabel] ?? '') === 'Source value changed since comparison.'
    && $settingValue($firstLabel) === 'Concurrent local edit' && $settingValue($secondLabel) === 'Local inventory'
);
$peerBody = $document($sourceSettings('Type probe', 'Peer inventory'));
list(, $preview) = $compare();
$typeChanged = $sourceSettings('Type probe', 'Peer inventory');
$typeChanged[0]['type'] = 'enum';
$peerBody = $document($typeChanged);
list($status, $conflict) = $apply([$firstLabel, $secondLabel], $preview);
$t->check(
    'a source row that changed only its type refuses all selected writes',
    $status === 409 && !empty($conflict['results'][$firstLabel])
    && $settingValue($firstLabel) === 'Concurrent local edit' && $settingValue($secondLabel) === 'Local inventory'
);
$peerBody = $document($sourceSettings("invalid\ntext", 'Peer inventory'));
list(, $preview) = $compare();
$diff = array_column((array)($preview['rows'] ?? []), null, 'key');
list($status, $partial) = $apply([$secondLabel], $preview);
$t->check(
    'an invalid single source value is reported and not selectable while a valid difference is applied',
    ($diff[$firstLabel]['status'] ?? '') === 'Unsupported: source value is invalid here.'
    && empty($diff[$firstLabel]['selectable']) && !empty($diff[$secondLabel]['selectable'])
    && $status === 200 && ($partial['results'][$secondLabel] ?? '') === 'Applied'
    && $settingValue($firstLabel) === 'Concurrent local edit' && $settingValue($secondLabel) === 'Peer inventory'
);
$pdo->exec(
    "CREATE TRIGGER `rsp_refuse_one_setting` BEFORE UPDATE ON `globalSettings` FOR EACH ROW "
    . "BEGIN IF OLD.settingKey = '$firstLabel' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
);
$peerBody = $document($sourceSettings('Proposed value', 'New inventory label'));
list(, $preview) = $compare();
$auditBeforeFailure = $count('auditChange');
list($status, $partial) = $apply([$firstLabel, $secondLabel], $preview);
$pdo->exec('DROP TRIGGER `rsp_refuse_one_setting`');
$t->check(
    'one failed setting save preserves the other selected change and the source audit',
    $status === 200 && ($partial['results'][$firstLabel] ?? '') === 'Failed to save and audit the setting.'
    && ($partial['results'][$secondLabel] ?? '') === 'Applied'
    && $settingValue($firstLabel) === 'Concurrent local edit' && $settingValue($secondLabel) === 'New inventory label'
    && $count('auditChange') === $auditBeforeFailure + 1
    && rpfRow($pdo, 'SELECT `alOutcome`, `alText` FROM `auditLog` ORDER BY `alID` DESC LIMIT 1')
        === ['alOutcome' => 'partial', 'alText' => 'applied 1 of 2 settings from source one (' . RSP_URL . ')']
);
$auditCount = $count('auditChange');
foreach ([[502, 0, 0, 'unreachable'], [504, 0, CURLE_OPERATION_TIMEDOUT, 'timeout'],
    [502, 0, \FOG\Service\RemotePull::CURLE_PIN, 'pin conflict'], [409, 404, 0, 'older source'],
    [502, 200, 0, 'duplicate keys']] as [$expected, $remoteStatus, $errno, $scenario]) {
    $peerBody = $document($sourceSettings('Proposed value', 'Peer inventory'));
    $peerStatus = 200;
    $peerErrno = 0;
    list(, $preview) = $compare();
    $peerErrno = $errno;
    $peerStatus = $remoteStatus;
    if ($remoteStatus === 200) {
        $entries = $sourceSettings('Proposed value', 'Peer inventory');
        $entries[] = $entries[0];
        $peerBody = $document($entries);
    }
    list($status) = $apply([$firstLabel], $preview);
    $t->check(
        'settings apply makes no changes for ' . $scenario,
        $status === $expected && $settingValue($firstLabel) === 'Concurrent local edit'
        && $count('auditChange') === $auditCount
    );
}
unset($_SERVER['REQUEST_METHOD']);
ImagePull::$fetcher = $oldFetcher;

$seen->reset();
list($status, $body) = $call('getRemoteImages', [], ['id' => 1]);
$row = $body['data'][0] ?? [];
$t->check(
    'images: the live list is asked pinned, with the saved token, and a row has the defaults',
    200 === $status && 1 === count($seen->all()) && 'sha256//' . RSP_PIN_A === $seen->all()[0]['pin'] && RPF_API_TOKEN === $seen->all()[0]['bearer']
    && 41 === ($row['id'] ?? 0) && 'win11' === ($row['defaultName'] ?? '') && 'win11' === ($row['defaultPath'] ?? '') && true === ($row['transferable'] ?? null)
);

// ---------------------------------------------------------------------------
// 7. Pick.
// ---------------------------------------------------------------------------
$pick = ['id' => 1, 'remoteid' => 41, 'name' => 'win11', 'path' => 'win11', 'auto' => 1];
$setPerms(['remoteserver.*']);
$actAs(2);
$imagesBefore = $count('images');
list($status) = $call('pickPost', $pick);
$t->check(
    'pick without image.create is refused and creates nothing',
    403 === $status && $imagesBefore === $count('images') && 0 === $count('remoteImages')
);
$setPerms(['remoteserver.*', 'image.create']);
// A plugin hides the storage group of the server, or its master node (#4165).
$manager = FogTestHarness::getStatic('FOGBase', 'HookManager');
$listeners = $manager->data;
$hiding = '';
$manager->register('OBJECT_SCOPE_CHECK', static function ($arguments) use (&$hiding) {
    /** @var string $hiding */
    if ($hiding === $arguments['node'] . ':' . $arguments['id']) {
        $arguments['allowed'] = false;
    }
});
$node = (int)$pdo->query("SELECT ngmID FROM nfsGroupMembers WHERE ngmMemberName = 'master1'")->fetchColumn();
$servers = $count('remoteServers');
$add = ['name' => 'hidden', 'url' => RSP_URL];
foreach (['storagegroup:1', "storagenode:$node"] as $what) {
    $hiding = $what;
    $missing = $call('addserverPost', $add + ['groupid' => 99]);
    $got = $call('addserverPost', $add + ['groupid' => 1]);
    $t->check("add: hidden $what: the answer of a missing group: " . json_encode($got), 409 === $got[0] && $got === $missing && $servers === $count('remoteServers'));
    $pdo->exec('UPDATE remoteServers SET rsStorageGroupID = 2 WHERE rsID = 1');
    $missing = $call('editserverPost', ['id' => 1, 'groupid' => 99]);
    $got = $call('editserverPost', ['id' => 1, 'groupid' => 1]);
    $t->check("edit: a change to a hidden $what: the answer of a missing group: " . json_encode($got), 409 === $got[0] && $got === $missing && 2 === (int)$server()['rsStorageGroupID']);
    $pdo->exec('UPDATE remoteServers SET rsStorageGroupID = 1 WHERE rsID = 1');
    foreach (['no group' => [], 'the same group' => ['groupid' => 1], 'an empty group' => ['groupid' => '']] as $name => $sent) {
        list($status) = $call('editserverPost', $sent + ['id' => 1, 'name' => "with $name"]);
        $t->check("edit: hidden $what: a new name saves with $name, got $status", 202 === $status && "with $name" === $server()['rsName'] && 1 === (int)$server()['rsStorageGroupID']);
    }
    $seen->reset();
    $got = $call('pickPost', $pick);
    $t->check("pick: hidden $what: refused before the source is asked: " . json_encode($got), 409 === $got[0]
        && false !== strpos(json_encode($got[1]), 'is not on this machine') && [] === $seen->all() && 0 === $count('images') && 0 === $count('remoteImages'));
    ob_start();
    (new RspPage())->index();
    $t->check("the form does not offer a hidden $what", false === strpos((string)ob_get_clean(), '<option value="1"'));
    // The list and the images of the source (#4174).
    list(, $body) = $call('getRemoteServerList');
    $listed = array_column($body['data'], null, 'id')[1];
    $isGroup = 'storagegroup:1' === $what;
    $t->check("list: hidden $what: only a hidden group reads as none: " . json_encode([$listed['groupID'], $listed['group']]), $isGroup
        ? 0 === $listed['groupID'] && '' === $listed['group']
        : 1 === $listed['groupID'] && '' !== $listed['group']);
    mkdir($root . '/win11');
    $pdo->exec('UPDATE remoteServers SET rsStorageGroupID = NULL WHERE rsID = 1');
    $missing = $call('getRemoteImages', [], ['id' => 1]);
    $pdo->exec('UPDATE remoteServers SET rsStorageGroupID = 1 WHERE rsID = 1');
    $got = $call('getRemoteImages', [], ['id' => 1]);
    rmdir($root . '/win11');
    $t->check("images: hidden $what: the rows of a server with no group: " . json_encode($got), 200 === $got[0] && $got === $missing);
    // A stored message can name the folder of the master node.
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec("INSERT INTO `remoteImages` (`riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`, `riState`, `riMessage`) VALUES (1, 41, 901, 'failed', 'No space on /hidden')");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    foreach ([$what => 'Ask an administrator for the reason.', '' => 'No space on /hidden'] as $hiding => $message) {
        list(, $body) = $call('getRemoteImages', [], ['id' => 1]);
        $link = $body['data'][0]['link'] ?? [];
        $t->check("images: hidden '$hiding': the state, and the message '$message': " . json_encode($link), 'failed' === ($link['state'] ?? '') && $message === ($link['message'] ?? null));
    }
    $pdo->exec('DELETE FROM `remoteImages`');
}
$manager->data = $listeners;
list(, $body) = $call('getRemoteServerList');
$listed = array_column($body['data'], null, 'id')[1];
$t->check('list: a group that the user can see is there', 1 === $listed['groupID'] && '' !== $listed['group']);
ob_start();
(new RspPage())->index();
$t->check('the form offers a group that the user can see', false !== strpos((string)ob_get_clean(), '<option value="1"'));
list($status) = $call('pickPost', ['path' => 'a/b'] + $pick);
$t->check('pick: a path with a / is refused', 409 === $status && 0 === $count('images'));
foreach (['dev', 'postdownloadscripts', 'postinitscripts', '.fog-pull', '.chunks', '..', ''] as $reserved) {
    list($status) = $call('pickPost', ['path' => $reserved] + $pick);
    $t->check("pick: the path '$reserved' is refused", in_array($status, [409, 400], true) && 0 === $count('images'));
}
mkdir($root . '/taken', 0755, true);
list($status) = $call('pickPost', ['path' => 'taken'] + $pick);
$t->check('pick: a folder that exists on the storage node is refused', 409 === $status && 0 === $count('images'));
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES (900, 'other', 'usedpath', 1, 1, 1)");
list($status) = $call('pickPost', ['path' => 'usedpath'] + $pick);
$t->check('pick: another image\'s path is refused', 409 === $status && 1 === $count('images'));
$pdo->exec("UPDATE `images` SET `imagePath` = 'usedpath/' WHERE `imageID` = 900");
list($status) = $call('pickPost', ['path' => 'usedpath'] + $pick);
$t->check('pick: another image\'s folder is refused in any spelling', 409 === $status && 1 === $count('images'));
// The files of an image in Recently Deleted, on the storage group that the
// pull writes to (#3781). They are there, so the text about a folder that
// exists on the node must not come first.
mkdir($root . '/binned', 0755, true);
foreach (['binned', '/Binned/', 'binned/inner'] as $path) {
    binImage($pdo, 950, 'Old', $path);
    list($status, $body) = $call('pickPost', ['path' => 'binned'] + $pick);
    $t->check(
        "pick: $path of an image in Recently Deleted is 409, with no name for a user who cannot view images: " . json_encode($body),
        409 === $status && 1 === $count('images') && 0 === $count('remoteImages')
            && 0 === strpos((string)($body['error'] ?? ''), 'An image in Recently Deleted still has its files in the folder binned. ')
    );
    $pdo->exec('DELETE FROM `deletedObjects` WHERE `doObjectID` = 950');
}
rmdir($root . '/binned');
list($status, $body) = $call('pickPost', ['name' => 'other'] + $pick);
$t->check('pick: a name that exists is 409 and the answer names it', 409 === $status && false !== strpos((string)($body['error'] ?? ''), 'other') && 1 === $count('images'));
// images.imageName is varchar(40): a longer name is refused, naming the limit.
list($status, $body) = $call('pickPost', ['name' => str_repeat('n', 45)] + $pick);
$t->check(
    'pick: a name over 40 characters is 409 and the answer names the limit',
    409 === $status && false !== strpos((string)($body['error'] ?? ''), '40') && 1 === $count('images') && 0 === $count('remoteImages')
);
list($status, $body) = $call('pickPost', ['name' => str_repeat('n', 40)] + $pick);
$t->check('pick: a 40 character name passes the name check', 202 === $status);
$pdo->exec('DELETE FROM remoteImages');
$pdo->exec("DELETE FROM images WHERE imageName = '" . str_repeat('n', 40) . "'");
// The proposed name is cut to 40 characters, and a clash suffix fits inside 40.
$world->name = str_repeat('x', 45);
list($status, $body) = $call('getRemoteImages', [], ['id' => 1]);
$proposed = (string)($body['data'][0]['defaultName'] ?? '');
$t->check('images: a 45 character source name is proposed as its first 40 characters', 200 === $status && str_repeat('x', 40) === $proposed);
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES (901, '" . str_repeat('x', 40) . "', 'xpath', 1, 1, 1)");
list($status, $body) = $call('getRemoteImages', [], ['id' => 1]);
$proposed = (string)($body['data'][0]['defaultName'] ?? '');
$t->check(
    'images: a clash suffix fits inside 40 characters',
    200 === $status && 40 === strlen($proposed) && str_repeat('x', 36) . ' (2)' === $proposed
);
$pdo->exec('DELETE FROM images WHERE imageID = 901');
$world->name = 'win11';
$imageDef['osID'] = 'No Such OS';
list($status, $body) = $call('pickPost', $pick);
$t->check(
    'pick: an operating system this server lacks is 409 naming it, nothing created',
    409 === $status && false !== strpos((string)($body['error'] ?? ''), 'No Such OS') && 1 === $count('images') && 0 === $count('remoteImages')
);
$imageDef['osID'] = 'Windows';
foreach (['imageTypeID' => 'No Such Type', 'imagePartitionTypeID' => 'No Such Partition'] as $key => $missing) {
    $was = $imageDef[$key];
    $imageDef[$key] = $missing;
    list($status, $body) = $call('pickPost', $pick);
    $t->check("pick: a missing $key is 409 naming it", 409 === $status && false !== strpos((string)($body['error'] ?? ''), $missing) && 1 === $count('images'));
    $imageDef[$key] = $was;
}
$imageDef['osID'] = 'Windows';
list($status) = $call('pickPost', ['remoteid' => 99] + $pick);
$t->check('pick: an image the source does not list is refused', 404 === $status && 1 === $count('images'));
$world->grantStatus = 409;
list($status) = $call('pickPost', $pick);
$t->check('pick: a source that refuses the grant creates nothing', 409 === $status && 1 === $count('images'));
$world->grantStatus = 201;
// #3577: a WIM image. A row this server cannot use creates nothing.
$partcloneDef = $imageDef;
$wimDef = ['engine' => 'wim', 'wimCompress' => 'fast', 'wimIndex' => '6', 'wimAppliedBytes' => '20000000000'] + $imageDef;
$wimPick = ['name' => 'wimpick', 'path' => 'wimpick'] + $pick;
$badWim = 'The source sent WIM settings that this server cannot use.';
foreach ([
    'an unknown engine' => [['engine' => 'dism'] + $wimDef, 'The source sent an imaging engine that this server does not know.'],
    'an index of 0' => [['wimIndex' => '0'] + $wimDef, $badWim],
    'no index' => [array_diff_key($wimDef, ['wimIndex' => 0]), $badWim],
    'a bad applied size' => [['wimAppliedBytes' => '-1'] + $wimDef, $badWim],
    'an unknown compression' => [['wimCompress' => 'recovery'] + $wimDef, $badWim],
] as $label => list($def, $text)) {
    $imageDef = $def;
    list($status, $body) = $call('pickPost', $wimPick);
    $t->check(
        "pick, WIM with $label: 409 with the text, no image and no link ($status " . json_encode($body['error'] ?? null) . ')',
        409 === $status && $text === ($body['error'] ?? null) && 1 === $count('images') && 0 === $count('remoteImages')
    );
}
$imageDef = $wimDef;
list($status, $body) = $call('pickPost', $wimPick);
$img = rpfRow($pdo, 'SELECT * FROM images WHERE imageID = ' . (int)($body['imageid'] ?? 0));
$t->check(
    "pick, WIM: the image has the source's engine, compression, index and applied size ($status " . json_encode($img) . ')',
    202 === $status && 'wim' === $img['imageEngine'] && 'fast' === $img['imageWimCompress'] && 6 === (int)$img['imageWimIndex']
    && '20000000000' === (string)$img['imageWimAppliedBytes'] && 0 === (int)$img['imageEnabled'] && 0 === (int)$img['imageAllowRemotePull']
);
$pdo->exec('DELETE FROM remoteImages');
$pdo->exec("DELETE FROM images WHERE imageName = 'wimpick'");
// The recovery partition option (#3578) and the Fast Startup option (#3790)
// are copied each on its own: the first for a WIM image only, the second for
// both engines (#4014). A source without an option sends no key.
$deployOptions = ['wimRecovery' => 'imageWimRecovery', 'wimFastStartupOff' => 'imageWimFastStartupOff'];
foreach ($deployOptions as $field => $column) {
    foreach ([
        'a WIM image with the option on' => [[$field => '1'] + $wimDef, 1],
        'a WIM image with the option on, sent as true' => [[$field => true] + $wimDef, 1],
        'a WIM image with the option off' => [[$field => '0'] + $wimDef, 0],
        'a WIM image from a source without the option' => [$wimDef, 0],
        'a Partclone image with the option on' => [[$field => '1'] + $partcloneDef, (int)('wimFastStartupOff' === $field)],
        'a Partclone image with the option off' => [[$field => '0'] + $partcloneDef, 0],
        'a Partclone image from a source without the option' => [$partcloneDef, 0],
    ] as $label => list($def, $stored)) {
        $imageDef = $def;
        list($status, $body) = $call('pickPost', $wimPick);
        $img = rpfRow($pdo, 'SELECT * FROM images WHERE imageID = ' . (int)($body['imageid'] ?? 0));
        $got = array_map('strval', array_intersect_key((array)$img, array_flip($deployOptions)));
        $want = [$column => (string)$stored] + array_fill_keys($deployOptions, '0');
        ksort($got);
        ksort($want);
        $t->check(
            "pick, $label: $column is $stored, and the other option is 0 ($status " . json_encode($got) . ')',
            202 === $status && $want === $got
        );
        $pdo->exec('DELETE FROM remoteImages');
        $pdo->exec("DELETE FROM images WHERE imageName = 'wimpick'");
    }
}
// The boot entry cleanup (#3989) is copied for a Partclone image.
foreach ([
    'only dead entries' => [['cleanBootEntries' => 1] + $partcloneDef, 1],
    'also other systems, sent as text' => [['cleanBootEntries' => '2'] + $partcloneDef, 2],
    'off' => [['cleanBootEntries' => 0] + $partcloneDef, 0],
    'a source without the option' => [$partcloneDef, 0],
    'a value that this server does not know' => [['cleanBootEntries' => 3] + $partcloneDef, 0],
    'a value that is not a number' => [['cleanBootEntries' => '2abc'] + $partcloneDef, 0],
    'a list' => [['cleanBootEntries' => [1]] + $partcloneDef, 0],
    'a WIM image' => [['cleanBootEntries' => 2] + $wimDef, 0],
] as $label => list($def, $stored)) {
    $imageDef = $def;
    list($status, $body) = $call('pickPost', $wimPick);
    $img = rpfRow($pdo, 'SELECT * FROM images WHERE imageID = ' . (int)($body['imageid'] ?? 0));
    $t->check(
        "pick, boot entry cleanup, $label: $stored ($status " . json_encode($img['imageCleanBootEntries'] ?? null) . ')',
        202 === $status && (string)$stored === (string)($img['imageCleanBootEntries'] ?? '')
    );
    $pdo->exec('DELETE FROM remoteImages');
    $pdo->exec("DELETE FROM images WHERE imageName = 'wimpick'");
}
$imageDef = $partcloneDef;
// #3050: the grant's image row carries the architecture (by name), sector
// size, size and capture time.
$pdo->exec("INSERT IGNORE INTO `architectures` (`archName`) VALUES ('arm64')");
$armID = (int)$pdo->query("SELECT `archID` FROM `architectures` WHERE `archName` = 'arm64'")->fetchColumn();
$imageDef += ['archID' => 'arm64', 'sectorsize' => '4096', 'size' => '1:2:3', 'createdTime' => '2026-03-04 05:06:07'];

$seen->reset();
// The database gives up on every try: the page says so in plain words (#3490).
$pdo->exec(
    'CREATE TRIGGER rsp_refuse_image BEFORE INSERT ON images FOR EACH ROW '
    . "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'rsp driver text'"
);
list($status, $body) = $call('pickPost', $pick);
$t->check(
    'pick: a database that refuses is 500 with a plain text (' . json_encode($body) . ')',
    500 === $status && 'Add image failed!' === ($body['error'] ?? '') && 1 === $count('images')
);
$pdo->exec('DROP TRIGGER rsp_refuse_image');
// A read that fails reaches sendFail() itself: a plain text there too, and the
// database text in the fault log.
@mkdir(FOG_LOG_DIR . '/' . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR, 0700, true);
$pdo->exec('RENAME TABLE remoteServers TO rspAway');
list($status, $body) = $call('getRemoteImages', [], ['id' => 1]);
$pdo->exec('RENAME TABLE rspAway TO remoteServers');
$faults = '';
foreach (glob(FOG_LOG_DIR . '/' . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR . '/faults-*.log') ?: [] as $file) {
    $faults .= (string)file_get_contents($file);
}
$t->check(
    "a failed read shows no database text, got $status " . json_encode($body),
    500 === $status && '' !== (string)($body['error'] ?? '') && false === strpos((string)$body['error'], 'remoteServers')
);
$t->check('... and the fault log holds it', false !== strpos($faults, 'remoteServers'));
list($status, $body) = $call('pickPost', $pick);
$imageID = (int)($body['imageid'] ?? 0);
$pickedImageID = $imageID;
$img = rpfRow($pdo, "SELECT * FROM images WHERE imageID = $imageID");
$link = rpfRow($pdo, 'SELECT * FROM remoteImages');
$t->check('pick: it answers 202 with the new image id', 202 === $status && $imageID > 900 - 1 && '' !== (string)($img['imageName'] ?? ''));
$t->check(
    'pick: the image is disabled, does not allow a remote pull, and takes the source definition',
    'win11' === $img['imageName'] && 'win11' === $img['imagePath'] && 0 === (int)$img['imageEnabled'] && 0 === (int)$img['imageAllowRemotePull']
    && 'the source description' === $img['imageDesc'] && 2 === (int)$img['imageOSID']
);
$t->check(
    'pick: the architecture is resolved by name, and the sector size, size and capture time are copied (' . json_encode($img) . ')',
    $armID === (int)$img['imageArchID'] && 4096 === (int)$img['imageSectorSize'] && '1:2:3' === $img['imageSize']
    && '2026-03-04 05:06:07' === $img['imageDateTime']
);
$t->check(
    'pick: a definition with no engine is a Partclone image, and no WIM value is set',
    'partclone' === $img['imageEngine'] && 1 === (int)$img['imageWimIndex'] && 0 === (int)$img['imageWimAppliedBytes']
);
$transferURLs = array_values(preg_grep('#/api/v1/imagetransfer(/\d+)?(\?|$)#', array_column($seen->all(), 'url')));
$t->check(
    'the list and the grant name the engines this server can pull (#3577): ' . json_encode(array_values(array_unique($transferURLs))),
    [
        RSP_URL . '/api/v1/imagetransfer/41?engines=partclone,wim',
        RSP_URL . '/api/v1/imagetransfer?engines=partclone,wim',
    ] === array_values(array_unique((function (array $urls) {
        sort($urls);
        return $urls;
    })($transferURLs)))
);
$t->check(
    'pick: the link is requested and auto, keeps the source enabled flag, and is new',
    $imageID === (int)$link['riLocalImageID'] && 41 === (int)$link['riRemoteImageID'] && 'win11' === $link['riRemoteName']
    && 1 === (int)$link['riAuto'] && 1 === (int)$link['riPullRequested'] && 1 === (int)$link['riWasEnabled'] && 'new' === $link['riState']
    && null === $link['riLastSuccess']
);
$t->check('pick: no local generation is recorded, so files in the folder stop the first pull (#3647)', null === $link['riLocalGeneration']);
$assoc = rpfRow($pdo, "SELECT * FROM imageGroupAssoc WHERE igaImageID = $imageID");
$t->check('pick: the image replicates like any image (imageReplicate keeps its default, 1)', 1 === (int)$img['imageReplicate']);
$t->check('pick: the storage group is associated and primary', 1 === (int)($assoc['igaStorageGroupID'] ?? 0) && 1 === (int)($assoc['igaPrimary'] ?? 0));
$t->check(
    'pick: the grant request is pinned to the confirmed pin',
    in_array('sha256//' . RSP_PIN_A, array_column($seen->all(), 'pin'), true) && [] === array_diff(array_column($seen->all(), 'pin'), ['sha256//' . RSP_PIN_A])
);
list($status) = $call('pickPost', $pick);
$t->check('pick: the same image twice is refused', 409 === $status && 1 === $count('remoteImages'));

// ---------------------------------------------------------------------------
// 8. The lock (decision 7): the page's save path, and an API PUT.
// ---------------------------------------------------------------------------
$actAs(1);
$post = [
    'image' => 'win11', 'description' => 'd', 'os' => '2', 'path' => 'win11', 'imagetype' => '1', 'imagepartitiontype' => '1',
    'compression' => '6', 'imagemanage' => '0', 'isEnabled' => '1',
];
list($status, $error) = $savePage($post);
$enabled = (int)$pdo->query("SELECT imageEnabled FROM images WHERE imageID = $imageID")->fetchColumn();
$t->check(
    'lock: the image page refuses to enable a linked image that never pulled, and the row stays disabled',
    $status >= 400 && 0 === $enabled && false !== strpos($error, 'stays disabled until its first pull finishes')
);
$check = (new Image($imageID))->set('isEnabled', 1);
$refused = false;
try {
    $check->save();
} catch (\InvalidArgumentException $e) {
    $refused = 400 === $e->getCode();
}
$t->check('lock: Image::save refuses it too, with code 400', $refused);

// The API PUT, through the real router, against its own scratch database.
$api = wsafeSetup();
$apiPdo = wsafePdo($api);
$apiPdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$apiPdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'Everything', 'all')");
$apiPdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageEnabled`) "
    . "VALUES (5, 'pulled', 'pulled', 1, 1, 1, 0), (6, 'plain', 'plain', 1, 1, 1, 0)"
);
$apiPdo->exec(
    "INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`) VALUES (1, 's', 'https://src.example.test/fog')"
);
$apiPdo->exec(
    "INSERT INTO `remoteImages` (`riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`, `riState`) VALUES (1, 41, 5, 'new')"
);
$put = function (int $id, array $body) use ($api) {
    return wsafeRequest(__FILE__, $api, 'PUT', '/fog/api/v1/image/' . $id, json_encode($body));
};
$r = $put(5, ['isEnabled' => 1]);
$t->check(
    'lock: an API PUT of isEnabled = 1 on a linked image that never pulled is refused (400), the row stays disabled',
    400 === $r['status'] && 0 === (int)$apiPdo->query('SELECT imageEnabled FROM images WHERE imageID = 5')->fetchColumn()
);
$r = $put(6, ['isEnabled' => 1]);
$t->check(
    'lock control: the same PUT on an unlinked image succeeds',
    200 === $r['status'] && 1 === (int)$apiPdo->query('SELECT imageEnabled FROM images WHERE imageID = 6')->fetchColumn()
);
$apiPdo->exec("UPDATE remoteImages SET riLastSuccess = NOW(), riState = 'moving'");
$r = $put(5, ['isEnabled' => 1]);
$t->check('lock: an API PUT is refused while the link is moving, even after a first pull', 400 === $r['status']);
$apiPdo->exec("UPDATE remoteImages SET riState = 'idle'");
$r = $put(5, ['isEnabled' => 1]);
$t->check('lock: an API PUT is allowed once the link is idle after a pull', 200 === $r['status']);

// ---------------------------------------------------------------------------
// 9. Link actions, edit of the address, delete.
// ---------------------------------------------------------------------------
$linkID = (int)$link['riID'];
list($status) = $call('setautoPost', ['link' => $linkID, 'auto' => 0]);
$t->check('setauto: clears the auto flag', 202 === $status && 0 === (int)rpfRow($pdo, "SELECT riAuto FROM remoteImages WHERE riID = $linkID")['riAuto']);
$pdo->exec("UPDATE remoteImages SET riPullRequested = 0 WHERE riID = $linkID");
list($status) = $call('pullnowPost', ['link' => $linkID]);
$t->check('pullnow: asks for a pull at the next pass', 202 === $status && 1 === (int)rpfRow($pdo, "SELECT riPullRequested FROM remoteImages WHERE riID = $linkID")['riPullRequested']);
$t->check(
    'setauto and pullnow do not record a local generation: only accept does (#3647)',
    null === rpfRow($pdo, "SELECT riLocalGeneration FROM remoteImages WHERE riID = $linkID")['riLocalGeneration']
);
$pdo->exec("UPDATE remoteImages SET riState = 'conflict', riPullRequested = 0 WHERE riID = $linkID");
list($status) = $call('pullnowPost', ['link' => $linkID]);
$t->check('pullnow: a conflict is not pulled until the source copy is accepted', 409 === $status && 0 === (int)rpfRow($pdo, "SELECT riPullRequested FROM remoteImages WHERE riID = $linkID")['riPullRequested']);
$pdo->exec("UPDATE remoteImages SET riLastSuccess = NULL WHERE riID = $linkID");
list($status) = $call('acceptPost', ['link' => $linkID]);
$l = rpfRow($pdo, "SELECT * FROM remoteImages WHERE riID = $linkID");
$t->check('accept: before the first pull no verified file list is needed', 202 === $status && 'idle' === $l['riState'] && 1 === (int)$l['riPullRequested']);
$t->check(
    'accept: before the first pull it records generation 0, not NULL, so the pull may replace the files (#3647)',
    '0' === (string)$l['riLocalGeneration'] && \FOG\Service\RemotePull::mayReplace($l)
);
$pdo->exec("UPDATE remoteImages SET riState = 'conflict', riPullRequested = 0, riLastSuccess = '2026-01-01 00:00:00' WHERE riID = $linkID");
list($status) = $call('acceptPost', ['link' => $linkID]);
$t->check('accept: a local copy with no verified file list is refused', 409 === $status);
$gen1 = ['A.img' => str_repeat('a1', 40)];
$pdo->exec("UPDATE images SET imageGeneration = 3 WHERE imageID = $imageID");
(new \FOG\Managers\ImageManifestFileManager())->replace($imageID, 3, ['A.img' => ['size' => 80, 'sha256' => hash('sha256', $gen1['A.img'])]]);
list($status) = $call('acceptPost', ['link' => $linkID]);
$l = rpfRow($pdo, "SELECT * FROM remoteImages WHERE riID = $linkID");
$t->check(
    'accept: the link records the local copy as it is, is idle, and asks for a pull',
    202 === $status && 3 === (int)$l['riLocalGeneration'] && 64 === strlen($l['riManifestSha256']) && 'idle' === $l['riState'] && 1 === (int)$l['riPullRequested']
);
// A new address is refused while an image is linked: its source id means
// nothing on another server. Nothing changes, and the key is not even read.
$prevResolver = \FOG\Service\RemotePull::$resolver;
\FOG\Service\RemotePull::$resolver = function ($host) {
    return in_array($host, ['src.example.test', 'other.example.test'], true) ? ['198.51.100.7'] : [];
};
RspPage::$pin = RSP_PIN_B;
$before = $server();
list($status, $body) = $call('editserverPost', ['id' => 1, 'url' => 'https://other.example.test/fog']);
$t->check(
    'edit: a new address is refused (409) while an image is linked, and the answer says to unlink',
    409 === $status && false !== strpos((string)($body['error'] ?? ''), 'Unlink') && $before === $server()
);
list($status) = $call('editserverPost', ['id' => 1, 'name' => 'renamed', 'enabled' => 1]);
$t->check('edit: a new name is still allowed while an image is linked', 202 === $status && 'renamed' === $server()['rsName']);
// A server whose host no longer resolves and whose group is gone can still be
// renamed and disabled: only a changed address or group is checked.
$keepGroup = (int)$server()['rsStorageGroupID'];
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$pdo->exec('UPDATE remoteServers SET rsStorageGroupID = 999 WHERE rsID = 1');
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
\FOG\Service\RemotePull::$resolver = function ($host) {
    return [];
};
list($status) = $call('editserverPost', ['id' => 1, 'name' => 'renamed twice', 'enabled' => 0]);
$t->check(
    'edit: a server with an unresolvable host and a deleted group can still be renamed and disabled',
    202 === $status && 'renamed twice' === $server()['rsName'] && 0 === (int)$server()['rsEnabled']
);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$pdo->exec("UPDATE remoteServers SET rsStorageGroupID = $keepGroup, rsEnabled = 1, rsName = 'renamed' WHERE rsID = 1");
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
\FOG\Service\RemotePull::$resolver = $prevResolver;
list($status) = $call('unlinkPost', ['link' => $linkID]);
$t->check('unlink: the link goes and the image stays', 202 === $status && 0 === $count('remoteImages') && 1 === (int)$pdo->query("SELECT COUNT(*) FROM images WHERE imageID = $imageID")->fetchColumn());
list($status) = $savePage($post);
$t->check('lock: once unlinked the image page enables the image', 1 === (int)$pdo->query("SELECT imageEnabled FROM images WHERE imageID = $imageID")->fetchColumn());

// A new address drops the pin and the token and keeps the new key as pending.
RspPage::$pin = RSP_PIN_B;
list($status) = $call('editserverPost', ['id' => 1, 'url' => 'https://other.example.test/fog']);
$t->check('edit: an address nobody resolves is refused and nothing changes', 400 === $status && RSP_PIN_A === $server()['rsPin']);
\FOG\Service\RemotePull::$resolver = function ($host) {
    return in_array($host, ['src.example.test', 'other.example.test'], true) ? ['198.51.100.7'] : [];
};
list($status) = $call('editserverPost', ['id' => 1, 'url' => 'https://other.example.test/fog']);
$s = $server();
$t->check(
    'edit: a new address drops the confirmed pin and the token, and keeps the new key as the pending pin',
    202 === $status && '' === $s['rsPin'] && $noCipher($s) && RSP_PIN_B === $s['rsPendingPin'] && 'https://other.example.test/fog' === $s['rsURL']
);

// Delete: needs the confirmation, and the images stay.
$pdo->exec("INSERT INTO `remoteImages` (`riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`) VALUES (1, 7, $imageID)");
list($status) = $call('deleteserverPost', ['id' => 1]);
$t->check('delete: without the confirmation nothing is deleted', 400 === $status && 1 === $count('remoteServers'));
// A server delete that fails rolls the link deletes back.
$pdo->exec(
    "CREATE TRIGGER rsp_refuse_delete BEFORE DELETE ON remoteServers FOR EACH ROW "
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
);
list($status) = $call('deleteserverPost', ['id' => 1, 'confirmdel' => 1]);
$pdo->exec('DROP TRIGGER rsp_refuse_delete');
$t->check(
    'delete: a server destroy that fails leaves the links in place',
    202 !== $status && 1 === $count('remoteServers') && 1 === $count('remoteImages')
);
// A link delete that fails rolls the server and the other links back too.
$pdo->exec("INSERT INTO `remoteImages` (`riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`) VALUES (1, 8, 900)");
$pdo->exec(
    "CREATE TRIGGER rsp_refuse_link_delete BEFORE DELETE ON remoteImages FOR EACH ROW "
    . "BEGIN IF OLD.riRemoteImageID = 8 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
);
list($status) = $call('deleteserverPost', ['id' => 1, 'confirmdel' => 1]);
$pdo->exec('DROP TRIGGER rsp_refuse_link_delete');
$t->check(
    'delete: a link destroy that fails leaves the server and both links in place',
    202 !== $status && 1 === $count('remoteServers') && 2 === $count('remoteImages')
);
$pdo->exec('DELETE FROM `remoteImages` WHERE `riRemoteImageID` = 8');
list($status, $body) = $call('deleteserverPost', ['id' => 1, 'confirmdel' => 1]);
$t->check(
    'delete: the server and its links go, the image stays',
    202 === $status && 0 === $count('remoteServers') && 0 === $count('remoteImages')
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM images WHERE imageID = $imageID")->fetchColumn()
);

// ---------------------------------------------------------------------------
// "Pull all images that this server offers" (#3089): who may turn it on, and
// what a new token, pin, group and address do to it. User 1 holds '*', users 2
// and 3 hold what $may() gives them.
// ---------------------------------------------------------------------------
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (3, 'limited two', 'x')");
$may = static function (array $two, array $three = []): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => $two, 3 => $three]);
};
$picker = ['remoteserver.*', 'image.create'];
$listeners = $manager->data;
$hidden = '';
$manager->register('OBJECT_SCOPE_CHECK', static function ($arguments) use (&$hidden) {
    /** @var string $hidden */
    if ($hidden === $arguments['node'] . ':' . $arguments['id']) {
        $arguments['allowed'] = false;
    }
});
/** Server 60, ready to pull, with the option as given and two handled images. */
$ready = static function (int $on, int $user) use ($pdo, $may, $picker, $actAs, $world, &$hidden): void {
    $hidden = '';
    $world->onRequest = null;
    $pdo->exec('DELETE FROM remoteServers');
    $pdo->exec('DELETE FROM remoteImages');
    $pdo->exec('DELETE FROM remoteImageOffers');
    $pdo->prepare(
        'INSERT INTO remoteServers (rsID, rsName, rsURL, rsPin, rsPendingPin, rsTokenCipher, rsStorageGroupID, rsPullAll, rsPullAllUser, rsPullAllError) '
        . "VALUES (60, 'all', ?, ?, ?, ?, 1, ?, ?, ?)"
    )->execute([RSP_URL, RSP_PIN_A, RSP_PIN_B, RemoteSecret::encrypt(RPF_API_TOKEN), $on, $user, $on ? 'the refusal' : '']);
    $pdo->exec("INSERT INTO remoteImageOffers VALUES (60, 50, ''), (60, 41, 'the stored reason')");
    $may($picker);
    $actAs(2);
};
$option = static function () use ($server): array {
    return [(int)$server(60)['rsPullAll'], (int)$server(60)['rsPullAllUser']];
};
$offered = static function () use ($pdo): array {
    return $pdo->query('SELECT rioRemoteImageID, rioReason FROM remoteImageOffers ORDER BY rioRemoteImageID')->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$bothKept = [41 => 'the stored reason', 50 => ''];
// Why the user of the option may add no image. The pass writes it.
$refusal = static function () use ($server): string {
    return (string)$server(60)['rsPullAllError'];
};

// Turning it on and off.
$ready(0, 0);
$pdo->exec('INSERT INTO remoteImages (riRemoteServerID, riRemoteImageID, riLocalImageID) VALUES (60, 41, 901), (60, 45, 902)');
list($status) = $call('editserverPost', ['id' => 60, 'pullall' => 1]);
$t->check(
    'pull all: a user with image.create turns it on, and each linked image counts as handled: ' . json_encode($offered()),
    202 === $status && [1, 2] === $option() && [41 => '', 45 => '', 50 => ''] === $offered()
);
$ready(0, 0);
$before = $server(60);
$may(['remoteserver.*']);
list($status) = $call('editserverPost', ['id' => 60, 'name' => 'new name', 'pullall' => 1]);
$t->check('pull all: without image.create it is refused with 403 and nothing is stored', 403 === $status && $before === $server(60) && $bothKept === $offered());
$may($picker);
$node = (int)$pdo->query("SELECT ngmID FROM nfsGroupMembers WHERE ngmMemberName = 'master1'")->fetchColumn();
foreach (['storagegroup:1', "storagenode:$node"] as $what) {
    $hidden = $what;
    list($status, $body) = $call('editserverPost', ['id' => 60, 'name' => 'new name', 'pullall' => 1]);
    list($pickStatus, $pickBody) = $call('pickPost', ['id' => 60] + $pick);
    $t->check(
        "pull all: with a hidden $what it is refused as a pick is, and nothing is stored: " . json_encode($body),
        409 === $status && 409 === $pickStatus && $body['error'] === $pickBody['error'] && $before === $server(60) && $bothKept === $offered()
    );
}
$ready(1, 2);
$may(['remoteserver.*']);
list($status) = $call('editserverPost', ['id' => 60, 'pullall' => 0]);
$t->check('pull all: turning it off needs only remoteserver.edit, and the reasons go', 202 === $status && [0, 0] === $option()
    && [50 => ''] === $offered() && '' === $refusal());

// A save that changes nothing of it.
foreach (['with' => ['pullall' => 1], 'without' => []] as $how => $sent) {
    $ready(1, 3);
    $may(['remoteserver.*']);
    list($status) = $call('editserverPost', $sent + ['id' => 60, 'name' => 'new name', 'groupid' => 1, 'url' => RSP_URL, 'enabled' => 1]);
    $t->check("pull all: a save $how the option that changes no token, pin or group keeps it and its user", 202 === $status
        && 'new name' === $server(60)['rsName'] && [1, 3] === $option() && $bothKept === $offered() && 'the refusal' === $refusal());
}

// A new token, pin or group: the user who saves it takes the option over, or
// the option goes off. The save itself works.
$pdo->exec("INSERT IGNORE INTO `nfsGroups` (`ngID`, `ngName`) VALUES (3, 'g3')");
$member->execute(['master3', 3, $root, $root, '10.254.254.1']);
$renewals = [
    'token' => ['settokenPost', ['id' => 60, 'token' => RPF_API_TOKEN]],
    'pin' => ['confirmpinPost', ['id' => 60, 'pin' => RSP_PIN_B]],
    'group' => ['editserverPost', ['id' => 60, 'groupid' => 3, 'pullall' => 1]],
];
foreach ($renewals as $what => [$method, $sent]) {
    $ready(1, 3);
    list($status, $body) = $call($method, $sent);
    $t->check(
        "pull all: a new $what from a user who may pick: the option is theirs, and the reasons for the old user go",
        202 === $status && [1, 2] === $option() && [50 => ''] === $offered() && '' === $refusal() && false === strpos((string)$body['msg'], 'off now')
    );
    $ready(1, 3);
    $old = $server(60);
    $may(['remoteserver.*']);
    list($status, $body) = $call($method, $sent);
    $now = $server(60);
    $t->check(
        "pull all: a new $what from a user without image.create: saved, the option is off, and the answer says so: " . json_encode($body),
        202 === $status && [0, 0] === $option() && [50 => ''] === $offered() && '' === $refusal() && false !== strpos((string)$body['msg'], 'off now')
        && [$old['rsTokenCipher'], $old['rsPin'], $old['rsStorageGroupID']] !== [$now['rsTokenCipher'], $now['rsPin'], $now['rsStorageGroupID']]
    );
    if ('group' !== $what) {
        $ready(1, 3);
        $hidden = 'storagegroup:1';
        list($status) = $call($method, $sent);
        $t->check("pull all: a new $what from a user who cannot see the group turns it off", 202 === $status && [0, 0] === $option());
    }
    $ready(0, 0);
    $may(['remoteserver.*']);
    list($status, $body) = $call($method, ['pullall' => 0] + $sent);
    $t->check("pull all: a new $what leaves an option that is off", 202 === $status && [0, 0] === $option() && $bothKept === $offered()
        && false === strpos((string)$body['msg'], 'off now'));
}
$ready(1, 3);
$pdo->exec("UPDATE remoteServers SET rsPendingPin = rsPin WHERE rsID = 60");
$may(['remoteserver.*']);
list($status) = $call('confirmpinPost', ['id' => 60, 'pin' => RSP_PIN_A]);
$t->check('pull all: the same pin again is no new pin', 202 === $status && [1, 3] === $option() && 'the refusal' === $refusal());

// A contact that works clears the error of the source only.
$ready(1, 2);
RspPage::$pin = RSP_PIN_A;
$pdo->exec("UPDATE remoteServers SET rsLastError = 'http_403' WHERE rsID = 60");
list($status) = $call('testServer', [], ['id' => 60]);
$t->check('pull all: Test clears the error of the source and keeps the refusal', 200 === $status
    && '' === $server(60)['rsLastError'] && 'the refusal' === $refusal());
list(, $body) = $call('getRemoteServerList');
$t->check('the server list has the refusal', 'the refusal' === ($body['data'][0]['pullAllError'] ?? null));

// A new address.
$ready(1, 2);
RspPage::$pin = RSP_PIN_B;
list($status, $body) = $call('editserverPost', ['id' => 60, 'url' => 'https://other.example.test/fog', 'pullall' => 1]);
$t->check(
    'pull all: a new address turns it off, also when the save asks for it, and the handled images go: ' . json_encode($body),
    202 === $status && [0, 0] === $option() && [] === $offered() && '' === $refusal() && false !== strpos((string)$body['msg'], 'off now')
);

// While the source answers.
$ready(0, 0);
$may(['remoteserver.*'], $picker);
$world->onRequest = static function () use ($pdo, $world): void {
    $world->onRequest = null;
    $pdo->exec('UPDATE remoteServers SET rsPullAll = 1, rsPullAllUser = 3 WHERE rsID = 60');
};
list($status) = $call('settokenPost', ['id' => 60, 'token' => RPF_API_TOKEN]);
$t->check('pull all: turned on while a token save of a user without image.create waits: it ends off', 202 === $status && [0, 0] === $option());
foreach (['rsURL' => 'https://other.example.test/fog', 'rsPin' => RSP_PIN_B] as $column => $value) {
    $ready(1, 3);
    $cipher = $server(60)['rsTokenCipher'];
    $world->onRequest = static function () use ($pdo, $world, $column, $value): void {
        $world->onRequest = null;
        $pdo->exec("UPDATE remoteServers SET $column = '$value' WHERE rsID = 60");
    };
    list($status) = $call('settokenPost', ['id' => 60, 'token' => RPF_API_TOKEN]);
    $t->check("token: $column changed while the source answered: 409, and nothing is saved", 409 === $status
        && $cipher === $server(60)['rsTokenCipher'] && [1, 3] === $option());
}

// Who reads a reason.
$ready(1, 2);
$reason = static function () use ($call): ?string {
    return $call('getRemoteImages', [], ['id' => 60])[1]['data'][0]['reason'] ?? null;
};
$ask = 'Ask an administrator for the reason.';
$t->check('reasons: the user of the option reads the reason', 'the stored reason' === $reason());
$hidden = 'storagegroup:1';
$t->check('reasons: not when that user cannot see the storage group', $ask === $reason());
$hidden = '';
$may($picker, $picker);
$actAs(3);
$t->check('reasons: another user does not', $ask === $reason());
$actAs(1);
$t->check('reasons: an unrestricted user does', 'the stored reason' === $reason());
$pdo->exec('UPDATE remoteServers SET rsPullAll = 0');
$t->check('reasons: none shows while the option is off', null === $reason());
$pdo->exec('UPDATE remoteServers SET rsPullAll = 1');
$pdo->exec("UPDATE remoteImageOffers SET rioReason = '' WHERE rioRemoteImageID = 41");
$t->check('reasons: none shows for an image that was handled', null === $reason());
list(, $body) = $call('getRemoteServerList');
$t->check('the server list says whether the option is on', 1 === ($body['data'][0]['pullAll'] ?? null));

// A manual pick of an image that was unlinked, and two picks at the same time.
$ready(1, 2);
$pdo->exec("UPDATE remoteImageOffers SET rioReason = '' WHERE rioRemoteImageID = 41");
$images = $count('images');
$picked = ['id' => 60, 'name' => 'picked again', 'path' => 'picked-again'] + $pick;
list($status, $body) = $call('pickPost', $picked);
$t->check('pick: an image that was unlinked can be picked again: ' . json_encode($body), 202 === $status && $images + 1 === $count('images') && 1 === $count('remoteImages'));
// The page shows this link when the source refuses the next list (#4405).
$shown = array_column((array)($call('getRemoteImages', [], ['id' => 60])[1]['data'] ?? []), null, 'id');
$t->check('pick: the answer has the link as the list shows it: ' . json_encode($body['link'] ?? null),
    isset($body['link']) && $body['link'] === ($shown[41]['link'] ?? null));
$t->check('images: a linked image has the name and path of the pull form too, for after an unlink',
    '' !== ($shown[41]['defaultName'] ?? '') && '' !== ($shown[41]['defaultPath'] ?? ''));
$t->check('images: an image that the source lists is not marked as gone', !isset($shown[41]['gone']));
$pdo->exec('UPDATE remoteImages SET riRemoteImageID = 4141');
$shown = array_column((array)($call('getRemoteImages', [], ['id' => 60])[1]['data'] ?? []), null, 'id');
$t->check('images: a linked image that the source does not list is', true === ($shown[4141]['gone'] ?? null));
$pdo->exec("DELETE FROM images WHERE imageName = 'picked again'");
$ready(1, 2);
list($status) = $call('pickPost', $picked);
$t->check('pick: it empties the reason of the image', 202 === $status && [41 => '', 50 => ''] === $offered());
$pdo->exec("DELETE FROM images WHERE imageName = 'picked again'");
$ready(1, 2);
$world->onRequest = static function (string $kind) use ($pdo, $world): void {
    if ('grant' === $kind) {
        $world->onRequest = null;
        // The other request used the same name, as the pull pass does.
        $pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID) VALUES (990, 'picked again', 'picked-again', 1, 1, 1)");
        $pdo->exec('INSERT INTO remoteImages (riRemoteServerID, riRemoteImageID, riLocalImageID) VALUES (60, 41, 990)');
    }
};
list($status, $body) = $call('pickPost', $picked);
$t->check(
    'pick: an image that got a link while the source answered is refused, and no second image is made: ' . json_encode($body),
    409 === $status && 'This image is picked already.' === $body['error'] && $images + 1 === $count('images') && 1 === $count('remoteImages')
);
$pdo->exec('DELETE FROM images WHERE imageID = 990');
// The server changes while the source answers the pick. The first case changes
// nothing that the pick used.
$changes = [
    'rsName' => 'renamed', 'rsURL' => 'https://other.example.test/fog', 'rsPin' => RSP_PIN_B, 'rsTokenCipher' => 'other', 'rsStorageGroupID' => 3
];
foreach ($changes as $column => $value) {
    $ready(1, 2);
    $world->onRequest = static function (string $kind) use ($pdo, $world, $column, $value): void {
        if ('grant' === $kind) {
            $world->onRequest = null;
            $pdo->prepare("UPDATE remoteServers SET $column = ? WHERE rsID = 60")->execute([$value]);
        }
    };
    list($status, $body) = $call('pickPost', $picked);
    if ('rsName' === $column) {
        $t->check('pick: a new name of the server while the source answered: the image is added', 202 === $status && 1 === $count('remoteImages'));
        $pdo->exec("DELETE FROM images WHERE imageName = 'picked again'");
        continue;
    }
    $t->check(
        "pick: $column changed while the source answered: 409, load the list again, and nothing is stored: " . json_encode($body),
        409 === $status && false !== strpos((string)$body['error'], 'Load the list again') && $images === $count('images')
        && 0 === $count('remoteImages') && $bothKept === $offered()
    );
}
// A name that the database cannot store is refused before the source gives a
// grant. The name on the source can have it: the link stores another character.
$emoji = "\u{1F4BB}";
$ready(1, 2);
$seen->reset();
list($status, $body) = $call('pickPost', ['name' => 'picked ' . $emoji] + $picked);
$t->check('pick: a name with an emoji is refused with the next step: ' . json_encode($body), 409 === $status
    && false !== strpos((string)$body['error'], 'Use another name') && $images === $count('images') && ['GET'] === array_column($seen->all(), 'method'));
$world->name = 'win11 ' . $emoji . str_repeat('x', 300);
$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
list($status) = $call('pickPost', $picked);
$pdo->exec("SET SESSION sql_mode = ''");
$t->check('pick: a source name with an emoji and 307 characters can be picked under another name', 202 === $status
    && "win11 \u{FFFD}" . str_repeat('x', 248) === $pdo->query('SELECT riRemoteName FROM remoteImages')->fetchColumn());
$pdo->exec("DELETE FROM images WHERE imageName = 'picked again'");
$world->name = 'win11';
$ready(1, 2);
foreach ([0,-1, 2147483648] as $id) {
    $world->remoteID = $id;
    $t->check("images: a source image with the ID $id is not listed", [] === $call('getRemoteImages', [], ['id' => 60])[1]['data']);
}
$world->remoteID = 41;
$pdo->exec('DELETE FROM remoteServers');
$pdo->exec('DELETE FROM remoteImages');
$pdo->exec('DELETE FROM remoteImageOffers');
$pdo->exec("DELETE FROM nfsGroupMembers WHERE ngmMemberName = 'master3'");
$pdo->exec('DELETE FROM nfsGroups WHERE ngID = 3');
$world->onRequest = null;
$manager->data = $listeners;
$setPerms([]);

// ---------------------------------------------------------------------------
// Slice 3c (ADR 0055 D10): Pull group. The source's documents are this
// server's own real export, narrowed by ?group= (the source side), of a group
// "lab" with pc1 and pc2, a host pc9 outside it, and a group "lab2" that pc1
// is in too. The rows are then removed and pulled back through the page.
// ---------------------------------------------------------------------------
$actAs(1);
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (71, 'lab'), (72, 'lab2')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (81, 'pc1'), (82, 'pc2'), (89, 'pc9')");
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES "
    . "(81, 'aa:bb:cc:00:00:01', 1), (82, 'aa:bb:cc:00:00:02', 1), (89, 'aa:bb:cc:00:00:09', 1)"
);
$pdo->exec("INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (81, 71), (82, 71), (81, 72)");
$exported = [];
$unfiltered = [];
foreach (['group', 'host'] as $cls) {
    $truncatedDoc = false;
    $exportPage = \FOG\Router\Route::importExportPage($cls, 'export');
    $exported[$cls] = \FOG\Base\FOGPage::exportGroupJson($exportPage, $cls, 71, $truncatedDoc);
    // What a source from before slice 3c answers: ?group= is ignored.
    $unfiltered[$cls] = \FOG\Base\FOGPage::exportGroupJson($exportPage, $cls, 0, $truncatedDoc);
}
$names = function (string $doc): array {
    $out = array_map(function ($r) {
        return (string)$r['name'];
    }, (array)(json_decode($doc, true)['rows'] ?? []));
    sort($out);
    return $out;
};
$t->check('source: the group export narrowed to lab is lab alone', ['lab'] === $names($exported['group']));
$t->check('source: the host export narrowed to lab is its hosts, not pc9', ['pc1', 'pc2'] === $names($exported['host']));
// The same export through the route, as GET /{class}/export?group=lab. The
// route reads the group's id on the PDODB link, which is unbuffered: a read
// that leaves its cursor open fails the export's next query with 2014. The
// test's link is buffered, so it is set unbuffered here, as PDODB opens it.
$routeLink = FogTestHarness::getStatic('FOGBase', 'DB')->link();
$routeLink->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
$t->check(
    'route export: the link under test is unbuffered, as PDODB opens it',
    false === (bool)$routeLink->getAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY)
);
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
// Route::queryParam() reads filter_input() (null under the CLI), then the query string.
$_SERVER['QUERY_STRING'] = 'group=lab';
$routeExport = [];
foreach (['group', 'host'] as $cls) {
    try {
        \FOG\Router\Route::classExport($cls);
        $routeExport[$cls] = [null, ''];
    } catch (\RuntimeException $e) {
        $routeExport[$cls] = [$e->getCode(), $e->getMessage()];
    }
}
FogTestHarness::setStatic('Route', '_rethrowDepth', 0);
unset($_SERVER['QUERY_STRING']);
$routeLink->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
$t->check(
    'route export: ?group=lab on the group export answers 200 with lab alone',
    200 === $routeExport['group'][0] && ['lab'] === $names($routeExport['group'][1])
);
$t->check(
    'route export: ?group=lab on the host export answers 200 with pc1 and pc2',
    200 === $routeExport['host'][0] && ['pc1', 'pc2'] === $names($routeExport['host'][1])
);
$pdo->exec('DELETE FROM `groupMembers`');
$pdo->exec('DELETE FROM `hostMAC` WHERE `hmHostID` IN (81, 82, 89)');
$pdo->exec('DELETE FROM `hosts` WHERE `hostID` IN (81, 82, 89)');
$pdo->exec('DELETE FROM `groups` WHERE `groupID` = 71');
$world->exports = $exported;
// lab2 exists on this server too: a pulled host must not join it.
$labGroups = function (string $name = 'lab') use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM `groups` WHERE groupName = ?');
    $st->execute([$name]);
    return (int)$st->fetchColumn();
};
$inGroup = function (string $group) use ($pdo): array {
    $st = $pdo->prepare(
        'SELECT h.hostName FROM hosts h JOIN groupMembers m ON m.gmHostID = h.hostID '
        . 'JOIN `groups` g ON g.groupID = m.gmGroupID WHERE g.groupName = ? ORDER BY h.hostName'
    );
    $st->execute([$group]);
    return $st->fetchAll(\PDO::FETCH_COLUMN);
};
$pdo->exec(
    "INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`, `rsPin`, `rsTokenCipher`, `rsStorageGroupID`) VALUES "
    . "(9, 'src9', '" . RSP_URL . "', '" . RSP_PIN_A . "', " . $pdo->quote(RemoteSecret::encrypt(RPF_API_TOKEN)) . ', 1)'
);
$actAs(2);
$setPerms(['remoteserver.*']);
list($status, $body) = $call('getRemoteGroups', [], ['id' => 9]);
$t->check('groups: the list names the source groups', 200 === $status && [['name' => 'lab']] === ($body['data'] ?? null));
// A token that the source does not know any more: no permission helps (#4405).
$pdo->exec('UPDATE `remoteServers` SET `rsTokenCipher` = ' . $pdo->quote(RemoteSecret::encrypt('old-token')) . ' WHERE `rsID` = 9');
$savedRefused = 'The source server refused the token (HTTP 401). The token is revoked, expired or disabled, or its user is disabled. Check both on the source, or save a new token on this server\'s card.';
foreach (['getRemoteImages', 'getRemoteGroups'] as $method) {
    list($status, $body) = $call($method, [], ['id' => 9]);
    $text = (string)($body['error'] ?? '');
    $t->check("$method: a source that answers 401: $text", 409 === $status && $savedRefused === $text);
}
$pdo->exec('UPDATE `remoteServers` SET `rsTokenCipher` = ' . $pdo->quote(RemoteSecret::encrypt(RPF_API_TOKEN)) . ' WHERE `rsID` = 9');
$world->exportDenied = ['group'];
$text = (string)($call('getRemoteGroups', [], ['id' => 9])[1]['error'] ?? '');
$world->exportDenied = [];
$t->check("getRemoteGroups: a 403 names the permission: $text", false !== strpos($text, '(HTTP 403)') && false !== strpos($text, 'the token and its user need group.view'));
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$t->check(
    'pull group without group.create and host.create is refused and imports nothing',
    403 === $status && 0 === $count('hosts') && 0 === $labGroups()
);
$setPerms(['remoteserver.*', 'group.create', 'host.create']);
$seen->reset();
list($status, $body) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$members = $inGroup('lab');
$t->check('pull group imports the group and its hosts, as members: ' . json_encode([$status, $body, $members]), 202 === $status && ['pc1', 'pc2'] === $members && 2 === $count('hosts'));
$t->check(
    'pull group marks the new group and hosts as imported without changing the import result',
    'imported' === $pdo->query("SELECT `groupExportOrigin` FROM `groups` WHERE `groupName` = 'lab'")->fetchColumn()
    && ['imported', 'imported'] === $pdo->query('SELECT `hostExportOrigin` FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_COLUMN)
);
$t->check(
    'pull group does not warn that the hosts it imported are unknown',
    false === strpos((string)($body['msg'] ?? ''), 'Skipped unknown hosts')
);
// #3165: each import's answer starts with its counts, so the message says
// which counts are the groups' and which are the hosts'.
$t->check(
    'pull group labels the counts of each import: ' . json_encode($body['msg'] ?? ''),
    1 === preg_match('/^Groups: (All items imported successfully\n)?Imported: 1\./', (string)($body['msg'] ?? ''))
        && 1 === preg_match('/\nHosts: (All items imported successfully\n)?Imported: 2\./', (string)($body['msg'] ?? ''))
);
$urls = array_column($seen->all(), 'url');
$t->check('a pulled host joins the pulled group only, not a local group of another source group', [] === $inGroup('lab2'));
$t->check(
    'pull group asks the source for the narrowed exports, with the token',
    in_array(RSP_URL . '/api/v1/group/export?group=lab', $urls, true)
    && in_array(RSP_URL . '/api/v1/host/export?group=lab', $urls, true)
    && [RPF_API_TOKEN] === array_values(array_unique(array_column($seen->all(), 'bearer')))
);
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$t->check(
    'pull group again skips the names that exist and adds nothing',
    202 === $status && 2 === $count('hosts') && 1 === $labGroups()
);
// A re-pull is add-only, even if a source changes the same host's
// configuration or its primary MAC, or sends a different name for its MAC.
$pdo->exec("UPDATE hosts SET hostDesc = 'receiver description' WHERE hostName = 'pc1'");
$pdo->exec("UPDATE `groups` SET groupDesc = 'receiver group' WHERE groupName = 'lab'");
$pdo->exec(
    "INSERT INTO groupMembers (gmHostID, gmGroupID) "
    . "SELECT h.hostID, g.groupID FROM hosts h, `groups` g WHERE h.hostName = 'pc1' AND g.groupName = 'lab2'"
);
$receiver = function () use ($pdo): array {
    $out = [];
    foreach ([
        'hosts' => 'hostID', 'groups' => 'groupID',
        'hostMAC' => 'hmID', 'groupMembers' => 'gmID'
    ] as $table => $id) {
        $out[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY `$id`")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $out;
};
$before = $receiver();
$source = json_decode($exported['host'], true);
foreach ($source['rows'] as $i => $item) {
    if ('pc1' === $item['name']) {
        $source['rows'][$i]['description'] = 'source description';
        $source['rows'][$i]['primac'] = '02:00:00:00:89:01';
    }
    if ('pc2' === $item['name']) {
        $source['rows'][$i]['name'] = 'pc2-source-name';
    }
}
$world->exports['host'] = (string)json_encode($source);
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$t->check(
    'pull group preserves local host and group settings, MAC ownership and memberships on conflicts',
    202 === $status && $before === $receiver() && ['pc1'] === $inGroup('lab2')
);
$world->exports = $exported;

$cut = json_decode($exported['host'], true);
$cut['truncated'] = true;
$world->exports['host'] = (string)json_encode($cut);
$pdo->exec('DELETE FROM `groupMembers`');
$pdo->exec('DELETE FROM `hostMAC`');
$pdo->exec('DELETE FROM `hosts`');
$pdo->exec("DELETE FROM `groups` WHERE groupName = 'lab'");
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$t->check(
    'a host export the source cut short imports nothing, the group neither',
    502 === $status && 0 === $count('hosts') && 0 === $labGroups()
);
// A timeout or source-side authorization failure after the group response
// also leaves the destination untouched.
$world->exports = $exported;
$before = $receiver();
$world->hostExportTimesOut = true;
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$t->check('host export timeout commits nothing after the group response', 502 === $status && $before === $receiver());
$world->hostExportTimesOut = false;
$world->exportDenied = ['host'];
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$t->check('host export denied at source commits nothing after the group response', 409 === $status && $before === $receiver());
$world->exportDenied = [];

// A source that ignores ?group= answers every row: only the group and its
// hosts are imported.
$world->exports = $unfiltered;
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$t->check(
    'a source that ignores the filter still gives only the group and its hosts',
    202 === $status && ['pc1', 'pc2'] === $inGroup('lab') && 2 === $count('hosts') && 1 === $labGroups('lab2')
);
$pdo->exec('DELETE FROM `groupMembers`');
$pdo->exec('DELETE FROM `hostMAC`');
$pdo->exec('DELETE FROM `hosts`');
$pdo->exec("DELETE FROM `groups` WHERE groupName = 'lab'");
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'nosuch']);
$t->check('a group the source does not have imports nothing', 404 === $status && 0 === $count('hosts'));

// A new group must get members from host rows that were imported. A name
// match in the group export must not enroll an existing, different host.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostDesc`, `hostExportOrigin`) VALUES (81, 'pc1', 'receiver host', 'local')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (81, '02:00:00:00:89:02', 1)");
$pdo->exec("INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (81, 72)");
$world->exports = $exported;
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$t->check(
    'pull group only associates newly imported hosts, preserving the existing host membership',
    202 === $status && ['pc2'] === $inGroup('lab') && ['pc1'] === $inGroup('lab2')
);
$t->check('a pull conflict does not change the existing host origin',
    'local' === $pdo->query('SELECT `hostExportOrigin` FROM `hosts` WHERE `hostID` = 81')->fetchColumn());
$pdo->exec('DELETE FROM `groupMembers`');
$pdo->exec('DELETE FROM `hostMAC`');
$pdo->exec('DELETE FROM `hosts`');
$pdo->exec("DELETE FROM `groups` WHERE groupName = 'lab'");

// #2867: a site-limited user with two sites. The source names no site, so
// without a destination the import cannot choose one and refuses. With one
// of the user's sites chosen, the group and every host land in it, and the
// hosts join the group. A site that is not the user's is refused.
$pdo->exec(
    "INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES "
    . "(5, 'rsone', '', NULL), (6, 'rstwo', '', NULL), (7, 'rsother', '', NULL)"
);
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (5, 2), (6, 2)');
\FOG\Auth\SiteScope::forgetCaches();
$world->exports = $exported;
list($status, $body) = $call('getRemoteGroups', [], ['id' => 9]);
$t->check(
    'groups: the list offers the user\'s own sites as the destination: ' . json_encode($body['sites'] ?? null),
    200 === $status && [['id' => 5, 'name' => 'rsone'], ['id' => 6, 'name' => 'rstwo']] === ($body['sites'] ?? null)
);
$siteOf = function (string $table, string $siteCol, string $idCol, array $ids) use ($pdo): array {
    $st = $pdo->query(
        "SELECT DISTINCT `$siteCol` FROM `$table` WHERE `$idCol` IN (" . implode(',', array_map('intval', $ids)) . ')'
    );
    return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
};
$hostIDs = function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT hostID FROM hosts')->fetchAll(\PDO::FETCH_COLUMN));
};
$groupID = function () use ($pdo): int {
    return (int)$pdo->query("SELECT groupID FROM `groups` WHERE groupName = 'lab'")->fetchColumn();
};
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab']);
$t->check(
    'pull group by a user with two sites and no destination is refused and imports nothing',
    403 === $status && 0 === $count('hosts') && 0 === $labGroups()
);
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab', 'site' => 7]);
$t->check(
    'pull group into a site that is not the user\'s is refused and imports nothing',
    403 === $status && 0 === $count('hosts') && 0 === $labGroups()
);
list($status) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab', 'site' => 999]);
$t->check(
    'pull group into a site id that does not exist answers the same 403 and imports nothing',
    403 === $status && 0 === $count('hosts') && 0 === $labGroups()
);

// #4508: the site step of the group row fails, so no group is stored. The
// hosts would come in with no group, and the answer would be a success.
$pdo->exec(
    'CREATE TRIGGER `fog_test_refuse_group_site` BEFORE INSERT ON `siteGroupMembers` FOR EACH ROW '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
);
list($status, $body) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab', 'site' => 6]);
$t->check(
    'pull group, the group row fails: the answer is a failure with the reason: ' . json_encode([$status, $body]),
    400 === $status && 'Pull Group Fail' === ($body['title'] ?? '')
    && false !== strpos((string)($body['error'] ?? ''), 'The row could not be saved')
);
$t->check('pull group, the group row fails: no group and no host is stored', 0 === $count('hosts') && 0 === $labGroups());
$emptyLab = function () use ($pdo) {
    foreach (['siteHostMembers', 'siteGroupMembers', 'groupMembers', 'hostMAC', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("DELETE FROM `groups` WHERE groupName = 'lab'");
};
$emptyLab();
// A group that is here already is not stored either, and the hosts join it.
$pdo->exec("INSERT INTO `groups` (`groupName`) VALUES ('lab')");
$actAs(1);
list($status, $body) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab', 'site' => 6]);
$actAs(2);
$t->check(
    'pull group, the group is here already: the hosts join it: ' . json_encode([$status, $body]),
    202 === $status && ['pc1', 'pc2'] === $inGroup('lab') && 1 === $labGroups()
);
$pdo->exec('DROP TRIGGER `fog_test_refuse_group_site`');
$emptyLab();
// One host row fails: the group and the other host stay.
$pdo->exec(
    'CREATE TRIGGER `fog_test_refuse_host_site` BEFORE INSERT ON `siteHostMembers` FOR EACH ROW '
    . "BEGIN IF (SELECT `hostName` FROM `hosts` WHERE `hostID` = NEW.`shmHostID`) = 'pc1' "
    . "THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
);
list($status, $body) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab', 'site' => 6]);
$pdo->exec('DROP TRIGGER `fog_test_refuse_host_site`');
$t->check(
    'pull group, one host row fails: the group and the other host are stored: ' . json_encode([$status, $body]),
    202 === $status && ['pc2'] === $inGroup('lab') && 1 === $count('hosts')
    && false !== strpos((string)($body['msg'] ?? ''), 'Failed: 1.')
);
$emptyLab();

list($status, $body) = $call('pullgroupPost', ['id' => 9, 'group' => 'lab', 'site' => 6]);
$t->check(
    'pull group into a chosen site: the hosts join the group: ' . json_encode([$status, $body]),
    202 === $status && ['pc1', 'pc2'] === $inGroup('lab')
);
$t->check(
    'pull group into a chosen site: the group and every host are in that site',
    [6] === $siteOf('siteGroupMembers', 'sgmSiteID', 'sgmGroupID', [$groupID()])
    && [6] === $siteOf('siteHostMembers', 'shmSiteID', 'shmHostID', $hostIDs())
    && 2 === count($hostIDs())
);
foreach (['siteHostMembers', 'siteGroupMembers', 'siteUserMembers', 'groupMembers', 'hostMAC', 'hosts'] as $table) {
    $pdo->exec("DELETE FROM `$table`");
}
$pdo->exec("DELETE FROM `groups` WHERE groupName = 'lab'");
$pdo->exec('DELETE FROM `sites` WHERE `siteID` IN (5, 6, 7)');
\FOG\Auth\SiteScope::forgetCaches();
$pdo->exec("DELETE FROM `groups` WHERE groupName = 'lab2'");

// Test: each check is a line with a level. A view holder may run it: it
// writes only the contact status here and only reads on the source.
$levels = function (array $body): array {
    return array_column((array)($body['data'] ?? []), 'level');
};
$texts = function (array $body): string {
    return implode(' | ', array_column((array)($body['data'] ?? []), 'message'));
};
$setPerms(['remoteserver.view']);
RspPage::$pin = RSP_PIN_A;
$snapshot = function () use ($pdo, $server): array {
    $row = $server(9);
    unset($row['rsLastContact'], $row['rsUnreachableSince'], $row['rsLastError']);
    $out = ['row' => $row];
    foreach (['remoteServers', 'remoteImages', 'groups', 'hosts', 'globalSettings'] as $table) {
        $out[$table] = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    }
    return $out;
};
$before = $snapshot();
$oldStatus = "UPDATE `remoteServers` SET `rsLastContact` = '2026-02-02 02:02:02',"
    . " `rsUnreachableSince` = '2026-02-02 03:03:03', `rsLastError` = 'http_403' WHERE `rsID` = 9";
$pdo->exec($oldStatus);
list($status, $body) = $call('testServer', [], ['id' => 9]);
$row = $server(9);
$t->check(
    'test: a source that accepts the token clears an old error and sets the last contact (#3451)',
    '' === (string)$row['rsLastError'] && null === $row['rsUnreachableSince'] && '2026-02-02 02:02:02' < (string)$row['rsLastContact']
);
$t->check(
    'test: a ready server passes every check, ' . $texts($body),
    // Eight lines: #3043 added the master node's Serve images over HTTPS
    // line (ok here: a new node defaults to 1).
    200 === $status && ['ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok'] === $levels($body)
);
$t->check(
    'test: it counts the groups the token sees on the source',
    false !== strpos((string)($body['data'][4]['message'] ?? ''), 'sees 1 group ')
);
// A source with sites answers an empty list, with no error, to a user in
// no site: group.view passes, and the count step warns and names sites.
$savedGroups = $world->exports['group'];
$emptyDoc = json_decode($savedGroups, true);
$emptyDoc['rows'] = [];
$world->exports['group'] = (string)json_encode($emptyDoc);
list($status, $body) = $call('testServer', [], ['id' => 9]);
$world->exports['group'] = $savedGroups;
$countCheck = $body['data'][4] ?? [];
$t->check(
    'test: a token that sees no groups warns, names sites and links to the source users',
    200 === $status && 'ok' === ($levels($body)[2] ?? '') && 'warn' === ($countCheck['level'] ?? '')
    && false !== strpos((string)($countCheck['fix'] ?? ''), 'site')
    && RSP_URL . '/management/index.php?node=user&sub=list' === ($countCheck['link'] ?? '')
);
$t->check('test: it changes nothing else here: the server row and the counts of the tables a pull writes', $before === $snapshot());
// A saved token that this server cannot read any more: the card has Replace token (#4405).
$nine = $server(9)['rsTokenCipher'];
$pdo->exec("UPDATE `remoteServers` SET `rsTokenCipher` = 'unreadable' WHERE `rsID` = 9");
$fixes = array_column((array)($call('testServer', [], ['id' => 9])[1]['data'] ?? []), 'fix', 'message');
$t->check('test: a viewer has no Replace token, so the fix names an administrator: ' . json_encode($fixes['The saved token cannot be read.'] ?? null),
    'Ask an administrator of this server to save a new token on this card.' === ($fixes['The saved token cannot be read.'] ?? ''));
$setPerms(['remoteserver.view', 'remoteserver.edit']);
$fixes = array_column((array)($call('testServer', [], ['id' => 9])[1]['data'] ?? []), 'fix', 'message');
$t->check('test: a token that cannot be read names Replace token: ' . json_encode($fixes['The saved token cannot be read.'] ?? null),
    'Select Replace token on this card, paste the token and click Save token and test.' === ($fixes['The saved token cannot be read.'] ?? ''));
// A card that waits for its pin has no Replace token.
foreach (["`rsPin` = '', `rsPendingPin` = '" . RSP_PIN_A . "'", "`rsPendingPin` = '" . RSP_PIN_B . "'"] as $waits) {
    $pdo->exec("UPDATE `remoteServers` SET $waits WHERE `rsID` = 9");
    $fixes = array_column((array)($call('testServer', [], ['id' => 9])[1]['data'] ?? []), 'fix', 'message');
    $pdo->exec("UPDATE `remoteServers` SET `rsPin` = '" . RSP_PIN_A . "', `rsPendingPin` = '' WHERE `rsID` = 9");
    $t->check("test: ... and with $waits it says to confirm the pin first: " . json_encode($fixes['The saved token cannot be read.'] ?? null),
        'Confirm the pin on this card, then save a token.' === ($fixes['The saved token cannot be read.'] ?? ''));
}
// A token that the source refuses: no check names a permission.
$pdo->exec('UPDATE `remoteServers` SET `rsTokenCipher` = ' . $pdo->quote(RemoteSecret::encrypt('old-token')) . ' WHERE `rsID` = 9');
list($status, $body) = $call('testServer', [], ['id' => 9]);
$steps = array_slice((array)($body['data'] ?? []), 1, 3);
$t->check('test: a refused token is the cause in each check that needs it: ' . json_encode($steps), 200 === $status && [
    ['fail', $savedRefused],
    ['warn', 'The groups could not be checked. The source server refused the token (HTTP 401).'],
    ['warn', 'The hosts could not be checked. The source server refused the token (HTTP 401).']
] === array_map(static function (array $step): array {
    return [$step['level'], $step['message']];
}, $steps));
$t->check('test: ... and Replace token is the fix of each, with no permission', false === strpos((string)json_encode($body), '.view')
    && ['Select Replace token on this card, paste the token and click Save token and test.'] === array_values(array_unique(array_column($steps, 'fix'))));
$setPerms(['remoteserver.view']);
$pdo->exec('UPDATE `remoteServers` SET `rsTokenCipher` = ' . $pdo->quote((string)$nine) . ' WHERE `rsID` = 9');
$world->exportDenied = ['host'];
list($status, $body) = $call('testServer', [], ['id' => 9]);
$t->check(
    'test: a token that cannot read hosts warns and names every action that needs host.view',
    200 === $status && 'warn' === ($levels($body)[3] ?? '') && 'The token cannot read host.view. '
        . 'Pull group, Apply source export, Scheduled Apply and Compare hosts need it.' === ($body['data'][3]['message'] ?? '')
);
$hostCheck = $body['data'][3] ?? [];
$t->check(
    'test: the host.view step is on the source and links to its user list',
    'source' === ($hostCheck['side'] ?? '') && '' !== ($hostCheck['fix'] ?? '')
    && RSP_URL . '/management/index.php?node=user&sub=list' === ($hostCheck['link'] ?? '')
);
$world->exportDenied = ['group'];
list($status, $body) = $call('testServer', [], ['id' => 9]);
$t->check(
    'test: a token that cannot read groups warns and names every action that needs group.view',
    200 === $status && 'warn' === ($levels($body)[2] ?? '') && 'The token cannot read group.view. '
        . 'Show source groups, Pull group, Apply source export, Scheduled Apply and Compare hosts need it.' === ($body['data'][2]['message'] ?? '')
);
$world->exportDenied = [];
RspPage::$pin = RSP_PIN_B;
$seen->reset();
$pdo->exec($oldStatus);
list($status, $body) = $call('testServer', [], ['id' => 9]);
$row = $server(9);
$t->check(
    'test: a source that is not reached keeps the old status',
    'http_403' === (string)$row['rsLastError'] && '2026-02-02 03:03:03' === (string)$row['rsUnreachableSince']
);
$bearers = array_filter(array_column($seen->all(), 'bearer'));
$t->check(
    'test: a changed pin fails, and the token is not sent to that key',
    200 === $status && 'fail' === ($levels($body)[0] ?? '') && [] === $bearers
);
// A source that ignores ?group= answers 200 with every row: that is not
// read as a refusal, and the fix names the older release.
RspPage::$pin = RSP_PIN_A;
$world->ignoreGroupFilter = true;
list($status, $body) = $call('testServer', [], ['id' => 9]);
$world->ignoreGroupFilter = false;
$groupCheck = $body['data'][2] ?? [];
$t->check(
    'test: a source that ignores ?group= is not called a refusal of group.view',
    'warn' === ($groupCheck['level'] ?? '') && false === strpos((string)($groupCheck['message'] ?? ''), 'cannot read')
    && false !== strpos((string)($groupCheck['fix'] ?? ''), 'older FOG release')
);
RspPage::$pin = RSP_PIN_A;
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'SYNCREPLICATORIMAGESENABLED'");
$pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('SYNCREPLICATORIMAGESENABLED', '0')");
\FOG\Base\FOGBase::clearSettingsCache();
list($status, $body) = $call('testServer', [], ['id' => 9]);
$t->check(
    'test: image replication off fails and names the setting',
    'fail' === (array_slice($levels($body), -1)[0] ?? '') && false !== strpos($texts($body), 'SYNCREPLICATORIMAGESENABLED')
);
$replCheck = array_slice((array)($body['data'] ?? []), -1)[0] ?? [];
$t->check(
    'test: the replication step is here and links to FOG Settings',
    'here' === ($replCheck['side'] ?? '') && '?node=about&sub=settings&search=SYNCREPLICATORIMAGESENABLED' === ($replCheck['link'] ?? '')
);
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'SYNCREPLICATORIMAGESENABLED'");
\FOG\Base\FOGBase::clearSettingsCache();
$pdo->exec('DELETE FROM `remoteServers` WHERE `rsID` = 9');

// The page markup: every button follows the repo's colors and sides. The add
// card shows only to a user who may add.
$setPerms(['remoteserver.view', 'remoteserver.create']);
ob_start();
efdRequest('remoteserver', '', []);
$page = new RspPage();
$page->index();
$html = ob_get_clean();
$t->check('the index page renders the add card with a primary Add server on the right', false !== strpos($html, 'id="remoteserver-add" class="btn btn-primary float-end"'));
$t->check('the pull modal has a Cancel on the left and a primary Pull on the right', false !== strpos($html, 'btn btn-outline-secondary float-start') && false !== strpos($html, 'id="remoteserver-pull-commit" class="btn btn-primary float-end"'));
$t->check(
    'the page labels a pulling link that has a message Paused, and hands the JS the link states',
    false !== strpos($html, 'data-state-paused="Paused"')
    && false !== strpos($html, 'linkPulling') && false !== strpos($html, 'linkMoving') && false !== strpos($html, 'linkConflict')
);
// The labels of the three source lists (#4207). An old one that nothing reads is gone.
$labels = [
    'hide-snapins' => 'Hide source snapins', 'unlink' => 'Unlink selected', 'auto-on' => 'Turn on Auto',
    'auto-off' => 'Turn off Auto', 'col-auto' => 'Auto', 'no-answer' => 'The server gave no answer.',
    'snapins-too-many' => 'The source sent too many snapins to list.', 'select-hint' => 'Select one or more rows first'
];
$t->check(
    'the page hands the JS the labels of the source lists',
    [] === array_filter($labels, static function (string $text, string $key) use ($html): bool {
        return false === strpos($html, ' data-' . $key . '="' . $text . '"');
    }, ARRAY_FILTER_USE_BOTH)
);
$t->check(
    'the page has no label of the old row buttons',
    0 === preg_match('/ data-(update|auto|snapin-next|dest-site)="/', $html)
);
$t->check(
    'the warning for a moving image quotes the label of that state',
    1 === preg_match('/ data-confirm-unlink-moving="[^"]*marked &quot;Moving files&quot; are moving now/', $html)
    && false !== strpos($html, ' data-state-' . \FOG\Items\RemoteImage::STATE_MOVING . '="Moving files"')
);
$t->check('a user who may not edit gets no dialog for the ticked rows', false === strpos($html, 'remoteserver-rows-modal'));
$t->check('the index page carries no token or pin', false === strpos($html, RPF_API_TOKEN) && false === strpos($html, RSP_PIN_A));

// An update onto a taken unique name (a race) answers the sentence with a 409,
// never "Duplicate key on table ..." (scorecard gap 19).
$pdo->exec("INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`) VALUES (21, 'dupsrvA', 'https://a.example.test/fog'), (22, 'dupsrvB', 'https://b.example.test/fog')");
$saveRef = new \ReflectionMethod(RemoteServerManagement::class, '_save');
$saveRef->setAccessible(true);
$dupCode = 0;
$dupText = '';
try {
    $saveRef->invoke(null, (new \FOG\Items\RemoteServer(22))->set('name', 'dupsrvA'));
} catch (\Exception $e) {
    $dupCode = (int)$e->getCode();
    $dupText = $e->getMessage();
}
$t->check('a remote server renamed onto a taken name throws a 409', 409 === $dupCode);
$t->check(
    'its text is the sentence, with no table, key or value',
    false !== strpos($dupText, 'already in use') && !preg_match('/Duplicate key|remoteServers|rsName|dupsrvA/', $dupText)
);
$t->check(
    'the refused rename changed nothing',
    'dupsrvB' === $pdo->query('SELECT `rsName` FROM `remoteServers` WHERE `rsID` = 22')->fetchColumn()
);

$pdo->prepare(
    'INSERT INTO remoteServers (rsID, rsName, rsURL, rsPin, rsTokenCipher) VALUES (23, ?, ?, ?, ?)'
)->execute(['apply fixture', RSP_URL, RSP_PIN_A, RemoteSecret::encrypt(RPF_API_TOKEN)]);
$sourceId = str_repeat('b', 32);
$requested = [];
$schedule = ['id' => 23, 'interval' => 15, 'site' => 0, 'hosts' => '0', 'groups' => '1', 'enabled' => '1'];
ImagePull::$fetcher = static function ($url, $options, $receive) use (&$requested, $sourceId) {
    $path = (string)parse_url($url, PHP_URL_PATH);
    $requested[$path] = $options[CURLOPT_PINNEDPUBLICKEY] ?? null;
    $rows = $path === '/fog/api/v2' . V2PeerExport::pathOf('group')
        ? [['id' => 81, 'name' => 'apply fixture group']] : [];
    $receive((string)json_encode([
        'version' => V2PeerExport::VERSION, 'serverId' => $sourceId, 'data' => $rows,
        'page' => ['total' => count($rows), 'returned' => count($rows), 'nextCursor' => null],
    ]), 200);
    return ['status' => 200, 'error' => '', 'errno' => 0, 'headers' => []];
};
$setPerms(['remoteserver.view']);
list($denied) = $call('applyexportPost', ['id' => 23]);
$t->check('apply denies a viewer before contacting the source', 403 === $denied && [] === $requested);
list($denied) = $call('saveapplyschedulePost', $schedule);
$t->check('a viewer cannot create a schedule', 403 === $denied);
$setPerms(['remoteserver.edit', 'group.create']);
list($premature) = $call('saveapplyschedulePost', $schedule);
$t->check('a schedule cannot be enabled before manual Apply', 409 === $premature && [] === $requested);
list($status, $body) = $call('applyexportPost', ['id' => 23]);
$t->check(
    'apply reads all five exports with the confirmed pin and binds the imported group',
    202 === $status && 1 === ($body['created'] ?? null)
    && count($requested) === count(V2PeerExport::KEYS)
    && ['sha256//' . RSP_PIN_A] === array_values(array_unique($requested))
    && 'imported' === $pdo->query("SELECT groupExportOrigin FROM `groups` WHERE groupName = 'apply fixture group'")->fetchColumn()
    && $sourceId === $pdo->query('SELECT rapServerID FROM remoteApplyPeers WHERE rapRemoteID = 23')->fetchColumn()
);
list($badGroups) = $call('saveapplyschedulePost', $schedule + ['groupsids' => '81, nope']);
list($saved) = $call('saveapplyschedulePost', $schedule + ['groupsids' => '81, 81']);
$t->check('the schedule page validates group IDs and accepts a previously applied pairing',
    400 === $badGroups && 202 === $saved
    && 1 === (int)$pdo->query('SELECT rasEnabled FROM remoteApplySchedules WHERE rasRemoteID=23')->fetchColumn());

// ---------------------------------------------------------------------------
// What a new token does to a scheduled Apply that is on (#4405).
// ---------------------------------------------------------------------------
// The run reads the permissions of its user from the database again.
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (90, 'schedule operator')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (90, '*')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (90, 2)');
$actAs(2);
$setPerms(['*']);
$on = $schedule + ['groupsids' => '81'];
/** Runs the schedule now. Returns whether it is still on, its state, and how many requests it made. */
$runNow = static function () use ($pdo, &$requested): array {
    $requested = [];
    $pdo->exec('UPDATE remoteApplySchedules SET rasNext = 0 WHERE rasRemoteID = 23');
    RemoteApplySchedule::runDue();
    /** @var array $requested */
    $row =$pdo->query('SELECT rasEnabled, rasStatus FROM remoteApplySchedules WHERE rasRemoteID = 23')->fetch(\PDO::FETCH_NUM);
    return [(int)$row[0], (string)$row[1], count($requested)];
};
$t->check('the schedule of user 2 is saved', 202 === $call('saveapplyschedulePost', $on)[0]);
$got = $runNow();
$t->check('schedule: it runs with the token it was saved with: ' . json_encode($got), 1 === $got[0] && 'success' === $got[1] && $got[2] > 0);
$stops = 'The scheduled Apply stops. Run Apply once, then save the schedule again.';
list($status, $body) = $call('settokenPost', ['id' => 23, 'token' => 'second-token']);
$t->check('schedule: the answer of a new token says that it stops: ' . json_encode($body),
    202 === $status && false !== strpos((string)($body['msg'] ?? ''), $stops));
$shown = \FOG\Service\RemoteApplySchedule::status(23);
$t->check('schedule: the card shows it as paused before the next run: ' . json_encode($shown),
    [false, 'pairing', 0] === [$shown['enabled'], $shown['status'], $shown['next']]);
$got = $runNow();
$t->check('schedule: after a new token it stops, and the source gets no request: ' . json_encode($got), [0, 'pairing', 0] === $got);
$t->check('schedule: a save alone does not start it again', 409 === $call('saveapplyschedulePost', $on)[0]);
$t->check('schedule: Apply alone does not either', 202 === $call('applyexportPost', ['id' => 23])[0] && 0 === $runNow()[0]);
$t->check('schedule: Apply and then a save do', 202 === $call('saveapplyschedulePost', $on)[0] && [1, 'success'] === array_slice($runNow(), 0, 2));
$t->check('schedule: it is saved as off', 202 === $call('saveapplyschedulePost', ['enabled' => '0'] + $on)[0]);
list($status, $body) = $call('settokenPost', ['id' => 23, 'token' => 'third-token']);
$t->check('schedule: the answer does not speak of one that is off: ' . json_encode($body),
    202 === $status && false === strpos((string)($body['msg'] ?? ''), 'scheduled Apply'));

// A master node here that cannot be used: the page says why its group is not
// in the list (#4571).
$page = function () {
    efdRequest('remoteserver', '', []);
    ob_start();
    (new RspPage())->index();

    return (string)ob_get_clean();
};
$setPerms(['remoteserver.*', 'image.create', 'storagenode.edit']);
$t->check('page: no warning when the master node can be used', false === strpos($page(), 'remoteserver-node-unusable'));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '' WHERE `ngmMemberName` = 'master1'");
$html = $page();
$t->check(
    'page: it names the master node that cannot be used',
    1 === substr_count($html, 'remoteserver-node-unusable') && false !== strpos($html, 'Storage node master1')
);
// The reason names the node, so only a user who can see each master node of
// the group gets it.
$pdo->exec('UPDATE remoteServers SET rsStorageGroupID = 1 WHERE rsID = 23');
$hideID = 0;
$manager->register('OBJECT_SCOPE_CHECK', static function ($arguments) use (&$hideID) {
    /** @var int $hideID */
    if ('storagenode' === $arguments['node'] && $hideID === (int)$arguments['id']) {
        $arguments['allowed'] = false;
    }
});
$reasons = static function () use ($call, $page): array {
    $pick = ['id' => 23, 'remoteid' => 41, 'name' => 'reason', 'path' => 'reason'];

    return [
        false !== strpos($page(), 'Storage node master'),
        false !== strpos((string)json_encode($call('pickPost', $pick)), 'Storage node master'),
        false !== strpos((string)json_encode($call('fixservehttpsPost', ['id' => 23])), 'Storage node master'),
        false !== strpos((string)json_encode($call('addserverPost', ['name' => 'reason', 'url' => RSP_URL, 'groupid' => 1])), 'Storage node master')
    ];
};
$got = $reasons();
$t->check('the page, Pick, the HTTPS fix and Add name the broken node: ' . json_encode($got), [true, true, true, true] === $got);
$hideID = (int)$pdo->query("SELECT ngmID FROM nfsGroupMembers WHERE ngmMemberName = 'master1'")->fetchColumn();
$got = $reasons();
$t->check('none of them names a hidden one: ' . json_encode($got), [false, false, false, false] === $got);
// The first master is elsewhere and can be seen. The broken one here is hidden.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.254.254.98' WHERE `ngmMemberName` = 'master1'");
$member->execute(['master9', 1, $root, '', '10.254.254.1']);
$hideID = (int)$pdo->lastInsertId();
$got = $reasons();
$t->check('nor a hidden second master node: ' . json_encode($got), [false, false, false, false] === $got);
$hideID = 0;
$got = $reasons();
$t->check('a second master node that can be seen is named: ' . json_encode($got), [true, true, true, true] === $got);

$t->finish();
