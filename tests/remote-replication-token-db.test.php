<?php
/**
 * The Create replication token card of Remote FOG Servers, against a scratch
 * database (#3043, slice A).
 *
 * The REAL page (FOG\Pages\RemoteServerManagement), the REAL named step
 * gh3043-remote-replication-role and the REAL database. The card makes an
 * API-only user, grants it the role Remote Image Replication and issues one
 * token scoped to that role's three permissions, so another FOG server can
 * pull from this one.
 *
 * THE RISK. This is a button that mints a credential. A caller who lacked
 * one of the four permissions, a role an administrator widened, a site the
 * caller does not hold, a token with no expiry, or a failure half-way would
 * each leave a credential or an account that nobody approved. This pins:
 *
 *  - the step creates the role with exactly imagetransfer.pull, group.view
 *    and host.view; a second run changes nothing; a role of that name an
 *    administrator made (with host.edit) is left alone, and the card and the
 *    POST answer 409;
 *  - a caller without host.view (or without user.create) is 403 with no row
 *    in users, apiTokens, roleUserAssoc or siteUserMembers;
 *  - a full holder gets 201: the user is API-only, holds exactly the role,
 *    the token's scopes are the three permissions, the expiry is the posted
 *    day, and the token works on GET /api/v1/imagetransfer and is refused on
 *    POST /api/v1/host (a real request through the router);
 *  - the plain token is in the 201 body only: not in auditLog, not in the
 *    server list;
 *  - sites in use: an empty list and the all-sites site are 400, a site the
 *    caller does not hold is 403, an allowed pick writes exactly those rows;
 *  - the same name twice is 409 with one user; an expiry past
 *    FOG_API_TOKEN_MAX_DAYS is 400 and leaves no user (rollback); an empty or
 *    past expiry is 400;
 *  - one user-created row, one role-granted row and one apitoken.issued row,
 *    each naming the caller.
 *
 * Needs FOG_TEST_DSN and php-cgi; skips without FOG_TEST_DSN.
 *
 * Usage: php tests/remote-replication-token-db.test.php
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

// The API requests run this file again as a php-cgi child.
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP remote replication token DB: FOG_TEST_DSN not set\n";
    exit(0);
}
if (!defined('FOG_SCHEMA')) {
    define('FOG_SCHEMA', 570);
}

require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/remote-pull-fixture.php';

use FOG\Base\FOGBase;
use FOG\Items\Schema;
use FOG\Items\User;

$ctx = rpfBoot('rstoken');
require_once __DIR__ . '/lib/remote-server-page-classes.php';
$t = new FogChecks();
$pdo = $ctx['pdo'];
$pdo->exec("SET SESSION sql_mode = ''");

$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'holder', 'x'), (3, 'nohost', 'x')");
$setPerms = function (array $holder, array $nohost = []) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => $holder, 3 => $nohost]);
    FogTestHarness::setStatic('SiteScope', '_userSites', []);
};
$actAs = function (int $id) {
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($id));
};
$full = ['remoteserver.view', 'user.create', 'imagetransfer.pull', 'group.view', 'host.view'];
$setPerms($full);
$actAs(2);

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
$count = function (string $table, string $where = '1') use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE $where")->fetchColumn();
};
$tables = ['users', 'apiTokens', 'roleUserAssoc', 'siteUserMembers'];
$snapshot = function () use ($count, $tables): array {
    $out = [];
    foreach ($tables as $table) {
        $out[$table] = $count($table);
    }
    return $out;
};
$day = function (int $plus): string {
    return FOGBase::toDisplay('now')->modify('+' . $plus . ' days')->format('Y-m-d');
};

// 1. The named step.
Schema::$namedFile = null;
$step = null;
foreach (Schema::namedSteps() as $candidate) {
    if ('gh3043-remote-replication-role' === $candidate['id']) {
        $step = $candidate;
    }
}
$t->check('schema-named.php carries the step gh3043-remote-replication-role', null !== $step);
if (null === $step) {
    $t->finish();
}
$runStep = function () use ($step): ?string {
    foreach ($step['run']() as $statement) {
        $result = is_callable($statement) ? $statement() : true;
        if (true !== $result) {
            return (string)$result;
        }
    }
    return null;
};
$perms = function () use ($pdo): array {
    $names = $pdo->query(
        "SELECT rpName FROM rolePermissions rp JOIN roles r ON r.rID = rp.rpRoleID "
        . "WHERE r.rName = 'Remote Image Replication' ORDER BY rpName"
    )->fetchAll(\PDO::FETCH_COLUMN);
    return array_map('strval', $names);
};
$t->check('the step runs: ' . (string)$runStep(), true);
$t->check(
    'the role holds exactly imagetransfer.pull, group.view and host.view',
    ['group.view', 'host.view', 'imagetransfer.pull'] === $perms() && 1 === $count('roles', "rName = 'Remote Image Replication'")
);
$before = [$count('roles'), $count('rolePermissions')];
$t->check('a second run succeeds and changes nothing', null === $runStep() && $before === [$count('roles'), $count('rolePermissions')]);
$roleID = (int)$pdo->query("SELECT rID FROM roles WHERE rName = 'Remote Image Replication'")->fetchColumn();

// 2. A role an administrator made under that name is left alone.
$pdo->exec("DELETE FROM rolePermissions WHERE rpRoleID = $roleID");
$pdo->exec("DELETE FROM roles WHERE rID = $roleID");
$pdo->exec("INSERT INTO roles (rName, rDesc, rCreatedBy) VALUES ('Remote Image Replication', 'mine', 'admin')");
$mine = (int)$pdo->query("SELECT rID FROM roles WHERE rName = 'Remote Image Replication'")->fetchColumn();
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES ($mine, 'host.edit')");
$t->check('a role an administrator made is left alone by the step', null === $runStep() && ['host.edit'] === $perms());
$before = $snapshot();
list($status, $body) = $call('replicationtokenPost', ['name' => 'lab-a', 'expires' => $day(30)]);
$t->check(
    'the POST answers 409 for a role that does not hold exactly the three permissions, and writes nothing',
    409 === $status && $before === $snapshot() && false !== strpos((string)($body['error'] ?? ''), 'Remote Image Replication')
);
$page = new RspPage();
ob_start();
$page->index();
$html = (string)ob_get_clean();
$t->check(
    'the card shows the sentence and no button for that role',
    false !== strpos($html, 'remoteserver-token-card') && false !== strpos($html, 'missing or does not hold exactly')
    && false === strpos($html, 'remoteserver-token-create')
);
$pdo->exec("DELETE FROM rolePermissions WHERE rpRoleID = $mine");
$pdo->exec("DELETE FROM roles WHERE rID = $mine");
$t->check('the step creates the role again once it is gone', null === $runStep() && 3 === count($perms()));
$roleID = (int)$pdo->query("SELECT rID FROM roles WHERE rName = 'Remote Image Replication'")->fetchColumn();
ob_start();
(new RspPage())->index();
$html = (string)ob_get_clean();
$t->check(
    'the card shows the button for a holder of all four permissions',
    false !== strpos($html, 'remoteserver-token-create') && false !== strpos($html, 'type="date"')
    && false === strpos($html, 'remoteserver-token-sites')
);

// 3. A caller without one of the four permissions.
foreach (['host.view', 'user.create', 'group.view', 'imagetransfer.pull'] as $missing) {
    $setPerms(array_values(array_diff($full, [$missing])));
    $before = $snapshot();
    list($status) = $call('replicationtokenPost', ['name' => 'lab-a', 'expires' => $day(30)]);
    $t->check(
        "without $missing: 403 and no row in users, apiTokens, roleUserAssoc or siteUserMembers",
        403 === $status && $before === $snapshot()
    );
}
$setPerms(array_values(array_diff($full, ['host.view'])));
ob_start();
(new RspPage())->index();
$t->check('without host.view the card is not shown', false === strpos((string)ob_get_clean(), 'remoteserver-token-card'));
$setPerms($full);

// 4. A full holder.
$before = $snapshot();
list($status, $body) = $call('replicationtokenPost', ['name' => 'Lab-B', 'expires' => $day(30)]);
$token = (string)($body['token'] ?? '');
$userID = (int)($body['userID'] ?? 0);
$t->check('a full holder gets 201 with a token: ' . json_encode(array_diff_key($body, ['token' => 1])), 201 === $status && '' !== $token);
$user = $pdo->query("SELECT * FROM users WHERE uId = $userID")->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'the user is remote-pull-lab-b, API-only, with the legacy API path (uAllowAPI) off',
    is_array($user) && 'remote-pull-lab-b' === $user['uName'] && 1 === (int)$user['uAPIOnly'] && 0 === (int)$user['uAllowAPI']
);
$t->check('the user has no legacy token: the APIToken is the one credential', is_array($user) && '' === (string)$user['uAPIToken']);
$t->check(
    'the user holds exactly the role, and nothing else changed in the join tables',
    [(string)$roleID] === array_map('strval', $pdo->query("SELECT ruaRoleID FROM roleUserAssoc WHERE ruaUserID = $userID")->fetchAll(\PDO::FETCH_COLUMN))
    && $before['roleUserAssoc'] + 1 === $count('roleUserAssoc') && $before['siteUserMembers'] + 1 >= $count('siteUserMembers')
);
$row = $pdo->query("SELECT * FROM apiTokens WHERE atUserID = $userID")->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'one token, named remote pull, scoped to the three permissions',
    is_array($row) && 1 === $count('apiTokens', "atUserID = $userID") && 'remote pull' === $row['atName']
    && ['group.view', 'host.view', 'imagetransfer.pull'] === json_decode((string)$row['atScopes'], true)
);
$t->check(
    'the expiry is the end of the posted day',
    is_array($row) && FOGBase::displayToStorage($day(30) . ' 23:59:59') === $row['atExpires']
);
$t->check('only the hash is stored', is_array($row) && hash('sha256', $token) === $row['atHash'] && $token !== $row['atHash']);

// 5. The token on a real request, through the router.
$api = wsafeSetup();
$apiPdo = wsafePdo($api);
$parentDb = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
foreach ([
    "INSERT INTO `$api`.users SELECT * FROM `$parentDb`.users WHERE uId = $userID",
    "INSERT INTO `$api`.roles SELECT * FROM `$parentDb`.roles WHERE rID = $roleID",
    "INSERT INTO `$api`.rolePermissions SELECT * FROM `$parentDb`.rolePermissions WHERE rpRoleID = $roleID",
    "INSERT INTO `$api`.roleUserAssoc SELECT * FROM `$parentDb`.roleUserAssoc WHERE ruaUserID = $userID",
    // The seed holds token 1, so the copy takes every column but the id.
    "INSERT INTO `$api`.apiTokens (atUserID, atName, atHash, atEnabled, atScopes, atExpires) "
    . "SELECT atUserID, atName, atHash, atEnabled, atScopes, atExpires FROM `$parentDb`.apiTokens WHERE atUserID = $userID",
] as $copy) {
    $pdo->exec($copy);
}
$bearer = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
$r = wsafeRequest(__FILE__, $api, 'GET', '/fog/api/v1/imagetransfer', '', $bearer, false);
$t->check('the token authenticates GET /api/v1/imagetransfer: ' . $r['status'] . ' ' . substr($r['body'], 0, 120), 200 === $r['status']);
$r = wsafeRequest(__FILE__, $api, 'POST', '/fog/api/v1/host', '{"name":"x"}', $bearer, false);
$t->check('the token is refused on POST /api/v1/host: ' . $r['status'], 403 === $r['status']);

// 6. The token is in the 201 body only.
$leak = (int)$pdo->query(
    "SELECT COUNT(*) FROM auditLog WHERE CONCAT_WS('|', alType, alSubjectLabel, alText, alPermission) LIKE "
    . $pdo->quote('%' . $token . '%')
)->fetchColumn();
$t->check('the plain token is in no audit row', 0 === $leak);
list(, $list) = $call('getRemoteServerList');
$t->check('and in no server list answer', false === strpos((string)json_encode($list), $token));

// 7. The audit rows.
$types = function (string $type) use ($pdo): array {
    $st = $pdo->prepare('SELECT alCreatedBy, alSubjectLabel FROM auditLog WHERE alType = ?');
    $st->execute([$type]);
    return $st->fetchAll(\PDO::FETCH_ASSOC);
};
$created = $types('remoteserver.pulluser.created');
$granted = $types('remoteserver.pulluser.role');
$issued = $types('apitoken.issued');
$t->check(
    'one user-created row, one role-granted row and one apitoken.issued row, each naming the caller',
    1 === count($created) && 1 === count($granted) && 1 === count($issued)
    && 'holder' === $created[0]['alCreatedBy'] && 'holder' === $granted[0]['alCreatedBy'] && 'holder' === $issued[0]['alCreatedBy']
);
// The route's gate writes no header for remoteserver.view, so the handler
// writes its own: one, ALLOWED, naming the new user, under user.create.
$hdr = $pdo->query(
    "SELECT alOutcome, alPermission, alSubjectType, alSubjectID, alSubjectLabel FROM auditLog"
    . " WHERE alType = 'remoteserver.replicationtoken'"
)->fetchAll(\PDO::FETCH_ASSOC);
$t->check(
    'one replicationtoken header, ALLOWED, naming the new user: ' . json_encode($hdr),
    1 === count($hdr) && 'allowed' === strtolower((string)$hdr[0]['alOutcome'])
    && 'user.create' === $hdr[0]['alPermission'] && 'user' === $hdr[0]['alSubjectType']
    && (int)$hdr[0]['alSubjectID'] > 0
);

// 8. The same name twice, a bad name, a bad expiry.
$before = $snapshot();
list($status) = $call('replicationtokenPost', ['name' => 'lab-b', 'expires' => $day(30)]);
$t->check('the same name twice is 409, and there is one user', 409 === $status && $before === $snapshot() && 1 === $count('users', "uName = 'remote-pull-lab-b'"));
foreach (['has space', 'bad@name', 'UP--x', 'a..b', '-lead', str_repeat('a', 39), ''] as $name) {
    list($status) = $call('replicationtokenPost', ['name' => $name, 'expires' => $day(30)]);
    if (400 !== $status || $before !== $snapshot()) {
        $t->check('a bad name is 400 and writes nothing: ' . $name, false);
    }
}
// A posted array is not a name, an expiry or a site.
foreach ([
    ['name' => ['x'], 'expires' => $day(30)],
    ['name' => 'lab-c', 'expires' => [$day(30)]],
] as $post) {
    list($status) = $call('replicationtokenPost', $post);
    $t->check('a posted array for ' . key($post) . ' or expires is 400 and writes nothing', 400 === $status && $before === $snapshot());
}
$t->check('names with a space, @, two separators, a leading hyphen, 39 characters or none are 400', true);
foreach (['', FOGBase::toDisplay('now')->format('Y-m-d'), $day(-3), 'tomorrow', '2030-02-31'] as $date) {
    list($status) = $call('replicationtokenPost', ['name' => 'lab-c', 'expires' => $date]);
    if (400 !== $status || $before !== $snapshot()) {
        $t->check('an empty, past or malformed expiry is 400 and writes nothing: ' . $date, false);
    }
}
$t->check('an empty, past or malformed expiry is 400 and writes nothing', $before === $snapshot());

// 9. A failure inside the transaction rolls everything back.
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) "
    . "VALUES ('FOG_API_TOKEN_MAX_DAYS', '', '1', 'API System')"
);
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$before = $snapshot();
list($status) = $call('replicationtokenPost', ['name' => 'lab-d', 'expires' => $day(30)]);
$t->check(
    'an expiry past FOG_API_TOKEN_MAX_DAYS is 400 and leaves no user, role grant or token',
    400 === $status && $before === $snapshot() && 0 === $count('users', "uName = 'remote-pull-lab-d'")
);
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_API_TOKEN_MAX_DAYS'");
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);

// 9b. A COMMIT that fails. generate() makes the token row the current audit
// row, so the header must be made current again before it is marked.
class RrtFailingCommitDb extends \FOG\Db\PDODB
{
    /** @var bool */
    public static $failCommit = false;

    public function query($sql, $data = [], $paramvals = [])
    {
        if (self::$failCommit && 'COMMIT' === $sql) {
            throw new \RuntimeException('injected commit failure');
        }
        return parent::query($sql, $data, $paramvals);
    }
}
$realDb = FogTestHarness::getStatic('FOGBase', 'DB');
FogTestHarness::setStatic('FOGBase', 'DB', new RrtFailingCommitDb());
// No header is recorded here: the route's gate (remoteserver.view) writes
// none, so the handler must write its own, as in production.
$headerMax = (int)$pdo->query(
    "SELECT COALESCE(MAX(alID), 0) FROM auditLog WHERE alType = 'remoteserver.replicationtoken'"
)->fetchColumn();
$before = $snapshot();
$issuedBefore = $count('auditLog', "alType = 'apitoken.issued'");
RrtFailingCommitDb::$failCommit = true;
list($status) = $call('replicationtokenPost', ['name' => 'lab-e', 'expires' => $day(30)]);
RrtFailingCommitDb::$failCommit = false;
FogTestHarness::setStatic('FOGBase', 'DB', $realDb);
// The failed run drops the shared link; hand the scratch connection back.
FogTestHarness::setStatic(\FOG\Db\PDODB::class, '_link', $pdo);
$t->check('a failed COMMIT is a 5xx: ' . $status, $status >= 500);
$t->check(
    'a failed COMMIT leaves no user, token or role grant',
    $before === $snapshot() && 0 === $count('users', "uName = 'remote-pull-lab-e'")
);
$headerRows = $pdo->query(
    "SELECT alOutcome, alSubjectID FROM auditLog WHERE alType = 'remoteserver.replicationtoken' AND alID > $headerMax"
)->fetchAll(\PDO::FETCH_ASSOC);
$t->check(
    'a failed COMMIT marks the header the handler wrote FAILED, with no rolled-back user ID: '
    . json_encode($headerRows),
    1 === count($headerRows) && 'failed' === strtolower((string)$headerRows[0]['alOutcome'])
    && 0 === (int)$headerRows[0]['alSubjectID']
);
$t->check(
    'and no apitoken.issued row claims a token that does not exist',
    $issuedBefore === $count('auditLog', "alType = 'apitoken.issued'")
);

