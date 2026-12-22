<?php
/**
 * Who may set or issue a token for ANOTHER user (#2776, ADR 0027).
 *
 * Two paths hand a working credential to a user:
 *
 *  - the legacy token, UserManagement::userAPIPost(), through the real
 *    editPost() and handleEditPost(). It has no scope list, so another
 *    user's needs full access. The user's own needs nothing more;
 *  - the admin pane's issueAPITokenFor, ApiTokenManagement::issueAPITokenForPost().
 *    The target's permissions AND sites must be inside the caller's
 *    (Identity::subsetRefusal(), the two subset checks of the impersonation
 *    gate), on top of apitoken.create.
 *
 * A refusal is a 403, writes a DENIED audit row, and changes nothing. The
 * legacy gate runs only on a real change: an apienabled toggle, an empty post, or the stored token posted
 * back is never refused.
 *
 * The permission and site sets are seeded into Authorization's and SiteScope's
 * own caches, which is what their SQL fills in production.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it. It
 * makes its own scratch database and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/user-token-gate-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP user token gate DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('usertoken');
$t = new FogChecks();
// A page answer that bypasses the stub (self::jsonSend() prints and exits)
// would end the process with status 0 and no failure line. This makes any
// early end a failure.
$GLOBALS['utg_done'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['utg_done']) {
        fwrite(STDERR, "FAIL: user token gate: the test ended before finish()\n");
        exit(1);
    }
});

class UtgUserPage extends \FOG\Pages\UserManagement
{
    use EfdPageStub;
}

class UtgConfigPage extends \FOG\Pages\ApiTokenManagement
{
    use EfdPageStub;
}

const UTG_CALLER = 2;
const UTG_SELF_ONLY = 6;
const UTG_CALLER_PERMS = ['user.edit', 'apitoken.create', 'host.view'];

/**
 * The users and what each holds and reaches.
 *
 * 2 the caller: user.edit, apitoken.create, host.view, site 10.
 * 3 narrower: host.view, site 10.
 * 4 equal: the caller's permissions, site 10.
 * 5 wider: host.view and host.delete, site 10.
 * 6 a caller without apitoken.create, site 10.
 * 7 reaches site 10 and site 11 (in the caller's scope, but wider).
 * 8 reaches site 11 only.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function utgSeed(\PDO $pdo)
{
    efdClear($pdo, ['users', 'auditLog', 'auditChange', 'apiTokens']);
    $q = $pdo->prepare(
        'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIToken`) VALUES (?, ?, ?, 1, ?)'
    );
    foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $id) {
        // The token is stored as its hash (#3169).
        $q->execute([$id, "utguser$id", 'x', 'sha256:' . hash('sha256', "utgtoken-original-$id")]);
    }
    $perms = [
        1 => ['*'],
        2 => UTG_CALLER_PERMS,
        3 => ['host.view'],
        4 => UTG_CALLER_PERMS,
        5 => ['host.view', 'host.delete'],
        6 => ['user.edit', 'host.view'],
        7 => ['host.view'],
        8 => ['host.view']
    ];
    FogTestHarness::setStatic('Authorization', '_permCache', $perms);
    // Real site rows, so the page's own scope check (userInScope) reads the
    // same membership the subset check does. The static caches are emptied.
    efdClear($pdo, ['sites', 'siteUserMembers']);
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'utg-a'), (11, 'utg-b')");
    $m = $pdo->prepare('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (?, ?)');
    foreach ([[10, 2], [10, 3], [10, 4], [10, 5], [10, 6], [10, 7], [11, 7], [11, 8]] as $row) {
        $m->execute($row);
    }
    FogTestHarness::setStatic('SiteScope', '_sitesInUse', null);
    FogTestHarness::setStatic('SiteScope', '_userSites', []);
    FogTestHarness::setStatic('SiteScope', '_unreadableSites', []);
    FogTestHarness::setStatic('SiteScope', '_catchAll', []);
}

/**
 * Sign in as a user.
 *
 * @param int $id the user
 *
 * @return void
 */
function utgSignIn($id)
{
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User($id));
}

/**
 * Post the User API tab for one target, as the signed-in caller.
 *
 * @param int   $target the edited user
 * @param array $post   the fields
 *
 * @return array [status, error]
 */
