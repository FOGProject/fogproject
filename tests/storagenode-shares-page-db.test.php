<?php
/**
 * The Shares tab of the storage node page, and who may use its buttons
 * (#3818, ADR 0068).
 *
 * The REAL page and the REAL database. It checks that:
 *  - the tab is there only when the machine reported a share, and another
 *    record of the machine links to the one that holds them;
 *  - a user without nodeshare.switch, with storagenode.* only, or whose scope
 *    lacks the node, gets no button and is refused by the handler;
 *  - the same for a user whose scope lacks another record of the machine, by
 *    key or by address;
 *  - a machine whose records changed since its last report cannot be switched,
 *    and no wish outlives such a change;
 *  - an API token does not reach the page, and no API route has the shares;
 *  - a button for a rev that is not current answers 409 and records nothing;
 *  - a wish is recorded, and written to the audit log with the user, the node,
 *    the share and the value;
 *  - every value that a node sent is escaped, and a node without a report for
 *    10 minutes says so.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: php tests/storagenode-shares-page-db.test.php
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
    echo "SKIP storage node shares page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// rawRequestParam() reads filter_input(), which the CLI answers with null.
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/fake-fog-share.php';

use FOG\Auth\Authorization;
use FOG\Items\APIToken;
use FOG\Items\User;
use FOG\Net\NodeShares;
use FOG\Router\Route;

// A request that has an API token and no session, or that is a GET, ends with
// exit. So each runs in a child, on the parent's database.
$sspChild = (string)getenv('SSP_CHILD');
if ('' !== $sspChild) {
    FogTestHarness::boot('edit-field-sspage-child-db');
    $database = (string)getenv('SSP_DB');
    efdBind(efdConnect($database), $database);
    $post = ['share' => 'docs', 'rev' => FakeFogShare::rev('a'), 'want' => 'on'];
    efdRequest('storagenode', '', $post);
    $_SERVER['REQUEST_METHOD'] = 'token' === $sspChild ? 'POST' : 'GET';
    if ('token' === $sspChild) {
        // Both kinds of token are valid, and their user has full access.
        $token = (string)getenv('SSP_TOKEN');
        // Not echo: the refusal drops what is in the output buffer.
        fwrite(
            STDOUT,
            sprintf(
                'bearer:%d user:%d ',
                null !== APIToken::lookup($token),
                (new User())->set('token', 'token')->load('token')->isValid()
            )
        );
        $_SERVER['HTTP_FOG_USER_TOKEN'] = base64_encode('token');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new User());
    }
    FogTestHarness::markVerdict();
    $page = new \FOG\Pages\StorageNodeManagement();
    $page->{'get' === $sspChild ? 'switchshare' : 'switchsharePost'}();
    echo 'REACHED_THE_END';
    FogTestHarness::verdict(0);
}

$pdo = efdBoot('sspage');

/**
 * The real page. Only the end of a request is replaced, and for the child
 * above nothing at all.
 */
class SspPage extends \FOG\Pages\StorageNodeManagement
{
    use EfdPageStub;
}