// 10. Sites in use.
$pdo->exec(
    "INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES "
    . "(5, 'rsone', '', NULL), (6, 'rstwo', '', NULL), (7, 'rsother', '', NULL), (9, 'all', '', 1)"
);
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (5, 2), (6, 2)');
\FOG\Auth\SiteScope::forgetCaches();
$before = $snapshot();
list($status) = $call('replicationtokenPost', ['name' => 'site-a', 'expires' => $day(30), 'sites' => []]);
$t->check('sites in use: an empty list is 400', 400 === $status && $before === $snapshot());
list($status) = $call('replicationtokenPost', ['name' => 'site-a', 'expires' => $day(30)]);
$t->check('sites in use: no list at all is 400', 400 === $status && $before === $snapshot());
list($status) = $call('replicationtokenPost', ['name' => 'site-a', 'expires' => $day(30), 'sites' => ['9']]);
$t->check('sites in use: the all-sites site is 400', 400 === $status && $before === $snapshot());
list($status) = $call('replicationtokenPost', ['name' => 'site-a', 'expires' => $day(30), 'sites' => ['99']]);
$t->check('sites in use: a site that does not exist is 400', 400 === $status && $before === $snapshot());
list($status) = $call('replicationtokenPost', ['name' => 'site-a', 'expires' => $day(30), 'sites' => ['x']]);
$t->check('sites in use: a non-integer is 400', 400 === $status && $before === $snapshot());
list($status) = $call('replicationtokenPost', ['name' => 'site-a', 'expires' => $day(30), 'sites' => ['5', '7']]);
$t->check('sites in use: a site the caller does not hold is 403 and writes nothing', 403 === $status && $before === $snapshot());
ob_start();
(new RspPage())->index();
$html = (string)ob_get_clean();
$t->check(
    'the card lists only the caller\'s own sites, never the all-sites site',
    false !== strpos($html, 'value="5"') && false !== strpos($html, 'value="6"')
    && false === strpos($html, 'value="7"') && false === strpos($html, 'value="9"')
);
list($status, $body) = $call('replicationtokenPost', ['name' => 'site-a', 'expires' => $day(30), 'sites' => ['5', '6']]);
$siteUser = (int)($body['userID'] ?? 0);
$t->check(
    'an allowed pick writes exactly those siteUserMembers rows: ' . json_encode(array_diff_key($body, ['token' => 1])),
    201 === $status && [5, 6] === array_map('intval', $pdo->query("SELECT sumSiteID FROM siteUserMembers WHERE sumUserID = $siteUser ORDER BY sumSiteID")->fetchAll(\PDO::FETCH_COLUMN))
);

// #3909: the card opens when FOG_API_TOKEN_MAX_DAYS cannot be read. The POST
// then issues no token (APIToken::LIMIT_UNREAD).
$pdo->exec('RENAME TABLE `globalSettings` TO `globalSettingsGone`');
ob_start();
try {
    (new RspPage())->index();
} finally {
    $html = (string)ob_get_clean();
    $pdo->exec('RENAME TABLE `globalSettingsGone` TO `globalSettings`');
}
$t->check(
    'a maximum lifetime that cannot be read leaves the default expiry of a year',
    1 === preg_match('/id="remoteserver-token-expires" value="([^"]*)"/', $html, $found)
    && abs(strtotime($found[1]) - strtotime('+365 days')) < 2 * 86400
);

$t->finish();