function utgPostToken($target, array $post)
{
    efdRequest('user', 'user-api', $post);
    $GLOBALS['id'] = $target;
    $GLOBALS['efd_last_body'] = '';
    $page = new UtgUserPage();
    $status = 0;
    $error = '';
    try {
        $page->editPost();
    } catch (EfdSent $sent) {
        $GLOBALS['efd_last_body'] = json_encode($sent->body, JSON_UNESCAPED_SLASHES);
        $status = $sent->status;
        $error = (string)($sent->body['error'] ?? '');
    }
    return [$status, $error];
}

/**
 * The stored legacy token of a user.
 *
 * @param \PDO $pdo the connection
 * @param int  $id  the user
 *
 * @return string
 */
function utgToken(\PDO $pdo, $id)
{
    return (string)$pdo->query("SELECT `uAPIToken` FROM `users` WHERE `uId` = $id")->fetchColumn();
}

/**
 * The DENIED rows of a type.
 *
 * @param \PDO   $pdo  the connection
 * @param string $type the audit type, or '' for every type
 *
 * @return array
 */
function utgDenied(\PDO $pdo, $type = '')
{
    $where = '' === $type ? '' : ' AND `alType` = ' . $pdo->quote($type);
    return $pdo->query("SELECT `alType`, `alPermission`, `alText` FROM `auditLog` WHERE `alOutcome` = 'denied'$where ORDER BY `alID`")->fetchAll(\PDO::FETCH_ASSOC);
}

const UTG_REFUSAL = 'You can only set a token for a user whose permissions and sites are within your own.';
const UTG_LEGACY = 'Only a user with full access can set the User API Token of another user. Issue a fog_ token instead.';

// ---------------------------------------------------------------------------
// The legacy token, userAPIPost().
// ---------------------------------------------------------------------------
$new = base64_encode('utgtoken-new-value');
$cases = [
    // [label, caller, target, expected status, token stored afterward (null = new)]
    ['wider target (host.delete the caller lacks)', 2, 5, 403, false],
    ['equal target', 2, 4, 403, false],
    ['narrower target', 2, 3, 403, false],
    ['full access, another user', 1, 5, 202, true],
    ['self, with apitoken.create', 2, 2, 202, true],
    ['target wholly outside the caller\'s sites (11)', 2, 8, 403, false],
    ['caller without apitoken.create, another user', 6, 3, 403, false],
    ['self, caller without apitoken.create', 6, 6, 202, true],
];
foreach ($cases as $c) {
    list($label, $caller, $target, $want, $written) = $c;
    utgSeed($pdo);
    utgSignIn($caller);
    list($status, $error) = utgPostToken($target, ['apienabled' => '1', 'apitoken' => $new]);
    $stored = utgToken($pdo, $target);
    $t->check("legacy token: $label: $want [$status $error]", $want === $status);
    $t->check(
        "legacy token: $label: " . ($written ? 'the token is written' : 'nothing is written'),
        $written
            ? 'sha256:' . hash('sha256', 'utgtoken-new-value') === $stored
            : 'sha256:' . hash('sha256', "utgtoken-original-$target") === $stored
    );
    if (403 === $want) {
        // A target outside the caller's sites is refused by the page first.
        $t->check("legacy token: $label: the message", 8 === $target || UTG_LEGACY === $error);
        $denied = utgDenied($pdo);
        $t->check('legacy token: ' . $label . ': a DENIED row exists [' . json_encode($denied) . ']', count($denied) >= 1);
    } else {
        $t->check("legacy token: $label: no DENIED row", [] === utgDenied($pdo));
    }
}
// The refusal writes one row that names the missing permission.
utgSeed($pdo);
utgSignIn(2);
utgPostToken(3, ['apienabled' => '1', 'apitoken' => $new]);
$rows = utgDenied($pdo, 'access.inline');
$t->check('legacy token: a refusal writes one DENIED row for full access', 1 === count($rows) && '*' === $rows[0]['alPermission']);
// Switching the API on mints a token for an account that has none. The caller
// never sees its value, so it needs no more than the switch.
utgSeed($pdo);
$pdo->exec("UPDATE `users` SET `uAPIToken` = '' WHERE `uId` = 3");
utgSignIn(2);
list($status, $error) = utgPostToken(3, ['apienabled' => '1', 'apitoken' => '']);
$minted = utgToken($pdo, 3);
$t->check(
    "legacy token: a token minted by the switch is stored and is not in the answer [$status $error]",
    202 === $status && '' !== $minted && '' !== $GLOBALS['efd_last_body'] && false === strpos((string)$GLOBALS['efd_last_body'], $minted)
    && false === strpos((string)$GLOBALS['efd_last_body'], base64_encode($minted))
);
// The gate runs only on a real change.
utgSeed($pdo);
utgSignIn(2);
list($status, $error) = utgPostToken(5, ['apienabled' => '1', 'apitoken' => '']);
$t->check("legacy token: a post that changes nothing for a wider user is 202, with no DENIED row [$status $error]", 202 === $status && [] === utgDenied($pdo));
list($status, $error) = utgPostToken(5, ['apienabled' => '1', 'apitoken' => base64_encode('utgtoken-original-5')]);
$t->check("legacy token: the stored token posted back by an old page is 202, with no DENIED row [$status $error]", 202 === $status && [] === utgDenied($pdo));
$t->check('legacy token: those posts keep the stored token', 'sha256:' . hash('sha256', 'utgtoken-original-5') === utgToken($pdo, 5));