$pdo->exec("SET SESSION sql_mode = ''");
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
$t = new FogChecks();

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
foreach ([1, 2, 3] as $id) {
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`)'
        . " VALUES ($id, 'node$id', '" . (1 === $id ? 1 : 0) . "', 1, '/images', '/images', '10.254.254.$id', '1', 'u', 'p')"
    );
}
// Nodes 1 and 2 are one machine: one key.
foreach ([1 => 'a', 2 => 'a', 3 => 'b'] as $id => $digit) {
    $pdo->exec(
        "INSERT INTO `nodeIdentities` (`niNodeID`, `niPublicKey`, `niFingerprint`) VALUES ($id, 'k', '"
        . str_repeat($digit, 64) . "')"
    );
}
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");

/**
 * Signs in user 2 with these permissions, or user 1 with full access.
 */
function sspSignIn(?array $perms): void
{
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => (array)$perms]);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User(null === $perms ? 1 : 2));
    }
}
/**
 * Renders the edit page of a node.
 */
function sspRender(int $id): string
{
    efdRequest('storagenode', '', []);
    $GLOBALS['id'] = $id;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $page = new SspPage();
    ob_start();
    try {
        $page->edit();
    } finally {
        $html = (string)ob_get_clean();
    }
    return $html;
}
/**
 * Posts a button; returns the status.
 */
function sspPost(array $post, int $id = 1): int
{
    efdRequest('storagenode', '', $post);
    $GLOBALS['id'] = $id;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    ob_start();
    try {
        (new SspPage())->switchsharePost();
        return 0;
    } catch (EfdSent $sent) {
        return (int)$sent->status;
    } finally {
        ob_end_clean();
    }
}
$wanted = static function (string $name = 'docs') use ($pdo): ?string {
    $value = $pdo->query("SELECT `nshWanted` FROM `nodeShares` WHERE `nshName` = '$name'")->fetchColumn();
    return false === $value ? null : $value;
};
$store = static function (array $more = []): void {
    $share = FakeFogShare::share('docs', 'a', $more);
    unset($share['marked']);
    NodeShares::store([1], [$share]);
};
$button = static function (string $html, string $want): bool {
    return false !== strpos($html, 'data-want="' . $want . '"');
};
// The buttons are for the selected rows: a row says what it is set to now.
$now = static function (string $html, string $value) use (&$rev): bool {
    return false !== strpos($html, '<tr data-share="docs" data-rev="' . $rev . '" data-now="' . $value . '">');
};
$rev = FakeFogShare::rev('a');
$on = ['share' => 'docs', 'rev' => $rev, 'want' => 'on'];
$may = ['storagenode.view', 'nodeshare.switch'];

// ---- the tab ------------------------------------------------------------------
sspSignIn(null);
$t->check('no tab without a share', false === strpos(sspRender(1), 'storagenode-shares'));
$store();
$html = sspRender(1);
$t->check('a tab with a share', false !== strpos($html, 'id="storagenode-shares"') && false !== strpos($html, '/srv/docs'));
$t->check('one row for the share that is off, with its rev, and one button of each kind', $now($html, 'off')
    && 1 === substr_count($html, 'data-want="on"') && 1 === substr_count($html, 'data-want="off"'));
$t->check('the access, the users and the networks are there', false !== strpos($html, 'Read-only')
    && false !== strpos($html, 'jane, @staff, CORP\Domain Users') && false !== strpos($html, '10.0.5.0/24'));
$html = sspRender(2);
$t->check(
    'another record of the machine links to the one with the shares',
    false !== strpos($html, 'sub=edit&id=1#storagenode-shares') && false === strpos($html, '/srv/docs') && !$button($html, 'on')
);
$t->check('a record of another machine has no tab', false === strpos(sspRender(3), 'storagenode-shares'));

$store(['access' => 'writable', 'state' => 'on']);
$html = sspRender(1);
$t->check('a share that is on and writable', false !== strpos($html, 'Writable') && $now($html, 'on'));
foreach (['not active' => 'Not active', 'still shared' => 'Still shared'] as $state => $text) {
    $store(['state' => $state]);
    $html = sspRender(1);
    $t->check("the state $state is not on or off", false !== strpos($html, $text) && $now($html, $state));
}

$store();
$t->check('no word about old reports after a new one', false === strpos(sspRender(1), 'no report for 10 minutes'));
$pdo->exec('UPDATE `nodeShares` SET `nshReported` = NOW() - INTERVAL 11 MINUTE');
$t->check('a node without a report for 10 minutes says so', false !== strpos(sspRender(1), 'no report for 10 minutes'));

// The store refuses such values. The page must not depend on that.
$evil = '<script>alert(1)</script>"\'';
$pdo->prepare(
    'UPDATE `nodeShares` SET `nshName` = ?, `nshKind` = ?, `nshPath` = ?, `nshState` = ?, `nshRev` = ?, `nshMessage` = ?, `nshWho` = ?'
)->execute([$evil, '<i>x', $evil, '<b>x', $evil, $evil, json_encode(['users' => [$evil], 'guest' => true, 'networks' => [$evil]])]);
$html = sspRender(1);
$tab = (string)strstr($html, 'id="storagenode-shares"');
$t->check(
    'every value from the node is escaped',
    false === strpos($tab, '<script>alert(1)') && false === strpos($tab, '<b>x') && false === stripos($tab, '<i>x')
    && 6 <= substr_count($tab, '&lt;script&gt;alert(1)')
);
$pdo->exec('DELETE FROM `nodeShares`');

// ---- who asks -----------------------------------------------------------------
foreach ([true, false] as $isPost) {
    $t->check(
        'the sub takes nodeshare.switch, not storagenode.edit',
        'nodeshare.switch' === Authorization::resolvePagePermission('storagenode', 'switchshare', $isPost)
    );
}
$t->check('it is no action of storagenode', !in_array('switch', Authorization::coreRegistry()['storagenode'], true));
$seeds = (string)shell_exec('grep -rl nodeshare ' . escapeshellarg(dirname(__DIR__) . '/packages/web/commons'));
$t->check('no schema step grants it: ' . $seeds, '' === trim($seeds));

$store();
foreach ([
    'no permission' => [],
    'storagenode.* only' => ['storagenode.*'],
    'every storagenode action' => ['storagenode.view', 'storagenode.create', 'storagenode.edit', 'storagenode.delete'],
    'nodeshare.switch without storagenode.view' => ['nodeshare.switch'],
] as $label => $perms) {
    sspSignIn($perms);
    $t->check("$label: the handler answers 403 and records nothing", 403 === sspPost($on) && null === $wanted());
}
sspSignIn(['storagenode.*']);
$html = sspRender(1);
$t->check('storagenode.* sees the tab, no button, and a row that nothing can select', false !== strpos($html, '/srv/docs')
    && !$button($html, 'on') && !$button($html, 'off') && false === strpos($html, 'data-fog-select'));
sspSignIn($may);
$t->check('nodeshare.switch and storagenode.view see the button', $button(sspRender(1), 'on'));

$denied = new \ArrayObject([]);
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use ($denied) {
        if ('storagenode' === $arguments['node'] && in_array((int)$arguments['id'], (array)$denied, true)) {
            $arguments['allowed'] = false;
        }
    }
);
$denied->exchangeArray([1]);
$t->check('a user whose scope lacks the node gets 403', 403 === sspPost($on) && null === $wanted());
$t->check('and sees no link from another record of the machine', false === strpos(sspRender(2), 'storagenode-shares'));
$denied->exchangeArray([]);

// The home record follows the address of a record. So every record of the
// machine must be in the scope: by key, by address, or both in a row.
$address = static function (int $id, string $to) use ($pdo): void {
    $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmHostname` = ? WHERE `ngmID` = ?')->execute([$to, $id]);
};
$reason = 'you do not have access to every storage node of this machine';
$forget = static function () use ($pdo): void {
    $pdo->exec('UPDATE `nodeShares` SET `nshWanted` = NULL');
    $pdo->exec("DELETE FROM `auditLog` WHERE `alType` = 'nodeshare.switch'");
};
$refused = static function () use ($on, $wanted, $button, $reason, $forget): bool {
    $html = sspRender(1);
    $done = 403 === sspPost($on) && null === $wanted()
        && false !== strpos($html, '/srv/docs') && !$button($html, 'on') && false !== strpos($html, $reason);
    $forget();
    return $done;
};
$works = static function () use ($on, $wanted, $button, $reason, $forget): bool {
    $html = sspRender(1);
    $done = 202 === sspPost($on) && 'on' === $wanted() && $button($html, 'on') && false === strpos($html, $reason);
    $forget();
    return $done;
};
$t->check('a user with every record of the machine in scope can switch', $works());
$denied->exchangeArray([2]);
$t->check('a record with the same key outside the scope: refused, no button, and the reason', $refused());
$denied->exchangeArray([3]);
$t->check('a record of another machine outside the scope changes nothing', $works());
$address(3, '10.254.254.1');
$t->check('a record with the same address outside the scope: refused', $refused());
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 3");
$t->check('also when it is disabled', $refused());
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 3");
$address(3, '10.254.254.2');
$t->check('also when it has the address of the other record of the key', $refused());
$address(1, '127.0.0.1');
$address(3, '127.0.0.2');
$t->check('also when both have an address of this server', $refused());
$denied->exchangeArray([]);
$store();
$t->check('with all of them in scope it works again', $works());

