<?php
/**
 * Opening a user page writes nothing (scorecard rows 60 and 73).
 *
 * The UserManagement constructor used to set and save a token for an account
 * that had none, on every request that loaded it. A page view wrote a
 * credential the admin never saw. Now:
 *
 *  - constructing the page and drawing the edit form leave the users row, the
 *    history table and the audit table untouched;
 *  - the token is minted when the admin saves the API tab with the header on
 *    and the account has none (UserManagement::userAPIPost());
 *  - a save with the header off, or an account that already has a token,
 *    mints nothing and keeps the stored value;
 *  - an account with no stored token never matches an empty fog-user-token
 *    header. This is the lookup RouteAuth::_testAuth() makes: a User loaded by
 *    its token, which refuses an empty value before it queries.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it. It
 * makes its own scratch database and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/user-token-lazy-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP user token lazy DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('usertokenlazy');
$t = new FogChecks();
// A page answer that bypasses the stub ends the process with status 0 and no
// failure line. This makes any early end a failure.
$GLOBALS['utl_done'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['utl_done']) {
        fwrite(STDERR, "FAIL: user token lazy: the test ended before finish()\n");
        exit(1);
    }
});

class UtlUserPage extends \FOG\Pages\UserManagement
{
    use EfdPageStub;
}

/**
 * Seed an admin (1), a tokenless account (2) and an account with a token (3).
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function utlSeed(\PDO $pdo)
{
    efdClear($pdo, ['users', 'auditLog', 'auditChange', 'history']);
    $q = $pdo->prepare(
        'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIToken`) VALUES (?, ?, ?, 1, ?)'
    );
    foreach ([[1, 'utladmin', 'x', ''], [2, 'utlnone', 'x', ''], [3, 'utlhas', 'x', 'sha256:' . hash('sha256', 'utl-original')]] as $row) {
        $q->execute($row);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => [], 3 => []]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
}

/**
 * A fingerprint of every table a page view could write.
 *
 * @param \PDO $pdo the connection
 *
 * @return string
 */
function utlState(\PDO $pdo)
{
    $out = [];
    // The hook registry records its own hookevent rows on first use: not a
    // page view's write.
    $where = ['history' => " WHERE `hSubjectType` <> 'hookevent'"];
    foreach (['users', 'history', 'auditLog', 'auditChange'] as $table) {
        $out[$table] = $pdo->query(
            "SELECT * FROM `$table`" . ($where[$table] ?? '') . ' ORDER BY 1'
        )->fetchAll(\PDO::FETCH_ASSOC);
    }
    return json_encode($out);
}

/**
 * The stored legacy token of a user.
 *
 * @param \PDO $pdo the connection
 * @param int  $id  the user
 *
 * @return string
 */
function utlToken(\PDO $pdo, $id)
{
    return (string)$pdo->query("SELECT `uAPIToken` FROM `users` WHERE `uId` = $id")->fetchColumn();
}

// Opening the page: construct it and draw the edit form for the tokenless user.
utlSeed($pdo);
$before = utlState($pdo);
efdRequest('user', '', []);
$GLOBALS['id'] = 2;
$page = new UtlUserPage();
$t->check('constructing the page for a tokenless user writes nothing', $before === utlState($pdo));
ob_start();
$page->edit();
ob_end_clean();
$t->check('drawing the edit form writes nothing', $before === utlState($pdo));
$t->check('the account still has no token after the page view', '' === utlToken($pdo, 2));

// The token appears at save: API tab, header on, no token posted.
foreach ([
    ['header on, no token posted', 2, ['apienabled' => '1', 'apitoken' => ''], true],
    ['header off, no token posted', 2, ['apitoken' => ''], false],
    ['header on, a token already stored', 3, ['apienabled' => '1', 'apitoken' => ''], false],
] as $case) {
    list($label, $target, $post, $minted) = $case;
    utlSeed($pdo);
    $was = utlToken($pdo, $target);
    efdRequest('user', 'user-api', $post);
    $GLOBALS['id'] = $target;
    $GLOBALS['efd_last_body'] = '';
    $page = new UtlUserPage();
    $status = 0;
    try {
        $page->editPost();
    } catch (EfdSent $sent) {
        $status = $sent->status;
    }
    $now = utlToken($pdo, $target);
    $t->check("save: $label answers 202 [$status]", 202 === $status);
    if ($minted) {
        $t->check("save: $label mints a token", 0 === strpos($now, 'sha256:') && 71 === strlen($now) && $now !== $was);
    } else {
        $t->check("save: $label keeps the stored token", $was === $now);
    }
}

// A token the admin posts is stored as posted.
utlSeed($pdo);
efdRequest('user', 'user-api', ['apienabled' => '1', 'apitoken' => base64_encode('utl-posted')]);
$GLOBALS['id'] = 2;
$page = new UtlUserPage();
try {
    $page->editPost();
} catch (EfdSent $sent) {
}
$t->check('save: a posted token is stored as its hash', 'sha256:' . hash('sha256', 'utl-posted') === utlToken($pdo, 2));

// An empty stored token never matches an empty header: the lookup Route makes.
utlSeed($pdo);
$probe = (new \FOG\Items\User())->set('token', '')->load('token');
$t->check('an empty token never loads a user, though accounts hold an empty token', !$probe->isValid());
$probe = (new \FOG\Items\User())->set('token', 'utl-original')->load('token');
$t->check('control: the stored token loads its user', $probe->isValid() && 3 === (int)$probe->get('id'));

$GLOBALS['utl_done'] = true;
$t->finish();