// Reset Token is drawn only where the save would pass.
foreach ([[1, 5, true], [2, 3, false], [2, 5, false], [6, 3, false], [6, 6, true]] as $c) {
    list($caller, $target, $shown) = $c;
    utgSeed($pdo);
    utgSignIn($caller);
    efdRequest('user', '', []);
    $GLOBALS['id'] = $target;
    $page = new UtgUserPage();
    ob_start();
    $page->edit();
    $html = ob_get_clean();
    $has = null !== efdParse($html)->getElementById('resettoken');
    $t->check("legacy token: caller $caller, target $target: Reset Token is " . ($shown ? 'drawn' : 'hidden'), $has === $shown);
}

// ---------------------------------------------------------------------------
// issueAPITokenForPost(): the same rule.
// ---------------------------------------------------------------------------
/**
 * Post the issue form for a target, as the signed-in caller.
 *
 * @param int $target the user the token is for
 *
 * @return array [status, body]
 */
function utgIssue($target)
{
    $post = [
        'issuefor' => (string)$target,
        'newtokenname' => 'utg token ' . $target,
        'newtokenmode' => 'full',
        'newtokenscopes' => [],
        'newtokenexpires' => ''
    ];
    efdRequest('apitokens', '', $post);
    $page = new UtgConfigPage();
    try {
        $page->issueAPITokenForPost();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body];
    }
    return [0, []];
}
/**
 * How many API tokens exist.
 *
 * @param \PDO $pdo the connection
 *
 * @return int
 */
function utgTokenRows(\PDO $pdo)
{
    return (int)$pdo->query('SELECT COUNT(*) FROM `apiTokens`')->fetchColumn();
}
$issueCases = [
    ['wider target', 2, 5, 403],
    ['equal target', 2, 4, 201],
    ['narrower target', 2, 3, 201],
    ['target that reaches a site the caller does not', 2, 7, 403],
];
foreach ($issueCases as $c) {
    list($label, $caller, $target, $want) = $c;
    utgSeed($pdo);
    utgSignIn($caller);
    list($status, $body) = utgIssue($target);
    $shown = $status . ' ' . ($body['error'] ?? '');
    $t->check("issueapitokenfor: $label: $want [$shown]", $want === $status);
    $t->check("issueapitokenfor: $label: " . (403 === $want ? 'no token row is made' : 'a token row is made'), (403 === $want ? 0 : 1) === utgTokenRows($pdo));
    if (403 === $want) {
        $t->check("issueapitokenfor: $label: the subset message", UTG_REFUSAL === ($body['error'] ?? ''));
        $rows = utgDenied($pdo, 'apitoken.issued');
        $t->check("issueapitokenfor: $label: an apitoken.issued DENIED row exists", 1 === count($rows));
        $t->check("issueapitokenfor: $label: the body carries no token", !isset($body['token']));
    }
}