// #4504: the machine of the node cannot be read. Refused as before, but not as
// a missing permission.
$pdo->exec('RENAME TABLE `nodeIdentities` TO `nodeIdentitiesAway`');
$t->check('a failed read has its own reason', ['unreadable', []] === NodeShares::refusal(1, static function (): bool {
    return true;
}));
$html = sspRender(1);
$status = sspPost($on);
$pdo->exec('RENAME TABLE `nodeIdentitiesAway` TO `nodeIdentities`');
$t->check("a failed read is a fault of the server, and nothing is asked for [$status]", 500 === $status && null === $wanted());
$t->check(
    'it leaves no DENIED row',
    0 === (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'nodeshare.switch'")->fetchColumn()
);
$t->check(
    'the tab has no button, and says that the database could not be read',
    !$button($html, 'on') && false !== strpos($html, 'The database could not be read') && false === strpos($html, $reason)
);
$forget();
$t->check('it works again after that', $works());

// Record 1 is in the scope and record 3 of the same machine is not. The user
// moves the address of record 1 away, asks, and moves it back.
$changed = static function () use ($on, $wanted, $button): bool {
    $html = sspRender(1);
    return 409 === sspPost($on) && null === $wanted() && !$button($html, 'on')
        && false !== strpos($html, 'This node changed since its last report. Wait for the next report.');
};
$docs = array_diff_key(FakeFogShare::share('docs'), ['marked' => 1]);
$denied->exchangeArray([3]);
$address(1, '10.254.254.1');
$t->check('a record that was moved away: refused, no button, and the reason', $changed());
$address(1, '127.0.0.1');
$t->check('and when it is back, the node is asked for nothing', [] === NodeShares::store([1], [$docs]) && null === $wanted());
$forget();
$address(1, '10.254.254.1');
NodeShares::store([3], [$docs]);
$t->check('also with a report while it was away', $changed());
$address(1, '127.0.0.1');
$t->check('and nothing is asked for after that', [] === NodeShares::store([1, 3], [$docs]) && null === $wanted());
$forget();
$denied->exchangeArray([]);
$store();
$status = sspPost($on);
$address(3, '10.254.254.3');
$t->check(
    "a wish ends when the next report comes from other records: $status",
    202 === $status && [] === NodeShares::store([1], [$docs]) && null === $wanted()
);
$forget();
$pdo->exec("UPDATE `nodeIdentities` SET `niFingerprint` = '" . str_repeat('c', 64) . "' WHERE `niNodeID` = 2");
$t->check('another key of one record is a change too, also for a user without a limit', $changed());
$forget();
$pdo->exec("UPDATE `nodeIdentities` SET `niFingerprint` = '" . str_repeat('a', 64) . "' WHERE `niNodeID` = 2");
$address(1, '10.254.254.1');
$store();
$denied->exchangeArray([3]);
$pdo->exec('RENAME TABLE `nodeIdentities` TO `nodeIdentitiesGone`');
$status = sspPost($on);
$pdo->exec('RENAME TABLE `nodeIdentitiesGone` TO `nodeIdentities`');
$t->check("a query that fails refuses: $status", 500 === $status && null === $wanted());
$forget();
$denied->exchangeArray([]);

sspSignIn(null);
$pdo->exec(
    "UPDATE `users` SET `uAPIToken` = 'sha256:" . hash('sha256', 'token') . "', `uAllowAPI` = 1 WHERE `uId` = 1"
);
$token = (string)APIToken::generate(1, 'shares');
foreach ([
    'token' => 'bearer:1 user:1 Unauthorized',
    'get' => 'This endpoint accepts POST only.',
    'getPost' => 'Method Not Allowed',
] as $mode => $want) {
    $child = proc_open(
        [PHP_BINARY, __FILE__],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
        null,
        array_merge(
            getenv(),
            ['SSP_CHILD' => $mode, 'SSP_DB' => 'fog_editfield_sspage_' . getmypid(), 'SSP_TOKEN' => $token]
        )
    );
    $out = (string)stream_get_contents($pipes[1]);
    proc_close($child);
    $t->check(
        "a request of the kind $mode is refused and records nothing: $out",
        false !== strpos($out, $want) && false === strpos($out, 'REACHED_THE_END') && null === $wanted()
    );
}
$t->check('no API class has the shares', [] === preg_grep('/share/i', Route::$validClasses));
sspSignIn($may);

// ---- the wish -----------------------------------------------------------------
$audit = static function () use ($pdo): array {
    return $pdo->query(
        'SELECT `alCreatedBy`, `alSubjectType`, `alSubjectID`, `alSubjectLabel`, `alPermission`, `alOutcome`, `alText`'
        . " FROM `auditLog` WHERE `alType` = 'nodeshare.switch' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_NUM);
};
foreach ([
    'another rev' => [['rev' => FakeFogShare::rev('b')] + $on, 409],
    'an unknown share' => [['share' => 'nope'] + $on, 409],
    'no rev' => [['share' => 'docs', 'want' => 'on'], 409],
    'another word' => [['want' => 'remove'] + $on, 400],
    'no word' => [['share' => 'docs', 'rev' => $rev], 400],
] as $label => list($post, $status)) {
    $t->check("$label answers $status and records nothing", $status === sspPost($post) && null === $wanted() && [] === $audit());
}
$t->check('a share of another node answers 409', 409 === sspPost($on, 3) && null === $wanted());
$pdo->exec('RENAME TABLE `auditLog` TO `auditLogGone`');
$status = sspPost($on);
$pdo->exec('RENAME TABLE `auditLogGone` TO `auditLog`');
$t->check("no wish without its audit row: $status", 500 === $status && null === $wanted());
$t->check('the button records the wish', 202 === sspPost($on) && 'on' === $wanted());
$t->check(
    'the audit log has the user, the node, the share and the value: ' . json_encode($audit()),
    [['limited', 'storagenode', '1', 'node1', 'nodeshare.switch', 'allowed', 'share docs: on']]
        === array_map(static function (array $row): array {
            return array_map('strval', $row);
        }, $audit())
);
$html = sspRender(1);
$t->check(
    'the page says that it waits, and who asked, and offers to take it back',
    false !== strpos($html, 'Waiting for the node') && false !== strpos($html, 'asked for by limited')
    && $now($html, 'on')
);
$t->check('"off" replaces it, with a second audit row', 202 === sspPost(['want' => 'off'] + $on) && 'off' === $wanted() && 2 === count($audit()));
sspPost($on);
$store(['failed' => 'on', 'message' => 'The command failed on the node.']);
$t->check('the page shows the error of the node', false !== strpos(sspRender(1), 'The command failed on the node.'));

$t->finish();