// ---------------------------------------------------------------------------
// The user page's Issue Token (UserManagement::issueAPIToken()): the same rule.
// ---------------------------------------------------------------------------
/**
 * Post the user page's Issue Token for a target, as the signed-in caller.
 *
 * @param int $target the user whose page it is
 *
 * @return array [status, body]
 */
function utgIssueOnUserPage($target)
{
    $post = [
        'newtokenname' => 'utg page token ' . $target,
        'newtokenmode' => 'full',
        'newtokenscopes' => [],
        'newtokenexpires' => ''
    ];
    efdRequest('user', '', $post);
    $GLOBALS['id'] = $target;
    $page = new UtgUserPage();
    try {
        $page->issueAPIToken();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body];
    }
    return [0, []];
}
$pageCases = [
    ['wider target', 2, 5, 403],
    ['equal target', 2, 4, 201],
    ['narrower target', 2, 3, 201],
    ['target that reaches a site the caller does not', 2, 7, 403],
    ['target wholly outside the caller\'s sites', 2, 8, 403],
    ['self, with apitoken.create', 2, 2, 201],
];
foreach ($pageCases as $c) {
    list($label, $caller, $target, $want) = $c;
    utgSeed($pdo);
    utgSignIn($caller);
    list($status, $body) = utgIssueOnUserPage($target);
    $shown = $status . ' ' . ($body['error'] ?? '');
    $t->check("user page Issue Token: $label: $want [$shown]", $want === $status);
    if (201 === $want) {
        $t->check("user page Issue Token: $label: exactly one token row", 1 === utgTokenRows($pdo));
        $t->check("user page Issue Token: $label: the token is in the body, no DENIED row", isset($body['token']) && [] === utgDenied($pdo));
        continue;
    }
    $t->check("user page Issue Token: $label: no token row", 0 === utgTokenRows($pdo));
    $t->check("user page Issue Token: $label: the subset message", UTG_REFUSAL === ($body['error'] ?? ''));
    $t->check("user page Issue Token: $label: one apitoken.issued DENIED row", 1 === count(utgDenied($pdo, 'apitoken.issued')));
    $t->check("user page Issue Token: $label: no token in the body", !isset($body['token']));
}

// ---------------------------------------------------------------------------
// generate() is the backstop. Asked directly, with no page gate in front, it
// refuses a target outside the issuer's permissions or sites, and exempts
// self. (Before the backstop, #2737 capped only the permissions.) A wider
// PERMISSION set is caught first by that #2737 scope cap, which runs before
// the backstop and answers SCOPE_NOT_HELD; the backstop catches the SITE
// cases the cap cannot see.
// ---------------------------------------------------------------------------
utgSeed($pdo);
utgSignIn(2);
$sub = \FOG\Items\APIToken::SUBSET_NOT_HELD;
$t->check('backstop: a wider owner is refused (by the #2737 scope cap)', \FOG\Items\APIToken::SCOPE_NOT_HELD === \FOG\Items\APIToken::generate(5, 'utg cap direct', null, null, 2));
$t->check('backstop: an owner that reaches another site is refused', $sub === \FOG\Items\APIToken::generate(7, 'utg cap site', null, null, 2));
$t->check('backstop: an owner wholly outside the sites is refused', $sub === \FOG\Items\APIToken::generate(8, 'utg cap out', null, null, 2));
$t->check('backstop: no row is made by those refusals', 0 === utgTokenRows($pdo));
$ok = \FOG\Items\APIToken::generate(3, 'utg cap narrower', null, null, 2);
$t->check('backstop: a narrower owner is allowed', is_string($ok) && 0 === strpos($ok, \FOG\Items\APIToken::PREFIX));
$own = \FOG\Items\APIToken::generate(2, 'utg cap self', null, null, 2);
$t->check('backstop: the issuer is exempt for self', is_string($own) && 0 === strpos($own, \FOG\Items\APIToken::PREFIX));
$sys = \FOG\Items\APIToken::generate(5, 'utg cap no issuer', null, null, null);
$t->check('backstop: no issuer id means no subset rule (a system path)', is_string($sys) && 0 === strpos($sys, \FOG\Items\APIToken::PREFIX));

$GLOBALS['utg_done'] = true;
$t->finish();
